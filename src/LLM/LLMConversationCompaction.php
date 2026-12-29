<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

/** What `LLMConversationCompactor` answered: the summary to send from now on, the tokens it took, and why it failed when it did. */
final readonly class LLMConversationCompaction
{
    /**
     * @param LLMConversationSummary|null $summary The summary for the next run: a new one, or the one the conversation already had when nothing was summarized; `null` when there is none.
     * @param int<0, max> $inputTokens The tokens the request read, cache included; `0` when no request was answered.
     * @param int<0, max> $outputTokens The tokens the request wrote.
     * @param int<0, max> $cacheCreationInputTokens The part of `$inputTokens` the provider wrote to its prompt cache.
     * @param int<0, max> $cacheReadInputTokens The part of `$inputTokens` the provider read from its prompt cache.
     * @param string|null $failureReason Why the conversation could not be summarized, in the provider's own words when it sent any; `null` when it was, or when nothing was attempted.
     * @param int<0, max> $deferredTokens The context size below which the next call will not try again, for the application to store and pass back; `0` when there is nothing to wait for.
     */
    public function __construct(public ?LLMConversationSummary $summary, public int $inputTokens = 0, public int $outputTokens = 0, public int $cacheCreationInputTokens = 0, public int $cacheReadInputTokens = 0, public ?string $failureReason = null, public int $deferredTokens = 0)
    {
    }
}
