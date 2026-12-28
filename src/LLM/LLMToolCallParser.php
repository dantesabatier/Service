<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use JsonException;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Nil;
use stdClass;

/** Normalizes the provider-specific tool-call envelope without validating domain argument types. */
final class LLMToolCallParser
{
    /**
     * Parses a tool call whose arguments arrive as JSON text. Empty text means the call takes no arguments.
     *
     * @param mixed $id The provider-assigned call identifier.
     * @param mixed $name The requested tool name.
     * @param mixed $arguments The JSON-encoded argument object.
     * @return LLMToolCall
     * @throws LLMProviderException The call has no usable identity or its arguments are not encoded as text.
     */
    public function parseEncoded(mixed $id, mixed $name, mixed $arguments): LLMToolCall
    {
        if (!is_string($arguments)) {
            throw new LLMProviderException("The LLM provider returned tool arguments that are not encoded as JSON.");
        }
        if (trim($arguments) === "") {
            return $this->parseObject($id, $name, new Dictionary());
        }
        try {
            $decoded = json_decode($arguments, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return $this->unreadableCall($id, $name, "are malformed JSON ({$exception->getMessage()})");
        }
        return $this->parseObject($id, $name, $decoded instanceof stdClass ? $this->arguments($decoded) : $decoded);
    }

    /**
     * Parses a tool call whose arguments have already been decoded.
     *
     * @param mixed $id The provider-assigned call identifier.
     * @param mixed $name The requested tool name.
     * @param mixed $arguments The decoded argument object.
     * @return LLMToolCall
     * @throws LLMProviderException The call has no usable identity.
     */
    public function parseObject(mixed $id, mixed $name, mixed $arguments): LLMToolCall
    {
        return $arguments instanceof Dictionary ? new LLMToolCall($this->identity($id, "id"), $this->identity($name, "name"), $arguments) : $this->unreadableCall($id, $name, "are not a JSON object");
    }

    /**
     * Converts decoded arguments without losing the `null` a call writes inside one of them, which is how it asks to clear a value. An argument that is itself `null` is one left out.
     *
     * @param stdClass $decoded The argument object as `json_decode` returns it.
     * @return Dictionary<mixed>
     */
    public function arguments(stdClass $decoded): Dictionary
    {
        return Dictionary::dictionaryWithArray($decoded)->filter(fn(mixed $value): bool => !$value instanceof Nil);
    }

    private function unreadableCall(mixed $id, mixed $name, string $problem): LLMToolCall
    {
        return new LLMToolCall($this->identity($id, "id"), $this->identity($name, "name"), new Dictionary(), argumentsError: "The arguments of this call $problem, so it was not executed. Call the tool again with its arguments as a JSON object.");
    }

    private function identity(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === "") {
            throw new LLMProviderException("The LLM provider returned a tool call without a non-empty $field.");
        }
        return $value;
    }
}
