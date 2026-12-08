<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Response;

use Override;
use Sabatier\Foundation\ArrayClass;

/** @internal */
final readonly class ToolsListResult implements CacheableResult
{
    /** @param ArrayClass<ToolDescriptor> $tools */
    public function __construct(public ArrayClass $tools)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return ["tools" => $this->tools];
    }
}
