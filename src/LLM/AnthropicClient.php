<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use stdClass;
use function Sabatier\Foundation\fatal_error;

/**
 * LLMClient implementation for the Anthropic Messages API.
 *
 * Formats messages using Anthropic's content-block structure: tool results are batched into a
 * single `user` turn, assistant tool use is expressed as `tool_use` blocks, and images are
 * sent as base64-encoded `image` blocks. The system prompt is a top-level body field rather
 * than a message. API version and auth are passed via `anthropic-version` and `x-api-key` headers.
 *
 * An assistant message that says nothing — the turn spent its output limit thinking, or was refused — is left out of the request: the API rejects an empty one anywhere but at the end, and a stored history carrying it could never be continued.
 *
 * A response may carry several `text` blocks — interleaved with `thinking` or `tool_use` ones — and all of them are the model's answer, so they are concatenated rather than overwritten. The turn's text stays `null` when no `text` block arrives at all, which is different from an empty one.
 *
 * A turn that carries thinking is sent back exactly as it arrived, redacted blocks included: the API rejects or drops thinking whose surroundings changed. An agent run that changes its tools leaves the earlier thinking out for the same reason.
 */
final class AnthropicClient extends LLMClient
{
    #[Override]
    public string $version = "2023-06-01";
    #[Override]
    public int $maxTokens = 8192;
    /** @var bool Opts into five-minute cache breakpoints on generated tools and non-empty system text, never on messages. Explicit extraBody fields still override the generated body. */
    public bool $cachePromptPrefix = false;
    /** @var bool Whether earlier thinking is left out when the tools change. Not with a manual thinking budget: those models do not check it, and require it in the turn whose tool results are being sent. */
    #[Override]
    public bool $bindsThinkingToTools {
        get {
            $thinking = $this->extraBody["thinking"];
            return ($thinking instanceof Dictionary || is_array($thinking) ? $thinking["type"] : null) !== "enabled";
        }
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @return URLRequest
     */
    #[Override]
    protected function buildRequest(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null): URLRequest
    {
        $request = new URLRequest($this->endpoint ?? fatal_error("Endpoint URL must be provided for AnthropicClient"), timeoutInterval: (float)$this->timeoutIntervalForRequest);
        $request->httpMethod = HTTPRequestMethod::post;
        $headers = new Dictionary([
            "anthropic-version" => $this->version,
            "Content-Type" => "application/json",
        ]);
        if ($this->key !== null) {
            $headers["x-api-key"] = $this->key;
        }
        $request->allHTTPHeaderFields = $headers;
        $body = [
            "model" => $this->model,
            "max_tokens" => $this->maxTokens,
            "messages" => $this->formatMessages($messages),
            "tools" => $this->formatTools($tools),
        ];
        if ($systemPrompt !== null) {
            $body["system"] = $this->cachePromptPrefix && trim($systemPrompt) !== "" ? [["type" => "text", "text" => $systemPrompt, "cache_control" => ["type" => "ephemeral"]]] : $systemPrompt;
        }
        $request->httpBody = (string)json_encode([...$body, ...$this->extraBody->array]);
        return $request;
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @return list<array<string, mixed>>
     */
    private function formatMessages(ArrayClass $messages): array
    {
        $result = [];
        $pendingToolResults = [];
        foreach ($messages as $message) {
            if ($message->role === LLMMessageRole::tool) {
                $toolResult = [
                    "type" => "tool_result",
                    "tool_use_id" => $message->toolCallId ?? "",
                    "content" => $message->content ?? "",
                ];
                if ($message->isError) {
                    $toolResult["is_error"] = true;
                }
                $pendingToolResults[] = $toolResult;
                continue;
            }
            if ($pendingToolResults !== []) {
                $result[] = ["role" => "user", "content" => $pendingToolResults];
                $pendingToolResults = [];
            }
            if ($message->contentBlocks && !$message->contentBlocks->isEmpty && $message->role === LLMMessageRole::assistant) {
                $result[] = ["role" => "assistant", "content" => $message->contentBlocks->map($this->toolArguments(...))->array];
                continue;
            }
            $toolCalls = $message->toolCalls;
            if ($toolCalls && !$toolCalls->isEmpty && $message->role === LLMMessageRole::assistant) {
                $content = $message->thinkingBlocks?->array ?? [];
                if (!empty($message->content)) {
                    $content[] = ["type" => "text", "text" => $message->content];
                }
                $content = [...$content, ...$toolCalls->map(fn(LLMToolCall $call): array => [
                    "type" => "tool_use",
                    "id" => $call->id,
                    "name" => $call->name,
                    "input" => $this->toolArguments($call->arguments),
                ])->array];
                $result[] = ["role" => "assistant", "content" => $content];
            } elseif ($message->images && !$message->images->isEmpty) {
                $content = $message->images->map(fn(Dictionary $image): array => [
                    "type" => "image",
                    "source" => [
                        "type" => "base64",
                        "media_type" => $image["mimeType"],
                        "data" => $image["data"],
                    ],
                ])->array;
                if (!empty($message->content)) {
                    $content[] = ["type" => "text", "text" => $message->content];
                }
                $result[] = ["role" => $message->role, "content" => $content];
            } elseif ($message->thinkingBlocks && !$message->thinkingBlocks->isEmpty && $message->role === LLMMessageRole::assistant) {
                $content = $message->thinkingBlocks->array;
                if (!empty($message->content)) {
                    $content[] = ["type" => "text", "text" => $message->content];
                }
                $result[] = ["role" => "assistant", "content" => $content];
            } elseif ($message->role !== LLMMessageRole::assistant || trim($message->content ?? "") !== "") {
                $result[] = ["role" => $message->role, "content" => $message->content ?? ""];
            }
        }
        if ($pendingToolResults !== []) {
            $result[] = ["role" => "user", "content" => $pendingToolResults];
        }
        return $result;
    }

    /**
     * @param ArrayClass<ToolDescriptor> $tools
     * @return list<array<string, mixed>>
     */
    private function formatTools(ArrayClass $tools): array
    {
        $result = $tools->map(fn(ToolDescriptor $tool): array => [
            "name" => $tool->name,
            "description" => $tool->description,
            "input_schema" => $tool->inputSchema,
        ])->array;
        if ($this->cachePromptPrefix && $result !== []) {
            $result[array_key_last($result)]["cache_control"] = ["type" => "ephemeral"];
        }
        /** @var list<array<string, mixed>> */
        return $result;
    }

    #[Override]
    protected function body(array|stdClass $decoded): Dictionary
    {
        $body = parent::body($decoded);
        /** @var ArrayClass<Dictionary<mixed>> $blocks */
        $blocks = $body["content"] ?? new ArrayClass();
        foreach ($blocks as $index => $block) {
            $arguments = $decoded instanceof stdClass ? $decoded->content[$index]->input ?? null : null;
            if ($arguments instanceof stdClass) {
                $block["input"] = $this->toolCallParser->arguments($arguments);
            }
        }
        return $body;
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        if ($body["type"] === "error") {
            /** @var Dictionary<mixed> $error */
            $error = $body["error"] ?? new Dictionary();
            throw new LLMProviderException($error["message"] ?? "Unknown API error");
        }
        $text = null;
        /** @var ArrayClass<LLMToolCall> $toolCalls */
        $toolCalls = new ArrayClass();
        /** @var ArrayClass<Dictionary<string>> $thinkingBlocks */
        $thinkingBlocks = new ArrayClass();
        /** @var ArrayClass<Dictionary<mixed>> $content */
        $content = $body["content"] ?? new ArrayClass();
        foreach ($content as $block) {
            match ($block["type"]) {
                "text" => $text = ($text ?? "") . $block["text"],
                "tool_use" => $toolCalls->append($this->toolCallParser->parseObject($block["id"], $block["name"], $block["input"])),
                "thinking" => $thinkingBlocks->append(new Dictionary(["type" => "thinking", "thinking" => (string)$block["thinking"], "signature" => (string)$block["signature"]])),
                "redacted_thinking" => $thinkingBlocks->append($block),
                default => null,
            };
        }
        $contentBlocks = $thinkingBlocks->isEmpty ? null : $content->filter(fn(Dictionary $block): bool => $block["type"] !== "text" || trim((string)$block["text"]) !== "");
        /** @var Dictionary<mixed> $usage */
        $usage = $body["usage"] ?? new Dictionary();
        /** @var int<0, max> $cacheCreationInputTokens */
        $cacheCreationInputTokens = (int)$usage["cache_creation_input_tokens"];
        /** @var int<0, max> $cacheReadInputTokens */
        $cacheReadInputTokens = (int)$usage["cache_read_input_tokens"];
        // Anthropic excludes cache writes and reads from input_tokens; they still consume the run's token budget.
        /** @var int<0, max> $inputTokens */
        $inputTokens = (int)$usage["input_tokens"] + $cacheCreationInputTokens + $cacheReadInputTokens;
        /** @var int<0, max> $outputTokens */
        $outputTokens = (int)($usage["output_tokens"] ?? 0);
        $finishReason = is_string($body["stop_reason"]) ? $body["stop_reason"] : null;
        return new LLMTurn($text, $toolCalls, $inputTokens, $outputTokens, $thinkingBlocks->isEmpty ? null : $thinkingBlocks, stopReason: $this->stopReason($finishReason, $text, $toolCalls), cacheCreationInputTokens: $cacheCreationInputTokens, cacheReadInputTokens: $cacheReadInputTokens, contentBlocks: $contentBlocks);
    }

    /**
     * @param string|null $finishReason
     * @param string|null $text
     * @param ArrayClass<LLMToolCall> $toolCalls
     * @return LLMTurnStopReason
     */
    private function stopReason(?string $finishReason, ?string $text, ArrayClass $toolCalls): LLMTurnStopReason
    {
        $interruption = match ($finishReason) {
            "max_tokens", "model_context_window_exceeded", "pause_turn" => LLMTurnStopReason::outputLimit,
            "refusal" => LLMTurnStopReason::refusal,
            default => null
        };
        if ($interruption !== null || !$toolCalls->isEmpty) {
            return $interruption ?? LLMTurnStopReason::toolUse;
        }
        return match ($finishReason) {
            "end_turn", "stop_sequence" => $text !== null ? LLMTurnStopReason::completed : throw new LLMProviderException("The LLM provider ended the turn without a message.", true),
            null => $text !== null ? LLMTurnStopReason::completed : throw new LLMProviderException("The LLM provider returned a successful response without content.", true),
            default => throw new LLMProviderException("The LLM provider returned an unsupported stop reason: $finishReason")
        };
    }
}
