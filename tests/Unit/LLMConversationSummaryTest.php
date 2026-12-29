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
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Service\LLM\LLMAgent;
use Sabatier\Service\LLM\LLMAgentLoopOutcome;
use Sabatier\Service\LLM\LLMAgentSession;
use Sabatier\Service\LLM\LLMContext;
use Sabatier\Service\LLM\LLMContextAssembler;
use Sabatier\Service\LLM\LLMConversationSummary;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMToolDiscovery;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\LLM\ReActLLMAgentLoop;
use Sabatier\Service\LLM\WindowedLLMContextAssembler;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use Sabatier\Service\Testing\ConformanceLLMToolExecutor;

final class LLMConversationSummaryTest extends TestCase
{
    /** @var ArrayClass<LLMMessage> */
    private ArrayClass $history {
        get => new ArrayClass([
            new LLMMessage(LLMMessageRole::user, "first question"),
            new LLMMessage(LLMMessageRole::assistant, null, new ArrayClass([new LLMToolCall("old", "external_tool", new Dictionary())])),
            new LLMMessage(LLMMessageRole::tool, "rows", toolCallId: "old"),
            new LLMMessage(LLMMessageRole::assistant, "first answer"),
            new LLMMessage(LLMMessageRole::user, "second question"),
            new LLMMessage(LLMMessageRole::assistant, "second answer"),
            new LLMMessage(LLMMessageRole::user, "third question"),
        ]);
    }

    #[Test]
    public function theSummaryIsSentInPlaceOfTheMessagesItCovers(): void
    {
        $summary = new LLMConversationSummary("what was said", 4);
        $client = new ReviewScriptedClient(new ArrayClass([$this->callTurn("external_tool"), $this->answerTurn()]));

        $context = $this->contextOfRun($client, $summary);

        $this->assertSame([$summary->message->content, "second question", "second answer", "third question"], $client->contents(0)->array);
        $this->assertSame([$summary->message->content, "second question", "second answer", "third question", "", "tool result"], $client->contents(1)->array);
        $this->assertStringEndsWith("what was said", (string)$summary->message->content);
        $this->assertTrue($context->wasCompacted);
        $this->assertSame(4, $context->omittedMessageCount);
    }

    #[Test]
    public function theToolsLoadedInTheCoveredTurnsStayLoaded(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->answerTurn()]));

        new LLMAgent($client, new ConformanceLLMToolExecutor(), canSpawnSubagents: false, toolDiscovery: new LLMToolDiscovery(new ArrayClass()))->run($this->history, null, new LLMConversationSummary("what was said", 4));

        $this->assertSame(["external_tool"], $client->tools[0]->map(fn(ToolDescriptor $tool): string => $tool->name)->array);
    }

    #[Test]
    public function aSubagentDoesNotReceiveTheSummary(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->callTurn("run_subagent"), $this->answerTurn(), $this->answerTurn()]));

        new LLMAgent($client, new ConformanceLLMToolExecutor())->run($this->history, null, new LLMConversationSummary("what was said", 4));

        $this->assertSame(1, $client->requests[1]->count);
        $this->assertStringNotContainsString("what was said", (string)$client->requests[1][0]->content);
    }

    #[Test]
    public function theTurnThatClosesARunAtItsLimitReceivesTheSummary(): void
    {
        $summary = new LLMConversationSummary("what was said", 4);
        $client = new ReviewScriptedClient(new ArrayClass([$this->callTurn("external_tool"), $this->answerTurn()]));

        $run = new LLMAgent($client, new ConformanceLLMToolExecutor(), 1, false)->run($this->history, null, $summary);

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
        $this->assertSame($summary->message->content, $client->contents(1)->first);
    }

    #[Test]
    public function systemMessagesAreStillSent(): void
    {
        $summary = new LLMConversationSummary("what was said", 5);
        $client = new ReviewScriptedClient(new ArrayClass([$this->answerTurn()]));

        $context = $this->contextOfRun($client, $summary, history: new ArrayClass([new LLMMessage(LLMMessageRole::system, "rules")])->appendingContentsOf($this->history));

        $this->assertSame(["rules", $summary->message->content, "second question", "second answer", "third question"], $client->contents(0)->array);
        $this->assertSame(4, $context->omittedMessageCount);
    }

    #[Test]
    public function aSummaryTheAssemblerDropsIsNotReportedAsSent(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->answerTurn()]));

        $context = $this->contextOfRun($client, new LLMConversationSummary("what was said", 4), new WindowedLLMContextAssembler(maximumMessages: 1));

        $this->assertSame(["third question"], $client->contents(0)->array);
        $this->assertFalse($context->wasCompacted);
        $this->assertSame(6, $context->omittedMessageCount);
    }

    #[Test]
    #[DataProvider("misplacedCounts")]
    public function aSummaryThatDoesNotEndWithATurnIsIgnored(int $messageCount): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->answerTurn()]));

        $context = $this->contextOfRun($client, new LLMConversationSummary("what was said", $messageCount));

        $this->assertSame(7, $client->requests[0]->count);
        $this->assertFalse($context->wasCompacted);
    }

    /** @return array<string, array{int}> */
    public static function misplacedCounts(): array
    {
        return ["inside a turn" => [2], "the whole history" => [7], "beyond the history" => [20]];
    }

    #[Test]
    #[DataProvider("invalidSummaries")]
    public function aSummaryRequiresTextAndCoverage(string $text, int $messageCount): void
    {
        $this->expectException(InternalInconsistencyException::class);

        new LLMConversationSummary($text, $messageCount);
    }

    /** @return array<string, array{string, int}> */
    public static function invalidSummaries(): array
    {
        return ["no text" => ["  ", 4], "no messages" => ["what was said", 0]];
    }

    /**
     * @param ReviewScriptedClient $client
     * @param LLMConversationSummary $summary
     * @param LLMContextAssembler|null $contextAssembler
     * @param ArrayClass<LLMMessage>|null $history
     * @return LLMContext
     */
    private function contextOfRun(ReviewScriptedClient $client, LLMConversationSummary $summary, ?LLMContextAssembler $contextAssembler = null, ?ArrayClass $history = null): LLMContext
    {
        $contexts = new ArrayClass();
        $loop = new ReviewClosureLoop(function (LLMAgentSession $session) use ($contexts): LLMAgentLoopOutcome {
            $outcome = new ReActLLMAgentLoop()->run($session);
            $contexts->append($session->context);
            return $outcome;
        });
        new LLMAgent($client, new ConformanceLLMToolExecutor(), canSpawnSubagents: false, contextAssembler: $contextAssembler, loop: $loop)->run($history ?? $this->history, null, $summary);
        $context = $contexts->first;
        $this->assertInstanceOf(LLMContext::class, $context);
        return $context;
    }

    private function callTurn(string $name): LLMTurn
    {
        return new LLMTurn(null, new ArrayClass([new LLMToolCall("call", $name, new Dictionary(["task" => "look into it"]))]), 10, 2);
    }

    private function answerTurn(): LLMTurn
    {
        return new LLMTurn("answer", new ArrayClass(), 10, 2);
    }
}
