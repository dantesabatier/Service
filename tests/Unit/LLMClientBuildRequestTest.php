<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use JsonException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionMethod;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\URL;
use Sabatier\Service\LLM\AnthropicClient;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\LLM\OllamaClient;
use Sabatier\Service\LLM\OpenAIClient;
use Sabatier\Service\LLM\StandardLLMClient;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use stdClass;

/** Covers what each client puts on the wire: the per-provider fields a caller adds through `extraBody`, and how a failed tool result survives a format with no flag for one. */
final class LLMClientBuildRequestTest extends TestCase
{
    /** @throws ReflectionException */
    #[Test]
    public function mcpAnnotationsAreNotSentToModelProviders(): void
    {
        $tools = new ArrayClass([new ToolDescriptor("lookup", "Look up a record.", ["type" => "object"], annotations: ["readOnlyHint" => true])]);
        $endpoint = new URL("https://example.test/api");
        foreach ([new AnthropicClient(endpoint: $endpoint), new StandardLLMClient(endpoint: $endpoint), new OpenAIClient(endpoint: $endpoint), new OllamaClient(endpoint: $endpoint)] as $client) {
            $body = $this->buildRequestBody($client, tools: $tools);
            $tool = $body["tools"][0];
            $this->assertArrayNotHasKey("annotations", $tool);
            $this->assertArrayNotHasKey("annotations", $tool["function"] ?? $tool);
        }
    }

    /** @throws ReflectionException */
    #[Test]
    public function anthropicHonoursExtraBody(): void
    {
        $client = new AnthropicClient(endpoint: new URL("https://example.test/v1/messages"));
        $client->extraBody["temperature"] = 0.2;

        $body = $this->buildRequestBody($client);

        $this->assertSame(0.2, $body["temperature"]);
        $this->assertSame("user", $body["messages"][0]["role"]);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function extraBodyOverridesTheClientsOwnFieldOnCollision(): void
    {
        $client = new AnthropicClient(endpoint: new URL("https://example.test/v1/messages"));
        $client->extraBody["max_tokens"] = 64;

        $this->assertSame(64, $this->buildRequestBody($client)["max_tokens"]);
    }

    /** @throws ReflectionException */
    #[Test]
    public function everyClientHonoursExtraBody(): void
    {
        $anthropic = new AnthropicClient(endpoint: new URL("https://example.test/v1/messages"));
        $standard = new StandardLLMClient(endpoint: new URL("https://example.test/v1/chat/completions"));
        $ollama = new OllamaClient(endpoint: new URL("http://localhost:11434/api/chat"));
        $anthropic->extraBody["seed"] = 7;
        $standard->extraBody["seed"] = 7;
        $ollama->extraBody["seed"] = 7;

        $this->assertSame(7, $this->buildRequestBody($anthropic)["seed"]);
        $this->assertSame(7, $this->buildRequestBody($standard)["seed"]);
        $this->assertSame(7, $this->buildRequestBody($ollama)["options"]["seed"]);
    }

    /** @throws ReflectionException */
    #[Test]
    public function aFailedToolResultIsMarkedForProvidersWithoutAFailureFlag(): void
    {
        $standard = new StandardLLMClient(endpoint: new URL("https://example.test/v1/chat/completions"));
        $ollama = new OllamaClient(endpoint: new URL("http://localhost:11434/api/chat"));
        $messages = new ArrayClass([new LLMMessage(LLMMessageRole::tool, "the query was malformed", toolCallId: "call_1", isError: true)]);

        $this->assertSame("Error: the query was malformed", $this->buildRequestBody($standard, $messages)["messages"][0]["content"]);
        $this->assertSame("Error: the query was malformed", $this->buildRequestBody($ollama, $messages)["messages"][0]["content"]);
    }

    /** @throws ReflectionException */
    #[Test]
    public function aSuccessfulToolResultIsLeftAlone(): void
    {
        $standard = new StandardLLMClient(endpoint: new URL("https://example.test/v1/chat/completions"));
        $messages = new ArrayClass([new LLMMessage(LLMMessageRole::tool, "42 rows", toolCallId: "call_1")]);

        $this->assertSame("42 rows", $this->buildRequestBody($standard, $messages)["messages"][0]["content"]);
    }

    /** @throws ReflectionException */
    #[Test]
    public function anthropicKeepsUsingItsOwnFailureFlag(): void
    {
        $client = new AnthropicClient(endpoint: new URL("https://example.test/v1/messages"));
        $messages = new ArrayClass([new LLMMessage(LLMMessageRole::tool, "the query was malformed", toolCallId: "tu_1", isError: true)]);

        $toolResult = $this->buildRequestBody($client, $messages)["messages"][0]["content"][0];

        $this->assertTrue($toolResult["is_error"]);
        $this->assertSame("the query was malformed", $toolResult["content"]);
    }

    /**
     * @throws ReflectionException
     * @throws JsonException
     */
    #[Test]
    public function toolArgumentObjectsAndListsKeepTheirWireShapeAcrossProviders(): void
    {
        $calls = new ArrayClass([
            new LLMToolCall("empty", "probe", new Dictionary()),
            new LLMToolCall("nested", "probe", new Dictionary(["object" => new Dictionary(), "list" => new ArrayClass()])),
        ]);
        $messages = new ArrayClass([new LLMMessage(LLMMessageRole::assistant, null, $calls)]);

        $anthropic = $this->buildRequestObject(new AnthropicClient(endpoint: new URL("https://example.test/v1/messages")), $messages);
        $this->assertArgumentShapes($anthropic->messages[0]->content[0]->input, $anthropic->messages[0]->content[1]->input);

        $standard = $this->buildRequestObject(new StandardLLMClient(endpoint: new URL("https://example.test/v1/chat/completions")), $messages);
        $this->assertArgumentShapes(json_decode($standard->messages[0]->tool_calls[0]->function->arguments, flags: JSON_THROW_ON_ERROR), json_decode($standard->messages[0]->tool_calls[1]->function->arguments, flags: JSON_THROW_ON_ERROR));

        $ollama = $this->buildRequestObject(new OllamaClient(endpoint: new URL("http://localhost:11434/api/chat")), $messages);
        $this->assertArgumentShapes($ollama->messages[0]->tool_calls[0]->function->arguments, $ollama->messages[0]->tool_calls[1]->function->arguments);
    }

    /**
     * Gemini rejects a request whose earlier tool calls come back without the thought signature it attached to them.
     *
     * @throws JsonException
     * @throws ReflectionException
     */
    #[Test]
    public function standardClientSendsEachToolCallsExtraContentBack(): void
    {
        $calls = new ArrayClass([
            new LLMToolCall("signed", "probe", new Dictionary(), new Dictionary(["google" => new Dictionary(["thought_signature" => "c2ln"])])),
            new LLMToolCall("unsigned", "probe", new Dictionary()),
        ]);
        $messages = new ArrayClass([new LLMMessage(LLMMessageRole::assistant, null, $calls)]);

        $standard = $this->buildRequestObject(new StandardLLMClient(endpoint: new URL("https://example.test/v1/chat/completions")), $messages);

        $this->assertSame("c2ln", $standard->messages[0]->tool_calls[0]->extra_content->google->thought_signature);
        $this->assertObjectNotHasProperty("extra_content", $standard->messages[0]->tool_calls[1]);
    }

    /** @throws ReflectionException */
    #[Test]
    public function everyClientSendsTheImagesOfAMessage(): void
    {
        $images = new ArrayClass([new Dictionary(["mimeType" => "image/png", "data" => "QUJD"])]);
        $messages = new ArrayClass([new LLMMessage(LLMMessageRole::user, "look", images: $images)]);

        $anthropic = $this->buildRequestBody(new AnthropicClient(endpoint: new URL("https://example.test/v1/messages")), $messages);
        $standard = $this->buildRequestBody(new StandardLLMClient(endpoint: new URL("https://example.test/v1/chat/completions")), $messages);
        $ollama = $this->buildRequestBody(new OllamaClient(endpoint: new URL("http://localhost:11434/api/chat")), $messages);

        $this->assertSame("QUJD", $anthropic["messages"][0]["content"][0]["source"]["data"]);
        $this->assertSame([["type" => "image_url", "image_url" => ["url" => "data:image/png;base64,QUJD"]], ["type" => "text", "text" => "look"]], $standard["messages"][0]["content"]);
        $this->assertSame(["QUJD"], $ollama["messages"][0]["images"]);
    }

    /**
     * Anthropic rejects the whole request when an assistant message before the last one has no content, which is what a turn that spent its output limit thinking leaves in a stored history.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function anthropicLeavesOutAnAssistantMessageThatSaysNothing(): void
    {
        $messages = new ArrayClass([
            new LLMMessage(LLMMessageRole::user, "first"),
            new LLMMessage(LLMMessageRole::assistant, null, new ArrayClass()),
            new LLMMessage(LLMMessageRole::assistant, " \n"),
            new LLMMessage(LLMMessageRole::user, "second"),
        ]);

        $body = $this->buildRequestBody(new AnthropicClient(endpoint: new URL("https://example.test/v1/messages")), $messages);

        $this->assertSame([["role" => "user", "content" => "first"], ["role" => "user", "content" => "second"]], $body["messages"]);
    }

    /**
     * Anthropic checks each thinking block against what stood around it when it was written, so a turn that interleaves thinking has to go back as it came.
     *
     * @throws JsonException
     * @throws ReflectionException
     */
    #[Test]
    public function anthropicSendsATurnThatThoughtBackAsItCame(): void
    {
        $client = new AnthropicClient(endpoint: new URL("https://example.test/v1/messages"));
        $content = [
            ["type" => "thinking", "thinking" => "first", "signature" => "s1"],
            ["type" => "text", "text" => "Let me look."],
            ["type" => "redacted_thinking", "data" => "opaque"],
            ["type" => "thinking", "thinking" => "", "signature" => "s2"],
            ["type" => "tool_use", "id" => "tu_1", "name" => "probe", "input" => new stdClass()],
        ];
        $json = json_encode(["stop_reason" => "tool_use", "content" => $content], JSON_THROW_ON_ERROR);
        /** @var LLMTurn $turn */
        $turn = new ReflectionMethod($client, "parse")->invoke($client, Dictionary::dictionaryWithArray(json_decode($json), false));

        $messages = new ArrayClass([new LLMMessage(LLMMessageRole::assistant, $turn->text, $turn->toolCalls, thinkingBlocks: $turn->thinkingBlocks, contentBlocks: $turn->contentBlocks)]);

        $this->assertSame(3, $turn->thinkingBlocks?->count);
        $this->assertSame(json_encode($content, JSON_THROW_ON_ERROR), json_encode($this->buildRequestObject($client, $messages)->messages[0]->content, JSON_THROW_ON_ERROR));
    }

    /**
     * @throws JsonException
     * @throws ReflectionException
     */
    #[Test]
    public function aMessageWithoutThinkingIsSentWithEverythingElseInItsPlace(): void
    {
        $client = new AnthropicClient(endpoint: new URL("https://example.test/v1/messages"));
        $text = ["type" => "text", "text" => "Let me look."];
        $toolUse = ["type" => "tool_use", "id" => "tu_1", "name" => "probe", "input" => new stdClass()];
        $content = [["type" => "thinking", "thinking" => "", "signature" => "s1"], $text, ["type" => "redacted_thinking", "data" => "opaque"], $toolUse];
        /** @var LLMTurn $turn */
        $turn = new ReflectionMethod($client, "parse")->invoke($client, Dictionary::dictionaryWithArray(json_decode(json_encode(["stop_reason" => "tool_use", "content" => $content], JSON_THROW_ON_ERROR)), false));

        $message = new LLMMessage(LLMMessageRole::assistant, $turn->text, $turn->toolCalls, thinkingBlocks: $turn->thinkingBlocks, contentBlocks: $turn->contentBlocks)->withoutThinking();

        $this->assertNull($message->thinkingBlocks);
        $this->assertSame(json_encode([$text, $toolUse], JSON_THROW_ON_ERROR), json_encode($this->buildRequestObject($client, new ArrayClass([$message]))->messages[0]->content, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function onlyAnthropicWithoutAManualThinkingBudgetBindsThinkingToItsTools(): void
    {
        $adaptive = new AnthropicClient();
        $adaptive->extraBody["thinking"] = ["type" => "adaptive"];
        $manual = new AnthropicClient();
        $manual->extraBody["thinking"] = ["type" => "enabled", "budget_tokens" => 1024];

        $this->assertTrue(new AnthropicClient()->bindsThinkingToTools);
        $this->assertTrue($adaptive->bindsThinkingToTools);
        $this->assertFalse($manual->bindsThinkingToTools);
        $this->assertFalse(new StandardLLMClient()->bindsThinkingToTools);
        $this->assertFalse(new OllamaClient()->bindsThinkingToTools);
    }

    /**
     * The transport times out at the lesser of the request's interval and the session's, so a request left at `URLRequest`'s 60-second default cut every model off there, whatever the client was configured to wait.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function everyClientsRequestWaitsAsLongAsTheClientIsConfiguredTo(): void
    {
        foreach ([new AnthropicClient(endpoint: new URL("https://example.test/v1/messages")), new StandardLLMClient(endpoint: new URL("https://example.test/v1/chat/completions")), new OpenAIClient(endpoint: new URL("https://example.test/v1/responses")), new OllamaClient(endpoint: new URL("http://localhost:11434/api/chat"))] as $client) {
            $client->timeoutIntervalForRequest = 900;
            $request = new ReflectionMethod($client, "buildRequest")->invoke($client, new ArrayClass([new LLMMessage(LLMMessageRole::user, "hello")]), new ArrayClass(), null);
            $this->assertSame(900.0, $request->timeoutInterval, $client::class);
        }
    }

    /** @throws ReflectionException */
    #[Test]
    public function openAIClientSendsEveryMessageAsAnItem(): void
    {
        $calls = new ArrayClass([new LLMToolCall("call_1", "lookup", new Dictionary()), new LLMToolCall("call_2", "lookup", new Dictionary(["id" => 5]))]);
        $messages = new ArrayClass([
            new LLMMessage(LLMMessageRole::user, "hello"),
            new LLMMessage(LLMMessageRole::assistant, "looking", $calls, reasoningContent: "[{\"type\":\"reasoning\",\"summary\":[],\"encrypted_content\":\"QUJD\"}]"),
            new LLMMessage(LLMMessageRole::tool, "found", toolCallId: "call_1"),
            new LLMMessage(LLMMessageRole::tool, "missing", toolCallId: "call_2", isError: true),
        ]);

        $body = $this->buildRequestBody(new OpenAIClient(endpoint: new URL("https://example.test/v1/responses")), $messages);

        $this->assertFalse($body["store"]);
        $this->assertSame([
            ["role" => "user", "content" => "hello"],
            ["type" => "reasoning", "summary" => [], "encrypted_content" => "QUJD"],
            ["role" => "assistant", "content" => "looking"],
            ["type" => "function_call", "call_id" => "call_1", "name" => "lookup", "arguments" => "{}"],
            ["type" => "function_call", "call_id" => "call_2", "name" => "lookup", "arguments" => "{\"id\":5}"],
            ["type" => "function_call_output", "call_id" => "call_1", "output" => "found"],
            ["type" => "function_call_output", "call_id" => "call_2", "output" => "Error: missing"],
        ], $body["input"]);
    }

    /** @throws ReflectionException */
    #[Test]
    public function openAIClientSendsAMessageBackWithItsPhase(): void
    {
        $output = [
            ["type" => "reasoning", "encrypted_content" => "QUJD"],
            ["type" => "message", "role" => "assistant", "phase" => "commentary", "content" => [["type" => "output_text", "text" => "looking"]]],
        ];
        $messages = new ArrayClass([new LLMMessage(LLMMessageRole::assistant, "looking", new ArrayClass([new LLMToolCall("call_1", "lookup", new Dictionary())]), reasoningContent: (string)json_encode($output))]);

        $body = $this->buildRequestBody(new OpenAIClient(endpoint: new URL("https://example.test/v1/responses")), $messages);

        $this->assertSame([...$output, ["type" => "function_call", "call_id" => "call_1", "name" => "lookup", "arguments" => "{}"]], $body["input"]);
    }

    /** @throws ReflectionException */
    #[Test]
    public function openAIClientSendsItsToolsImagesAndExtraBody(): void
    {
        $client = new OpenAIClient(endpoint: new URL("https://example.test/v1/responses"));
        $client->extraBody["reasoning"] = ["effort" => "medium"];
        $images = new ArrayClass([new Dictionary(["mimeType" => "image/png", "data" => "QUJD"])]);
        $tools = new ArrayClass([new ToolDescriptor("lookup", "Look up a record.", ["type" => "object", "properties" => ["names" => ["type" => "array"]]])]);

        $body = $this->buildRequestBody($client, new ArrayClass([new LLMMessage(LLMMessageRole::user, "look", images: $images)]), $tools);

        $this->assertSame(["effort" => "medium"], $body["reasoning"]);
        $this->assertSame([["type" => "input_image", "image_url" => "data:image/png;base64,QUJD"], ["type" => "input_text", "text" => "look"]], $body["input"][0]["content"]);
        $this->assertSame("lookup", $body["tools"][0]["name"]);
        $this->assertFalse($body["tools"][0]["strict"]);
        $this->assertArrayHasKey("items", $body["tools"][0]["parameters"]["properties"]["names"]);
    }

    /** @throws ReflectionException */
    #[Test]
    public function openAIClientLeavesOutTheReasoningOfAnotherProvider(): void
    {
        $messages = new ArrayClass([new LLMMessage(LLMMessageRole::assistant, "done", reasoningContent: "First I looked it up.")]);

        $body = $this->buildRequestBody(new OpenAIClient(endpoint: new URL("https://example.test/v1/responses")), $messages);

        $this->assertSame([["role" => "assistant", "content" => "done"]], $body["input"]);
    }

    private function assertArgumentShapes(mixed $empty, mixed $nested): void
    {
        $this->assertInstanceOf(stdClass::class, $empty);
        $this->assertSame([], get_object_vars($empty));
        $this->assertInstanceOf(stdClass::class, $nested);
        $this->assertInstanceOf(stdClass::class, $nested->object);
        $this->assertSame([], $nested->list);
    }

    /**
     * @param LLMClient $client The provider whose request is inspected without sending it.
     * @param ArrayClass<LLMMessage>|null $messages The messages to format, or a minimal user message.
     * @param ArrayClass<ToolDescriptor> $tools The catalogue to format for the provider.
     * @return array<string, mixed>
     * @throws ReflectionException
     */
    private function buildRequestBody(LLMClient $client, ?ArrayClass $messages = null, ArrayClass $tools = new ArrayClass()): array
    {
        $messages ??= new ArrayClass([new LLMMessage(LLMMessageRole::user, "hello")]);
        $request = new ReflectionMethod($client, "buildRequest")->invoke($client, $messages, $tools, null);
        /** @var array<string, mixed> */
        return json_decode((string)$request->httpBody, true);
    }

    /**
     * @param LLMClient $client The provider whose JSON object is inspected without losing empty object/list distinctions.
     * @param ArrayClass<LLMMessage> $messages The messages to format.
     * @return stdClass
     * @throws JsonException
     * @throws ReflectionException
     */
    private function buildRequestObject(LLMClient $client, ArrayClass $messages): stdClass
    {
        $request = new ReflectionMethod($client, "buildRequest")->invoke($client, $messages, new ArrayClass(), null);
        /** @var stdClass */
        return json_decode((string)$request->httpBody, flags: JSON_THROW_ON_ERROR);
    }
}
