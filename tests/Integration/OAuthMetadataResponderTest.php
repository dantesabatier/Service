<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use JsonException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\ObjectClass;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Service\Application;
use Sabatier\Service\AuthenticationManager;
use Sabatier\Service\FirstResponderResolver;
use Sabatier\Service\MethodNotAllowedException;
use Sabatier\Service\OAuth\AuthorizationServerMetadataResponder;
use Sabatier\Service\OAuth\ProtectedResourceMetadataResponder;
use Sabatier\Service\Responder;
use const Sabatier\Service\JWTIssuerEnvironmentKey;
use const Sabatier\Service\JWTPrivateKey;
use const Sabatier\Service\MCPTokenAudienceKey;

final class OAuthMetadataResponderTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server;
    /** @var Dictionary<string> */
    private Dictionary $environment;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $this->environment = new Dictionary(ProcessInfo::processInfo()->environment);
        ProcessInfo::processInfo()->environment->merge([JWTPrivateKey => "a-secret-long-enough-to-sign-the-tokens", JWTIssuerEnvironmentKey => "https://api.example.com", MCPTokenAudienceKey => "https://api.example.com/mcp"]);
    }

    #[Override]
    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        ObjectClass::$staticAssociatedValues = [];
        foreach ([JWTPrivateKey, JWTIssuerEnvironmentKey, MCPTokenAudienceKey] as $key) {
            ProcessInfo::processInfo()->environment[$key] = $this->environment[$key];
        }
        parent::tearDown();
    }

    /** @return array<string, array{string, class-string<Responder>}> */
    public static function documents(): array
    {
        return [
            "the resource, at the path of the endpoint" => ["/.well-known/oauth-protected-resource/mcp", ProtectedResourceMetadataResponder::class],
            "the resource, at the root" => ["/.well-known/oauth-protected-resource", ProtectedResourceMetadataResponder::class],
            "the authorization server" => ["/.well-known/oauth-authorization-server", AuthorizationServerMetadataResponder::class],
        ];
    }

    /**
     * @param string $path
     * @param class-string<Responder> $responderClass
     */
    #[Test]
    #[DataProvider("documents")]
    public function theChainServesTheDocumentWithoutCredentials(string $path, string $responderClass): void
    {
        $responder = $this->firstResponder($path);
        $this->assertInstanceOf($responderClass, $responder);
        $this->assertTrue($responder->isProtectedContentAvailable);
        $this->assertSame(HTTPStatusCode::ok, $responder->response->statusCode);
        $this->assertSame("application/json", $responder->response->allHeaderFields["Content-Type"]);
    }

    /**
     * @param string $path
     * @param class-string<Responder> $responderClass
     */
    #[Test]
    #[DataProvider("documents")]
    public function theDocumentIsAbsentUntilTheAudienceIsConfigured(string $path, string $responderClass): void
    {
        ProcessInfo::processInfo()->environment[MCPTokenAudienceKey] = "";
        $this->request($path);
        $this->assertFalse(new $responderClass()->isFirstResponder);
    }

    /** @throws JsonException */
    #[Test]
    public function theResourceNamesItselfAndItsAuthorizationServer(): void
    {
        $document = $this->document("/.well-known/oauth-protected-resource/mcp");
        $this->assertSame("https://api.example.com/mcp", $document["resource"]);
        $this->assertSame(["https://api.example.com"], $document["authorization_servers"]);
        $this->assertSame(["header"], $document["bearer_methods_supported"]);
    }

    /** @throws JsonException */
    #[Test]
    public function theAuthorizationServerDeclaresWhatAClientNeedsToRegisterItself(): void
    {
        $document = $this->document("/.well-known/oauth-authorization-server");
        $this->assertSame("https://api.example.com", $document["issuer"]);
        $this->assertSame("https://api.example.com/authorize", $document["authorization_endpoint"]);
        $this->assertSame("https://api.example.com/token", $document["token_endpoint"]);
        $this->assertSame("https://api.example.com/revoke", $document["revocation_endpoint"]);
        $this->assertSame(["code"], $document["response_types_supported"]);
        $this->assertSame(["authorization_code", "refresh_token"], $document["grant_types_supported"]);
        $this->assertSame(["S256"], $document["code_challenge_methods_supported"]);
        $this->assertSame(["none"], $document["token_endpoint_auth_methods_supported"]);
        $this->assertTrue($document["client_id_metadata_document_supported"]);
        $this->assertTrue($document["authorization_response_iss_parameter_supported"]);
        $this->assertArrayNotHasKey("registration_endpoint", $document);
    }

    #[Test]
    public function theDocumentsAreOnlyRead(): void
    {
        $responder = $this->firstResponder("/.well-known/oauth-authorization-server", HTTPRequestMethod::post);
        $this->expectException(MethodNotAllowedException::class);
        $responder->response;
    }

    /**
     * @param string $path
     * @return array<string, mixed>
     * @throws JsonException
     */
    private function document(string $path): array
    {
        /** @var array<string, mixed> */
        return json_decode((string)$this->firstResponder($path)->response->body, true, 512, JSON_THROW_ON_ERROR);
    }

    private function firstResponder(string $path, string $method = HTTPRequestMethod::get): Responder
    {
        $this->request($path, $method);
        $application = new ReflectionClass(Application::class)->newInstanceWithoutConstructor();
        return new FirstResponderResolver($application, new AuthenticationManager())->firstResponder;
    }

    private function request(string $path, string $method = HTTPRequestMethod::get): void
    {
        ObjectClass::$staticAssociatedValues = [];
        $_SERVER["HTTP_HOST"] = "api.example.com";
        $_SERVER["REQUEST_URI"] = $path;
        $_SERVER["REQUEST_METHOD"] = $method;
    }
}
