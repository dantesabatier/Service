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

        $compaction = $this->compact($client, $this->history(5), 900, $summary);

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

    /** @param ArrayClass<LLMMessage> $unmeasured */
    #[Test]
    #[DataProvider("unmeasuredMessages")]
    public function whatFollowsTheLastAnswerIsAddedToTheMeasure(ArrayClass $unmeasured): void
    {
        $client = $this->client();
        $history = new ArrayClass($this->history(6)->dropLast(1));

        $this->assertNull($this->compact($client, $history, 900)->summary);
        $this->assertNotNull($this->compact($client, $history->appendingContentsOf($unmeasured), 900)->summary);
        $this->assertSame(1, $client->requests->count);
    }

    /** @return array<string, array{ArrayClass<LLMMessage>}> */
    public static function unmeasuredMessages(): array
    {
        return [
            "a long question" => [new ArrayClass([new LLMMessage(LLMMessageRole::user, str_repeat("x", 303))])],
            "an image" => [new ArrayClass([new LLMMessage(LLMMessageRole::user, "look", images: new ArrayClass([new Dictionary(["mimeType" => "image/png", "data" => "bytes"])]))])],
            "the result of an approved call" => [new ArrayClass([new LLMMessage(LLMMessageRole::tool, str_repeat("x", 303), toolCallId: "a")])],
        ];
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
        $this->assertSame("The LLM provider returned HTTP 503", $compaction->failureReason);
        $this->assertSame(0, $compaction->deferredTokens);
    }

    #[Test]
    public function aDefinitiveProviderFailureWaits(): void
    {
        $client = new ReviewScriptedClient(new ArrayClass(), fn(int $request): never => throw new LLMProviderException("prompt is too long"));

        $compaction = $this->compact($client, $this->history(6), 1001);

        $this->assertSame("prompt is too long", $compaction->failureReason);
        $this->assertSame(1251, $compaction->deferredTokens);
    }

    #[Test]
    public function aFailedSummaryIsNotAttemptedAgainUntilTheContextGrows(): void
    {
        $client = $this->client();

        $waiting = $this->compact($client, $this->history(6), 1250, deferredTokens: 1351);

        $this->assertTrue($client->requests->isEmpty);
        $this->assertNull($waiting->failureReason);
        $this->assertSame(1351, $waiting->deferredTokens);

        $attempted = $this->compact($client, $this->history(6), 1251, deferredTokens: $waiting->deferredTokens);

        $this->assertNotNull($attempted->summary);
        $this->assertNull($attempted->failureReason);
        $this->assertSame(0, $attempted->deferredTokens);
    }

    #[Test]
    public function aQuestionEstimatedAboveItsRealSizeDoesNotCancelTheWait(): void
    {
        $history = new ArrayClass([new LLMMessage(LLMMessageRole::user, "first"), new LLMMessage(LLMMessageRole::assistant, str_repeat("x", 90_000)), new LLMMessage(LLMMessageRole::user, str_repeat("x", 60_000))]);

        $this->assertSame(0, $this->requestsAfterAFailure($history, 90_000, 104_300));
    }

    #[Test]
    public function aQuestionAsLargeAsTheWaitIsAttemptedAgainOnTheNextMessage(): void
    {
        $history = new ArrayClass([new LLMMessage(LLMMessageRole::user, "first"), new LLMMessage(LLMMessageRole::assistant, str_repeat("x", 90_000)), new LLMMessage(LLMMessageRole::user, str_repeat("x", 75_000))]);

        $this->assertSame(0, $this->requestsAfterAFailure($history, 90_000, 114_900));
        $this->assertSame(1, $this->requestsAfterAFailure($history, 90_000, 115_000));
    }

    #[Test]
    public function aWaitCountedFromAnEstimateIsLostWhenTheMeasureIsMuchLower(): void
    {
        $history = new ArrayClass([new LLMMessage(LLMMessageRole::user, "first"), new LLMMessage(LLMMessageRole::assistant, str_repeat("x", 270_000)), new LLMMessage(LLMMessageRole::user, str_repeat("x", 60_000))]);

        $this->assertSame(0, $this->requestsAfterAFailure($history, 0, 112_000));
        $this->assertSame(1, $this->requestsAfterAFailure($history, 0, 104_300));
    }

    #[Test]
    public function aQuestionHeavierThanTheWaitIsNotPaidForAgainOnRetry(): void
    {
        $history = new ArrayClass([new LLMMessage(LLMMessageRole::user, "first"), new LLMMessage(LLMMessageRole::assistant, str_repeat("x", 90_000)), new LLMMessage(LLMMessageRole::user, str_repeat("x", 90_000))]);
        $failing = new ReviewScriptedClient(new ArrayClass([new LLMTurn("  ", new ArrayClass(), 40, 4)]));

        $failed = new LLMConversationCompactor($failing, 100_000, 100)->compact($history, 90_000);
        $client = $this->client();
        $retried = new LLMConversationCompactor($client, 100_000, 100)->compact($history, 90_000, null, $failed->deferredTokens);

        $this->assertNotNull($failed->failureReason);
        $this->assertSame(120_001, $retried->deferredTokens);
        $this->assertTrue($client->requests->isEmpty);
    }

    #[Test]
    public function aWaitFromAHigherLimitIsIgnored(): void
    {
        $this->assertNotNull($this->compact($this->client(), $this->history(6), 1001, deferredTokens: 5000)->summary);
    }

    #[Test]
    #[DataProvider("unusableTurns")]
    public function anUnusableAnswerKeepsThePreviousSummaryAndItsTokens(LLMTurn $turn, string $failureReason): void
    {
        $summary = new LLMConversationSummary("earlier", 2);

        $compaction = $this->compact(new ReviewScriptedClient(new ArrayClass([$turn])), $this->history(6), 1001, $summary);

        $this->assertSame($summary, $compaction->summary);
        $this->assertSame([40, 4], [$compaction->inputTokens, $compaction->outputTokens]);
        $this->assertSame($failureReason, $compaction->failureReason);
        $this->assertSame(1251, $compaction->deferredTokens);
    }

    /** @return array<string, array{LLMTurn, string}> */
    public static function unusableTurns(): array
    {
        return [
            "empty" => [new LLMTurn("  ", new ArrayClass(), 40, 4), "The model answered an empty summary."],
            "cut short" => [new LLMTurn("half a summ", new ArrayClass(), 40, 4, stopReason: LLMTurnStopReason::outputLimit), "The model did not finish the summary: outputLimit."],
            "refused" => [new LLMTurn("I cannot", new ArrayClass(), 40, 4, stopReason: LLMTurnStopReason::refusal), "The model did not finish the summary: refusal."],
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
     * @param int $deferredTokens
     * @return LLMConversationCompaction
     */
    private function compact(ReviewScriptedClient $client, ArrayClass $history, int $contextTokens, ?LLMConversationSummary $summary = null, int $deferredTokens = 0): LLMConversationCompaction
    {
        return new LLMConversationCompactor($client, 1000, 350)->compact($history, $contextTokens, $summary, $deferredTokens);
    }

    /**
     * @param ArrayClass<LLMMessage> $history
     * @param int $contextTokens
     * @param int $nextContextTokens
     * @return int
     */
    private function requestsAfterAFailure(ArrayClass $history, int $contextTokens, int $nextContextTokens): int
    {
        $failed = new LLMConversationCompactor(new ReviewScriptedClient(new ArrayClass([new LLMTurn("  ", new ArrayClass(), 40, 4)])), 100_000, 100)->compact($history, $contextTokens);
        $this->assertNotNull($failed->failureReason);
        $client = $this->client();
        $next = $history->appendingContentsOf(new ArrayClass([new LLMMessage(LLMMessageRole::assistant, "answer"), new LLMMessage(LLMMessageRole::user, "next")]));
        new LLMConversationCompactor($client, 100_000, 100)->compact($next, $nextContextTokens, null, $failed->deferredTokens);
        return $client->requests->count;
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
