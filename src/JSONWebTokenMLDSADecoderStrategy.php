<?php

declare(strict_types=1);

namespace Sabatier\Service;

use OpenSSLAsymmetricKey;
use Override;
use Sabatier\Foundation\InternalInconsistencyException;
use function Sabatier\Foundation\localized_string;

/** @internal */
abstract class JSONWebTokenMLDSADecoderStrategy extends JSONWebTokenDecoderStrategy
{
    private string $publicKey {
        get {
            if (isset($this->publicKey)) {
                return $this->publicKey;
            }
            $key = $this->key instanceof OpenSSLAsymmetricKey ? $this->key : (openssl_pkey_get_public($this->key) ?: openssl_pkey_get_private($this->key));
            $details = ($key ? openssl_pkey_get_details($key) : false) ?: throw new InternalInconsistencyException(openssl_error_string() ?: error_get_last()["message"] ?? "");
            return $this->publicKey = (string)$details["key"];
        }
    }

    #[Override]
    protected function verify(string $unsigned, string $signature, string $header, string $payload): void
    {
        if (openssl_verify($unsigned, $this->base64URLDecoded($signature), $this->publicKey, JWTOpenSSLDigestlessAlgorithm) !== 1) {
            throw new JSONWebTokenException(openssl_error_string() ?: localized_string("Access token is not valid."));
        }
    }
}
