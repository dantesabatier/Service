<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\Endpoint;
use Sabatier\Service\JSONTransformer;
use Sabatier\Service\MCP\MCPServerDescription;
use const Sabatier\Service\MCPEndpointPath;
use const Sabatier\Service\OAuthProtectedResourceMetadataPath;

/** @internal */
#[Endpoint(OAuthProtectedResourceMetadataPath, [JSONTransformer::class])]
#[Endpoint(OAuthProtectedResourceMetadataPath . MCPEndpointPath, [JSONTransformer::class])]
final class ProtectedResourceMetadataResponder extends OAuthMetadataResponder
{
    #[Override]
    protected mixed $data {
        get => $this->data ??= new Dictionary(["resource" => $this->configuration->resource, "resource_name" => new MCPServerDescription()->serverInfo->name, "authorization_servers" => new ArrayClass([$this->configuration->issuer]), "bearer_methods_supported" => new ArrayClass(["header"])]);
    }
}
