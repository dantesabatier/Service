<?php

declare(strict_types=1);

namespace Sabatier\Service;

use JsonSerializable;
use Override;
use Stringable;

/**
 * Represents a JSON Web Token (JWT) signature.
 */
final readonly class JSONWebTokenSignature implements Stringable, JsonSerializable
{
    /** @param string $value The raw signature. */
    public function __construct(public string $value = "")
    {
    }

    #[Override]
    public function __toString(): string
    {
        return $this->value;
    }

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
