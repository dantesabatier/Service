<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\URLComponents;

/** @internal */
final readonly class OAuthClient
{
    private const string loopbackPattern = "/^(http:\/\/(?:localhost|127\.0\.0\.1|\[::1\]))(?::\d{1,5})?(?=\/|$)/D";

    public string $host;

    /**
     * @param string $identifier
     * @param string $name
     * @param ArrayClass<string> $redirectURIs
     */
    public function __construct(public string $identifier, public string $name, public ArrayClass $redirectURIs)
    {
        $this->host = (string)new URLComponents($identifier)->host;
    }

    public static function isLoopback(string $redirectURI): bool
    {
        return preg_match(self::loopbackPattern, $redirectURI) === 1;
    }

    /** A client on the user's device listens on whichever port is free, so RFC 8252 leaves the port of a loopback address out of the comparison. */
    public function allows(string $redirectURI): bool
    {
        if (str_contains($redirectURI, "#")) {
            return false;
        }
        if (!self::isLoopback($redirectURI)) {
            return str_starts_with($redirectURI, "https://") && $this->redirectURIs->containsElement($redirectURI);
        }
        return $this->redirectURIs->contains(fn(string $registered): bool => self::isLoopback($registered) && self::withoutPort($registered) === self::withoutPort($redirectURI));
    }

    private static function withoutPort(string $redirectURI): string
    {
        return (string)preg_replace(self::loopbackPattern, "$1", $redirectURI);
    }
}
