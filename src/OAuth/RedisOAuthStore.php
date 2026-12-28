<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Override;
use Redis;
use Sabatier\Service\Application;

/**
 * A Redis-backed OAuth store, shared by every server.
 *
 * Connected clients survive a restart of the application, and one of Redis when it persists its data.
 *
 * Requires the `ext-redis` PHP extension.
 *
 * <code>
 * Application::shared()->oauthStore = new RedisOAuthStore();
 * </code>
 *
 * @see OAuthStore
 * @see Application::$oauthStore
 */
final readonly class RedisOAuthStore implements OAuthStore
{
    private Redis $redis;

    /**
     * @param string $host The Redis server host.
     * @param int $port The Redis server port.
     */
    public function __construct(string $host = "127.0.0.1", int $port = 6379)
    {
        $this->redis = new Redis();
        $this->redis->pconnect($host, $port);
    }

    #[Override]
    public function storeCode(string $key, OAuthAuthorizationCode $code, int $ttl): void
    {
        $this->redis->setex($key, $ttl, serialize($code));
    }

    /** Two requests may read the same code, but only one of them deletes it. */
    #[Override]
    public function takeCode(string $key): ?OAuthAuthorizationCode
    {
        $value = $this->redis->get($key);
        if (!is_string($value) || $this->redis->del($key) !== 1) {
            return null;
        }
        /** @var OAuthAuthorizationCode */
        return unserialize($value);
    }

    #[Override]
    public function storeGrant(string $key, OAuthGrant $grant, string $tokenHash, int $ttl): void
    {
        $this->redis->setex($key, $ttl, serialize($grant));
        $this->redis->setex("$key:$tokenHash", $ttl, "1");
    }

    #[Override]
    public function grant(string $key): ?OAuthGrant
    {
        $value = $this->redis->get($key);
        if (!is_string($value)) {
            return null;
        }
        /** @var OAuthGrant */
        return unserialize($value);
    }

    /** The grant is only extended, never written, so one removed at the same time stays removed. */
    #[Override]
    public function rotateGrant(string $key, string $tokenHash, string $newTokenHash, int $ttl): bool
    {
        if ($this->redis->del("$key:$tokenHash") !== 1) {
            return false;
        }
        $this->redis->setex("$key:$newTokenHash", $ttl, "1");
        return $this->redis->expire($key, $ttl) === true;
    }

    #[Override]
    public function removeGrant(string $key): void
    {
        $this->redis->del($key);
    }
}
