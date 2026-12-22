<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Response;

use JsonSerializable;
use Override;

/** @internal */
final readonly class ToolsCapability implements JsonSerializable
{
    /** @param bool $listChanged */
    public function __construct(public bool $listChanged)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return ["listChanged" => $this->listChanged];
    }
}
