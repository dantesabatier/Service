<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use stdClass;

/**
 * Abstract base for LLM provider integrations.
 *
 * Transport, timeouts and retries come from `ProviderClient`. Subclasses own request serialization (`buildRequest`) and
 * response deserialization (`parse`), covering provider-specific wire formats (headers, message
 * structure, tool schemas, token fields). The public surface is `complete`, which executes one
 * request–response cycle and returns an `LLMTurn`.
 */
abstract class LLMClient extends ProviderClient
{
    private const string unansweredToolCall = "No result was received before the previous run stopped. Do not assume this call succeeded.";
    /** @var string API version header value sent with every request. */
    abstract public string $version {
        get;
    }
    /** @var int Maximum output tokens to request from the model. */
    abstract public int $maxTokens {
        get;
    }
    /** @var Dictionary<mixed> Per-provider request-body fields merged over the built body; opaque keys the client neither interprets nor validates, overriding its own values on collision. */
    public Dictionary $extraBody {
        get => $this->extraBody ??= new Dictionary();
    }
    /** @var bool Whether the provider rejects the thinking of earlier turns once the tools it was written with change. A run then sends those turns without it. */
    public bool $bindsThinkingToTools {
        get => false;
    }

    #[Override]
    protected string $providerDescription = "The LLM provider";
    protected LLMToolCallParser $toolCallParser {
        get => $this->toolCallParser ??= new LLMToolCallParser();
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @return URLRequest
     */
    abstract protected function buildRequest(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null): URLRequest;

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    abstract protected function parse(Dictionary $body): LLMTurn;

    /**
     * Sends one request to the LLM and returns the resulting turn. A tool call the messages leave without a result is sent with one saying so, because providers reject a call nothing answers.
     *
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline The shared run deadline, or `null` outside an agent run.
     * @return LLMTurn The normalized provider turn.
     * @throws LLMDeadlineExceededException When the shared execution window expires.
     * @throws LLMProviderException When the provider cannot return a usable turn.
     */
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        $deadline?->enforce();
        $request = $this->buildRequest($this->answeringEveryToolCall($messages), $tools, $systemPrompt);
        $deadline?->enforce();
        $body = $this->send($request, $deadline);
        $turn = $this->parse($body);
        $deadline?->enforce();
        return $turn;
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @return ArrayClass<LLMMessage>
     */
    private function answeringEveryToolCall(ArrayClass $messages): ArrayClass
    {
        /** @var ArrayClass<LLMMessage> $answered */
        $answered = new ArrayClass();
        /** @var ArrayClass<LLMToolCall> $unanswered */
        $unanswered = new ArrayClass();
        foreach ($messages as $message) {
            if ($message->role === LLMMessageRole::tool) {
                $unanswered = $unanswered->filter(fn(LLMToolCall $call): bool => $call->id !== $message->toolCallId);
            } else {
                $answered->appendContentsOf($unanswered->map($this->unansweredResult(...)));
                /** @var ArrayClass<LLMToolCall> $unanswered */
                $unanswered = $message->toolCalls ?? new ArrayClass();
            }
            $answered->append($message);
        }
        return $answered->appendingContentsOf($unanswered->map($this->unansweredResult(...)));
    }

    private function unansweredResult(LLMToolCall $call): LLMMessage
    {
        return new LLMMessage(LLMMessageRole::tool, self::unansweredToolCall, toolCallId: $call->id, isError: true);
    }

    /**
     * Anthropic carries the distinction natively (`is_error`), so a failed result stays recognizable there. The OpenAI and Ollama tool messages have no such field, and without a marker in the text a failure reaches the model looking exactly like a successful result — so it treats the error message as the answer instead of correcting the call. The prefix restores what the format drops.
     *
     * @param string|null $content The tool result text, or `null` when the tool returned none.
     * @param bool $isError Whether the tool call this message reports failed.
     * @return string
     */
    protected function toolResultText(?string $content, bool $isError): string
    {
        $text = $content ?? "";
        return $isError ? "Error: $text" : $text;
    }

    /**
     * A Dictionary represents a JSON object even when it is empty, whereas exposing its backing
     * array would encode an empty one as `[]`. Providers require tool arguments to remain objects.
     *
     * @param Dictionary<mixed> $arguments
     * @return stdClass
     */
    protected function toolArguments(Dictionary $arguments): stdClass
    {
        return $arguments->reduce(new stdClass(), function (stdClass $carry, mixed $value, string $key): stdClass {
            $carry->{$key} = $this->toolArgumentValue($value);
            return $carry;
        });
    }

    private function toolArgumentValue(mixed $value): mixed
    {
        if ($value instanceof Dictionary) {
            return $this->toolArguments($value);
        }
        if ($value instanceof ArrayClass) {
            return $value->map($this->toolArgumentValue(...))->array;
        }
        if (is_array($value)) {
            return array_map($this->toolArgumentValue(...), $value);
        }
        return $value;
    }

    /**
     * OpenAI requires array-typed properties to have an `items` field.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    protected function normalizeSchema(array $schema): array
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
}
