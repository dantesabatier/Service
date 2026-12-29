<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use APCUIterator;
use Override;
use Sabatier\Foundation\Dictionary;
use const Sabatier\Service\OAuthGrantTTL;
use const Sabatier\Service\OAuthRefreshTokenGraceTTL;

/**
 * An OAuth store backed by APCu shared memory, visible to every PHP worker of one server.
 *
 * @see OAuthStore
 */
final class APCuOAuthStore implements OAuthStore
{
    private const int removalMargin = 60;

    #[Override]
    public function storeCode(string $key, OAuthAuthorizationCode $code, int $ttl): void
    {
        apcu_store($key, serialize($code), $ttl);
    }

    /** Two requests may read the same code, but only one of them deletes it. */
    #[Override]
    public function takeCode(string $key): ?OAuthAuthorizationCode
    {
        $value = apcu_fetch($key, $success);
        if (!$success || !apcu_delete($key)) {
            return null;
        }
        /** @var OAuthAuthorizationCode */
        return unserialize((string)$value);
    }

    #[Override]
    public function storeGrant(string $key, OAuthGrant $grant, string $tokenHash, int $ttl): void
    {
        apcu_store($key, serialize($grant), $ttl);
        apcu_store("$key:$tokenHash", true, $ttl);
    }

    #[Override]
    public function grant(string $key): ?OAuthGrant
    {
        $value = apcu_fetch($key, $success);
        if (!$success || apcu_exists("$key:removed")) {
            return null;
        }
        /** @var OAuthGrant */
        return unserialize((string)$value);
    }

    #[Override]
    public function grants(string $subject): Dictionary
    {
        /** @var Dictionary<OAuthGrant> $grants */
        $grants = new Dictionary();
        /** @var string $key */
        foreach (new APCUIterator("/^oauth:grant:[0-9a-f]{64}$/") as $key => $_) {
            $grant = $this->grant($key);
            if ($grant?->subject === $subject) {
                $grants[$key] = $grant;
            }
        }
        return $grants;
    }

    /** The entry of a token holds whether it is the current one. A token replaced is written only once, so that presenting it again does not prolong it. */
    #[Override]
    public function rotateGrant(string $key, string $tokenHash, string $newTokenHash, int $ttl): bool
    {
        $grant = $this->grant($key);
        $isCurrent = apcu_fetch("$key:$tokenHash", $success);
        if ($grant === null || !$success) {
            return false;
        }
        if ($isCurrent) {
            apcu_store("$key:$tokenHash", false, OAuthRefreshTokenGraceTTL);
        }
        $this->storeGrant($key, $grant, $newTokenHash, $ttl);
        return true;
    }

    /** APCu extends the life of an entry only by writing it again, so a simultaneous renewal could bring the grant back. The mark outlives anything that renewal writes, and is left only where there was a grant, so that made-up tokens do not fill the memory. */
    #[Override]
    public function removeGrant(string $key): void
    {
        if (apcu_delete($key)) {
            apcu_store("$key:removed", true, OAuthGrantTTL + self::removalMargin);
        }
    }
}
