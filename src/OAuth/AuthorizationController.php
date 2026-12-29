<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Exception;
use Locale;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Bundle;
use Sabatier\Foundation\Date;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Service\Action;
use Sabatier\Service\Application;
use Sabatier\Service\AuthenticationObserver;
use Sabatier\Service\Authorizable;
use Sabatier\Service\BadRequestException;
use Sabatier\Service\Endpoint;
use Sabatier\Service\HTMLTransformer;
use Sabatier\Service\MCP\MCPServerDescription;
use Sabatier\Service\NoCacheHeaderTransformer;
use Sabatier\Service\Outlet;
use Sabatier\Service\Renderer;
use Sabatier\Service\Response;
use Sabatier\Service\SecurityHeadersPolicy;
use Sabatier\Service\ViewController;
use function Sabatier\Foundation\localized_string;
use function Sabatier\Foundation\read_random;
use const Sabatier\Service\OAuthAuthorizationEndpointPath;

/** The page where a user signs in and lets a client connect. A subclass in the application replaces it at the same path, rendered from the application's own `Resources/Authorize.php`. */
#[Endpoint(OAuthAuthorizationEndpointPath, [HTMLTransformer::class, NoCacheHeaderTransformer::class])]
class AuthorizationController extends ViewController
{
    private const int maximumAttempts = 10;
    private const int attemptsWindow = 900;

    /** @var ArrayClass<string> */
    #[Override]
    protected ArrayClass $allowedMethods {
        get => new ArrayClass([HTTPRequestMethod::get, HTTPRequestMethod::post]);
    }
    #[Override]
    public bool $isFirstResponder {
        get => parent::$isFirstResponder::get() && $this->configuration->serves($this->request->url->path);
    }
    /** @var bool Whoever arrives here does it to obtain credentials, so there are none yet. */
    #[Override]
    public bool $isProtectedContentAvailable = true;
    /** @var string|null The submission carries a password and answers with a code, so neither is kept for replay. */
    #[Override]
    protected ?string $idempotencyKey {
        get => null;
    }
    /** @var SecurityHeadersPolicy Leaves `form-action` out on purpose: browsers apply it to every redirection that follows the form, and the client may send the user on to an address this server does not know. */
    #[Override]
    protected SecurityHeadersPolicy $securityHeadersPolicy {
        get {
            $policy = parent::$securityHeadersPolicy::get();
            return new SecurityHeadersPolicy("default-src 'none'; style-src 'nonce-$this->nonce'; base-uri 'none'; frame-ancestors 'none'", $policy->strictTransportSecurity, "nosniff", "DENY", "no-referrer", $policy->permissionsPolicy);
        }
    }
    #[Override]
    protected string $name = "Authorize";
    #[Override]
    public Bundle $bundle {
        get => $this->bundle ??= Bundle::bundleForClass(static::class);
    }
    /** @var Renderer The template is plain PHP, so the renderer the application chose for its views does not apply. */
    #[Override]
    protected Renderer $renderer {
        get => $this->renderer ??= new Renderer($this->bundle);
    }
    #[Override]
    protected mixed $data {
        get => $this->data ??= $this->location === null ? $this->view->render() : $this->redirect();
    }
    #[Override]
    public Response $response {
        get {
            $response = parent::$response::get();
            $headers = $response->allHeaderFields;
            $headers["Location"] = $this->location;
            $headers["Retry-After"] = $this->retryAfter;
            return $response;
        }
    }
    #[Outlet]
    #[Override]
    public ?string $title {
        get => $this->authorizationRequest === null ? localized_string("The connection cannot continue") : sprintf(localized_string("%s wants to connect to %s"), $this->authorizationRequest->client->name, $this->serverName);
    }
    #[Outlet]
    private(set) string $message {
        get => $this->message ??= localized_string("It will be able to see and change whatever your account can.");
    }
    #[Outlet]
    private(set) string $username = "";
    /** @var string|null What the page tells the user after a refused sign-in. */
    #[Outlet]
    protected(set) ?string $error = null;
    #[Outlet]
    public ?string $warning {
        get => $this->authorizationRequest !== null && OAuthClient::isLoopback($this->authorizationRequest->redirectURI) ? localized_string("It returns to a program on this device. Continue only if you have just started the connection from it.") : null;
    }
    /** @var Dictionary<string>|null */
    #[Outlet]
    public ?Dictionary $fields {
        get => $this->authorizationRequest?->fields;
    }
    #[Outlet]
    public ?string $clientHost {
        get => $this->authorizationRequest?->client->host;
    }
    #[Outlet]
    public ?string $redirectHost {
        get => $this->authorizationRequest?->redirectHost;
    }
    #[Outlet]
    private(set) string $serverName {
        get => $this->serverName ??= new MCPServerDescription()->serverInfo->name;
    }
    #[Outlet]
    private(set) string $nonce {
        get => $this->nonce ??= base64_encode(read_random(16));
    }
    #[Outlet]
    public string $language {
        get {
            $language = (string)Locale::getPrimaryLanguage(Locale::getDefault());
            return $this->bundle->localizations->containsElement($language) ? $language : "en";
        }
    }
    #[Outlet]
    private(set) string $action = OAuthAuthorizationEndpointPath;
    #[Outlet]
    private(set) string $denyDecision = "deny";
    /** @var Dictionary<string> */
    #[Outlet]
    private(set) Dictionary $labels {
        get => $this->labels ??= new Dictionary([
            "client" => localized_string("Application"),
            "redirect" => localized_string("Returns to"),
            "username" => localized_string("Username"),
            "password" => localized_string("Password"),
            "allow" => localized_string("Sign in and allow"),
            "deny" => localized_string("Deny"),
        ]);
    }
    private OAuthConfiguration $configuration {
        get => $this->configuration ??= new OAuthConfiguration($this->environment);
    }
    private OAuthClientResolver $clientResolver {
        get => $this->clientResolver ??= new OAuthClientResolver($this->configuration->clientHosts);
    }
    /** @var Dictionary<string> The parameters as they were sent: `Request::$queryParameters` escapes them for HTML, which would alter the `state` the client expects back. */
    private Dictionary $parameters {
        get {
            if (isset($this->parameters)) {
                return $this->parameters;
            }
            parse_str((string)$this->request->url->query, $query);
            $body = $this->request->httpMethod === HTTPRequestMethod::post ? (array)$this->request->getParsedBody() : [];
            return $this->parameters = new Dictionary($query)->merging($body)->filter(fn(mixed $value): bool => is_string($value));
        }
    }
    private bool $isAuthorizationRequestResolved = false;
    /** @var OAuthAuthorizationRequest|null Null when the client or its address is not known, and then nothing is sent anywhere. */
    private ?OAuthAuthorizationRequest $authorizationRequest {
        get {
            if ($this->isAuthorizationRequestResolved) {
                return $this->authorizationRequest;
            }
            $this->isAuthorizationRequestResolved = true;
            try {
                return $this->authorizationRequest = new OAuthAuthorizationRequest($this->parameters, $this->clientResolver->resolve((string)$this->parameters["client_id"]), $this->configuration->issuer, $this->configuration->resource);
            } catch (BadRequestException $exception) {
                $this->statusCode = HTTPStatusCode::badRequest;
                $this->message = $exception->getMessage();
                return $this->authorizationRequest = null;
            }
        }
    }
    /** @var string|null Where the user is sent with the outcome, or null while there is a page to show. */
    private ?string $location = null {
        get => $this->location ??= $this->authorizationRequest?->error === null ? null : $this->authorizationRequest->location(new Dictionary(["error" => $this->authorizationRequest->error]));
    }
    private ?string $retryAfter = null;

    /** @throws Exception */
    #[Action(HTTPRequestMethod::post, OAuthAuthorizationEndpointPath)]
    public function authorize(): void
    {
        $authorizationRequest = $this->authorizationRequest;
        if ($authorizationRequest === null || $this->location !== null) {
            return;
        }
        $this->location = $this->parameters["decision"] === $this->denyDecision ? $authorizationRequest->location(new Dictionary(["error" => "access_denied"])) : $this->signIn($authorizationRequest);
    }

    /**
     * Verifies who signs in. Override it to ask for more than a password, starting from the user the parent returns; the attempt is already counted.
     *
     * @param string $username The username as it was typed, without surrounding spaces.
     * @param string $password The password as it was typed.
     * @return Authorizable|null The user who gives access, or null to refuse, with the reason in `$error` when it is not the username or the password.
     * @throws Exception
     */
    protected function authenticate(string $username, string $password): ?Authorizable
    {
        return new OAuthCredentialVerifier($this->authenticationService, $this->managedObjectContext)->user($username, $password);
    }

    private function redirect(): string
    {
        $this->statusCode = HTTPStatusCode::seeOther;
        return "";
    }

    /**
     * An attempt is counted before its password is checked, so that simultaneous ones cannot exceed the limit.
     *
     * @param OAuthAuthorizationRequest $authorizationRequest
     * @return string|null
     * @throws Exception
     */
    private function signIn(OAuthAuthorizationRequest $authorizationRequest): ?string
    {
        $this->username = trim((string)$this->parameters["username"]);
        $store = Application::shared()->rateLimitStore;
        $address = $this->request->remoteAddress ?? "unknown";
        $key = "oauth:sign_in:$address:" . hash("sha256", mb_strtolower($this->username));
        if ($store->increment($key, self::attemptsWindow) > self::maximumAttempts) {
            $retryAfter = max(1, $store->ttl($key));
            $this->statusCode = HTTPStatusCode::tooManyRequests;
            $this->retryAfter = (string)$retryAfter;
            $this->error = sprintf(localized_string("Too many attempts. Try again in %d min."), (int)ceil($retryAfter / 60));
            return null;
        }
        $managedObjectContext = $this->managedObjectContext;
        $user = $this->authenticate($this->username, (string)$this->parameters["password"]);
        if ($user === null) {
            $this->statusCode = HTTPStatusCode::forbidden;
            $this->error ??= localized_string("The username or the password is not correct.");
            return null;
        }
        $managedObjectContext->transactionAuthor = $user->username;
        if ($user instanceof AuthenticationObserver) {
            $user->didLogin($this->request);
        }
        $grant = new OAuthGrant($authorizationRequest->client->identifier, $user->username, OAuthCredentialVerifier::fingerprint($user), $authorizationRequest->resource, $authorizationRequest->client->name, new Date());
        $authorization = new OAuthAuthorizationCode($grant, $authorizationRequest->redirectURI, $authorizationRequest->codeChallenge);
        return $authorizationRequest->location(new Dictionary(["code" => new OAuthAuthorizationCodeIssuer(Application::shared()->oauthStore)->issue($authorization)]));
    }
}
