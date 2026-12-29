<?php

declare(strict_types=1);

namespace Sabatier\Service;

/** @var string Path of the document that names the authorization server of the MCP endpoint (RFC 9728). */
const OAuthProtectedResourceMetadataPath = "/.well-known/oauth-protected-resource";
/** @var string Path of the document that describes the authorization server (RFC 8414). */
const OAuthAuthorizationServerMetadataPath = "/.well-known/oauth-authorization-server";
/** @var string Path where a user signs in and grants access to a client. */
const OAuthAuthorizationEndpointPath = "/authorize";
/** @var string Path where a client exchanges a code or a refresh token. */
const OAuthTokenEndpointPath = "/token";
/** @var string Path where a client gives up a token (RFC 7009). */
const OAuthRevocationEndpointPath = "/revoke";
/** @var string Path where a user sees and ends the connections of their own account. */
const OAuthConnectionsEndpointPath = "/connections";
/** @var string Environment key that turns the connection through OAuth on or off. */
const MCPOAuthEnabledKey = "MCP_OAUTH_ENABLED";
/** @var bool Whether clients may connect through OAuth when the environment does not say. */
const MCPOAuthEnabledDefault = true;
/** @var string Environment key with the hosts whose applications may connect through OAuth, separated by commas. */
const MCPOAuthClientHostsKey = "MCP_OAUTH_CLIENT_HOSTS";
/** @var string Hosts accepted when none are configured: those of Claude, ChatGPT and OpenCode. */
const MCPOAuthClientHostsDefault = "claude.ai,chatgpt.com,opencode.ai";
/** @var int Seconds during which a client can exchange an authorization code. */
const OAuthAuthorizationCodeTTL = 60;
/** @var int Seconds a client stays connected without renewing its access. */
const OAuthGrantTTL = 2592000;
/** @var int Seconds a refresh token already replaced is still accepted, for a client that never received the answer or renewed twice at once. */
const OAuthRefreshTokenGraceTTL = 30;
