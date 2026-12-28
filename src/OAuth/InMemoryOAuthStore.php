<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Override;

/**
 * A per-process, in-memory OAuth store intended for tests.
 *
 * @see OAuthStore
 */
final class InMemoryOAuthStore implements OAuthStore
{
    /** @var array<string, array{code: OAuthAuthorizationCode, expiresAt: int}> */
    private static array $codes = [];
    /** @var array<string, array{grant: OAuthGrant, tokenHash: string, expiresAt: int}> */
    private static array $grants = [];

    #[Override]
    public function storeCode(string $key, OAuthAuthorizationCode $code, int $ttl): void
    {
        self::$codes[$key] = ["code" => $code, "expiresAt" => time() + $ttl];
    }

    #[Override]
    public function takeCode(string $key): ?OAuthAuthorizationCode
    {
        $entry = self::$codes[$key] ?? null;
        unset(self::$codes[$key]);
        return $entry !== null && $entry["expiresAt"] > time() ? $entry["code"] : null;
    }

    #[Override]
    public function storeGrant(string $key, OAuthGrant $grant, string $tokenHash, int $ttl): void
    {
        self::$grants[$key] = ["grant" => $grant, "tokenHash" => $tokenHash, "expiresAt" => time() + $ttl];
    }

    #[Override]
    public function grant(string $key): ?OAuthGrant
    {
        $entry = self::$grants[$key] ?? null;
        return $entry !== null && $entry["expiresAt"] > time() ? $entry["grant"] : null;
    }

    #[Override]
    public function rotateGrant(string $key, string $tokenHash, string $newTokenHash, int $ttl): bool
    {
        $grant = $this->grant($key);
        if ($grant === null || self::$grants[$key]["tokenHash"] !== $tokenHash) {
            return false;
        }
        $this->storeGrant($key, $grant, $newTokenHash, $ttl);
        return true;
    }

    #[Override]
    public function removeGrant(string $key): void
    {
        unset(self::$grants[$key]);
    }

    /** Discards everything stored. */
    public static function reset(): void
    {
        self::$codes = [];
        self::$grants = [];
    }
}
