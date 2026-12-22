<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use function Sabatier\Foundation\fatal_error;

/** The terminal decision made by an orchestration strategy after the runtime has recorded the run itself. */
final readonly class LLMAgentLoopOutcome
{
    /**
     * @param LLMRunStopReason $stopReason Why the strategy stopped.
     * @param bool|null $isRetryable Whether repeating an incomplete run may succeed.
     * @param string|null $failureReason What kept the strategy from completing the run, for the caller to read, or `null` when the stop reason says it all.
     */
    public function __construct(public LLMRunStopReason $stopReason = LLMRunStopReason::done, public ?bool $isRetryable = null, public ?string $failureReason = null)
    {
        if ($stopReason === LLMRunStopReason::done && $isRetryable !== null) {
            fatal_error("A completed agent run has nothing to retry.");
        }
        if ($stopReason === LLMRunStopReason::done && $failureReason !== null) {
            fatal_error("A completed agent run has no failure to explain.");
        }
    }
}
