<?php

// PHPUnit intentionally owns the exception boundary for this test file.
/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Exception;
use JsonException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Error;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\UUID;
use Sabatier\Service\LLM\LLMClock;
use Sabatier\Service\LLM\LLMAgent;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMExecutionDeadline;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMToolProviderException;
use Sabatier\Service\LLM\MCPToolExecutor;
use Sabatier\Service\MCP\MCPClient;
use Sabatier\Service\MCP\MCPClientException;
use Sabatier\Service\MCP\MCPClientResponse;
use Sabatier\Service\MCP\MCPTransport;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use Sabatier\Service\MCP\StreamableHTTPMCPTransport;
use stdClass;
use const Sabatier\Service\MCP\JSONRPCErrorCodeHeaderMismatch;
use const Sabatier\Service\MCP\JSONRPCErrorCodeMethodNotFound;
use const Sabatier\Service\MCP\JSONRPCErrorCodeMissingRequiredClientCapability;
use const Sabatier\Service\MCP\JSONRPCErrorCodeUnsupportedProtocolVersion;
use const Sabatier\Service\MCPClientCapabilitiesMetaKey;
use const Sabatier\Service\MCPClientInfoMetaKey;
use const Sabatier\Service\MCPNameHeader;
use const Sabatier\Service\MCPProtocolVersionHeader;
use const Sabatier\Service\MCPProtocolVersionLatestStable;
use const Sabatier\Service\MCPProtocolVersionMetaKey;
use const Sabatier\Service\MCPProtocolVersionStateless;
use const Sabatier\Service\MCPSessionHeader;

final class MCPClientTest extends TestCase
{
    #[Test]
    public function catalogueInitializationNegotiatesAndReusesOneSession(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-1"])),
            new MCPClientResponse(202),
            $this->response(2, ["tools" => [["name" => "search", "description" => "Search records.", "title" => "Search", "inputSchema" => ["type" => "object", "properties" => ["query" => ["type" => "string"]]]]]]),
        ]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable, catalogTimeout: 12.0);

        $tools = $client->tools;
        $secondRead = $client->tools;

        $this->assertSame($tools, $secondRead);
        $this->assertSame("session-1", $client->sessionIdentifier);
        $this->assertSame("2025-11-25", $client->protocolVersion);
        $this->assertSame(1, $tools->count);
        $this->assertSame("search", $tools[0]->name);
        $this->assertSame("Search records.", $tools[0]->description);
        $this->assertSame("Search", $tools[0]->title);
        $this->assertNull($tools[0]->annotations);
        $this->assertIsArray($tools[0]->inputSchema["properties"]);
        $this->assertIsArray($tools[0]->inputSchema["properties"]["query"]);
        $this->assertSame("string", $tools[0]->inputSchema["properties"]["query"]["type"]);
        $this->assertSame(3, $transport->messages->count);
        $this->assertSame("initialize", $transport->messages[0]["method"]);
        $this->assertSame("notifications/initialized", $transport->messages[1]["method"]);
        $this->assertSame("tools/list", $transport->messages[2]["method"]);
        $this->assertNull($transport->headers[0][MCPSessionHeader]);
        $this->assertSame("session-1", $transport->headers[1][MCPSessionHeader]);
        $this->assertSame("2025-11-25", $transport->headers[2][MCPProtocolVersionHeader]);
        $this->assertSame([12.0, 12.0, 12.0], $transport->timeouts->array);
    }

    #[Test]
    public function toolCallReturnsJoinedTextAndTheRemoteErrorFlag(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-2"])),
            new MCPClientResponse(202),
            $this->response(2, ["content" => [["type" => "text", "text" => "first"], ["type" => "text", "text" => "second"]], "isError" => true]),
        ]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable);

        $result = $client->callTool("search", new Dictionary(["query" => "term"]), 2.5);

        $this->assertSame("first\nsecond", $result->text);
        $this->assertTrue($result->isError);
        $this->assertSame("tools/call", $transport->messages[2]["method"]);
        $this->assertSame("search", $transport->messages[2]["params"]["name"]);
        $this->assertSame("term", $transport->messages[2]["params"]["arguments"]["query"]);
        $this->assertSame(2.5, $transport->timeouts[2]);
    }

    #[Test]
    public function remoteExecutorCarriesTheStructuredContentBesideTheText(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-structured"])),
            new MCPClientResponse(202),
            $this->response(2, ["content" => [["type" => "text", "text" => "2 rows"]], "structuredContent" => ["rowCount" => 2]]),
        ]));
        $executor = new MCPToolExecutor(new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable));

        $result = $executor->execute(new LLMToolCall("call-structured", "search", new Dictionary()));

        $this->assertSame("2 rows", $result->text);
        $this->assertSame(["rowCount" => 2], $result->structuredContent);
    }

    #[Test]
    public function structuredContentThatIsNotAnObjectIsAProtocolFailure(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-list"])),
            new MCPClientResponse(202),
            $this->response(2, ["content" => [["type" => "text", "text" => "2 rows"]], "structuredContent" => ["first", "second"]]),
        ]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable);

        $this->expectException(MCPClientException::class);
        $this->expectExceptionMessageIsOrContains("structured content that is not an object");
        $client->callTool("search", new Dictionary());
    }

    #[Test]
    public function remoteExecutorPreservesCorrectableToolFailureForTheAgent(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-correctable"])),
            new MCPClientResponse(202),
            $this->response(2, ["content" => [["type" => "text", "text" => "query must not be empty"]], "isError" => true]),
        ]));
        $executor = new MCPToolExecutor(new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable));

        $result = $executor->execute(new LLMToolCall("call-correctable", "search", new Dictionary()));

        $this->assertSame("query must not be empty", $result->text);
        $this->assertTrue($result->isError);
    }

    #[Test]
    public function expiredSessionIsClearedAndReportedAsTransient(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "expired"])),
            new MCPClientResponse(202),
            new MCPClientResponse(404, body: "session expired"),
        ]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable);

        try {
            $client->callTool("search", new Dictionary());
            $this->fail("The expired session must fail the call.");
        } catch (MCPClientException $exception) {
            $this->assertTrue($exception->isTransient);
            $this->assertStringContainsString("HTTP 404", $exception->getMessage());
        }
        $this->assertNull($client->sessionIdentifier);
        $this->assertNull($client->protocolVersion);
    }

    #[Test]
    public function contentTheModelCannotReadIsReplacedByAMarker(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-3"])),
            new MCPClientResponse(202),
            $this->response(2, ["content" => [
                ["type" => "text", "text" => "chart rendered"],
                ["type" => "image", "data" => "...", "mimeType" => "image/png"],
                ["type" => "audio", "data" => "..."],
                ["type" => "resource_link", "uri" => "file:///report.pdf", "name" => "report.pdf"],
                ["type" => "resource_link", "uri" => "file:///unnamed"],
                ["type" => "resource", "resource" => ["uri" => "file:///notes.txt", "text" => "embedded notes"]],
                ["type" => "resource", "resource" => ["uri" => "file:///photo.jpg", "blob" => "...", "mimeType" => "image/jpeg"]],
                ["type" => "hologram"],
            ]]),
        ]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable);

        $result = $client->callTool("render", new Dictionary());

        $this->assertSame([
            "chart rendered",
            "[image content (image/png) omitted]",
            "[audio content omitted]",
            "[Resource link: report.pdf — file:///report.pdf]",
            "[Resource link: file:///unnamed]",
            "embedded notes",
            "[resource file:///photo.jpg (image/jpeg) omitted]",
            "[hologram content omitted]",
        ], $result->content->map(fn(ContentItem $item): string => $item->text)->array);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function malformedContentProvider(): iterable
    {
        yield "an item that is not an object" => ["text", "malformed tool content"];
        yield "an item without a type" => [["text" => "orphan"], "malformed tool content"];
        yield "text without its text" => [["type" => "text"], "malformed text content"];
        yield "a link without a uri" => [["type" => "resource_link", "name" => "report.pdf"], "malformed resource_link content"];
        yield "a resource without a uri" => [["type" => "resource", "resource" => ["text" => "notes"]], "malformed resource content"];
    }

    #[Test]
    #[DataProvider("malformedContentProvider")]
    public function malformedRemoteContentIsAProtocolFailure(mixed $item, string $expected): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-3"])),
            new MCPClientResponse(202),
            $this->response(2, ["content" => [$item]]),
        ]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable);

        $this->expectException(MCPClientException::class);
        $this->expectExceptionMessageIsOrContains($expected);
        $client->callTool("render", new Dictionary());
    }

    #[Test]
    public function anEventStreamAnswerIsTheMessageCarryingTheRequestIdentifier(): void
    {
        $answer = json_encode(["jsonrpc" => "2.0", "id" => 2, "result" => ["content" => [["type" => "text", "text" => "streamed"]]]], JSON_THROW_ON_ERROR);
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-sse"])),
            new MCPClientResponse(202),
            $this->eventStream(": keep-alive\r\n\r\nevent: message\r\ndata: {\"jsonrpc\": \"2.0\", \"method\": \"notifications/progress\", \"params\": {}}\r\n\r\nid: 7\r\ndata: {\"jsonrpc\": \"2.0\", \"id\": 2, \"method\": \"ping\"}\r\n\r\ndata: $answer\r\n\r\n"),
        ]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable);

        $result = $client->callTool("search", new Dictionary());

        $this->assertSame("streamed", $result->text);
    }

    #[Test]
    public function anEventSpreadOverSeveralDataLinesIsJoinedBeforeDecoding(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->eventStream("data: {\"jsonrpc\": \"2.0\",\ndata:\"id\": 1,\ndata: \"result\": {\"protocolVersion\": \"2025-11-25\"}}\n\n"),
            new MCPClientResponse(202),
            $this->eventStream("data: {\"jsonrpc\": \"2.0\", \"id\": 2,\rdata: \"result\": {\"content\": [{\"type\": \"text\", \"text\": \"joined\"}]}}\r\r"),
        ]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable);

        $this->assertSame("joined", $client->callTool("search", new Dictionary())->text);
        $this->assertSame("2025-11-25", $client->protocolVersion);
    }

    #[Test]
    public function aStreamThatEndsWithoutTheAnswerIsWorthRetrying(): void
    {
        $exception = $this->failureFor($this->eventStream("data: {\"jsonrpc\": \"2.0\", \"method\": \"notifications/message\"}\n\ndata: {\"jsonrpc\": \"2.0\", \"id\": 1, \"result\": {}}"));
        $this->assertStringContainsString("ended the event stream without answering", $exception->getMessage());
        $this->assertTrue($exception->isTransient);
    }

    #[Test]
    public function theMediaTypeIgnoresItsParametersAndTheHeaderCase(): void
    {
        $response = new MCPClientResponse(200, new Dictionary(["content-type" => "text/event-stream; charset=utf-8"]));
        $this->assertSame("text/event-stream", $response->mimeType);
        $this->assertNull(new MCPClientResponse(200)->mimeType);
    }

    #[Test]
    public function aServerThatIssuesNoSessionIsUsedWithoutOne(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"]),
            new MCPClientResponse(202),
            $this->response(2, ["content" => [["type" => "text", "text" => "stateless"]]]),
            new MCPClientResponse(404, body: "no such tool endpoint"),
        ]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable);

        $this->assertSame("stateless", $client->callTool("search", new Dictionary())->text);
        $this->assertNull($client->sessionIdentifier);
        $this->assertSame(3, $transport->messages->count);
        $this->assertNull($transport->headers[2][MCPSessionHeader]);
        $this->assertSame("2025-11-25", $transport->headers[2][MCPProtocolVersionHeader]);
        try {
            $client->callTool("search", new Dictionary());
            $this->fail("A 404 must fail the call.");
        } catch (MCPClientException $exception) {
            $this->assertFalse($exception->isTransient);
        }
        $this->assertSame("2025-11-25", $client->protocolVersion);
    }

    #[Test]
    public function aPaginatedCatalogueIsFollowedToItsLastPage(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-pages"])),
            new MCPClientResponse(202),
            $this->response(2, ["tools" => [["name" => "search", "inputSchema" => ["type" => "object"]]], "nextCursor" => "page-2"]),
            $this->response(3, ["tools" => [["name" => "render", "inputSchema" => ["type" => "object"]]], "nextCursor" => ""]),
        ]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable);

        $tools = $client->tools;

        $this->assertSame(["search", "render"], $tools->map(fn(ToolDescriptor $tool): string => $tool->name)->array);
        $this->assertNull($transport->messages[2]["params"]);
        $this->assertSame("page-2", $transport->messages[3]["params"]["cursor"]);
    }

    #[Test]
    public function aToolListedTwiceAcrossPagesIsAProtocolFailure(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-duplicate"])),
            new MCPClientResponse(202),
            $this->response(2, ["tools" => [["name" => "search", "inputSchema" => ["type" => "object"]], ["name" => "render", "inputSchema" => ["type" => "object"]]], "nextCursor" => "page-2"]),
            $this->response(3, ["tools" => [["name" => "search", "inputSchema" => ["type" => "object"]]]]),
        ]));

        $this->expectException(MCPClientException::class);
        $this->expectExceptionMessageIsOrContains("listed the tool search more than once");
        new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable)->tools;
    }

    #[Test]
    public function aRepeatedCatalogueCursorIsAProtocolFailure(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-loop"])),
            new MCPClientResponse(202),
            $this->response(2, ["tools" => [], "nextCursor" => "again"]),
            $this->response(3, ["tools" => [], "nextCursor" => "again"]),
        ]));

        $this->expectException(MCPClientException::class);
        $this->expectExceptionMessageIsOrContains("repeated a catalogue cursor");
        new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable)->tools;
    }

    #[Test]
    public function aCatalogueBeyondThePageLimitIsAProtocolFailure(): void
    {
        $pages = new ArrayClass(range(2, 52))->map(fn(int $identifier): MCPClientResponse => $this->response($identifier, ["tools" => [], "nextCursor" => "page-$identifier"]));
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-endless"])),
            new MCPClientResponse(202),
        ])->appendingContentsOf($pages));

        try {
            new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable)->tools;
            $this->fail("An endless catalogue must fail.");
        } catch (MCPClientException $exception) {
            $this->assertStringContainsString("beyond 50 pages", $exception->getMessage());
        }
        $this->assertSame(52, $transport->messages->count);
    }

    #[Test]
    public function catalogueTimeoutMustBePositive(): void
    {
        $this->expectException(InternalInconsistencyException::class);
        new MCPClient(new RecordingMCPTransport(new ArrayClass()), catalogTimeout: 0.0);
    }

    #[Test]
    public function remoteExecutorIsConservativeUntilTrustedClassifiersOptIn(): void
    {
        $annotations = ["title" => "Search", "readOnlyHint" => true, "destructiveHint" => false, "idempotentHint" => true, "openWorldHint" => false];
        $client = $this->catalogueClient($annotations);
        $call = new LLMToolCall("call-1", "search", new Dictionary(["query" => "term"]));
        $conservative = new MCPToolExecutor($client);

        $this->assertTrue($conservative->contains($call));
        $descriptor = $conservative->tools->first;
        $this->assertNotNull($descriptor);
        $this->assertSame($annotations, $descriptor->annotations);
        $this->assertFalse($conservative->isReadOnly($call));
        $this->assertFalse($conservative->isCacheable($call));

        $trusted = new MCPToolExecutor($client, fn(LLMToolCall $candidate): bool => $candidate->name === "search", fn(LLMToolCall $candidate): bool => $candidate->arguments["query"] === "term");

        $this->assertTrue($trusted->isReadOnly($call));
        $this->assertTrue($trusted->isCacheable($call));
    }

    #[Test]
    public function remoteReadOnlyHintDoesNotBypassAgentWriteApproval(): void
    {
        $executor = new MCPToolExecutor($this->catalogueClient(["readOnlyHint" => true, "idempotentHint" => true]));
        $call = new LLMToolCall("remote-call", "search", new Dictionary());
        $model = $this->createMock(LLMClient::class);
        $model->expects($this->once())->method("complete")->willReturn(new LLMTurn(null, new ArrayClass([$call])));

        $run = new LLMAgent($model, $executor, canSpawnSubagents: false)->run(new ArrayClass([new LLMMessage(LLMMessageRole::user, "Search records.")]));

        $this->assertSame(LLMRunStopReason::writeApprovalRequired, $run->stopReason);
    }

    #[Test]
    public function remoteEmptyAndPartialAnnotationsAreNotFilledWithDefaults(): void
    {
        foreach ([[], ["openWorldHint" => false], ["title" => "Legacy title"]] as $annotations) {
            $descriptor = $this->catalogueClient($annotations)->tools->first;
            $this->assertNotNull($descriptor);
            $this->assertSame($annotations, $descriptor->annotations);
        }
    }

    /**
     * @param mixed $annotations
     * @throws JsonException
     * @throws MCPClientException
     */
    #[Test]
    #[DataProvider("invalidAnnotations")]
    public function malformedAnnotationValuesAreProtocolFailures(mixed $annotations): void
    {
        $this->expectException(MCPClientException::class);
        $this->expectExceptionMessageIsOrContains("annotation");

        $this->catalogueClient($annotations)->tools;
    }

    /** @return array<string, array{mixed}> */
    public static function invalidAnnotations(): array
    {
        return [
            "scalar" => [true],
            "list" => [[true]],
            "readOnly string" => [["readOnlyHint" => "false"]],
            "destructive number" => [["destructiveHint" => 0]],
            "idempotent null" => [["idempotentHint" => null]],
            "openWorld string" => [["openWorldHint" => "true"]],
            "title boolean" => [["title" => false]],
        ];
    }

    #[Test]
    public function remoteExecutorPassesTheRemainingDeadlineToTheToolCall(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-6"])),
            new MCPClientResponse(202),
            $this->response(2, ["content" => [["type" => "text", "text" => "remote result"]]]),
        ]));
        $clock = new MutableMCPClock();
        $deadline = new LLMExecutionDeadline($clock, 5.0);
        $executor = new MCPToolExecutor(new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable));

        $result = $executor->execute(new LLMToolCall("call-2", "search", new Dictionary()), $deadline);

        $this->assertSame("remote result", $result->text);
        $this->assertFalse($result->isError);
        $this->assertSame(5.0, $transport->timeouts[2]);
    }

    #[Test]
    public function remoteExecutorReturnsAResultReceivedAfterTheDeadline(): void
    {
        $clock = new MutableMCPClock();
        $transport = new LateMCPTransport(new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-7"])),
            new MCPClientResponse(202),
            $this->response(2, ["content" => [["type" => "text", "text" => "late result"]]]),
        ])), $clock);
        $executor = new MCPToolExecutor(new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable));

        $result = $executor->execute(new LLMToolCall("call-late", "search", new Dictionary()), new LLMExecutionDeadline($clock, 5.0));

        $this->assertSame("late result", $result->text);
    }

    #[Test]
    public function remoteExecutorNormalizesTransportFailureForTheAgentLoop(): void
    {
        $transportError = new Error("MCPTransportTestDomain", 1);
        $clientFailure = new MCPClientException("tool service unavailable", true, transportError: $transportError);
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-7"])),
            new MCPClientResponse(202),
            $clientFailure,
        ]));
        $executor = new MCPToolExecutor(new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable));

        try {
            $executor->execute(new LLMToolCall("call-3", "search", new Dictionary()));
            $this->fail("The executor must normalize the client failure.");
        } catch (LLMToolProviderException $exception) {
            $this->assertSame(HTTPStatusCode::internalServerError, $exception->getCode());
            $this->assertSame("tool service unavailable", $exception->error->localizedFailureReason);
            $this->assertSame($clientFailure, $exception->providerError);
            $this->assertSame($transportError, $clientFailure->transportError);
            $this->assertTrue($exception->isTransient);
            $this->assertStringContainsString("tool service unavailable", $exception->getMessage());
        }
    }

    #[Test]
    public function httpTransportNormalizesMessageEncodingFailure(): void
    {
        $message = new Dictionary();
        $message["self"] = $message;
        $transport = new StreamableHTTPMCPTransport(new URL("https://example.test/mcp"));

        try {
            $transport->send($message, new Dictionary());
            $this->fail("The transport must normalize JSON encoding failures.");
        } catch (MCPClientException $exception) {
            $this->assertFalse($exception->isTransient);
            $this->assertStringContainsString("could not be encoded", $exception->getMessage());
        }
    }

    /** @return iterable<string, array{float}> */
    public static function nonPositiveTimeoutProvider(): iterable
    {
        yield "zero" => [0.0];
        yield "negative" => [-1.0];
    }

    #[Test]
    #[DataProvider("nonPositiveTimeoutProvider")]
    public function theHttpTransportRefusesATimeoutThatCannotElapse(float $timeout): void
    {
        $this->expectException(InternalInconsistencyException::class);
        new StreamableHTTPMCPTransport(new URL("https://example.test/mcp"), timeoutInterval: $timeout);
    }

    #[Test]
    public function theHttpTransportKeepsItsOwnCopyOfTheHeadersItWasGiven(): void
    {
        $headers = new Dictionary(["Authorization" => "Bearer one"]);
        $transport = new StreamableHTTPMCPTransport(new URL("https://example.test/mcp"), $headers);
        $headers["Authorization"] = "Bearer two";
        /** @var Dictionary<string> $retained */
        $retained = new ReflectionProperty(StreamableHTTPMCPTransport::class, "additionalHeaders")->getValue($transport);
        $this->assertSame("Bearer one", $retained["Authorization"]);
    }

    /**
     * @param mixed $annotations
     * @return MCPClient
     * @throws JsonException
     */
    private function catalogueClient(mixed $annotations): MCPClient
    {
        return new MCPClient(new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "annotations-session"])),
            new MCPClientResponse(202),
            $this->response(2, ["tools" => [["name" => "search", "inputSchema" => ["type" => "object"], "annotations" => $annotations === [] ? new stdClass() : $annotations]]]),
        ])), requestedProtocolVersion: MCPProtocolVersionLatestStable);
    }

    #[Test]
    public function anEmptyBodyIsRefusedAndWorthRetrying(): void
    {
        $exception = $this->failureFor(new MCPClientResponse(200, new Dictionary(), "   "));
        $this->assertStringContainsString("empty JSON-RPC response", $exception->getMessage());
        $this->assertTrue($exception->isTransient);
    }

    #[Test]
    public function malformedJSONIsRefusedAndWorthRetrying(): void
    {
        $exception = $this->failureFor(new MCPClientResponse(200, new Dictionary(), "{not json"));
        $this->assertStringContainsString("malformed JSON", $exception->getMessage());
        $this->assertTrue($exception->isTransient);
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformedEnvelopeProvider(): iterable
    {
        yield "a JSON array instead of an object" => ["[1, 2]", "not an object"];
        yield "a JSON scalar" => ["17", "not an object"];
        yield "a foreign protocol version" => ["{\"jsonrpc\": \"1.0\", \"id\": 1, \"result\": {}}", "mismatched"];
        yield "an answer to another request" => ["{\"jsonrpc\": \"2.0\", \"id\": 99, \"result\": {}}", "mismatched"];
        yield "no identifier at all" => ["{\"jsonrpc\": \"2.0\", \"result\": {}}", "mismatched"];
        yield "a result that is not an object" => ["{\"jsonrpc\": \"2.0\", \"id\": 1, \"result\": [1, 2]}", "without an object result"];
        yield "no result and no error" => ["{\"jsonrpc\": \"2.0\", \"id\": 1}", "without an object result"];
        yield "an error that is not an object" => ["{\"jsonrpc\": \"2.0\", \"id\": 1, \"error\": [1]}", "invalid JSON-RPC error object"];
    }

    #[Test]
    #[DataProvider("malformedEnvelopeProvider")]
    public function aMalformedEnvelopeIsRefusedWithoutRetrying(string $body, string $expected): void
    {
        $exception = $this->failureFor(new MCPClientResponse(200, new Dictionary(), $body));
        $this->assertStringContainsString($expected, $exception->getMessage());
        $this->assertFalse($exception->isTransient);
    }

    #[Test]
    public function aRemoteErrorIsReportedWithItsOwnMessage(): void
    {
        $exception = $this->failureFor(new MCPClientResponse(200, new Dictionary(), "{\"jsonrpc\": \"2.0\", \"id\": 1, \"error\": {\"code\": -32601, \"message\": \"Method not found\"}}"));
        $this->assertSame("Method not found", $exception->getMessage());
        $this->assertFalse($exception->isTransient);
    }

    #[Test]
    public function aRemoteErrorWithoutAMessageStillReadsAsOne(): void
    {
        $exception = $this->failureFor(new MCPClientResponse(200, new Dictionary(), "{\"jsonrpc\": \"2.0\", \"id\": 1, \"error\": {\"code\": -32601}}"));
        $this->assertStringContainsString("returned a JSON-RPC error", $exception->getMessage());
    }

    #[Test]
    public function aStatelessServerIsDiscoveredAndEveryRequestStatesItsVersion(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["resultType" => "complete", "supportedVersions" => [MCPProtocolVersionStateless]]),
            $this->response(2, ["resultType" => "complete", "tools" => [["name" => "search", "inputSchema" => ["type" => "object"]]]]),
            $this->response(3, ["resultType" => "complete", "content" => [["type" => "text", "text" => "found"]]]),
        ]));
        $client = new MCPClient($transport);

        $this->assertSame("search", $client->tools[0]->name);
        $this->assertSame("found", $client->callTool("search", new Dictionary())->text);

        $this->assertTrue($client->isStateless);
        $this->assertSame(3, $transport->messages->count);
        $this->assertSame("server/discover", $transport->messages[0]["method"]);
        $this->assertSame("tools/list", $transport->messages[1]["method"]);
        /** @var Dictionary<mixed> $meta */
        $meta = $transport->messages[1]["params"]["_meta"];
        $this->assertSame(MCPProtocolVersionStateless, $meta[MCPProtocolVersionMetaKey]);
        $this->assertSame("{}", json_encode($meta[MCPClientCapabilitiesMetaKey], JSON_THROW_ON_ERROR));
        $this->assertSame("Sabatier Service", $meta[MCPClientInfoMetaKey]["name"]);
        $this->assertSame(["MCP-Protocol-Version" => MCPProtocolVersionStateless, "Mcp-Method" => "server/discover"], $transport->headers[0]->array);
        $this->assertSame(["MCP-Protocol-Version" => MCPProtocolVersionStateless, "Mcp-Method" => "tools/call", "Mcp-Name" => "search"], $transport->headers[2]->array);
        $this->assertSame("search", $transport->messages[2]["params"]["name"]);
    }

    #[Test]
    public function aStatelessToolNameThatIsNotPlainASCIIIsSentEncoded(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([$this->discovered(), $this->catalogue(2, ["name" => "café", "inputSchema" => ["type" => "object"]]), $this->response(3, ["content" => [["type" => "text", "text" => "ok"]]])]));

        new MCPClient($transport)->callTool("café", new Dictionary());

        $this->assertSame("=?base64?Y2Fmw6k=?=", $transport->headers[2][MCPNameHeader]);
    }

    #[Test]
    public function aToolWhoseParameterHeaderIsInvalidIsLeftOutOfTheCatalogue(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->discovered(),
            $this->catalogue(2, ["name" => "search", "inputSchema" => ["type" => "object", "properties" => ["region" => ["type" => "string", "x-mcp-header" => "Region"]]]], ["name" => "weigh", "inputSchema" => ["type" => "object", "properties" => ["mass" => ["type" => "number", "x-mcp-header" => "Mass"]]]]),
        ]));
        $client = new MCPClient($transport);

        $log = $this->captureErrorLog(fn(): ArrayClass => $client->tools);

        $this->assertSame(["search"], $client->tools->map(fn(ToolDescriptor $tool): string => $tool->name)->array);
        $this->assertStringContainsString("The MCP tool weigh was excluded from the catalogue: the x-mcp-header of mass annotates a property that is not an integer, string or boolean.", $log);
    }

    #[Test]
    public function aHandshakeServerKeepsAToolWhoseParameterHeaderIsInvalid(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => MCPProtocolVersionLatestStable]),
            new MCPClientResponse(202),
            $this->catalogue(2, ["name" => "weigh", "inputSchema" => ["type" => "object", "properties" => ["mass" => ["type" => "number", "x-mcp-header" => "Mass"]]]]),
        ]));

        $this->assertSame("weigh", new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionLatestStable)->tools[0]->name);
    }

    #[Test]
    public function theArgumentsAToolAnnotatesAreMirroredIntoParameterHeaders(): void
    {
        $schema = ["type" => "object", "properties" => [
            "region" => ["type" => "string", "x-mcp-header" => "Region"],
            "filter" => ["type" => "object", "properties" => ["priority" => ["type" => "integer", "x-mcp-header" => "Priority"]]],
            "dryRun" => ["type" => "boolean", "x-mcp-header" => "Dry-Run"],
            "note" => ["type" => "string", "x-mcp-header" => "Note"],
        ]];
        $transport = new RecordingMCPTransport(new ArrayClass([$this->discovered(), $this->catalogue(2, ["name" => "search", "inputSchema" => $schema]), $this->response(3, ["content" => [["type" => "text", "text" => "found"]]])]));

        new MCPClient($transport)->callTool("search", Dictionary::dictionaryWithArray(["region" => "us-west", "filter" => ["priority" => 3], "dryRun" => false], false));

        $this->assertSame(["MCP-Protocol-Version" => MCPProtocolVersionStateless, "Mcp-Method" => "tools/call", "Mcp-Name" => "search", "Mcp-Param-Region" => "us-west", "Mcp-Param-Priority" => "3", "Mcp-Param-Dry-Run" => "false"], $transport->headers[2]->array);
        $this->assertSame(["MCP-Protocol-Version" => MCPProtocolVersionStateless, "Mcp-Method" => "tools/list"], $transport->headers[1]->array);
    }

    #[Test]
    public function aCallRefusedForItsHeadersIsRetriedOnceWithAFreshCatalogue(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->discovered(),
            $this->catalogue(2, ["name" => "search", "inputSchema" => ["type" => "object"]]),
            self::errorResponse(400, JSONRPCErrorCodeHeaderMismatch, "Header mismatch: Mcp-Param-Region is missing.", identifier: 3),
            $this->catalogue(4, ["name" => "search", "inputSchema" => ["type" => "object", "properties" => ["region" => ["type" => "string", "x-mcp-header" => "Region"]]]]),
            $this->response(5, ["content" => [["type" => "text", "text" => "found"]]]),
        ]));

        $result = new MCPClient($transport)->callTool("search", new Dictionary(["region" => "us-west"]));

        $this->assertSame("found", $result->text);
        $this->assertSame(["server/discover", "tools/list", "tools/call", "tools/list", "tools/call"], $transport->messages->map(fn(Dictionary $message): string => (string)$message["method"])->array);
        $this->assertNull($transport->headers[2]["Mcp-Param-Region"]);
        $this->assertSame("us-west", $transport->headers[4]["Mcp-Param-Region"]);
    }

    #[Test]
    public function aCallRefusedForItsHeadersTwiceFails(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->discovered(),
            $this->catalogue(2, ["name" => "search", "inputSchema" => ["type" => "object"]]),
            self::errorResponse(400, JSONRPCErrorCodeHeaderMismatch, "Header mismatch.", identifier: 3),
            $this->catalogue(4, ["name" => "search", "inputSchema" => ["type" => "object"]]),
            self::errorResponse(400, JSONRPCErrorCodeHeaderMismatch, "Header mismatch.", identifier: 5),
        ]));

        try {
            new MCPClient($transport)->callTool("search", new Dictionary());
            $this->fail("A second header mismatch must fail the call.");
        } catch (MCPClientException $exception) {
            $this->assertStringContainsString("Header mismatch.", $exception->getMessage());
            $this->assertFalse($exception->isTransient);
        }
        $this->assertSame(5, $transport->messages->count);
    }

    #[Test]
    public function aResultThatAsksForClientInputIsAProtocolFailure(): void
    {
        $exception = $this->statelessFailureFor(["resultType" => "input_required", "inputRequests" => []]);

        $this->assertStringContainsString("asked for client input", $exception->getMessage());
        $this->assertFalse($exception->isTransient);
    }

    #[Test]
    public function anUnknownResultTypeIsAProtocolFailure(): void
    {
        $this->assertSame("The MCP server returned the unknown result type partial.", $this->statelessFailureFor(["resultType" => "partial", "content" => []])->getMessage());
    }

    /** @return iterable<string, array{MCPClientResponse}> */
    public static function handshakeServerRefusalProvider(): iterable
    {
        yield "a 400 without a JSON-RPC body" => [new MCPClientResponse(400, body: "This request must carry the session identifier issued during initialization.")];
        yield "a 404" => [new MCPClientResponse(404)];
        yield "a 200 that does not know the method" => [self::errorResponse(200, JSONRPCErrorCodeMethodNotFound, "Method not found: server/discover")];
        yield "an unsupported version with no stateless one in common" => [self::errorResponse(400, JSONRPCErrorCodeUnsupportedProtocolVersion, "Unsupported protocol version", ["supported" => ["2099-01-01"], "requested" => MCPProtocolVersionStateless])];
    }

    #[Test]
    #[DataProvider("handshakeServerRefusalProvider")]
    public function aServerThatRefusesTheProbeIsReachedThroughTheHandshake(MCPClientResponse $refusal): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $refusal,
            $this->response(2, ["protocolVersion" => "2025-11-25"], new Dictionary([MCPSessionHeader => "session-1"])),
            new MCPClientResponse(202),
            $this->response(3, ["content" => [["type" => "text", "text" => "found"]]]),
            $this->response(4, ["content" => [["type" => "text", "text" => "again"]]]),
        ]));
        $client = new MCPClient($transport);

        $this->assertSame("found", $client->callTool("search", new Dictionary())->text);
        $this->assertSame("again", $client->callTool("search", new Dictionary())->text);

        $this->assertFalse($client->isStateless);
        $this->assertSame(5, $transport->messages->count);
        $this->assertSame("initialize", $transport->messages[1]["method"]);
        $this->assertSame(MCPProtocolVersionLatestStable, $transport->messages[1]["params"]["protocolVersion"]);
        $this->assertNull($transport->messages[3]["params"]["_meta"]);
        $this->assertSame(["Mcp-Session-Id" => "session-1", "MCP-Protocol-Version" => "2025-11-25"], $transport->headers[4]->array);
    }

    #[Test]
    public function aStatelessServerThatRefusesTheRequestFailsInsteadOfFallingBack(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([self::errorResponse(400, JSONRPCErrorCodeMissingRequiredClientCapability, "Missing required client capability: sampling")]));

        try {
            new MCPClient($transport)->tools;
            $this->fail("A modern refusal must fail the call.");
        } catch (MCPClientException $exception) {
            $this->assertSame("Missing required client capability: sampling", $exception->getMessage());
            $this->assertFalse($exception->isTransient);
        }
        $this->assertSame(1, $transport->messages->count);
    }

    #[Test]
    public function aProbeThatFailsInTransitIsRepeatedByTheNextCall(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            new MCPClientException("The MCP server could not be reached.", true),
            $this->response(2, ["resultType" => "complete", "supportedVersions" => [MCPProtocolVersionStateless]]),
            $this->catalogue(3, ["name" => "search", "inputSchema" => ["type" => "object"]]),
            $this->response(4, ["content" => [["type" => "text", "text" => "found"]]]),
        ]));
        $client = new MCPClient($transport);

        try {
            $client->callTool("search", new Dictionary());
            $this->fail("A failed probe must fail the call.");
        } catch (MCPClientException $exception) {
            $this->assertTrue($exception->isTransient);
        }
        $this->assertFalse($client->isStateless);
        $this->assertNull($client->protocolVersion);

        $this->assertSame("found", $client->callTool("search", new Dictionary())->text);
        $this->assertSame("server/discover", $transport->messages[1]["method"]);
        $this->assertTrue($client->isStateless);
    }

    #[Test]
    public function aHandshakeVersionIsRequestedWithoutProbing(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["protocolVersion" => "2025-06-18"]),
            new MCPClientResponse(202),
            $this->response(2, ["content" => [["type" => "text", "text" => "found"]]]),
        ]));

        new MCPClient($transport, requestedProtocolVersion: "2025-06-18")->callTool("search", new Dictionary());

        $this->assertSame("initialize", $transport->messages[0]["method"]);
        $this->assertSame("2025-06-18", $transport->messages[0]["params"]["protocolVersion"]);
    }

    /**
     * @param array<string, mixed> $result
     * @return MCPClientException
     */
    private function statelessFailureFor(array $result): MCPClientException
    {
        $client = new MCPClient(new RecordingMCPTransport(new ArrayClass([$this->discovered(), $this->catalogue(2, ["name" => "search", "inputSchema" => ["type" => "object"]]), $this->response(3, $result)])));
        try {
            $client->callTool("search", new Dictionary());
        } catch (MCPClientException $exception) {
            return $exception;
        }
        $this->fail("The client must refuse this result.");
    }

    /**
     * @param int $identifier
     * @param array<string, mixed> ...$tools
     * @return MCPClientResponse
     */
    private function catalogue(int $identifier, array ...$tools): MCPClientResponse
    {
        return $this->response($identifier, ["tools" => $tools]);
    }

    /**
     * @param callable $body
     * @return string
     * @throws Exception
     */
    private function captureErrorLog(callable $body): string
    {
        $destination = ini_get("error_log");
        $url = FileManager::default()->temporaryDirectory->appendingPathComponent(new UUID()->uuidString);
        ini_set("error_log", $url->path);
        try {
            $body();
        } finally {
            ini_set("error_log", $destination === false ? "" : $destination);
        }
        $contents = (string)FileManager::default()->contents($url->path);
        FileManager::default()->removeItem($url);
        return $contents;
    }

    private function discovered(): MCPClientResponse
    {
        return $this->response(1, ["resultType" => "complete", "supportedVersions" => [MCPProtocolVersionStateless]]);
    }

    /**
     * @param int $statusCode
     * @param int $code
     * @param string $message
     * @param array<string, mixed> $data
     * @param int $identifier
     * @return MCPClientResponse
     */
    private static function errorResponse(int $statusCode, int $code, string $message, array $data = [], int $identifier = 1): MCPClientResponse
    {
        $error = $data === [] ? ["code" => $code, "message" => $message] : ["code" => $code, "message" => $message, "data" => $data];
        return new MCPClientResponse($statusCode, body: json_encode(["jsonrpc" => "2.0", "id" => $identifier, "error" => $error], JSON_THROW_ON_ERROR));
    }

    private function failureFor(MCPClientResponse $response): MCPClientException
    {
        $client = new MCPClient(new RecordingMCPTransport(new ArrayClass([$response])), requestedProtocolVersion: MCPProtocolVersionLatestStable);
        try {
            $client->tools;
        } catch (MCPClientException $exception) {
            return $exception;
        }
        $this->fail("The client must refuse this response.");
    }

    /**
     * @param int $identifier
     * @param array<string, mixed> $result
     * @param Dictionary<mixed> $headers
     * @return MCPClientResponse
     * @throws JsonException
     */
    private function response(int $identifier, array $result, Dictionary $headers = new Dictionary()): MCPClientResponse
    {
        return new MCPClientResponse(200, $headers, json_encode(["jsonrpc" => "2.0", "id" => $identifier, "result" => $result], JSON_THROW_ON_ERROR));
    }

    private function eventStream(string $body): MCPClientResponse
    {
        return new MCPClientResponse(200, new Dictionary(["Content-Type" => "text/event-stream"]), $body);
    }
}

final class MutableMCPClock implements LLMClock
{
    public float $time = 0.0;

    #[Override]
    public float $timestamp {
        get => $this->time;
    }
    #[Override]
    public float $monotonicTime {
        get => $this->time;
    }
}

final readonly class LateMCPTransport implements MCPTransport
{
    /**
     * @param MCPTransport $transport The transport that answers.
     * @param MutableMCPClock $clock The clock each `tools/call` advances past the deadline.
     */
    public function __construct(private MCPTransport $transport, private MutableMCPClock $clock)
    {
    }

    #[Override]
    public function send(Dictionary $message, Dictionary $headers, ?float $timeout = null): MCPClientResponse
    {
        if ($message["method"] === "tools/call") {
            $this->clock->time = 10.0;
        }
        return $this->transport->send($message, $headers, $timeout);
    }
}

final readonly class RecordingMCPTransport implements MCPTransport
{
    /** @var ArrayClass<Dictionary<mixed>> */
    public ArrayClass $messages;
    /** @var ArrayClass<Dictionary<string>> */
    public ArrayClass $headers;
    /** @var ArrayClass<float|null> */
    public ArrayClass $timeouts;

    /** @param ArrayClass<MCPClientResponse|MCPClientException> $responses Responses or failures returned in request order. */
    public function __construct(private ArrayClass $responses)
    {
        $this->messages = new ArrayClass();
        $this->headers = new ArrayClass();
        $this->timeouts = new ArrayClass();
    }

    #[Override]
    public function send(Dictionary $message, Dictionary $headers, ?float $timeout = null): MCPClientResponse
    {
        $this->messages->append(clone $message);
        $this->headers->append(clone $headers);
        $this->timeouts->append($timeout);
        $response = $this->responses->removeAt(0);
        return $response instanceof MCPClientException ? throw $response : $response;
    }
}
