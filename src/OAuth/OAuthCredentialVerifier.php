<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Exception;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\Service\Authorizable;
use Sabatier\Service\AuthenticationService;

/** @internal */
final readonly class OAuthCredentialVerifier
{
    /** @var string The hash of a discarded random password. Verifying against it costs what a real one does, so the time of the answer does not tell whether the username exists. */
    private const string unknownUserPassword = "$2y$12\$uXEVCWzvPlEztxQG4itqu.uQgF18I/enN6cMfb1urP8oCkc0PTPWq";

    /**
     * @param AuthenticationService $authenticationService
     * @param ManagedObjectContext $managedObjectContext
     */
    public function __construct(private AuthenticationService $authenticationService, private ManagedObjectContext $managedObjectContext)
    {
    }

    /**
     * @param string $username
     * @param string $password
     * @return Authorizable|null
     * @throws Exception
     */
    public function user(string $username, string $password): ?Authorizable
    {
        $user = $username === "" ? null : $this->authenticationService->find($username, null, $this->managedObjectContext);
        $isPasswordValid = password_verify($password, $user?->password ?: self::unknownUserPassword);
        return $user && $isPasswordValid && (string)$user->password !== "" && $user->isEnabled ? $user : null;
    }

    /**
     * @param OAuthGrant $grant
     * @return Authorizable|null
     * @throws Exception
     */
    public function grantor(OAuthGrant $grant): ?Authorizable
    {
        $user = $this->authenticationService->find($grant->subject, null, $this->managedObjectContext);
        return $user && $user->isEnabled && hash_equals($grant->credentialFingerprint, self::fingerprint($user)) ? $user : null;
    }

    public static function fingerprint(Authorizable $user): string
    {
        return hash("sha256", "oauth:$user->password");
    }
}
