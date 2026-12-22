<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

/** Records one successful provider turn before its requested tools are handled. */
final readonly class LLMModelTurnFinishedEvent implements LLMRunEvent
{
    /**
     * @param LLMRunContext $context The run that owns the turn.
     * @param float $timestamp The Unix time at which the turn finished.
     * @param int $iteration The turn number, counting from one. A review keeps the number of the turn it reviews.
     * @param int $inputTokens Provider-reported input tokens.
     * @param int $outputTokens Provider-reported output tokens.
     * @param LLMTurnStopReason $stopReason Why the provider ended the turn.
     * @param int $toolCallCount Tool calls requested by the turn.
     * @param float $duration Seconds spent waiting for the provider.
     * @param int $cacheCreationInputTokens The part of `$inputTokens` the provider wrote to its prompt cache.
     * @param int $cacheReadInputTokens The part of `$inputTokens` the provider read from its prompt cache.
     * @param bool $isReview Whether the turn reviewed the run instead of continuing it.
     */
    public function __construct(public LLMRunContext $context, public float $timestamp, public int $iteration, public int $inputTokens, public int $outputTokens, public LLMTurnStopReason $stopReason, public int $toolCallCount, public float $duration, public int $cacheCreationInputTokens = 0, public int $cacheReadInputTokens = 0, public bool $isReview = false)
    {
    }
}
