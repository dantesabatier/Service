<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionMethod;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Nil;
use Sabatier\Foundation\Set;
use Sabatier\Service\LLM\LLMProviderException;
use Sabatier\Service\LLM\AnthropicClient;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\LLM\LLMTurnStopReason;
use Sabatier\Service\LLM\OllamaClient;
use Sabatier\Service\LLM\OpenAIClient;
use Sabatier\Service\LLM\StandardLLMClient;

/**
 * Covers the provider-specific deserialization each client owns, the layer `LLMAgentTest` deliberately scripts past.
 *
 * Every case feeds a raw JSON body decoded exactly as {@see LLMClient::send()} decodes it, so a test fails on the wire format the provider actually sends rather than on a hand-built `Dictionary` that already assumes the shape under test.
 */
final class LLMClientParseTest extends TestCase
{
    /** @throws ReflectionException */
    #[Test]
    public function chatCompletionsUsageIsCountedUnderItsOwnKeys(): void
    {
        $turn = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"message\":{\"content\":\"hi\"}}],\"usage\":{\"prompt_tokens\":137,\"completion_tokens\":42}}");

        $this->assertSame(137, $turn->inputTokens);
        $this->assertSame(42, $turn->outputTokens);
    }

    /** @throws ReflectionException */
    #[Test]
    public function chatCompletionsCachedTokensAreReportedAsCacheReads(): void
    {
        $turn = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"message\":{\"content\":\"hi\"}}],\"usage\":{\"prompt_tokens\":137,\"completion_tokens\":42,\"prompt_tokens_details\":{\"cached_tokens\":100}}}");

        $this->assertSame(137, $turn->inputTokens);
        $this->assertSame(100, $turn->cacheReadInputTokens);
        $this->assertSame(0, $turn->cacheCreationInputTokens);
    }

    /** @throws ReflectionException */
    #[Test]
    public function responsesApiUsageIsStillCounted(): void
    {
        $turn = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"message\":{\"content\":\"hi\"}}],\"usage\":{\"input_tokens\":11,\"output_tokens\":5}}");

        $this->assertSame(11, $turn->inputTokens);
        $this->assertSame(5, $turn->outputTokens);
    }

    /** @throws ReflectionException */
    #[Test]
    public function standardClientReportsTheProviderErrorBody(): void
    {
        $this->expectException(LLMProviderException::class);

        $this->parse(new StandardLLMClient(), "{\"error\":{\"message\":\"model not found\",\"type\":\"invalid_request_error\"}}");
    }

    /** @throws ReflectionException */
    #[Test]
    public function standardClientDistinguishesCompletionOutputLimitAndRefusal(): void
    {
        $completed = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"finish_reason\":\"stop\",\"message\":{\"content\":\"done\"}}]}");
        $limited = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"finish_reason\":\"length\",\"message\":{\"content\":\"partial\"}}]}");
        $refused = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"finish_reason\":\"content_filter\",\"message\":{\"content\":null}}]}");

        $this->assertSame(LLMTurnStopReason::completed, $completed->stopReason);
        $this->assertSame(LLMTurnStopReason::outputLimit, $limited->stopReason);
        $this->assertSame(LLMTurnStopReason::refusal, $refused->stopReason);
    }

    /** @throws ReflectionException */
    #[Test]
    public function standardClientRejectsAnEmptySuccessfulResponse(): void
    {
        $this->expectException(LLMProviderException::class);

        $this->parse(new StandardLLMClient(), "{}");
    }

    /** @throws ReflectionException */
    #[Test]
    public function standardClientCallWithoutArgumentsYieldsAnEmptyDictionary(): void
    {
        $turn = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"message\":{\"content\":null,\"tool_calls\":[{\"id\":\"call_1\",\"function\":{\"name\":\"probe_tool\",\"arguments\":\"{}\"}}]}}]}");

        $this->assertSame(1, $turn->toolCalls->count);
        $this->assertInstanceOf(Dictionary::class, $turn->toolCalls[0]->arguments);
        $this->assertTrue($turn->toolCalls[0]->arguments->isEmpty);
        $this->assertFalse($turn->isDone);
    }

    /** @throws ReflectionException */
    #[Test]
    public function standardClientKeepsTheExtraContentOfEachToolCall(): void
    {
        $turn = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"message\":{\"tool_calls\":[{\"id\":\"call_1\",\"function\":{\"name\":\"probe_tool\",\"arguments\":\"{}\"},\"extra_content\":{\"google\":{\"thought_signature\":\"c2ln\"}}},{\"id\":\"call_2\",\"function\":{\"name\":\"probe_tool\",\"arguments\":\"{}\"}}]}}]}");

        $extraContent = $turn->toolCalls[0]->extraContent;
        $this->assertNotNull($extraContent);
        $this->assertSame("c2ln", $extraContent["google"]["thought_signature"]);
        $this->assertNull($turn->toolCalls[1]->extraContent);
    }

    /** @throws ReflectionException */
    #[Test]
    public function standardClientPreservesObjectAndListArgumentShapes(): void
    {
        $turn = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"message\":{\"tool_calls\":[{\"id\":\"call_1\",\"function\":{\"name\":\"probe_tool\",\"arguments\":\"{\\\"object\\\":{},\\\"list\\\":[]}\"}}]}}]}");
        $arguments = $turn->toolCalls[0]->arguments;

        $this->assertInstanceOf(Dictionary::class, $arguments["object"]);
        $this->assertInstanceOf(ArrayClass::class, $arguments["list"]);
    }

    /** @throws ReflectionException */
    #[Test]
    public function standardClientMarksMalformedJSONToolArgumentsForCorrection(): void
    {
        $call = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"message\":{\"tool_calls\":[{\"id\":\"call_1\",\"function\":{\"name\":\"probe_tool\",\"arguments\":\"{\"}}]}}]}")->toolCalls[0];

        $this->assertStringContainsString("malformed JSON", (string)$call->argumentsError);
        $this->assertTrue($call->arguments->isEmpty);
    }

    /** @throws ReflectionException */
    #[Test]
    public function standardClientTakesEmptyArgumentsForACallWithoutArguments(): void
    {
        $call = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"message\":{\"tool_calls\":[{\"id\":\"call_1\",\"function\":{\"name\":\"probe_tool\",\"arguments\":\"\"}}]}}]}")->toolCalls[0];

        $this->assertNull($call->argumentsError);
        $this->assertTrue($call->arguments->isEmpty);
    }

    /** @throws ReflectionException */
    #[Test]
    public function standardClientMarksToolArgumentsThatDecodeAsAListForCorrection(): void
    {
        $call = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"message\":{\"tool_calls\":[{\"id\":\"call_1\",\"function\":{\"name\":\"probe_tool\",\"arguments\":\"[]\"}}]}}]}")->toolCalls[0];

        $this->assertStringContainsString("not a JSON object", (string)$call->argumentsError);
        $this->assertTrue($call->arguments->isEmpty);
    }

    /** @throws ReflectionException */
    #[Test]
    public function standardClientRejectsAToolCallWithoutAnIdentifier(): void
    {
        $this->expectException(LLMProviderException::class);
        $this->expectExceptionMessageIsOrContains("without a non-empty id");

        $this->parse(new StandardLLMClient(), "{\"choices\":[{\"message\":{\"tool_calls\":[{\"id\":\"\",\"function\":{\"name\":\"probe_tool\",\"arguments\":\"{}\"}}]}}]}");
    }

    /** @throws ReflectionException */
    #[Test]
    public function anthropicKeepsEveryTextBlockRatherThanTheLastOne(): void
    {
        $turn = $this->parse(new AnthropicClient(), "{\"content\":[{\"type\":\"text\",\"text\":\"first. \"},{\"type\":\"tool_use\",\"id\":\"tu_1\",\"name\":\"probe_tool\",\"input\":{}},{\"type\":\"text\",\"text\":\"second.\"}],\"usage\":{\"input_tokens\":9,\"output_tokens\":3}}");

        $this->assertSame("first. second.", $turn->text);
        $this->assertSame(1, $turn->toolCalls->count);
        $this->assertSame(9, $turn->inputTokens);
        $this->assertSame(3, $turn->outputTokens);
    }

    /** @throws ReflectionException */
    #[Test]
    public function anthropicTurnWithoutATextBlockHasNoText(): void
    {
        $turn = $this->parse(new AnthropicClient(), "{\"content\":[{\"type\":\"tool_use\",\"id\":\"tu_1\",\"name\":\"probe_tool\",\"input\":{\"n\":1}}]}");

        $this->assertNull($turn->text);
        $this->assertSame(1, $turn->toolCalls->count);
    }

    /** @throws ReflectionException */
    #[Test]
    public function anthropicClientMarksToolInputThatIsAListForCorrection(): void
    {
        $call = $this->parse(new AnthropicClient(), "{\"content\":[{\"type\":\"tool_use\",\"id\":\"tu_1\",\"name\":\"probe_tool\",\"input\":[]}]}")->toolCalls[0];

        $this->assertStringContainsString("not a JSON object", (string)$call->argumentsError);
        $this->assertTrue($call->arguments->isEmpty);
    }

    /** @throws ReflectionException */
    #[Test]
    public function anthropicClientRejectsAToolCallWithoutAName(): void
    {
        $this->expectException(LLMProviderException::class);
        $this->expectExceptionMessageIsOrContains("without a non-empty name");

        $this->parse(new AnthropicClient(), "{\"content\":[{\"type\":\"tool_use\",\"id\":\"tu_1\",\"input\":{}}]}");
    }

    /** @throws ReflectionException */
    #[Test]
    public function anthropicReportsTheProviderErrorBody(): void
    {
        $this->expectException(LLMProviderException::class);

        $this->parse(new AnthropicClient(), "{\"type\":\"error\",\"error\":{\"type\":\"overloaded_error\",\"message\":\"Overloaded\"}}");
    }

    /** @throws ReflectionException */
    #[Test]
    public function anthropicClientDistinguishesCompletionOutputLimitAndRefusal(): void
    {
        $completed = $this->parse(new AnthropicClient(), "{\"stop_reason\":\"end_turn\",\"content\":[{\"type\":\"text\",\"text\":\"done\"}]}");
        $limited = $this->parse(new AnthropicClient(), "{\"stop_reason\":\"max_tokens\",\"content\":[{\"type\":\"text\",\"text\":\"partial\"}]}");
        $refused = $this->parse(new AnthropicClient(), "{\"stop_reason\":\"refusal\",\"content\":[]}");

        $this->assertSame(LLMTurnStopReason::completed, $completed->stopReason);
        $this->assertSame(LLMTurnStopReason::outputLimit, $limited->stopReason);
        $this->assertSame(LLMTurnStopReason::refusal, $refused->stopReason);
    }

    /**
     * Anthropic closes the JSON of a call cut off by the limit, so its input parses as a valid object that lacks what the model had not written yet.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function aToolCallInATurnTheProviderCutShortIsNotAToolUse(): void
    {
        $call = "{\"type\":\"tool_use\",\"id\":\"tu_1\",\"name\":\"probe_tool\",\"input\":{\"n\":1}}";
        $standardCall = "{\"tool_calls\":[{\"id\":\"call_1\",\"function\":{\"name\":\"probe_tool\",\"arguments\":\"{}\"}}]}";
        $anthropicLimited = $this->parse(new AnthropicClient(), "{\"stop_reason\":\"max_tokens\",\"content\":[$call]}");
        $anthropicOverflowed = $this->parse(new AnthropicClient(), "{\"stop_reason\":\"model_context_window_exceeded\",\"content\":[$call]}");
        $anthropicRefused = $this->parse(new AnthropicClient(), "{\"stop_reason\":\"refusal\",\"content\":[$call]}");
        $anthropicUse = $this->parse(new AnthropicClient(), "{\"stop_reason\":\"tool_use\",\"content\":[$call]}");
        $standardLimited = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"finish_reason\":\"length\",\"message\":$standardCall}]}");
        $standardFiltered = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"finish_reason\":\"content_filter\",\"message\":$standardCall}]}");
        $standardUse = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"finish_reason\":\"tool_calls\",\"message\":$standardCall}]}");
        $ollamaLimited = $this->parse(new OllamaClient(), "{\"done\":true,\"done_reason\":\"length\",\"message\":{\"tool_calls\":[{\"function\":{\"name\":\"probe_tool\"}}]}}");
        $ollamaUse = $this->parse(new OllamaClient(), "{\"done\":true,\"done_reason\":\"stop\",\"message\":{\"tool_calls\":[{\"function\":{\"name\":\"probe_tool\"}}]}}");

        $this->assertSame(LLMTurnStopReason::outputLimit, $anthropicLimited->stopReason);
        $this->assertSame(LLMTurnStopReason::outputLimit, $anthropicOverflowed->stopReason);
        $this->assertSame(LLMTurnStopReason::refusal, $anthropicRefused->stopReason);
        $this->assertSame(LLMTurnStopReason::toolUse, $anthropicUse->stopReason);
        $this->assertSame(LLMTurnStopReason::outputLimit, $standardLimited->stopReason);
        $this->assertSame(LLMTurnStopReason::refusal, $standardFiltered->stopReason);
        $this->assertSame(LLMTurnStopReason::toolUse, $standardUse->stopReason);
        $this->assertSame(LLMTurnStopReason::outputLimit, $ollamaLimited->stopReason);
        $this->assertSame(LLMTurnStopReason::toolUse, $ollamaUse->stopReason);
    }

    /** @throws ReflectionException */
    #[Test]
    public function standardClientLeavesOutACallWhoseArgumentsTheLimitCutShort(): void
    {
        $turn = $this->parse(new StandardLLMClient(), "{\"choices\":[{\"finish_reason\":\"length\",\"message\":{\"tool_calls\":[{\"id\":\"call_1\",\"function\":{\"name\":\"probe_tool\",\"arguments\":\"{}\"}},{\"id\":\"call_2\",\"function\":{\"name\":\"probe_tool\",\"arguments\":\"{\\\"n\\\":\"}}]}}]}");

        $this->assertSame(LLMTurnStopReason::outputLimit, $turn->stopReason);
        $this->assertSame(1, $turn->toolCalls->count);
        $this->assertSame("call_1", $turn->toolCalls->first->id);
    }

    /** @throws ReflectionException */
    #[Test]
    public function ollamaUsageIsCountedUnderItsOwnKeys(): void
    {
        $turn = $this->parse(new OllamaClient(), "{\"message\":{\"content\":\"hi\"},\"prompt_eval_count\":64,\"eval_count\":8}");

        $this->assertSame("hi", $turn->text);
        $this->assertSame(64, $turn->inputTokens);
        $this->assertSame(8, $turn->outputTokens);
    }

    /** @throws ReflectionException */
    #[Test]
    public function ollamaCallWithoutArgumentsYieldsAnEmptyDictionary(): void
    {
        $turn = $this->parse(new OllamaClient(), "{\"message\":{\"content\":null,\"tool_calls\":[{\"function\":{\"name\":\"probe_tool\"}}]}}");

        $this->assertSame(1, $turn->toolCalls->count);
        $this->assertTrue($turn->toolCalls[0]->arguments->isEmpty);
    }

    /** @throws ReflectionException */
    #[Test]
    public function ollamaCallsAreToldApartWithinATurnAndAcrossTurns(): void
    {
        $client = new OllamaClient();
        $response = "{\"message\":{\"tool_calls\":[{\"function\":{\"name\":\"probe_tool\"}},{\"function\":{\"name\":\"probe_tool\"}}]}}";
        $calls = $this->parse($client, $response)->toolCalls->appendingContentsOf($this->parse($client, $response)->toolCalls);

        $this->assertSame(4, new Set($calls->map(fn(LLMToolCall $call): string => $call->id))->count);
    }

    /** @throws ReflectionException */
    #[Test]
    public function ollamaClientMarksToolArgumentsThatAreAListForCorrection(): void
    {
        $call = $this->parse(new OllamaClient(), "{\"message\":{\"tool_calls\":[{\"function\":{\"name\":\"probe_tool\",\"arguments\":[]}}]}}")->toolCalls[0];

        $this->assertStringContainsString("not a JSON object", (string)$call->argumentsError);
        $this->assertTrue($call->arguments->isEmpty);
    }

    /** @throws ReflectionException */
    #[Test]
    public function ollamaClientRejectsAToolCallWithoutAName(): void
    {
        $this->expectException(LLMProviderException::class);
        $this->expectExceptionMessageIsOrContains("without a non-empty name");

        $this->parse(new OllamaClient(), "{\"message\":{\"tool_calls\":[{\"function\":{\"arguments\":{}}}]}}");
    }

    /** @throws ReflectionException */
    #[Test]
    public function ollamaReportsTheProviderErrorBody(): void
    {
        $this->expectException(LLMProviderException::class);

        $this->parse(new OllamaClient(), "{\"error\":\"model \\\"nope\\\" not found\"}");
    }

    /** @throws ReflectionException */
    #[Test]
    public function ollamaClientDistinguishesCompletionAndOutputLimit(): void
    {
        $completed = $this->parse(new OllamaClient(), "{\"done\":true,\"done_reason\":\"stop\",\"message\":{\"content\":\"done\"}}");
        $limited = $this->parse(new OllamaClient(), "{\"done\":true,\"done_reason\":\"length\",\"message\":{\"content\":\"partial\"}}");

        $this->assertSame(LLMTurnStopReason::completed, $completed->stopReason);
        $this->assertSame(LLMTurnStopReason::outputLimit, $limited->stopReason);
    }

    /** @return iterable<string, array{LLMClient, string}> */
    public static function nullArgumentProvider(): iterable
    {
        $arguments = "{\"values\":{\"note\":null,\"isValid\":true},\"limit\":null}";
        yield "standard" => [new StandardLLMClient(), sprintf("{\"choices\":[{\"message\":{\"content\":null,\"tool_calls\":[{\"id\":\"1\",\"function\":{\"name\":\"update\",\"arguments\":%s}}]}}]}", json_encode($arguments, JSON_THROW_ON_ERROR))];
        yield "openai" => [new OpenAIClient(), sprintf("{\"status\":\"completed\",\"output\":[{\"type\":\"function_call\",\"call_id\":\"1\",\"name\":\"update\",\"arguments\":%s}]}", json_encode($arguments, JSON_THROW_ON_ERROR))];
        yield "anthropic" => [new AnthropicClient(), "{\"stop_reason\":\"tool_use\",\"content\":[{\"type\":\"text\",\"text\":\"ok\"},{\"type\":\"tool_use\",\"id\":\"1\",\"name\":\"update\",\"input\":$arguments}]}"];
        yield "ollama" => [new OllamaClient(), "{\"message\":{\"content\":null,\"tool_calls\":[{\"function\":{\"name\":\"update\",\"arguments\":$arguments}}]}}"];
    }

    /** @throws ReflectionException */
    #[Test]
    #[DataProvider("nullArgumentProvider")]
    public function aNullWrittenInsideAnArgumentIsKept(LLMClient $client, string $json): void
    {
        $arguments = $this->parse($client, $json)->toolCalls[0]->arguments;

        $this->assertInstanceOf(Nil::class, $arguments["values"]["note"]);
        $this->assertFalse($arguments->offsetExists("limit"));
        $this->assertSame("{\"values\":{\"note\":null,\"isValid\":true}}", json_encode($arguments, JSON_THROW_ON_ERROR));
    }

    /** @throws ReflectionException */
    #[Test]
    public function openAIClientReadsATurnThatCallsATool(): void
    {
        $turn = $this->parse(new OpenAIClient(), "{\"status\":\"completed\",\"error\":null,\"output\":[{\"type\":\"reasoning\",\"summary\":[],\"encrypted_content\":\"QUJD\"},{\"type\":\"function_call\",\"id\":\"fc_1\",\"call_id\":\"call_1\",\"name\":\"lookup\",\"arguments\":\"{\\\"id\\\":5}\",\"status\":\"completed\"}],\"usage\":{\"input_tokens\":137,\"input_tokens_details\":{\"cached_tokens\":100},\"output_tokens\":42}}");

        $this->assertSame(LLMTurnStopReason::toolUse, $turn->stopReason);
        $this->assertNull($turn->text);
        $this->assertSame("call_1", $turn->toolCalls[0]->id);
        $this->assertSame(5, $turn->toolCalls[0]->arguments["id"]);
        $this->assertSame("[{\"type\":\"reasoning\",\"summary\":[],\"encrypted_content\":\"QUJD\"}]", $turn->reasoningContent);
        $this->assertSame([137, 100, 42], [$turn->inputTokens, $turn->cacheReadInputTokens, $turn->outputTokens]);
    }

    /** @throws ReflectionException */
    #[Test]
    public function openAIClientKeepsTheMessagesThatSayTheirPhase(): void
    {
        $turn = $this->parse(new OpenAIClient(), "{\"status\":\"completed\",\"output\":[{\"type\":\"reasoning\",\"encrypted_content\":\"QUJD\"},{\"type\":\"message\",\"role\":\"assistant\",\"phase\":\"commentary\",\"content\":[{\"type\":\"output_text\",\"text\":\"looking\"}]},{\"type\":\"function_call\",\"call_id\":\"1\",\"name\":\"lookup\",\"arguments\":\"{}\"}]}");

        $this->assertSame("looking", $turn->text);
        $this->assertSame("[{\"type\":\"reasoning\",\"encrypted_content\":\"QUJD\"},{\"type\":\"message\",\"role\":\"assistant\",\"phase\":\"commentary\",\"content\":[{\"type\":\"output_text\",\"text\":\"looking\"}]}]", $turn->reasoningContent);
    }

    /** @throws ReflectionException */
    #[Test]
    public function openAIClientDistinguishesCompletionOutputLimitAndRefusal(): void
    {
        $completed = $this->parse(new OpenAIClient(), "{\"status\":\"completed\",\"output\":[{\"type\":\"message\",\"content\":[{\"type\":\"output_text\",\"text\":\"hi \"},{\"type\":\"output_text\",\"text\":\"there\"}]}]}");
        $limited = $this->parse(new OpenAIClient(), "{\"status\":\"incomplete\",\"incomplete_details\":{\"reason\":\"max_output_tokens\"},\"output\":[{\"type\":\"function_call\",\"call_id\":\"1\",\"name\":\"lookup\",\"arguments\":\"{\\\"id\",\"status\":\"incomplete\"}]}");
        $filtered = $this->parse(new OpenAIClient(), "{\"status\":\"incomplete\",\"incomplete_details\":{\"reason\":\"content_filter\"},\"output\":[]}");
        $refused = $this->parse(new OpenAIClient(), "{\"status\":\"completed\",\"output\":[{\"type\":\"message\",\"content\":[{\"type\":\"refusal\",\"refusal\":\"no\"}]}]}");

        $this->assertSame(LLMTurnStopReason::completed, $completed->stopReason);
        $this->assertSame("hi there", $completed->text);
        $this->assertNull($completed->reasoningContent);
        $this->assertSame(LLMTurnStopReason::outputLimit, $limited->stopReason);
        $this->assertTrue($limited->toolCalls->isEmpty);
        $this->assertSame(LLMTurnStopReason::refusal, $filtered->stopReason);
        $this->assertSame(LLMTurnStopReason::refusal, $refused->stopReason);
    }

    /** @throws ReflectionException */
    #[Test]
    public function openAIClientReportsTheProviderErrorBody(): void
    {
        $this->expectException(LLMProviderException::class);
        $this->expectExceptionMessage("model not found");

        $this->parse(new OpenAIClient(), "{\"status\":\"failed\",\"error\":{\"code\":\"server_error\",\"message\":\"model not found\"}}");
    }

    /** @throws ReflectionException */
    #[Test]
    public function openAIClientRejectsAnEmptySuccessfulResponse(): void
    {
        $this->expectException(LLMProviderException::class);

        $this->parse(new OpenAIClient(), "{\"status\":\"completed\",\"output\":[]}");
    }

    /**
     * @param LLMClient $client
     * @param string $json
     * @return LLMTurn
     * @throws ReflectionException
     */
    private function parse(LLMClient $client, string $json): LLMTurn
    {
        $body = new ReflectionMethod($client, "body")->invoke($client, json_decode($json) ?? []);
        /** @var LLMTurn */
        return new ReflectionMethod($client, "parse")->invoke($client, $body);
    }
}
