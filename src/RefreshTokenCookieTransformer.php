<?php

declare(strict_types=1);

namespace Sabatier\Service;

/**
 * Writes the `Set-Cookie` header that stores, renews or clears the refresh token.
 *
 * The cookie is produced by the action and reaches this transformer through the context. A
 * response whose context carries none passes through untouched.
 *
 * @see RefreshTokenCookie
 */
final class RefreshTokenCookieTransformer extends ResponseTransformer
{
    /**
     * @param Response $response The response to transform.
     * @param ResponseTransformerContext $context The request and the active policies the transformation reads.
     */
    public function __construct(Response $response, ResponseTransformerContext $context = new ResponseTransformerContext())
    {
        if ($cookie = $context->refreshTokenCookie) {
            $headers = $response->allHeaderFields;
            $headers["Set-Cookie"] = $cookie->headerValue();
        }
        parent::__construct($response, $context);
    }
}
