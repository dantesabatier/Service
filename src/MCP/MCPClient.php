<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use JsonException;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\CompareOptions;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Set;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\MCP\Response\ToolCallResult;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use stdClass;
use function Sabatier\Foundation\fatal_error;
use function Sabatier\Foundation\in_range;
use function Sabatier\Foundation\string_is_equal;
use const Sabatier\Service\MCPClientCapabilitiesMetaKey;
use const Sabatier\Service\MCPClientInfoMetaKey;
use const Sabatier\Service\MCPMethodHeader;
use const Sabatier\Service\MCPNameHeader;
use const Sabatier\Service\MCPProtocolVersionHeader;
use const Sabatier\Service\MCPProtocolVersionLatestStable;
use const Sabatier\Service\MCPProtocolVersionMetaKey;
use const Sabatier\Service\MCPProtocolVersionStateless;
use const Sabatier\Service\MCPServerVersionDefault;
use const Sabatier\Service\MCPSessionHeader;

/** Talks to one remote MCP server in the era it serves, normalizing its remote catalogue and tool results for framework callers. */
final class MCPClient
{
    private const int maximumCatalogPages = 50;
    private const string completeResultType = "complete";
    private const string inputRequiredResultType = "input_required";
    /** @var ArrayClass<ToolDescriptor>|null */
    private ?ArrayClass $cachedTools = null;
    private int $nextIdentifier = 1;
    /** @var string|null The session identifier issued by the remote server, or null when it issued none. */
    private(set) ?string $sessionIdentifier = null;
    /** @var string|null The protocol version spoken with the remote server, negotiated by the handshake or stated by every stateless request, or null before the first exchange. */
    private(set) ?string $protocolVersion = null;
    /** @var ArrayClass<ToolDescriptor> The remote catalogue, initialized and fetched once on first access. */
    public ArrayClass $tools {
        get => $this->cachedTools ??= $this->loadTools();
    }
    /** @var bool Whether every request states its own version and capabilities instead of relying on a negotiated session, decided by the first exchange. */
    private(set) bool $isStateless = false;
    /** @var Dictionary<mixed> */
    private Dictionary $clientInfo {
        get => $this->clientInfo ??= new Dictionary(["name" => $this->clientName, "version" => $this->clientVersion]);
    }
    /** @var Dictionary<mixed> Rebuilt on every read, since the negotiation changes the protocol version. */
    private Dictionary $meta {
        get => new Dictionary([MCPProtocolVersionMetaKey => $this->protocolVersion, MCPClientCapabilitiesMetaKey => new stdClass(), MCPClientInfoMetaKey => $this->clientInfo]);
    }

    /**
     * @param MCPTransport $transport The mechanism that sends JSON-RPC messages.
     * @param string $clientName The client name reported to the server.
     * @param string $clientVersion The client version reported to the server.
     * @param string $requestedProtocolVersion The MCP protocol version to speak. A stateless revision is tried first and falls back to the handshake when the server does not serve it; a handshake revision is requested during initialization.
     * @param float $catalogTimeout Seconds available to initialize and fetch the catalogue per exchange.
     */
    public function __construct(private readonly MCPTransport $transport, private readonly string $clientName = "Sabatier Service", private readonly string $clientVersion = MCPServerVersionDefault, private readonly string $requestedProtocolVersion = MCPProtocolVersionStateless, private readonly float $catalogTimeout = 30.0)
    {
        if ($catalogTimeout <= 0.0) {
            fatal_error("catalogTimeout must be greater than zero.");
        }
    }

    /**
     * Calls one remote tool, in the era the first exchange settled.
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
        $result = $this->toolResult(new Dictionary(["name" => $name, "arguments" => $arguments]), $timeout);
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
     * @param Dictionary<mixed> $params
     * @param float|null $timeout
     * @param bool $isRetry
     * @return array<string, mixed>
     * @throws MCPClientException
     */
    private function toolResult(Dictionary $params, ?float $timeout, bool $isRetry = false): array
    {
        [$response, $identifier] = $this->send(MCPMethod::toolsCall, $params, $timeout);
        if ($this->isStateless && !$isRetry && ($this->envelopeError($response, $identifier)["code"] ?? null) === JSONRPCErrorCodeHeaderMismatch) {
            $this->cachedTools = null;
            return $this->toolResult($params, $timeout, true);
        }
        $this->validateTransportResponse($response);
        return $this->result($response, $identifier);
    }

    /**
     * @return ArrayClass<ToolDescriptor>
     * @throws MCPClientException
     */
    private function loadTools(): ArrayClass
    {
        $pages = $this->loadToolPages();
        $tools = $this->isStateless ? $pages->filter($this->declaresValidParameterHeaders(...)) : $pages;
        $names = $tools->map(fn(ToolDescriptor $tool): string => $tool->name);
        $duplicate = $names->first(fn(string $name, int $index): bool => $names->firstIndex(fn(string $other): bool => $other === $name) !== $index);
        return $duplicate === null ? $tools : throw new MCPClientException("The MCP server listed the tool $duplicate more than once.", false);
    }

    private function declaresValidParameterHeaders(ToolDescriptor $tool): bool
    {
        try {
            new MCPParameterHeaderSchema()->headers($tool->inputSchema);
            return true;
        } catch (InternalInconsistencyException $exception) {
            error_log("[MCPClient] The MCP tool $tool->name was excluded from the catalogue: {$exception->getMessage()}.");
            return false;
        }
    }

    /**
     * @param Dictionary<mixed>|null $params
     * @return Dictionary<string>
     * @throws MCPClientException
     */
    private function parameterHeaders(?Dictionary $params): Dictionary
    {
        $name = $params?->valueForKey("name");
        $arguments = $params?->valueForKey("arguments");
        $tool = $this->tools->first(fn(ToolDescriptor $tool): bool => $tool->name === $name);
        if ($tool === null || !$arguments instanceof Dictionary) {
            return new Dictionary();
        }
        return new MCPParameterHeaderSchema()->headers($tool->inputSchema)->reduce(new Dictionary(),
            /**
             * @param Dictionary<string> $fields
             * @return Dictionary<string>
             */
            function (Dictionary $fields, MCPParameterHeader $header) use ($arguments): Dictionary {
                $fields[$header->field()] = $header->value($arguments);
                return $fields;
            });
    }

    /**
     * @param string|null $cursor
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

    /**
     * @param mixed $value
     * @return ToolDescriptor
     * @throws MCPClientException
     */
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

    /**
     * @param mixed $value
     * @return ContentItem
     * @throws MCPClientException
     */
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

    /**
     * @param array<array-key, mixed> $link
     * @return string|null
     */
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
        $requested = MCPProtocolVersion::tryFrom($this->requestedProtocolVersion);
        if ($requested?->isStateless() === true && $this->discover()) {
            return;
        }
        $params = new Dictionary([
            "protocolVersion" => $requested?->isStateless() === true ? MCPProtocolVersionLatestStable : $this->requestedProtocolVersion,
            "capabilities" => new stdClass(),
            "clientInfo" => $this->clientInfo,
        ]);
        [$result, $response] = $this->exchange(MCPMethod::initialize, $params, $this->catalogTimeout);
        $version = $result["protocolVersion"] ?? null;
        if (!is_string($version) || trim($version) === "") {
            throw new MCPClientException("The MCP server did not negotiate a protocol version.", false);
        }
        $sessionIdentifier = $response->headers->valueForCaseInsensitiveKey(MCPSessionHeader);
        $this->protocolVersion = $version;
        $this->sessionIdentifier = is_string($sessionIdentifier) && trim($sessionIdentifier) !== "" ? $sessionIdentifier : null;
        $message = new Dictionary(["jsonrpc" => "2.0", "method" => MCPMethod::initialized->value]);
        $this->validateTransportResponse($this->transport->send($message, $this->headers(), $this->catalogTimeout));
    }

    /**
     * @return bool
     * @throws MCPClientException
     */
    private function discover(): bool
    {
        $this->isStateless = true;
        $this->protocolVersion = $this->requestedProtocolVersion;
        /** @var Set<string> $tried */
        $tried = new Set();
        try {
            while ($tried->insert($this->protocolVersion)["inserted"]) {
                [$response, $identifier] = $this->send(MCPMethod::serverDiscover, null, $this->catalogTimeout);
                $error = $this->envelopeError($response, $identifier);
                if ($error === [] && in_range($response->statusCode, 200, 300)) {
                    $this->result($response, $identifier);
                    return true;
                }
                $code = $error["code"] ?? null;
                if ($code === JSONRPCErrorCodeUnsupportedProtocolVersion && ($version = $this->supportedStatelessVersion($error["data"] ?? null, $tried)) !== null) {
                    $this->protocolVersion = $version;
                    continue;
                }
                if ($code === JSONRPCErrorCodeHeaderMismatch || $code === JSONRPCErrorCodeMissingRequiredClientCapability) {
                    throw new MCPClientException(is_string($error["message"] ?? null) ? $error["message"] : "The MCP server refused the stateless request.", false);
                }
                break;
            }
        } catch (MCPClientException $exception) {
            $this->forgetEra();
            throw $exception;
        }
        $this->forgetEra();
        return false;
    }

    private function forgetEra(): void
    {
        $this->isStateless = false;
        $this->protocolVersion = null;
    }

    /**
     * @param MCPClientResponse $response
     * @param int $identifier
     * @return array<array-key, mixed>
     */
    private function envelopeError(MCPClientResponse $response, int $identifier): array
    {
        try {
            $error = $this->envelope($response, $identifier)["error"] ?? null;
        } catch (MCPClientException) {
            $error = null;
        }
        return is_array($error) ? $error : [];
    }

    /**
     * @param mixed $data
     * @param Set<string> $tried
     * @return string|null
     */
    private function supportedStatelessVersion(mixed $data, Set $tried): ?string
    {
        $supported = is_array($data) && is_array($data["supported"] ?? null) ? new ArrayClass($data["supported"]) : new ArrayClass();
        return MCPProtocolVersion::statelessValues()->first(fn(string $version): bool => $supported->containsElement($version) && !$tried->containsElement($version));
    }

    /**
     * @param MCPMethod $method
     * @param Dictionary<mixed>|null $params
     * @param float|null $timeout
     * @return array<string, mixed>
     * @throws MCPClientException
     * @noinspection PhpSameParameterValueInspection
     */
    private function request(MCPMethod $method, ?Dictionary $params = null, ?float $timeout = null): array
    {
        [$result,] = $this->exchange($method, $params, $timeout);
        return $result;
    }

    /**
     * @param MCPMethod $method
     * @param Dictionary<mixed>|null $params
     * @param float|null $timeout
     * @return array{array<string, mixed>, MCPClientResponse}
     * @throws MCPClientException
     */
    private function exchange(MCPMethod $method, ?Dictionary $params, ?float $timeout): array
    {
        [$response, $identifier] = $this->send($method, $params, $timeout);
        $this->validateTransportResponse($response);
        return [$this->result($response, $identifier), $response];
    }

    /**
     * @param MCPMethod $method
     * @param Dictionary<mixed>|null $params
     * @param float|null $timeout
     * @return array{MCPClientResponse, int}
     * @throws MCPClientException
     */
    private function send(MCPMethod $method, ?Dictionary $params, ?float $timeout): array
    {
        if ($this->isStateless) {
            $params = ($params ?? new Dictionary())->merging(["_meta" => $this->meta]);
        }
        $headers = $this->headers($method, $params);
        $identifier = $this->nextIdentifier++;
        /** @var Dictionary<mixed> $message */
        $message = new Dictionary(["jsonrpc" => "2.0", "id" => $identifier, "method" => $method->value]);
        if ($params !== null && !$params->isEmpty) {
            $message["params"] = $params;
        }
        return [$this->transport->send($message, $headers, $timeout), $identifier];
    }

    /**
     * @param MCPClientResponse $response
     * @param int $identifier
     * @return array<string, mixed>
     * @throws MCPClientException
     */
    private function result(MCPClientResponse $response, int $identifier): array
    {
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
        $resultType = $result["resultType"] ?? self::completeResultType;
        return match ($resultType) {
            self::completeResultType => $result,
            self::inputRequiredResultType => throw new MCPClientException("The MCP server asked for client input, which this client cannot provide: it declares no client capabilities.", false),
            default => throw new MCPClientException(is_string($resultType) ? "The MCP server returned the unknown result type $resultType." : "The MCP server returned a result type that is not a string.", false),
        };
    }

    /**
     * An event stream may carry the server's own notifications and requests before the response, so the response is the message that answers the identifier and names no method.
     *
     * @param MCPClientResponse $response
     * @param int $identifier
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
     * @param string $json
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

    /**
     * @param MCPClientResponse $response
     * @throws MCPClientException
     */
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

    /**
     * @param MCPMethod|null $method
     * @param Dictionary<mixed>|null $params
     * @return Dictionary<string>
     * @throws MCPClientException
     */
    private function headers(?MCPMethod $method = null, ?Dictionary $params = null): Dictionary
    {
        if (!$this->isStateless) {
            /** @var Dictionary<string> */
            return new Dictionary([MCPSessionHeader => $this->sessionIdentifier, MCPProtocolVersionHeader => $this->protocolVersion]);
        }
        $name = match ($method) {
            MCPMethod::toolsCall => $params?->valueForKey("name"),
            MCPMethod::resourcesRead => $params?->valueForKey("uri"),
            default => null,
        };
        /** @var Dictionary<string> */
        return new Dictionary([MCPProtocolVersionHeader => $this->protocolVersion, MCPMethodHeader => $method?->value, MCPNameHeader => is_string($name) ? new MCPHeaderValue($name)->encoded : null])->merging($method === MCPMethod::toolsCall ? $this->parameterHeaders($params) : []);
    }
}
