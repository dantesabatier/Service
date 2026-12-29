<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Exception;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Date;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Service\Application;
use Sabatier\Service\AuthenticationManager;
use Sabatier\Service\AuthorizationScopeBuilder;
use Sabatier\Service\BadRequestException;
use Sabatier\Service\DefaultAccessPolicy;
use Sabatier\Service\FirstResponderResolver;
use Sabatier\Service\JSONWebTokenIssuer;
use Sabatier\Service\JSONWebTokenService;
use Sabatier\Service\NotFoundException;
use Sabatier\Service\OAuth\ConnectionsResponder;
use Sabatier\Service\OAuth\OAuthCredentialVerifier;
use Sabatier\Service\OAuth\OAuthGrant;
use Sabatier\Service\PublicAccessPolicy;
use Sabatier\Service\Response;
use Sabatier\Service\UnauthorizedException;
use const Sabatier\Service\AuthenticationScopeAccess;
use const Sabatier\Service\JWTPrivateKey;
use const Sabatier\Service\MCPOAuthEnabledKey;

final class ConnectionsResponderTest extends OAuthResponderTestCase
{
    private const string resource = "https://api.example.com/mcp";

    /** @throws Exception */
    #[Test]
    public function aUserSeesTheirOwnConnectionsAndNothingThatRenewsThem(): void
    {
        $this->connect("one", "ana", "Claude Code");
        $this->connect("two", "bruno", "Codex");
        $response = $this->respond(HTTPRequestMethod::get, $this->token());
        /** @var list<array<string, mixed>> $connections */
        $connections = json_decode((string)$response->body, true);
        $this->assertSame(HTTPStatusCode::ok, $response->statusCode);
        $this->assertStringContainsString("no-store", (string)$response->allHeaderFields["Cache-Control"]);
        $this->assertCount(1, $connections);
        $this->assertSame(["identifier", "name", "client", "date"], new Dictionary($connections[0])->keys->array);
        $this->assertSame(["one", "Claude Code", self::clientIdentifier], [$connections[0]["identifier"], $connections[0]["name"], $connections[0]["client"]]);
        $this->assertNotEmpty($connections[0]["date"]);
        $this->assertStringNotContainsString(OAuthCredentialVerifier::fingerprint($this->user("ana")), (string)$response->body);
    }

    /** @throws Exception */
    #[Test]
    public function endingAConnectionAnswersWithThoseThatRemain(): void
    {
        $this->connect("one", "ana");
        $this->connect("two", "ana");
        $response = $this->respond(HTTPRequestMethod::delete, $this->token(), "/connections?identifier=one");
        /** @var list<array<string, mixed>> $connections */
        $connections = json_decode((string)$response->body, true);
        $this->assertSame(["two"], new ArrayClass($connections)->map(fn(array $connection): mixed => $connection["identifier"])->array);
        $this->assertNull(Application::shared()->oauthStore->grant("one"));
    }

    /** @throws Exception */
    #[Test]
    public function theConnectionOfAnotherUserIsNotFound(): void
    {
        $this->connect("two", "bruno");
        try {
            $this->respond(HTTPRequestMethod::delete, $this->token(), "/connections?identifier=two");
            $this->fail("The connection was ended.");
        } catch (NotFoundException) {
            $this->assertNotNull(Application::shared()->oauthStore->grant("two"));
        }
    }

    /** @throws Exception */
    #[Test]
    public function theConnectionHasToBeNamed(): void
    {
        $this->expectException(BadRequestException::class);
        $this->respond(HTTPRequestMethod::delete, $this->token());
    }

    /** @throws Exception */
    #[Test]
    public function theTokenOfAClientDoesNotReachThem(): void
    {
        $this->expectException(UnauthorizedException::class);
        $this->respond(HTTPRequestMethod::get, $this->token(self::resource));
    }

    /** @throws Exception */
    #[Test]
    public function nobodyIsAnsweredWithoutCredentials(): void
    {
        $this->expectException(UnauthorizedException::class);
        $this->respond(HTTPRequestMethod::get);
    }

    /** @throws Exception */
    #[Test]
    public function aWrongPasswordIsRefusedEvenWhereEveryEndpointIsOpen(): void
    {
        Application::shared()->accessPolicy = new PublicAccessPolicy();
        $this->connect("one", "ana");
        $responder = $this->responder(HTTPRequestMethod::get, "/connections");
        $responder->request->setValueForHttpHeaderField("Basic " . base64_encode("ana:guess"), "Authorization");
        $this->expectException(UnauthorizedException::class);
        $responder->response;
    }

    #[Test]
    public function theyAreAbsentWhereOAuthIsTurnedOff(): void
    {
        ProcessInfo::processInfo()->environment[MCPOAuthEnabledKey] = "false";
        try {
            $this->request(HTTPRequestMethod::get, "/connections");
            $this->assertFalse(new ConnectionsResponder()->isFirstResponder);
        } finally {
            ProcessInfo::processInfo()->environment->removeValueForKey(MCPOAuthEnabledKey);
        }
    }

    /** @throws Exception */
    #[Test]
    public function aConnectionEndedByAChangeOfPasswordIsNotListed(): void
    {
        $this->connect("one", "ana");
        $this->user("ana")->password = password_hash("another", PASSWORD_BCRYPT, ["cost" => 4]);
        Application::shared()->persistentContainer->viewContext->save();
        $this->assertSame("[]", $this->respond(HTTPRequestMethod::get, $this->token())->body);
    }

    /** @throws Exception */
    private function user(string $username): AuthorizationUserFixture
    {
        $user = Application::shared()->authenticationService->find($username, null, Application::shared()->persistentContainer->viewContext);
        $this->assertInstanceOf(AuthorizationUserFixture::class, $user);
        return $user;
    }

    /**
     * @param string $key
     * @param string $username
     * @param string $clientName
     * @throws Exception
     */
    private function connect(string $key, string $username, string $clientName = "Claude Code"): void
    {
        Application::shared()->oauthStore->storeGrant($key, new OAuthGrant(self::clientIdentifier, $username, OAuthCredentialVerifier::fingerprint($this->user($username)), self::resource, $clientName, new Date()), "hash", 100);
    }

    /**
     * @param string $audience
     * @return string
     * @throws Exception
     */
    private function token(string $audience = ""): string
    {
        $container = Application::shared()->persistentContainer;
        $service = new JSONWebTokenService((string)ProcessInfo::processInfo()->environment[JWTPrivateKey]);
        return new JSONWebTokenIssuer($service, new AuthorizationScopeBuilder($container->managedObjectModel), $container->viewContext)->issue($this->user("ana"), new ArrayClass([AuthenticationScopeAccess]), $audience);
    }

    /**
     * @param string $method
     * @param string|null $token
     * @param string $path
     * @return Response
     * @throws Exception
     */
    private function respond(string $method, ?string $token = null, string $path = "/connections"): Response
    {
        $responder = $this->responder($method, $path);
        if ($token !== null) {
            $responder->request->setValueForHttpHeaderField("Bearer $token", "Authorization");
        }
        new DefaultAccessPolicy()->enforceAccess($responder, Application::shared()->authenticationManager);
        return $responder->response;
    }

    private function responder(string $method, string $path): ConnectionsResponder
    {
        $this->request($method, $path);
        $authenticationManager = new AuthenticationManager();
        new ReflectionProperty(Application::class, "authenticationManager")->setValue(Application::shared(), $authenticationManager);
        $responder = new FirstResponderResolver(Application::shared(), $authenticationManager)->firstResponder;
        $this->assertInstanceOf(ConnectionsResponder::class, $responder);
        return $responder;
    }
}
