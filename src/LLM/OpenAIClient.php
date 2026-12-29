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
 * LLMClient implementation for the OpenAI Responses API.
 *
 * OpenAI's reasoning models accept tools only through this API: Chat Completions, which {@see StandardLLMClient} speaks, refuses a request that combines both. The system prompt travels as `instructions`, and each message, tool call and tool result as an item of `input`.
 *
 * Nothing is stored at the provider. The reasoning of a turn comes back encrypted, is kept in {@see LLMTurn::$reasoningContent} and is sent again with the turn, so the model continues it after its tools answer. A message that says its `phase`, which tells a comment made between tools from the final answer, is kept and sent again the same way. Choose how much the model reasons through `extraBody`, as in `["reasoning" => ["effort" => "medium"]]`.
 *
 * @see StandardLLMClient
 */
final class OpenAIClient extends LLMClient
{
    /** @var string The API takes no version header. */
    #[Override]
    public string $version = "v1";
    /** @var int The output limit of a turn, which its reasoning also counts toward. */
    #[Override]
    public int $maxTokens = 32000;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @return URLRequest
     */
    #[Override]
    protected function buildRequest(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null): URLRequest
    {
        $request = new URLRequest($this->endpoint ?? fatal_error("Endpoint URL must be provided for OpenAIClient"), timeoutInterval: (float)$this->timeoutIntervalForRequest);
        $request->httpMethod = HTTPRequestMethod::post;
        $request->allHTTPHeaderFields = new Dictionary([
            "Authorization" => "Bearer $this->key",
            "Content-Type" => "application/json",
        ]);
        $body = [
            "model" => $this->model,
            "max_output_tokens" => $this->maxTokens,
            "store" => false,
            "include" => ["reasoning.encrypted_content"],
            "input" => $messages->flatMap($this->items(...))->array,
        ];
        if ($systemPrompt !== null) {
            $body["instructions"] = $systemPrompt;
        }
        if (!$tools->isEmpty) {
            $body["tools"] = $tools->map(fn(ToolDescriptor $tool): array => ["type" => "function", "name" => $tool->name, "description" => $tool->description, "parameters" => $this->normalizeSchema($tool->inputSchema), "strict" => false])->array;
        }
        $request->httpBody = (string)json_encode([...$body, ...$this->extraBody->array]);
        return $request;
    }

    /**
     * @param LLMMessage $message
     * @return ArrayClass<mixed>
     */
    private function items(LLMMessage $message): ArrayClass
    {
        if ($message->role === LLMMessageRole::tool) {
            return new ArrayClass([["type" => "function_call_output", "call_id" => $message->toolCallId ?? "", "output" => $this->toolResultText($message->content, $message->isError)]]);
        }
        $items = $this->outputItems($message);
        $content = $this->messageContent($message);
        if ($content !== "" && !$items->contains(fn(mixed $item): bool => $item instanceof stdClass && ($item->type ?? null) === "message")) {
            $items->append(["role" => $message->role, "content" => $content]);
        }
        /** @var ArrayClass<LLMToolCall> $toolCalls */
        $toolCalls = $message->toolCalls ?? new ArrayClass();
        return $items->appendingContentsOf($toolCalls->map(fn(LLMToolCall $call): array => ["type" => "function_call", "call_id" => $call->id, "name" => $call->name, "arguments" => (string)json_encode($this->toolArguments($call->arguments))]));
    }

    /**
     * A message written by another provider may carry its reasoning as plain text, which this API does not accept.
     *
     * @param LLMMessage $message
     * @return ArrayClass<mixed>
     */
    private function outputItems(LLMMessage $message): ArrayClass
    {
        $items = $message->reasoningContent === null ? null : json_decode($message->reasoningContent);
        return new ArrayClass(is_array($items) ? $items : []);
    }

    /**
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
        $content = $message->images->map(fn(Dictionary $image): array => ["type" => "input_image", "image_url" => "data:{$image["mimeType"]};base64,{$image["data"]}"])->array;
        if ($text !== "") {
            $content[] = ["type" => "input_text", "text" => $text];
        }
        return $content;
    }

    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        /** @var Dictionary<mixed>|null $error */
        $error = $body["error"];
        !$error instanceof Dictionary ?: throw new LLMProviderException($error["message"] ?? "Unknown API error");
        /** @var ArrayClass<Dictionary<mixed>> $output */
        $output = $body["output"] ?? new ArrayClass();
        $isCut = $body["status"] === "incomplete";
        $hasPhase = $output->contains(fn(Dictionary $item): bool => $item["type"] === "message" && $item["phase"] !== null);
        $outputItems = $output->filter(fn(Dictionary $item): bool => $item["type"] === "reasoning" || ($hasPhase && $item["type"] === "message"));
        /** @var ArrayClass<Dictionary<mixed>> $parts */
        $parts = $output->filter(fn(Dictionary $item): bool => $item["type"] === "message")->flatMap(fn(Dictionary $item): ArrayClass => $item["content"] ?? new ArrayClass());
        $texts = $parts->filter(fn(Dictionary $part): bool => $part["type"] === "output_text")->map(fn(Dictionary $part): string => (string)$part["text"]);
        $text = $texts->isEmpty ? null : $texts->join("");
        $toolCalls = $output->filter(fn(Dictionary $item): bool => $item["type"] === "function_call" && (!$isCut || $item["status"] === "completed"))->map(fn(Dictionary $item): LLMToolCall => $this->toolCallParser->parseEncoded($item["call_id"], $item["name"], $item["arguments"]));
        $stopReason = match (true) {
            $body->valueForKeyPath("incomplete_details.reason") === "content_filter" || $parts->contains(fn(Dictionary $part): bool => $part["type"] === "refusal") => LLMTurnStopReason::refusal,
            $isCut => LLMTurnStopReason::outputLimit,
            !$toolCalls->isEmpty => LLMTurnStopReason::toolUse,
            $text !== null => LLMTurnStopReason::completed,
            default => throw new LLMProviderException("The LLM provider returned a successful response without a message.", true)
        };
        /** @var int<0, max> $inputTokens */
        $inputTokens = (int)$body->valueForKeyPath("usage.input_tokens");
        /** @var int<0, max> $outputTokens */
        $outputTokens = (int)$body->valueForKeyPath("usage.output_tokens");
        /** @var int<0, max> $cacheReadInputTokens */
        $cacheReadInputTokens = (int)$body->valueForKeyPath("usage.input_tokens_details.cached_tokens");
        return new LLMTurn($text, $toolCalls, $inputTokens, $outputTokens, reasoningContent: $outputItems->isEmpty ? null : (string)json_encode($outputItems), stopReason: $stopReason, cacheReadInputTokens: $cacheReadInputTokens);
    }
}
