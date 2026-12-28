<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\URLComponents;
use function Sabatier\Foundation\string_split_trimmed;
use const Sabatier\Service\JWTIssuerEnvironmentKey;
use const Sabatier\Service\JWTPrivateKey;
use const Sabatier\Service\MCPEndpointPath;
use const Sabatier\Service\MCPOAuthClientHostsDefault;
use const Sabatier\Service\MCPOAuthClientHostsKey;
use const Sabatier\Service\MCPTokenAudienceKey;
use const Sabatier\Service\OAuthProtectedResourceMetadataPath;

/**
 * An audience that is a label rather than the URL of the endpoint is still a valid way to bind the tokens an application mints, so it leaves OAuth disabled instead of failing. So does an issuer with a path, whose metadata a client would look for where it is not served.
 *
 * @internal
 */
final class OAuthConfiguration
{
    /** @var string The issuer exactly as configured: a client compares it literally with the one it discovered and with the `iss` claim. */
    private(set) string $issuer {
        get => $this->issuer ??= (string)$this->environment[JWTIssuerEnvironmentKey];
    }
    private(set) string $resource {
        get => $this->resource ??= (string)$this->environment[MCPTokenAudienceKey];
    }
    private(set) bool $isEnabled {
        get => $this->isEnabled ??= (string)$this->environment[JWTPrivateKey] !== "" && new ArrayClass(["", "/"])->containsElement($this->path($this->issuer)) && $this->path($this->resource) === MCPEndpointPath;
    }
    /** @var Set<string> */
    private(set) Set $clientHosts {
        get => $this->clientHosts ??= new Set(string_split_trimmed(strtolower((string)$this->environment[MCPOAuthClientHostsKey] ?: MCPOAuthClientHostsDefault)));
    }
    private(set) string $resourceMetadataURL {
        get => $this->resourceMetadataURL ??= $this->url($this->resource, OAuthProtectedResourceMetadataPath . MCPEndpointPath);
    }

    /** @param Dictionary<string> $environment */
    public function __construct(private readonly Dictionary $environment)
    {
    }

    public function endpoint(string $path): string
    {
        return $this->url($this->issuer, $path);
    }

    private function path(string $url): ?string
    {
        return preg_match("/^https?:\/\/[^\/]/i", $url) === 1 ? new URLComponents($url)->path ?? "" : null;
    }

    private function url(string $base, string $path): string
    {
        $components = new URLComponents($base);
        $components->path = $path;
        return (string)$components->string;
    }
}
