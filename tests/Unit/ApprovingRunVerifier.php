<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use Sabatier\Service\LLM\LLMAgentSession;
use Sabatier\Service\LLM\LLMRunVerdict;
use Sabatier\Service\LLM\LLMRunVerifier;

final class ApprovingRunVerifier implements LLMRunVerifier
{
    #[Override]
    public function verify(LLMAgentSession $session): LLMRunVerdict
    {
        return new LLMRunVerdict(true);
    }
}
