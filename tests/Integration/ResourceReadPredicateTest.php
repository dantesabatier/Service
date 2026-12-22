<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Exception;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\CoreData\ManagedObject;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\Predicates\ComparisonPredicate;
use Sabatier\Foundation\Predicates\CompoundPredicate;
use Sabatier\Foundation\Predicates\ExpressionType;
use Sabatier\Service\AccessConditionResolver;
use Sabatier\Service\Authorizable;
use Sabatier\Service\AuthorizableRole;
use Sabatier\Service\AuthorizationContext;
use Sabatier\Service\AuthorizationScope;
use Sabatier\Service\FieldLevelSecurityPolicy;
use Sabatier\Service\Owner;
use Sabatier\Service\Readable;

#[Readable(where: "day == \$TODAY")]
final class TodayGuardedResourceFixture extends ManagedObject
{
}

#[Readable(where: "\$REMOTE_ADDRESS == %@", arguments: ["127.0.0.1"])]
final class RemoteAddressGuardedResourceFixture extends ManagedObject
{
}

#[Readable]
final class BareReadableResourceFixture extends ManagedObject
{
}

final class UnguardedResourceFixture extends ManagedObject
{
}

#[Readable(["Finance"])]
final class RoleGuardedResourceFixture extends ManagedObject
{
}

#[Readable(["Finance"], where: "day == \$TODAY")]
final class RoleAndConditionGuardedResourceFixture extends ManagedObject
{
}

#[Readable(["Finance"], AuthorizationScope::own)]
final class OwnScopedResourceFixture extends ManagedObject
{
    #[Owner]
    public ?Authorizable $createdBy = null;
}

#[Readable(["Finance"], AuthorizationScope::own)]
final class OwnScopedWithoutOwnerFieldResourceFixture extends ManagedObject
{
}

#[Readable(["Finance"], AuthorizationScope::own, where: "day == \$TODAY")]
final class OwnScopedAndConditionResourceFixture extends ManagedObject
{
    #[Owner]
    public ?Authorizable $createdBy = null;
}

#[Readable(scope: AuthorizationScope::own)]
final class OwnScopedAnyRoleResourceFixture extends ManagedObject
{
    #[Owner]
    public ?Authorizable $createdBy = null;
}

final class ResourceReadPredicateTest extends TestCase
{
    private function makePolicy(bool $securityEnabled, string ...$roleNames): FieldLevelSecurityPolicy
    {
        $user = $roleNames === [] ? null : $this->makeUser(...$roleNames);
        return new FieldLevelSecurityPolicy(new AuthorizationContext($user, new ArrayClass(), $securityEnabled));
    }

    private function makeRole(string $name): AuthorizableRole
    {
        return new class($name) implements AuthorizableRole {
            public string $name { get => $this->roleName; }
            public Set $authorizations { get => new Set(); }

            /** @param string $roleName */
            public function __construct(private readonly string $roleName) {}
        };
    }

    private function makeUser(string ...$roleNames): Authorizable
    {
        $roles = new Set($roleNames)->map(fn(string $name): AuthorizableRole => $this->makeRole($name));
        return new class($roles) implements Authorizable {
            public string $username { get => "user"; }
            public ?string $password { get => null; }
            public bool $isEnabled { get => true; }
            public int $refreshTokenVersion { get => 1; set {} }
            public Set $roles { get => $this->userRoles; }

            /** @param Set<AuthorizableRole> $userRoles */
            public function __construct(private readonly Set $userRoles) {}
            #[Override]
            public function isEqual(mixed $other): bool { return $this === $other; }
            #[Override]
            public static function defaultRepresentation(): Dictionary { return new Dictionary(); }
        };
    }

    /** @throws Exception */
    #[Test]
    public function resolvesWherePredicateFromClassReadable(): void
    {
        $predicate = $this->makePolicy(true)->resourceReadPredicate(TodayGuardedResourceFixture::class);
        $this->assertInstanceOf(ComparisonPredicate::class, $predicate);
        $this->assertSame("day", $predicate->leftExpression->keyPath);
        $this->assertSame(new AccessConditionResolver()->variables["\$TODAY"], $predicate->rightExpression->constantValue, "the fetch reaches SQL, so the variable is bound before it leaves");
    }

    /** @throws Exception */
    #[Test]
    public function bindsRemoteAddressBeforeTheFetch(): void
    {
        $predicate = $this->makePolicy(true)->resourceReadPredicate(RemoteAddressGuardedResourceFixture::class);
        $this->assertInstanceOf(ComparisonPredicate::class, $predicate);
        $this->assertSame(ExpressionType::constantValue, $predicate->leftExpression->expressionType, "an unbound variable would reach SQL as a column name");
    }

    /** @throws Exception */
    #[Test]
    public function returnsNullWhenReadableHasNoWhere(): void
    {
        $this->assertNull($this->makePolicy(true)->resourceReadPredicate(BareReadableResourceFixture::class));
    }

    /** @throws Exception */
    #[Test]
    public function returnsNullWhenClassCarriesNoReadable(): void
    {
        $this->assertNull($this->makePolicy(true)->resourceReadPredicate(UnguardedResourceFixture::class));
    }

    /** @throws Exception */
    #[Test]
    public function returnsNullWhenSecurityDisabled(): void
    {
        $this->assertNull($this->makePolicy(false)->resourceReadPredicate(TodayGuardedResourceFixture::class));
    }

    /** @throws Exception */
    #[Test]
    public function returnsNullWhenSubjectHoldsTheRequiredRole(): void
    {
        $this->assertNull($this->makePolicy(true, "Finance")->resourceReadPredicate(RoleGuardedResourceFixture::class), "a role the rule admits has nothing to narrow");
    }

    /** @throws Exception */
    #[Test]
    public function narrowsToNoRowsWhenSubjectLacksTheRequiredRole(): void
    {
        $predicate = $this->makePolicy(true, "Sales")->resourceReadPredicate(RoleGuardedResourceFixture::class);
        $this->assertNotNull($predicate);
        $this->assertSame("FALSEPREDICATE", $predicate->predicateFormat, "a role the rule excludes reads no rows at all");
    }

    /** @throws Exception */
    #[Test]
    public function narrowsToNoRowsWhenSubjectIsUnauthenticated(): void
    {
        $predicate = $this->makePolicy(true)->resourceReadPredicate(RoleGuardedResourceFixture::class);
        $this->assertNotNull($predicate);
        $this->assertSame("FALSEPREDICATE", $predicate->predicateFormat, "an unauthenticated subject holds no roles and so is excluded");
    }

    /** @throws Exception */
    #[Test]
    public function excludedRoleTakesPrecedenceOverTheCondition(): void
    {
        $predicate = $this->makePolicy(true, "Sales")->resourceReadPredicate(RoleAndConditionGuardedResourceFixture::class);
        $this->assertNotNull($predicate);
        $this->assertSame("FALSEPREDICATE", $predicate->predicateFormat, "the condition never widens what the roles already denied");
    }

    /** @throws Exception */
    #[Test]
    public function admittedRoleStillHonoursTheCondition(): void
    {
        $predicate = $this->makePolicy(true, "Finance")->resourceReadPredicate(RoleAndConditionGuardedResourceFixture::class);
        $this->assertNotNull($predicate);
        $this->assertInstanceOf(ComparisonPredicate::class, $predicate, "an admitted role is still narrowed by the rule's condition");
        $this->assertSame("day", $predicate->leftExpression->keyPath);
    }

    /** @throws Exception */
    #[Test]
    public function ownScopeNarrowsToTheSubjectsOwnRows(): void
    {
        $predicate = $this->makePolicy(true, "Finance")->resourceReadPredicate(OwnScopedResourceFixture::class);
        $this->assertInstanceOf(ComparisonPredicate::class, $predicate, "an own-scoped rule compares the #[Owner] field against the subject");
        $this->assertSame("createdBy", $predicate->leftExpression->keyPath);
    }

    /** @throws Exception */
    #[Test]
    public function ownScopeNarrowsToNoRowsWithoutAnOwnerField(): void
    {
        $predicate = $this->makePolicy(true, "Finance")->resourceReadPredicate(OwnScopedWithoutOwnerFieldResourceFixture::class);
        $this->assertNotNull($predicate);
        $this->assertSame("FALSEPREDICATE", $predicate->predicateFormat, "a scope that cannot be expressed closes rather than opens");
    }

    /** @throws Exception */
    #[Test]
    public function ownScopeNarrowsToNoRowsWhenUnauthenticated(): void
    {
        $predicate = $this->makePolicy(true)->resourceReadPredicate(OwnScopedAnyRoleResourceFixture::class);
        $this->assertNotNull($predicate);
        $this->assertSame("FALSEPREDICATE", $predicate->predicateFormat, "a rule any role satisfies still has no own rows without a subject to compare against");
    }

    /** @throws Exception */
    #[Test]
    public function ownScopeCombinesWithTheCondition(): void
    {
        $predicate = $this->makePolicy(true, "Finance")->resourceReadPredicate(OwnScopedAndConditionResourceFixture::class);
        $this->assertInstanceOf(CompoundPredicate::class, $predicate, "a rule declaring both a condition and own scope applies both");
        $this->assertCount(2, $predicate->subpredicates);
    }
}
