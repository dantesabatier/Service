<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Service\MCP\DiscoverHandler;
use Sabatier\Service\MCP\InitializeHandler;
use Sabatier\Service\MCP\JSONRPCError;
use Sabatier\Service\MCP\MethodDispatcher;
use Sabatier\Service\MCP\ResourcesListHandler;
use Sabatier\Service\MCP\ResourcesReadHandler;
use Sabatier\Service\MCP\RPCMessage;
use Sabatier\Service\MCP\ToolsCallHandler;
use Sabatier\Service\MCP\ToolsListHandler;
use const Sabatier\Foundation\LocalizedFailureReasonErrorKey;
use const Sabatier\Service\MCP\JSONRPCErrorCodeMethodNotFound;

final class MethodDispatcherTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function acknowledgedMethodProvider(): iterable
    {
        yield "ping" => ["ping"];
        yield "the initialized notification" => ["notifications/initialized"];
    }

    /**
     * @param string $method
     * @throws ReflectionException
     */
    #[Test]
    #[DataProvider("acknowledgedMethodProvider")]
    public function aMethodThatOnlyNeedsAcknowledgingAnswersWithNothing(string $method): void
    {
        $this->assertNull($this->dispatcher()->dispatch($this->message($method)));
    }

    /** @throws ReflectionException */
    #[Test]
    public function anUnknownMethodIsAnsweredWithAJSONRPCError(): void
    {
        $result = $this->dispatcher()->dispatch($this->message("tools/destroy"));
        $this->assertInstanceOf(JSONRPCError::class, $result);
        $this->assertSame(JSONRPCErrorCodeMethodNotFound, $result->code);
    }

    /** @throws ReflectionException */
    #[Test]
    public function theErrorNamesTheMethodThatWasNotFound(): void
    {
        /** @var JSONRPCError $result */
        $result = $this->dispatcher()->dispatch($this->message("tools/destroy"));
        $this->assertStringContainsString("tools/destroy", (string)$result->userInfo[LocalizedFailureReasonErrorKey]);
    }

    /** @throws ReflectionException */
    #[Test]
    public function anEmptyMethodIsNotMistakenForAKnownOne(): void
    {
        $this->assertInstanceOf(JSONRPCError::class, $this->dispatcher()->dispatch($this->message("")));
    }

    /** @throws ReflectionException */
    #[Test]
    public function theMethodIsMatchedExactly(): void
    {
        $this->assertInstanceOf(JSONRPCError::class, $this->dispatcher()->dispatch($this->message("Ping")));
        $this->assertInstanceOf(JSONRPCError::class, $this->dispatcher()->dispatch($this->message("ping ")));
    }

    /** @throws ReflectionException */
    #[Test]
    public function aHandshakeEraUnknownMethodKeepsTheTransportStatus(): void
    {
        /** @var JSONRPCError $result */
        $result = $this->dispatcher()->dispatch($this->message("tools/destroy"));
        $this->assertNull($result->statusCode);
    }

    /** @throws ReflectionException */
    #[Test]
    public function aStatelessUnknownMethodIsNotFound(): void
    {
        /** @var JSONRPCError $result */
        $result = $this->dispatcher(isStateless: true)->dispatch($this->message("tools/destroy"));
        $this->assertSame(JSONRPCErrorCodeMethodNotFound, $result->code);
        $this->assertSame(HTTPStatusCode::notFound, $result->statusCode);
    }

    /** @return iterable<string, array{string}> */
    public static function handshakeLifecycleMethodProvider(): iterable
    {
        yield "initialize" => ["initialize"];
        yield "ping" => ["ping"];
        yield "the initialized notification" => ["notifications/initialized"];
    }

    /**
     * @param string $method
     * @throws ReflectionException
     */
    #[Test]
    #[DataProvider("handshakeLifecycleMethodProvider")]
    public function theStatelessRevisionHasNoHandshakeLifecycle(string $method): void
    {
        /** @var JSONRPCError $result */
        $result = $this->dispatcher(isStateless: true)->dispatch($this->message($method));
        $this->assertInstanceOf(JSONRPCError::class, $result);
        $this->assertSame(HTTPStatusCode::notFound, $result->statusCode);
    }

    private function message(string $method): RPCMessage
    {
        return new RPCMessage(1, $method, new Dictionary());
    }

    /**
     * @param bool $isStateless
     * @return MethodDispatcher
     * @throws ReflectionException
     */
    private function dispatcher(bool $isStateless = false): MethodDispatcher
    {
        return new MethodDispatcher(
            new ReflectionClass(InitializeHandler::class)->newInstanceWithoutConstructor(),
            new ReflectionClass(ToolsListHandler::class)->newInstanceWithoutConstructor(),
            new ReflectionClass(ToolsCallHandler::class)->newInstanceWithoutConstructor(),
            new ReflectionClass(ResourcesListHandler::class)->newInstanceWithoutConstructor(),
            new ReflectionClass(ResourcesReadHandler::class)->newInstanceWithoutConstructor(),
            new ReflectionClass(DiscoverHandler::class)->newInstanceWithoutConstructor(),
            $isStateless
        );
    }
}
