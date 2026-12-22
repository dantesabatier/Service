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
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Service\LLM\LLMAgent;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMExecutionDeadline;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMToolCallResult;
use Sabatier\Service\LLM\LLMToolDiscovery;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\LLM\PlanExecuteLLMAgentLoop;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use Sabatier\Service\MCP\Tools\AbstractTool;
use Sabatier\Service\MCP\Tools\ToolRegistry;
use function Sabatier\Foundation\fatal_error;

final class LLMAgentToolDiscoveryTest extends TestCase
{
    #[Test]
    public function advertisesTheCoreAndTheLoaderUntilTheModelLoadsATool(): void
    {
        $client = new ScriptedDiscoveryClient([
            new LLMTurn(null, new ArrayClass([$this->load("1", ["deferred_tool"])]), 1, 1),
            new LLMTurn(null, new ArrayClass([new LLMToolCall("2", "deferred_tool", new Dictionary())]), 1, 1),
            new LLMTurn("done", new ArrayClass(), 1, 1),
        ]);

        $run = $this->agent($client)->run($this->task());

        $this->assertSame(LLMRunStopReason::done, $run->stopReason);
        $this->assertSame([["core_tool", "load_tools"], ["core_tool", "deferred_tool"], ["core_tool", "deferred_tool"]], $client->toolNamesByCall->array);
        $this->assertSame("Loaded: deferred_tool. Call them from the next turn on.", $run->toolCallResults[0]->content);
        $this->assertSame("deferred result", $run->toolCallResults[1]->content);
    }

    #[Test]
    public function aReplayedHistoryKeepsTheToolsItLoaded(): void
    {
        $client = new ScriptedDiscoveryClient([new LLMTurn("done", new ArrayClass(), 1, 1)]);
        $history = new ArrayClass([
            new LLMMessage(LLMMessageRole::user, "earlier"),
            new LLMMessage(LLMMessageRole::assistant, null, new ArrayClass([$this->load("1", ["deferred_tool"])])),
            new LLMMessage(LLMMessageRole::tool, "Loaded: deferred_tool.", toolCallId: "1"),
            new LLMMessage(LLMMessageRole::assistant, "earlier answer"),
            new LLMMessage(LLMMessageRole::user, "task"),
        ]);

        $this->agent($client)->run($history);

        $this->assertSame([["core_tool", "deferred_tool"]], $client->toolNamesByCall->array);
    }

    #[Test]
    public function aHiddenToolTheModelCallsRunsAndStaysAdvertised(): void
    {
        $client = new ScriptedDiscoveryClient([
            new LLMTurn(null, new ArrayClass([new LLMToolCall("1", "deferred_tool", new Dictionary())]), 1, 1),
            new LLMTurn("done", new ArrayClass(), 1, 1),
        ]);

        $run = $this->agent($client)->run($this->task());

        $this->assertSame("deferred result", $run->toolCallResults[0]->content);
        $this->assertSame([["core_tool", "load_tools"], ["core_tool", "deferred_tool"]], $client->toolNamesByCall->array);
    }

    #[Test]
    public function aLoadNamingNoHiddenToolIsReturnedAsAFailure(): void
    {
        $client = new ScriptedDiscoveryClient([
            new LLMTurn(null, new ArrayClass([$this->load("1", ["invented"])]), 1, 1),
            new LLMTurn("done", new ArrayClass(), 1, 1),
        ]);

        $run = $this->agent($client)->run($this->task());

        $this->assertTrue($run->messages[1]->isError);
        $this->assertSame([["core_tool", "load_tools"], ["core_tool", "load_tools"]], $client->toolNamesByCall->array);
    }

    #[Test]
    public function withoutDiscoveryEveryToolIsAdvertised(): void
    {
        $client = new ScriptedDiscoveryClient([new LLMTurn("done", new ArrayClass(), 1, 1)]);

        new LLMAgent($client, $this->registry(), canSpawnSubagents: false)->run($this->task());

        $this->assertSame([["core_tool", "deferred_tool"]], $client->toolNamesByCall->array);
    }

    #[Test]
    public function aCatalogueToolNamedLikeTheLoaderIsRefused(): void
    {
        $registry = new ToolRegistry(new ArrayClass([$this->tool(DiscoveryCoreTool::class), $this->tool(DiscoveryDeferredTool::class), $this->tool(DiscoveryLoaderNamedTool::class)]));
        $agent = new LLMAgent(new ScriptedDiscoveryClient([]), $registry, canSpawnSubagents: false, toolDiscovery: new LLMToolDiscovery(new ArrayClass(["core_tool"])));

        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessageIsOrContains("Tool names must be unique within an agent turn: load_tools.");

        $agent->run($this->task());
    }

    #[Test]
    public function aSubagentStartsWithTheToolsItsParentLoaded(): void
    {
        $client = new ScriptedDiscoveryClient([
            new LLMTurn(null, new ArrayClass([$this->load("1", ["deferred_tool"])]), 1, 1),
            new LLMTurn(null, new ArrayClass([new LLMToolCall("2", "run_subagent", new Dictionary(["task" => "inspect"]))]), 1, 1),
            new LLMTurn("sub answer", new ArrayClass(), 1, 1),
            new LLMTurn("done", new ArrayClass(), 1, 1),
        ]);

        new LLMAgent($client, $this->registry(), toolDiscovery: new LLMToolDiscovery(new ArrayClass(["core_tool"])))->run($this->task());

        $this->assertSame([["core_tool", "load_tools", "run_subagent"], ["core_tool", "deferred_tool", "run_subagent"], ["core_tool", "deferred_tool"], ["core_tool", "deferred_tool", "run_subagent"]], $client->toolNamesByCall->array);
    }

    #[Test]
    public function aPlanIsRequiredBeforeLoadingAsBeforeAnyOtherTool(): void
    {
        $client = new ScriptedDiscoveryClient([
            new LLMTurn(null, new ArrayClass([$this->load("1", ["deferred_tool"])]), 1, 1),
            new LLMTurn("done", new ArrayClass(), 1, 1),
        ]);

        $run = new LLMAgent($client, $this->registry(), canSpawnSubagents: false, loop: new PlanExecuteLLMAgentLoop(), toolDiscovery: new LLMToolDiscovery(new ArrayClass(["core_tool"])))->run($this->task());

        $this->assertTrue($run->messages[1]->isError);
        $this->assertSame([["core_tool", "load_tools", "submit_plan"], ["core_tool", "load_tools", "submit_plan"]], $client->toolNamesByCall->array);
    }

    #[Test]
    public function loadingAToolLeavesOutTheThinkingWrittenBeforeIt(): void
    {
        $client = new ScriptedDiscoveryClient([
            $this->thinkingTurn(new LLMToolCall("1", "core_tool", new Dictionary())),
            $this->thinkingTurn($this->load("2", ["deferred_tool"])),
            $this->thinkingTurn(new LLMToolCall("3", "deferred_tool", new Dictionary())),
            new LLMTurn("done", new ArrayClass(), 1, 1),
        ], true);

        $run = $this->agent($client)->run($this->task());

        $this->assertSame([[], ["1"], [], ["3"]], $client->thinkingByCall->array);
        $this->assertSame(["3"], ScriptedDiscoveryClient::thinkingSignatures($run->messages));
        $this->assertSame(["1", "2", "3"], $run->toolCallResults->map(fn(LLMToolCallResult $result): string => $result->call->id)->array);
    }

    #[Test]
    public function aProviderThatDoesNotBindThinkingToToolsKeepsReceivingIt(): void
    {
        $client = new ScriptedDiscoveryClient([
            $this->thinkingTurn($this->load("1", ["deferred_tool"])),
            new LLMTurn("done", new ArrayClass(), 1, 1),
        ]);

        $run = $this->agent($client)->run($this->task());

        $this->assertSame([[], ["1"]], $client->thinkingByCall->array);
        $this->assertSame(["1"], ScriptedDiscoveryClient::thinkingSignatures($run->messages));
    }

    private function thinkingTurn(LLMToolCall $call): LLMTurn
    {
        $thinking = new Dictionary(["type" => "thinking", "thinking" => "", "signature" => $call->id]);
        return new LLMTurn(null, new ArrayClass([$call]), 1, 1, new ArrayClass([$thinking]), contentBlocks: new ArrayClass([$thinking, new Dictionary(["type" => "tool_use", "id" => $call->id])]));
    }

    private function agent(ScriptedDiscoveryClient $client): LLMAgent
    {
        return new LLMAgent($client, $this->registry(), canSpawnSubagents: false, toolDiscovery: new LLMToolDiscovery(new ArrayClass(["core_tool"])));
    }

    private function registry(): ToolRegistry
    {
        return new ToolRegistry(new ArrayClass([$this->tool(DiscoveryCoreTool::class), $this->tool(DiscoveryDeferredTool::class)]));
    }

    /** @return ArrayClass<LLMMessage> */
    private function task(): ArrayClass
    {
        return new ArrayClass([new LLMMessage(LLMMessageRole::user, "task")]);
    }

    /**
     * @param string $id
     * @param list<string> $names
     * @return LLMToolCall
     */
    private function load(string $id, array $names): LLMToolCall
    {
        return new LLMToolCall($id, LLMToolDiscovery::toolName, new Dictionary(["tools" => new ArrayClass($names)]));
    }

    /**
     * @param class-string<AbstractTool> $class
     * @return AbstractTool
     */
    private function tool(string $class): AbstractTool
    {
        return new ReflectionClass($class)->newInstanceWithoutConstructor();
    }
}

final class ScriptedDiscoveryClient extends LLMClient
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
    /** @var ArrayClass<list<string>> */
    public ArrayClass $thinkingByCall {
        get => $this->thinkingByCall ??= new ArrayClass();
    }
    #[Override]
    public bool $bindsThinkingToTools {
        get => $this->isThinkingBound;
    }
    private int $call = 0;

    /**
     * @param list<LLMTurn> $turns
     * @param bool $isThinkingBound
     */
    public function __construct(private readonly array $turns, private readonly bool $isThinkingBound = false)
    {
        parent::__construct();
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @return list<string>
     */
    public static function thinkingSignatures(ArrayClass $messages): array
    {
        return $messages->flatMap(fn(LLMMessage $message): ArrayClass => $message->contentBlocks ?? new ArrayClass())->compactMap(fn(Dictionary $block): ?string => $block["signature"])->array;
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
        $this->toolNamesByCall->append($tools->map(fn(ToolDescriptor $tool): string => $tool->name)->array);
        $this->thinkingByCall->append(self::thinkingSignatures($messages));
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

final class DiscoveryCoreTool extends AbstractTool
{
    #[Override]
    protected(set) string $name = "core_tool";
    #[Override]
    public string $description {
        get => "Core tool.";
    }
    #[Override]
    protected(set) bool $isReadOnly = true;
    #[Override]
    protected(set) array $inputSchema = ["type" => "object"];

    /** @return ArrayClass<ContentItem> */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        return new ArrayClass([new ContentItem("text", "core result")]);
    }
}

final class DiscoveryDeferredTool extends AbstractTool
{
    #[Override]
    protected(set) string $name = "deferred_tool";
    #[Override]
    public string $description {
        get => "Deferred tool.";
    }
    #[Override]
    protected(set) bool $isReadOnly = true;
    #[Override]
    protected(set) array $inputSchema = ["type" => "object"];

    /** @return ArrayClass<ContentItem> */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        return new ArrayClass([new ContentItem("text", "deferred result")]);
    }
}

final class DiscoveryLoaderNamedTool extends AbstractTool
{
    #[Override]
    protected(set) string $name = "load_tools";
    #[Override]
    public string $description {
        get => "A tool that takes the loader's name.";
    }
    #[Override]
    protected(set) bool $isReadOnly = true;
    #[Override]
    protected(set) array $inputSchema = ["type" => "object"];

    /** @return ArrayClass<ContentItem> */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        return new ArrayClass([new ContentItem("text", "shadowed")]);
    }
}
