<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\Endpoint;
use Sabatier\Service\JSONTransformer;
use const Sabatier\Service\OAuthAuthorizationEndpointPath;
use const Sabatier\Service\OAuthAuthorizationServerMetadataPath;
use const Sabatier\Service\OAuthRevocationEndpointPath;
use const Sabatier\Service\OAuthTokenEndpointPath;

/** @internal */
#[Endpoint(OAuthAuthorizationServerMetadataPath, [JSONTransformer::class])]
final class AuthorizationServerMetadataResponder extends OAuthMetadataResponder
{
    #[Override]
    protected mixed $data {
        get => $this->data ??= new Dictionary([
            "issuer" => $this->configuration->issuer,
            "authorization_endpoint" => $this->configuration->endpoint(OAuthAuthorizationEndpointPath),
            "token_endpoint" => $this->configuration->endpoint(OAuthTokenEndpointPath),
            "revocation_endpoint" => $this->configuration->endpoint(OAuthRevocationEndpointPath),
            "response_types_supported" => new ArrayClass(["code"]),
            "grant_types_supported" => new ArrayClass(["authorization_code", "refresh_token"]),
            "code_challenge_methods_supported" => new ArrayClass(["S256"]),
            "token_endpoint_auth_methods_supported" => new ArrayClass(["none"]),
            "revocation_endpoint_auth_methods_supported" => new ArrayClass(["none"]),
            "client_id_metadata_document_supported" => true,
            "authorization_response_iss_parameter_supported" => true,
        ]);
    }
}
