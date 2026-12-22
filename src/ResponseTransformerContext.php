<?php

declare(strict_types=1);

namespace Sabatier\Service;

/**
 * A value object that carries optional contextual dependencies for response transformers.
 *
 * ResponseTransformerContext is the second parameter of every ResponseTransformer constructor,
 * allowing all transformers — both pipeline and manually-wired — to share a single, consistent
 * constructor contract: __construct(Response $response, ResponseTransformerContext $context).
 *
 * The pipeline always instantiates transformers with the default empty context.
 * Transformers that are wired manually (e.g., ConditionalGetTransformer, CORSResponseTransformer)
 * receive a populated context with the dependencies they need.
 *
 * Adding context to a new transformer type only requires adding a nullable property here;
 * no existing constructor signatures need to change.
 */
final readonly class ResponseTransformerContext
{
    /**
     * @param Request|null $request The request being answered, or `null` outside one.
     * @param HTTPCachePolicy|null $cachePolicy The cache policy applied to the response, or `null` when none applies.
     * @param CORSPolicy|null $corsPolicy The CORS policy applied to the response, or `null` when none applies.
     * @param SecurityHeadersPolicy|null $securityHeadersPolicy The security headers policy applied to the response, or `null` when none applies.
     * @param RateLimitInfo|null $rateLimitInfo The state of the caller's allowance, or `null` when the request was not counted.
     * @param StaticResourceDisposition|null $staticResourceDisposition How the static file is served, or `null` when the response is not one.
     * @param string|null $mcpSessionIdentifier The MCP session to announce, or `null` when there is none.
     * @param RefreshTokenCookie|null $refreshTokenCookie The refresh token cookie to write, or `null` to leave it alone.
     */
    public function __construct(public ?Request $request = null, public ?HTTPCachePolicy $cachePolicy = null, public ?CORSPolicy $corsPolicy = null, public ?SecurityHeadersPolicy $securityHeadersPolicy = null, public ?RateLimitInfo $rateLimitInfo = null, public ?StaticResourceDisposition $staticResourceDisposition = null, public ?string $mcpSessionIdentifier = null, public ?RefreshTokenCookie $refreshTokenCookie = null)
    {
    }
}
