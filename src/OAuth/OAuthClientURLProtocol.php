<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Override;
use Sabatier\Foundation\Networking\HTTPURLProtocol;
use Sabatier\Foundation\Networking\HTTPURLResponse;
use Sabatier\Foundation\Networking\URLRequest;

/**
 * Takes a redirection as the answer: following one would send this server to an address nobody allowed.
 *
 * @internal
 */
final class OAuthClientURLProtocol extends HTTPURLProtocol
{
    #[Override]
    public function redirectRequest(URLRequest $request, HTTPURLResponse $response): ?URLRequest
    {
        return null;
    }
}
