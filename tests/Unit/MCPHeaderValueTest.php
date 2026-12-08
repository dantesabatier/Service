<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Service\MCP\MCPHeaderValue;

final class MCPHeaderValueTest extends TestCase
{
    #[Test]
    public function aPlainASCIIValueIsSentAsItIs(): void
    {
        $this->assertSame("ui://dashboard", new MCPHeaderValue("ui://dashboard")->encoded);
    }

    #[Test]
    public function aValueOutsidePrintableASCIIIsEncoded(): void
    {
        $this->assertSame("=?base64?Y2Fmw6k=?=", new MCPHeaderValue("café")->encoded);
    }

    #[Test]
    public function aValueAHeaderWouldTrimIsEncoded(): void
    {
        $this->assertSame("=?base64?IHNlYXJjaA==?=", new MCPHeaderValue(" search")->encoded);
    }

    #[Test]
    public function aPlainValueThatLooksEncodedIsEncodedToo(): void
    {
        $encoded = new MCPHeaderValue("=?base64?abc?=")->encoded;

        $this->assertNotSame("=?base64?abc?=", $encoded);
        $this->assertSame("=?base64?abc?=", new MCPHeaderValue($encoded)->decoded);
    }

    #[Test]
    public function anEncodedValueDecodesToTheOriginal(): void
    {
        $this->assertSame("café", new MCPHeaderValue(new MCPHeaderValue("café")->encoded)->decoded);
    }

    #[Test]
    public function aPlainValueDecodesToItself(): void
    {
        $this->assertSame("tools/call", new MCPHeaderValue("tools/call")->decoded);
    }

    #[Test]
    public function anUndecodableValueDecodesToNothing(): void
    {
        $this->assertNull(new MCPHeaderValue("=?base64?not base64!?=")->decoded);
    }
}
