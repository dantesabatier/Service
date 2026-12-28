<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Exception;
use Override;
use PHPUnit\Framework\Attributes\Test;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Service\Application;
use Sabatier\Service\InMemoryMCPSessionStore;
use Sabatier\Service\MCP\MCPSessionKey;
use Sabatier\Service\MCPResponder;
use Sabatier\Service\MCPSession;
use Sabatier\Service\MethodNotAllowedException;
use Sabatier\Service\Response;
use const Sabatier\Service\MCPProtocolVersionLatestStable;
use const Sabatier\Service\MCPSessionHeader;

final class MCPResponderTest extends OAuthResponderTestCase
{
    private const string identifier = "session-under-test";

    /** @throws Exception */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        InMemoryMCPSessionStore::reset();
        Application::shared()->mcpSessionStore = new InMemoryMCPSessionStore();
        $key = new MCPSessionKey();
        Application::shared()->mcpSessionStore->store($key->key("", self::identifier), new MCPSession("", MCPProtocolVersionLatestStable), $key->timeToLive);
    }

    #[Override]
    protected function tearDown(): void
    {
        InMemoryMCPSessionStore::reset();
        parent::tearDown();
    }

    #[Test]
    public function aNotificationIsAcceptedWithoutABody(): void
    {
        $response = $this->send(HTTPRequestMethod::post, ["jsonrpc" => "2.0", "method" => "notifications/initialized"]);
        $this->assertSame(HTTPStatusCode::accepted, $response->statusCode);
        $this->assertNull($response->body);
        $this->assertNull($response->allHeaderFields["Content-Type"]);
    }

    #[Test]
    public function aRequestIsAnsweredInItsEnvelope(): void
    {
        $response = $this->send(HTTPRequestMethod::post, ["jsonrpc" => "2.0", "id" => 7, "method" => "unknown"]);
        $this->assertSame(HTTPStatusCode::ok, $response->statusCode);
        $this->assertStringStartsWith("{\"jsonrpc\":\"2.0\",\"id\":7,\"error\":", (string)$response->body);
    }

    #[Test]
    public function endingTheSessionHasNoBody(): void
    {
        $response = $this->send(HTTPRequestMethod::delete);
        $this->assertSame(HTTPStatusCode::noContent, $response->statusCode);
        $this->assertNull($response->body);
        $this->assertNull(Application::shared()->mcpSessionStore->get(new MCPSessionKey()->key("", self::identifier)));
    }

    #[Test]
    public function noEventStreamIsOffered(): void
    {
        $this->expectException(MethodNotAllowedException::class);
        $this->send(HTTPRequestMethod::get);
    }

    /**
     * @param string $method
     * @param array<string, mixed> $message
     * @return Response
     */
    private function send(string $method, array $message = []): Response
    {
        $this->request($method, "/mcp");
        $responder = new MCPResponder();
        $responder->request->setValueForHttpHeaderField(self::identifier, MCPSessionHeader);
        $responder->request->setValueForHttpHeaderField("application/json", "Content-Type");
        $responder->request->httpBody = $message === [] ? null : (string)json_encode($message);
        return $responder->response;
    }
}
