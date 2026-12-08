<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\Dictionary;
use Sabatier\Service\Request;
use const Sabatier\Service\MCPClientCapabilitiesMetaKey;
use const Sabatier\Service\MCPClientInfoMetaKey;
use const Sabatier\Service\MCPProtocolVersionHeader;
use const Sabatier\Service\MCPProtocolVersionMetaKey;

/** @internal */
final readonly class MCPRequestContext
{
    /** @var string|null The protocol version the request's `_meta` states, or null when it states none. */
    public ?string $protocolVersion;
    /** @var Dictionary<mixed>|null The capabilities the request's `_meta` declares, or null when it declares none. */
    public ?Dictionary $clientCapabilities;
    /** @var Dictionary<mixed>|null The client name and version the request's `_meta` declares, or null when it declares none. */
    public ?Dictionary $clientInfo;
    /** @var bool Whether the request belongs to the stateless era rather than to a handshake session. */
    public bool $isStateless;

    /**
     * The header alone also marks a request stateless, so a stateless request that lost its `_meta` is rejected as malformed instead of being served as a handshake one.
     *
     * @param Dictionary<mixed> $parameters
     */
    public function __construct(Dictionary $parameters, ?string $protocolVersionHeader = null)
    {
        $params = $parameters["params"];
        $meta = $params instanceof Dictionary && $params["_meta"] instanceof Dictionary ? $params["_meta"] : new Dictionary();
        $protocolVersion = $meta[MCPProtocolVersionMetaKey];
        $this->protocolVersion = is_string($protocolVersion) ? $protocolVersion : null;
        $this->clientCapabilities = $meta[MCPClientCapabilitiesMetaKey] instanceof Dictionary ? $meta[MCPClientCapabilitiesMetaKey] : null;
        $this->clientInfo = $meta[MCPClientInfoMetaKey] instanceof Dictionary ? $meta[MCPClientInfoMetaKey] : null;
        $this->isStateless = $this->protocolVersion !== null || ($protocolVersionHeader !== null && MCPProtocolVersion::stateless()->containsElement($protocolVersionHeader));
    }

    public static function from(Request $request): self
    {
        return new self($request->parameters, $request->valueForHttpHeaderField(MCPProtocolVersionHeader));
    }
}
