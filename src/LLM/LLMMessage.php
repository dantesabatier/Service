<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;

/** A single message in an LLM conversation, carrying its role, text content, any tool calls or tool result id, optional image attachments, and the token count charged for generating it. */
final readonly class LLMMessage
{
    /**
     * @param LLMMessageRole $role
     * @param string|null $content
     * @param ArrayClass<LLMToolCall>|null $toolCalls
     * @param string|null $toolCallId
     * @param ArrayClass<Dictionary<string>>|null $images
     * @param int $outputTokens
     * @param ArrayClass<Dictionary<string>>|null $thinkingBlocks Raw Anthropic thinking blocks; must be echoed back verbatim on the next turn.
     * @param string|null $reasoningContent OpenAI-compatible reasoning string; must be echoed back on the next turn.
     * @param bool $isError Marks a tool-result message as a failure so the provider flags it to the model (e.g. Anthropic `is_error`).
     * @param array<array-key, mixed>|null $structuredContent The tool's answer as data, on a tool-result message, for a UI to render. Providers never send it to the model.
     * @param bool $isCorrection Marks a user message the framework wrote, to send a rejected answer back or to ask for one when the run reaches its limit. It continues the turn it belongs to: context assembly neither opens a turn at it nor retrieves documents for it.
     * @param ArrayClass<Dictionary<mixed>>|null $contentBlocks Everything the provider sent in the turn, in its order, when the turn carries thinking; replaces the content, tool calls and thinking blocks when the message is sent back. Anthropic accepts its thinking back only where it stood among the other blocks.
     */
    public function __construct(public LLMMessageRole $role, public ?string $content, public ?ArrayClass $toolCalls = null, public ?string $toolCallId = null, public ?ArrayClass $images = null, public int $outputTokens = 0, public ?ArrayClass $thinkingBlocks = null, public ?string $reasoningContent = null, public bool $isError = false, public ?array $structuredContent = null, public bool $isCorrection = false, public ?ArrayClass $contentBlocks = null)
    {
    }

    /**
     * Whether a conversation turn starts at this message, which is where a history may be cut without separating a question from its answer or a call from its result.
     *
     * @return bool
     */
    public function opensTurn(): bool
    {
        return !$this->isCorrection && ($this->role === LLMMessageRole::user || $this->role === LLMMessageRole::system);
    }

    /**
     * Returns the message without its Anthropic thinking, everything else in its place, for a request that no longer matches the one the thinking was written for.
     *
     * @return self
     */
    public function withoutThinking(): self
    {
        if ($this->thinkingBlocks === null && $this->contentBlocks === null) {
            return $this;
        }
        $contentBlocks = $this->contentBlocks?->filter(fn(Dictionary $block): bool => $block["type"] !== "thinking" && $block["type"] !== "redacted_thinking");
        return new self($this->role, $this->content, $this->toolCalls, $this->toolCallId, $this->images, $this->outputTokens, null, $this->reasoningContent, $this->isError, $this->structuredContent, $this->isCorrection, $contentBlocks);
    }
}
