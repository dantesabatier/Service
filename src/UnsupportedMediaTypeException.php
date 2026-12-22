<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Sabatier\Foundation\Networking\HTTPStatusCode;

/**
 * Exception thrown when a request contains a media type not supported by the server.
 */
final class UnsupportedMediaTypeException extends InvalidRequestException
{
    /** @param string $message The reason the client reads, written for whoever has to correct the request. */
    public function __construct(string $message = "")
    {
        parent::__construct($message, HTTPStatusCode::unsupportedMediaType);
    }
}
