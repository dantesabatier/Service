<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Override;
use Sabatier\Foundation\Dictionary;
use const Sabatier\Service\OAuthRefreshTokenGraceTTL;

/**
 * A per-process, in-memory OAuth store intended for tests.
 *
 * @see OAuthStore
 */
final class InMemoryOAuthStore implements OAuthStore
{
    /** @var array<string, array{code: OAuthAuthorizationCode, expiresAt: int}> */
    private static array $codes = [];
    /** @var array<string, array{grant: OAuthGrant, tokens: array<string, int>, expiresAt: int}> */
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
        self::$grants[$key] = ["grant" => $grant, "tokens" => [...self::$grants[$key]["tokens"] ?? [], $tokenHash => time() + $ttl], "expiresAt" => time() + $ttl];
    }

    #[Override]
    public function grant(string $key): ?OAuthGrant
    {
        $entry = self::$grants[$key] ?? null;
        return $entry !== null && $entry["expiresAt"] > time() ? $entry["grant"] : null;
    }

    #[Override]
    public function grants(string $subject): Dictionary
    {
        return new Dictionary(self::$grants)->filter(fn(array $entry, string $key): bool => $entry["grant"]->subject === $subject && $this->grant($key) !== null)->mapValues(fn(array $entry): OAuthGrant => $entry["grant"]);
    }

    #[Override]
    public function rotateGrant(string $key, string $tokenHash, string $newTokenHash, int $ttl): bool
    {
        $grant = $this->grant($key);
        $expiresAt = self::$grants[$key]["tokens"][$tokenHash] ?? 0;
        if ($grant === null || $expiresAt <= time()) {
            return false;
        }
        self::$grants[$key]["tokens"][$tokenHash] = min($expiresAt, time() + OAuthRefreshTokenGraceTTL);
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
