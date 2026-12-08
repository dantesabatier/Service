<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Service\MCP\MCPProtocolVersion;
use const Sabatier\Service\MCPProtocolVersionLatestStable;
use const Sabatier\Service\MCPProtocolVersionLegacy;
use const Sabatier\Service\MCPProtocolVersionStable;
use const Sabatier\Service\MCPProtocolVersionStateless;

final class MCPProtocolVersionTest extends TestCase
{
    #[Test]
    public function everyDeclaredVersionIsACase(): void
    {
        foreach ([MCPProtocolVersionLegacy, MCPProtocolVersionStable, MCPProtocolVersionLatestStable, MCPProtocolVersionStateless] as $version) {
            $this->assertSame($version, MCPProtocolVersion::from($version)->value);
        }
    }

    #[Test]
    public function anUnknownVersionIsNoCase(): void
    {
        $this->assertNull(MCPProtocolVersion::tryFrom("1999-01-01"));
    }

    #[Test]
    public function everyHandshakeVersionIsNegotiatedAsItself(): void
    {
        foreach ([MCPProtocolVersionLegacy, MCPProtocolVersionStable, MCPProtocolVersionLatestStable] as $version) {
            $this->assertSame($version, MCPProtocolVersion::negotiated($version)->value);
        }
    }

    #[Test]
    public function anUnknownVersionIsNegotiatedAsTheLatestStable(): void
    {
        $this->assertSame(MCPProtocolVersion::latestStable, MCPProtocolVersion::negotiated("1999-01-01"));
    }

    #[Test]
    public function anAbsentVersionIsNegotiatedAsTheLatestStable(): void
    {
        $this->assertSame(MCPProtocolVersion::latestStable, MCPProtocolVersion::negotiated(null));
    }

    #[Test]
    public function theStatelessRevisionIsNeverNegotiated(): void
    {
        $this->assertSame(MCPProtocolVersion::latestStable, MCPProtocolVersion::negotiated(MCPProtocolVersionStateless));
    }

    #[Test]
    public function onlyTheStatelessRevisionIsStateless(): void
    {
        $this->assertTrue(MCPProtocolVersion::stateless->isStateless());
        $this->assertFalse(MCPProtocolVersion::legacy->isStateless());
        $this->assertFalse(MCPProtocolVersion::stable->isStateless());
        $this->assertFalse(MCPProtocolVersion::latestStable->isStateless());
    }
}
