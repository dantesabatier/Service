<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use const Sabatier\Foundation\LocalizedFailureReasonErrorKey;

/** @internal */
final readonly class MethodDispatcher
{
    public function __construct(private InitializeHandler $initialize, private ToolsListHandler $toolsList, private ToolsCallHandler $toolsCall, private ResourcesListHandler $resourcesList, private ResourcesReadHandler $resourcesRead, private DiscoverHandler $discover = new DiscoverHandler(), private bool $isStateless = false)
    {
    }

    public function dispatch(RPCMessage $message): mixed
    {
        return match ($message->method) {
            "initialize" => $this->initialize->handle($message),
            "server/discover" => $this->discover->handle(),
            "tools/list" => $this->toolsList->handle($message),
            "tools/call" => $this->toolsCall->handle($message),
            "resources/list" => $this->resourcesList->handle($message),
            "resources/read" => $this->resourcesRead->handle($message),
            "ping", "notifications/initialized" => $this->isStateless ? $this->methodNotFound($message) : null,
            default => $this->methodNotFound($message)
        };
    }

    private function methodNotFound(RPCMessage $message): JSONRPCError
    {
        return new JSONRPCError(JSONRPCErrorDomain, JSONRPCErrorCodeMethodNotFound, new Dictionary([LocalizedFailureReasonErrorKey => "Method not found: $message->method"]), statusCode: $this->isStateless ? HTTPStatusCode::notFound : null);
    }
}
