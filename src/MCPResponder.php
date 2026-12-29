<?php

declare(strict_types=1);

namespace Sabatier\Service;

use JsonSerializable;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Set;
use Sabatier\Service\MCP\DiscoverHandler;
use Sabatier\Service\MCP\InitializeHandler;
use Sabatier\Service\MCP\JSONRPCError;
use Sabatier\Service\MCP\JSONRPCRequestParser;
use Sabatier\Service\MCP\MCPRequestContext;
use Sabatier\Service\MCP\MCPRequestHandler;
use Sabatier\Service\MCP\MCPServerDescription;
use Sabatier\Service\MCP\MCPTransportGuard;
use Sabatier\Service\MCP\MethodDispatcher;
use Sabatier\Service\MCP\Resources\ResourceRegistry;
use Sabatier\Service\MCP\Resources\ResourceResolver;
use Sabatier\Service\MCP\ResourcesListHandler;
use Sabatier\Service\MCP\ResourcesReadHandler;
use Sabatier\Service\MCP\Response\StatelessResult;
use Sabatier\Service\MCP\Schema\AttributeSchemaFactory;
use Sabatier\Service\MCP\Schema\ModelDescriptor;
use Sabatier\Service\MCP\Schema\ModelSchemaExtractor;
use Sabatier\Service\MCP\Schema\PredicateGuideFactory;
use Sabatier\Service\MCP\Schema\SchemaLocalizer;
use Sabatier\Service\MCP\Schema\VocabularyRepository;
use Sabatier\Service\MCP\ToolResolver;
use Sabatier\Service\MCP\Tools\ToolRegistry;
use Sabatier\Service\MCP\ToolsCallHandler;
use Sabatier\Service\MCP\ToolsListHandler;

#[Endpoint(MCPEndpointPath, [JSONRPCTransformer::class, JSONTransformer::class, MCPSessionTransformer::class])]
/**
 * Endpoint that exposes the MCP protocol (POST/DELETE).
 *
 * Serves as the public entrypoint for MCP clients. Every request passes through
 * `MCPTransportGuard` before dispatch, which enforces the Streamable HTTP transport rules:
 * the origin a browser declares, the session the handshake issued, and the negotiated
 * protocol version. The guard governs the transport only — the caller's identity is
 * established by the access evaluator chain, on this endpoint as on every other.
 *
 * @see MCPTransportGuard
 */
final class MCPResponder extends Responder
{
    /** @var ArrayClass<string> */
    #[Override]
    protected ArrayClass $allowedMethods {
        get => new ArrayClass([HTTPRequestMethod::post, HTTPRequestMethod::delete]);
    }
    private ModelDescriptor $descriptor {
        get => $this->descriptor ??= new ModelDescriptor(new ModelSchemaExtractor($this->managedObjectContext, new AttributeSchemaFactory()), new VocabularyRepository(), new SchemaLocalizer(), new PredicateGuideFactory());
    }
    private ToolRegistry $registry {
        get => $this->registry ??= new ToolRegistry(new ToolResolver($this->managedObjectContext, $this->descriptor)->resolve());
    }
    private ResourceRegistry $resourceRegistry {
        get => $this->resourceRegistry ??= new ResourceRegistry(new ResourceResolver()->resolve());
    }
    /** @var string The username of the authenticated identity, or an empty string when the request carries none. Scopes every session this responder reads or writes. */
    private string $subject {
        get => $this->subject ??= Application::shared()->authenticationManager->authentication->authenticatedUser?->username ?? "";
    }
    private MCPTransportGuard $guard {
        get => $this->guard ??= new MCPTransportGuard($this->subject);
    }
    /** @var string|null The JSON-RPC method the body invokes, or null when it names none. Read straight from the request because the guard runs before parsing, and a notification parses to no message at all. */
    private ?string $method {
        get {
            if (isset($this->method)) {
                return $this->method;
            }
            $method = $this->request->parameters["method"];
            return $this->method = is_string($method) && $method !== "" ? $method : null;
        }
    }
    private MCPServerDescription $serverDescription {
        get => $this->serverDescription ??= new MCPServerDescription();
    }
    private InitializeHandler $initializeHandler {
        get => $this->initializeHandler ??= new InitializeHandler(description: $this->serverDescription);
    }
    /**
     * Rebuilt on every read rather than memoized, since the session identifier only comes into
     * existence once the handshake has run. `Responder` reads the body before this context for
     * exactly that reason.
     */
    #[Override]
    protected ResponseTransformerContext $transformerContext {
        get => new ResponseTransformerContext($this->request, $this->cachePolicy, $this->corsPolicy, $this->securityHeadersPolicy, Application::shared()->rateLimitInfo, mcpSessionIdentifier: $this->initializeHandler->sessionIdentifier);
    }
    /** @var Set<class-string<ResponseTransformer>> Read once the body is settled: an answer that carries none must not be wrapped in a JSON-RPC envelope, which a client would read as a malformed message. */
    #[Override]
    protected Set $transformers {
        get => match ($this->statusCode) {
            HTTPStatusCode::accepted, HTTPStatusCode::noContent => new Set(),
            default => parent::$transformers::get()
        };
    }
    #[Override]
    protected mixed $data {
        get => $this->data ??= $this->handle();
    }

    /**
     * Dispatches the request, handing the call handler the revision it speaks so a structured payload is only carried
     * to a client whose revision defines it: the one a stateless request states, or the one its session negotiated.
     *
     * A handshake-era request without a session falls back to the latest revision rather than the earliest: the guard
     * admits only the handshake and a ping without one, and neither reaches a tool, so the fallback governs no real
     * call — and were that to change, hiding the field from a modern client would be the worse answer.
     */
    private function handle(): mixed
    {
        $request = $this->request;
        $result = $this->guard->enforce($request, $this->method) ?? $this->dispatch($request);
        if ($result instanceof JSONRPCError && $result->statusCode !== null) {
            $this->statusCode = $result->statusCode;
        }
        if ($result === null && $request->httpMethod === HTTPRequestMethod::post) {
            $this->statusCode = HTTPStatusCode::accepted;
        }
        return $result;
    }

    private function dispatch(Request $request): mixed
    {
        if ($request->httpMethod === HTTPRequestMethod::delete) {
            $this->guard->endSession($request);
            $this->statusCode = HTTPStatusCode::noContent;
            return null;
        }
        $context = MCPRequestContext::from($request);
        $protocolVersion = $context->isStateless ? $context->protocolVersion : $this->guard->touchSession($request)?->protocolVersion;
        $result = new MCPRequestHandler(new JSONRPCRequestParser(), new MethodDispatcher($this->initializeHandler, new ToolsListHandler($this->registry), new ToolsCallHandler($this->registry, $protocolVersion ?? MCPProtocolVersionLatestStable), new ResourcesListHandler($this->resourceRegistry), new ResourcesReadHandler($this->resourceRegistry), new DiscoverHandler($this->serverDescription), $context->isStateless))->handle($request);
        return $context->isStateless && $result instanceof JsonSerializable && !$result instanceof JSONRPCError ? new StatelessResult($result, $this->serverDescription->serverInfo) : $result;
    }
}
