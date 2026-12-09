<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Service\MCP\Response\DiscoverResult;

/** @internal */
final readonly class DiscoverHandler
{
    /** @param MCPServerDescription $description */
    public function __construct(private MCPServerDescription $description = new MCPServerDescription())
    {
    }

    public function handle(): DiscoverResult
    {
        return new DiscoverResult(MCPProtocolVersion::statelessValues(), $this->description->capabilities, $this->description->instructions);
    }
}
