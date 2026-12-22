<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use Sabatier\Service\LLM\LLMClock;

final class ReviewClock implements LLMClock
{
    public float $time = 0.0;

    #[Override]
    public float $timestamp {
        get => $this->time;
    }
    #[Override]
    public float $monotonicTime {
        get => $this->time;
    }
}
