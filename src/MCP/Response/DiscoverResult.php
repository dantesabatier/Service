<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Response;

use JsonSerializable;
use Override;
use Sabatier\Foundation\ArrayClass;
use const Sabatier\Service\MCPServerInfoMetaKey;

/** @internal */
final readonly class DiscoverResult implements JsonSerializable
{
    /**
     * @param ArrayClass<string> $supportedVersions
     * @param ServerCapabilities $capabilities
     * @param string $instructions
     * @param ServerInfo $serverInfo
     * @param int $ttlMs
     * @param string $cacheScope
     */
    public function __construct(public ArrayClass $supportedVersions, public ServerCapabilities $capabilities, public string $instructions, public ServerInfo $serverInfo, public int $ttlMs, public string $cacheScope)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return ["supportedVersions" => $this->supportedVersions, "capabilities" => $this->capabilities, "instructions" => $this->instructions, "ttlMs" => $this->ttlMs, "cacheScope" => $this->cacheScope, "_meta" => [MCPServerInfoMetaKey => $this->serverInfo]];
    }
}
