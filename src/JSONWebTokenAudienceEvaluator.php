<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Override;
use Sabatier\Foundation\CompareOptions;
use function Sabatier\Foundation\string_is_equal;

/**
 * A token says who the caller is; the audience says which resource it was meant for. The binding holds both ways: the credential a user receives by signing in to the application does not reach MCP as a side effect, and the one handed to an MCP client does not reach the rest of the application, nor `/login` or `/refresh`, which would exchange it for a token without audience.
 *
 * Inert until `MCP_TOKEN_AUDIENCE` is set. Once set it is required outright, so the tokens that predate it stop reaching MCP.
 *
 * The path is compared whole, as the endpoint is resolved: `/mcp/Order` is served by the persistent space.
 *
 * @internal
 */
final readonly class JSONWebTokenAudienceEvaluator implements AuthenticationAccessEvaluator
{
    #[Override]
    public function evaluate(AccessEvaluationContext $context): bool
    {
        if (!($audience = (string)$context->environment[MCPTokenAudienceKey])) {
            return true;
        }
        $authentication = $context->authentication;
        if (!($authentication instanceof BearerAuthentication)) {
            return true;
        }
        return string_is_equal($context->request->url->path, MCPEndpointPath, CompareOptions::caseInsensitive) === ($authentication->token?->payload?->audience === $audience);
    }
}
