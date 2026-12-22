<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Exception;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Number;
use function Sabatier\Foundation\fatal_error;

/**
 * An object that manages authentication processes.
 */
final class AuthenticationManager extends Responder
{
    /** @var ArrayClass<string> */
    #[Override]
    protected ArrayClass $allowedMethods {
        get => new ArrayClass([HTTPRequestMethod::post]);
    }
    /** @var RefreshTokenCookie|null The cookie the action leaves for the response, if any. */
    private ?RefreshTokenCookie $refreshTokenCookie = null;
    /** @var AuthorizationHeader The credentials of the request. A separate refresh token is read from its cookie, and without one the refresh carries no credentials at all. */
    private AuthorizationHeader $authorizationHeader {
        get {
            if (!$this->isRefreshTokenSeparate || $this->selector !== AuthenticationRefreshSelector) {
                return $this->request->authorizationHeader;
            }
            $refreshToken = $this->request->cookies[RefreshTokenCookieName];
            return new AuthorizationHeader($refreshToken ? sprintf("%s %s", AuthenticationScheme::bearer->value, $refreshToken) : "");
        }
    }
    /** @var string|null A response that sets the refresh token is never kept for replay: the store would hold a renewable credential. */
    #[Override]
    protected ?string $idempotencyKey {
        get => $this->isRefreshTokenSeparate ? null : parent::$idempotencyKey::get();
    }
    /** @var ResponseTransformerContext Rebuilt on each read, since the action produces the cookie after the first one. */
    #[Override]
    protected ResponseTransformerContext $transformerContext {
        get => new ResponseTransformerContext($this->request, $this->cachePolicy, $this->corsPolicy, $this->securityHeadersPolicy, Application::shared()->rateLimitInfo, refreshTokenCookie: $this->refreshTokenCookie);
    }
    /** @var Authentication The authentication object managing the authentication process. */
    private(set) Authentication $authentication {
        get => $this->authentication ??= new AuthenticationProvider($this->authorizationHeader->scheme, new AuthenticationContext($this->authorizationHeader, $this->request->httpMethod, $this->managedObjectContext, $this->isFirstResponder ? $this->request->serialization : null, $this->authenticationService, $this->authorizationService), $this->environment)->authentication;
    }
    /** @var AccessEvaluator The access evaluator responsible for determining if a request has permission to access a protected resource. */
    public AccessEvaluator $accessEvaluator {
        get => $this->accessEvaluator ??= $this->selector === AuthenticationRefreshSelector ? new AccessEvaluatorChain(new ArrayClass([new AuthenticationEvaluator(), new JSONWebTokenScopeEvaluator(AuthenticationScopeRefresh), $this->isRefreshTokenSeparate ? new JSONWebTokenAccessTimeEvaluator() : new JSONWebTokenRefreshTimeEvaluator(), new JSONWebTokenEnabledEvaluator(), new JSONWebTokenVersionEvaluator()])) : new AccessEvaluatorChain(new ArrayClass([new SessionAuthenticationEvaluator(), new AuthenticationEvaluator(), new JSONWebTokenScopeEvaluator(AuthenticationScopeAccess), new JSONWebTokenAccessTimeEvaluator(), new JSONWebTokenEnabledEvaluator(), new JSONWebTokenVersionEvaluator(), new JSONWebTokenAudienceEvaluator(), new AuthorizationEvaluator()]));
    }
    /** @var bool Indicates whether the current request can access protected content. Determined by evaluating the configured access evaluator chain. */
    #[Override]
    public bool $isProtectedContentAvailable {
        /**
         * @throws Exception
         */
        get => $this->isProtectedContentAvailable ??= $this->accessEvaluator->evaluate(new AccessEvaluationContext($this->request, $this->authentication, $this->session, $this->environment, $this->authorizationService, $this->managedObjectContext));
    }

    public function __construct()
    {
        ApplicationSecurityBootstrap::boot();
    }

    /**
     * Authenticates the current request and establishes an authenticated identity.
     *
     * @throws Exception
     */
    #[Action(transformers: [JSONTransformer::class, NoCacheHeaderTransformer::class, RefreshTokenCookieTransformer::class])]
    public function login(): void
    {
        $user = $this->authentication->authenticatedUser ?? throw new UnauthorizedException();
        /** @var Dictionary<mixed> $data */
        $data = new Dictionary();
        $data[AuthenticationUserKey] = $user;
        $environment = $this->environment;
        if ($privateKey = $environment[JWTPrivateKey]) {
            $data[AuthenticationTokenKey] = $this->issueToken($user, $privateKey);
        } else {
            $session = $this->session;
            $session->regenerateID();
            $session->setValueForKey($user, SessionUserKey);
            $session->setValueForKey(true, SessionAuthenticatedKey);
        }
        if ($user instanceof AuthenticationObserver) {
            $user->didLogin($this->request);
        }
        $this->data = $data;
    }

    /**
     * Invalidates the current authenticated identity.
     *
     * Answers `204` either way — the status is settled before the branch, since a logout has
     * nothing to return in either mode and the caller should not have to tell them apart.
     * Session mode drops the session; JWT mode bumps the subject's `refreshTokenVersion`, which
     * invalidates every token outstanding for it at once.
     *
     * @throws Exception
     */
    #[Action(transformers: [NoCacheHeaderTransformer::class, RefreshTokenCookieTransformer::class])]
    public function logout(): void
    {
        $this->statusCode = HTTPStatusCode::noContent;
        if ($this->isSessionEnabled) {
            $this->session->invalidate();
            return;
        }
        $user = $this->authentication->authenticatedUser ?? throw new UnauthorizedException();
        $user->refreshTokenVersion += 1;
        if ($this->managedObjectContext->hasChanges) {
            $this->managedObjectContext->save();
        }
        $this->authorizationService->invalidateAuthorizable($user);
        if ($this->isRefreshTokenSeparate) {
            $this->refreshTokenCookie = new RefreshTokenCookie();
        }
    }

    /**
     * Issues a new JSON Web Token for an already authenticated JWT identity.
     *
     * With `JWT_REFRESH_VALIDITY_TIME_INTERVAL` set, the identity comes from the refresh token in the
     * cookie and never from the `Authorization` header, so an access token cannot renew itself.
     *
     * @throws Exception
     */
    #[Action(transformers: [JSONTransformer::class, NoCacheHeaderTransformer::class, RefreshTokenCookieTransformer::class])]
    public function refresh(): void
    {
        $authentication = $this->authentication;
        $authentication->isValid ?: throw new UnauthorizedException();
        $user = $authentication->authenticatedUser ?? throw new UnauthorizedException();
        $environment = $this->environment;
        /** @var string $privateKey */
        $privateKey = $environment[JWTPrivateKey] ?? throw new UnauthorizedException();
        /** @var Dictionary<mixed> $data */
        $data = new Dictionary();
        $data[AuthenticationUserKey] = $user;
        $data[AuthenticationTokenKey] = $this->issueToken($user, $privateKey);
        $this->data = $data;
    }

    /**
     * Issues the token returned in the body: one with both technical scopes, or only the access one when the refresh token is issued apart, in its cookie.
     *
     * @throws Exception
     */
    private function issueToken(Authorizable $user, string $privateKey): string
    {
        $environment = $this->environment;
        $service = new JSONWebTokenService($privateKey);
        $scopeBuilder = new AuthorizationScopeBuilder($this->managedObjectContext->persistentStoreCoordinator?->managedObjectModel ?? fatal_error());
        $issuer = new JSONWebTokenIssuer($service, $scopeBuilder, $this->managedObjectContext, new Number((string)$environment[JWTValidityTimeIntervalKey] ?: JWTValidityDefaultTimeInterval)->floatValue);
        if (!$this->isRefreshTokenSeparate) {
            return $issuer->issue($user, new ArrayClass([AuthenticationScopeAccess, AuthenticationScopeRefresh]));
        }
        $lifetime = new Number((string)$environment[JWTRefreshValidityTimeIntervalKey])->intValue;
        $refreshToken = new JSONWebTokenIssuer($service, $scopeBuilder, $this->managedObjectContext, $lifetime)->issue($user, new ArrayClass([AuthenticationScopeRefresh]));
        $this->refreshTokenCookie = new RefreshTokenCookie($refreshToken, $lifetime);
        return $issuer->issue($user, new ArrayClass([AuthenticationScopeAccess]));
    }
}
