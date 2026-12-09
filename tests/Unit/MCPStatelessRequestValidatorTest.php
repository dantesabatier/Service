<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Service\MCP\JSONRPCError;
use Sabatier\Service\MCP\MCPRequestContext;
use Sabatier\Service\MCP\MCPStatelessRequestValidator;
use Sabatier\Service\Request;
use stdClass;
use const Sabatier\Service\MCP\JSONRPCErrorCodeHeaderMismatch;
use const Sabatier\Service\MCP\JSONRPCErrorCodeInvalidParams;
use const Sabatier\Service\MCP\JSONRPCErrorCodeUnsupportedProtocolVersion;
use const Sabatier\Service\MCPClientCapabilitiesMetaKey;
use const Sabatier\Service\MCPMethodHeader;
use const Sabatier\Service\MCPNameHeader;
use const Sabatier\Service\MCPProtocolVersionHeader;
use const Sabatier\Service\MCPProtocolVersionMetaKey;
use const Sabatier\Service\MCPProtocolVersionStateless;

final class MCPStatelessRequestValidatorTest extends TestCase
{
    #[Test]
    public function aWellFormedRequestPasses(): void
    {
        $this->assertNull($this->validate($this->body("tools/list"), $this->headers("tools/list")));
    }

    #[Test]
    public function aNotificationIsNotValidated(): void
    {
        $body = $this->body("notifications/cancelled");
        unset($body["id"]);

        $this->assertNull($this->validate($body, []));
    }

    #[Test]
    public function missingClientCapabilitiesAreInvalidParams(): void
    {
        $error = $this->validate($this->body("tools/list", [MCPProtocolVersionMetaKey => MCPProtocolVersionStateless]), $this->headers("tools/list"));

        $this->assertError(JSONRPCErrorCodeInvalidParams, $error);
    }

    #[Test]
    public function aMissingMethodHeaderIsAHeaderMismatch(): void
    {
        $headers = $this->headers("tools/list");
        unset($headers[MCPMethodHeader]);

        $error = $this->validate($this->body("tools/list"), $headers);

        $this->assertError(JSONRPCErrorCodeHeaderMismatch, $error);
        $this->assertStringContainsString("missing", (string)$error?->localizedFailureReason);
    }

    #[Test]
    public function aMethodHeaderThatDiffersFromTheBodyIsAHeaderMismatch(): void
    {
        $error = $this->validate($this->body("tools/list"), $this->headers("resources/list"));

        $this->assertError(JSONRPCErrorCodeHeaderMismatch, $error);
        $this->assertSame("Header mismatch: Mcp-Method header value 'resources/list' does not match body value 'tools/list'.", $error?->localizedFailureReason);
    }

    #[Test]
    public function aVersionHeaderThatDiffersFromTheMetaIsAHeaderMismatch(): void
    {
        $headers = [MCPProtocolVersionHeader => "2025-11-25"] + $this->headers("tools/list");

        $this->assertError(JSONRPCErrorCodeHeaderMismatch, $this->validate($this->body("tools/list"), $headers));
    }

    #[Test]
    public function aToolCallMustNameItsToolInTheNameHeader(): void
    {
        $body = $this->body("tools/call", params: ["name" => "fetch"]);

        $this->assertError(JSONRPCErrorCodeHeaderMismatch, $this->validate($body, $this->headers("tools/call")));
        $this->assertNull($this->validate($body, $this->headers("tools/call", "fetch")));
    }

    #[Test]
    public function aResourceReadMustNameItsUriInTheNameHeader(): void
    {
        $body = $this->body("resources/read", params: ["uri" => "ui://dashboard"]);

        $this->assertError(JSONRPCErrorCodeHeaderMismatch, $this->validate($body, $this->headers("resources/read", "ui://other")));
        $this->assertNull($this->validate($body, $this->headers("resources/read", "ui://dashboard")));
    }

    #[Test]
    public function aBase64EncodedHeaderIsDecodedBeforeComparing(): void
    {
        $body = $this->body("tools/call", params: ["name" => "café"]);
        $encoded = base64_encode("café");

        $this->assertNull($this->validate($body, $this->headers("tools/call", "=?base64?$encoded?=")));
    }

    #[Test]
    public function anUndecodableBase64HeaderIsAHeaderMismatch(): void
    {
        $body = $this->body("tools/call", params: ["name" => "fetch"]);

        $this->assertError(JSONRPCErrorCodeHeaderMismatch, $this->validate($body, $this->headers("tools/call", "=?base64?not base64!?=")));
    }

    #[Test]
    public function anUnsupportedVersionNamesTheSupportedOnes(): void
    {
        $meta = [MCPProtocolVersionMetaKey => "2099-01-01", MCPClientCapabilitiesMetaKey => new stdClass()];
        $headers = [MCPProtocolVersionHeader => "2099-01-01"] + $this->headers("tools/list");

        $error = $this->validate($this->body("tools/list", $meta), $headers);

        $this->assertError(JSONRPCErrorCodeUnsupportedProtocolVersion, $error);
        $this->assertSame("{\"supported\":[\"2026-07-28\"],\"requested\":\"2099-01-01\"}", json_encode($error?->data, JSON_THROW_ON_ERROR));
    }

    private function assertError(int $code, ?JSONRPCError $error): void
    {
        $this->assertNotNull($error);
        $this->assertSame($code, $error->code);
        $this->assertSame(HTTPStatusCode::badRequest, $error->statusCode);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return JSONRPCError|null
     */
    private function validate(array $body, array $headers): ?JSONRPCError
    {
        $_SERVER["HTTP_HOST"] = "localhost";
        $_SERVER["REQUEST_URI"] = "/mcp";
        $_SERVER["REQUEST_METHOD"] = HTTPRequestMethod::post;
        $request = new ReflectionClass(Request::class)->newInstanceWithoutConstructor();
        $request->httpMethod = HTTPRequestMethod::post;
        $request->allHTTPHeaderFields = new Dictionary($headers);
        new ReflectionProperty(Request::class, "parameters")->setValue($request, Dictionary::dictionaryWithArray(json_decode(json_encode($body, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR)));
        return new MCPStatelessRequestValidator()->validate($request, MCPRequestContext::from($request));
    }

    /**
     * @param string $method
     * @param array<string, mixed>|null $meta
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function body(string $method, ?array $meta = null, array $params = []): array
    {
        $meta ??= [MCPProtocolVersionMetaKey => MCPProtocolVersionStateless, MCPClientCapabilitiesMetaKey => new stdClass()];
        return ["jsonrpc" => "2.0", "id" => 1, "method" => $method, "params" => ["_meta" => $meta] + $params];
    }

    /**
     * @param string $method
     * @param string|null $name
     * @return array<string, string>
     */
    private function headers(string $method, ?string $name = null): array
    {
        $headers = [MCPProtocolVersionHeader => MCPProtocolVersionStateless, MCPMethodHeader => $method];
        if ($name !== null) {
            $headers[MCPNameHeader] = $name;
        }
        return $headers;
    }
}
