<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Override;

/** @internal */
final class JSONWebTokenMLDSA44EncoderStrategy extends JSONWebTokenMLDSAEncoderStrategy
{
    #[Override]
    public static function isSupported(JSONWebTokenSigningAlgorithm $algorithm): bool
    {
        return $algorithm === JSONWebTokenSigningAlgorithm::mlDSA44;
    }
}
