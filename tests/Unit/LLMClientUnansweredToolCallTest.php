<?php

// PHPUnit intentionally owns the exception boundary for this test file.
/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Foundation\URL;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMExecutionDeadline;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\MCP\Response\ToolDescriptor;

final class LLMClientUnansweredToolCallTest extends TestCase
{
    #[Test]
    public function aCallLeftWithoutAResultIsAnsweredBeforeTheNextMessage(): void
    {
        $sent = $this->sentMessages(new ArrayClass([
            $this->assistant("1", "2"),
            $this->answer("1"),
            new LLMMessage(LLMMessageRole::user, "go on"),
        ]));

        $this->assertSame(["assistant", "tool:1", "tool:2", "user"], $this->outline($sent));
        $this->assertTrue($sent[2]->isError);
        $this->assertStringContainsString("Do not assume this call succeeded", (string)$sent[2]->content);
    }

    #[Test]
    public function aCallLeftWithoutAResultAtTheEndIsAnswered(): void
    {
        $this->assertSame(["assistant", "tool:1"], $this->outline($this->sentMessages(new ArrayClass([$this->assistant("1")]))));
    }

    #[Test]
    public function anIdentifierReusedByALaterTurnIsAnsweredInItsOwnTurn(): void
    {
        $sent = $this->sentMessages(new ArrayClass([
            $this->assistant("1"),
            $this->answer("1"),
            $this->assistant("1"),
            new LLMMessage(LLMMessageRole::user, "go on"),
        ]));

        $this->assertSame(["assistant", "tool:1", "assistant", "tool:1", "user"], $this->outline($sent));
    }

    #[Test]
    public function aFullyAnsweredHistoryIsSentAsItIs(): void
    {
        $messages = new ArrayClass([$this->assistant("1", "2"), $this->answer("1"), $this->answer("2"), new LLMMessage(LLMMessageRole::user, "go on")]);

        $this->assertSame($messages->array, $this->sentMessages($messages)->array);
        $this->assertSame(4, $messages->count);
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @return ArrayClass<LLMMessage>
     */
    private function sentMessages(ArrayClass $messages): ArrayClass
    {
        $client = new RequestRecordingClient();
        $client->complete($messages, new ArrayClass());
        return $client->sentMessages;
    }

    private function assistant(string ...$ids): LLMMessage
    {
        return new LLMMessage(LLMMessageRole::assistant, null, new ArrayClass($ids)->map(fn(string $id): LLMToolCall => new LLMToolCall($id, "probe", new Dictionary())));
    }

    private function answer(string $id): LLMMessage
    {
        return new LLMMessage(LLMMessageRole::tool, "result", toolCallId: $id);
    }

    /**
     * @param ArrayClass<LLMMessage> $messages
     * @return list<string>
     */
    private function outline(ArrayClass $messages): array
    {
        /** @var list<string> */
        return $messages->map(fn(LLMMessage $message): string => $message->toolCallId === null ? $message->role->value : "{$message->role->value}:$message->toolCallId")->array;
    }
}

final class RequestRecordingClient extends LLMClient
{
    #[Override]
    public string $version {
        get => "test";
    }
    #[Override]
    public int $maxTokens {
        get => 1024;
    }
    /** @var ArrayClass<LLMMessage> The messages the latest request was built from. */
    public ArrayClass $sentMessages {
        get => $this->sentMessages ??= new ArrayClass();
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
        $this->sentMessages = $messages;
        return new URLRequest(new URL("https://example.test/v1/messages"));
    }

    /**
     * @param URLRequest $request
     * @param LLMExecutionDeadline|null $deadline
     * @return Dictionary<mixed>
     */
    #[Override]
    protected function send(URLRequest $request, ?LLMExecutionDeadline $deadline = null): Dictionary
    {
        return new Dictionary();
    }

    /**
     * @param Dictionary<mixed> $body
     * @return LLMTurn
     */
    #[Override]
    protected function parse(Dictionary $body): LLMTurn
    {
        return new LLMTurn("answer", new ArrayClass());
    }
}
