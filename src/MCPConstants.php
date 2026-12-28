<?php

declare(strict_types=1);

/**
 * MCP protocol constants and defaults.
 *
 * These constants configure the default behavior and filenames used by the
 * MCP subsystem and are part of the public MCP protocol surface.
 */

namespace Sabatier\Service;

use Sabatier\Service\MCP\MCPProtocolVersion;

/** @var string Earliest MCP protocol version supported for backwards compatibility. */
const MCPProtocolVersionLegacy = MCPProtocolVersion::legacy->value;
/** @var string First stable MCP protocol version. */
const MCPProtocolVersionStable = MCPProtocolVersion::stable->value;
/** @var string Latest handshake-era MCP protocol revision implemented by this framework. */
const MCPProtocolVersionLatestStable = MCPProtocolVersion::latestStable->value;
/** @var string The stateless MCP protocol revision, where every request carries its own version and the client's capabilities instead of negotiating them once. */
const MCPProtocolVersionStateless = MCPProtocolVersion::stateless->value;
/** @var string `_meta` key carrying the protocol version of a stateless request. */
const MCPProtocolVersionMetaKey = "io.modelcontextprotocol/protocolVersion";
/** @var string `_meta` key carrying the capabilities the client of a stateless request declares. */
const MCPClientCapabilitiesMetaKey = "io.modelcontextprotocol/clientCapabilities";
/** @var string `_meta` key carrying the name and version of the client of a stateless request. */
const MCPClientInfoMetaKey = "io.modelcontextprotocol/clientInfo";
/** @var string `_meta` key carrying the name and version of the server in a stateless result. */
const MCPServerInfoMetaKey = "io.modelcontextprotocol/serverInfo";
/** @var string Name of the directory under src/ where the app's MCP tool classes are discovered. */
const MCPToolsDirectory = "MCPTools";
/** @var string Name of the directory under src/ where the app's MCP resource classes are discovered. */
const MCPResourcesDirectory = "MCPResources";
/** @var string The media type of an MCP App's user interface, which a host renders in a sandboxed frame. */
const MCPAppMimeType = "text/html;profile=mcp-app";
/** @var string Response and request header carrying the Streamable HTTP session identifier. */
const MCPSessionHeader = "Mcp-Session-Id";
/** @var string Request header carrying the protocol version negotiated during initialization, or the one a stateless request states. */
const MCPProtocolVersionHeader = "MCP-Protocol-Version";
/** @var string Request header repeating the JSON-RPC method of a stateless request. */
const MCPMethodHeader = "Mcp-Method";
/** @var string Request header repeating the tool name or resource uri of a stateless request. */
const MCPNameHeader = "Mcp-Name";
/** @var string Environment variable key for the comma-separated list of browser origins allowed to reach the MCP endpoint. Requests without an `Origin` header are unaffected; MCP clients are not browsers and do not send one. */
const MCPAllowedOriginsKey = "MCP_ALLOWED_ORIGINS";
/** @var string Environment variable key for the idle lifetime of an MCP session, in seconds. */
const MCPSessionTTLKey = "MCP_SESSION_TTL";
/** @var int Default idle lifetime of an MCP session, in seconds, when the environment variable is not set. The TTL is refreshed on every request that carries the session, so only an abandoned session expires. */
const MCPSessionTTLDefault = 3600;
/** @var string Environment variable key for how long, in seconds, a client may reuse a cacheable stateless result such as `server/discover` or a listing. */
const MCPCacheTTLKey = "MCP_CACHE_TTL";
/** @var int Default lifetime of a cacheable stateless result, in seconds, when the environment variable is not set. */
const MCPCacheTTLDefault = 3600;
/** @var string Path of the MCP endpoint. */
const MCPEndpointPath = "/mcp";
/** @var string Environment variable key for the audience claim a token must carry to reach the MCP endpoint, and that keeps it from reaching any other. Leave unset to accept any audience. */
const MCPTokenAudienceKey = "MCP_TOKEN_AUDIENCE";
/** @var string Environment variable key for the bundle resource filename of the domain vocabulary used to localize the model schema. */
const MCPVocabularyFilenameKey = "MCP_VOCABULARY_FILENAME";
/** @var string Default bundle resource filename for the domain vocabulary when the environment variable is not set. */
const MCPVocabularyFilenameDefault = "mcp_vocabulary.json";
/** @var string Environment variable key for the bundle resource filename of the predicate examples included in the model schema guide. */
const MCPPredicateExamplesFilenameKey = "MCP_PREDICATE_EXAMPLES_FILENAME";
/** @var string Default bundle resource filename for the predicate examples when the environment variable is not set. */
const MCPPredicateExamplesFilenameDefault = "mcp_predicate_examples.json";
/** @var string Environment variable key for the bundle resource filename containing the MCP server instructions. */
const MCPInstructionsFilenameKey = "MCP_INSTRUCTIONS_FILENAME";
/** @var string Default bundle resource filename for the MCP server instructions when the environment variable is not set. */
const MCPInstructionsFilenameDefault = "mcp_instructions.txt";
/** @var string Conventional bundle resource filename for a chat agent's domain instructions. Pass it to `MCPInstructionsProvider`. */
const ChatInstructionsFilenameDefault = "chat_system_prompt.txt";
/** @var string Conventional bundle resource filename for a widget agent's domain instructions. Pass it to `MCPInstructionsProvider`. */
const WidgetInstructionsFilenameDefault = "widget_system_prompt.txt";
/** @var string Environment variable key for the MCP server display name returned during initialization. */
const MCPServerNameKey = "MCP_SERVER_NAME";
/** @var string Default MCP server display name when the environment variable is not set. */
const MCPServerNameDefault = "MCP Server";
/** @var string Environment variable key for the MCP server version returned during initialization. */
const MCPServerVersionKey = "MCP_SERVER_VERSION";
/** @var string Default MCP server version when the environment variable is not set. */
const MCPServerVersionDefault = "1.20.2";
/** @var string Tool argument carrying the values a write applies, as `create` and `update` read it. */
const MCPValuesArgumentKey = "values";
/** @var string Tool argument carrying the predicate a query or a history call is narrowed by. */
const MCPPredicateArgumentKey = "predicate";
/** @var string Environment variable key for the Tavily API key consumed by `Sabatier\Service\Search\TavilySearchProvider`; the application decides how it reads it. */
const WebSearchApiKey = "WEB_SEARCH_API_KEY";
/** @var string Environment variable key for the identifier of the `WebSearchProvider` the server uses to back `web_search`. */
const WebSearchProviderKey = "WEB_SEARCH_PROVIDER";
/** @var string Default `WebSearchProvider` identifier when the environment variable is not set. */
const WebSearchProviderDefault = "tavily";
