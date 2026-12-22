<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Closure;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMExecutionDeadline;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use function Sabatier\Foundation\fatal_error;

final class ReviewScriptedClient extends LLMClient
{
    /** @var ArrayClass<ArrayClass<LLMMessage>> */
    private(set) ArrayClass $requests;
    /** @var ArrayClass<ArrayClass<ToolDescriptor>> */
    private(set) ArrayClass $tools;
    /** @var ArrayClass<string|null> */
    private(set) ArrayClass $systemPrompts;

    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    /**
     * @param ArrayClass<LLMTurn> $turns
     * @param Closure(int): void|null $onRequest
     */
    public function __construct(private readonly ArrayClass $turns, private readonly ?Closure $onRequest = null)
    {
        parent::__construct();
        $this->requests = new ArrayClass();
        $this->tools = new ArrayClass();
        $this->systemPrompts = new ArrayClass();
    }

    /**
     * @param int $request
     * @return ArrayClass<string>
     */
    public function contents(int $request): ArrayClass
    {
        return $this->requests[$request]->map(fn(LLMMessage $message): string => (string)$message->content);
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @param LLMExecutionDeadline|null $deadline
     * @return LLMTurn
     */
    #[Override]
    public function complete(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null, ?LLMExecutionDeadline $deadline = null): LLMTurn
    {
        $request = $this->requests->count;
        $this->requests->append($messages);
        $this->tools->append($tools);
        $this->systemPrompts->append($systemPrompt);
        if ($this->onRequest !== null) {
            ($this->onRequest)($request);
        }
        return $this->turns[$request] ?? fatal_error("Unexpected LLM call.");
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @param ArrayClass<ToolDescriptor> $tools
     * @param string|null $systemPrompt
     * @return URLRequest
     */
    #[Override]
    protected function buildRequest(ArrayClass $messages, ArrayClass $tools, ?string $systemPrompt = null): URLRequest
    {
        fatal_error("Scripted client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("Scripted client does not parse responses.");
    }
}
