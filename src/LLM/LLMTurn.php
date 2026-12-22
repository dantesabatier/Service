<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;

/** One complete response from the model: optional text, zero or more tool calls, the tokens consumed, and the normalized reason the provider stopped. */
final readonly class LLMTurn
{
    public bool $isDone;
    public LLMTurnStopReason $stopReason;

    /**
     * @param string|null $text
     * @param ArrayClass<LLMToolCall> $toolCalls
     * @param int<0, max> $inputTokens
     * @param int<0, max> $outputTokens
     * @param ArrayClass<Dictionary<string>>|null $thinkingBlocks Raw Anthropic thinking blocks that must be echoed back on the next turn.
     * @param string|null $reasoningContent OpenAI-compatible reasoning string that must be echoed back on the next turn.
     * @param LLMTurnStopReason|null $stopReason Why the provider ended the turn. Tool calls imply `toolUse` unless the provider cut the turn short: under `outputLimit` or `refusal` their arguments may be incomplete, so they are kept for the record but must not run. A turn without calls defaults to `completed` for custom clients that do not expose a provider reason.
     * @param int<0, max> $cacheCreationInputTokens The part of `$inputTokens` the provider wrote to its prompt cache.
     * @param int<0, max> $cacheReadInputTokens The part of `$inputTokens` the provider read from its prompt cache.
     * @param ArrayClass<Dictionary<mixed>>|null $contentBlocks Everything the provider sent in the turn, in its order, when the turn carries thinking. Anthropic accepts its thinking back only where it stood among the other blocks.
     */
    public function __construct(public ?string $text, public ArrayClass $toolCalls, public int $inputTokens = 0, public int $outputTokens = 0, public ?ArrayClass $thinkingBlocks = null, public ?string $reasoningContent = null, ?LLMTurnStopReason $stopReason = null, public int $cacheCreationInputTokens = 0, public int $cacheReadInputTokens = 0, public ?ArrayClass $contentBlocks = null)
    {
        $this->stopReason = match (true) {
            $stopReason === LLMTurnStopReason::outputLimit, $stopReason === LLMTurnStopReason::refusal => $stopReason,
            $this->toolCalls->isEmpty => $stopReason ?? LLMTurnStopReason::completed,
            default => LLMTurnStopReason::toolUse
        };
        $this->isDone = $this->stopReason === LLMTurnStopReason::completed;
    }
}
