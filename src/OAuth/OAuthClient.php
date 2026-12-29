<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\URLComponents;

/** @internal */
final readonly class OAuthClient
{
    private const array loopbackHosts = ["localhost", "127.0.0.1", "[::1]"];

    public string $host;

    /**
     * @param string $identifier The address of the client as it was sent, since it is compared literally.
     * @param string $name
     * @param ArrayClass<string> $redirectURIs
     */
    public function __construct(public string $identifier, public string $name, public ArrayClass $redirectURIs)
    {
        $this->host = (string)new URL($identifier)->host;
    }

    /** Port 0 is not one a program can be reached at. */
    public static function isLoopback(URLComponents $components): bool
    {
        return $components->scheme === "http" && $components->user === null && $components->password === null && $components->port !== 0 && new Set(self::loopbackHosts)->containsElement($components->host);
    }

    /** A client on the user's device listens on whichever port is free, so RFC 8252 leaves the port of a loopback address out of the comparison. */
    public function allows(string $redirectURI): bool
    {
        if (str_contains($redirectURI, "#")) {
            return false;
        }
        $components = new URLComponents($redirectURI);
        if (!self::isLoopback($components)) {
            return $components->scheme === "https" && $components->host !== null && $components->port !== 0 && $this->redirectURIs->containsElement($redirectURI);
        }
        return $this->redirectURIs->map(fn(string $registered): URLComponents => new URLComponents($registered))->contains(fn(URLComponents $registered): bool => self::isLoopback($registered) && $registered->host === $components->host && $registered->path === $components->path && $registered->query === $components->query);
    }
}
