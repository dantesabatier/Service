<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionException;
use ReflectionProperty;
use Sabatier\Foundation\Bundle;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Foundation\Set;
use Sabatier\Service\Application;
use Sabatier\Service\AuthenticationManager;
use Sabatier\Service\Authorizable;
use Sabatier\Service\Endpoint;
use Sabatier\Service\FirstResponderResolver;
use Sabatier\Service\HTMLTransformer;
use Sabatier\Service\MethodNotAllowedException;
use Sabatier\Service\NoCacheHeaderTransformer;
use Sabatier\Service\OAuth\AuthorizationController;
use Sabatier\Service\OAuth\InMemoryOAuthStore;
use Sabatier\Service\OAuth\OAuthAuthorizationCodeIssuer;
use Sabatier\Service\OAuth\OAuthClientResolver;
use Sabatier\Service\Renderer;
use Sabatier\Service\Response;
use Sabatier\Service\Tests\Integration\Application\src\AuthorizationController as ApplicationAuthorizationController;
use Sabatier\Service\Tests\Unit\OAuthClientDocumentProtocol;
use Sabatier\Service\ViewController;
use const Sabatier\Service\MCPTokenAudienceKey;
use const Sabatier\Service\OAuthAuthorizationEndpointPath;

final class ApplicationRendererFixture extends Renderer
{
    #[Override]
    public function render(string $name, object|array $context): string
    {
        return "rendered by the application";
    }
}

#[Endpoint(OAuthAuthorizationEndpointPath, [HTMLTransformer::class, NoCacheHeaderTransformer::class])]
final class SecondFactorAuthorizationControllerFixture extends AuthorizationController
{
    #[Override]
    public Bundle $bundle {
        get => $this->bundle ??= Bundle::bundleForClass(AuthorizationController::class);
    }

    #[Override]
    protected function authenticate(string $username, string $password): ?Authorizable
    {
        $user = parent::authenticate($username, $password);
        if ($user !== null && $this->request->parameters["otp"] !== "123456") {
            $this->error = "The code is not correct.";
            return null;
        }
        return $user;
    }
}

final class AuthorizationControllerTest extends OAuthResponderTestCase
{
    private const string redirectURI = "http://localhost:3118/callback";
    private const string challenge = "E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM";
    private const string state = "a&b=\"<c>\" d+e";

    #[Test]
    public function thePageNamesTheClientAndWhereItReturns(): void
    {
        $response = $this->get();
        $body = (string)$response->body;
        $this->assertSame(HTTPStatusCode::ok, $response->statusCode);
        $this->assertStringStartsWith("text/html", (string)$response->allHeaderFields["Content-Type"]);
        $this->assertStringContainsString("Claude &lt;Code&gt;", $body);
        $this->assertStringNotContainsString("Claude <Code>", $body);
        $this->assertStringContainsString("<dd>claude.ai</dd>", $body);
        $this->assertStringContainsString("<dd>localhost</dd>", $body);
        $this->assertStringContainsString("class=\"notice\"", $body);
        $this->assertStringContainsString("type=\"password\"", $body);
    }

    #[Test]
    public function thePageDoesNotDependOnTheRendererOfTheApplication(): void
    {
        $rendererClass = ViewController::$rendererClass;
        ViewController::$rendererClass = ApplicationRendererFixture::class;
        try {
            $this->assertStringContainsString("<form", (string)$this->get()->body);
        } finally {
            ViewController::$rendererClass = $rendererClass;
        }
    }

    #[Test]
    public function anApplicationReplacesThePageAndKeepsItsProtections(): void
    {
        $response = $this->get(responderClass: ApplicationAuthorizationController::class);
        $headers = $response->allHeaderFields;
        $this->assertSame(1, preg_match("/style-src 'nonce-([^']+)'/", (string)$headers["Content-Security-Policy"], $matches));
        $this->assertSame("<p data-nonce=\"" . htmlspecialchars($matches[1]) . "\">claude.ai</p>", trim((string)$response->body));
        $this->assertStringStartsWith("text/html", (string)$headers["Content-Type"]);
        $this->assertStringContainsString("no-store", (string)$headers["Cache-Control"]);
        $this->assertSame("DENY", $headers["X-Frame-Options"]);
    }

    #[Test]
    public function theReplacedPageSignsInTheSame(): void
    {
        $this->assertSame(HTTPStatusCode::forbidden, $this->post(["username" => "ana", "password" => "guess"], ApplicationAuthorizationController::class)->statusCode);
        $this->assertSame(["code", "state", "iss"], new Dictionary($this->clientAnswer($this->post(["username" => "ana", "password" => "secret of ana"], ApplicationAuthorizationController::class)))->keys->array);
    }

    /** @throws ReflectionException */
    #[Test]
    public function anApplicationAsksForMoreThanAPassword(): void
    {
        $credentials = ["username" => "ana", "password" => "secret of ana"];
        $refusal = $this->post($credentials, SecondFactorAuthorizationControllerFixture::class);
        $this->assertSame(HTTPStatusCode::forbidden, $refusal->statusCode);
        $this->assertStringContainsString("The code is not correct.", (string)$refusal->body);
        $this->assertNull($refusal->allHeaderFields["Location"]);
        $this->assertSame(HTTPStatusCode::forbidden, $this->post(["username" => "ana", "password" => "guess", "otp" => "123456"], SecondFactorAuthorizationControllerFixture::class)->statusCode);
        $this->assertSame(["code", "state", "iss"], new Dictionary($this->clientAnswer($this->post([...$credentials, "otp" => "123456"], SecondFactorAuthorizationControllerFixture::class)))->keys->array);
    }

    #[Test]
    public function onlyAClientOnThisDeviceCarriesTheWarning(): void
    {
        $this->assertStringNotContainsString("class=\"notice\"", (string)$this->get(["redirect_uri" => "https://claude.ai/callback?from=mcp"])->body);
    }

    #[Test]
    public function thePageCannotBeFramedNorStored(): void
    {
        $response = $this->get();
        $headers = $response->allHeaderFields;
        $policy = (string)$headers["Content-Security-Policy"];
        $this->assertSame("DENY", $headers["X-Frame-Options"]);
        $this->assertSame("no-referrer", $headers["Referrer-Policy"]);
        $this->assertStringContainsString("no-store", (string)$headers["Cache-Control"]);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
        $this->assertSame(1, preg_match("/style-src 'nonce-([^']+)'/", $policy, $matches));
        $this->assertStringContainsString("<style nonce=\"" . htmlspecialchars($matches[1]) . "\">", (string)$response->body);
    }

    #[Test]
    public function theFormReturnsTheRequestAsItCame(): void
    {
        $this->assertStringContainsString("name=\"state\" value=\"" . htmlspecialchars(self::state) . "\"", (string)$this->get()->body);
    }

    /** @return array<string, array{array<string, string|null>}> */
    public static function unknownDestinations(): array
    {
        return [
            "no client" => [["client_id" => null]],
            "a client that was not allowed" => [["client_id" => "https://evil.example/client.json"]],
            "no address to return to" => [["redirect_uri" => null]],
            "an address of someone else" => [["redirect_uri" => "https://evil.example/callback"]],
        ];
    }

    /** @param array<string, string|null> $parameters */
    #[Test]
    #[DataProvider("unknownDestinations")]
    public function nothingIsSentToAnAddressThatIsNotOfTheClient(array $parameters): void
    {
        foreach ([$this->get($parameters), $this->post([...$parameters, "username" => "ana", "password" => "secret of ana"])] as $response) {
            $this->assertSame(HTTPStatusCode::badRequest, $response->statusCode);
            $this->assertNull($response->allHeaderFields["Location"]);
            $this->assertStringNotContainsString("<form", (string)$response->body);
        }
        $this->assertSame([], AuthorizationUserFixture::$authors);
    }

    /** @return array<string, array{array<string, string|null>, string}> */
    public static function invalidRequests(): array
    {
        return [
            "no response type" => [["response_type" => null], "invalid_request"],
            "a response type that is not supported" => [["response_type" => "token"], "unsupported_response_type"],
            "no challenge" => [["code_challenge" => null], "invalid_request"],
            "a challenge that is not a hash" => [["code_challenge" => "short"], "invalid_request"],
            "a plain challenge" => [["code_challenge_method" => "plain"], "invalid_request"],
            "no challenge method, which means plain" => [["code_challenge_method" => null], "invalid_request"],
            "no resource" => [["resource" => null], "invalid_target"],
            "another resource" => [["resource" => "https://api.example.com/other"], "invalid_target"],
        ];
    }

    /**
     * @param array<string, string|null> $parameters
     * @param string $error
     */
    #[Test]
    #[DataProvider("invalidRequests")]
    public function anInvalidRequestIsReturnedToTheClient(array $parameters, string $error): void
    {
        foreach ([$this->get($parameters), $this->post([...$parameters, "username" => "ana", "password" => "secret of ana"])] as $response) {
            $this->assertSame(["error" => $error, "state" => self::state, "iss" => "https://api.example.com"], $this->clientAnswer($response));
        }
    }

    #[Test]
    public function signingInReturnsACodeThatIsExchangedOnce(): void
    {
        $result = $this->clientAnswer($this->post(["username" => "ana", "password" => "secret of ana"]));
        $this->assertSame(["code", "state", "iss"], new Dictionary($result)->keys->array);
        $this->assertSame(self::state, $result["state"]);
        $this->assertSame("https://api.example.com", $result["iss"]);
        $store = new InMemoryOAuthStore();
        $key = OAuthAuthorizationCodeIssuer::key($result["code"]);
        $authorization = $store->takeCode($key);
        $this->assertSame(self::clientIdentifier, $authorization?->grant->clientIdentifier);
        $this->assertSame(self::redirectURI, $authorization?->redirectURI);
        $this->assertSame(self::challenge, $authorization?->codeChallenge);
        $this->assertSame("ana", $authorization?->grant->subject);
        $this->assertSame("https://api.example.com/mcp", $authorization?->grant->resource);
        $this->assertNull($store->takeCode($key));
        $this->assertSame(["ana"], AuthorizationUserFixture::$authors);
    }

    #[Test]
    public function theQueryOfTheClientAddressIsKept(): void
    {
        $response = $this->post(["redirect_uri" => "https://claude.ai/callback?from=mcp", "username" => "ana", "password" => "secret of ana"]);
        $this->assertStringStartsWith("https://claude.ai/callback?from=mcp&code=", (string)$response->allHeaderFields["Location"]);
    }

    #[Test]
    public function repeatedAndValuelessParametersOfTheClientAddressAreKept(): void
    {
        $response = $this->post(["redirect_uri" => "https://claude.ai/callback?from=mcp&from=cli&flag", "username" => "ana", "password" => "secret of ana"]);
        $this->assertStringStartsWith("https://claude.ai/callback?from=mcp&from=cli&flag&code=", (string)$response->allHeaderFields["Location"]);
    }

    #[Test]
    public function aStateIsReturnedOnlyWhenTheClientSentOne(): void
    {
        $this->assertSame(["code", "iss"], new Dictionary($this->clientAnswer($this->post(["state" => null, "username" => "ana", "password" => "secret of ana"])))->keys->array);
        $this->assertSame(["error" => "access_denied", "iss" => "https://api.example.com"], $this->clientAnswer($this->post(["state" => null, "decision" => "deny"])));
    }

    #[Test]
    public function theCodeKeepsTheAddressAsTheClientWroteIt(): void
    {
        $result = $this->clientAnswer($this->post(["redirect_uri" => "HTTP://localhost:3118/callback", "username" => "ana", "password" => "secret of ana"]));
        $this->assertSame("HTTP://localhost:3118/callback", new InMemoryOAuthStore()->takeCode(OAuthAuthorizationCodeIssuer::key($result["code"]))?->redirectURI);
    }

    /** @return array<string, array{string, string}> */
    public static function refusedCredentials(): array
    {
        return [
            "another password" => ["ana", "secret of bruno"],
            "no password" => ["ana", ""],
            "a user that does not exist" => ["carla", "secret of carla"],
            "a user that is disabled" => ["bruno", "secret of bruno"],
            "a wildcard that matches a user" => ["an*", "secret of ana"],
            "nobody" => ["", ""],
        ];
    }

    #[Test]
    #[DataProvider("refusedCredentials")]
    public function everyRefusedSignInIsAnsweredTheSame(string $username, string $password): void
    {
        $response = $this->post(["username" => $username, "password" => $password]);
        $this->assertSame(HTTPStatusCode::forbidden, $response->statusCode);
        $this->assertNull($response->allHeaderFields["Location"]);
        $this->assertStringContainsString("id=\"error\" role=\"alert\"", (string)$response->body);
        $this->assertSame(2, substr_count((string)$response->body, "aria-describedby=\"error\""));
        $this->assertStringContainsString("value=\"$username\"", (string)$response->body);
        $this->assertStringNotContainsString("secret of", (string)$response->body);
        $this->assertSame([], AuthorizationUserFixture::$authors);
    }

    #[Test]
    public function attemptsOnAUserAreLimitedEvenWithTheRightPassword(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->assertSame(HTTPStatusCode::forbidden, $this->post(["username" => "ana", "password" => "guess"])->statusCode);
        }
        $response = $this->post(["username" => "ANA", "password" => "secret of ana"]);
        $this->assertSame(HTTPStatusCode::tooManyRequests, $response->statusCode);
        $this->assertGreaterThan(0, (int)(string)$response->allHeaderFields["Retry-After"]);
        $this->assertNull($response->allHeaderFields["Location"]);
        $this->assertSame(HTTPStatusCode::forbidden, $this->post(["username" => "bruno", "password" => "guess"])->statusCode);
    }

    #[Test]
    public function denyingTellsTheClientWithoutSigningIn(): void
    {
        $this->assertSame(["error" => "access_denied", "state" => self::state, "iss" => "https://api.example.com"], $this->clientAnswer($this->post(["decision" => "deny", "username" => "ana", "password" => "secret of ana"])));
        $this->assertSame([], AuthorizationUserFixture::$authors);
    }

    /** @throws ReflectionException */
    #[Test]
    public function thePageIsPublicAndOnlyReadOrSubmitted(): void
    {
        $responder = $this->responder(HTTPRequestMethod::delete, "/authorize");
        $this->assertTrue($responder->isProtectedContentAvailable);
        $this->expectException(MethodNotAllowedException::class);
        $responder->response;
    }

    #[Test]
    public function thePageIsAbsentUntilTheAudienceIsConfigured(): void
    {
        ProcessInfo::processInfo()->environment[MCPTokenAudienceKey] = "";
        $this->request(HTTPRequestMethod::get, "/authorize");
        $this->assertFalse(new AuthorizationController()->isFirstResponder);
    }

    /**
     * @param Response $response
     * @return array<string, string>
     */
    private function clientAnswer(Response $response): array
    {
        $location = (string)$response->allHeaderFields["Location"];
        $this->assertSame(HTTPStatusCode::seeOther, $response->statusCode);
        $this->assertSame("", (string)$response->body);
        $this->assertStringStartsWith(self::redirectURI . "?", $location);
        parse_str(substr($location, strlen(self::redirectURI) + 1), $result);
        /** @var array<string, string> */
        return $result;
    }

    /**
     * @param array<string, string|null> $parameters
     * @return array<string, string|null>
     */
    private function parameters(array $parameters): array
    {
        return [...["response_type" => "code", "client_id" => self::clientIdentifier, "redirect_uri" => self::redirectURI, "state" => self::state, "code_challenge" => self::challenge, "code_challenge_method" => "S256", "resource" => "https://api.example.com/mcp"], ...$parameters];
    }

    /**
     * @param array<string, string|null> $parameters
     * @param class-string<AuthorizationController>|null $responderClass
     * @return Response
     * @throws ReflectionException
     */
    private function get(array $parameters = [], ?string $responderClass = null): Response
    {
        return $this->responder(HTTPRequestMethod::get, "/authorize?" . http_build_query($this->parameters($parameters)), $responderClass)->response;
    }

    /**
     * @param array<string, string|null> $parameters
     * @param class-string<AuthorizationController>|null $responderClass
     * @return Response
     * @throws ReflectionException
     */
    private function post(array $parameters, ?string $responderClass = null): Response
    {
        $responder = $this->responder(HTTPRequestMethod::post, "/authorize", $responderClass);
        $responder->request->setValueForHttpHeaderField("application/x-www-form-urlencoded", "Content-Type");
        $responder->request->httpBody = http_build_query($this->parameters($parameters));
        return $responder->response;
    }

    /**
     * @param string $method
     * @param string $path
     * @param class-string<AuthorizationController>|null $responderClass
     * @return AuthorizationController
     * @throws ReflectionException
     */
    private function responder(string $method, string $path, ?string $responderClass = null): AuthorizationController
    {
        $this->request($method, $path);
        $responder = $responderClass === null ? new FirstResponderResolver(Application::shared(), new AuthenticationManager())->firstResponder : new $responderClass();
        $this->assertInstanceOf(AuthorizationController::class, $responder);
        new ReflectionProperty(AuthorizationController::class, "clientResolver")->setValue($responder, new OAuthClientResolver(new Set(["claude.ai"]), OAuthClientDocumentProtocol::class));
        return $responder;
    }
}
