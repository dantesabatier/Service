<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Exception;

/**
 * A client decides what to do next by the code of the error, which RFC 6749 fixes: `invalid_grant` is what makes it ask the user to connect again.
 *
 * @internal
 */
final class OAuthTokenException extends Exception
{
    /**
     * @param string $error
     * @param string $message
     */
    public function __construct(public readonly string $error, string $message)
    {
        parent::__construct($message);
    }
}
