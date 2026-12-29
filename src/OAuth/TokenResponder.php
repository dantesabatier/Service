<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Exception;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Number;
use Sabatier\Foundation\URLComponents;
use Sabatier\Service\Action;
use Sabatier\Service\Application;
use Sabatier\Service\Authorizable;
use Sabatier\Service\AuthorizationScopeBuilder;
use Sabatier\Service\JSONTransformer;
use Sabatier\Service\JSONWebTokenIssuer;
use Sabatier\Service\JSONWebTokenService;
use Sabatier\Service\NoCacheHeaderTransformer;
use function Sabatier\Foundation\base64_url_encode;
use function Sabatier\Foundation\fatal_error;
use const Sabatier\Service\AuthenticationScopeAccess;
use const Sabatier\Service\JWTPrivateKey;
use const Sabatier\Service\JWTValidityDefaultTimeInterval;
use const Sabatier\Service\JWTValidityTimeIntervalKey;
use const Sabatier\Service\OAuthGrantTTL;
use const Sabatier\Service\OAuthRevocationEndpointPath;
use const Sabatier\Service\OAuthTokenEndpointPath;

/** @internal */
final class TokenResponder extends OAuthResponder
{
    private const string verifierPattern = "/^[\w.~-]{43,128}$/D";
    private const string signedTokenPattern = "/^[\w-]+\.[\w-]+\.[\w-]+$/D";

    /** @var ArrayClass<string> */
    #[Override]
    protected ArrayClass $allowedMethods {
        get => new ArrayClass([HTTPRequestMethod::post]);
    }
    /** @var string|null The answer carries credentials, which are not kept for replay. */
    #[Override]
    protected ?string $idempotencyKey {
        get => null;
    }
    /** @var Dictionary<string> */
    private Dictionary $parameters {
        get => $this->parameters ??= new Dictionary((array)$this->request->getParsedBody())->filter(fn(mixed $value): bool => is_string($value));
    }
    private OAuthStore $store {
        get => $this->store ??= Application::shared()->oauthStore;
    }
    private OAuthCredentialVerifier $credentialVerifier {
        get => $this->credentialVerifier ??= new OAuthCredentialVerifier($this->authenticationService, $this->managedObjectContext);
    }

    /** @throws Exception */
    #[Action(HTTPRequestMethod::post, OAuthTokenEndpointPath, [JSONTransformer::class, NoCacheHeaderTransformer::class])]
    public function token(): void
    {
        $this->answer(fn(): Dictionary => match ($this->parameter("grant_type")) {
            "authorization_code" => $this->exchange(),
            "refresh_token" => $this->renew(),
            default => throw new OAuthTokenException("unsupported_grant_type", "The grant type must be authorization_code or refresh_token.")
        });
    }

    /** @throws Exception */
    #[Action(HTTPRequestMethod::post, OAuthRevocationEndpointPath, [JSONTransformer::class, NoCacheHeaderTransformer::class])]
    public function revoke(): void
    {
        $this->answer(function (): Dictionary {
            $token = $this->parameter("token");
            $refreshToken = OAuthRefreshToken::parse($token);
            if ($refreshToken === null) {
                preg_match(self::signedTokenPattern, $token) !== 1 ?: throw new OAuthTokenException("unsupported_token_type", "An access token cannot be revoked: it expires on its own. Revoke the refresh token.");
                return new Dictionary();
            }
            $grant = $this->store->grant($refreshToken->key);
            if ($grant !== null) {
                /** @var string $clientIdentifier */
                $clientIdentifier = $this->parameters["client_id"] ?? $grant->clientIdentifier;
                $clientIdentifier === $grant->clientIdentifier ?: throw new OAuthTokenException("invalid_grant", "The token was issued to another client.");
                $this->store->removeGrant($refreshToken->key);
            }
            return new Dictionary();
        });
    }

    /**
     * @param callable(): Dictionary<mixed> $body
     * @throws Exception
     */
    private function answer(callable $body): void
    {
        try {
            $this->data = $body();
        } catch (OAuthTokenException $exception) {
            $this->statusCode = HTTPStatusCode::badRequest;
            $this->data = new Dictionary(["error" => $exception->error, "error_description" => $exception->getMessage()]);
        }
    }

    /**
     * @param string $name
     * @return string
     * @throws OAuthTokenException
     */
    private function parameter(string $name): string
    {
        $value = (string)$this->parameters[$name];
        return $value !== "" ? $value : throw new OAuthTokenException("invalid_request", "The parameter $name is missing.");
    }

    /**
     * A code presented again may have been stolen, so the access it already gave ends.
     *
     * @return Dictionary<mixed>
     * @throws Exception
     */
    private function exchange(): Dictionary
    {
        $code = $this->parameter("code");
        $clientIdentifier = $this->parameter("client_id");
        $redirectURI = $this->parameter("redirect_uri");
        $verifier = $this->parameter("code_verifier");
        $refreshToken = OAuthRefreshToken::forCode($code);
        $authorization = $this->store->takeCode(OAuthAuthorizationCodeIssuer::key($code));
        if ($authorization === null) {
            $this->store->removeGrant($refreshToken->key);
            throw new OAuthTokenException("invalid_grant", "The code is unknown, expired or already used.");
        }
        $grant = $authorization->grant;
        $clientIdentifier === $grant->clientIdentifier ?: throw new OAuthTokenException("invalid_grant", "The code was issued to another client.");
        $redirectURI === $authorization->redirectURI ?: throw new OAuthTokenException("invalid_grant", "The redirect_uri is not the one the code was sent to.");
        preg_match(self::verifierPattern, $verifier) === 1 && hash("sha256", $verifier, true)
            |> base64_url_encode(...)
            |> (fn(string $x): bool => hash_equals($authorization->codeChallenge, $x)) ?: throw new OAuthTokenException("invalid_grant", "The code_verifier does not match the challenge.");
        $answer = $this->tokens($this->user($grant), $grant, $refreshToken);
        $this->store->storeGrant($refreshToken->key, $grant, $refreshToken->hash, OAuthGrantTTL);
        return $answer;
    }

    /**
     * Past the margin a client has to retry, a refresh token already replaced is held by two parties, and which of them is the client cannot be known, so the access ends for both.
     *
     * @return Dictionary<mixed>
     * @throws Exception
     */
    private function renew(): Dictionary
    {
        $refreshToken = OAuthRefreshToken::parse($this->parameter("refresh_token"));
        $clientIdentifier = $this->parameter("client_id");
        $grant = $refreshToken === null ? null : $this->store->grant($refreshToken->key);
        if ($refreshToken === null || $grant === null) {
            throw new OAuthTokenException("invalid_grant", "The refresh token is unknown, expired or revoked.");
        }
        $clientIdentifier === $grant->clientIdentifier ?: throw new OAuthTokenException("invalid_grant", "The refresh token was issued to another client.");
        $next = $refreshToken->next();
        try {
            $answer = $this->tokens($this->user($grant), $grant, $next);
            $this->store->rotateGrant($refreshToken->key, $refreshToken->hash, $next->hash, OAuthGrantTTL) ?: throw new OAuthTokenException("invalid_grant", "The refresh token was already used.");
        } catch (OAuthTokenException $exception) {
            if ($exception->error === "invalid_grant") {
                $this->store->removeGrant($refreshToken->key);
            }
            throw $exception;
        }
        return $answer;
    }

    /**
     * @param OAuthGrant $grant
     * @return Authorizable
     * @throws Exception
     */
    private function user(OAuthGrant $grant): Authorizable
    {
        /** @var string $resource */
        $resource = $this->parameters["resource"] ?? $grant->resource;
        $resource === $grant->resource ?: throw new OAuthTokenException("invalid_target", "The resource is not the one the user gave access to.");
        $isAccepted = $grant->resource === $this->configuration->resource && $this->configuration->clientHosts->containsElement((string)new URLComponents($grant->clientIdentifier)->host);
        $user = $isAccepted ? $this->credentialVerifier->grantor($grant) : null;
        return $user ?? throw new OAuthTokenException("invalid_grant", "The access the user gave is no longer valid.");
    }

    /**
     * @param Authorizable $user
     * @param OAuthGrant $grant
     * @param OAuthRefreshToken $refreshToken
     * @return Dictionary<mixed>
     * @throws Exception
     */
    private function tokens(Authorizable $user, OAuthGrant $grant, OAuthRefreshToken $refreshToken): Dictionary
    {
        $managedObjectContext = $this->managedObjectContext;
        $lifetime = new Number((string)$this->environment[JWTValidityTimeIntervalKey] ?: JWTValidityDefaultTimeInterval)->floatValue;
        $scopeBuilder = new AuthorizationScopeBuilder($managedObjectContext->persistentStoreCoordinator?->managedObjectModel ?? fatal_error());
        $issuer = new JSONWebTokenIssuer(new JSONWebTokenService((string)$this->environment[JWTPrivateKey]), $scopeBuilder, $managedObjectContext, $lifetime);
        return new Dictionary(["access_token" => $issuer->issue($user, new ArrayClass([AuthenticationScopeAccess]), $grant->resource), "token_type" => "Bearer", "expires_in" => (int)$lifetime, "refresh_token" => $refreshToken->encoded()]);
    }
}
