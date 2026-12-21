<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Override;

/** @internal */
final class JSONWebTokenMLDSA44DecoderStrategy extends JSONWebTokenMLDSADecoderStrategy
{
    #[Override]
    protected JSONWebTokenSigningAlgorithm $algorithm {
        get => JSONWebTokenSigningAlgorithm::mlDSA44;
    }

    #[Override]
    public static function isSupported(JSONWebTokenSigningAlgorithm $algorithm): bool
    {
        return $algorithm === JSONWebTokenSigningAlgorithm::mlDSA44;
    }
}
