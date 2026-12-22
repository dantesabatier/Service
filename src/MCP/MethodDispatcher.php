<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Throwable;
use const Sabatier\Foundation\LocalizedFailureReasonErrorKey;

/** @internal */
final readonly class MethodDispatcher
{
    /**
     * @param InitializeHandler $initialize
     * @param ToolsListHandler $toolsList
     * @param ToolsCallHandler $toolsCall
     * @param ResourcesListHandler $resourcesList
     * @param ResourcesReadHandler $resourcesRead
     * @param DiscoverHandler $discover
     * @param bool $isStateless
     */
    public function __construct(private InitializeHandler $initialize, private ToolsListHandler $toolsList, private ToolsCallHandler $toolsCall, private ResourcesListHandler $resourcesList, private ResourcesReadHandler $resourcesRead, private DiscoverHandler $discover = new DiscoverHandler(), private bool $isStateless = false)
    {
    }

    /**
     * @param RPCMessage $message
     * @return mixed
     * @throws Throwable
     */
    public function dispatch(RPCMessage $message): mixed
    {
        return match (MCPMethod::tryFrom($message->method)) {
            MCPMethod::initialize => $this->isStateless ? $this->methodNotFound($message) : $this->initialize->handle($message),
            MCPMethod::serverDiscover => $this->discover->handle(),
            MCPMethod::toolsList => $this->toolsList->handle($message),
            MCPMethod::toolsCall => $this->toolsCall->handle($message),
            MCPMethod::resourcesList => $this->resourcesList->handle($message),
            MCPMethod::resourcesRead => $this->resourcesRead->handle($message),
            MCPMethod::ping, MCPMethod::initialized => $this->isStateless ? $this->methodNotFound($message) : null,
            null => $this->methodNotFound($message)
        };
    }

    private function methodNotFound(RPCMessage $message): JSONRPCError
    {
        return new JSONRPCError(JSONRPCErrorDomain, JSONRPCErrorCodeMethodNotFound, new Dictionary([LocalizedFailureReasonErrorKey => "Method not found: $message->method"]), statusCode: $this->isStateless ? HTTPStatusCode::notFound : null);
    }
}
