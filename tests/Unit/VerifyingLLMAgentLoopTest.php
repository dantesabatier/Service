<?php

// PHPUnit intentionally owns the exception boundary for this test file.
/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Service\LLM\LLMAgent;
use Sabatier\Service\LLM\LLMAgentLoopOutcome;
use Sabatier\Service\LLM\LLMAgentSession;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMRunVerdict;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\LLM\VerifyingLLMAgentLoop;
use Sabatier\Service\LLM\WindowedLLMContextAssembler;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use Sabatier\Service\MCP\Tools\ToolRegistry;
use Sabatier\Service\Testing\ConformanceLLMToolExecutor;

final class VerifyingLLMAgentLoopTest extends TestCase
{
    #[Test]
    public function anApprovedAnswerConcludesTheRun(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->answer("final"), $this->review(true)]));

        $run = $this->agent($client)->run($this->question());

        $this->assertTrue($run->isComplete);
        $this->assertNull($run->failureReason);
        $this->assertSame(["final"], $this->contents($run->messages)->array);
        $this->assertSame(2, $client->requests->count);
        $this->assertSame(["submit_review"], $client->tools[1]->map(fn(ToolDescriptor $tool): string => $tool->name)->array);
    }

    #[Test]
    public function aRejectedAnswerIsCorrectedBeforeTheRunConcludes(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->answer("draft"), $this->review(false, "The total is missing."), $this->answer("final"), $this->review(true)]));

        $run = $this->agent($client)->run($this->question());

        $this->assertTrue($run->isComplete);
        $this->assertSame(["final"], $this->contents($run->messages)->array);
        $this->assertStringContainsString("\n\nThe total is missing.\n\n", $client->contents(2)[2]);
        $evidence = $this->evidence($client, 3);
        $this->assertSame("final", $evidence["answer"]);
        $this->assertSame(["user", "assistant", "reviewer"], $evidence["conversation"]->map(fn(Dictionary $entry): string => $entry["role"])->array);
    }

    #[Test]
    public function anAnswerThatNeverPassesStaysInAnIncompleteRun(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->answer("first"), $this->review(false, "Wrong date."), $this->answer("second"), $this->review(false, "Still the wrong date.", "No total.")]));

        $run = $this->agent($client, new VerifyingLLMAgentLoop(maxCorrections: 1))->run($this->question());

        $this->assertFalse($run->isComplete);
        $this->assertSame(LLMRunStopReason::verificationFailed, $run->stopReason);
        $this->assertTrue($run->isRetryable);
        $this->assertSame("Still the wrong date.\nNo total.", $run->failureReason);
        $this->assertSame(["second"], $this->contents($run->messages)->array);
    }

    #[Test]
    public function aReviewWithoutAVerdictIsNeverAnApproval(): void
    {
        $verdicts = new ArrayClass([
            $this->answer("Looks fine."),
            $this->review(false),
            $this->review(false, "  "),
            new LLMTurn(null, new ArrayClass([new LLMToolCall("review", "submit_review", new Dictionary())])),
            new LLMTurn(null, new ArrayClass([new LLMToolCall("review", "submit_review", new Dictionary(["approved" => "true"]))])),
        ]);
        foreach ($verdicts as $verdict) {
            $client = new ReviewScriptedClient(new ArrayClass([$this->answer("answer"), $verdict]));

            $run = $this->agent($client)->run($this->question());

            $this->assertSame(LLMRunStopReason::verificationFailed, $run->stopReason);
            $this->assertSame("The review of the answer ended without a verdict.", $run->failureReason);
            $this->assertSame(["answer"], $this->contents($run->messages)->array);
        }
    }

    #[Test]
    public function theReviewerReadsEverythingTheAnswerCouldRestOn(): void
    {
        $call = new LLMToolCall("call-1", "external_tool", new Dictionary(["id" => 7]));
        $client = new ReviewScriptedClient(new ArrayClass([new LLMTurn(null, new ArrayClass([$call])), $this->answer("final"), $this->review(true)]));
        $agent = new LLMAgent($client, new ConformanceLLMToolExecutor(), canSpawnSubagents: false, loop: new VerifyingLLMAgentLoop());
        $images = new ArrayClass([new Dictionary(["mimeType" => "image/png", "data" => "AA=="])]);

        $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "¿Cuánto suma?", images: $images)]), "Today is Monday.");

        $evidence = $this->evidence($client, 2);
        $this->assertSame("Today is Monday.", $evidence["instructions"]);
        [$question, $request, $result] = $evidence["conversation"]->array;
        $this->assertSame("¿Cuánto suma?", $question["content"]);
        $this->assertSame(1, $question["imageCount"]);
        $this->assertSame("external_tool", $request["toolCalls"][0]["name"]);
        $this->assertSame(7, $request["toolCalls"][0]["arguments"]["id"]);
        $this->assertSame("call-1", $result["toolCallId"]);
        $this->assertNotSame("", $result["content"]);
        $this->assertStringNotContainsString("AA==", $client->contents(2)[0]);
    }

    #[Test]
    public function theReviewerReadsTheContextTheModelSawAndNotTheWholeHistory(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->answer("final"), $this->review(true)]));
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass()), contextAssembler: new WindowedLLMContextAssembler(maximumMessages: 1), loop: new VerifyingLLMAgentLoop());

        $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "old question"), new LLMMessage(LLMMessageRole::assistant, "old answer"), new LLMMessage(LLMMessageRole::user, "question")]));

        $this->assertSame(["question"], $this->evidence($client, 1)["conversation"]->map(fn(Dictionary $entry): string => $entry["content"])->array);
    }

    #[Test]
    public function anUnfinishedRunIsNotReviewed(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->answer("partial")]));
        $loop = new ReviewClosureLoop(function (LLMAgentSession $session): LLMAgentLoopOutcome {
            $session->completeTurn();
            return new LLMAgentLoopOutcome(LLMRunStopReason::iterationCap, true);
        });

        $run = $this->agent($client, new VerifyingLLMAgentLoop(loop: $loop))->run($this->question());

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
        $this->assertSame(1, $client->requests->count);
    }

    #[Test]
    public function aNegativeCorrectionLimitIsRejected(): void
    {
        $this->expectException(InternalInconsistencyException::class);

        new VerifyingLLMAgentLoop(maxCorrections: -1);
    }

    #[Test]
    public function anApprovalCarriesNoCorrection(): void
    {
        $this->expectException(InternalInconsistencyException::class);

        new LLMRunVerdict(true, "correction");
    }

    #[Test]
    public function aCompletedOutcomeHasNoFailureToExplain(): void
    {
        $this->expectException(InternalInconsistencyException::class);

        new LLMAgentLoopOutcome(failureReason: "reason");
    }

    private function agent(ReviewScriptedClient $client, VerifyingLLMAgentLoop $loop = new VerifyingLLMAgentLoop()): LLMAgent
    {
        return new LLMAgent($client, new ToolRegistry(new ArrayClass()), canSpawnSubagents: false, loop: $loop);
    }

    private function answer(string $text): LLMTurn
    {
        return new LLMTurn($text, new ArrayClass());
    }

    private function review(bool $isApproved, string ...$corrections): LLMTurn
    {
        return new LLMTurn(null, new ArrayClass([new LLMToolCall("review", "submit_review", new Dictionary(["approved" => $isApproved, "corrections" => new ArrayClass($corrections)]))]));
    }

    /** @return ArrayClass<LLMMessage> */
    private function question(): ArrayClass
    {
        return new ArrayClass([new LLMMessage(LLMMessageRole::user, "question")]);
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @return ArrayClass<string>
     */
    private function contents(ArrayClass $messages): ArrayClass
    {
        return $messages->map(fn(LLMMessage $message): string => (string)$message->content);
    }

    /**
     * @param ReviewScriptedClient $client
     * @param int $request
     * @return Dictionary<mixed>
     */
    private function evidence(ReviewScriptedClient $client, int $request): Dictionary
    {
        return Dictionary::dictionaryWithArray(json_decode($client->contents($request)[0], true, flags: JSON_THROW_ON_ERROR));
    }
}
