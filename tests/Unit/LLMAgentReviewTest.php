<?php

// PHPUnit intentionally owns the exception boundary for this test file.
/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Closure;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Service\LLM\LLMAgent;
use Sabatier\Service\LLM\LLMAgentLoopOutcome;
use Sabatier\Service\LLM\LLMAgentSession;
use Sabatier\Service\LLM\LLMClock;
use Sabatier\Service\LLM\LLMExecutionPolicy;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMModelTurnFailedEvent;
use Sabatier\Service\LLM\LLMModelTurnFinishedEvent;
use Sabatier\Service\LLM\LLMModelTurnStartedEvent;
use Sabatier\Service\LLM\LLMProviderException;
use Sabatier\Service\LLM\LLMRun;
use Sabatier\Service\LLM\LLMRunEvent;
use Sabatier\Service\LLM\LLMRunObserver;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\LLM\LLMTurnStopReason;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use Sabatier\Service\MCP\Tools\ToolRegistry;

final class LLMAgentReviewTest extends TestCase
{
    #[Test]
    public function aReviewSendsOnlyWhatItIsGivenAndLeavesTheHistoryAlone(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("answer"), $this->turn("verdict")]));
        $verdict = new ToolDescriptor("submit_review", "Submit the verdict.", []);
        $counts = new ArrayClass();

        $run = $this->runLoop($client, function (LLMAgentSession $session) use ($verdict, $counts): LLMAgentLoopOutcome {
            $session->completeTurn();
            $counts->append($session->messages->count);
            $turn = $session->review(new ArrayClass([new LLMMessage(LLMMessageRole::user, "evidence")]), new ArrayClass([$verdict]), "reviewer");
            $counts->append($session->messages->count);
            $this->assertSame("verdict", $turn->text);
            return new LLMAgentLoopOutcome();
        });

        $this->assertSame([2, 2], $counts->array);
        $this->assertSame(["evidence"], $client->contents(1)->array);
        $this->assertSame(["submit_review"], $client->tools[1]->map(fn(ToolDescriptor $tool): string => $tool->name)->array);
        $this->assertSame("reviewer", $client->systemPrompts[1]);
        $this->assertTrue($run->isComplete);
        $this->assertSame(1, $run->messages->count);
        $this->assertSame("answer", $run->messages->last->content);
    }

    #[Test]
    public function aReviewSpendsTokensButNoIteration(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("answer"), $this->turn("verdict")]));

        $run = $this->runLoop($client, $this->reviewingLoop(), maxIterations: 1);

        $this->assertSame(LLMRunStopReason::done, $run->stopReason);
        $this->assertSame(20, $run->inputTokens);
        $this->assertSame(4, $run->outputTokens);
    }

    #[Test]
    public function toolCallsOfAReviewCannotBeExecuted(): void
    {
        $call = new LLMToolCall("review-1", "submit_review", new Dictionary());
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("answer"), new LLMTurn(null, new ArrayClass([$call]))]));

        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessageIsOrContains("did not request this exact tool call");

        $this->runLoop($client, function (LLMAgentSession $session): LLMAgentLoopOutcome {
            $session->completeTurn();
            $session->executeTool($session->review($session->messages)->toolCalls->first);
            return new LLMAgentLoopOutcome();
        });
    }

    #[Test]
    public function aReviewIsNotSentOnceTheTokenBudgetIsSpent(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("answer")]));

        $run = $this->runLoop($client, $this->reviewingLoop(), new LLMExecutionPolicy(maxInputTokens: 10));

        $this->assertSame(LLMRunStopReason::inputTokenLimit, $run->stopReason);
        $this->assertFalse($run->isComplete);
        $this->assertSame("answer", $run->messages->last->content);
        $this->assertSame(1, $client->requests->count);
    }

    #[Test]
    public function aReviewThatCrossesTheDeadlineEndsTheRunWithItsAnswerKept(): void
    {
        $clock = new ReviewClock();
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("answer"), $this->turn("verdict")]), function (int $request) use ($clock): void {
            $clock->time = $request === 1 ? 10.0 : 0.0;
        });

        $run = $this->runLoop($client, $this->reviewingLoop(), clock: $clock, timeLimit: 5.0);

        $this->assertSame(LLMRunStopReason::deadline, $run->stopReason);
        $this->assertFalse($run->isComplete);
        $this->assertSame("answer", $run->messages->last->content);
    }

    #[Test]
    public function aProviderFailureDuringAReviewEndsTheRunWithItsReason(): void
    {
        $observer = new ReviewObserver();
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("answer"), $this->turn("verdict")]), function (int $request): void {
            if ($request === 1) {
                throw new LLMProviderException("context too long");
            }
        });

        $run = $this->runLoop($client, $this->reviewingLoop(), observer: $observer);

        $this->assertSame(LLMRunStopReason::providerFailure, $run->stopReason);
        $this->assertSame("context too long", $run->failureReason);
        $this->assertTrue($observer->events->first(fn(LLMRunEvent $event): bool => $event instanceof LLMModelTurnFailedEvent)->isReview);
    }

    #[Test]
    public function aRefusedReviewEndsTheRun(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("answer"), new LLMTurn("no", new ArrayClass(), stopReason: LLMTurnStopReason::refusal)]));

        $run = $this->runLoop($client, $this->reviewingLoop());

        $this->assertSame(LLMRunStopReason::refusal, $run->stopReason);
        $this->assertFalse($run->isComplete);
    }

    #[Test]
    public function eventsTellAReviewFromATurnOfTheRun(): void
    {
        $observer = new ReviewObserver();
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("answer"), $this->turn("verdict")]));

        $this->runLoop($client, $this->reviewingLoop(), observer: $observer);

        $started = $observer->events->filter(fn(LLMRunEvent $event): bool => $event instanceof LLMModelTurnStartedEvent);
        $finished = $observer->events->filter(fn(LLMRunEvent $event): bool => $event instanceof LLMModelTurnFinishedEvent);
        $this->assertSame([false, true], $started->map(fn(LLMModelTurnStartedEvent $event): bool => $event->isReview)->array);
        $this->assertSame([false, true], $finished->map(fn(LLMModelTurnFinishedEvent $event): bool => $event->isReview)->array);
        $this->assertSame([1, 1], $finished->map(fn(LLMModelTurnFinishedEvent $event): int => $event->iteration)->array);
    }

    #[Test]
    public function aRejectedConclusionReachesTheModelButNotTheRun(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("draft"), $this->turn("final")]));

        $run = $this->runLoop($client, function (LLMAgentSession $session): LLMAgentLoopOutcome {
            $session->completeTurn();
            $session->rejectConclusion("The total is missing.");
            $session->completeTurn();
            return new LLMAgentLoopOutcome();
        });

        $this->assertSame(["question", "draft", "The total is missing."], $client->contents(1)->array);
        $this->assertTrue($client->requests[1]->last->isCorrection);
        $this->assertTrue($run->isComplete);
        $this->assertSame(["final"], $run->messages->map(fn(LLMMessage $message): string => (string)$message->content)->array);
        $this->assertSame(20, $run->inputTokens);
    }

    #[Test]
    public function aRunCannotCompleteOnARejectedConclusion(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("draft")]));

        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessageIsOrContains("cannot complete without a conclusive assistant turn");

        $this->runLoop($client, function (LLMAgentSession $session): LLMAgentLoopOutcome {
            $session->completeTurn();
            $session->rejectConclusion("The total is missing.");
            return new LLMAgentLoopOutcome();
        });
    }

    #[Test]
    public function onlyTheLatestConclusionCanBeRejected(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("draft")]));

        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessageIsOrContains("Only a conclusion");

        $this->runLoop($client, function (LLMAgentSession $session): LLMAgentLoopOutcome {
            $session->completeTurn();
            $session->rejectConclusion("The total is missing.");
            $session->rejectConclusion("The total is missing.");
            return new LLMAgentLoopOutcome();
        });
    }

    #[Test]
    public function aTurnWithToolCallsIsNotAConclusion(): void
    {
        $call = new LLMToolCall("call-1", "probe", new Dictionary());
        $client = new ReviewScriptedClient(new ArrayClass([new LLMTurn("working", new ArrayClass([$call]))]));

        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessageIsOrContains("Only a conclusion");

        $this->runLoop($client, function (LLMAgentSession $session): LLMAgentLoopOutcome {
            $session->completeTurn();
            $session->rejectConclusion("The total is missing.");
            return new LLMAgentLoopOutcome();
        });
    }

    #[Test]
    public function aRejectionRequiresACorrection(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass([$this->turn("draft")]));

        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessageIsOrContains("requires a correction");

        $this->runLoop($client, function (LLMAgentSession $session): LLMAgentLoopOutcome {
            $session->completeTurn();
            $session->rejectConclusion("  ");
            return new LLMAgentLoopOutcome();
        });
    }

    private function turn(string $text): LLMTurn
    {
        return new LLMTurn($text, new ArrayClass(), 10, 2);
    }

    /** @return Closure(LLMAgentSession): LLMAgentLoopOutcome */
    private function reviewingLoop(): Closure
    {
        return function (LLMAgentSession $session): LLMAgentLoopOutcome {
            $session->completeTurn();
            $session->review($session->messages);
            return new LLMAgentLoopOutcome();
        };
    }

    /**
     * @param ReviewScriptedClient $client
     * @param Closure(LLMAgentSession): LLMAgentLoopOutcome $loop
     * @param LLMExecutionPolicy|null $policy
     * @param int $maxIterations
     * @param LLMRunObserver|null $observer
     * @param LLMClock|null $clock
     * @param float|null $timeLimit
     * @return LLMRun
     */
    private function runLoop(ReviewScriptedClient $client, Closure $loop, ?LLMExecutionPolicy $policy = null, int $maxIterations = 25, ?LLMRunObserver $observer = null, ?LLMClock $clock = null, ?float $timeLimit = null): LLMRun
    {
        $agent = new LLMAgent($client, new ToolRegistry(new ArrayClass()), $maxIterations, false, $timeLimit, $policy, observer: $observer, clock: $clock, loop: new ReviewClosureLoop($loop));
        return $agent->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "question")]));
    }
}
