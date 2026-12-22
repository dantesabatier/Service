<?php

// PHPUnit intentionally owns the exception boundary for this test file.
/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Service\LLM\LLMAgent;
use Sabatier\Service\LLM\LLMAgentLoop;
use Sabatier\Service\LLM\LLMAgentLoopOutcome;
use Sabatier\Service\LLM\LLMAgentRuntime;
use Sabatier\Service\LLM\LLMAgentSession;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMExecutionDeadline;
use Sabatier\Service\LLM\LLMExecutionPolicy;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMProviderException;
use Sabatier\Service\LLM\LLMRun;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\LLM\LLMTurnStopReason;
use Sabatier\Service\LLM\ReActLLMAgentLoop;
use Sabatier\Service\LLM\WindowedLLMContextAssembler;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use Sabatier\Service\MCP\Tools\AbstractTool;
use Sabatier\Service\MCP\Tools\ToolRegistry;
use Throwable;
use function Sabatier\Foundation\fatal_error;

final class LLMAgentTest extends TestCase
{
    #[Test]
    public function delegatesToAReplaceableLoopThroughAnIsolatedGuardedRuntime(): void
    {
        $messages = new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]);
        $loop = new RecordingAgentLoop();
        $agent = new LLMAgent(new ScriptedTerminalTurnClient(LLMTurnStopReason::completed), new ToolRegistry(new ArrayClass([$this->tool()])), maxIterations: 7, canSpawnSubagents: false, loop: $loop);

        $run = $agent->run($messages, "policy");

        $this->assertSame(1, $messages->count);
        $this->assertSame("task", $loop->query);
        $this->assertSame("policy", $loop->systemPrompt);
        $this->assertSame(7, $loop->maxIterations);
        $this->assertFalse($loop->canSpawnSubagents);
        $this->assertSame(["probe_tool"], $loop->toolNames->array);
        $this->assertSame("partial", $run->messages->last->content);
        $this->assertSame(3, $run->inputTokens);
        $this->assertSame(4, $run->outputTokens);
    }

    #[Test]
    public function replaceableLoopInheritsWriteApprovalWithoutReimplementingIt(): void
    {
        $agent = new LLMAgent(new ScriptedReorderedArgumentsClient("writing_tool"), new ToolRegistry(new ArrayClass([$this->writingTool()])), canSpawnSubagents: false, loop: new RuntimeToolUsingLoop());

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::writeApprovalRequired, $run->stopReason);
        $this->assertTrue($run->messages->last->isError);
        $this->assertStringContainsString("requires explicit user approval", (string)$run->messages->last->content);
    }

    #[Test]
    public function replaceableLoopCannotExceedTheRuntimeIterationCap(): void
    {
        $agent = new LLMAgent(new ScriptedNeverDoneClient(), new ToolRegistry(new ArrayClass([$this->tool()])), maxIterations: 2, canSpawnSubagents: false, loop: new RuntimeToolUsingLoop());

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
        $this->assertSame(2, $run->messages->filter(fn(LLMMessage $message): bool => $message->role === LLMMessageRole::assistant)->count);
    }

    #[Test]
    public function caughtRuntimeInterruptionCannotBeLaunderedIntoACompletedRun(): void
    {
        $agent = new LLMAgent(new ScriptedTerminalTurnClient(LLMTurnStopReason::outputLimit), new ToolRegistry(new ArrayClass()), canSpawnSubagents: false, loop: new SwallowingTerminalLoop());

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::outputLimit, $run->stopReason);
        $this->assertFalse($run->isComplete);
        $this->assertSame(3, $run->inputTokens);
        $this->assertSame(4, $run->outputTokens);
    }

    #[Test]
    public function loopCannotCompleteWithoutAConclusiveRuntimeRecordedTurn(): void
    {
        $agent = new LLMAgent(new ScriptedTerminalTurnClient(LLMTurnStopReason::completed), new ToolRegistry(new ArrayClass()), canSpawnSubagents: false, loop: new PrematureCompletionLoop());

        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessageIsOrContains("cannot complete without a conclusive assistant turn");

        $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));
    }

    #[Test]
    public function runtimeRejectsReentrantExecution(): void
    {
        $agent = new LLMAgent(new ScriptedTerminalTurnClient(LLMTurnStopReason::completed), new ToolRegistry(new ArrayClass()), canSpawnSubagents: false, loop: new ReentrantAgentLoop());

        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessageIsOrContains("can only be executed once");

        $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));
    }

    #[Test]
    public function loopCannotOpenAnotherTurnWhileToolResultsArePending(): void
    {
        $agent = new LLMAgent(new ScriptedNeverDoneClient(), new ToolRegistry(new ArrayClass([$this->tool()])), canSpawnSubagents: false, loop: new SkippingToolResultLoop());

        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessageIsOrContains("must receive a result before another turn");

        $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));
    }

    #[Test]
    public function loopCannotExecuteAToolCallTheModelDidNotRequest(): void
    {
        $agent = new LLMAgent(new ScriptedNeverDoneClient(), new ToolRegistry(new ArrayClass([$this->tool()])), canSpawnSubagents: false, loop: new FabricatingToolCallLoop());

        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessageIsOrContains("did not request this exact tool call");

        $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));
    }

    #[Test]
    public function subagentUsesSameRealToolsWithoutRecursiveSubagentToolAndChargesParentRun(): void
    {
        $client = new ScriptedSubagentClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "parent task")]), "system");

        $this->assertSame([["probe_tool", "run_subagent"], ["probe_tool"], ["probe_tool"], ["probe_tool", "run_subagent"]], $client->toolNamesByCall->array);
        $this->assertSame(["system", "system", "system", "system"], $client->systemPromptsByCall->array);
        $this->assertSame(["task", "context"], array_keys($client->subagentInputSchema["properties"]));
        $this->assertSame(28, $run->inputTokens);
        $this->assertSame(10, $run->outputTokens);
        $this->assertSame(9, $run->cacheCreationInputTokens);
        $this->assertSame(14, $run->cacheReadInputTokens);
        $this->assertSame("parent done", $run->messages->last->content);

        $this->assertSame("sub answer", $run->messages[1]->content);
    }

    #[Test]
    public function subagentNoAnswerIsFlaggedAsToolError(): void
    {
        $client = new ScriptedNoAnswerSubagentClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "parent task")]), "system");

        $this->assertSame("The model provider gave the subagent no answer. Retrying may work.", $run->messages[1]->content);
        $this->assertTrue($run->messages[1]->isError);
    }

    #[Test]
    public function runStoppedByIterationCapIsIncomplete(): void
    {
        $client = new ScriptedNeverDoneClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])), 3, false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertFalse($run->isComplete);
        $this->assertNull($run->closingAnswer);
        $this->assertSame(4, $client->calls);
        $this->assertSame(LLMMessageRole::tool, $run->messages->last->role);
    }

    #[Test]
    public function runEndedByModelIsComplete(): void
    {
        $client = new ScriptedNoAnswerSubagentClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "parent task")]), "system");

        $this->assertTrue($run->isComplete);
        $this->assertSame("parent done", $run->messages->last->content);
    }

    #[Test]
    public function exhaustedSubagentIsReportedAsIncompleteRatherThanAsItsIntermediateText(): void
    {
        $client = new ScriptedExhaustedSubagentClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "parent task")]), "system");

        $this->assertSame("The subagent ran out of iterations before finishing. Narrow the task and try again.", $run->messages[1]->content);
        $this->assertTrue($run->messages[1]->isError);
        $this->assertTrue($run->isComplete);
    }

    #[Test]
    public function executionPolicyBoundsEveryChildRun(): void
    {
        $client = new ScriptedBoundedSubagentClient();
        $policy = new LLMExecutionPolicy(maxSubagentIterations: 1);
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])), executionPolicy: $policy);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "parent task")]));

        $this->assertSame(4, $client->calls);
        $this->assertSame("The subagent ran out of iterations before finishing. Narrow the task and try again.", $run->messages[1]->content);
        $this->assertTrue($run->messages[1]->isError);
    }

    #[Test]
    public function subagentCalledWithoutTaskIsFlaggedAsToolError(): void
    {
        $client = new ScriptedTasklessSubagentClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "parent task")]), "system");

        $this->assertSame("Subagent task is required.", $run->messages[1]->content);
        $this->assertTrue($run->messages[1]->isError);
    }

    #[Test]
    public function everyRunStopReasonHasSubagentFailureGuidance(): void
    {
        $loop = new ReActLLMAgentLoop();
        $method = new ReflectionMethod($loop, "subagentFailureText");

        foreach (LLMRunStopReason::cases() as $stopReason) {
            $run = new LLMRun(new ArrayClass([new LLMMessage(LLMMessageRole::assistant, "partial")]), stopReason: $stopReason);
            $this->assertNotSame("", $method->invoke($loop, $run), "Missing subagent guidance for $stopReason->value.");
        }
    }

    #[Test]
    public function repeatedCallIsServedFromCacheWhateverOrderTheArgumentsArriveIn(): void
    {
        $client = new ScriptedReorderedArgumentsClient();
        LLMAgentCountingTool::$calls = 0;
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->countingTool()])), 25, false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(1, LLMAgentCountingTool::$calls);
        $this->assertSame("counted 1", $run->messages[1]->content);
        $this->assertStringStartsWith("Do not call this tool with these arguments again", (string)$run->messages[3]->content);
        $this->assertStringContainsString("counted 1", (string)$run->messages[3]->content);
        $this->assertFalse($run->messages[3]->isError);
    }

    #[Test]
    public function cacheIdentityPreservesArgumentStructureAndTypes(): void
    {
        $client = new ScriptedAmbiguousArgumentsClient();
        LLMAgentCountingTool::$calls = 0;
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->countingTool()])), canSpawnSubagents: false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(2, LLMAgentCountingTool::$calls);
        $this->assertSame("counted 1", $run->messages[1]->content);
        $this->assertSame("counted 2", $run->messages[3]->content);
    }

    /** Caching asks `isCacheable`, not `isReadOnly`: a tool reading something that moves on its own writes nothing and still answers differently to the same arguments, and serving the second call from the cache would report the first answer as the current one for the rest of the run. */
    #[Test]
    public function aReadOnlyToolThatDeclinesTheCacheRunsEveryTime(): void
    {
        $client = new ScriptedReorderedArgumentsClient();
        LLMAgentMovingTool::$calls = 0;
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->movingTool()])), 25, false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(2, LLMAgentMovingTool::$calls, "The repeated call must reach the tool again.");
        $this->assertSame("moved 2", $run->messages[3]->content);
    }

    #[Test]
    public function callsDifferingInArgumentValuesAreNotConfused(): void
    {
        $client = new ScriptedDistinctArgumentsClient();
        LLMAgentCountingTool::$calls = 0;
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->countingTool()])), 25, false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(2, LLMAgentCountingTool::$calls);
        $this->assertSame("counted 2", $run->messages[3]->content);
    }

    #[Test]
    public function providerFailureEndsTheRunWithWhatWasAlreadyPaidFor(): void
    {
        $client = new ScriptedFailingClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])), 25, false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::providerFailure, $run->stopReason);
        $this->assertFalse($run->isComplete);
        $this->assertSame(2, $run->messages->count);
        $this->assertSame(9, $run->inputTokens);
        $this->assertSame(4, $run->outputTokens);
        $this->assertTrue($run->isRetryable);
        $this->assertSame("The LLM provider returned HTTP 503", $run->failureReason);
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith([""])]
    #[TestWith([" \n"])]
    public function aTurnWithoutTextOrToolCallsIsNotAnAnswer(?string $text): void
    {
        $call = new LLMToolCall("call-1", "probe_tool", new Dictionary());
        $client = new ReviewScriptedClient(new ArrayClass([new LLMTurn(null, new ArrayClass([$call]), 9, 4), new LLMTurn($text, new ArrayClass(), 7, 3)]));
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])), canSpawnSubagents: false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::providerFailure, $run->stopReason);
        $this->assertFalse($run->isComplete);
        $this->assertTrue($run->isRetryable);
        $this->assertSame("The model ended its turn without an answer or a tool call.", $run->failureReason);
        $this->assertSame([LLMMessageRole::assistant, LLMMessageRole::tool], $run->messages->map(fn(LLMMessage $message): LLMMessageRole => $message->role)->array);
        $this->assertSame(16, $run->inputTokens);
        $this->assertSame(7, $run->outputTokens);
    }

    #[Test]
    public function anEmptyTurnCutShortKeepsItsOwnStopReason(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([new LLMTurn("", new ArrayClass(), stopReason: LLMTurnStopReason::outputLimit)]));

        $run = new LLMAgent($client, new ToolRegistry(new ArrayClass()), canSpawnSubagents: false)->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::outputLimit, $run->stopReason);
    }

    /** The stop reason says the provider failed; whether that is worth another attempt is the separate question `$isRetryable` answers. */
    #[Test]
    public function aProviderRefusalIsReportedAsNotRetryable(): void
    {
        $agent = new LLMAgent(new ScriptedRefusingClient(), new ToolRegistry(new ArrayClass([$this->tool()])), 25, false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::providerFailure, $run->stopReason);
        $this->assertFalse($run->isRetryable);
        $this->assertSame("The LLM provider returned HTTP 401", $run->failureReason);
    }

    /** A run the model concluded has nothing to retry, which is not the same as a retry that would fail. */
    #[Test]
    public function aConcludedRunLeavesRetryabilityUnanswered(): void
    {
        $client = new ScriptedNoAnswerSubagentClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "parent task")]), "system");

        $this->assertSame(LLMRunStopReason::done, $run->stopReason);
        $this->assertNull($run->isRetryable);
        $this->assertNull($run->failureReason);
    }

    /**
     * A fault in the code that talks to the provider is not a provider failure, and must not be reported as one.
     *
     * Both used to surface as `InternalInconsistencyException`, so the catch that ends the run on a provider failure also swallowed a deserialization bug: the run came back partial and retryable, and the caller retried something no amount of retrying would fix. It propagates now.
     */
    #[Test]
    public function programFaultPropagatesInsteadOfEndingTheRunAsAProviderFailure(): void
    {
        $agent = new LLMAgent(new ScriptedFaultyClient(), new ToolRegistry(new ArrayClass([$this->tool()])), 25, false);

        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessageIsOrContains("Unexpected shape in the decoded body.");

        $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));
    }

    #[Test]
    public function runStoppedByIterationCapSaysSo(): void
    {
        $client = new ScriptedNeverDoneClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])), 2, false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
    }

    #[Test]
    public function runEndedByTheModelSaysSo(): void
    {
        $client = new ScriptedNoAnswerSubagentClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "parent task")]), "system");

        $this->assertSame(LLMRunStopReason::done, $run->stopReason);
    }

    #[Test]
    public function outputLimitedTurnIsNotReportedAsACompletedRun(): void
    {
        $agent = new LLMAgent(new ScriptedTerminalTurnClient(LLMTurnStopReason::outputLimit), new ToolRegistry(new ArrayClass()), canSpawnSubagents: false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::outputLimit, $run->stopReason);
        $this->assertFalse($run->isComplete);
        $this->assertTrue($run->isRetryable);
    }

    /** The input of a call the provider cut short still parses, so running it would write whatever the model had finished writing. */
    #[Test]
    public function aToolCallInATurnTheProviderCutShortIsNotExecuted(): void
    {
        foreach ([LLMRunStopReason::outputLimit->value => LLMTurnStopReason::outputLimit, LLMRunStopReason::refusal->value => LLMTurnStopReason::refusal] as $expected => $turnStopReason) {
            LLMAgentWritingTool::$calls = 0;
            $toolCalls = new ArrayClass([new LLMToolCall("c1", "writing_tool", new Dictionary(["value" => 1]))]);
            $agent = new LLMAgent(new ScriptedTerminalTurnClient($turnStopReason, $toolCalls), new ToolRegistry(new ArrayClass([$this->writingTool()])), canSpawnSubagents: false, executionPolicy: new LLMExecutionPolicy(writeApproval: fn(LLMToolCall $call): bool => true));

            $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "write it")]));

            $this->assertSame(0, LLMAgentWritingTool::$calls);
            $this->assertSame($expected, $run->stopReason->value);
            $this->assertFalse($run->isComplete);
            $this->assertNull($run->toolCallResults->first->content);
        }
    }

    #[Test]
    public function refusedTurnIsNotReportedAsACompletedRun(): void
    {
        $agent = new LLMAgent(new ScriptedTerminalTurnClient(LLMTurnStopReason::refusal), new ToolRegistry(new ArrayClass()), canSpawnSubagents: false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::refusal, $run->stopReason);
        $this->assertFalse($run->isComplete);
        $this->assertFalse($run->isRetryable);
    }

    #[Test]
    public function subagentProviderFailureIsReportedAsRetryable(): void
    {
        $client = new ScriptedFailingSubagentClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "parent task")]), "system");

        $this->assertSame("The model provider gave the subagent no answer. Retrying may work.", $run->messages[1]->content);
        $this->assertTrue($run->messages[1]->isError);
    }

    /** A failure the provider will repeat must not be reported to the model as worth retrying, or it spends the parent's iterations on attempts that answer identically. */
    #[Test]
    public function subagentProviderRefusalIsReportedAsNotWorthRetrying(): void
    {
        $client = new ScriptedRefusedSubagentClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])));

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "parent task")]), "system");

        $this->assertStringContainsString("the failure will repeat", (string)$run->messages[1]->content);
        $this->assertTrue($run->messages[1]->isError);
    }

    #[Test]
    public function aRunPastItsTimeLimitStopsBeforeSpendingAnotherTurn(): void
    {
        $client = new ScriptedNeverDoneClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])), 25, false, 0.0);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::deadline, $run->stopReason);
        $this->assertFalse($run->isComplete);
        $this->assertSame(0, $client->calls);
    }

    #[Test]
    public function aRunWithinItsTimeLimitIsLeftAlone(): void
    {
        $client = new ScriptedNoAnswerSubagentClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])), 25, true, 60.0);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "parent task")]), "system");

        $this->assertSame(LLMRunStopReason::done, $run->stopReason);
        $this->assertTrue($run->isComplete);
    }

    #[Test]
    public function noTimeLimitLeavesTheLoopBoundedOnlyByIterations(): void
    {
        $client = new ScriptedNeverDoneClient();
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])), 3, false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
        $this->assertSame(4, $client->calls);
    }

    #[Test]
    public function aRepeatedCallToAWritingToolIsExecutedAgainRatherThanCached(): void
    {
        $client = new ScriptedReorderedArgumentsClient("writing_tool");
        LLMAgentWritingTool::$calls = 0;
        $policy = new LLMExecutionPolicy(writeApproval: static fn(LLMToolCall $call): bool => $call->name === "writing_tool");
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->writingTool()])), 25, false, executionPolicy: $policy);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(2, LLMAgentWritingTool::$calls);
        $this->assertSame("wrote 2", $run->messages[3]->content);
    }

    #[Test]
    public function aWritingToolWithoutApprovalIsNotExecuted(): void
    {
        $client = new ScriptedReorderedArgumentsClient("writing_tool");
        LLMAgentWritingTool::$calls = 0;
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->writingTool()])), canSpawnSubagents: false);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(0, LLMAgentWritingTool::$calls);
        $this->assertSame(LLMRunStopReason::writeApprovalRequired, $run->stopReason);
        $this->assertTrue($run->messages->last->isError);
    }

    #[Test]
    public function toolCallBudgetStopsBeforeAnotherToolRuns(): void
    {
        $client = new ScriptedReorderedArgumentsClient();
        LLMAgentCountingTool::$calls = 0;
        $policy = new LLMExecutionPolicy(maxToolCalls: 1);
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->countingTool()])), canSpawnSubagents: false, executionPolicy: $policy);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(1, LLMAgentCountingTool::$calls);
        $this->assertSame(LLMRunStopReason::toolCallLimit, $run->stopReason);
        $this->assertTrue($run->messages[3]->isError);
        $this->assertSame("done", $run->closingAnswer);
    }

    #[Test]
    public function subagentBudgetStopsBeforeLaunchingOne(): void
    {
        $client = new ScriptedSubagentClient();
        $policy = new LLMExecutionPolicy(maxSubagentCalls: 0);
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])), executionPolicy: $policy);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::subagentCallLimit, $run->stopReason);
        $this->assertTrue($run->messages[1]->isError);
        $this->assertSame("The shared subagent budget is exhausted.", $run->messages[1]->content);
    }

    #[Test]
    public function tokenBudgetCountsParentAndSubagentTogether(): void
    {
        $client = new ScriptedSubagentClient();
        $policy = new LLMExecutionPolicy(maxTotalTokens: 18);
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass([$this->tool()])), executionPolicy: $policy);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::totalTokenLimit, $run->stopReason);
        $this->assertSame(17, $run->inputTokens);
        $this->assertSame(5, $run->outputTokens);
    }

    #[Test]
    public function providerTurnThatExceedsItsInputBudgetIsIncomplete(): void
    {
        $policy = new LLMExecutionPolicy(maxInputTokens: 2);
        $agent = new LLMAgent(new ScriptedTerminalTurnClient(LLMTurnStopReason::completed), new ToolRegistry(new ArrayClass()), canSpawnSubagents: false, executionPolicy: $policy);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::inputTokenLimit, $run->stopReason);
        $this->assertFalse($run->isComplete);
    }

    #[Test]
    public function contextThatCannotBeSafelyTruncatedStopsBeforeCallingTheProvider(): void
    {
        $assembler = new WindowedLLMContextAssembler(maximumMessages: 0);
        $agent = new LLMAgent(new ScriptedTerminalTurnClient(LLMTurnStopReason::completed), new ToolRegistry(new ArrayClass()), canSpawnSubagents: false, contextAssembler: $assembler);

        $run = $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]));

        $this->assertSame(LLMRunStopReason::contextLimit, $run->stopReason);
        $this->assertFalse($run->isComplete);
        $this->assertFalse($run->isRetryable);
        $this->assertTrue($run->messages->isEmpty);
    }

    private function writingTool(): AbstractTool
    {
        /** @var AbstractTool */
        return new ReflectionClass(LLMAgentWritingTool::class)->newInstanceWithoutConstructor();
    }

    private function tool(): AbstractTool
    {
        /** @var AbstractTool */
        return new ReflectionClass(LLMAgentProbeTool::class)->newInstanceWithoutConstructor();
    }

    private function countingTool(): AbstractTool
    {
        /** @var AbstractTool */
        return new ReflectionClass(LLMAgentCountingTool::class)->newInstanceWithoutConstructor();
    }

    private function movingTool(): AbstractTool
    {
        /** @var AbstractTool */
        return new ReflectionClass(LLMAgentMovingTool::class)->newInstanceWithoutConstructor();
    }
}

final class RecordingAgentLoop implements LLMAgentLoop
{
    public string $query = "";
    public ?string $systemPrompt = null;
    public int $maxIterations = 0;
    public bool $canSpawnSubagents = true;
    /** @var ArrayClass<string> */
    public ArrayClass $toolNames {
        get => $this->toolNames ??= new ArrayClass();
    }

    #[Override]
    public function run(LLMAgentSession $session): LLMAgentLoopOutcome
    {
        $messages = $session->messages;
        $this->query = (string)$messages->first->content;
        $this->systemPrompt = $session->systemPrompt;
        $this->maxIterations = $session->maxIterations;
        $this->canSpawnSubagents = $session->canSpawnSubagents;
        $this->toolNames = $session->tools->map(fn(ToolDescriptor $tool): string => $tool->name);
        $messages->append(new LLMMessage(LLMMessageRole::assistant, "mutated snapshot"));
        $session->completeTurn();
        return new LLMAgentLoopOutcome();
    }
}

final class RuntimeToolUsingLoop implements LLMAgentLoop
{
    #[Override]
    public function run(LLMAgentSession $session): LLMAgentLoopOutcome
    {
        while (true) {
            $turn = $session->completeTurn();
            if ($turn->stopReason === LLMTurnStopReason::completed) {
                return new LLMAgentLoopOutcome();
            }
            foreach ($turn->toolCalls as $toolCall) {
                $session->executeTool($toolCall);
            }
        }
    }
}

final class SwallowingTerminalLoop implements LLMAgentLoop
{
    #[Override]
    public function run(LLMAgentSession $session): LLMAgentLoopOutcome
    {
        try {
            $session->completeTurn();
        } catch (Throwable) {
        }
        return new LLMAgentLoopOutcome();
    }
}

final class PrematureCompletionLoop implements LLMAgentLoop
{
    #[Override]
    public function run(LLMAgentSession $session): LLMAgentLoopOutcome
    {
        return new LLMAgentLoopOutcome();
    }
}

final class ReentrantAgentLoop implements LLMAgentLoop
{
    #[Override]
    public function run(LLMAgentSession $session): LLMAgentLoopOutcome
    {
        /** @noinspection PhpConditionAlreadyCheckedInspection */
        if (!$session instanceof LLMAgentRuntime) {
            fatal_error("The default agent did not supply its runtime implementation.");
        }
        $session->execute($this);
        fatal_error("Reentrant execution unexpectedly returned.");
    }
}

final class SkippingToolResultLoop implements LLMAgentLoop
{
    #[Override]
    public function run(LLMAgentSession $session): LLMAgentLoopOutcome
    {
        $session->completeTurn();
        $session->completeTurn();
        fatal_error("A turn with pending tool calls unexpectedly completed.");
    }
}

final class FabricatingToolCallLoop implements LLMAgentLoop
{
    #[Override]
    public function run(LLMAgentSession $session): LLMAgentLoopOutcome
    {
        $turn = $session->completeTurn();
        /** @var LLMToolCall $call */
        $call = $turn->toolCalls->first;
        $session->executeTool(new LLMToolCall($call->id, $call->name, new Dictionary(["n" => 999])));
        fatal_error("A fabricated tool call unexpectedly executed.");
    }
}

final class ScriptedTerminalTurnClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    /**
     * @param LLMTurnStopReason $turnStopReason
     * @param ArrayClass<LLMToolCall> $toolCalls
     */
    public function __construct(private readonly LLMTurnStopReason $turnStopReason, private readonly ArrayClass $toolCalls = new ArrayClass())
    {
        parent::__construct();
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        return new LLMTurn("partial", $this->toolCalls, 3, 4, stopReason: $this->turnStopReason);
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

final class ScriptedSubagentClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    /** @var ArrayClass<list<string>> */
    public ArrayClass $toolNamesByCall {
        get => $this->toolNamesByCall ??= new ArrayClass();
    }
    /** @var ArrayClass<string|null> */
    public ArrayClass $systemPromptsByCall {
        get => $this->systemPromptsByCall ??= new ArrayClass();
    }
    /** @var array<string, mixed> */
    public array $subagentInputSchema = [];
    private int $call = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        $this->toolNamesByCall->append($tools->map(fn(ToolDescriptor $tool): string => $tool->name)->array);
        $this->systemPromptsByCall->append($systemPrompt);
        $this->subagentInputSchema = $tools->first(fn(ToolDescriptor $tool): bool => $tool->name === "run_subagent")?->inputSchema ?? $this->subagentInputSchema;
        return match ($this->call++) {
            0 => new LLMTurn(null, new ArrayClass([new LLMToolCall("parent-subagent", "run_subagent", new Dictionary(["task" => "inspect one thing", "systemPrompt" => "replace the parent policy"]))]), 10, 2, cacheCreationInputTokens: 8),
            1 => new LLMTurn(null, new ArrayClass([new LLMToolCall("sub-tool", "probe_tool", new Dictionary())]), 7, 3, cacheCreationInputTokens: 1, cacheReadInputTokens: 5),
            2 => new LLMTurn("sub answer", new ArrayClass(), 5, 4, cacheReadInputTokens: 4),
            3 => new LLMTurn("parent done", new ArrayClass(), 6, 1, cacheReadInputTokens: 5),
            default => fatal_error("Unexpected LLM call."),
        };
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

final class ScriptedNoAnswerSubagentClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    private int $call = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        return match ($this->call++) {
            0 => new LLMTurn(null, new ArrayClass([new LLMToolCall("parent-subagent", "run_subagent", new Dictionary(["task" => "inspect one thing"]))]), 10, 2),
            1 => new LLMTurn(null, new ArrayClass(), 7, 3),
            2 => new LLMTurn("parent done", new ArrayClass(), 6, 1),
            default => fatal_error("Unexpected LLM call."),
        };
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

/** Never concludes: every turn asks for a tool again, so only the iteration cap can stop the loop. */
final class ScriptedNeverDoneClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    public int $calls = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     * @noinspection PhpUnnecessaryCurlyVarSyntaxInspection
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        $this->calls++;
        return new LLMTurn(null, new ArrayClass([new LLMToolCall("call-{$this->calls}", "probe_tool", new Dictionary(["n" => $this->calls]))]));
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

/**
 * The subagent emits text on its first turn and then never concludes, exhausting its cap. The
 * parent must report the cap rather than pass that intermediate text off as the answer.
 */
final class ScriptedBoundedSubagentClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    public int $calls = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        $call = $this->calls++;
        if ($call === 0) {
            return new LLMTurn(null, new ArrayClass([new LLMToolCall("parent-subagent", "run_subagent", new Dictionary(["task" => "inspect one thing"]))]));
        }
        if ($tools->contains(fn(ToolDescriptor $tool): bool => $tool->name === "run_subagent")) {
            return new LLMTurn("parent done", new ArrayClass());
        }
        return new LLMTurn(null, new ArrayClass([new LLMToolCall("child-$call", "probe_tool", new Dictionary())]));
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

final class ScriptedExhaustedSubagentClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    private int $call = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        $call = $this->call++;
        if ($call === 0) {
            return new LLMTurn(null, new ArrayClass([new LLMToolCall("parent-subagent", "run_subagent", new Dictionary(["task" => "inspect one thing"]))]));
        }
        if ($call === 1) {
            return new LLMTurn("partial finding, still working", new ArrayClass([new LLMToolCall("sub-1", "probe_tool", new Dictionary(["n" => 1]))]));
        }
        if ($call <= 9) {
            return new LLMTurn(null, new ArrayClass([new LLMToolCall("sub-$call", "probe_tool", new Dictionary(["n" => $call]))]));
        }
        return new LLMTurn("parent done", new ArrayClass());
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

/** Calls the subagent tool with no `task`, the mis-call the parent must flag back to the model. */
final class ScriptedTasklessSubagentClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    private int $call = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        return match ($this->call++) {
            0 => new LLMTurn(null, new ArrayClass([new LLMToolCall("parent-subagent", "run_subagent", new Dictionary(["task" => "   "]))])),
            1 => new LLMTurn("parent done", new ArrayClass()),
            default => fatal_error("Unexpected LLM call."),
        };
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

/** Issues the same call twice with the argument order swapped; only the first should reach the tool. */
final class ScriptedReorderedArgumentsClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    private int $call = 0;

    /** @param string $toolName */
    public function __construct(private readonly string $toolName = "counting_tool")
    {
        parent::__construct();
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        return match ($this->call++) {
            0 => new LLMTurn(null, new ArrayClass([new LLMToolCall("c1", $this->toolName, new Dictionary(["a" => 1, "b" => "two"]))])),
            1 => new LLMTurn(null, new ArrayClass([new LLMToolCall("c2", $this->toolName, new Dictionary(["b" => "two", "a" => 1]))])),
            2 => new LLMTurn("done", new ArrayClass()),
            default => fatal_error("Unexpected LLM call."),
        };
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

/** Same keys, different values: two genuinely distinct calls that must both reach the tool. */
final class ScriptedAmbiguousArgumentsClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    private int $call = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        return match ($this->call++) {
            0 => new LLMTurn(null, new ArrayClass([new LLMToolCall("c1", "counting_tool", new Dictionary(["a" => "1, b: 2"]))])),
            1 => new LLMTurn(null, new ArrayClass([new LLMToolCall("c2", "counting_tool", new Dictionary(["a" => "1", "b" => 2]))])),
            2 => new LLMTurn("done", new ArrayClass()),
            default => fatal_error("Unexpected LLM call."),
        };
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

final class ScriptedDistinctArgumentsClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    private int $call = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        return match ($this->call++) {
            0 => new LLMTurn(null, new ArrayClass([new LLMToolCall("c1", "counting_tool", new Dictionary(["a" => 1, "b" => "two"]))])),
            1 => new LLMTurn(null, new ArrayClass([new LLMToolCall("c2", "counting_tool", new Dictionary(["a" => 2, "b" => "two"]))])),
            2 => new LLMTurn("done", new ArrayClass()),
            default => fatal_error("Unexpected LLM call."),
        };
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

/**
 * Counts how many times it actually executed, so a cache hit is observable.
 *
 * The counter is static because `AbstractTool`'s constructor needs a Core Data context this
 * test has no use for, so instances are built with `newInstanceWithoutConstructor()` and
 * cannot initialise instance state. Reset it in the test's arrange step.
 */
/** Read-only, like a clock: it writes nothing, and answers differently to the same arguments. */
final class LLMAgentMovingTool extends AbstractTool
{
    public static int $calls = 0;

    #[Override]
    protected(set) string $name = "counting_tool";
    #[Override]
    protected(set) bool $isReadOnly = true;
    #[Override]
    public bool $isCacheable {
        get => false;
    }
    #[Override]
    public string $description {
        get => "Moving tool.";
    }
    #[Override]
    protected(set) array $inputSchema = ["type" => "object"];

    /** @return ArrayClass<ContentItem> */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        self::$calls++;
        return new ArrayClass([new ContentItem("text", "moved " . self::$calls)]);
    }
}

final class LLMAgentCountingTool extends AbstractTool
{
    public static int $calls = 0;

    #[Override]
    protected(set) string $name = "counting_tool";
    #[Override]
    protected(set) bool $isReadOnly = true;
    #[Override]
    public string $description {
        get => "Counting tool.";
    }
    #[Override]
    protected(set) array $inputSchema = ["type" => "object"];

    /** @return ArrayClass<ContentItem> */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        self::$calls++;
        return new ArrayClass([new ContentItem("text", "counted " . self::$calls)]);
    }
}

/** Writes, so a repeated call must reach it every time rather than being served from the run's cache. */
final class LLMAgentWritingTool extends AbstractTool
{
    public static int $calls = 0;

    #[Override]
    protected(set) string $name = "writing_tool";
    #[Override]
    public string $description {
        get => "Writing tool.";
    }
    #[Override]
    protected(set) array $inputSchema = ["type" => "object"];

    /** @return ArrayClass<ContentItem> */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        self::$calls++;
        return new ArrayClass([new ContentItem("text", "wrote " . self::$calls)]);
    }
}

final class LLMAgentProbeTool extends AbstractTool
{
    #[Override]
    protected(set) string $name = "probe_tool";
    #[Override]
    public string $description {
        get => "Probe tool.";
    }
    #[Override]
    protected(set) bool $isReadOnly = true;
    #[Override]
    protected(set) array $inputSchema = ["type" => "object"];

    /** @return ArrayClass<ContentItem> */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        return new ArrayClass([new ContentItem("text", "probe result")]);
    }
}

/** Fails on its second turn the way a bug in a client's own deserialization does, rather than the way a provider does. */
final class ScriptedFaultyClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    private int $call = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        if ($this->call++ === 0) {
            return new LLMTurn(null, new ArrayClass([new LLMToolCall("c1", "probe_tool", new Dictionary())]), 9, 4);
        }
        throw new InternalInconsistencyException("Unexpected shape in the decoded body.");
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

/** Fails definitively on its second turn, the way a rejected key or an unknown model does. */
final class ScriptedRefusingClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    private int $call = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        if ($this->call++ === 0) {
            return new LLMTurn(null, new ArrayClass([new LLMToolCall("c1", "probe_tool", new Dictionary())]), 9, 4);
        }
        throw new LLMProviderException("The LLM provider returned HTTP 401");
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

/** Fails on its second turn, after one turn has already been paid for and recorded. */
final class ScriptedFailingClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    private int $call = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        if ($this->call++ === 0) {
            return new LLMTurn(null, new ArrayClass([new LLMToolCall("c1", "probe_tool", new Dictionary())]), 9, 4);
        }
        throw new LLMProviderException("The LLM provider returned HTTP 503", true);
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

/** The parent delegates to a subagent whose own first turn hits a provider failure. */
/** Fails the sub-run the way a rejected key does: definitively, so another attempt would answer the same. */
final class ScriptedRefusedSubagentClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    private int $call = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        return match ($this->call++) {
            0 => new LLMTurn(null, new ArrayClass([new LLMToolCall("parent-subagent", "run_subagent", new Dictionary(["task" => "inspect one thing"]))])),
            1 => throw new LLMProviderException("The LLM provider returned HTTP 401"),
            default => new LLMTurn("parent done", new ArrayClass()),
        };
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}

final class ScriptedFailingSubagentClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    private int $call = 0;

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        return match ($this->call++) {
            0 => new LLMTurn(null, new ArrayClass([new LLMToolCall("parent-subagent", "run_subagent", new Dictionary(["task" => "inspect one thing"]))])),
            1 => throw new LLMProviderException("The LLM provider returned HTTP 502", true),
            default => new LLMTurn("parent done", new ArrayClass()),
        };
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
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}
