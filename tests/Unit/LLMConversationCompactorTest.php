<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Service\LLM\LLMConversationCompaction;
use Sabatier\Service\LLM\LLMConversationCompactor;
use Sabatier\Service\LLM\LLMConversationSummary;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMProviderException;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\LLM\LLMTurnStopReason;

final class LLMConversationCompactorTest extends TestCase
{
    #[Test]
    public function aConversationUnderTheLimitIsLeftAlone(): void
    {
        $client = $this->client();
        $summary = new LLMConversationSummary("earlier", 2);

        $compaction = $this->compact($client, $this->history(5), 1000, $summary);

        $this->assertSame($summary, $compaction->summary);
        $this->assertSame(0, $compaction->inputTokens);
        $this->assertTrue($client->requests->isEmpty);
    }

    #[Test]
    public function theOldestTurnsAreSummarizedAndTheLatestStay(): void
    {
        $client = $this->client();

        $compaction = $this->compact($client, $this->history(5), 1001);

        $this->assertSame("the summary", $compaction->summary?->text);
        $this->assertSame(6, $compaction->summary?->messageCount);
        $this->assertSame([40, 4, 30, 5], [$compaction->inputTokens, $compaction->outputTokens, $compaction->cacheCreationInputTokens, $compaction->cacheReadInputTokens]);
        $this->assertTrue($client->tools[0]->isEmpty);
        $this->assertNotNull($client->systemPrompts[0]);
        $material = $this->material($client);
        $this->assertArrayNotHasKey("summary", $material);
        $this->assertCount(6, $material["conversation"]);
        $this->assertStringStartsWith("question 1", $material["conversation"][0]["content"]);
        $this->assertStringStartsWith("answer 3", $material["conversation"][5]["content"]);
    }

    #[Test]
    public function aLaterSummaryStartsFromThePreviousOne(): void
    {
        $client = $this->client();

        $compaction = $this->compact($client, $this->history(6), 1001, new LLMConversationSummary("earlier", 2));

        $material = $this->material($client);
        $this->assertSame(8, $compaction->summary?->messageCount);
        $this->assertSame("earlier", $material["summary"]);
        $this->assertCount(6, $material["conversation"]);
        $this->assertStringStartsWith("question 2", $material["conversation"][0]["content"]);
    }

    #[Test]
    public function aSummaryThatDoesNotMatchTheHistoryIsDiscarded(): void
    {
        $client = $this->client();

        $this->assertNull($this->compact($client, $this->history(5), 500, new LLMConversationSummary("earlier", 3))->summary);
        $this->compact($client, $this->history(5), 1001, new LLMConversationSummary("earlier", 3));

        $this->assertArrayNotHasKey("summary", $this->material($client));
    }

    #[Test]
    public function withoutAMeasureTheContextIsEstimated(): void
    {
        $client = $this->client();

        $this->assertNull($this->compact($client, $this->history(5), 0)->summary);
        $this->assertSame(12, $this->compact($client, $this->history(8), 0)->summary?->messageCount);
        $this->assertSame(1, $client->requests->count);
    }

    #[Test]
    public function turnsTooLightToBeWorthARequestWait(): void
    {
        $client = $this->client();

        $compaction = $this->compact($client, $this->history(4), 5000, new LLMConversationSummary("earlier", 2));

        $this->assertSame(2, $compaction->summary?->messageCount);
        $this->assertTrue($client->requests->isEmpty);
    }

    #[Test]
    public function theLatestTurnIsNeverSummarized(): void
    {
        $client = $this->client();
        $history = new ArrayClass([
            new LLMMessage(LLMMessageRole::user, "question"),
            new LLMMessage(LLMMessageRole::assistant, null, new ArrayClass([new LLMToolCall("a", "fetch", new Dictionary())])),
            new LLMMessage(LLMMessageRole::tool, str_repeat("x", 30_000), toolCallId: "a"),
            new LLMMessage(LLMMessageRole::user, "try again", isCorrection: true),
        ]);

        $this->assertNull($this->compact($client, $history, 9000)->summary);
        $this->assertTrue($client->requests->isEmpty);
    }

    #[Test]
    public function toolExchangesAreShortenedAndImagesCounted(): void
    {
        $client = $this->client();
        $history = new ArrayClass([
            new LLMMessage(LLMMessageRole::system, "rules"),
            new LLMMessage(LLMMessageRole::user, "question", images: new ArrayClass([new Dictionary(["mimeType" => "image/png", "data" => "secret-bytes"])])),
            new LLMMessage(LLMMessageRole::assistant, null, new ArrayClass([new LLMToolCall("a", "fetch", new Dictionary(["entity" => "Order"]))])),
            new LLMMessage(LLMMessageRole::tool, str_repeat("ñ", 4100), toolCallId: "a", isError: true),
            new LLMMessage(LLMMessageRole::user, "latest"),
        ]);

        $compaction = $this->compact($client, $history, 9000);

        $conversation = $this->material($client)["conversation"];
        $this->assertSame(4, $compaction->summary?->messageCount);
        $this->assertSame([["role" => "user", "content" => "question", "imageCount" => 1], ["role" => "assistant", "toolCalls" => [["id" => "a", "name" => "fetch", "arguments" => "{\"entity\":\"Order\"}"]]], ["role" => "tool", "content" => str_repeat("ñ", 4000) . " [100 more characters]", "toolCallId" => "a", "failed" => true]], $conversation);
    }

    #[Test]
    public function aProviderFailureKeepsThePreviousSummary(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass(), fn(int $request): never => throw new LLMProviderException("The LLM provider returned HTTP 503", true));
        $summary = new LLMConversationSummary("earlier", 2);

        $compaction = $this->compact($client, $this->history(6), 1001, $summary);

        $this->assertSame($summary, $compaction->summary);
        $this->assertSame(0, $compaction->inputTokens);
    }

    #[Test]
    #[DataProvider("unusableTurns")]
    public function anUnusableAnswerKeepsThePreviousSummaryAndItsTokens(LLMTurn $turn): void
    {
        $summary = new LLMConversationSummary("earlier", 2);

        $compaction = $this->compact(new ReviewScriptedClient(new ArrayClass([$turn])), $this->history(6), 1001, $summary);

        $this->assertSame($summary, $compaction->summary);
        $this->assertSame([40, 4], [$compaction->inputTokens, $compaction->outputTokens]);
    }

    /** @return array<string, array{LLMTurn}> */
    public static function unusableTurns(): array
    {
        return [
            "empty" => [new LLMTurn("  ", new ArrayClass(), 40, 4)],
            "cut short" => [new LLMTurn("half a summ", new ArrayClass(), 40, 4, stopReason: LLMTurnStopReason::outputLimit)],
            "refused" => [new LLMTurn("I cannot", new ArrayClass(), 40, 4, stopReason: LLMTurnStopReason::refusal)],
        ];
    }

    #[Test]
    #[DataProvider("invalidLimits")]
    public function limitsThatLeaveNothingToSummarizeAreRefused(int $maximumTokens, int $retainedTokens): void
    {
        $this->expectException(InternalInconsistencyException::class);

        new LLMConversationCompactor($this->client(), $maximumTokens, $retainedTokens);
    }

    /** @return array<string, array{int, int}> */
    public static function invalidLimits(): array
    {
        return ["no limit" => [0, 0], "negative retention" => [1000, -1], "retains everything" => [1000, 1000]];
    }

    /**
     * @param ReviewScriptedClient $client
     * @param ArrayClass<LLMMessage> $history
     * @param int $contextTokens
     * @param LLMConversationSummary|null $summary
     * @return LLMConversationCompaction
     */
    private function compact(ReviewScriptedClient $client, ArrayClass $history, int $contextTokens, ?LLMConversationSummary $summary = null): LLMConversationCompaction
    {
        return new LLMConversationCompactor($client, 1000, 350)->compact($history, $contextTokens, $summary);
    }

    private function client(): ReviewScriptedClient
    {
        return new ReviewScriptedClient(new ArrayClass([new LLMTurn(" the summary\n", new ArrayClass(), 40, 4, cacheCreationInputTokens: 30, cacheReadInputTokens: 5)]));
    }

    /**
     * Answered turns of about 100 tokens a message, and a last question of the same size.
     *
     * @param int $turns
     * @return ArrayClass<LLMMessage>
     */
    private function history(int $turns): ArrayClass
    {
        return new ArrayClass(range(1, $turns))->flatMap(fn(int $turn): ArrayClass => new ArrayClass($turn === $turns ? [new LLMMessage(LLMMessageRole::user, str_pad("question $turn", 300, "."))] : [
            new LLMMessage(LLMMessageRole::user, str_pad("question $turn", 300, ".")),
            new LLMMessage(LLMMessageRole::assistant, str_pad("answer $turn", 300, ".")),
        ]));
    }

    /**
     * @param ReviewScriptedClient $client
     * @return array<string, mixed>
     */
    private function material(ReviewScriptedClient $client): array
    {
        /** @var array<string, mixed> */
        return json_decode((string)$client->contents(0)->first, true, flags: JSON_THROW_ON_ERROR);
    }
}
