<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Exception;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Service\AccessEvaluatorChain;
use Sabatier\Service\Action;
use Sabatier\Service\Application;
use Sabatier\Service\Authorizable;
use Sabatier\Service\AuthorizationAccessEvaluator;
use Sabatier\Service\BadRequestException;
use Sabatier\Service\Endpoint;
use Sabatier\Service\JSONTransformer;
use Sabatier\Service\NoCacheHeaderTransformer;
use Sabatier\Service\NotFoundException;
use Sabatier\Service\UnauthorizedException;
use function Sabatier\Foundation\localized_string;
use const Sabatier\Service\OAuthConnectionsEndpointPath;

/** @internal */
#[Endpoint(OAuthConnectionsEndpointPath, [JSONTransformer::class, NoCacheHeaderTransformer::class])]
final class ConnectionsResponder extends OAuthResponder
{
    /** @var ArrayClass<string> */
    #[Override]
    protected ArrayClass $allowedMethods {
        get => new ArrayClass([HTTPRequestMethod::get, HTTPRequestMethod::delete]);
    }
    /** @var bool The connections are the user's own, so being signed in is enough: no role has to grant them. The permission is the last thing the chain checks. */
    #[Override]
    public bool $isProtectedContentAvailable {
        get {
            if (isset($this->isProtectedContentAvailable)) {
                return $this->isProtectedContentAvailable;
            }
            $authenticationManager = Application::shared()->authenticationManager;
            $accessEvaluator = $authenticationManager->accessEvaluator;
            return $this->isProtectedContentAvailable = $authenticationManager->isProtectedContentAvailable || ($accessEvaluator instanceof AccessEvaluatorChain && $accessEvaluator->failedEvaluator instanceof AuthorizationAccessEvaluator);
        }
    }
    #[Override]
    protected mixed $data {
        get => $this->data ??= $this->grants->map(fn(OAuthGrant $grant, string $identifier): Dictionary => new Dictionary(["identifier" => $identifier, "name" => $grant->clientName, "client" => $grant->clientIdentifier, "date" => $grant->date]));
    }
    /** @var Authorizable An application may open every endpoint with its access policy, and this one would still have no one to answer about. */
    private Authorizable $user {
        get => $this->user ??= ($this->isProtectedContentAvailable ? Application::shared()->authenticationManager->authentication->authenticatedUser : null) ?? throw new UnauthorizedException();
    }
    private OAuthStore $store {
        get => $this->store ??= Application::shared()->oauthStore;
    }
    /** @var Dictionary<OAuthGrant> A change of password ends a connection, but its grant stays in the store until the client tries to renew it. */
    private Dictionary $grants {
        get => $this->grants ??= $this->store->grants($this->user->username)->filter(fn(OAuthGrant $grant): bool => hash_equals(OAuthCredentialVerifier::fingerprint($this->user), $grant->credentialFingerprint));
    }

    /** @throws Exception */
    #[Action(HTTPRequestMethod::delete, OAuthConnectionsEndpointPath, [JSONTransformer::class, NoCacheHeaderTransformer::class])]
    public function disconnect(): void
    {
        $grants = $this->grants;
        $identifier = $this->request->parameters["identifier"];
        is_string($identifier) && $identifier !== "" ?: throw new BadRequestException(localized_string("The request is missing the identifier of the connection."));
        $grants->offsetExists($identifier) ?: throw new NotFoundException(localized_string("The connection does not exist or has already ended."));
        $this->store->removeGrant($identifier);
        $grants->removeValueForKey($identifier);
    }
}
