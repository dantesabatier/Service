<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\MCP\MCPProtocolVersion;
use Sabatier\Service\MCP\MCPRequestContext;
use stdClass;
use const Sabatier\Service\MCPClientCapabilitiesMetaKey;
use const Sabatier\Service\MCPClientInfoMetaKey;
use const Sabatier\Service\MCPProtocolVersionLatestStable;
use const Sabatier\Service\MCPProtocolVersionMetaKey;
use const Sabatier\Service\MCPProtocolVersionStateless;

final class MCPRequestContextTest extends TestCase
{
    #[Test]
    public function aRequestStatingItsVersionInMetaIsStateless(): void
    {
        $context = new MCPRequestContext($this->parameters([
            MCPProtocolVersionMetaKey => MCPProtocolVersionStateless,
            MCPClientCapabilitiesMetaKey => new stdClass(),
            MCPClientInfoMetaKey => ["name" => "probe", "version" => "1.0"],
        ]));

        $this->assertTrue($context->isStateless);
        $this->assertSame(MCPProtocolVersionStateless, $context->protocolVersion);
        $this->assertInstanceOf(Dictionary::class, $context->clientCapabilities);
        $this->assertTrue($context->clientCapabilities->isEmpty);
        $this->assertSame("probe", $context->clientInfo?->valueForKey("name"));
    }

    #[Test]
    public function aRequestStatingAnUnsupportedVersionInMetaIsStillStateless(): void
    {
        $context = new MCPRequestContext($this->parameters([MCPProtocolVersionMetaKey => "2099-01-01"]));

        $this->assertTrue($context->isStateless);
        $this->assertSame("2099-01-01", $context->protocolVersion);
        $this->assertNull($context->clientCapabilities);
        $this->assertNull($context->clientInfo);
    }

    #[Test]
    public function aStatelessHeaderMarksARequestWithoutMetaAsStateless(): void
    {
        $context = new MCPRequestContext(Dictionary::dictionaryWithArray(["jsonrpc" => "2.0", "id" => 1, "method" => "tools/list"]), MCPProtocolVersionStateless);

        $this->assertTrue($context->isStateless);
        $this->assertNull($context->protocolVersion);
    }

    #[Test]
    public function aHandshakeRequestIsNotStateless(): void
    {
        $parameters = Dictionary::dictionaryWithArray(["jsonrpc" => "2.0", "id" => 1, "method" => "initialize", "params" => ["protocolVersion" => MCPProtocolVersionLatestStable]]);

        $this->assertFalse(new MCPRequestContext($parameters)->isStateless);
        $this->assertFalse(new MCPRequestContext($parameters, MCPProtocolVersionLatestStable)->isStateless);
    }

    #[Test]
    public function paramsThatAreNotAnObjectCarryNoMeta(): void
    {
        $context = new MCPRequestContext(Dictionary::dictionaryWithArray(["jsonrpc" => "2.0", "id" => 1, "method" => "tools/list", "params" => "oops"]));

        $this->assertFalse($context->isStateless);
        $this->assertNull($context->protocolVersion);
    }

    #[Test]
    public function initializeNeverNegotiatesTheStatelessRevision(): void
    {
        $this->assertFalse(MCPProtocolVersion::supported()->containsElement(MCPProtocolVersionStateless));
        $this->assertSame(MCPProtocolVersionLatestStable, MCPProtocolVersion::negotiate(MCPProtocolVersionStateless));
    }

    /** @param array<string, mixed> $meta */
    private function parameters(array $meta): Dictionary
    {
        return Dictionary::dictionaryWithArray(json_decode(json_encode(["jsonrpc" => "2.0", "id" => 1, "method" => "tools/list", "params" => ["_meta" => $meta]], JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR));
    }
}
