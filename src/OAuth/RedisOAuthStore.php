<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Override;
use Redis;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\Application;
use const Sabatier\Service\OAuthRefreshTokenGraceTTL;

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
    private const string currentToken = "1";
    private const string replacedToken = "0";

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
        $this->redis->setex("$key:$tokenHash", $ttl, self::currentToken);
        $this->index($key, $grant, $ttl);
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

    #[Override]
    public function grants(string $subject): Dictionary
    {
        /** @var Dictionary<OAuthGrant> $grants */
        $grants = new Dictionary();
        $index = $this->indexKey($subject);
        /** @var list<string> $keys */
        $keys = $this->redis->sMembers($index) ?: [];
        foreach ($keys as $key) {
            $grant = $this->grant($key);
            if ($grant === null) {
                $this->redis->sRem($index, $key);
                continue;
            }
            $grants[$key] = $grant;
        }
        return $grants;
    }

    /** The grant is only extended, never written, so one removed at the same time stays removed. A token replaced is written only once, so that presenting it again does not prolong it. */
    #[Override]
    public function rotateGrant(string $key, string $tokenHash, string $newTokenHash, int $ttl): bool
    {
        $grant = $this->grant($key);
        $token = $this->redis->get("$key:$tokenHash");
        if ($grant === null || !is_string($token)) {
            return false;
        }
        if ($token === self::currentToken) {
            $this->redis->setex("$key:$tokenHash", OAuthRefreshTokenGraceTTL, self::replacedToken);
        }
        $this->redis->setex("$key:$newTokenHash", $ttl, self::currentToken);
        $this->index($key, $grant, $ttl);
        return $this->redis->expire($key, $ttl) === true;
    }

    #[Override]
    public function removeGrant(string $key): void
    {
        $this->redis->del($key);
    }

    private function indexKey(string $subject): string
    {
        return "oauth:subject:" . hash("sha256", $subject);
    }

    private function index(string $key, OAuthGrant $grant, int $ttl): void
    {
        $index = $this->indexKey($grant->subject);
        $this->redis->sAdd($index, $key);
        $this->redis->expire($index, $ttl);
    }
}
