<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Closure;
use JsonSerializable;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use stdClass;
use Throwable;
use function Sabatier\Foundation\fatal_error;

/** Enforces one agent run's context, model, tool, budget, deadline, and trace boundaries independently of its loop strategy. */
final class LLMAgentRuntime implements LLMAgentSession
{
    private const string writeApprovalRequired = "This tool changes state and requires explicit user approval before it can run.";
    private const string toolCallLimit = "The shared tool-call budget is exhausted.";
    private const string subagentCallLimit = "The shared subagent budget is exhausted.";
    private const string inputTokenLimit = "The shared input-token budget is exhausted.";
    private const string outputTokenLimit = "The shared output-token budget is exhausted.";
    private const string totalTokenLimit = "The shared total-token budget is exhausted.";
    private const string closingInstructions = "This run has reached its limit and no further tool call will be executed. Answer the request now, in the user's language, with what your tools have already returned. Say plainly what was left undone or unconfirmed, and state nothing the results do not support. Do not mention this message.";
    private const string deadlineExceeded = "The agent deadline expired before this tool returned a usable result.";
    private readonly LLMExecutionState $executionState;
    private readonly LLMExecutionDeadline $deadline;
    private readonly LLMRunContext $runContext;
    private readonly ?self $parent;
    private readonly ?LLMConversationSummary $summary;
    /** @var ArrayClass<LLMMessage> */
    private ArrayClass $history;
    /** @var ArrayClass<LLMMessage> */
    private ArrayClass $generatedMessages;
    /** @var Dictionary<string> */
    private Dictionary $toolCallCache;
    /** @var Dictionary<bool> */
    private Dictionary $advertisedSyntheticTools;
    /** @var ArrayClass<ToolDescriptor> */
    private ArrayClass $advertisedTools;
    /** @var ArrayClass<ToolDescriptor> Every tool the latest turn was sent with, synthetic ones included. */
    private ArrayClass $latestTools;
    private bool $advertisesToolLoader = false;
    /** @var Dictionary<LLMToolCall> */
    private Dictionary $pendingToolCalls;
    private int $iterations = 0;
    /** @var int<0, max> */
    private int $inputTokens = 0;
    /** @var int<0, max> */
    private int $outputTokens = 0;
    /** @var int<0, max> */
    private int $cacheCreationInputTokens = 0;
    /** @var int<0, max> */
    private int $cacheReadInputTokens = 0;
    /** @var int<0, max> */
    private int $contextTokens = 0;
    private bool $wasExecuted = false;
    private ?LLMAgentLoopOutcome $terminalOutcome = null;
    private ?string $failureReason = null;
    /** @var string|null The failure reason of the latest subagent run, which a propagated stop reason carries up with it. */
    private ?string $subagentFailureReason = null;
    #[Override]
    public int $maxIterations {
        get => $this->environment->maxIterations;
    }
    #[Override]
    public bool $canSpawnSubagents {
        get => $this->environment->canSpawnSubagents;
    }
    #[Override]
    public ?string $systemPrompt {
        get => $this->request->systemPrompt;
    }
    #[Override]
    public ArrayClass $messages {
        get => clone $this->history;
    }
    #[Override]
    private(set) ?LLMContext $context = null;
    #[Override]
    public ArrayClass $tools {
        get => $this->environment->toolExecutor->tools;
    }

    /**
     * @param LLMAgentRunRequest $request The isolated request this runtime owns.
     * @param LLMAgentEnvironment $environment The services and limits hidden from the loop strategy.
     * @param LLMExecutionState|null $executionState Shared consumption state, or `null` for a root run.
     * @param LLMExecutionDeadline|null $deadline Shared deadline, or `null` to derive one for a root run.
     * @param LLMRunContext|null $runContext Trace identity, or `null` to create a root identity.
     * @param self|null $parent The parent runtime whose token totals include this run, or `null` for a root.
     */
    public function __construct(private readonly LLMAgentRunRequest $request, private readonly LLMAgentEnvironment $environment, ?LLMExecutionState $executionState = null, ?LLMExecutionDeadline $deadline = null, ?LLMRunContext $runContext = null, ?self $parent = null)
    {
        $this->executionState = $executionState ?? new LLMExecutionState();
        $this->deadline = $deadline ?? new LLMExecutionDeadline($environment->clock, $environment->timeLimit);
        $this->runContext = $runContext ?? new LLMRunContext();
        $this->parent = $parent;
        $this->history = $request->messages;
        $this->summary = $request->summary?->matches($request->messages) === true ? $request->summary : null;
        $this->generatedMessages = new ArrayClass();
        $this->toolCallCache = new Dictionary();
        $this->advertisedSyntheticTools = new Dictionary();
        $this->advertisedTools = new ArrayClass();
        $this->latestTools = new ArrayClass();
        $this->pendingToolCalls = new Dictionary();
    }

    /**
     * Runs one orchestration strategy once and constructs its result exclusively from a runtime-owned state.
     *
     * @param LLMAgentLoop $loop The strategy allowed to make decisions through this runtime.
     * @return LLMRun The generated messages, accounted tokens and normalized stop condition.
     * @throws Throwable An unexpected fault from the strategy or one of the protected services.
     */
    public function execute(LLMAgentLoop $loop): LLMRun
    {
        if ($this->wasExecuted) {
            fatal_error("An agent runtime can only be executed once.");
        }
        $this->wasExecuted = true;
        $startedAt = $this->environment->clock->monotonicTime;
        try {
            $this->emit(new LLMRunStartedEvent($this->runContext, $this->environment->clock->timestamp, $this->history->count, $this->systemPrompt !== null));
            $outcome = $this->outcome($loop);
            if ($outcome->stopReason->allowsClosingAnswer()) {
                $this->answerAtLimit();
            }
            $run = $this->runForOutcome($outcome);
            $this->emitFinished($run, $startedAt);
            return $run;
        } catch (Throwable $exception) {
            $this->emit(new LLMRunFailedEvent($this->runContext, $this->environment->clock->timestamp, $exception::class, $exception->getMessage(), $this->inputTokens, $this->outputTokens, $this->environment->clock->monotonicTime - $startedAt, $this->cacheCreationInputTokens, $this->cacheReadInputTokens), false);
            throw $exception;
        }
    }

    #[Override]
    public function completeTurn(?ArrayClass $syntheticTools = null): LLMTurn
    {
        $this->enforceActive();
        if (!$this->pendingToolCalls->isEmpty) {
            fatal_error("Every tool call from the previous model turn must receive a result before another turn begins.");
        }
        if ($this->iterations >= $this->maxIterations) {
            $this->interrupt(LLMRunStopReason::iterationCap, true);
        }
        $this->enforceTokenCapacity();
        $this->enforceDeadline();
        $iteration = ++$this->iterations;
        $toolList = $this->toolList($syntheticTools);
        if ($iteration > 1 && $this->environment->client->bindsThinkingToTools && $toolList->array != $this->latestTools->array) {
            $this->discardThinking();
        }
        $this->latestTools = $toolList;
        $context = $this->assembleContext($this->history, $toolList, $iteration);
        $this->enforceDeadline();
        $this->context = $context;
        $turn = $this->performTurn($context, $toolList);
        if ($turn->stopReason === LLMTurnStopReason::toolUse) {
            $this->enforceTokenCapacity();
        }
        return $turn;
    }

    #[Override]
    public function review(ArrayClass $messages, ?ArrayClass $tools = null, ?string $systemPrompt = null): LLMTurn
    {
        $this->enforceActive();
        $this->enforceTokenCapacity();
        $this->enforceDeadline();
        return $this->performTurn(new LLMContext(clone $messages, $systemPrompt), $tools ?? new ArrayClass(), isReview: true);
    }

    #[Override]
    public function rejectConclusion(string $correction): void
    {
        $this->enforceActive();
        $conclusion = $this->generatedMessages->last;
        if ($conclusion === null || $conclusion->role !== LLMMessageRole::assistant || $conclusion->toolCalls?->isEmpty === false) {
            fatal_error("Only a conclusion the model has just given can be rejected.");
        }
        if (trim($correction) === "") {
            fatal_error("A rejected conclusion requires a correction.");
        }
        $this->generatedMessages->popLast();
        $this->history->append(new LLMMessage(LLMMessageRole::user, $correction, isCorrection: true));
    }

    #[Override]
    public function executeTool(LLMToolCall $call): LLMToolExecutionResult
    {
        $discovery = $this->environment->toolDiscovery;
        if ($discovery !== null && $this->advertisesToolLoader && $call->name === LLMToolDiscovery::toolName) {
            return $this->performToolCall($call, false, false, function () use ($discovery, $call): LLMAgentToolResult {
                $result = $discovery->load($call, $this->tools, $this->advertisedTools);
                return new LLMAgentToolResult($result->text, $result->isError);
            });
        }
        return $this->performToolCall($call, false, true, function () use ($call): LLMAgentToolResult {
            $result = $this->environment->toolExecutor->execute($call, $this->deadline);
            return new LLMAgentToolResult($result->text, $result->isError, structuredContent: $result->structuredContent);
        });
    }

    #[Override]
    public function completeSyntheticToolCall(LLMToolCall $call, string $message): LLMToolExecutionResult
    {
        $this->enforceSyntheticCall($call);
        return $this->performToolCall($call, false, false, fn(): LLMAgentToolResult => new LLMAgentToolResult($message));
    }

    #[Override]
    public function rejectToolCall(LLMToolCall $call, string $message): LLMToolExecutionResult
    {
        return $this->performToolCall($call, false, false, fn(): LLMAgentToolResult => new LLMAgentToolResult($message, true));
    }

    #[Override]
    public function rejectSyntheticToolCall(LLMToolCall $call, string $message): LLMToolExecutionResult
    {
        $this->enforceSyntheticCall($call);
        return $this->rejectToolCall($call, $message);
    }

    #[Override]
    public function executeSubagent(LLMToolCall $call, LLMAgentRunRequest $request, LLMAgentLoop $loop, Closure $transform): LLMToolExecutionResult
    {
        if (!$this->canSpawnSubagents) {
            fatal_error("This agent run cannot launch subagents.");
        }
        $this->enforceSyntheticCall($call);
        return $this->performToolCall($call, true, false, function () use ($request, $loop, $transform): LLMAgentToolResult {
            $runtime = new self($request, $this->environment->child(), $this->executionState, $this->deadline, $this->runContext->child(), $this);
            $run = $runtime->execute($loop);
            $this->subagentFailureReason = $run->failureReason;
            return $transform($run);
        });
    }

    /**
     * @param LLMAgentLoop $loop
     * @return LLMAgentLoopOutcome
     * @throws Throwable
     */
    private function outcome(LLMAgentLoop $loop): LLMAgentLoopOutcome
    {
        try {
            $outcome = $loop->run($this);
            return $this->terminalOutcome ??= $outcome;
        } catch (LLMRunInterruptedException $exception) {
            return $this->terminalOutcome ??= new LLMAgentLoopOutcome($exception->stopReason, $exception->isRetryable);
        } catch (LLMToolProviderException $exception) {
            if ($this->terminalOutcome === null) {
                $this->failureReason = $exception->getMessage();
            }
            return $this->terminalOutcome ??= new LLMAgentLoopOutcome(LLMRunStopReason::toolProviderFailure, $exception->isTransient);
        }
    }

    /**
     * The turn is sent with the tools of the previous one, though none will run: taking them away would discard the provider's prompt cache and invalidate the reasoning tied to them. The limit has already ended the run, so a closing turn that fails leaves it as it was.
     *
     * @throws Throwable
     */
    private function answerAtLimit(): void
    {
        if ($this->iterations === 0 || $this->history->last?->role === LLMMessageRole::assistant || $this->deadline->hasExpired || $this->executionState->tokenStopReason($this->environment->executionPolicy, true) !== null) {
            return;
        }
        $history = $this->history->appending(new LLMMessage(LLMMessageRole::user, self::closingInstructions, isCorrection: true));
        try {
            $context = $this->assembleContext($history, $this->latestTools, ++$this->iterations);
            $this->enforceDeadline();
            $this->performTurn($context, $this->latestTools, isClosing: true);
        } catch (LLMRunInterruptedException) {
        }
    }

    /**
     * @param ArrayClass<LLMMessage> $history
     * @param ArrayClass<ToolDescriptor> $tools
     * @param int $iteration
     * @return LLMContext
     * @throws Throwable
     */
    private function assembleContext(ArrayClass $history, ArrayClass $tools, int $iteration): LLMContext
    {
        $this->emit(new LLMContextAssemblyStartedEvent($this->runContext, $this->environment->clock->timestamp, $iteration, $history->count));
        $startedAt = $this->environment->clock->monotonicTime;
        try {
            $context = $this->summary === null ? $this->environment->contextAssembler->assemble($history, $tools, $this->systemPrompt) : $this->assembleSummarized($history, $tools, $this->summary);
        } catch (Throwable $exception) {
            $this->emit(new LLMContextAssemblyFailedEvent($this->runContext, $this->environment->clock->timestamp, $iteration, $exception::class, $exception->getMessage(), $this->environment->clock->monotonicTime - $startedAt));
            throw $exception;
        }
        $this->emit(new LLMContextAssemblyFinishedEvent($this->runContext, $this->environment->clock->timestamp, $iteration, $context->messages->count, $context->omittedMessageCount, $context->wasCompacted, $context->isWithinLimit, $this->environment->clock->monotonicTime - $startedAt));
        if (!$context->isWithinLimit) {
            $this->interrupt(LLMRunStopReason::contextLimit, false);
        }
        return $context;
    }

    /**
     * Only the assembler receives the shortened history: the complete one still tells which tools the conversation loaded. An assembler that drops the summary counts it as omitted, but it was never a message of the history, so it is discounted.
     *
     * @param ArrayClass<LLMMessage> $history
     * @param ArrayClass<ToolDescriptor> $tools
     * @param LLMConversationSummary $summary
     * @return LLMContext
     * @throws Throwable
     */
    private function assembleSummarized(ArrayClass $history, ArrayClass $tools, LLMConversationSummary $summary): LLMContext
    {
        $message = $summary->message;
        $system = new ArrayClass($history->prefix($summary->messageCount))->filter(fn(LLMMessage $candidate): bool => $candidate->role === LLMMessageRole::system);
        $messages = $system->appending($message)->appendingContentsOf($history->dropFirst($summary->messageCount));
        $context = $this->environment->contextAssembler->assemble($messages, $tools, $this->systemPrompt);
        $isSent = $context->messages->contains(fn(LLMMessage $candidate): bool => $candidate->role === $message->role && $candidate->content === $message->content);
        $omittedMessageCount = $summary->messageCount - $system->count + $context->omittedMessageCount - ($isSent ? 0 : 1);
        return new LLMContext($context->messages, $context->systemPrompt, max(0, $omittedMessageCount), $isSent || $context->wasCompacted, $context->isWithinLimit);
    }

    /**
     * @param LLMContext $context
     * @param ArrayClass<ToolDescriptor> $tools
     * @param bool $isReview
     * @param bool $isClosing
     * @return LLMTurn
     * @throws Throwable
     */
    private function performTurn(LLMContext $context, ArrayClass $tools, bool $isReview = false, bool $isClosing = false): LLMTurn
    {
        $this->emit(new LLMModelTurnStartedEvent($this->runContext, $this->environment->clock->timestamp, $this->iterations, $context->messages->count, $context->omittedMessageCount, $context->wasCompacted, $isReview));
        $startedAt = $this->environment->clock->monotonicTime;
        try {
            $turn = $this->environment->client->complete($context->messages, $tools, $context->systemPrompt, $this->deadline);
            $this->deadline->enforce();
        } catch (LLMDeadlineExceededException $exception) {
            $this->emit(new LLMModelTurnFailedEvent($this->runContext, $this->environment->clock->timestamp, $this->iterations, $exception::class, $exception->getMessage(), $this->environment->clock->monotonicTime - $startedAt, $isReview));
            $this->interrupt(LLMRunStopReason::deadline, true);
        } catch (LLMProviderException $exception) {
            $this->emit(new LLMModelTurnFailedEvent($this->runContext, $this->environment->clock->timestamp, $this->iterations, $exception::class, $exception->getMessage(), $this->environment->clock->monotonicTime - $startedAt, $isReview));
            $this->interrupt(LLMRunStopReason::providerFailure, $exception->isTransient, $exception->getMessage());
        } catch (Throwable $exception) {
            $this->emit(new LLMModelTurnFailedEvent($this->runContext, $this->environment->clock->timestamp, $this->iterations, $exception::class, $exception->getMessage(), $this->environment->clock->monotonicTime - $startedAt, $isReview));
            throw $exception;
        }
        $this->recordTokens($turn);
        if (!$isReview) {
            $this->contextTokens = $turn->inputTokens + $turn->outputTokens;
        }
        if ($isClosing) {
            $this->recordClosingTurn($turn, $startedAt);
        } elseif (!$isReview) {
            $this->recordTurn($turn, $startedAt);
        }
        $this->emit(new LLMModelTurnFinishedEvent($this->runContext, $this->environment->clock->timestamp, $this->iterations, $turn->inputTokens, $turn->outputTokens, $turn->stopReason, $turn->toolCalls->count, $this->environment->clock->monotonicTime - $startedAt, $turn->cacheCreationInputTokens, $turn->cacheReadInputTokens, $isReview));
        if (($stopReason = $this->executionState->tokenStopReason($this->environment->executionPolicy, false)) !== null) {
            $this->interrupt($stopReason, true);
        }
        match ($turn->stopReason) {
            LLMTurnStopReason::outputLimit => $this->interrupt(LLMRunStopReason::outputLimit, true),
            LLMTurnStopReason::refusal => $this->interrupt(LLMRunStopReason::refusal, false),
            LLMTurnStopReason::completed, LLMTurnStopReason::toolUse => null,
        };
        return $turn;
    }

    /**
     * @param LLMTurn $turn
     * @param float $startedAt
     * @throws Throwable
     */
    private function recordTurn(LLMTurn $turn, float $startedAt): void
    {
        $this->enforceAnswer($turn, $startedAt);
        $this->append(new LLMMessage(LLMMessageRole::assistant, $turn->text, $turn->toolCalls, outputTokens: $turn->outputTokens, thinkingBlocks: $turn->thinkingBlocks, reasoningContent: $turn->reasoningContent, contentBlocks: $turn->contentBlocks));
        foreach ($turn->toolCalls as $toolCall) {
            if ($this->pendingToolCalls[$toolCall->id] !== null) {
                $this->failTurn("The model returned duplicate tool-call identifiers.", false, $startedAt);
            }
            $this->pendingToolCalls[$toolCall->id] = $toolCall;
        }
    }

    /**
     * The answer is kept without its reasoning, which providers accept back only after the instructions the finished run leaves out.
     *
     * @param LLMTurn $turn
     * @param float $startedAt
     * @throws Throwable
     */
    private function recordClosingTurn(LLMTurn $turn, float $startedAt): void
    {
        $this->enforceAnswer($turn, $startedAt);
        if ($turn->stopReason === LLMTurnStopReason::completed) {
            $this->append(new LLMMessage(LLMMessageRole::assistant, $turn->text, outputTokens: $turn->outputTokens));
        }
    }

    /**
     * @param LLMTurn $turn
     * @param float $startedAt
     * @throws Throwable
     */
    private function enforceAnswer(LLMTurn $turn, float $startedAt): void
    {
        if ($turn->stopReason === LLMTurnStopReason::completed && trim((string)$turn->text) === "") {
            $this->failTurn("The model ended its turn without an answer or a tool call.", true, $startedAt);
        }
    }

    /**
     * @param string $reason
     * @param bool $isRetryable
     * @param float $startedAt
     * @return never
     * @throws Throwable
     */
    private function failTurn(string $reason, bool $isRetryable, float $startedAt): never
    {
        $this->emit(new LLMModelTurnFailedEvent($this->runContext, $this->environment->clock->timestamp, $this->iterations, LLMProviderException::class, $reason, $this->environment->clock->monotonicTime - $startedAt));
        $this->interrupt(LLMRunStopReason::providerFailure, $isRetryable, $reason);
    }

    /**
     * @throws LLMRunInterruptedException
     */
    private function enforceTokenCapacity(): void
    {
        if (($stopReason = $this->executionState->tokenStopReason($this->environment->executionPolicy, true)) !== null) {
            $this->interrupt($stopReason, true);
        }
    }

    private function discardThinking(): void
    {
        $this->history = $this->history->map(fn(LLMMessage $message): LLMMessage => $message->withoutThinking());
        $this->generatedMessages = $this->generatedMessages->map(fn(LLMMessage $message): LLMMessage => $message->withoutThinking());
    }

    /**
     * @param ArrayClass<ToolDescriptor>|null $syntheticTools
     * @return ArrayClass<ToolDescriptor>
     */
    private function toolList(?ArrayClass $syntheticTools): ArrayClass
    {
        $catalogue = $this->tools;
        $discovery = $this->environment->toolDiscovery;
        $this->advertisedTools = $discovery?->visibleTools($catalogue, $this->loadedToolNames($discovery)) ?? $catalogue;
        $loader = $discovery?->loader($catalogue, $this->advertisedTools);
        $this->advertisesToolLoader = $loader !== null;
        $reserved = $loader === null ? $catalogue : $catalogue->appending($loader);
        $tools = $loader === null ? $this->advertisedTools : $this->advertisedTools->appending($loader);
        if ($loader !== null && $catalogue->contains(fn(ToolDescriptor $candidate): bool => $candidate->name === $loader->name)) {
            fatal_error("Tool names must be unique within an agent turn: $loader->name.");
        }
        /** @var Dictionary<bool> $syntheticNames */
        $syntheticNames = new Dictionary();
        foreach ($syntheticTools ?? new ArrayClass() as $tool) {
            if ($reserved->contains(fn(ToolDescriptor $candidate): bool => $candidate->name === $tool->name) || $syntheticNames[$tool->name] === true) {
                fatal_error("Tool names must be unique within an agent turn: $tool->name.");
            }
            $syntheticNames[$tool->name] = true;
            $tools = $tools->appending($tool);
        }
        $this->advertisedSyntheticTools = $syntheticNames;
        return $tools;
    }

    /**
     * @param LLMToolDiscovery $discovery
     * @return ArrayClass<string>
     */
    private function loadedToolNames(LLMToolDiscovery $discovery): ArrayClass
    {
        $loaded = $discovery->loadedToolNames($this->history);
        return $this->parent === null ? $loaded : $loaded->appendingContentsOf($this->parent->loadedToolNames($discovery));
    }

    /**
     * @param LLMToolCall $call
     * @param bool $isSubagent
     * @param bool $isRealTool
     * @param Closure(): LLMAgentToolResult $operation
     * @return LLMToolExecutionResult
     * @throws Throwable
     */
    private function performToolCall(LLMToolCall $call, bool $isSubagent, bool $isRealTool, Closure $operation): LLMToolExecutionResult
    {
        $this->enforceActive();
        $this->enforcePendingToolCall($call);
        $this->emit(new LLMToolCallStartedEvent($this->runContext, $this->environment->clock->timestamp, $this->iterations, $call->id, $call->name));
        $startedAt = $this->environment->clock->monotonicTime;
        $didFinish = false;
        $argumentsError = $this->pendingToolCalls[$call->id]?->argumentsError;
        if ($argumentsError !== null) {
            $isRealTool = false;
            $operation = fn(): LLMAgentToolResult => new LLMAgentToolResult($argumentsError, true);
        }
        try {
            $this->deadline->enforce();
            $isCacheable = false;
            $changesState = false;
            if ($isRealTool && $this->environment->toolExecutor->contains($call)) {
                $changesState = !$this->environment->toolExecutor->isReadOnly($call);
                if ($changesState && !$this->environment->executionPolicy->approvesWrite($call)) {
                    $this->finishInterruptedToolCall($call, LLMRunStopReason::writeApprovalRequired, LLMToolCallDisposition::denied, self::writeApprovalRequired, false, $startedAt, $didFinish);
                }
                $isCacheable = $this->environment->toolExecutor->isCacheable($call);
            }
            if (($stopReason = $this->executionState->consumeToolCall($this->environment->executionPolicy, $isSubagent)) !== null) {
                $this->finishInterruptedToolCall($call, $stopReason, LLMToolCallDisposition::budgetExceeded, $this->stopReasonText($stopReason), true, $startedAt, $didFinish);
            }
            $cacheKey = $this->toolCallCacheKey($call);
            $cached = $isCacheable ? $this->toolCallCache[$cacheKey] : null;
            if ($cached !== null) {
                $text = $this->repeatedCallText($cached);
                $this->finishToolCall($call, $text, false, LLMToolCallDisposition::cached, 0.0, $didFinish);
                return new LLMToolExecutionResult($text);
            }
            if ($changesState) {
                $this->invalidateToolCallCaches();
            }
            $outcome = $operation();
            $disposition = $outcome->isError ? LLMToolCallDisposition::failed : LLMToolCallDisposition::executed;
            $this->finishToolCall($call, $outcome->text, $outcome->isError, $disposition, $this->environment->clock->monotonicTime - $startedAt, $didFinish, $outcome->structuredContent);
            if (!$outcome->isError && $isCacheable) {
                $this->toolCallCache[$cacheKey] = $outcome->text;
            }
            if ($outcome->stopReason !== null) {
                $this->interrupt($outcome->stopReason, $outcome->isRetryable, $isSubagent ? $this->subagentFailureReason : null);
            }
            $this->enforceDeadline();
            if (($stopReason = $this->executionState->tokenStopReason($this->environment->executionPolicy, true)) !== null) {
                $this->interrupt($stopReason, true);
            }
            return new LLMToolExecutionResult($outcome->text, $outcome->isError, $outcome->structuredContent);
        } catch (LLMRunInterruptedException $exception) {
            throw $exception;
        } catch (LLMDeadlineExceededException) {
            $this->finishToolCall($call, self::deadlineExceeded, true, LLMToolCallDisposition::deadlineExceeded, $this->environment->clock->monotonicTime - $startedAt, $didFinish);
            $this->interrupt(LLMRunStopReason::deadline, true);
        } catch (LLMToolProviderException $exception) {
            if (!$didFinish) {
                $didFinish = true;
                $this->emit(new LLMToolCallFinishedEvent($this->runContext, $this->environment->clock->timestamp, $this->iterations, $call->id, $call->name, LLMToolCallDisposition::providerFailure, 0, $this->environment->clock->monotonicTime - $startedAt));
            }
            $this->interrupt(LLMRunStopReason::toolProviderFailure, $exception->isTransient, $exception->getMessage());
        } catch (Throwable $exception) {
            if (!$didFinish) {
                $didFinish = true;
                $this->emit(new LLMToolCallFinishedEvent($this->runContext, $this->environment->clock->timestamp, $this->iterations, $call->id, $call->name, LLMToolCallDisposition::failed, 0, $this->environment->clock->monotonicTime - $startedAt));
            }
            throw $exception;
        }
    }

    /**
     * @param LLMToolCall $call
     * @param LLMRunStopReason $stopReason
     * @param LLMToolCallDisposition $disposition
     * @param string $text
     * @param bool|null $isRetryable
     * @param float $startedAt
     * @param bool &$didFinish
     * @throws Throwable
     */
    private function finishInterruptedToolCall(LLMToolCall $call, LLMRunStopReason $stopReason, LLMToolCallDisposition $disposition, string $text, ?bool $isRetryable, float $startedAt, bool &$didFinish): never
    {
        $this->finishToolCall($call, $text, true, $disposition, $this->environment->clock->monotonicTime - $startedAt, $didFinish);
        $this->interrupt($stopReason, $isRetryable);
    }

    /**
     * @param LLMToolCall $call
     * @param string $text
     * @param bool $isError
     * @param LLMToolCallDisposition $disposition
     * @param float $duration
     * @param bool $didFinish
     * @param array<array-key, mixed>|null $structuredContent
     * @throws Throwable
     */
    private function finishToolCall(LLMToolCall $call, string $text, bool $isError, LLMToolCallDisposition $disposition, float $duration, bool &$didFinish, ?array $structuredContent = null): void
    {
        $this->append(new LLMMessage(LLMMessageRole::tool, $text, toolCallId: $call->id, isError: $isError, structuredContent: $structuredContent));
        $this->pendingToolCalls->removeValueForKey($call->id);
        $didFinish = true;
        $this->emit(new LLMToolCallFinishedEvent($this->runContext, $this->environment->clock->timestamp, $this->iterations, $call->id, $call->name, $disposition, strlen($text), $duration));
    }

    private function enforceSyntheticCall(LLMToolCall $call): void
    {
        if ($this->advertisedSyntheticTools[$call->name] !== true) {
            fatal_error("The strategy did not advertise a synthetic tool named $call->name on the latest turn.");
        }
    }

    private function enforcePendingToolCall(LLMToolCall $call): void
    {
        $pending = $this->pendingToolCalls[$call->id];
        if ($pending === null || $pending->name !== $call->name || $this->toolCallCacheKey($pending) !== $this->toolCallCacheKey($call)) {
            fatal_error("The model did not request this exact tool call in its latest turn.");
        }
    }

    private function append(LLMMessage $message): void
    {
        $this->history->append($message);
        $this->generatedMessages->append($message);
    }

    /**
     * @throws LLMRunInterruptedException
     */
    private function enforceActive(): void
    {
        if ($this->terminalOutcome !== null) {
            throw new LLMRunInterruptedException($this->terminalOutcome->stopReason, $this->terminalOutcome->isRetryable);
        }
    }

    /**
     * @param LLMRunStopReason $stopReason
     * @param bool|null $isRetryable
     * @param string|null $failureReason
     * @throws LLMRunInterruptedException
     */
    private function interrupt(LLMRunStopReason $stopReason, ?bool $isRetryable, ?string $failureReason = null): never
    {
        if ($this->terminalOutcome === null) {
            $this->terminalOutcome = new LLMAgentLoopOutcome($stopReason, $isRetryable);
            $this->failureReason = $failureReason;
        }
        throw new LLMRunInterruptedException($this->terminalOutcome->stopReason, $this->terminalOutcome->isRetryable);
    }

    /**
     * @throws LLMRunInterruptedException
     */
    private function enforceDeadline(): void
    {
        try {
            $this->deadline->enforce();
        } catch (LLMDeadlineExceededException) {
            $this->interrupt(LLMRunStopReason::deadline, true);
        }
    }

    private function recordTokens(LLMTurn $turn): void
    {
        $this->executionState->recordTokens($turn->inputTokens, $turn->outputTokens);
        $runtime = $this;
        while ($runtime !== null) {
            $runtime->inputTokens += $turn->inputTokens;
            $runtime->outputTokens += $turn->outputTokens;
            $runtime->cacheCreationInputTokens += $turn->cacheCreationInputTokens;
            $runtime->cacheReadInputTokens += $turn->cacheReadInputTokens;
            $runtime = $runtime->parent;
        }
    }

    private function runForOutcome(LLMAgentLoopOutcome $outcome): LLMRun
    {
        $run = new LLMRun(clone $this->generatedMessages, $this->inputTokens, $this->outputTokens, $outcome->stopReason, $outcome->isRetryable, $this->failureReason ?? $outcome->failureReason, $this->cacheCreationInputTokens, $this->cacheReadInputTokens, $this->contextTokens);
        if ($outcome->stopReason === LLMRunStopReason::done && !$run->isComplete) {
            fatal_error("An agent loop cannot complete without a conclusive assistant turn recorded by its session.");
        }
        return $run;
    }

    /**
     * @param LLMRun $run
     * @param float $startedAt
     * @throws Throwable
     */
    private function emitFinished(LLMRun $run, float $startedAt): void
    {
        $this->emit(new LLMRunFinishedEvent($this->runContext, $this->environment->clock->timestamp, $run->stopReason, $run->isComplete, $run->isRetryable, $run->messages->count, $run->inputTokens, $run->outputTokens, $this->environment->clock->monotonicTime - $startedAt, $run->cacheCreationInputTokens, $run->cacheReadInputTokens));
    }

    /**
     * @param LLMRunEvent $event
     * @param bool $honorFailurePolicy
     * @throws Throwable
     */
    private function emit(LLMRunEvent $event, bool $honorFailurePolicy = true): void
    {
        if ($this->environment->observer === null) {
            return;
        }
        try {
            $this->environment->observer->observe($event);
        } catch (Throwable $exception) {
            if ($honorFailurePolicy && $this->environment->observerFailurePolicy === LLMRunObserverFailurePolicy::strict) {
                throw $exception;
            }
            error_log("LLM run observer failed: {$exception->getMessage()}");
        }
    }

    private function invalidateToolCallCaches(): void
    {
        $runtime = $this;
        while ($runtime !== null) {
            $runtime->toolCallCache->removeAll();
            $runtime = $runtime->parent;
        }
    }

    private function toolCallCacheKey(LLMToolCall $toolCall): string
    {
        return hash("sha256", serialize([$toolCall->name, $this->canonicalToolValue($toolCall->arguments)]));
    }

    private function canonicalToolValue(mixed $value): array
    {
        if ($value instanceof Dictionary) {
            return ["dictionary", $value->keys->sort()->map(fn(string $key): array => [$key, $this->canonicalToolValue($value[$key])])->array];
        }
        if ($value instanceof ArrayClass) {
            return ["array", $value->map(fn(mixed $element): array => $this->canonicalToolValue($element))->array];
        }
        if ($value instanceof stdClass) {
            return $this->canonicalToolValue(Dictionary::dictionaryWithArray($value));
        }
        if ($value instanceof JsonSerializable) {
            return ["json", $value::class, $this->canonicalToolValue($value->jsonSerialize())];
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return ["array", array_map($this->canonicalToolValue(...), $value)];
            }
            ksort($value);
            return ["dictionary", array_map($this->canonicalToolValue(...), $value)];
        }
        return [get_debug_type($value), $value];
    }

    private function repeatedCallText(string $cached): string
    {
        return "Do not call this tool with these arguments again — you already did, and it returned:\n\n$cached";
    }

    private function stopReasonText(LLMRunStopReason $stopReason): string
    {
        return match ($stopReason) {
            LLMRunStopReason::toolCallLimit => self::toolCallLimit,
            LLMRunStopReason::subagentCallLimit => self::subagentCallLimit,
            LLMRunStopReason::inputTokenLimit => self::inputTokenLimit,
            LLMRunStopReason::outputTokenLimit => self::outputTokenLimit,
            LLMRunStopReason::totalTokenLimit => self::totalTokenLimit,
            LLMRunStopReason::done, LLMRunStopReason::iterationCap, LLMRunStopReason::deadline, LLMRunStopReason::providerFailure, LLMRunStopReason::toolProviderFailure, LLMRunStopReason::outputLimit, LLMRunStopReason::refusal, LLMRunStopReason::writeApprovalRequired, LLMRunStopReason::contextLimit, LLMRunStopReason::verificationFailed => "The agent run stopped before this tool could execute.",
        };
    }
}
