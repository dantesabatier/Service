<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Override;
use Sabatier\Foundation\InternalInconsistencyException;
use function Sabatier\Foundation\base64_url_encode;

/** @internal */
abstract class JSONWebTokenMLDSAEncoderStrategy extends JSONWebTokenEncoderStrategy
{
    #[Override]
    protected function sign(string $unsigned): string
    {
        openssl_sign($unsigned, $signature, $this->key, JWTOpenSSLDigestlessAlgorithm) ?: throw new InternalInconsistencyException(openssl_error_string() ?: error_get_last()["message"] ?? "");
        return base64_url_encode($signature);
    }
}
