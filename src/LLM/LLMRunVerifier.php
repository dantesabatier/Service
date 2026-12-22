<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Throwable;

/** Decides whether the answer a run is about to conclude with may be accepted. */
interface LLMRunVerifier
{
    /**
     * Judges the latest conclusion of a run.
     *
     * @param LLMAgentSession $session The session holding the conclusion as its last message; `review()` asks the model about it without touching the run.
     * @return LLMRunVerdict The approval, or what to correct.
     * @throws Throwable A fault raised while judging the answer.
     */
    public function verify(LLMAgentSession $session): LLMRunVerdict;
}
