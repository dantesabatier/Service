<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Override;
use Throwable;
use function Sabatier\Foundation\fatal_error;

/**
 * Has every answer of another loop verified before it concludes the run, sending rejected ones back to be corrected.
 *
 * An answer that never passes ends the run with `verificationFailed`: it stays in the run, which is not complete. Each correction starts the wrapped loop again on the same session, so history, budgets and deadline carry over.
 */
final readonly class VerifyingLLMAgentLoop implements LLMAgentLoop
{
    private const string correctionPrefix = "Your answer was reviewed before the user saw it, and it has to be corrected:";
    private const string correctionPolicy = "Answer the whole request again without mentioning the review: the user will only see the new answer. Everything your tools already did stands, so never repeat a change that succeeded. If a point cannot be resolved, say so in the answer.";
    private const string noVerdict = "The review of the answer ended without a verdict.";

    /**
     * @param LLMRunVerifier $verifier Judges each answer. The default asks the model itself whether the answer is complete and supported.
     * @param LLMAgentLoop $loop The strategy that produces the answers.
     * @param int $maxCorrections Times a rejected answer is sent back before the run gives up.
     */
    public function __construct(private LLMRunVerifier $verifier = new EvidenceLLMRunVerifier(), private LLMAgentLoop $loop = new ReActLLMAgentLoop(), private int $maxCorrections = 2)
    {
        if ($maxCorrections < 0) {
            fatal_error("maxCorrections cannot be negative.");
        }
    }

    /**
     * @param LLMAgentSession $session
     * @return LLMAgentLoopOutcome
     * @throws Throwable
     */
    #[Override]
    public function run(LLMAgentSession $session): LLMAgentLoopOutcome
    {
        $corrections = 0;
        while (true) {
            $outcome = $this->loop->run($session);
            if ($outcome->stopReason !== LLMRunStopReason::done) {
                return $outcome;
            }
            $verdict = $this->verifier->verify($session);
            if ($verdict->isApproved) {
                return $outcome;
            }
            if ($verdict->correction === null || $corrections >= $this->maxCorrections) {
                return new LLMAgentLoopOutcome(LLMRunStopReason::verificationFailed, true, $verdict->correction ?? self::noVerdict);
            }
            $corrections++;
            $session->rejectConclusion(self::correctionPrefix . "\n\n$verdict->correction\n\n" . self::correctionPolicy);
        }
    }
}
