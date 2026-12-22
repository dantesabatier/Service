<?php

// PHPUnit intentionally owns the exception boundary for this test file.
/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\LLM\LLMAgent;
use Sabatier\Service\LLM\LLMAgentLoop;
use Sabatier\Service\LLM\LLMExecutionPolicy;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMProviderException;
use Sabatier\Service\LLM\LLMRun;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\LLM\LLMTurnStopReason;
use Sabatier\Service\LLM\VerifyingLLMAgentLoop;
use Sabatier\Service\LLM\WindowedLLMContextAssembler;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use Sabatier\Service\Testing\ConformanceLLMToolExecutor;

final class LLMAgentClosingAnswerTest extends TestCase
{
    private ConformanceLLMToolExecutor $executor {
        get => $this->executor ??= new ConformanceLLMToolExecutor();
    }

    #[Test]
    public function aRunAtItsIterationCapAnswersWithWhatItFound(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->toolTurn("a"), $this->toolTurn("b"), $this->answerTurn("partial answer")]));

        $run = $this->perform($client, maxIterations: 2);

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
        $this->assertFalse($run->isComplete);
        $this->assertTrue($run->isRetryable);
        $this->assertSame("partial answer", $run->closingAnswer);
        $this->assertSame("partial answer", $run->messages->last->content);
        $this->assertSame(2, $this->executor->calls->count);
        $this->assertSame(30, $run->inputTokens);
        $this->assertSame(6, $run->outputTokens);
    }

    #[Test]
    public function theClosingTurnExtendsThePreviousRequestWithoutChangingIt(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->toolTurn("a"), $this->toolTurn("b"), $this->answerTurn("partial answer")]));

        $run = $this->perform($client, maxIterations: 2);

        $closing = $client->requests[2];
        $this->assertSame($client->contents(1)->array, $client->contents(2)->prefix($client->requests[1]->count)->array);
        $this->assertSame($this->toolNames($client, 1), $this->toolNames($client, 2));
        $this->assertSame($client->systemPrompts[1], $client->systemPrompts[2]);
        $this->assertSame(LLMMessageRole::user, $closing->last->role);
        $this->assertTrue($closing->last->isCorrection);
        $this->assertFalse($run->messages->contains(fn(LLMMessage $message): bool => $message->role === LLMMessageRole::user));
    }

    #[Test]
    public function aRunOutOfToolCallsAnswersWithWhatItFound(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->toolTurn("a"), $this->toolTurn("b"), $this->answerTurn("partial answer")]));

        $run = $this->perform($client, new LLMExecutionPolicy(maxToolCalls: 1));

        $this->assertSame(LLMRunStopReason::toolCallLimit, $run->stopReason);
        $this->assertSame("partial answer", $run->closingAnswer);
        $this->assertSame(1, $this->executor->calls->count);
    }

    #[Test]
    public function aToolCalledInTheClosingTurnIsNeitherExecutedNorKept(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->toolTurn("a"), $this->toolTurn("b", "let me check once more")]));

        $run = $this->perform($client, maxIterations: 1);

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
        $this->assertNull($run->closingAnswer);
        $this->assertSame(1, $this->executor->calls->count);
        $this->assertSame(LLMMessageRole::tool, $run->messages->last->role);
        $this->assertSame(20, $run->inputTokens);
    }

    #[Test]
    #[DataProvider("unusableTurns")]
    public function aClosingTurnWithoutAWholeAnswerLeavesTheRunAsItWas(LLMTurn $turn): void
    {
        $run = $this->perform(new ReviewScriptedClient(new ArrayClass([$this->toolTurn("a"), $turn])), maxIterations: 1);

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
        $this->assertNull($run->failureReason);
        $this->assertNull($run->closingAnswer);
        $this->assertSame(2, $run->messages->count);
    }

    /** @return array<string, array{LLMTurn}> */
    public static function unusableTurns(): array
    {
        return [
            "empty" => [new LLMTurn(" ", new ArrayClass())],
            "cut short" => [new LLMTurn("The total is", new ArrayClass(), stopReason: LLMTurnStopReason::outputLimit)],
            "refused" => [new LLMTurn("I cannot", new ArrayClass(), stopReason: LLMTurnStopReason::refusal)],
        ];
    }

    #[Test]
    public function aProviderThatFailsInTheClosingTurnDoesNotReplaceTheLimit(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->toolTurn("a")]), function (int $request): void {
            if ($request === 1) {
                throw new LLMProviderException("The LLM provider returned HTTP 503", true);
            }
        });

        $run = $this->perform($client, maxIterations: 1);

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
        $this->assertNull($run->failureReason);
        $this->assertNull($run->closingAnswer);
    }

    #[Test]
    public function aRunWithoutTokensLeftDoesNotOpenAClosingTurn(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->toolTurn("a"), $this->toolTurn("b")]));

        $run = $this->perform($client, new LLMExecutionPolicy(maxToolCalls: 1, maxInputTokens: 20));

        $this->assertFalse($run->isComplete);
        $this->assertNull($run->closingAnswer);
        $this->assertSame(2, $client->requests->count);
    }

    #[Test]
    public function aRunWhoseContextIsFullDoesNotOpenAClosingTurn(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->toolTurn("a")]));
        $agent = new LLMAgent($client, $this->executor, 1, false, contextAssembler: new WindowedLLMContextAssembler(maximumMessages: 3));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "question")]));

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
        $this->assertSame(1, $client->requests->count);
    }

    #[Test]
    public function aRunTheModelConcludesHasNoClosingTurn(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->toolTurn("a"), $this->answerTurn("answer")]));

        $run = $this->perform($client, maxIterations: 2);

        $this->assertTrue($run->isComplete);
        $this->assertNull($run->closingAnswer);
        $this->assertSame(2, $client->requests->count);
    }

    #[Test]
    public function theClosingAnswerIsKeptWithoutItsReasoning(): void
    {
        $blocks = new ArrayClass([new Dictionary(["type" => "thinking", "thinking" => "…", "signature" => "s"])]);
        $client = new ReviewScriptedClient(new ArrayClass([$this->toolTurn("a"), new LLMTurn("partial answer", new ArrayClass(), thinkingBlocks: $blocks, reasoningContent: "…", contentBlocks: $blocks)]));

        $last = $this->perform($client, maxIterations: 1)->messages->last;

        $this->assertSame("partial answer", $last->content);
        $this->assertNull($last->thinkingBlocks);
        $this->assertNull($last->reasoningContent);
        $this->assertNull($last->contentBlocks);
    }

    #[Test]
    public function aRunThatRunsOutOfTurnsWhileCorrectingStillAnswers(): void
    {
        $rejection = new LLMTurn(null, new ArrayClass([new LLMToolCall("review", "submit_review", new Dictionary(["approved" => false, "corrections" => new ArrayClass(["Fix it."])]))]));
        $client = new ReviewScriptedClient(new ArrayClass([$this->answerTurn("wrong"), $rejection, $this->answerTurn("corrected")]));

        $run = $this->perform($client, maxIterations: 1, loop: new VerifyingLLMAgentLoop());

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
        $this->assertSame("corrected", $run->closingAnswer);
        $this->assertSame(1, $run->messages->count);
    }

    #[Test]
    public function aSubagentAtItsCapHandsOverItsProgress(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->subagentTurn(), $this->toolTurn("a"), $this->answerTurn("half of it"), $this->answerTurn("parent answer")]));
        $agent = new LLMAgent($client, $this->executor, executionPolicy: new LLMExecutionPolicy(maxSubagentIterations: 1));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "question")]));

        $this->assertTrue($run->isComplete);
        $this->assertStringContainsString("before finishing", (string)$run->messages[1]->content);
        $this->assertStringEndsWith("half of it", (string)$run->messages[1]->content);
        $this->assertFalse($run->messages[1]->isError);
    }

    #[Test]
    public function aSharedLimitReachedByASubagentLetsBothAnswer(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->subagentTurn(), $this->toolTurn("a"), $this->toolTurn("b"), $this->answerTurn("half of it"), $this->answerTurn("parent answer")]));
        $agent = new LLMAgent($client, $this->executor, executionPolicy: new LLMExecutionPolicy(maxToolCalls: 2));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "question")]));

        $this->assertSame(LLMRunStopReason::toolCallLimit, $run->stopReason);
        $this->assertSame("parent answer", $run->closingAnswer);
        $this->assertStringEndsWith("half of it", (string)$client->requests[4][2]->content);
        $this->assertSame(1, $this->executor->calls->count);
    }

    private function perform(ReviewScriptedClient $client, ?LLMExecutionPolicy $policy = null, int $maxIterations = 25, ?LLMAgentLoop $loop = null): LLMRun
    {
        $agent = new LLMAgent($client, $this->executor, $maxIterations, false, executionPolicy: $policy, loop: $loop);
        return $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "question")]), "system");
    }

    private function toolTurn(string $identifier, ?string $text = null): LLMTurn
    {
        return new LLMTurn($text, new ArrayClass([new LLMToolCall($identifier, "external_tool", new Dictionary(["value" => $identifier]))]), 10, 2);
    }

    private function subagentTurn(): LLMTurn
    {
        return new LLMTurn(null, new ArrayClass([new LLMToolCall("delegate", "run_subagent", new Dictionary(["task" => "look into it"]))]), 10, 2);
    }

    private function answerTurn(string $text): LLMTurn
    {
        return new LLMTurn($text, new ArrayClass(), 10, 2);
    }

    /**
     * @param ReviewScriptedClient $client
     * @param int $request
     * @return list<string>
     */
    private function toolNames(ReviewScriptedClient $client, int $request): array
    {
        /** @var list<string> */
        return $client->tools[$request]->map(fn(ToolDescriptor $tool): string => $tool->name)->array;
    }
}
