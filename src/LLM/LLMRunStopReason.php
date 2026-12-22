<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

/** Why an agentic run stopped, distinguishing the endings a caller must react to differently. */
enum LLMRunStopReason: string
{
    case done = "done";
    case iterationCap = "iterationCap";
    case deadline = "deadline";
    case providerFailure = "providerFailure";
    case toolProviderFailure = "toolProviderFailure";
    case outputLimit = "outputLimit";
    case refusal = "refusal";
    case toolCallLimit = "toolCallLimit";
    case subagentCallLimit = "subagentCallLimit";
    case inputTokenLimit = "inputTokenLimit";
    case outputTokenLimit = "outputTokenLimit";
    case totalTokenLimit = "totalTokenLimit";
    case writeApprovalRequired = "writeApprovalRequired";
    case contextLimit = "contextLimit";
    case verificationFailed = "verificationFailed";

    /**
     * Whether a run that stops for this reason still has the means to say what it found: it ran out of turns or calls, not of tokens, time or context.
     *
     * @return bool
     */
    public function allowsClosingAnswer(): bool
    {
        return match ($this) {
            self::iterationCap, self::toolCallLimit, self::subagentCallLimit => true,
            self::done, self::deadline, self::providerFailure, self::toolProviderFailure, self::outputLimit, self::refusal, self::inputTokenLimit, self::outputTokenLimit, self::totalTokenLimit, self::writeApprovalRequired, self::contextLimit, self::verificationFailed => false,
        };
    }
}
