<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Sabatier\Foundation\Dictionary;
use Sabatier\Service\Application;
use const Sabatier\Service\OAuthRefreshTokenGraceTTL;

/**
 * Contract for the backend storage of the access granted through OAuth.
 *
 * Every key and token hash is derived from a secret that only the client holds, so what is stored cannot be used to obtain access. The framework ships with three implementations:
 *
 * - `APCuOAuthStore` — shared across PHP workers on the same server via APCu shared memory. This is the default and requires the APCu extension. Restarting PHP disconnects every client.
 * - `RedisOAuthStore` — shared by every server, and kept across restarts when Redis persists its data.
 * - `InMemoryOAuthStore` — per-process, in-memory. For tests only: the request that exchanges a code is not the one that issued it.
 *
 * @see Application::$oauthStore
 */
interface OAuthStore
{
    /**
     * Keeps an authorization code until it is exchanged or expires.
     *
     * @param string $key The key derived from the code.
     * @param OAuthAuthorizationCode $code What the code is exchanged for.
     * @param int $ttl Seconds the code is valid.
     */
    public function storeCode(string $key, OAuthAuthorizationCode $code, int $ttl): void;

    /**
     * Returns an authorization code and removes it in a single atomic step, so that only one of two simultaneous requests receives it.
     *
     * @param string $key The key derived from the code.
     * @return OAuthAuthorizationCode|null What the code is exchanged for, or `null` when it is unknown, expired or already taken.
     */
    public function takeCode(string $key): ?OAuthAuthorizationCode;

    /**
     * Keeps a grant together with the only refresh token that renews it.
     *
     * @param string $key The key of the grant.
     * @param OAuthGrant $grant The access the user gave.
     * @param string $tokenHash The hash of the refresh token.
     * @param int $ttl Seconds the grant lasts without being renewed.
     */
    public function storeGrant(string $key, OAuthGrant $grant, string $tokenHash, int $ttl): void;

    /**
     * Returns a grant without changing it.
     *
     * @param string $key The key of the grant.
     * @return OAuthGrant|null The access the user gave, or `null` when it expired or was removed.
     */
    public function grant(string $key): ?OAuthGrant;

    /**
     * Returns the grants of a user that have not ended.
     *
     * @param string $subject The username of the user who gave access.
     * @return Dictionary<OAuthGrant> The grants, by the key that removes each one.
     */
    public function grants(string $subject): Dictionary;

    /**
     * Replaces the refresh token of a grant and extends its life. The token replaced is accepted again during {@see OAuthRefreshTokenGraceTTL} seconds, counted from the first time, and then never. It never brings back a grant removed in the meantime.
     *
     * @param string $key The key of the grant.
     * @param string $tokenHash The hash of the refresh token the client presented.
     * @param string $newTokenHash The hash of the one that takes its place.
     * @param int $ttl Seconds the grant lasts without being renewed again.
     * @return bool Whether the token presented was accepted.
     */
    public function rotateGrant(string $key, string $tokenHash, string $newTokenHash, int $ttl): bool;

    /**
     * Ends a grant, so that no refresh token renews it.
     *
     * @param string $key The key of the grant.
     */
    public function removeGrant(string $key): void;
}
