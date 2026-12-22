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
 * LLMClient implementation for OpenAI-compatible APIs.
 *
 * Formats messages and tools according to the OpenAI Chat Completions spec. The system prompt
 * is prepended as a `system` role message. Tool calls are expressed as `tool_calls` on the
 * assistant message and results as `tool` role messages. JSON schemas for tools are normalized
 * to satisfy OpenAI's requirement that array-typed properties declare an `items` field.
 * Auth is passed via the `Authorization: Bearer` header.
 *
 * Images are sent as `image_url` content parts holding a base64 data URI, ahead of the message's text.
 *
 * A tool call's `extra_content` is kept on the call and sent back with it. Gemini puts the thought signature of each call there and rejects a following request whose calls arrive without it.
 *
 * Token usage is read under both spellings the OpenAI-compatible surface uses: Chat Completions reports `prompt_tokens`/`completion_tokens`, the Responses API `input_tokens`/`output_tokens`. The Chat Completions pair is preferred, matching the request format this client builds.
 */
final class StandardLLMClient extends LLMClient
{
    #[Override]
    public string $version = "2022-11-28";
    #[Override]
    public int $maxTokens = 8192;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @return URLRequest
     */
    #[Override]
    protected function buildRequest(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null): URLRequest
    {
        $request = new URLRequest($this->endpoint ?? fatal_error("Endpoint URL must be provided for StandardLLMClient"), timeoutInterval: (float)$this->timeoutIntervalForRequest);
        $request->httpMethod = HTTPRequestMethod::post;
        $request->allHTTPHeaderFields = new Dictionary([
            "Authorization" => "Bearer $this->key",
            "Content-Type" => "application/json",
        ]);
        $formattedMessages = $this->formatMessages($messages);
        if ($systemPrompt !== null) {
            array_unshift($formattedMessages, ["role" => "system", "content" => $systemPrompt]);
        }
        $body = [
            "model" => $this->model,
            "max_completion_tokens" => $this->maxTokens,
            "messages" => $formattedMessages,
        ];
        if (!$tools->isEmpty) {
            $body["tools"] = $this->formatTools($tools);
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
        foreach ($messages as $message) {
            if ($message->role === LLMMessageRole::tool) {
                $result[] = [
                    "role" => "tool",
                    "tool_call_id" => $message->toolCallId ?? "",
                    "content" => $this->toolResultText($message->content, $message->isError),
                ];
                continue;
            }
            $toolCalls = $message->toolCalls;
            if ($toolCalls && !$toolCalls->isEmpty && $message->role === LLMMessageRole::assistant) {
                $calls = [];
                foreach ($toolCalls as $call) {
                    $wireCall = [
                        "id" => $call->id,
                        "type" => "function",
                        "function" => [
                            "name" => $call->name,
                            "arguments" => (string)json_encode($this->toolArguments($call->arguments)),
                        ],
                    ];
                    if ($call->extraContent !== null) {
                        $wireCall["extra_content"] = $this->toolArguments($call->extraContent);
                    }
                    $calls[] = $wireCall;
                }
                $entry = [
                    "role" => "assistant",
                    "content" => $message->content,
                    "tool_calls" => $calls,
                ];
                if ($message->reasoningContent !== null) {
                    $entry["reasoning_content"] = $message->reasoningContent;
                }
            } else {
                $entry = [
                    "role" => $message->role,
                    "content" => $this->messageContent($message),
                ];
                if ($message->reasoningContent !== null && $message->role === LLMMessageRole::assistant) {
                    $entry["reasoning_content"] = $message->reasoningContent;
                }
            }
            $result[] = $entry;
        }
        return $result;
    }

    /**
     * A message without images keeps its content as a plain string, which every compatible server accepts, including those that do not implement content parts.
     *
     * @param LLMMessage $message
     * @return string|list<array<string, mixed>>
     */
    private function messageContent(LLMMessage $message): string|array
    {
        $text = $message->content ?? "";
        if ($message->images === null || $message->images->isEmpty) {
            return $text;
        }
        /** @var list<array<string, mixed>> $content */
        $content = $message->images->map(fn(Dictionary $image): array => ["type" => "image_url", "image_url" => ["url" => "data:{$image["mimeType"]};base64,{$image["data"]}"]])->array;
        if ($text !== "") {
            $content[] = ["type" => "text", "text" => $text];
        }
        return $content;
    }

    /**
     * @param ArrayClass<ToolDescriptor> $tools
     * @return list<array<string, mixed>>
     */
    private function formatTools(ArrayClass $tools): array
    {
        $result = [];
        foreach ($tools as $tool) {
            $result[] = [
                "type" => "function",
                "function" => [
                    "name" => $tool->name,
                    "description" => $tool->description,
                    "parameters" => $this->normalizeSchema($tool->inputSchema),
                ],
            ];
        }
        return $result;
    }

    /**
     * OpenAI requires array-typed properties to have an `items` field.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function normalizeSchema(array $schema): array
    {
        if (($schema["type"] ?? null) === "array" && !array_key_exists("items", $schema)) {
            $schema["items"] = new stdClass();
        }
        if (isset($schema["properties"]) && is_array($schema["properties"])) {
            foreach ($schema["properties"] as $key => $prop) {
                if (is_array($prop)) {
                    $schema["properties"][$key] = $this->normalizeSchema($prop);
                }
            }
        }
        return $schema;
    }

    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        /** @var Dictionary<mixed>|null $error */
        $error = $body["error"];
        !$error instanceof Dictionary ?: throw new LLMProviderException($error["message"] ?? "Unknown API error");
        $text = null;
        $reasoningContent = null;
        $finishReason = null;
        $refusal = null;
        /** @var ArrayClass<LLMToolCall> $toolCalls */
        $toolCalls = new ArrayClass();
        /** @var ArrayClass<Dictionary<mixed>> $choices */
        $choices = $body["choices"] ?? new ArrayClass();
        foreach ($choices as $choice) {
            /** @var Dictionary<mixed> $message */
            $message = $choice["message"] ?? new Dictionary();
            $text = $message["content"];
            $finishReason = is_string($choice["finish_reason"]) ? $choice["finish_reason"] : null;
            $refusal = $message["refusal"];
            /** @var string|null $reasoningContent */
            $reasoningContent = $message["reasoning_content"];
            /** @var ArrayClass<Dictionary<mixed>> $calls */
            $calls = $message["tool_calls"] ?? new ArrayClass();
            foreach ($calls as $tc) {
                try {
                    $call = $this->toolCall($tc);
                    if ($call->argumentsError === null || !$this->isOutputLimit($finishReason)) {
                        $toolCalls->append($call);
                    }
                } catch (LLMProviderException $exception) {
                    // The output limit cuts the arguments of the call being written, which is the limit's doing and not a malformed response.
                    $this->isOutputLimit($finishReason) ?: throw $exception;
                }
            }
            break;
        }
        /** @var Dictionary<mixed> $usage */
        $usage = $body["usage"] ?? new Dictionary();
        $promptTokensDetails = $usage["prompt_tokens_details"];
        /** @var int<0, max> $cacheReadInputTokens */
        $cacheReadInputTokens = $promptTokensDetails instanceof Dictionary ? (int)$promptTokensDetails["cached_tokens"] : 0;
        /** @var int<0, max> $inputTokens */
        $inputTokens = (int)($usage["prompt_tokens"] ?? $usage["input_tokens"] ?? 0);
        /** @var int<0, max> $outputTokens */
        $outputTokens = (int)($usage["completion_tokens"] ?? $usage["output_tokens"] ?? 0);
        return new LLMTurn($text, $toolCalls, $inputTokens, $outputTokens, reasoningContent: $reasoningContent, stopReason: $this->stopReason($finishReason, $refusal, $text, $toolCalls), cacheReadInputTokens: $cacheReadInputTokens);
    }

    /**
     * @param Dictionary<mixed> $envelope
     * @return LLMToolCall
     * @throws LLMProviderException
     */
    private function toolCall(Dictionary $envelope): LLMToolCall
    {
        /** @var Dictionary<mixed> $function */
        $function = $envelope["function"] ?? new Dictionary();
        $call = $this->toolCallParser->parseEncoded($envelope["id"], $function["name"], $function["arguments"]);
        $extraContent = $envelope["extra_content"];
        return $extraContent instanceof Dictionary ? new LLMToolCall($call->id, $call->name, $call->arguments, $extraContent, $call->argumentsError) : $call;
    }

    private function isOutputLimit(?string $finishReason): bool
    {
        return match ($finishReason) {
            "length", "max_tokens" => true,
            default => false
        };
    }

    /**
     * @param string|null $finishReason
     * @param mixed $refusal
     * @param string|null $text
     * @param ArrayClass<LLMToolCall> $toolCalls
     * @return LLMTurnStopReason
     */
    private function stopReason(?string $finishReason, mixed $refusal, ?string $text, ArrayClass $toolCalls): LLMTurnStopReason
    {
        if ($refusal) {
            return LLMTurnStopReason::refusal;
        }
        $interruption = match ($finishReason) {
            "content_filter", "refusal" => LLMTurnStopReason::refusal,
            default => $this->isOutputLimit($finishReason) ? LLMTurnStopReason::outputLimit : null
        };
        if ($interruption !== null || !$toolCalls->isEmpty) {
            return $interruption ?? LLMTurnStopReason::toolUse;
        }
        $isFinished = match ($finishReason) {
            null, "stop", "end_turn", "stop_sequence" => true,
            default => false
        };
        if ($text !== null && $isFinished) {
            return LLMTurnStopReason::completed;
        }
        if ($finishReason !== null) {
            throw new LLMProviderException("The LLM provider returned an unsupported finish reason: $finishReason");
        }
        throw new LLMProviderException("The LLM provider returned a successful response without a message.", true);
    }
}
