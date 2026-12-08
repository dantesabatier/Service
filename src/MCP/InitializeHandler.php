<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\Dictionary;
use Sabatier\Service\Application;
use Sabatier\Service\MCP\Response\InitializeResult;
use Sabatier\Service\MCPSession;

/** @internal */
final class InitializeHandler
{
    /** @var string|null The identifier of the session established by the last handled handshake, read by the responder to return it to the client. */
    private(set) ?string $sessionIdentifier = null;

    /**
     * @param MCPSessionKey $sessionKey Derives the storage key of the session this handshake establishes and issues its identifier.
     * @param MCPServerDescription $description The capabilities, instructions and identity the server describes itself with.
     */
    public function __construct(private readonly MCPSessionKey $sessionKey = new MCPSessionKey(), private readonly MCPServerDescription $description = new MCPServerDescription())
    {
    }

    public function handle(RPCMessage $message): InitializeResult
    {
        $user = Application::shared()->authenticationManager->authentication->authenticatedUser;
        $protocolVersion = MCPProtocolVersion::negotiated($this->stringValue($message->params, "protocolVersion"))->value;
        $this->sessionIdentifier = $this->establishSession($message, $user?->username ?? "", $protocolVersion);
        return new InitializeResult($this->description->capabilities, $this->description->instructions, $this->description->serverInfo, $protocolVersion);
    }

    private function establishSession(RPCMessage $message, string $subject, string $protocolVersion): string
    {
        /** @var Dictionary<mixed>|null $clientInfo */
        $clientInfo = $message->params["clientInfo"] instanceof Dictionary ? $message->params["clientInfo"] : null;
        $identifier = $this->sessionKey->identifier();
        Application::shared()->mcpSessionStore->store($this->sessionKey->key($subject, $identifier), new MCPSession($subject, $protocolVersion, $this->stringValue($clientInfo, "name") ?? "", $this->stringValue($clientInfo, "version") ?? ""), $this->sessionKey->timeToLive);
        return $identifier;
    }

    /**
     * @param Dictionary<mixed>|null $dictionary
     */
    private function stringValue(?Dictionary $dictionary, string $key): ?string
    {
        $value = $dictionary?->valueForKey($key);
        return is_string($value) ? $value : null;
    }
}
