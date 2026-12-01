<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use InvalidArgumentException;
use JsonException;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\CompareOptions;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Set;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\MCP\Response\ToolCallResult;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use stdClass;
use function Sabatier\Foundation\in_range;
use function Sabatier\Foundation\string_is_equal;
use const Sabatier\Service\MCPProtocolVersionHeader;
use const Sabatier\Service\MCPProtocolVersionLatestStable;
use const Sabatier\Service\MCPServerVersionDefault;
use const Sabatier\Service\MCPSessionHeader;

/** Maintains one MCP session, normalizing its remote catalogue and tool results for framework callers. */
final class MCPClient
{
    private const int maximumCatalogPages = 50;
    /** @var ArrayClass<ToolDescriptor>|null */
    private ?ArrayClass $cachedTools = null;
    private int $nextIdentifier = 1;
    /** @var string|null The session identifier issued by the remote server, or null when it issued none. */
    private(set) ?string $sessionIdentifier = null;
    /** @var string|null The protocol version negotiated with the remote server, or null before initialization. */
    private(set) ?string $protocolVersion = null;
    /** @var ArrayClass<ToolDescriptor> The remote catalogue, initialized and fetched once on first access. */
    public ArrayClass $tools {
        get => $this->cachedTools ??= $this->loadTools();
    }

    /**
     * @param MCPTransport $transport The mechanism that sends JSON-RPC messages.
     * @param string $clientName The client name reported during initialization.
     * @param string $clientVersion The client version reported during initialization.
     * @param string $requestedProtocolVersion The MCP protocol version requested during initialization.
     * @param float $catalogTimeout Seconds available to initialize and fetch the catalogue per exchange.
     */
    public function __construct(private readonly MCPTransport $transport, private readonly string $clientName = "Sabatier Service", private readonly string $clientVersion = MCPServerVersionDefault, private readonly string $requestedProtocolVersion = MCPProtocolVersionLatestStable, private readonly float $catalogTimeout = 30.0)
    {
        if ($catalogTimeout <= 0.0) {
            throw new InvalidArgumentException("catalogTimeout must be greater than zero.");
        }
    }

    /**
     * Calls one remote tool through the initialized MCP session.
     *
     * Content the model cannot read as text — an image, audio, a binary resource — is replaced by a marker naming what was omitted.
     *
     * @param string $name The remote tool name.
     * @param Dictionary<mixed> $arguments The arguments supplied by the model.
     * @param float|null $timeout Seconds available for this exchange, or `null` for the transport default.
     * @return ToolCallResult The remote content and its correctable-error flag.
     * @throws MCPClientException When initialization, transport or protocol validation fails.
     */
    public function callTool(string $name, Dictionary $arguments, ?float $timeout = null): ToolCallResult
    {
        $this->initialize();
        $result = $this->request(MCPMethod::toolsCall, new Dictionary(["name" => $name, "arguments" => $arguments]), $timeout);
        $content = $result["content"] ?? null;
        if (!is_array($content) || !array_is_list($content)) {
            throw new MCPClientException("The MCP server returned a tool result without a content list.", false);
        }
        /** @var ArrayClass<ContentItem> $items */
        $items = new ArrayClass($content)->map($this->contentItem(...));
        $isError = $result["isError"] ?? null;
        if ($isError !== null && !is_bool($isError)) {
            throw new MCPClientException("The MCP server returned a non-boolean tool error flag.", false);
        }
        $structuredContent = $result["structuredContent"] ?? null;
        if ($structuredContent !== null && (!is_array($structuredContent) || ($structuredContent !== [] && array_is_list($structuredContent)))) {
            throw new MCPClientException("The MCP server returned structured content that is not an object.", false);
        }
        return new ToolCallResult($items, $isError === true, $structuredContent);
    }

    /**
     * @return ArrayClass<ToolDescriptor>
     * @throws MCPClientException
     */
    private function loadTools(): ArrayClass
    {
        $tools = $this->loadToolPages();
        $names = $tools->map(fn(ToolDescriptor $tool): string => $tool->name);
        $duplicate = $names->first(fn(string $name, int $index): bool => $names->firstIndex(fn(string $other): bool => $other === $name) !== $index);
        return $duplicate === null ? $tools : throw new MCPClientException("The MCP server listed the tool $duplicate more than once.", false);
    }

    /**
     * @param Set<string> $cursors
     * @return ArrayClass<ToolDescriptor>
     * @throws MCPClientException
     */
    private function loadToolPages(?string $cursor = null, Set $cursors = new Set()): ArrayClass
    {
        $this->initialize();
        $result = $this->request(MCPMethod::toolsList, $cursor === null ? null : new Dictionary(["cursor" => $cursor]), $this->catalogTimeout);
        $tools = $result["tools"] ?? null;
        if (!is_array($tools) || !array_is_list($tools)) {
            throw new MCPClientException("The MCP server returned a catalogue without a tools list.", false);
        }
        /** @var ArrayClass<ToolDescriptor> $page */
        $page = new ArrayClass($tools)->map($this->toolDescriptor(...));
        $nextCursor = $result["nextCursor"] ?? null;
        if ($nextCursor === null || $nextCursor === "") {
            return $page;
        }
        if (!is_string($nextCursor)) {
            throw new MCPClientException("The MCP server returned a catalogue cursor that is not a string.", false);
        }
        if (!$cursors->insert($nextCursor)["inserted"]) {
            throw new MCPClientException("The MCP server repeated a catalogue cursor.", false);
        }
        if ($cursors->count === self::maximumCatalogPages) {
            throw new MCPClientException("The MCP server paginated its catalogue beyond " . self::maximumCatalogPages . " pages.", false);
        }
        return $page->appendingContentsOf($this->loadToolPages($nextCursor, $cursors));
    }

    /** @throws MCPClientException */
    private function toolDescriptor(mixed $value): ToolDescriptor
    {
        if (!is_array($value) || !is_string($value["name"] ?? null) || trim($value["name"]) === "") {
            throw new MCPClientException("The MCP server returned a tool without a usable name.", false);
        }
        $name = $value["name"];
        $description = $value["description"] ?? null;
        $title = $value["title"] ?? null;
        $schema = $value["inputSchema"] ?? null;
        $annotations = $value["annotations"] ?? null;
        if (($description !== null && !is_string($description)) || ($title !== null && !is_string($title)) || !is_array($schema)) {
            throw new MCPClientException("The MCP server returned an invalid descriptor for $name.", false);
        }
        if ($annotations !== null) {
            if (!is_array($annotations) || ($annotations !== [] && array_is_list($annotations))) {
                throw new MCPClientException("The MCP server returned invalid annotations for $name.", false);
            }
            $hints = new ArrayClass(["readOnlyHint", "destructiveHint", "idempotentHint", "openWorldHint"]);
            foreach ($annotations as $key => $hint) {
                if (($key === "title" && !is_string($hint)) || ($hints->containsElement($key) && !is_bool($hint))) {
                    throw new MCPClientException("The MCP server returned an invalid $key annotation for $name.", false);
                }
            }
        }
        return new ToolDescriptor($name, (string)$description, $schema, $title, $annotations);
    }

    /** @throws MCPClientException */
    private function contentItem(mixed $value): ContentItem
    {
        $type = is_array($value) ? $value["type"] ?? null : null;
        if (!is_array($value) || !is_string($type)) {
            throw new MCPClientException("The MCP server returned malformed tool content.", false);
        }
        $text = match ($type) {
            "text" => $value["text"] ?? null,
            "resource_link" => $this->resourceLinkText($value),
            "resource" => $this->embeddedResourceText($value["resource"] ?? null),
            default => $this->omission("$type content", $value["mimeType"] ?? null),
        };
        return is_string($text) ? new ContentItem("text", $text) : throw new MCPClientException("The MCP server returned malformed $type content.", false);
    }

    /** @param array<array-key, mixed> $link */
    private function resourceLinkText(array $link): ?string
    {
        $uri = $link["uri"] ?? null;
        $name = $link["name"] ?? null;
        if (!is_string($uri)) {
            return null;
        }
        return is_string($name) ? "[Resource link: $name — $uri]" : "[Resource link: $uri]";
    }

    private function embeddedResourceText(mixed $resource): ?string
    {
        if (!is_array($resource) || !is_string($uri = $resource["uri"] ?? null)) {
            return null;
        }
        $text = $resource["text"] ?? null;
        return is_string($text) ? $text : $this->omission("resource $uri", $resource["mimeType"] ?? null);
    }

    private function omission(string $subject, mixed $mimeType): string
    {
        return is_string($mimeType) && $mimeType !== "" ? "[$subject ($mimeType) omitted]" : "[$subject omitted]";
    }

    /** @throws MCPClientException */
    private function initialize(): void
    {
        if ($this->protocolVersion !== null) {
            return;
        }
        $params = new Dictionary([
            "protocolVersion" => $this->requestedProtocolVersion,
            "capabilities" => new stdClass(),
            "clientInfo" => new Dictionary(["name" => $this->clientName, "version" => $this->clientVersion]),
        ]);
        [$result, $response] = $this->exchange(MCPMethod::initialize, $params, $this->catalogTimeout);
        $version = $result["protocolVersion"] ?? null;
        if (!is_string($version) || trim($version) === "") {
            throw new MCPClientException("The MCP server did not negotiate a protocol version.", false);
        }
        $sessionIdentifier = $response->headers->valueForCaseInsensitiveKey(MCPSessionHeader);
        $this->protocolVersion = $version;
        $this->sessionIdentifier = is_string($sessionIdentifier) && trim($sessionIdentifier) !== "" ? $sessionIdentifier : null;
        $message = new Dictionary(["jsonrpc" => "2.0", "method" => MCPMethod::initialized]);
        $this->validateTransportResponse($this->transport->send($message, $this->headers(), $this->catalogTimeout));
    }

    /**
     * @return array<string, mixed>
     * @throws MCPClientException
     */
    private function request(string $method, ?Dictionary $params = null, ?float $timeout = null): array
    {
        [$result,] = $this->exchange($method, $params, $timeout);
        return $result;
    }

    /**
     * @return array{array<string, mixed>, MCPClientResponse}
     * @throws MCPClientException
     */
    private function exchange(string $method, ?Dictionary $params, ?float $timeout): array
    {
        $identifier = $this->nextIdentifier++;
        /** @var Dictionary<mixed> $message */
        $message = new Dictionary(["jsonrpc" => "2.0", "id" => $identifier, "method" => $method]);
        if ($params !== null && !$params->isEmpty) {
            $message["params"] = $params;
        }
        $response = $this->transport->send($message, $this->headers(), $timeout);
        $this->validateTransportResponse($response);
        $envelope = $this->envelope($response, $identifier);
        if (($envelope["jsonrpc"] ?? null) !== "2.0" || ($envelope["id"] ?? null) !== $identifier) {
            throw new MCPClientException("The MCP server returned a mismatched JSON-RPC response.", false);
        }
        $error = $envelope["error"] ?? null;
        if ($error !== null) {
            if (!is_array($error) || array_is_list($error)) {
                throw new MCPClientException("The MCP server returned an invalid JSON-RPC error object.", false);
            }
            $message = is_string($error["message"] ?? null) ? $error["message"] : "The MCP server returned a JSON-RPC error.";
            throw new MCPClientException($message, false);
        }
        $result = $envelope["result"] ?? null;
        if (!is_array($result) || array_is_list($result)) {
            throw new MCPClientException("The MCP server returned a JSON-RPC response without an object result.", false);
        }
        return [$result, $response];
    }

    /**
     * An event stream may carry the server's own notifications and requests before the response, so the response is the message that answers the identifier and names no method.
     *
     * @return array<array-key, mixed>
     * @throws MCPClientException
     */
    private function envelope(MCPClientResponse $response, int $identifier): array
    {
        if (!string_is_equal((string)$response->mimeType, "text/event-stream", CompareOptions::caseInsensitive)) {
            return $this->decode($response->body);
        }
        /** @var array<array-key, mixed> */
        return new EventStreamParser()->parse($response->body)->map($this->decode(...))->first(fn(array $message): bool => !isset($message["method"]) && ($message["id"] ?? null) === $identifier) ?? throw new MCPClientException("The MCP server ended the event stream without answering the request.", true);
    }

    /**
     * @return array<array-key, mixed>
     * @throws MCPClientException
     */
    private function decode(string $json): array
    {
        $body = trim($json);
        if ($body === "") {
            throw new MCPClientException("The MCP server returned an empty JSON-RPC response.", true);
        }
        try {
            $envelope = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new MCPClientException("The MCP server returned malformed JSON: {$exception->getMessage()}", true, $exception);
        }
        if (!is_array($envelope) || array_is_list($envelope)) {
            throw new MCPClientException("The MCP server returned a JSON-RPC response that is not an object.", false);
        }
        return $envelope;
    }

    /** @throws MCPClientException */
    private function validateTransportResponse(MCPClientResponse $response): void
    {
        if (in_range($response->statusCode, 200, 300)) {
            return;
        }
        $isExpiredSession = $response->statusCode === HTTPStatusCode::notFound && $this->sessionIdentifier !== null;
        if ($isExpiredSession) {
            $this->sessionIdentifier = null;
            $this->protocolVersion = null;
            $this->cachedTools = null;
        }
        $body = trim($response->body);
        $message = "The MCP server returned HTTP $response->statusCode";
        $isTransient = $isExpiredSession || new ArrayClass([HTTPStatusCode::requestTimeout, HTTPStatusCode::tooManyRequests])->containsElement($response->statusCode) || $response->statusCode >= 500;
        throw new MCPClientException($body === "" ? "$message." : "$message: $body", $isTransient);
    }

    /** @return Dictionary<string> */
    private function headers(): Dictionary
    {
        /** @var Dictionary<string> */
        return new Dictionary([MCPSessionHeader => $this->sessionIdentifier, MCPProtocolVersionHeader => $this->protocolVersion]);
    }
}
