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
use Sabatier\Service\LLM\LLMAgent;
use Sabatier\Service\LLM\LLMAgentLoop;
use Sabatier\Service\LLM\LLMAgentLoopOutcome;
use Sabatier\Service\LLM\LLMAgentSession;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMProviderException;
use Sabatier\Service\LLM\LLMRun;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\Testing\ConformanceLLMToolExecutor;

final class LLMRunContextTokensTest extends TestCase
{
    #[Test]
    public function onlyTheLastTurnIsMeasured(): void
    {
        $run = $this->perform(new ReviewScriptedClient(new ArrayClass([$this->callTurn("external_tool", 100, 10), $this->answerTurn(150, 20)])));

        $this->assertSame(170, $run->contextTokens);
        $this->assertSame([250, 30], [$run->inputTokens, $run->outputTokens]);
    }

    #[Test]
    public function aSubagentDoesNotCountTowardItsParent(): void
    {
        $run = $this->perform(new ReviewScriptedClient(new ArrayClass([$this->callTurn("run_subagent", 100, 10), $this->answerTurn(900, 90)]), $this->failingAt(2)), canSpawnSubagents: true);

        $this->assertSame(LLMRunStopReason::providerFailure, $run->stopReason);
        $this->assertSame(110, $run->contextTokens);
        $this->assertSame(1000, $run->inputTokens);
    }

    #[Test]
    public function aReviewDoesNotCount(): void
    {
        $loop = new ReviewClosureLoop(function (LLMAgentSession $session): LLMAgentLoopOutcome {
            $session->completeTurn();
            $session->review(new ArrayClass([new LLMMessage(LLMMessageRole::user, "evidence")]));
            return new LLMAgentLoopOutcome();
        });

        $run = $this->perform(new ReviewScriptedClient(new ArrayClass([$this->answerTurn(100, 10), $this->answerTurn(900, 90)])), loop: $loop);

        $this->assertSame(110, $run->contextTokens);
    }

    #[Test]
    public function theTurnThatClosesARunAtItsLimitCounts(): void
    {
        $run = $this->perform(new ReviewScriptedClient(new ArrayClass([$this->callTurn("external_tool", 100, 10), $this->answerTurn(150, 20)])), maxIterations: 1);

        $this->assertSame(LLMRunStopReason::iterationCap, $run->stopReason);
        $this->assertSame(170, $run->contextTokens);
    }

    #[Test]
    public function aRunWithoutAnAnsweredTurnMeasuresNothing(): void
    {
        $run = $this->perform(new ReviewScriptedClient(new ArrayClass(), $this->failingAt(0)));

        $this->assertSame(LLMRunStopReason::providerFailure, $run->stopReason);
        $this->assertSame(0, $run->contextTokens);
    }

    /**
     * @param int $failing
     * @return Closure(int): void
     */
    private function failingAt(int $failing): Closure
    {
        return function (int $request) use ($failing): void {
            if ($request === $failing) {
                throw new LLMProviderException("The LLM provider returned HTTP 503", true);
            }
        };
    }

    private function perform(ReviewScriptedClient $client, int $maxIterations = 25, bool $canSpawnSubagents = false, ?LLMAgentLoop $loop = null): LLMRun
    {
        return new LLMAgent($client, new ConformanceLLMToolExecutor(), $maxIterations, $canSpawnSubagents, loop: $loop)->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "question")]));
    }

    /**
     * @param string $name
     * @param int<0, max> $inputTokens
     * @param int<0, max> $outputTokens
     * @return LLMTurn
     */
    private function callTurn(string $name, int $inputTokens, int $outputTokens): LLMTurn
    {
        return new LLMTurn(null, new ArrayClass([new LLMToolCall("call", $name, new Dictionary(["task" => "look into it"]))]), $inputTokens, $outputTokens);
    }

    /**
     * @param int<0, max> $inputTokens
     * @param int<0, max> $outputTokens
     * @return LLMTurn
     */
    private function answerTurn(int $inputTokens, int $outputTokens): LLMTurn
    {
        return new LLMTurn("answer", new ArrayClass(), $inputTokens, $outputTokens);
    }
}
