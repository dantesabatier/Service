<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Sabatier\Service\LLM\LLMAgentLoop;
use Sabatier\Service\LLM\VerifyingLLMAgentLoop;
use Sabatier\Service\Testing\LLMAgentLoopConformanceTestCase;

final class VerifyingLLMAgentLoopConformanceTest extends LLMAgentLoopConformanceTestCase
{
    protected function loop(): LLMAgentLoop
    {
        return new VerifyingLLMAgentLoop(new ApprovingRunVerifier());
    }
}
