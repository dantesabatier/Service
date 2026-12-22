<?php

// PHPUnit intentionally owns the exception boundary for this test file.
/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Service\LLM\InProcessLLMToolExecutor;
use Sabatier\Service\LLM\LLMAgent;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMClock;
use Sabatier\Service\LLM\LLMExecutionDeadline;
use Sabatier\Service\LLM\LLMExecutionPolicy;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMRun;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMToolCallResult;
use Sabatier\Service\LLM\LLMToolExecutionResult;
use Sabatier\Service\LLM\LLMToolExecutor;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use Sabatier\Service\MCP\Tools\AbstractTool;
use Sabatier\Service\MCP\Tools\ToolRegistry;
use function Sabatier\Foundation\fatal_error;

final class LLMAgentToolCallTest extends TestCase
{
    #[Test]
    public function aReadRepeatedAfterAWriteReachesTheStoreAgain(): void
    {
        $executor = new StoreToolExecutor();

        $run = $this->perform($executor, new ArrayClass([$this->read("1"), $this->write("2"), $this->read("3")]));

        $this->assertSame(["pending", "written", "done"], $this->contents($run));
    }

    #[Test]
    public function aReadRepeatedWithoutAWriteIsStillCached(): void
    {
        $executor = new StoreToolExecutor();

        $run = $this->perform($executor, new ArrayClass([$this->read("1"), $this->read("2")]));

        $this->assertSame(1, $executor->reads);
        $this->assertStringContainsString("you already did", (string)$run->toolCallResults[1]->content);
    }

    #[Test]
    public function aWriteByASubagentReachesTheCacheOfItsParent(): void
    {
        $executor = new StoreToolExecutor();
        $client = new ScriptedToolCallClient(new ArrayClass([
            $this->turn($this->read("1")),
            $this->turn(new LLMToolCall("2", "run_subagent", new Dictionary(["task" => "write it"]))),
            $this->turn($this->write("child")),
            new LLMTurn("written by the child", new ArrayClass()),
            $this->turn($this->read("3")),
            new LLMTurn("answer", new ArrayClass()),
        ]));

        $run = new LLMAgent($client, $executor, executionPolicy: $this->approvingPolicy())->run($this->task());

        $this->assertSame(["pending", "written by the child", "done"], $this->contents($run));
    }

    #[Test]
    public function aWriteThatOutlivesTheDeadlineKeepsItsResult(): void
    {
        $clock = new MutableToolCallClock();
        $executor = new StoreToolExecutor($clock);

        $run = $this->perform($executor, new ArrayClass([$this->write("1"), $this->read("2")]), $clock);

        $this->assertSame(LLMRunStopReason::deadline, $run->stopReason);
        $this->assertSame(["written"], $this->contents($run));
        $this->assertFalse($run->toolCallResults->first->isError);
        $this->assertSame(0, $executor->reads);
    }

    #[Test]
    public function theInProcessExecutorReturnsAResultObtainedAfterTheDeadline(): void
    {
        $clock = new MutableToolCallClock();
        /** @var LateTool $tool */
        $tool = new ReflectionClass(LateTool::class)->newInstanceWithoutConstructor();
        $tool->clock = $clock;
        $executor = new InProcessLLMToolExecutor(new ToolRegistry(new ArrayClass([$tool])));

        $result = $executor->execute(new LLMToolCall("1", "late_tool", new Dictionary()), new LLMExecutionDeadline($clock, 1.0));

        $this->assertSame("late result", $result->text);
    }

    #[Test]
    public function aCallWhoseArgumentsCannotBeReadIsReturnedForCorrection(): void
    {
        $executor = new StoreToolExecutor();
        $approvals = 0;
        $policy = new LLMExecutionPolicy(writeApproval: function () use (&$approvals): bool {
            $approvals++;
            return true;
        });
        $client = new ScriptedToolCallClient(new ArrayClass([
            $this->turn(new LLMToolCall("1", "write", new Dictionary(), argumentsError: "unreadable arguments")),
            $this->turn($this->write("2")),
            new LLMTurn("answer", new ArrayClass()),
        ]));

        $run = new LLMAgent($client, $executor, canSpawnSubagents: false, executionPolicy: $policy)->run($this->task());

        $this->assertTrue($run->isComplete);
        $this->assertSame(["unreadable arguments", "written"], $this->contents($run));
        $this->assertTrue($run->toolCallResults->first->isError);
        $this->assertSame(1, $approvals);
    }

    /**
     * @param LLMToolExecutor $executor
     * @param ArrayClass<LLMToolCall> $calls
     * @param LLMClock|null $clock
     * @return LLMRun
     */
    private function perform(LLMToolExecutor $executor, ArrayClass $calls, ?LLMClock $clock = null): LLMRun
    {
        $client = new ScriptedToolCallClient($calls->map($this->turn(...))->appending(new LLMTurn("answer", new ArrayClass())));
        return new LLMAgent($client, $executor, canSpawnSubagents: false, timeLimit: $clock === null ? null : 1.0, executionPolicy: $this->approvingPolicy(), clock: $clock ?? new MutableToolCallClock())->run($this->task());
    }

    private function approvingPolicy(): LLMExecutionPolicy
    {
        return new LLMExecutionPolicy(writeApproval: fn(LLMToolCall $call): bool => $call->name === "write");
    }

    /** @return ArrayClass<LLMMessage> */
    private function task(): ArrayClass
    {
        return new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]);
    }

    private function turn(LLMToolCall $call): LLMTurn
    {
        return new LLMTurn(null, new ArrayClass([$call]));
    }

    private function read(string $id): LLMToolCall
    {
        return new LLMToolCall($id, "read", new Dictionary(["id" => 1]));
    }

    private function write(string $id): LLMToolCall
    {
        return new LLMToolCall($id, "write", new Dictionary(["id" => 1]));
    }

    /**
     * @param LLMRun $run
     * @return list<string|null>
     */
    private function contents(LLMRun $run): array
    {
        /** @var list<string|null> */
        return $run->toolCallResults->map(fn(LLMToolCallResult $result): ?string => $result->content)->array;
    }
}

final class StoreToolExecutor implements LLMToolExecutor
{
    /** @var ArrayClass<ToolDescriptor> */
    #[Override]
    public ArrayClass $tools {
        get => $this->tools ??= new ArrayClass(["read", "write"])->map(fn(string $name): ToolDescriptor => new ToolDescriptor($name, "Store tool.", ["type" => "object"]));
    }
    public int $reads = 0;
    private string $status = "pending";

    /** @param MutableToolCallClock|null $clock The clock a write advances past the deadline, or `null` to leave time alone. */
    public function __construct(private readonly ?MutableToolCallClock $clock = null)
    {
    }

    #[Override]
    public function contains(LLMToolCall $call): bool
    {
        return $this->tools->contains(fn(ToolDescriptor $tool): bool => $tool->name === $call->name);
    }

    #[Override]
    public function isReadOnly(LLMToolCall $call): bool
    {
        return $call->name === "read";
    }

    #[Override]
    public function isCacheable(LLMToolCall $call): bool
    {
        return $this->isReadOnly($call);
    }

    #[Override]
    public function execute(LLMToolCall $call, ?LLMExecutionDeadline $deadline = null): LLMToolExecutionResult
    {
        if ($this->isReadOnly($call)) {
            $this->reads++;
            return new LLMToolExecutionResult($this->status);
        }
        $this->status = "done";
        if ($this->clock !== null) {
            $this->clock->time = 2.0;
        }
        return new LLMToolExecutionResult("written");
    }
}

final class LateTool extends AbstractTool
{
    #[Override]
    protected(set) string $name = "late_tool";
    #[Override]
    public string $description {
        get => "Late tool.";
    }
    #[Override]
    protected(set) array $inputSchema = ["type" => "object"];
    public MutableToolCallClock $clock;

    /** @return ArrayClass<ContentItem> */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        $this->clock->time = 2.0;
        return new ArrayClass([new ContentItem("text", "late result")]);
    }
}

final class MutableToolCallClock implements LLMClock
{
    public float $time = 0.0;

    #[Override]
    public float $timestamp {
        get => $this->time;
    }
    #[Override]
    public float $monotonicTime {
        get => $this->time;
    }
}

final class ScriptedToolCallClient extends LLMClient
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

    /** @param ArrayClass<LLMTurn> $turns The turns returned in order, whichever run asks for them. */
    public function __construct(private readonly ArrayClass $turns)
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
        return $this->turns[$this->call++] ?? fatal_error("Unexpected LLM call.");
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
