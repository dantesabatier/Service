<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Closure;
use Override;
use Sabatier\Service\LLM\LLMAgentLoop;
use Sabatier\Service\LLM\LLMAgentLoopOutcome;
use Sabatier\Service\LLM\LLMAgentSession;

final readonly class ReviewClosureLoop implements LLMAgentLoop
{
    /** @param Closure(LLMAgentSession): LLMAgentLoopOutcome $closure */
    public function __construct(private Closure $closure)
    {
    }

    #[Override]
    public function run(LLMAgentSession $session): LLMAgentLoopOutcome
    {
        return ($this->closure)($session);
    }
}
