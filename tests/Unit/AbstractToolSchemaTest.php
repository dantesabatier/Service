<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Foundation\Nil;
use Sabatier\Service\MCP\Schema\AttributeSchema;
use Sabatier\Service\MCP\Schema\EntitySchema;
use Sabatier\Service\MCP\Schema\EnumSchema;
use Sabatier\Service\MCP\Schema\ModelDescriptor;
use Sabatier\Service\MCP\Schema\ModelSchema;
use Sabatier\Service\MCP\Schema\PredicateGuideFactory;
use Sabatier\Service\MCP\Schema\RelationshipSchema;
use Sabatier\Service\MCP\Tools\WriteTool;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;

enum SchemaToolStatusFixture: int
{
    case draft = 1;
    case paid = 2;
}

final class KeyPathProbeTool extends WriteTool
{
    #[Override]
    protected(set) string $name = "schema_probe";
    #[Override]
    protected(set) array $inputSchema = ["type" => "object"];

    #[Override]
    protected function executeCore(): ArrayClass
    {
        return $this->textResult("ok");
    }

    public function exposedEntity(string $name): EntitySchema
    {
        return $this->entitySchema($name);
    }

    /**
     * @param string $entityName
     * @param Dictionary<mixed> $values
     * @return Dictionary<mixed>
     */
    public function exposedShapeFromValues(string $entityName, Dictionary $values): Dictionary
    {
        return $this->shapeFromValues($entityName, $values);
    }
}

final class AbstractToolSchemaTest extends TestCase
{
    /** @throws ReflectionException */
    #[Test]
    public function resolvesAnEntityByName(): void
    {
        $this->assertSame("Order", $this->tool()->exposedEntity("Order")->name);
    }

    /** @throws ReflectionException */
    #[Test]
    public function anUnknownEntityIsAFatalMisuse(): void
    {
        $this->expectException(InternalInconsistencyException::class);
        $this->tool()->exposedEntity("Ghost");
    }

    /** @throws ReflectionException */
    #[Test]
    public function anAttributeBecomesALeafOfTheShape(): void
    {
        $this->assertSame(["total" => true], $this->tool()->exposedShapeFromValues("Order", new Dictionary(["total" => 10]))->array);
    }

    /**
     * A relationship is shaped as an object even when nothing is nested under it, because the SQL store reads a non-object as an attribute and throws a TypeError walking it, after the row has been saved. An empty object asks for the related rows' objectID and entityName, which is what a fetch answers for them.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function anEmptyToManyIsShapedAsAnObject(): void
    {
        $shape = $this->tool()->exposedShapeFromValues("Order", new Dictionary(["lines" => new ArrayClass()]));
        $this->assertInstanceOf(Dictionary::class, $shape["lines"]);
        $this->assertTrue($shape["lines"]->isEmpty);
    }

    /**
     * A JSON null arrives as Nil, so the key of an unlinked to-one survives into the values and must be shaped as an object too.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function anUnlinkedToOneIsShapedAsAnObject(): void
    {
        $shape = $this->tool()->exposedShapeFromValues("Order", new Dictionary(["customer" => Nil::nil()]));
        $this->assertInstanceOf(Dictionary::class, $shape["customer"]);
        $this->assertTrue($shape["customer"]->isEmpty);
    }

    /** @throws ReflectionException */
    #[Test]
    public function aReferenceToAnExistingRowShapesTheRelationshipAsAnObject(): void
    {
        $shape = $this->tool()->exposedShapeFromValues("Order", new Dictionary(["customer" => new Dictionary([ManagedObjectObjectIDKey => 42])]));
        $this->assertSame([ManagedObjectObjectIDKey => true], $shape["customer"]->array);
    }

    /** @throws ReflectionException */
    #[Test]
    public function aNestedDictionaryIsRecursedInto(): void
    {
        $shape = $this->tool()->exposedShapeFromValues("Order", new Dictionary(["customer" => new Dictionary(["name" => "Ada"])]));
        $this->assertSame(["name" => true], $shape["customer"]->array);
    }

    /** @throws ReflectionException */
    #[Test]
    public function everyMemberOfAToManyRelationshipContributesToTheShape(): void
    {
        $shape = $this->tool()->exposedShapeFromValues("Order", new Dictionary(["lines" => new ArrayClass([new Dictionary(["name" => "a"]), new Dictionary(["total" => 1])])]));
        $this->assertSame(["name" => true, "total" => true], $shape["lines"]->array);
    }

    /**
     * @param ManagedObjectContext|null $context
     * @return KeyPathProbeTool
     * @throws ReflectionException
     */
    private function tool(?ManagedObjectContext $context = null): KeyPathProbeTool
    {
        $descriptor = new ReflectionClass(ModelDescriptor::class)->newInstanceWithoutConstructor();
        new ReflectionProperty(ModelDescriptor::class, "schema")->setRawValue($descriptor, new ModelSchema($this->entities(), new PredicateGuideFactory()->make()));
        return new KeyPathProbeTool($context ?? new ReflectionClass(ManagedObjectContext::class)->newInstanceWithoutConstructor(), $descriptor);
    }

    /** @return Dictionary<EntitySchema> */
    private function entities(): Dictionary
    {
        $status = new AttributeSchema("status", "enum", true, enum: new EnumSchema(SchemaToolStatusFixture::class, new Dictionary(["draft" => 1, "paid" => 2])));
        $order = new EntitySchema("Order", "App\\Models\\Order", "Order", [], new Dictionary(["total" => new AttributeSchema("total", "float", true), "status" => $status]), new Dictionary(["customer" => new RelationshipSchema("customer", "Customer", false, true), "lines" => new RelationshipSchema("lines", "Customer", true, true)]));
        $customer = new EntitySchema("Customer", "App\\Models\\Customer", "Customer", [], new Dictionary(["name" => new AttributeSchema("name", "string", true), "total" => new AttributeSchema("total", "float", true)]), new Dictionary());
        return new Dictionary(["Order" => $order, "Customer" => $customer]);
    }
}
