<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

/**
 * The JSON-RPC method names the MCP endpoint answers.
 *
 * @internal
 */
enum MCPMethod: string
{
    case initialize = "initialize";
    case ping = "ping";
    case initialized = "notifications/initialized";
    case toolsList = "tools/list";
    case toolsCall = "tools/call";
    case resourcesList = "resources/list";
    case resourcesRead = "resources/read";
    case serverDiscover = "server/discover";

    /**
     * Returns whether the method may be invoked before a session exists.
     *
     * The handshake itself cannot carry a session, since the server issues it in reply.
     * Ping is exempt because the specification allows it before initialization completes.
     */
    public function isAllowedWithoutSession(): bool
    {
        return $this === self::initialize || $this === self::ping;
    }
}
