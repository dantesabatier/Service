<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Override;

/** @internal */
final class JSONWebTokenMLDSA65EncoderStrategy extends JSONWebTokenMLDSAEncoderStrategy
{
    #[Override]
    public static function isSupported(JSONWebTokenSigningAlgorithm $algorithm): bool
    {
        return $algorithm === JSONWebTokenSigningAlgorithm::mlDSA65;
    }
}
