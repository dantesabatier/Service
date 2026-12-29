<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Sabatier\Foundation\Date;

/**
 * The access a user gave a client, which lasts while the client keeps renewing it.
 *
 * @see OAuthStore
 */
final class OAuthGrant
{
    /** @var string The name the client gives itself. Declared with a value, as the date is, because a grant stored by an earlier version carries neither. */
    private(set) string $clientName = "";
    /** @var Date|null When the user gave access, or null when it was not recorded. */
    private(set) ?Date $date = null;

    /**
     * @param string $clientIdentifier The address that identifies the client.
     * @param string $subject The username of the user who gave access.
     * @param string $credentialFingerprint A hash that changes with the password of the user, and ends the access when it does.
     * @param string $resource The resource the tokens issued to the client open.
     * @param string $clientName The name the client gives itself.
     * @param Date|null $date When the user gave access.
     */
    public function __construct(public readonly string $clientIdentifier, public readonly string $subject, public readonly string $credentialFingerprint, public readonly string $resource, string $clientName = "", ?Date $date = null)
    {
        $this->clientName = $clientName;
        $this->date = $date;
    }
}
