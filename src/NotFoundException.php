<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Sabatier\Foundation\Networking\HTTPStatusCode;

/**
 * Exception thrown when a requested resource could not be found.
 *
 * Use this exception to signal when a resource, such as a file, database entry, or API endpoint, is missing or unavailable.
 */
final class NotFoundException extends InvalidRequestException
{
    /** @param string $message The reason the client reads, written for whoever has to correct the request. */
    public function __construct(string $message = "")
    {
        parent::__construct($message, HTTPStatusCode::notFound);
    }
}
