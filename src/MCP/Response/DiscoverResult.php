<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Response;

use Override;
use Sabatier\Foundation\ArrayClass;

/** @internal */
final readonly class DiscoverResult implements CacheableResult
{
    /**
     * @param ArrayClass<string> $supportedVersions
     * @param ServerCapabilities $capabilities
     * @param string $instructions
     */
    public function __construct(public ArrayClass $supportedVersions, public ServerCapabilities $capabilities, public string $instructions)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return ["supportedVersions" => $this->supportedVersions, "capabilities" => $this->capabilities, "instructions" => $this->instructions];
    }
}
