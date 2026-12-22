<?php

declare(strict_types=1);

namespace Sabatier\Service;

/**
 * A lightweight value object representing a cached authorization entry.
 *
 * Used exclusively by persistent `AuthorizationCache` implementations (APCu, Redis, Memcached)
 * as the serialized form. Stores only the three scalars needed to evaluate authorization,
 * decoupling the cache from the `ManagedObject` that originally provided the data.
 *
 * @see Authorization
 * @see AuthorizationService
 */
final readonly class CachedAuthorization implements Authorization
{
    /**
     * @param string $name The name of the resource it grants.
     * @param AuthorizationType $type The action it grants.
     * @param AuthorizationScope $scope The rows it reaches.
     */
    public function __construct(public string $name, public AuthorizationType $type, public AuthorizationScope $scope)
    {
    }
}
