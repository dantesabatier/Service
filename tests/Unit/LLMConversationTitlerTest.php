<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMConversationTitler;
use Sabatier\Service\LLM\LLMExecutionDeadline;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMProviderException;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use function Sabatier\Foundation\fatal_error;

final class LLMConversationTitlerTest extends TestCase
{
    #[Test]
    public function sendsTheExchangeAsOneUserMessageWithoutTools(): void
    {
        $client = new LLMConversationTitlerClient(new LLMTurn("Órdenes pendientes", new ArrayClass(), 40, 4, cacheCreationInputTokens: 30, cacheReadInputTokens: 5));

        $turn = new LLMConversationTitler($client)->title("¿Cuántas órdenes hay pendientes?", "Hay 12 órdenes pendientes.");

        $this->assertSame("Órdenes pendientes", $turn->text);
        $this->assertSame(40, $turn->inputTokens);
        $this->assertSame(4, $turn->outputTokens);
        $this->assertSame([30, 5], [$turn->cacheCreationInputTokens, $turn->cacheReadInputTokens]);
        $this->assertSame(1, $client->messages?->count);
        $this->assertSame(LLMMessageRole::user, $client->messages?->first?->role);
        $this->assertSame("User: ¿Cuántas órdenes hay pendientes?\n\nAssistant: Hay 12 órdenes pendientes.", $client->messages?->first?->content);
        $this->assertTrue($client->tools?->isEmpty);
        $this->assertNotNull($client->systemPrompt);
    }

    #[Test]
    public function sendsTheQuestionAloneWhenThereIsNoAnswer(): void
    {
        $client = new LLMConversationTitlerClient(new LLMTurn("Órdenes pendientes", new ArrayClass()));

        new LLMConversationTitler($client)->title("¿Cuántas órdenes hay pendientes?");

        $this->assertSame("¿Cuántas órdenes hay pendientes?", $client->messages?->first?->content);
    }

    #[Test]
    public function stripsTheMarksAModelWrapsATitleIn(): void
    {
        $client = new LLMConversationTitlerClient(new LLMTurn("\n**\"¿Órdenes pendientes?\"**.\nSegunda línea", new ArrayClass()));

        $this->assertSame("¿Órdenes pendientes?", new LLMConversationTitler($client)->title("pregunta")->text);
    }

    #[Test]
    public function fallsBackToTheQuestionWhenTheProviderFails(): void
    {
        $client = new LLMConversationTitlerClient(new LLMProviderException("Unavailable"));

        $turn = new LLMConversationTitler($client)->title("¿Cuántas   órdenes\nhay pendientes en máquinas de bordado esta semana y la próxima?");

        $this->assertSame("¿Cuántas órdenes hay pendientes en máquinas de bordado esta", $turn->text);
        $this->assertSame(0, $turn->inputTokens);
    }

    #[Test]
    public function fallsBackToTheQuestionWhenTheModelAnswersNothing(): void
    {
        $client = new LLMConversationTitlerClient(new LLMTurn("  \"\"  ", new ArrayClass(), 40, 1));

        $turn = new LLMConversationTitler($client)->title("Órdenes de esta semana");

        $this->assertSame("Órdenes de esta semana", $turn->text);
        $this->assertSame(40, $turn->inputTokens);
    }
}

/** Answers every request with the same turn, or fails with the same exception, and keeps what it was sent. */
final class LLMConversationTitlerClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }

    /** @var ArrayClass<LLMMessage>|null */
    public ?ArrayClass $messages = null;
    /** @var ArrayClass<ToolDescriptor>|null */
    public ?ArrayClass $tools = null;
    public ?string $systemPrompt = null;

    /** @param LLMTurn|LLMProviderException $response */
    public function __construct(private readonly LLMTurn|LLMProviderException $response)
    {
        parent::__construct();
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
        $this->messages = $messages;
        $this->tools = $tools;
        $this->systemPrompt = $systemPrompt;
        return $this->response instanceof LLMProviderException ? throw $this->response : $this->response;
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
        fatal_error("The titler client does not build requests.");
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        fatal_error("The titler client does not parse responses.");
    }
}
