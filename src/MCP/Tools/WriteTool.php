<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\MCP\Tools;

use Closure;
use Exception;
use Override;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectID;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Nil;
use Sabatier\Foundation\Predicates\ComparisonPredicate;
use Sabatier\Foundation\Predicates\CompoundPredicate;
use Sabatier\Foundation\Predicates\Expression;
use Sabatier\Foundation\Predicates\Predicate;
use Sabatier\Foundation\Sequence;
use Sabatier\Service\MCP\Schema\AttributeSchema;
use Sabatier\Service\MCP\Schema\EntitySchema;
use Sabatier\Service\MCP\Schema\RelationshipSchema;
use Sabatier\Service\ModifyPersistentSpaceOperation;
use stdClass;
use function Sabatier\Foundation\fatal_error;
use const Sabatier\CoreData\ManagedObjectEntityNameKey;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;
use const Sabatier\CoreData\ManagedObjectVersionKey;
use const Sabatier\Service\MCPValuesArgumentKey;

/**
 * @internal
 * @psalm-consistent-constructor
 * @phpstan-consistent-constructor
 */
abstract class WriteTool extends AbstractTool
{
    /** @var array<array-key, mixed> The argument naming the entity a write targets. */
    protected const array entityNameArgument = ["type" => "string", "description" => "Always required. Entity name from the data model — call describe_model first if unsure."];

    /** @var string How a write names a related object, the same in a create and in an update. */
    protected const string relationshipRules = "A relationship takes an object, never a bare id: {\"objectID\": 42} links the row that exists, any other field beside the objectID changes that row, and an object without objectID creates a new one. When the relationship targets an entity marked \"abstract\", each object also names its concrete \"entityName\".";

    #[Override]
    protected(set) bool $isOpenWorld = false;
    /** @var string The name of the entity a write targets, refused before anything reaches the store. */
    protected string $entityName {
        get => $this->entityName ??= is_string($entityName = $this->arguments[ManagedObjectEntityNameKey]) && $entityName !== "" ? $entityName : fatal_error("entityName is required");
    }
    /** @var Dictionary<mixed> The values a write sends, also when the model writes the object as its JSON text, which some do with every nested argument. */
    protected Dictionary $values {
        get {
            if (isset($this->values)) {
                return $this->values;
            }
            $values = $this->arguments[MCPValuesArgumentKey] ?? fatal_error("values is required");
            $decoded = is_string($values) ? json_decode($values) : null;
            $values = $decoded instanceof stdClass ? Dictionary::dictionaryWithArray($decoded) : $values;
            return $this->values = $values instanceof Dictionary ? $values : fatal_error("values must be a JSON object, such as {\"status\": 2}. Nothing was saved. Correct it and call again.");
        }
    }
    /** @var ArrayClass<string> The keys every row carries without being asked for. */
    private ArrayClass $identityKeys {
        get => $this->identityKeys ??= new ArrayClass([ManagedObjectObjectIDKey, ManagedObjectEntityNameKey, ManagedObjectVersionKey]);
    }

    /**
     * @param string $entityName
     * @return EntityDescription
     * @throws Exception
     */
    protected function entity(string $entityName): EntityDescription
    {
        return EntityDescription::entity($entityName, $this->context);
    }

    /**
     * Applies a domain change to a row the subject may write, for a tool whose change is a rule rather than a set of values.
     *
     * @template T of ManagedObject
     * @param EntityDescription $entity
     * @param ManagedObjectID|int|string $objectID
     * @param Closure(T): void $modification
     * @param Dictionary<mixed>|null $serialization
     * @return Dictionary<mixed>
     * @throws Exception
     */
    protected function modify(EntityDescription $entity, ManagedObjectID|int|string $objectID, Closure $modification, ?Dictionary $serialization = null): Dictionary
    {
        return new ModifyPersistentSpaceOperation($this->context, $this->fieldSecurityPolicy, $entity, $objectID, $modification, $serialization)->perform();
    }

    /**
     * Abstract entities have no table of their own and cannot be instantiated — a concrete sub-entity must be created instead.
     *
     * @param EntityDescription $entity
     * @throws Exception
     */
    protected function assertConcreteEntity(EntityDescription $entity): void
    {
        if (!$entity->isAbstract) {
            return;
        }
        $concrete = $this->concreteNames($entity);
        $hint = $concrete === "" ? "It has no concrete sub-entities." : "Create one of its concrete sub-entities instead: $concrete.";
        fatal_error("\"$entity->name\" is an abstract entity and cannot be instantiated. $hint");
    }

    private function concreteNames(EntityDescription $entity): string
    {
        return $entity->subentities->filter(fn(EntityDescription $subentity): bool => !$subentity->isAbstract)->map(fn(EntityDescription $subentity): string => $subentity->name)->join(", ");
    }

    /**
     * The response echoes back the graph that was written without an extra fetch: its shape is the structure of what was created, already known at write time.
     *
     * @param string $entityName
     * @param Dictionary<mixed> $values
     * @return Dictionary<mixed>
     */
    protected function shapeFromValues(string $entityName, Dictionary $values): Dictionary
    {
        $schema = $this->entitySchema($entityName);
        return $values->mapValues(function (mixed $value, int|string $key) use ($schema): true|Dictionary {
            $relationship = $schema->relationships[$key];
            if (!$relationship instanceof RelationshipSchema) {
                return true;
            }
            /** @var ArrayClass<mixed> $children */
            $children = $value instanceof Dictionary ? new ArrayClass([$value]) : ($value instanceof ArrayClass ? $value : new ArrayClass());
            /** @var Dictionary<mixed> $subShape */
            $subShape = new Dictionary();
            $children->forEach(function (mixed $child) use ($relationship, $subShape): void {
                if ($child instanceof Dictionary) {
                    $subShape->merge($this->shapeFromValues($relationship->target, $child));
                }
            });
            return $subShape;
        });
    }

    /**
     * The shape a row is loaded in before it changes: whole, at every level the values reach. An attribute left out would sit at its default, and the object's own `willSave()` would store that default over the value in the store.
     *
     * It never names the identity, wherever the values carried it: the store reads the columns in the order of the shape and takes a new objectID for the start of a new row, so one that came after other attributes gave them to the row before.
     *
     * @param string $entityName
     * @param Dictionary<mixed> $shape
     * @return Dictionary<mixed>
     * @throws Exception
     */
    protected function loadingShape(string $entityName, Dictionary $shape): Dictionary
    {
        $schema = $this->entitySchema($entityName);
        $loadingShape = clone $this->fetchRequest($entityName)->serialization;
        $loadingShape->merge($shape->filter(fn(mixed $value, int|string $key): bool => !$this->identityKeys->containsElement($key))->mapValues(fn(mixed $value, int|string $key): mixed => $value instanceof Dictionary && ($relationship = $schema->relationships[$key]) instanceof RelationshipSchema ? $this->loadingShape($relationship->target, $value) : $value));
        return $loadingShape;
    }

    /**
     * Trims a stored row to what was written, so that loading it whole does not send the whole of it to the model.
     *
     * @param Dictionary<mixed> $row
     * @param Dictionary<mixed> $shape
     * @return Dictionary<mixed>
     */
    protected function answer(Dictionary $row, Dictionary $shape): Dictionary
    {
        return $row->filter(fn(mixed $value, int|string $key): bool => $shape->offsetExists($key) || $this->identityKeys->containsElement($key))->mapValues(function (mixed $value, int|string $key) use ($shape): mixed {
            $childShape = $shape[$key];
            return match (true) {
                !$childShape instanceof Dictionary => $value,
                $value instanceof Dictionary => $this->answer($value, $childShape),
                $value instanceof Sequence => $value->map(fn(mixed $child): mixed => $child instanceof Dictionary ? $this->answer($child, $childShape) : $child),
                default => $value,
            };
        });
    }

    /**
     * Refuses the values the store would coerce into others: `"ocho"` into 0, `"1,200"` into 1, `"false"` into true. The row would be saved and answered as though that were what was asked for.
     *
     * @param string $entityName
     * @param Dictionary<mixed> $values
     * @throws Exception
     */
    protected function assertValues(string $entityName, Dictionary $values): void
    {
        $complaints = $this->complaints($entityName, $values);
        $complaints->isEmpty ?: fatal_error("Nothing was saved. {$complaints->join(" ")} Correct the values and call again.");
    }

    /**
     * Loads the existing rows the values name, whole, and refuses the ones that do not exist: Core Data takes an unknown objectID for a new object and fails later on whatever that object lacks.
     *
     * The caller keeps them for as long as it writes, because the context only holds them weakly.
     *
     * @param string $entityName
     * @param Dictionary<mixed> $values
     * @return ArrayClass<ManagedObject>
     * @throws Exception
     */
    protected function relatedObjects(string $entityName, Dictionary $values): ArrayClass
    {
        $references = $this->references($entityName, $values);
        return new ArrayClass([...$references->keys])->flatMap(function (string $target) use ($references): ArrayClass {
            /** @var ArrayClass<int> $objectIDs */
            $objectIDs = $references[$target];
            $request = $this->fetchRequest($target);
            $request->predicate = CompoundPredicate::orPredicateWithSubpredicates($objectIDs->map(fn(int $objectID): Predicate => new ComparisonPredicate(Expression::expressionForKeyPath(ManagedObjectObjectIDKey), Expression::expressionForConstantValue($objectID))));
            $objects = $this->context->fetch($request);
            $missing = $objectIDs->filter(fn(int $objectID): bool => !$objects->contains(fn(ManagedObject $object): bool => (int)$object->objectID->referenceObject === $objectID));
            $missing->isEmpty ?: fatal_error("Nothing was saved. No \"$target\" with objectID {$missing->join(", ")} exists. Fetch the \"$target\" you mean and use its objectID, or leave objectID out to create a new one.");
            return $objects;
        });
    }

    /**
     * @param string $entityName
     * @param Dictionary<mixed> $values
     * @return Dictionary<ArrayClass<int>> The objectIDs named, by entity.
     */
    private function references(string $entityName, Dictionary $values): Dictionary
    {
        $schema = $this->entitySchema($entityName);
        /** @var Dictionary<ArrayClass<int>> $references */
        $references = new Dictionary();
        foreach ($schema->relationships as $key => $relationship) {
            foreach ($this->children($values[$key]) as $child) {
                $target = $this->target($relationship, $child);
                if (is_numeric($objectID = $child[ManagedObjectObjectIDKey]) && (int)$objectID > 0) {
                    $this->append(new ArrayClass([(int)$objectID]), $target, $references);
                }
                $this->references($target, $child)->forEach(fn(ArrayClass $objectIDs, string $name) => $this->append($objectIDs, $name, $references));
            }
        }
        return $references;
    }

    /**
     * @param RelationshipSchema $relationship
     * @param Dictionary<mixed> $child
     * @return string The entity the object names, or the one its relationship reaches.
     */
    private function target(RelationshipSchema $relationship, Dictionary $child): string
    {
        return is_string($name = $child[ManagedObjectEntityNameKey]) && $this->descriptor->schema->entities->offsetExists($name) ? $name : $relationship->target;
    }

    /**
     * @param ArrayClass<int> $objectIDs
     * @param string $entityName
     * @param Dictionary<ArrayClass<int>> $references
     */
    private function append(ArrayClass $objectIDs, string $entityName, Dictionary $references): void
    {
        $references[$entityName] ??= new ArrayClass();
        $references[$entityName]?->appendContentsOf($objectIDs);
    }

    /**
     * @param mixed $value
     * @return ArrayClass<Dictionary<mixed>>
     */
    private function children(mixed $value): ArrayClass
    {
        if ($value instanceof Dictionary) {
            return new ArrayClass([$value]);
        }
        return $value instanceof ArrayClass ? $value->compactMap(fn(mixed $child): ?Dictionary => $child instanceof Dictionary ? $child : null) : new ArrayClass();
    }

    /**
     * @param string $entityName
     * @param Dictionary<mixed> $values
     * @return ArrayClass<string>
     */
    private function complaints(string $entityName, Dictionary $values): ArrayClass
    {
        $schema = $this->entitySchema($entityName);
        return new ArrayClass([...$values->keys])->flatMap(function (string $key) use ($schema, $values): ArrayClass {
            $value = $values[$key];
            $relationship = $schema->relationships[$key];
            if ($relationship instanceof RelationshipSchema) {
                return $this->children($value)->flatMap(function (Dictionary $child) use ($schema, $key, $relationship): ArrayClass {
                    $target = $this->target($relationship, $child);
                    return $this->entitySchema($target)->abstract ? new ArrayClass(["\"$key\" of $schema->name takes a $target, which is abstract: give the object the \"entityName\" of its concrete entity ({$this->concreteNames($this->entity($target))})."]) : $this->complaints($target, $child);
                });
            }
            $attribute = $schema->attributes[$key];
            if ($attribute instanceof AttributeSchema && $attribute->computed) {
                $label = $attribute->label === null ? "" : " ($attribute->label)";
                return new ArrayClass(["\"$key\" of $schema->name$label is computed by the system: leave it out."]);
            }
            $complaint = $attribute instanceof AttributeSchema && $value !== null && !$value instanceof Nil ? $this->complaint($attribute, $value) : null;
            return new ArrayClass($complaint === null ? [] : ["\"$key\" of $schema->name takes $complaint, not " . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "."]);
        });
    }

    private function complaint(AttributeSchema $attribute, mixed $value): ?string
    {
        return match ($attribute->type) {
            "integer", "int64" => !is_bool($value) && filter_var($value, FILTER_VALIDATE_INT) !== false ? null : "an integer",
            "float" => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? null : "a number, with no thousands separators",
            "boolean" => is_bool($value) || $value === 0 || $value === 1 ? null : "true or false",
            "date" => is_string($value) && $this->isDate($value) ? null : "an ISO 8601 date (\"2025-01-31\")",
            "string" => is_scalar($value) ? null : "a string",
            "enum" => $attribute->enum === null || $attribute->enum->cases->contains(fn(string|int $case): bool => $case === $value) ? null : "one of its values " . json_encode($attribute->enum->cases, JSON_THROW_ON_ERROR),
            default => null,
        };
    }

    private function isDate(string $value): bool
    {
        // PHP moves a day the month does not have to the next one, with a warning and no error.
        $components = date_parse($value);
        return preg_match("/^\d{4}-\d{2}-\d{2}/", $value) === 1 && $components["error_count"] === 0 && $components["warning_count"] === 0;
    }

    /**
     * @param string $entityName
     * @return FetchRequest<ManagedObject>
     * @throws Exception
     */
    private function fetchRequest(string $entityName): FetchRequest
    {
        /** @var FetchRequest<ManagedObject> $request */
        $request = new FetchRequest();
        $request->entity = $this->entity($entityName);
        return $request;
    }

    protected function entitySchema(string $name): EntitySchema
    {
        /** @var EntitySchema */
        return $this->descriptor->schema->entities[$name] ?? fatal_error("Unknown entity: \"$name\"");
    }
}
