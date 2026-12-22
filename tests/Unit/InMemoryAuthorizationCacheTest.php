<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\UUID;
use Sabatier\Service\AuthorizationScope;
use Sabatier\Service\AuthorizationType;
use Sabatier\Service\Authorizable;
use Sabatier\Service\CachedAuthorization;
use Sabatier\Service\InMemoryAuthorizationCache;

final class InMemoryAuthorizationCacheTest extends TestCase
{
    /** @var ArrayClass<Authorizable> */
    private ArrayClass $usersToClean {
        get => $this->usersToClean ??= new ArrayClass();
    }

    #[Override]
    protected function tearDown(): void
    {
        $cache = new InMemoryAuthorizationCache();
        $this->usersToClean->forEach($cache->invalidateAuthorizable(...));
    }

    private function makeUser(string $username): Authorizable
    {
        $user = new class($username) implements Authorizable {
            public string $username { get => $this->_username; }
            public ?string $password { get => null; }
            public bool $isEnabled { get => true; }
            public int $refreshTokenVersion { get => 1; set {} }
            public Set $roles { get => new Set(); }

            /** @param string $_username */
            public function __construct(private readonly string $_username) {}
            #[Override]
            public function isEqual(mixed $other): bool { return $this === $other; }
            #[Override]
            public static function defaultRepresentation(): Dictionary { return new Dictionary(); }
        };
        $this->usersToClean->append($user);
        return $user;
    }

    /**
     * @param string ...$names
     * @return ArrayClass<CachedAuthorization>
     */
    private function makeAuthorizations(string ...$names): ArrayClass
    {
        return new ArrayClass($names)->map(fn(string $name): CachedAuthorization => new CachedAuthorization($name, AuthorizationType::read, AuthorizationScope::all));
    }

    #[Test]
    public function returnsNullForUnknownUser(): void
    {
        $cache = new InMemoryAuthorizationCache();
        $this->assertNull($cache->getAuthorizableAuthorizations($this->makeUser(new UUID()->uuidString)));
    }

    #[Test]
    public function getReturnsAuthorizationsAfterSet(): void
    {
        $cache = new InMemoryAuthorizationCache();
        $user = $this->makeUser("alice");
        $authorizations = $this->makeAuthorizations("posts", "comments");
        $cache->setAuthorizableAuthorizations($user, $authorizations);
        $this->assertSame($authorizations, $cache->getAuthorizableAuthorizations($user));
    }

    #[Test]
    public function getReturnsNullAfterInvalidate(): void
    {
        $cache = new InMemoryAuthorizationCache();
        $user = $this->makeUser("bob");
        $cache->setAuthorizableAuthorizations($user, $this->makeAuthorizations("posts"));
        $cache->invalidateAuthorizable($user);
        $this->assertNull($cache->getAuthorizableAuthorizations($user));
    }

    #[Test]
    public function invalidatingUnknownUserDoesNotThrow(): void
    {
        $cache = new InMemoryAuthorizationCache();
        $cache->invalidateAuthorizable($this->makeUser(new UUID()->uuidString));
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function usersAreKeyedByUsername(): void
    {
        $cache = new InMemoryAuthorizationCache();
        $alice = $this->makeUser("alice-iso");
        $bob = $this->makeUser("bob-iso");
        $aliceAuth = $this->makeAuthorizations("posts");
        $bobAuth = $this->makeAuthorizations("users");
        $cache->setAuthorizableAuthorizations($alice, $aliceAuth);
        $cache->setAuthorizableAuthorizations($bob, $bobAuth);
        $this->assertSame($aliceAuth, $cache->getAuthorizableAuthorizations($alice));
        $this->assertSame($bobAuth, $cache->getAuthorizableAuthorizations($bob));
    }

    #[Test]
    public function invalidatingOneUserDoesNotAffectAnother(): void
    {
        $cache = new InMemoryAuthorizationCache();
        $alice = $this->makeUser("alice-inv");
        $bob = $this->makeUser("bob-inv");
        $bobAuth = $this->makeAuthorizations("users");
        $cache->setAuthorizableAuthorizations($alice, $this->makeAuthorizations("posts"));
        $cache->setAuthorizableAuthorizations($bob, $bobAuth);
        $cache->invalidateAuthorizable($alice);
        $this->assertNull($cache->getAuthorizableAuthorizations($alice));
        $this->assertSame($bobAuth, $cache->getAuthorizableAuthorizations($bob));
    }

    #[Test]
    public function setOverwritesExistingEntry(): void
    {
        $cache = new InMemoryAuthorizationCache();
        $user = $this->makeUser("carol");
        $cache->setAuthorizableAuthorizations($user, $this->makeAuthorizations("posts"));
        $updated = $this->makeAuthorizations("posts", "users", "comments");
        $cache->setAuthorizableAuthorizations($user, $updated);
        $this->assertSame($updated, $cache->getAuthorizableAuthorizations($user));
    }

    #[Test]
    public function twoInstancesShareTheSameStorage(): void
    {
        $user = $this->makeUser("dave");
        $authorizations = $this->makeAuthorizations("reports");
        new InMemoryAuthorizationCache()->setAuthorizableAuthorizations($user, $authorizations);
        $this->assertSame($authorizations, new InMemoryAuthorizationCache()->getAuthorizableAuthorizations($user));
    }
}
