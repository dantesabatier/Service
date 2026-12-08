<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Service\MCP\DiscoverHandler;
use Sabatier\Service\MCP\InitializeHandler;
use Sabatier\Service\MCP\MCPCacheHint;
use Sabatier\Service\MCP\MCPServerDescription;
use Sabatier\Service\MCP\MethodDispatcher;
use Sabatier\Service\MCP\Response\DiscoverResult;
use Sabatier\Service\MCP\Response\ServerInfo;
use Sabatier\Service\MCP\ResourcesListHandler;
use Sabatier\Service\MCP\ResourcesReadHandler;
use Sabatier\Service\MCP\RPCMessage;
use Sabatier\Service\MCP\ToolsCallHandler;
use Sabatier\Service\MCP\ToolsListHandler;
use const Sabatier\Service\MCPCacheTTLKey;
use const Sabatier\Service\MCPServerInfoMetaKey;

final class DiscoverHandlerTest extends TestCase
{
    private mixed $originalCacheTTL;

    #[Override]
    protected function setUp(): void
    {
        $this->originalCacheTTL = ProcessInfo::processInfo()->environment[MCPCacheTTLKey];
    }

    #[Override]
    protected function tearDown(): void
    {
        ProcessInfo::processInfo()->environment[MCPCacheTTLKey] = $this->originalCacheTTL;
    }

    /** @throws ReflectionException */
    #[Test]
    public function discoveryDescribesTheServerAndTheStatelessVersions(): void
    {
        $result = $this->discover();

        $this->assertSame(["2026-07-28"], $result->supportedVersions->array);
        $this->assertSame("Use the tools.", $result->instructions);
        $this->assertSame("Raya", $result->serverInfo->name);
    }

    /** @throws ReflectionException */
    #[Test]
    public function discoveryIsPrivatelyCacheableForAnHourByDefault(): void
    {
        unset(ProcessInfo::processInfo()->environment[MCPCacheTTLKey]);

        $result = $this->discover();

        $this->assertSame(3600000, $result->ttlMs);
        $this->assertSame("private", $result->cacheScope);
    }

    /** @throws ReflectionException */
    #[Test]
    public function theCacheLifetimeIsReadFromTheEnvironmentInSeconds(): void
    {
        ProcessInfo::processInfo()->environment[MCPCacheTTLKey] = "60";

        $this->assertSame(60000, $this->discover()->ttlMs);
    }

    /** @throws ReflectionException */
    #[Test]
    public function theServerInfoTravelsInTheResultMeta(): void
    {
        $serialized = json_decode(json_encode($this->discover(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(["name" => "Raya", "version" => "2.0.0"], $serialized["_meta"][MCPServerInfoMetaKey]);
        $this->assertArrayNotHasKey("serverInfo", $serialized);
        $this->assertSame(["supportedVersions", "capabilities", "instructions", "ttlMs", "cacheScope", "_meta"], Dictionary::dictionaryWithArray($serialized)->keys->array);
    }

    /** @throws ReflectionException */
    #[Test]
    public function theDispatcherRoutesDiscoveryToItsHandler(): void
    {
        $dispatcher = new MethodDispatcher(
            new ReflectionClass(InitializeHandler::class)->newInstanceWithoutConstructor(),
            new ReflectionClass(ToolsListHandler::class)->newInstanceWithoutConstructor(),
            new ReflectionClass(ToolsCallHandler::class)->newInstanceWithoutConstructor(),
            new ReflectionClass(ResourcesListHandler::class)->newInstanceWithoutConstructor(),
            new ReflectionClass(ResourcesReadHandler::class)->newInstanceWithoutConstructor(),
            new DiscoverHandler($this->description())
        );

        $this->assertInstanceOf(DiscoverResult::class, $dispatcher->dispatch(new RPCMessage(1, "server/discover", new Dictionary())));
    }

    /** @throws ReflectionException */
    private function discover(): DiscoverResult
    {
        return new DiscoverHandler($this->description(), new MCPCacheHint())->handle();
    }

    /** @throws ReflectionException */
    private function description(): MCPServerDescription
    {
        $description = new MCPServerDescription();
        new ReflectionProperty(MCPServerDescription::class, "instructions")->setRawValue($description, "Use the tools.");
        new ReflectionProperty(MCPServerDescription::class, "serverInfo")->setRawValue($description, new ServerInfo("Raya", "2.0.0"));
        return $description;
    }
}
