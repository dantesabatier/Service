<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Exception;
use ReflectionClass;
use Sabatier\CoreData\ManagedObject;
use Sabatier\Foundation\Set;

/**
 * Resource-level access rule read from a `#[Readable]` or `#[Writable]` attribute placed on a
 * managed object class. Unlike {@see FieldRule}, which gates a single field within an
 * already-authorized row, a resource rule gates the row as a whole.
 *
 * A class whose `#[Owner]` names another resource inherits the `own` scope of that resource's rule:
 * what hangs from a private row is as private as the row. Its roles and its condition are not inherited.
 *
 * @psalm-type RuleCache = ResourceRule|null
 *
 * @internal
 */
final class ResourceRule
{
    /** @var array<class-string, array<class-string, RuleCache>> */
    private static array $cache = [];

    public readonly bool $requiresOwner;

    /**
     * @param Set<string> $roles Role names allowed to access the resource. Empty means any role.
     * @param AuthorizationScope $scope Scope of the permission.
     * @param string|null $where Predicate format string gating the resource, resolved against the row with temporal substitution variables. Null means no attribute-based condition.
     * @param list<mixed> $arguments Positional arguments for the `$where` placeholders.
     */
    public function __construct(public readonly Set $roles, public readonly AuthorizationScope $scope, public readonly ?string $where = null, public readonly array $arguments = [])
    {
        $this->requiresOwner = $this->scope === AuthorizationScope::own;
    }

    /**
     * @param Set<string> $userRoles
     * @return bool
     */
    public function allowsRoles(Set $userRoles): bool
    {
        return $this->roles->isEmpty || !$this->roles->isDisjoint($userRoles);
    }

    /**
     * Resolves the resource rule declared on a managed object class for a given security attribute, or null when the class carries none.
     *
     * @param class-string<ManagedObject> $className
     * @param class-string<Writable|Readable> $attributeClass
     * @return ResourceRule|null
     * @throws Exception
     */
    public static function resolve(string $className, string $attributeClass): ?ResourceRule
    {
        if (array_key_exists($attributeClass, self::$cache[$className] ?? [])) {
            return self::$cache[$className][$attributeClass];
        }
        // Set before following the owner, so a chain that comes back to this class ends instead of recursing.
        self::$cache[$className][$attributeClass] = null;
        $rule = null;
        foreach (new ReflectionClass($className)->getAttributes($attributeClass) as $attribute) {
            /** @var Writable|Readable $securityAttribute */
            $securityAttribute = $attribute->newInstance();
            $rule = new ResourceRule(new Set($securityAttribute->by), $securityAttribute->scope, $securityAttribute->where, $securityAttribute->arguments);
        }
        if (!$rule?->requiresOwner && ($ownerClassName = OwnerResolver::getOwnerClassName($className)) && self::resolve($ownerClassName, $attributeClass)?->requiresOwner) {
            $rule = new ResourceRule($rule->roles ?? new Set(), AuthorizationScope::own, $rule?->where, $rule->arguments ?? []);
        }
        return self::$cache[$className][$attributeClass] = $rule;
    }
}
