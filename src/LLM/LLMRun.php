<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;

/**
 * The aggregate result of a complete agentic run: the messages generated after the initial input, without the conclusions its strategy rejected, and the total tokens consumed across every turn.
 *
 * `$isComplete` answers the one question most callers have — is this an answer or not — and `$stopReason` says which ending produced it, because a model-provider failure, tool-provider failure, output limit, refusal, deadline, iteration cap, execution budget, context limit, failed verification, and write-approval boundary call for different corrections.
 *
 * `$isRetryable` answers a separate question the stop reason cannot: whether running the same thing again is worth the tokens. The two are deliberately apart. They vary independently — a provider failure is worth retrying when it was a 429 and pointless when it was a bad API key, and the same split will apply to a deadline the caller can afford to raise. Folding the answer into `$stopReason` would double its cases for every ending that gains the distinction.
 *
 * The class marks its properties `readonly` one by one rather than declaring itself `final readonly`, which would be shorter: a `readonly` class forbids property hooks, and `$toolCallResults` is one. Every stored property still carries the keyword, so the run is as immutable as the shorter form would have made it — only the computed property is exempt, and it has nothing to store.
 *
 * `$failureReason` carries what the stop reason cannot: the provider's own account of a failure. `providerFailure` covers a bad key, an unknown model, a rate limit and a dropped connection alike, and each one is corrected differently, so a caller that reports only the stop reason leaves its user guessing. On `verificationFailed` it is what the review still asked to correct.
 *
 * `$isComplete` stays derived rather than passed, so it cannot contradict the messages it summarizes: a run is complete when its last message is an assistant message carrying no tool calls — the same condition `LLMTurn::$isDone` expresses for a single turn — and only when the runtime retained `done` as its terminal outcome. A failed or capped run is never complete; however, its strategy left the conversation: the work did not reach a conclusion. An empty run is not complete either because nothing answered it.
 */
final class LLMRun
{
    /** @var bool Whether the model concluded the run with a complete assistant response. */
    public readonly bool $isComplete;
    /** @var string|null What the model answered in the turn that closes a run stopped by `iterationCap`, `toolCallLimit` or `subagentCallLimit`, with what it had found until then; `null` when the run ended otherwise or that turn gave no answer. It is also the last of `$messages`, and it is not a completed answer. */
    public readonly ?string $closingAnswer;
    /** @var ArrayClass<LLMToolCallResult> Every tool call the model made, rejoined with the result that came back for it, in the order the calls were made. The run stores the two apart, as the wire format does: a call rides on an assistant message and its result arrives later as a `tool` message keyed by `toolCallId`. A call the run stopped before answering keeps a `null` content rather than being left out, so the caller sees that it was made. */
    public ArrayClass $toolCallResults {
        get {
            /** @var Dictionary<LLMMessage> $results */
            $results = new Dictionary();
            foreach ($this->messages as $message) {
                if ($message->role !== LLMMessageRole::tool || $message->toolCallId === null) {
                    continue;
                }
                $results[$message->toolCallId] = $message;
            }
            return $this->messages->flatMap(fn(LLMMessage $message): ArrayClass => $message->toolCalls ?? new ArrayClass())->map(fn(LLMToolCall $call): LLMToolCallResult => new LLMToolCallResult($call, $results[$call->id]?->content, $results[$call->id]?->isError === true, $results[$call->id]?->structuredContent));
        }
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param int<0, max> $inputTokens
     * @param int<0, max> $outputTokens
     * @param LLMRunStopReason $stopReason Why the loop stopped. Defaults to `done`, leaving `$isComplete` to the messages alone.
     * @param bool|null $isRetryable Whether running the same thing again is worth attempting, or `null` when the question does not apply — a run the model concluded has nothing to retry. A caller can tell that from a definite `false`, which says the ending will repeat itself.
     * @param string|null $failureReason What the failing provider reported, in its own words, when the run stopped on `providerFailure` or `toolProviderFailure`; the correction still pending when it stopped on `verificationFailed`; `null` for every other ending.
     * @param int<0, max> $cacheCreationInputTokens The part of `$inputTokens` the provider wrote to its prompt cache.
     * @param int<0, max> $cacheReadInputTokens The part of `$inputTokens` the provider read from its prompt cache.
     * @param int<0, max> $contextTokens The input and output tokens of the last turn the provider answered in this run, reviews and subagents excluded: about what the conversation weighs when the next run sends it again. The other totals add up every turn, so they cannot tell it. `0` when no turn was answered or the provider reports no usage.
     */
    public function __construct(public readonly ArrayClass $messages, public readonly int $inputTokens = 0, public readonly int $outputTokens = 0, public readonly LLMRunStopReason $stopReason = LLMRunStopReason::done, public readonly ?bool $isRetryable = null, public readonly ?string $failureReason = null, public readonly int $cacheCreationInputTokens = 0, public readonly int $cacheReadInputTokens = 0, public readonly int $contextTokens = 0)
    {
        $last = $this->messages->last;
        $isConclusive = $last !== null && $last->role === LLMMessageRole::assistant && $last->toolCalls?->isEmpty !== false;
        $this->isComplete = $this->stopReason === LLMRunStopReason::done && $isConclusive;
        $this->closingAnswer = $isConclusive && $this->stopReason->allowsClosingAnswer() ? $last->content : null;
    }
}
