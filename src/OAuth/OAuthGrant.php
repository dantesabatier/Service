<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

/**
 * The access a user gave a client, which lasts while the client keeps renewing it.
 *
 * @see OAuthStore
 */
final readonly class OAuthGrant
{
    /**
     * @param string $clientIdentifier The address that identifies the client.
     * @param string $subject The username of the user who gave access.
     * @param string $credentialFingerprint A hash that changes with the password of the user, and ends the access when it does.
     * @param string $resource The resource the tokens issued to the client open.
     */
    public function __construct(public string $clientIdentifier, public string $subject, public string $credentialFingerprint, public string $resource)
    {
    }
}
