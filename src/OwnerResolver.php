<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Exception;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Sabatier\CoreData\ManagedObject;

/** @internal */
final class OwnerResolver
{
    /** @var array<class-string, ?string> */
    private static array $ownerFieldCache = [];
    /** @var array<class-string, ?class-string<ManagedObject>> */
    private static array $ownerClassCache = [];
    /** @var array<class-string, ?string> */
    private static array $ownerKeyPathCache = [];
    private bool $isOwnerResolved = false;
    public ?Authorizable $owner {
        /**
         * @throws Exception
         */
        get {
            if ($this->isOwnerResolved) {
                return $this->owner;
            }
            $this->isOwnerResolved = true;
            // A user who names no owner is their own: with none, an `own` scope would let anybody write the account.
            $value = ($keyPath = self::getOwnerKeyPath($this->resource::class)) ? $this->resource->valueForKeyPath($keyPath) : $this->resource;
            return $this->owner = $value instanceof Authorizable ? $value : null;
        }
    }

    /** @param ManagedObject $resource */
    public function __construct(private readonly ManagedObject $resource)
    {
    }

    /**
     * @param class-string $className
     * @return string|null
     * @throws Exception
     */
    public static function getOwnerFieldName(string $className): ?string
    {
        if (array_key_exists($className, self::$ownerFieldCache)) {
            return self::$ownerFieldCache[$className];
        }
        $reflection = new ReflectionClass($className);
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getAttributes(Owner::class) !== []) {
                return self::$ownerFieldCache[$className] = $property->getName();
            }
        }
        return self::$ownerFieldCache[$className] = null;
    }

    /**
     * Returns the class an `#[Owner]` relationship delegates ownership to, or null when the field holds the owner itself.
     *
     * @param class-string $className
     * @return class-string<ManagedObject>|null
     * @throws Exception
     */
    public static function getOwnerClassName(string $className): ?string
    {
        if (array_key_exists($className, self::$ownerClassCache)) {
            return self::$ownerClassCache[$className];
        }
        $fieldName = self::getOwnerFieldName($className);
        $type = $fieldName === null ? null : new ReflectionProperty($className, $fieldName)->getType();
        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : "";
        return self::$ownerClassCache[$className] = is_subclass_of($typeName, ManagedObject::class) && !is_subclass_of($typeName, Authorizable::class) ? $typeName : null;
    }

    /**
     * Returns the key path from a resource to its owner, following each `#[Owner]` that names another resource until one names the user.
     *
     * Null when the class declares no owner, or when the chain never reaches one.
     *
     * @param class-string $className
     * @return string|null
     * @throws Exception
     */
    public static function getOwnerKeyPath(string $className): ?string
    {
        if (array_key_exists($className, self::$ownerKeyPathCache)) {
            return self::$ownerKeyPathCache[$className];
        }
        // Set before following the chain, so one that comes back to this class ends instead of recursing.
        self::$ownerKeyPathCache[$className] = null;
        if (!($fieldName = self::getOwnerFieldName($className)) || !($ownerClassName = self::getOwnerClassName($className))) {
            return self::$ownerKeyPathCache[$className] = $fieldName;
        }
        $remainder = self::getOwnerKeyPath($ownerClassName);
        return self::$ownerKeyPathCache[$className] = $remainder === null ? null : "$fieldName.$remainder";
    }
}
