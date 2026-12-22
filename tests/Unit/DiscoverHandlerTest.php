<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\MCP\DiscoverHandler;
use Sabatier\Service\MCP\InitializeHandler;
use Sabatier\Service\MCP\MCPServerDescription;
use Sabatier\Service\MCP\MethodDispatcher;
use Sabatier\Service\MCP\Response\DiscoverResult;
use Sabatier\Service\MCP\ResourcesListHandler;
use Sabatier\Service\MCP\ResourcesReadHandler;
use Sabatier\Service\MCP\RPCMessage;
use Sabatier\Service\MCP\ToolsCallHandler;
use Sabatier\Service\MCP\ToolsListHandler;

final class DiscoverHandlerTest extends TestCase
{
    /** @throws ReflectionException */
    #[Test]
    public function discoveryDescribesTheServerAndTheStatelessVersions(): void
    {
        $result = new DiscoverHandler($this->description())->handle();

        $this->assertSame(["2026-07-28"], $result->supportedVersions->array);
        $this->assertSame("Use the tools.", $result->instructions);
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

    /**
     * @return MCPServerDescription
     * @throws ReflectionException
     */
    private function description(): MCPServerDescription
    {
        $description = new MCPServerDescription();
        new ReflectionProperty(MCPServerDescription::class, "instructions")->setRawValue($description, "Use the tools.");
        return $description;
    }
}
