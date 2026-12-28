<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Networking\HTTPURLResponse;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\URL;
use Sabatier\Service\BadRequestException;
use Sabatier\Service\OAuth\OAuthClientResolver;
use Sabatier\Service\OAuth\OAuthClientURLProtocol;

final class OAuthClientResolverTest extends TestCase
{
    private const string identifier = "https://claude.ai/oauth/client.json";

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        OAuthClientDocumentProtocol::$statusCode = HTTPStatusCode::ok;
        OAuthClientDocumentProtocol::$body = $this->document();
        OAuthClientDocumentProtocol::$requestCount = 0;
    }

    #[Test]
    public function aClientIsReadFromTheDocumentAtItsAddress(): void
    {
        $client = $this->resolver()->resolve(self::identifier);
        $this->assertSame(self::identifier, $client->identifier);
        $this->assertSame("Claude Code", $client->name);
        $this->assertSame("claude.ai", $client->host);
        $this->assertSame(["http://localhost/callback"], $client->redirectURIs->array);
    }

    #[Test]
    public function aClientWithoutANameGoesByItsHost(): void
    {
        OAuthClientDocumentProtocol::$body = $this->document(["client_name" => " "]);
        $this->assertSame("claude.ai", $this->resolver()->resolve(self::identifier)->name);
    }

    #[Test]
    public function redirectURIsThatAreNotTextAreLeftOut(): void
    {
        OAuthClientDocumentProtocol::$body = $this->document(["redirect_uris" => [["x"], 4, "https://claude.ai/callback"]]);
        $this->assertSame(["https://claude.ai/callback"], $this->resolver()->resolve(self::identifier)->redirectURIs->array);
    }

    /** @return array<string, array{string}> */
    public static function refusedIdentifiers(): array
    {
        return [
            "nothing" => [""],
            "a name" => ["claude"],
            "plain HTTP" => ["http://claude.ai/oauth/client.json"],
            "no path" => ["https://claude.ai"],
            "the root" => ["https://claude.ai/"],
            "a host that was not allowed" => ["https://evil.example/oauth/client.json"],
            "a host that ends like an allowed one" => ["https://notclaude.ai/oauth/client.json"],
            "a host that begins like an allowed one" => ["https://claude.ai.evil.example/client.json"],
            "an allowed host as the user" => ["https://claude.ai@evil.example/client.json"],
            "another port" => ["https://claude.ai:8443/oauth/client.json"],
            "a fragment" => ["https://claude.ai/oauth/client.json#x"],
            "a query" => ["https://claude.ai/redirect?to=https://evil.example"],
            "a path that goes up" => ["https://claude.ai/oauth/../client.json"],
            "a line break" => ["https://claude.ai/oauth/client.json\n"],
        ];
    }

    #[Test]
    #[DataProvider("refusedIdentifiers")]
    public function anAddressThatIsNotAcceptedIsNeverRequested(string $identifier): void
    {
        try {
            $this->resolver()->resolve($identifier);
            $this->fail("The address was accepted.");
        } catch (BadRequestException) {
            $this->assertSame(0, OAuthClientDocumentProtocol::$requestCount);
        }
    }

    /** @return array<string, array{int, string}> */
    public static function refusedDocuments(): array
    {
        return [
            "an error" => [HTTPStatusCode::notFound, self::document()],
            "a redirection" => [HTTPStatusCode::found, self::document()],
            "something other than JSON" => [HTTPStatusCode::ok, "<html></html>"],
            "a JSON value" => [HTTPStatusCode::ok, "\"text\""],
            "the document of another client" => [HTTPStatusCode::ok, self::document(["client_id" => "https://claude.ai/oauth/other.json"])],
            "no addresses to return to" => [HTTPStatusCode::ok, self::document(["redirect_uris" => null])],
            "a document that is too long" => [HTTPStatusCode::ok, self::document(["padding" => str_repeat("x", 6000)])],
        ];
    }

    #[Test]
    #[DataProvider("refusedDocuments")]
    public function aDocumentThatDoesNotDescribeTheClientIsRefused(int $statusCode, string $body): void
    {
        OAuthClientDocumentProtocol::$statusCode = $statusCode;
        OAuthClientDocumentProtocol::$body = $body;
        $this->expectException(BadRequestException::class);
        $this->resolver()->resolve(self::identifier);
    }

    /** @throws ReflectionException */
    #[Test]
    public function aRedirectionIsNotFollowed(): void
    {
        $url = new URL(self::identifier);
        $response = new HTTPURLResponse($url, HTTPStatusCode::found, headerFields: new Dictionary(["Location" => "http://127.0.0.1/admin"]));
        $this->assertNull(new ReflectionClass(OAuthClientURLProtocol::class)->newInstanceWithoutConstructor()->redirectRequest(new URLRequest($url), $response));
    }

    /**
     * @param array<string, mixed> $values
     * @return string
     */
    private static function document(array $values = []): string
    {
        return (string)json_encode([...["client_id" => self::identifier, "client_name" => "Claude Code", "redirect_uris" => ["http://localhost/callback"]], ...$values]);
    }

    private function resolver(): OAuthClientResolver
    {
        return new OAuthClientResolver(new Set(["claude.ai"]), OAuthClientDocumentProtocol::class);
    }
}
