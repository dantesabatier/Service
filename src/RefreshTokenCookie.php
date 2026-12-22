<?php

declare(strict_types=1);

namespace Sabatier\Service;

/**
 * The cookie that carries the refresh token when it is issued apart from the access token.
 *
 * It is `HttpOnly`, so a script running in the page cannot read it, and `Secure` whatever the
 * scheme of the request: behind a proxy that terminates TLS the request arrives as plain HTTP,
 * and deriving the flag from it would drop the protection silently. It is host-only, and its
 * path is the root because routes are matched case-insensitively and cookie paths are not.
 *
 * Reaching other endpoints grants nothing: only the `/refresh` action reads the cookie, and the
 * token inside carries the refresh scope alone.
 *
 * @see AuthenticationManager
 * @see RefreshTokenCookieTransformer
 */
final readonly class RefreshTokenCookie
{
    private CookieParameters $parameters;

    /**
     * @param string $value The encoded refresh token, or an empty string to clear the cookie.
     * @param int $lifetime The lifetime of the cookie in seconds; `0` makes the client discard it.
     */
    public function __construct(private string $value = "", int $lifetime = 0)
    {
        $this->parameters = new CookieParameters("", lifetime: $lifetime);
    }

    /**
     * Returns the value of the `Set-Cookie` header.
     */
    public function headerValue(): string
    {
        return sprintf("%s=%s; Path=%s; Max-Age=%d; Secure; HttpOnly; SameSite=%s", RefreshTokenCookieName, $this->value, $this->parameters->path, $this->parameters->lifetime, $this->parameters->sameSitePolicy);
    }
}
