<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

/** @internal */
enum MCPProtocolVersion: string
{
    case legacy = "2025-03-26";
    case stable = "2025-06-18";
    case latestStable = "2025-11-25";
    case stateless = "2026-07-28";

    public static function negotiated(?string $requested): self
    {
        $version = self::tryFrom((string)$requested);
        return $version !== null && !$version->isStateless() ? $version : self::latestStable;
    }

    public function isStateless(): bool
    {
        return $this === self::stateless;
    }
}
