<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use JsonSerializable;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\MCP\Response\DiscoverResult;
use Sabatier\Service\MCP\Response\ServerCapabilities;
use Sabatier\Service\MCP\Response\ServerInfo;
use Sabatier\Service\MCP\Response\StatelessResult;
use Sabatier\Service\MCP\Response\ToolCallResult;
use Sabatier\Service\MCP\Response\ToolsCapability;
use Sabatier\Service\MCP\Response\ToolsListResult;
use const Sabatier\Service\MCPCacheTTLKey;
use const Sabatier\Service\MCPServerInfoMetaKey;

final class StatelessResultTest extends TestCase
{
    private mixed $originalCacheTTL;

    #[Override]
    protected function setUp(): void
    {
        $this->originalCacheTTL = ProcessInfo::processInfo()->environment[MCPCacheTTLKey];
        unset(ProcessInfo::processInfo()->environment[MCPCacheTTLKey]);
    }

    #[Override]
    protected function tearDown(): void
    {
        ProcessInfo::processInfo()->environment[MCPCacheTTLKey] = $this->originalCacheTTL;
    }

    #[Test]
    public function everyResultIsComplete(): void
    {
        $this->assertSame("complete", $this->serialize($this->toolCall())["resultType"]);
    }

    #[Test]
    public function aResultKeepsItsOwnFields(): void
    {
        $this->assertSame([["type" => "text", "text" => "ok"]], $this->serialize($this->toolCall())["content"]);
    }

    #[Test]
    public function aToolCallIsNotCacheable(): void
    {
        $serialized = $this->serialize($this->toolCall());

        $this->assertArrayNotHasKey("ttlMs", $serialized);
        $this->assertArrayNotHasKey("cacheScope", $serialized);
    }

    #[Test]
    public function aListingIsPrivatelyCacheableForAnHourByDefault(): void
    {
        $serialized = $this->serialize(new ToolsListResult(new ArrayClass()));

        $this->assertSame(3600000, $serialized["ttlMs"]);
        $this->assertSame("private", $serialized["cacheScope"]);
    }

    #[Test]
    public function theCacheLifetimeIsReadFromTheEnvironmentInSeconds(): void
    {
        ProcessInfo::processInfo()->environment[MCPCacheTTLKey] = "60";

        $this->assertSame(60000, $this->serialize(new ToolsListResult(new ArrayClass()))["ttlMs"]);
    }

    #[Test]
    public function aCacheLifetimeOfZeroForbidsReuse(): void
    {
        ProcessInfo::processInfo()->environment[MCPCacheTTLKey] = "0";

        $this->assertSame(0, $this->serialize(new ToolsListResult(new ArrayClass()))["ttlMs"]);
    }

    #[Test]
    public function theServerInfoTravelsInTheMeta(): void
    {
        $this->assertSame(["name" => "Raya", "version" => "2.0.0"], $this->serialize($this->toolCall())["_meta"][MCPServerInfoMetaKey]);
    }

    #[Test]
    public function discoveryCarriesEveryFieldTheRevisionRequires(): void
    {
        $serialized = $this->serialize(new DiscoverResult(new ArrayClass(["2026-07-28"]), new ServerCapabilities(new ToolsCapability(false)), "Use the tools."));

        $this->assertSame(["resultType", "supportedVersions", "capabilities", "instructions", "ttlMs", "cacheScope", "_meta"], Dictionary::dictionaryWithArray($serialized)->keys->array);
    }

    private function toolCall(): ToolCallResult
    {
        return new ToolCallResult(new ArrayClass([new ContentItem("text", "ok")]));
    }

    /**
     * @param JsonSerializable $result
     * @return array<string, mixed>
     */
    private function serialize(JsonSerializable $result): array
    {
        return json_decode(json_encode(new StatelessResult($result, new ServerInfo("Raya", "2.0.0")), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }
}
