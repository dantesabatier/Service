<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Service\MCP\Response\DiscoverResult;

/** @internal */
final readonly class DiscoverHandler
{
    public function __construct(private MCPServerDescription $description = new MCPServerDescription(), private MCPCacheHint $cacheHint = new MCPCacheHint())
    {
    }

    public function handle(): DiscoverResult
    {
        return new DiscoverResult(MCPProtocolVersion::statelessValues(), $this->description->capabilities, $this->description->instructions, $this->description->serverInfo, $this->cacheHint->timeToLive, MCPCacheHint::scope);
    }
}
