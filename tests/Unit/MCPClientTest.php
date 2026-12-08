<?php

// PHPUnit intentionally owns the exception boundary for this test file.
/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use InvalidArgumentException;
use JsonException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Error;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\URL;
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
use const Sabatier\Service\MCPClientCapabilitiesMetaKey;
use const Sabatier\Service\MCPClientInfoMetaKey;
use const Sabatier\Service\MCPNameHeader;
use const Sabatier\Service\MCPProtocolVersionHeader;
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
        $client = new MCPClient($transport, catalogTimeout: 12.0);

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
        $client = new MCPClient($transport);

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
        $executor = new MCPToolExecutor(new MCPClient($transport));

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
        $client = new MCPClient($transport);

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
        $executor = new MCPToolExecutor(new MCPClient($transport));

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
        $client = new MCPClient($transport);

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
        $client = new MCPClient($transport);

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
        $client = new MCPClient($transport);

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
        $client = new MCPClient($transport);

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
        $client = new MCPClient($transport);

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
        $client = new MCPClient($transport);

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
        $client = new MCPClient($transport);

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
        new MCPClient($transport)->tools;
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
        new MCPClient($transport)->tools;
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
            new MCPClient($transport)->tools;
            $this->fail("An endless catalogue must fail.");
        } catch (MCPClientException $exception) {
            $this->assertStringContainsString("beyond 50 pages", $exception->getMessage());
        }
        $this->assertSame(52, $transport->messages->count);
    }

    #[Test]
    public function catalogueTimeoutMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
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
     * @param mixed $annotations The malformed wire value to reject without coercion.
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
        $executor = new MCPToolExecutor(new MCPClient($transport));

        $result = $executor->execute(new LLMToolCall("call-2", "search", new Dictionary()), $deadline);

        $this->assertSame("remote result", $result->text);
        $this->assertFalse($result->isError);
        $this->assertSame(5.0, $transport->timeouts[2]);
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
        $executor = new MCPToolExecutor(new MCPClient($transport));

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
        $this->expectException(InvalidArgumentException::class);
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
        ])));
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
    public function aStatelessClientSkipsTheHandshakeAndStatesItsVersionOnEveryRequest(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([
            $this->response(1, ["resultType" => "complete", "tools" => [["name" => "search", "inputSchema" => ["type" => "object"]]]]),
            $this->response(2, ["resultType" => "complete", "content" => [["type" => "text", "text" => "found"]]]),
        ]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionStateless);

        $this->assertSame("search", $client->tools[0]->name);
        $this->assertSame("found", $client->callTool("search", new Dictionary())->text);

        $this->assertSame(2, $transport->messages->count);
        $this->assertSame("tools/list", $transport->messages[0]["method"]);
        /** @var Dictionary<mixed> $meta */
        $meta = $transport->messages[0]["params"]["_meta"];
        $this->assertSame(MCPProtocolVersionStateless, $meta[MCPProtocolVersionMetaKey]);
        $this->assertSame("{}", json_encode($meta[MCPClientCapabilitiesMetaKey], JSON_THROW_ON_ERROR));
        $this->assertSame("Sabatier Service", $meta[MCPClientInfoMetaKey]["name"]);
        $this->assertSame(["MCP-Protocol-Version" => MCPProtocolVersionStateless, "Mcp-Method" => "tools/list"], $transport->headers[0]->array);
        $this->assertSame(["MCP-Protocol-Version" => MCPProtocolVersionStateless, "Mcp-Method" => "tools/call", "Mcp-Name" => "search"], $transport->headers[1]->array);
        $this->assertSame("search", $transport->messages[1]["params"]["name"]);
    }

    #[Test]
    public function aStatelessToolNameThatIsNotPlainASCIIIsSentEncoded(): void
    {
        $transport = new RecordingMCPTransport(new ArrayClass([$this->response(1, ["content" => [["type" => "text", "text" => "ok"]]])]));
        $client = new MCPClient($transport, requestedProtocolVersion: MCPProtocolVersionStateless);

        $client->callTool("café", new Dictionary());

        $this->assertSame("=?base64?Y2Fmw6k=?=", $transport->headers[0][MCPNameHeader]);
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

    /** @param array<string, mixed> $result */
    private function statelessFailureFor(array $result): MCPClientException
    {
        $client = new MCPClient(new RecordingMCPTransport(new ArrayClass([$this->response(1, $result)])), requestedProtocolVersion: MCPProtocolVersionStateless);
        try {
            $client->callTool("search", new Dictionary());
        } catch (MCPClientException $exception) {
            return $exception;
        }
        $this->fail("The client must refuse this result.");
    }

    /** The handshake is the first exchange, so a response to it is what the client validates. */
    private function failureFor(MCPClientResponse $response): MCPClientException
    {
        $client = new MCPClient(new RecordingMCPTransport(new ArrayClass([$response])));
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
