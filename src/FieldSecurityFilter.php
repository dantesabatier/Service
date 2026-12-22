<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Exception;
use ReflectionClass;
use ReflectionProperty;
use Sabatier\CoreData\ManagedObject;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;

/**
 * @psalm-type RulesCache = array<string, FieldRule>
 *
 * @internal
 */
final class FieldSecurityFilter
{
    /** @var array<class-string, array<class-string, RulesCache>> */
    private static array $metaCache = [];
    /** @var Set<string> */
    private readonly Set $userRoles;
    private OwnershipService $ownershipService {
        get => $this->ownershipService ??= new OwnershipService(new OwnerResolver($this->resource), $this->user);
    }

    /**
     * @param ManagedObject $resource
     * @param Authorizable $user
     * @param AccessConditionResolver|null $conditionResolver
     */
    public function __construct(private readonly ManagedObject $resource, private readonly Authorizable $user, private readonly ?AccessConditionResolver $conditionResolver = null)
    {
        $this->userRoles = $this->user->roles->map(fn(AuthorizableRole $role): string => $role->name);
    }

    /**
     * @param class-string<ManagedObject> $className
     * @param class-string<Writable|Readable> $attributeClass
     * @return RulesCache
     * @throws Exception
     */
    private static function getRules(string $className, string $attributeClass): array
    {
        if (isset(self::$metaCache[$className][$attributeClass])) {
            return self::$metaCache[$className][$attributeClass];
        }
        $rules = [];
        $reflection = new ReflectionClass($className);
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            foreach ($property->getAttributes($attributeClass) as $attribute) {
                /** @var Writable|Readable $securityAttribute */
                $securityAttribute = $attribute->newInstance();
                $rules[$property->getName()] = new FieldRule(new Set($securityAttribute->by), $securityAttribute->scope, $securityAttribute->where, $securityAttribute->arguments);
            }
        }
        self::$metaCache[$className] ??= [];
        return self::$metaCache[$className][$attributeClass] = $rules;
    }

    /**
     * Resolves the rule a security attribute declares for a single field of a class, without an
     * instance to evaluate it against. Returns null when the field carries no such attribute.
     *
     * This is the class-level counterpart to the instance filtering below, for callers that never
     * materialize a row — an aggregate reads a column straight out of the database.
     *
     * @param class-string<ManagedObject> $className
     * @param class-string<Writable|Readable> $attributeClass
     * @param string $fieldName
     * @return FieldRule|null
     * @throws Exception
     */
    public static function rule(string $className, string $attributeClass, string $fieldName): ?FieldRule
    {
        return self::getRules($className, $attributeClass)[$fieldName] ?? null;
    }

    /**
     * @param class-string<Writable|Readable> $attributeClass
     * @param Dictionary<mixed> $data
     * @return Dictionary<mixed>
     * @throws Exception
     */
    private function filterByAttribute(string $attributeClass, Dictionary $data): Dictionary
    {
        $rules = self::getRules($this->resource::class, $attributeClass);
        if ($rules === []) {
            return $data;
        }
        /** @var Set<string> $restrictedFields */
        $restrictedFields = new Set();
        $isOwnerResolved = false;
        $isOwner = false;
        foreach ($rules as $fieldName => $rule) {
            if (!$data->offsetExists($fieldName)) {
                continue;
            }
            if (!$rule->allowsRoles($this->userRoles)) {
                if ($rule->requiresOwner) {
                    if (!$isOwnerResolved) {
                        $isOwner = $this->ownershipService->isOwner;
                        $isOwnerResolved = true;
                    }
                    if ($isOwner) {
                        continue;
                    }
                }
                $restrictedFields->insert($fieldName);
                continue;
            }
            if ($rule->where !== null && !$this->conditionResolver?->evaluate($rule->where, $rule->arguments, $this->resource)) {
                $restrictedFields->insert($fieldName);
            }
        }
        if ($restrictedFields->isEmpty) {
            return $data;
        }
        return $data->filter(fn(mixed $v, string $key): bool => !$restrictedFields->containsElement($key));
    }

    /**
     * @param Dictionary<mixed> $data
     * @return Dictionary<mixed>
     * @throws Exception
     */
    public function filterRead(Dictionary $data): Dictionary
    {
        return $this->filterByAttribute(Readable::class, $data);
    }

    /**
     * @param Dictionary<mixed> $data
     * @return Dictionary<mixed>
     * @throws Exception
     */
    public function filterWrite(Dictionary $data): Dictionary
    {
        return $this->filterByAttribute(Writable::class, $data);
    }
}
