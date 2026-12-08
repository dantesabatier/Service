<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\ArrayClass;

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

    /** @return ArrayClass<string> */
    public static function statelessValues(): ArrayClass
    {
        return new ArrayClass(self::cases())->filter(fn(self $version): bool => $version->isStateless())->map(fn(self $version): string => $version->value);
    }

    public function isStateless(): bool
    {
        return $this === self::stateless;
    }
}
