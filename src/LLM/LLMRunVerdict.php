<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use function Sabatier\Foundation\fatal_error;

/** What a verifier decided about the answer a run is about to conclude with. */
final readonly class LLMRunVerdict
{
    /**
     * @param bool $isApproved Whether the answer may conclude the run.
     * @param string|null $correction What the model should correct in a rejected answer, or `null` when the verifier has nothing to ask for: the run then ends without another attempt.
     */
    public function __construct(public bool $isApproved, public ?string $correction = null)
    {
        if ($isApproved && $correction !== null) {
            fatal_error("An approved answer has nothing to correct.");
        }
    }
}
