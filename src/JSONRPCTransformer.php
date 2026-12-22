<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Error;

/** Wraps the response body in a JSON-RPC 2.0 envelope, as its `result` or, when it is an `Error`, as its `error`. */
final class JSONRPCTransformer extends ResponseTransformer
{
    /**
     * @param Response $response The response to transform.
     * @param ResponseTransformerContext $context The request and the active policies the transformation reads.
     */
    public function __construct(Response $response, ResponseTransformerContext $context = new ResponseTransformerContext())
    {
        $body = $response->body;
        $error = $body instanceof Error ? $body : null;
        $response->body = new Dictionary(["jsonrpc" => "2.0", "id" => $context->request?->parameters?->valueForKey("id"), "result" => $error ? null : $body, "error" => $error ?: null]);
        parent::__construct($response, $context);
    }
}
