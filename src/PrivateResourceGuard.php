<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service;

use Exception;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\ExpressionDescription;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectID;
use Sabatier\CoreData\PropertyDescription;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Collection;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Nil;
use Sabatier\Foundation\Number;
use Sabatier\Foundation\Predicates\ComparisonPredicate;
use Sabatier\Foundation\Predicates\CompoundPredicate;
use Sabatier\Foundation\Predicates\Expression;
use Sabatier\Foundation\Predicates\PredicateVisitorFlags;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\SortDescriptor;
use function Sabatier\Foundation\localized_string;
use const Sabatier\CoreData\ManagedObjectEntityNameKey;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;

/**
 * Keeps the rows of a private resource — one whose rule is scoped to `own`, declared or inherited through `#[Owner]` — out of reach when a request arrives at them through another entity.
 *
 * {@see FieldSecurityPolicy::applyReadScope()} narrows the entity a request names. A relationship leads to the same rows without naming them: nested in the answer, nested in the values written, or crossed by a key path. Only ownership is enforced here; the roles and the condition of a rule still apply to the entity the request names and to nothing else.
 *
 * @internal
 */
final class PrivateResourceGuard
{
    /** @var array<class-string, bool> Asked once per related row, so a wide answer resolves each class a single time. */
    private static array $isPrivateCache = [];

    /**
     * @param Authorizable|null $user The subject of the request, or `null` when nobody is authenticated and therefore owns nothing.
     */
    public function __construct(private readonly ?Authorizable $user)
    {
    }

    /**
     * @param ManagedObject $object The object the data was serialized from.
     * @param Dictionary<mixed> $data The serialized object, modified in place.
     * @return Dictionary<mixed>
     * @throws Exception
     */
    public function filterRead(ManagedObject $object, Dictionary $data): Dictionary
    {
        foreach ($data as $key => $value) {
            if (!($relationship = $object->entity->propertiesByName[$key]) instanceof RelationshipDescription) {
                continue;
            }
            if ($value instanceof Dictionary) {
                if (!$this->filterRelated($object, $relationship, $value)) {
                    $data[$key] = Nil::nil();
                }
            } elseif ($value instanceof Set) {
                $readable = $value->filter(fn(mixed $row): bool => !$row instanceof Dictionary || $this->filterRelated($object, $relationship, $row));
                if ($readable->count !== $value->count) {
                    $data[$key] = $readable;
                }
            }
        }
        return $data;
    }

    /**
     * Refuses values that reach a private row of somebody else: naming it, detaching it from a relationship being replaced, or creating or placing one under an owner other than the subject.
     *
     * Everything is checked before the values are applied, so a refused `write` leaves nothing pending in the context.
     *
     * @param ManagedObject $object The object the values are written to.
     * @param Dictionary<mixed> $values
     * @throws Exception
     */
    public function enforceWrite(ManagedObject $object, Dictionary $values): void
    {
        $this->enforceRelationships($object->entity, $object, $values, $object);
    }

    /**
     * Refuses a request whose key paths cross into a private resource from outside it.
     *
     * A predicate, a sort, a projection or a grouping answers with what it read without the row ever being serialized, so there is nothing left to filter afterward. A path that stays among rows of the same owner is allowed: a private resource already narrowed to the subject may reach what it hangs from and what hangs from it.
     * @param FetchRequest $request
     * @throws Exception
     */
    public function enforceKeyPaths(FetchRequest $request): void
    {
        if (!($entity = $request->entity)) {
            return;
        }
        $collector = new PredicateKeyPathCollector();
        $flags = PredicateVisitorFlags::expressions | PredicateVisitorFlags::internalNodes;
        $request->predicate?->accept($collector, $flags);
        $request->havingPredicate?->accept($collector, $flags);
        $keyPaths = $collector->keyPaths;
        $request->sortDescriptors?->forEach(function (SortDescriptor $descriptor) use ($keyPaths): void {
            $keyPaths->append($descriptor->key);
        });
        new ArrayClass([$request->propertiesToFetch, $request->propertiesToGroupBy])->forEach(function (?ArrayClass $properties) use ($collector, $flags): void {
            $properties?->forEach(function (PropertyDescription|string $property) use ($collector, $flags): void {
                if ($property instanceof ExpressionDescription) {
                    $property->expression?->accept($collector, $flags);
                } elseif ($property instanceof PropertyDescription) {
                    $collector->keyPaths->append($property->name);
                } else {
                    $collector->keyPaths->append($property);
                }
            });
        });
        $keyPaths->forEach(fn(string $keyPath) => $this->enforceKeyPath($entity, $keyPath));
    }

    /**
     * @param EntityDescription $entity
     * @param string $keyPath
     * @throws ForbiddenException
     * @throws Exception
     */
    private function enforceKeyPath(EntityDescription $entity, string $keyPath): void
    {
        $isOwn = $this->isPrivate($entity);
        foreach (explode(".", $keyPath) as $key) {
            if (!($relationship = $entity->propertiesByName[$key]) instanceof RelationshipDescription) {
                return;
            }
            $isOwn = $isOwn && ($key === $this->ownerKey($entity) || $this->isHanging($relationship));
            $entity = $relationship->destinationEntity;
            if (!$isOwn && $this->leadsToPrivate($entity)) {
                throw new ForbiddenException(sprintf(localized_string("You don't have permission to read \"%s\"."), $keyPath));
            }
        }
    }

    /**
     * @param ManagedObject $parent The object the row was read through.
     * @param RelationshipDescription $relationship
     * @param Dictionary<mixed> $row
     * @return bool
     * @throws Exception
     */
    private function filterRelated(ManagedObject $parent, RelationshipDescription $relationship, Dictionary $row): bool
    {
        if (!($objectID = $row[ManagedObjectObjectIDKey]) instanceof ManagedObjectID) {
            return !$this->leadsToPrivate($relationship->destinationEntity);
        }
        $object = $parent->managedObjectContext->object($objectID);
        // A row hanging from the object it was read through has that object's owner, which is known without reading anything.
        if ($this->isPrivate($object->entity) && !($this->isHanging($relationship) ? $this->isOwnedThrough($parent) : $this->isOwner($object))) {
            return false;
        }
        $this->filterRead($object, $row);
        return true;
    }

    /**
     * @param EntityDescription $entity
     * @param ManagedObject|null $object The stored object the values are written to, or `null` when they create one.
     * @param Dictionary<mixed> $values
     * @param ManagedObject $root The object the whole write starts from, whose context resolves the rest.
     * @throws ForbiddenException
     * @throws Exception
     */
    private function enforceRelationships(EntityDescription $entity, ?ManagedObject $object, Dictionary $values, ManagedObject $root): void
    {
        foreach ($values as $key => $value) {
            if (!($relationship = $entity->propertiesByName[$key]) instanceof RelationshipDescription) {
                continue;
            }
            $destination = $relationship->destinationEntity;
            if ($object && $this->leadsToPrivate($destination)) {
                if ($this->isHanging($relationship)) {
                    $this->isOwnedThrough($object) ?: $this->deny($destination);
                } else {
                    $this->related($object->valueForKey($key))->forEach(fn(mixed $row) => $this->enforceRow($destination, $row, $root));
                }
            }
            $this->related($value)->forEach(function (mixed $row) use ($destination, $root): void {
                $rowEntity = $this->entity($destination, $row, $root);
                $this->enforceRow($rowEntity, $row, $root);
                if ($row instanceof Dictionary) {
                    $needsObject = $row->keys->contains(fn(string $key): bool => ($relationship = $rowEntity->propertiesByName[$key]) instanceof RelationshipDescription && $this->leadsToPrivate($relationship->destinationEntity));
                    $this->enforceRelationships($rowEntity, $needsObject ? $this->stored($rowEntity, $row, $root) : null, $row, $root);
                }
            });
        }
    }

    /**
     * @param EntityDescription $entity
     * @param mixed $row
     * @param ManagedObject $root
     * @throws ForbiddenException
     * @throws Exception
     */
    private function enforceRow(EntityDescription $entity, mixed $row, ManagedObject $root): void
    {
        if (!$this->isPrivate($entity)) {
            return;
        }
        if ($row instanceof ManagedObject) {
            $this->isOwner($row) ?: $this->deny($entity);
            return;
        }
        if ($this->reference($row) !== null) {
            $this->isStoredOwn($entity, $row, $root) ?: $this->deny($entity);
            return;
        }
        if (!$row instanceof Dictionary || !($ownerKey = $this->ownerKey($entity)) || !($relationship = $entity->propertiesByName[$ownerKey]) instanceof RelationshipDescription) {
            return;
        }
        $owner = $this->stored($relationship->destinationEntity, $row[$ownerKey], $root);
        $owner === null || $this->isOwnedThrough($owner) ?: $this->deny($entity);
    }

    /**
     * @param EntityDescription $entity
     * @throws ForbiddenException
     */
    private function deny(EntityDescription $entity): never
    {
        throw new ForbiddenException(sprintf(localized_string("You don't have permission to modify this \"%s\" row: it belongs to another user."), $entity->name));
    }

    /**
     * An object nobody owns yet is one being created, whose own rules decide.
     *
     * @param ManagedObject $object
     * @return bool
     * @throws Exception
     */
    private function isOwnedThrough(ManagedObject $object): bool
    {
        if ($object instanceof Authorizable) {
            return $this->user !== null && $this->user->isEqual($object);
        }
        $owner = new OwnerResolver($object)->owner;
        return $owner === null || $this->user?->isEqual($owner) === true;
    }

    /**
     * @param ManagedObject $object
     * @return bool
     * @throws Exception
     */
    private function isOwner(ManagedObject $object): bool
    {
        $owner = new OwnerResolver($object)->owner;
        return $owner !== null && $this->user?->isEqual($owner) === true;
    }

    /**
     * Asks the store whether a row belongs to the subject, never the values received, which may claim any owner.
     *
     * @param EntityDescription $entity
     * @param mixed $row
     * @param ManagedObject $root
     * @return bool
     * @throws Exception
     */
    private function isStoredOwn(EntityDescription $entity, mixed $row, ManagedObject $root): bool
    {
        if (!$this->user || !($ownerKeyPath = OwnerResolver::getOwnerKeyPath($this->className($entity)))) {
            return false;
        }
        /** @var FetchRequest<Number> $request */
        $request = $this->request($entity, $row);
        $request->predicate = CompoundPredicate::andPredicateWithSubpredicates(new ArrayClass([$this->referencePredicate($row), new ComparisonPredicate(Expression::expressionForKeyPath($ownerKeyPath), Expression::expressionForConstantValue($this->user))]));
        return $root->managedObjectContext->count($request) > 0;
    }

    /**
     * @param EntityDescription $entity
     * @param mixed $row
     * @param ManagedObject $root
     * @return ManagedObject|null
     * @throws Exception
     */
    private function stored(EntityDescription $entity, mixed $row, ManagedObject $root): ?ManagedObject
    {
        if ($row instanceof ManagedObject) {
            return $row;
        }
        if ($this->reference($row) === null) {
            return null;
        }
        /** @var FetchRequest<ManagedObject> $request */
        $request = $this->request($entity, $row);
        return $root->managedObjectContext->fetch($request)->first;
    }

    private function request(EntityDescription $entity, mixed $row): FetchRequest
    {
        $request = new FetchRequest();
        $request->entity = $entity;
        $request->predicate = $this->referencePredicate($row);
        return $request;
    }

    private function referencePredicate(mixed $row): ComparisonPredicate
    {
        return new ComparisonPredicate(Expression::expressionForKeyPath(ManagedObjectObjectIDKey), Expression::expressionForConstantValue($this->reference($row)));
    }

    private function reference(mixed $row): int|string|null
    {
        $objectID = $row instanceof Dictionary ? $row[ManagedObjectObjectIDKey] : $row;
        if ($objectID instanceof ManagedObjectID) {
            $objectID = $objectID->referenceObject;
        }
        if (is_string($objectID) && is_numeric($objectID)) {
            $objectID = (int)$objectID;
        }
        return (is_int($objectID) || is_string($objectID)) && $objectID ? $objectID : null;
    }

    private function entity(EntityDescription $destination, mixed $row, ManagedObject $root): EntityDescription
    {
        if ($row instanceof ManagedObject || $row instanceof ManagedObjectID) {
            return $row->entity;
        }
        $name = $row instanceof Dictionary ? $row[ManagedObjectEntityNameKey] : null;
        return is_string($name) ? $root->managedObjectContext->persistentStoreCoordinator?->managedObjectModel?->entitiesByName[$name] ?? $destination : $destination;
    }

    /**
     * @param mixed $value
     * @return ArrayClass<mixed>
     */
    private function related(mixed $value): ArrayClass
    {
        return match (true) {
            $value === null, $value instanceof Nil => new ArrayClass(),
            $value instanceof Collection && !$value instanceof Dictionary => new ArrayClass($value),
            default => new ArrayClass([$value])
        };
    }

    /**
     * @param RelationshipDescription $relationship
     * @return bool
     * @throws Exception
     */
    private function isHanging(RelationshipDescription $relationship): bool
    {
        return $relationship->inverseRelationship->name === $this->ownerKey($relationship->destinationEntity);
    }

    /**
     * @param EntityDescription $entity
     * @return bool
     * @throws Exception
     */
    private function isPrivate(EntityDescription $entity): bool
    {
        $className = $this->className($entity);
        return self::$isPrivateCache[$className] ??= class_exists($className) && new ArrayClass([Readable::class, Writable::class])->contains(fn(string $attributeClass): bool => ResourceRule::resolve($className, $attributeClass)?->requiresOwner === true);
    }

    /**
     * @param EntityDescription $entity
     * @return bool
     * @throws Exception
     */
    private function leadsToPrivate(EntityDescription $entity): bool
    {
        return $this->isPrivate($entity) || $entity->subentities->contains(fn(EntityDescription $subentity): bool => $this->leadsToPrivate($subentity));
    }

    /**
     * @param EntityDescription $entity
     * @return string|null
     * @throws Exception
     */
    private function ownerKey(EntityDescription $entity): ?string
    {
        $className = $this->className($entity);
        return class_exists($className) ? OwnerResolver::getOwnerFieldName($className) : null;
    }

    /**
     * @param EntityDescription $entity
     * @return class-string<ManagedObject>
     */
    private function className(EntityDescription $entity): string
    {
        /** @var class-string<ManagedObject> */
        return $entity->managedObjectClassName ?? $entity->name;
    }
}
