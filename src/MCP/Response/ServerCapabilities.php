<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Response;

use JsonSerializable;
use Override;

/** @internal */
final readonly class ServerCapabilities implements JsonSerializable
{
    /**
     * @param ToolsCapability $tools
     * @param ResourcesCapability $resources
     */
    public function __construct(public ToolsCapability $tools, public ResourcesCapability $resources = new ResourcesCapability())
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return ["tools" => $this->tools, "resources" => $this->resources];
    }
}
