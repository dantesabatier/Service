<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Service\OAuth\OAuthClient;

final class OAuthClientTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function redirectURIs(): array
    {
        return [
            "registered" => ["https://claude.ai/api/mcp/auth_callback", true],
            "registered, with something added" => ["https://claude.ai/api/mcp/auth_callback/x", false],
            "registered, with a query added" => ["https://claude.ai/api/mcp/auth_callback?x=1", false],
            "registered, on another port" => ["https://claude.ai:8443/api/mcp/auth_callback", false],
            "registered without TLS" => ["http://claude.ai/api/mcp/auth_callback", false],
            "this device, without a port" => ["http://localhost/callback", true],
            "this device, on any port" => ["http://localhost:3118/callback", true],
            "this device by its address" => ["http://127.0.0.1:61234/callback", true],
            "this device by its IPv6 address" => ["http://[::1]:3118/callback", true],
            "this device, at another path" => ["http://localhost:3118/other", false],
            "this device over TLS" => ["https://localhost:3118/callback", false],
            "another host that begins the same" => ["http://localhost.evil.example/callback", false],
            "this device as the user of another host" => ["http://localhost:3118@evil.example/callback", false],
            "this device as a user" => ["http://ana@localhost:3118/callback", false],
            "this device, on port 0" => ["http://localhost:0/callback", false],
            "this device, with a query added" => ["http://localhost:3118/callback?x=1", false],
            "this device, with another slash" => ["http://localhost:3118//callback", false],
            "a fragment" => ["http://localhost:3118/callback#x", false],
            "a line break" => ["http://localhost:3118/callback\n", false],
            "a scheme of its own, though registered" => ["claude://callback", false],
            "another host without TLS, though registered" => ["http://example.com/callback", false],
            "nothing" => ["", false],
        ];
    }

    #[Test]
    #[DataProvider("redirectURIs")]
    public function aClientReturnsOnlyToItsOwnAddresses(string $redirectURI, bool $isAllowed): void
    {
        $client = new OAuthClient("https://claude.ai/client.json", "Claude", new ArrayClass(["https://claude.ai/api/mcp/auth_callback", "http://localhost/callback", "http://127.0.0.1/callback", "http://[::1]/callback", "claude://callback", "http://example.com/callback"]));
        $this->assertSame($isAllowed, $client->allows($redirectURI));
    }
}
