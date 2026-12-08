<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\Number;
use Sabatier\Foundation\ProcessInfo;
use const Sabatier\Service\MCPCacheTTLDefault;
use const Sabatier\Service\MCPCacheTTLKey;

/** @internal */
final class MCPCacheHint
{
    public const string scope = "private";

    public int $timeToLive {
        get => new Number((string)(ProcessInfo::processInfo()->environment[MCPCacheTTLKey] ?: MCPCacheTTLDefault))->intValue * 1000;
    }
}
