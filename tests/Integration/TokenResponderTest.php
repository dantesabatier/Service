<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Exception;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Foundation\Set;
use Sabatier\Service\Application;
use Sabatier\Service\AuthenticationManager;
use Sabatier\Service\FirstResponderResolver;
use Sabatier\Service\JSONWebTokenPayload;
use Sabatier\Service\JSONWebTokenService;
use Sabatier\Service\MethodNotAllowedException;
use Sabatier\Service\OAuth\InMemoryOAuthStore;
use Sabatier\Service\OAuth\OAuthAuthorizationCode;
use Sabatier\Service\OAuth\OAuthAuthorizationCodeIssuer;
use Sabatier\Service\OAuth\OAuthCredentialVerifier;
use Sabatier\Service\OAuth\OAuthGrant;
use Sabatier\Service\OAuth\TokenResponder;
use Sabatier\Service\Response;
use const Sabatier\Service\JWTPrivateKey;
use const Sabatier\Service\JWTValidityTimeIntervalKey;
use const Sabatier\Service\MCPOAuthClientHostsKey;
use const Sabatier\Service\MCPTokenAudienceKey;
use const Sabatier\Service\OAuthRefreshTokenGraceTTL;

final class TokenResponderTest extends OAuthResponderTestCase
{
    private const string redirectURI = "http://localhost:3118/callback";
    private const string verifier = "dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk";
    private const string challenge = "E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM";
    private const string resource = "https://api.example.com/mcp";

    private AuthorizationUserFixture $user {
        get {
            if (isset($this->user)) {
                return $this->user;
            }
            $user = Application::shared()->authenticationService->find("ana", null, Application::shared()->persistentContainer->viewContext);
            $this->assertInstanceOf(AuthorizationUserFixture::class, $user);
            return $this->user = $user;
        }
    }

    #[Override]
    protected function tearDown(): void
    {
        ProcessInfo::processInfo()->environment->removeValueForKey(MCPOAuthClientHostsKey);
        ProcessInfo::processInfo()->environment->removeValueForKey(JWTValidityTimeIntervalKey);
        parent::tearDown();
    }

    /** @throws Exception */
    #[Test]
    public function aCodeIsExchangedForATokenOfTheEndpointAlone(): void
    {
        ProcessInfo::processInfo()->environment[JWTValidityTimeIntervalKey] = "600";
        $response = $this->exchange($this->code());
        $answer = $this->answer($response);
        $payload = $this->payload($answer);
        $this->assertSame(HTTPStatusCode::ok, $response->statusCode);
        $this->assertStringContainsString("no-store", (string)$response->allHeaderFields["Cache-Control"]);
        $this->assertStringStartsWith("application/json", (string)$response->allHeaderFields["Content-Type"]);
        $this->assertSame(["access_token", "token_type", "expires_in", "refresh_token"], new Dictionary($answer)->keys->array);
        $this->assertSame("Bearer", $answer["token_type"]);
        $this->assertSame(600, $answer["expires_in"]);
        $this->assertSame("ana", $payload->subject);
        $this->assertSame(self::resource, $payload->audience);
        $this->assertSame(["access"], $payload->technicalScopes);
        $this->assertSame(["Order:read:all"], $payload->authorizationScopes);
    }

    /** @return array<string, array{array<string, string|null>, string}> */
    public static function refusedExchanges(): array
    {
        return [
            "no code" => [["code" => null], "invalid_request"],
            "no client" => [["client_id" => null], "invalid_request"],
            "no address" => [["redirect_uri" => null], "invalid_request"],
            "no verifier" => [["code_verifier" => null], "invalid_request"],
            "no grant type" => [["grant_type" => null], "invalid_request"],
            "another grant type" => [["grant_type" => "password"], "unsupported_grant_type"],
            "another code" => [["code" => "made-up"], "invalid_grant"],
            "another client" => [["client_id" => "https://claude.ai/other.json"], "invalid_grant"],
            "another address" => [["redirect_uri" => "http://localhost:3119/callback"], "invalid_grant"],
            "another verifier" => [["code_verifier" => str_repeat("a", 43)], "invalid_grant"],
            "the challenge as verifier" => [["code_verifier" => self::challenge], "invalid_grant"],
            "another resource" => [["resource" => "https://api.example.com/other"], "invalid_target"],
        ];
    }

    /**
     * @param array<string, string|null> $parameters
     * @param string $error
     * @throws Exception
     */
    #[Test]
    #[DataProvider("refusedExchanges")]
    public function anInvalidExchangeIsRefused(array $parameters, string $error): void
    {
        $this->assertRefused($error, $this->exchange($this->code(), $parameters));
    }

    /** @throws Exception */
    #[Test]
    public function aCodePresentedAgainEndsTheAccessItGave(): void
    {
        $code = $this->code();
        $answer = $this->answer($this->exchange($code));
        $this->assertRefused("invalid_grant", $this->exchange($code));
        $this->assertRefused("invalid_grant", $this->renew($answer));
    }

    /** @throws Exception */
    #[Test]
    public function everyRenewalReplacesTheRefreshToken(): void
    {
        $first = $this->answer($this->exchange($this->code()));
        $second = $this->answer($this->renew($first));
        $third = $this->answer($this->renew($second));
        $this->assertSame(self::resource, $this->payload($third)->audience);
        $this->assertSame(3, new Set([$first["refresh_token"], $second["refresh_token"], $third["refresh_token"]])->count);
        $this->endTheMargin();
        $this->assertRefused("invalid_grant", $this->renew($first));
        $this->assertRefused("invalid_grant", $this->renew($third));
    }

    /** @throws Exception */
    #[Test]
    public function aClientThatLostTheAnswerRenewsAgain(): void
    {
        $first = $this->answer($this->exchange($this->code()));
        $this->renew($first);
        $second = $this->renew($first);
        $this->assertSame(HTTPStatusCode::ok, $second->statusCode);
        $this->assertSame(HTTPStatusCode::ok, $this->renew($this->answer($second))->statusCode);
    }

    /** @throws Exception */
    #[Test]
    public function aRenewalReadsThePermissionsAgain(): void
    {
        $answer = $this->answer($this->exchange($this->code()));
        $user = $this->user;
        $user->removeRolesObject($user->roles->first ?? $this->fail("The user has no role."));
        $user->refreshTokenVersion = 4;
        Application::shared()->persistentContainer->viewContext->save();
        $payload = $this->payload($this->answer($this->renew($answer)));
        $this->assertSame([], $payload->authorizationScopes);
        $this->assertSame(4, $payload->version);
    }

    /** @return array<string, array{callable(AuthorizationUserFixture): void}> */
    public static function endings(): array
    {
        return [
            "the password changed" => [function (AuthorizationUserFixture $user): void {
                $user->password = password_hash("secret of ana", PASSWORD_BCRYPT, ["cost" => 4]);
            }],
            "the account was disabled" => [function (AuthorizationUserFixture $user): void {
                $user->isEnabled = false;
            }],
            "the client is no longer accepted" => [function (): void {
                ProcessInfo::processInfo()->environment[MCPOAuthClientHostsKey] = "chatgpt.com";
            }],
            "the endpoint moved" => [function (): void {
                ProcessInfo::processInfo()->environment[MCPTokenAudienceKey] = "https://other.example.com/mcp";
            }],
        ];
    }

    /**
     * @param callable(AuthorizationUserFixture): void $change
     * @throws Exception
     */
    #[Test]
    #[DataProvider("endings")]
    public function theAccessEndsForGood(callable $change): void
    {
        $code = $this->code();
        $answer = $this->answer($this->exchange($this->code()));
        $user = $this->user;
        $password = $user->password;
        $change($user);
        Application::shared()->persistentContainer->viewContext->save();
        $this->assertRefused("invalid_grant", $this->exchange($code));
        $this->assertRefused("invalid_grant", $this->renew($answer));
        ProcessInfo::processInfo()->environment[MCPTokenAudienceKey] = self::resource;
        ProcessInfo::processInfo()->environment->removeValueForKey(MCPOAuthClientHostsKey);
        $user->password = $password;
        $user->isEnabled = true;
        Application::shared()->persistentContainer->viewContext->save();
        $this->assertRefused("invalid_grant", $this->renew($answer));
    }

    /** @throws Exception */
    #[Test]
    public function aMistakeOfTheClientDoesNotEndTheAccess(): void
    {
        $answer = $this->answer($this->exchange($this->code()));
        $this->assertRefused("invalid_grant", $this->renew($answer, ["client_id" => "https://claude.ai/other.json"]));
        $this->assertRefused("invalid_target", $this->renew($answer, ["resource" => "https://api.example.com/other"]));
        $this->assertRefused("invalid_request", $this->renew($answer, ["client_id" => null]));
        $this->assertRefused("invalid_grant", $this->renew(["refresh_token" => "made up"]));
        $this->assertSame(HTTPStatusCode::ok, $this->renew($answer, ["resource" => self::resource])->statusCode);
    }

    /** @throws Exception */
    #[Test]
    public function aRevokedTokenDoesNotRenew(): void
    {
        $answer = $this->answer($this->exchange($this->code()));
        $token = (string)$answer["refresh_token"];
        $this->assertRefused("invalid_grant", $this->post("/revoke", ["token" => $token, "client_id" => "https://claude.ai/other.json"]));
        $response = $this->post("/revoke", ["token" => $token, "token_type_hint" => "refresh_token", "client_id" => self::clientIdentifier]);
        $this->assertSame(HTTPStatusCode::ok, $response->statusCode);
        $this->assertSame("[]", $response->body);
        $this->assertRefused("invalid_grant", $this->renew($answer));
        $this->assertSame(HTTPStatusCode::ok, $this->post("/revoke", ["token" => $token])->statusCode);
    }

    /** @throws Exception */
    #[Test]
    public function onlyARefreshTokenIsRevoked(): void
    {
        $answer = $this->answer($this->exchange($this->code()));
        $this->assertRefused("unsupported_token_type", $this->post("/revoke", ["token" => (string)$answer["access_token"]]));
        $this->assertRefused("invalid_request", $this->post("/revoke", []));
        $this->assertSame(HTTPStatusCode::ok, $this->post("/revoke", ["token" => "made up"])->statusCode);
        $this->assertSame(HTTPStatusCode::ok, $this->renew($answer)->statusCode);
    }

    /** @throws Exception */
    #[Test]
    public function theParametersOfTheAddressAreIgnored(): void
    {
        $this->assertRefused("invalid_request", $this->post("/token?grant_type=refresh_token", []));
    }

    #[Test]
    public function onlyASubmissionIsAnswered(): void
    {
        $responder = $this->responder(HTTPRequestMethod::get, "/token");
        $this->assertTrue($responder->isProtectedContentAvailable);
        $this->expectException(MethodNotAllowedException::class);
        $responder->response;
    }

    #[Test]
    public function theEndpointIsAbsentUntilTheAudienceIsConfigured(): void
    {
        ProcessInfo::processInfo()->environment[MCPTokenAudienceKey] = "";
        $this->request(HTTPRequestMethod::post, "/token");
        $this->assertFalse(new TokenResponder()->isFirstResponder);
    }

    #[Test]
    public function anEntityNamedLikeTheEndpointKeepsItsPath(): void
    {
        $this->request(HTTPRequestMethod::post, "/Token");
        $this->assertFalse(new TokenResponder()->isFirstResponder);
        $this->request(HTTPRequestMethod::post, "/token");
        $this->assertTrue(new TokenResponder()->isFirstResponder);
    }

    /** @throws Exception */
    private function code(): string
    {
        $grant = new OAuthGrant(self::clientIdentifier, "ana", OAuthCredentialVerifier::fingerprint($this->user), self::resource);
        return new OAuthAuthorizationCodeIssuer(new InMemoryOAuthStore())->issue(new OAuthAuthorizationCode($grant, self::redirectURI, self::challenge));
    }

    private function endTheMargin(): void
    {
        $property = new ReflectionProperty(InMemoryOAuthStore::class, "grants");
        /** @var array<string, array{grant: OAuthGrant, tokens: array<string, int>, expiresAt: int}> $grants */
        $grants = $property->getValue();
        $property->setValue(null, new Dictionary($grants)->mapValues(fn(array $entry): array => [...$entry, "tokens" => new Dictionary($entry["tokens"])->filter(fn(int $expiresAt): bool => $expiresAt > time() + OAuthRefreshTokenGraceTTL)->array])->array);
    }

    /**
     * @param string $code
     * @param array<string, string|null> $parameters
     * @return Response
     * @throws Exception
     */
    private function exchange(string $code, array $parameters = []): Response
    {
        return $this->post("/token", [...["grant_type" => "authorization_code", "code" => $code, "client_id" => self::clientIdentifier, "redirect_uri" => self::redirectURI, "code_verifier" => self::verifier], ...$parameters]);
    }

    /**
     * @param array<string, mixed> $answer
     * @param array<string, string|null> $parameters
     * @return Response
     * @throws Exception
     */
    private function renew(array $answer, array $parameters = []): Response
    {
        return $this->post("/token", [...["grant_type" => "refresh_token", "refresh_token" => (string)$answer["refresh_token"], "client_id" => self::clientIdentifier], ...$parameters]);
    }

    /**
     * @param string $path
     * @param array<string, string|null> $parameters
     * @return Response
     * @throws Exception
     */
    private function post(string $path, array $parameters): Response
    {
        $responder = $this->responder(HTTPRequestMethod::post, $path);
        $responder->request->setValueForHttpHeaderField("application/x-www-form-urlencoded", "Content-Type");
        $responder->request->httpBody = http_build_query($parameters);
        return $responder->response;
    }

    private function responder(string $method, string $path): TokenResponder
    {
        $this->request($method, $path);
        $responder = new FirstResponderResolver(Application::shared(), new AuthenticationManager())->firstResponder;
        $this->assertInstanceOf(TokenResponder::class, $responder);
        return $responder;
    }

    /**
     * @param Response $response
     * @return array<string, mixed>
     */
    private function answer(Response $response): array
    {
        /** @var array<string, mixed> */
        return json_decode((string)$response->body, true);
    }

    /**
     * @param array<string, mixed> $answer
     * @return JSONWebTokenPayload
     * @throws Exception
     */
    private function payload(array $answer): JSONWebTokenPayload
    {
        return new JSONWebTokenService((string)ProcessInfo::processInfo()->environment[JWTPrivateKey])->decode((string)$answer["access_token"])->payload;
    }

    private function assertRefused(string $error, Response $response): void
    {
        $answer = $this->answer($response);
        $this->assertSame(HTTPStatusCode::badRequest, $response->statusCode);
        $this->assertSame($error, $answer["error"]);
        $this->assertNotSame("", $answer["error_description"]);
        $this->assertStringContainsString("no-store", (string)$response->allHeaderFields["Cache-Control"]);
    }
}
