<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

/**
 * What an authorization code is exchanged for, and what the client must present to do it.
 *
 * @see OAuthStore
 */
final readonly class OAuthAuthorizationCode
{
    /**
     * @param OAuthGrant $grant The access the user gave the client.
     * @param string $redirectURI The address the code was sent to, as the client wrote it, since it is compared literally.
     * @param string $codeChallenge The S256 challenge whose verifier the client must present.
     */
    public function __construct(public OAuthGrant $grant, public string $redirectURI, public string $codeChallenge)
    {
    }
}
