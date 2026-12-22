<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Exception;
use JsonException;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\PersistentStoreCoordinator;
use Sabatier\CoreData\PersistentStoreType;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Foundation\Nil;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\UUID;
use Sabatier\Service\AccessPolicy;
use Sabatier\Service\Application;
use Sabatier\Service\AuthorizationContext;
use Sabatier\Service\DefaultAccessPolicy;
use Sabatier\Service\FieldLevelSecurityPolicy;
use Sabatier\Service\MCP\Schema\AttributeSchema;
use Sabatier\Service\MCP\Schema\EntitySchema;
use Sabatier\Service\MCP\Schema\ModelDescriptor;
use Sabatier\Service\MCP\Schema\ModelSchema;
use Sabatier\Service\MCP\Schema\PredicateGuide;
use Sabatier\Service\MCP\Schema\RelationshipSchema;
use Sabatier\Service\MCP\Tools\AbstractTool;
use Sabatier\Service\MCP\Tools\CreateTool;
use Sabatier\Service\MCP\Tools\ToolRegistry;
use Sabatier\Service\MCP\Tools\UpdateTool;
use Sabatier\Service\PublicAccessPolicy;
use Throwable;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;

/**
 * @property string $name
 * @property Set<CreateToolOrderFixture> $orders
 */
final class CreateToolCustomerFixture extends ManagedObject
{
}

/**
 * @property string $number
 * @property CreateToolCustomerFixture|null $customer
 */
final class CreateToolOrderFixture extends ManagedObject
{
}

/**
 * Guards the representation `create` takes for a relationship to a row that already exists: the object a fetch returns for it, `{"objectID": 42}`.
 *
 * The write tools used to accept a bare integer as shorthand for that object. They rewrote it into `{"objectID": 42}` for the write but built the response's shape from the original values, so the relationship came out of the shape as `true` rather than as an object, and the SQL store's serialization walk threw a `TypeError` after the row had been saved. The shorthand was removed rather than patched over: a relationship is written in the same representation a fetch reads it in, so the values and the shape derived from them agree. A bare integer is now refused before anything is saved, and a test pins that.
 */
final class CreateToolRelationshipTest extends TestCase
{
    private const string customerEntityName = "CreateToolCustomer";
    private const string orderEntityName = "CreateToolOrder";
    private URL $storeURL;
    private AccessPolicy $previousAccessPolicy;

    #[Override]
    protected function setUp(): void
    {
        $this->previousAccessPolicy = Application::shared()->accessPolicy;
        Application::shared()->accessPolicy = new PublicAccessPolicy();
        $this->storeURL = FileManager::default()->temporaryDirectory->appendingPathComponent(new UUID()->uuidString)->appendingPathExtension("xml");
    }

    /** @throws Exception */
    #[Override]
    protected function tearDown(): void
    {
        Application::shared()->accessPolicy = $this->previousAccessPolicy;
        FileManager::default()->removeItem($this->storeURL);
    }

    /**
     * @throws Exception
     * @throws JsonException
     * @throws ReflectionException
     */
    #[Test]
    public function aNestedObjectIDLinksTheExistingRowAndAnswersItAsAnObject(): void
    {
        $customerID = $this->seedCustomer("Ada");
        $row = $this->create(new Dictionary(["number" => "A-1", "customer" => new Dictionary([ManagedObjectObjectIDKey => $customerID])]));
        $this->assertSame("A-1", $row["number"]);
        $this->assertIsArray($row["customer"]);
        $this->assertSame($customerID, $row["customer"][ManagedObjectObjectIDKey]);
        $context = $this->context();
        $order = $context->fetch($this->request($context, self::orderEntityName))->first;
        $this->assertInstanceOf(CreateToolOrderFixture::class, $order);
        $this->assertSame("Ada", $order->customer?->name);
        $this->assertSame(1, $context->count($this->request($context, self::customerEntityName)));
    }

    /**
     * A JSON null arrives as Nil and leaves the relationship's key in the values, so the response is shaped with the relationship as an empty object and answers it as null.
     *
     * @throws Exception
     * @throws JsonException
     * @throws ReflectionException
     */
    #[Test]
    public function aNullRelationshipIsWrittenAndAnsweredAsNull(): void
    {
        $row = $this->create(new Dictionary(["number" => "A-2", "customer" => Nil::nil()]));
        $this->assertSame("A-2", $row["number"]);
        $this->assertArrayHasKey("customer", $row);
        $this->assertNull($row["customer"]);
    }

    /**
     * The shorthand is gone, not tolerated: a bare objectID reaches Core Data as an integer for a relationship, which refuses it before anything is saved.
     *
     * @throws Exception
     * @throws JsonException
     * @throws ReflectionException
     */
    #[Test]
    public function aBareObjectIDIsRefusedAndNothingIsWritten(): void
    {
        $customerID = $this->seedCustomer("Ada");
        try {
            $this->create(new Dictionary(["number" => "A-1", "customer" => $customerID]));
            $this->fail("A bare objectID for a relationship was accepted.");
        } catch (InternalInconsistencyException $exception) {
            $this->assertStringContainsString("\"customer\"", $exception->getMessage());
        }
        $context = $this->context();
        $this->assertSame(0, $context->count($this->request($context, self::orderEntityName)));
    }

    /** @throws Throwable */
    #[Test]
    public function aMisspelledAttributeIsNamedToTheModel(): void
    {
        $result = new ToolRegistry(new ArrayClass([$this->tool()]))->call("create", new Dictionary(["entityName" => self::orderEntityName, "values" => new Dictionary(["numero" => "A-1"])]));
        $this->assertTrue($result->isError);
        $this->assertStringContainsString("\"numero\"", $result->text);
        $this->assertStringContainsString("call again", $result->text);
    }

    /** @throws Throwable */
    #[Test]
    public function aCorrectedCallSavesNothingOfTheRefusedOne(): void
    {
        $registry = new ToolRegistry(new ArrayClass([$this->tool()]));
        $customer = new Dictionary([ManagedObjectObjectIDKey => $this->seedCustomer("Ada")]);
        $this->assertTrue($registry->call("create", new Dictionary(["entityName" => self::orderEntityName, "values" => new Dictionary(["number" => "refused", "customer" => $customer, "numero" => "A-1"])]))->isError);
        $this->assertFalse($registry->call("create", new Dictionary(["entityName" => self::orderEntityName, "values" => new Dictionary(["number" => "corrected", "customer" => $customer])]))->isError);
        $context = $this->context();
        $this->assertSame("corrected", $context->fetch($this->request($context, self::orderEntityName))->map(fn(ManagedObject $order): string => (string)$order->valueForKey("number"))->join(", "));
    }

    /** @throws Throwable */
    #[Test]
    public function aRefusedUpdateLeavesTheRowAsItWas(): void
    {
        $customerID = $this->seedCustomer("Ada");
        $context = $this->context();
        $registry = new ToolRegistry(new ArrayClass([$this->tool($context), $this->tool($context, UpdateTool::class)]));
        $this->assertTrue($registry->call("update", new Dictionary(["entityName" => self::customerEntityName, ManagedObjectObjectIDKey => $customerID, "values" => new Dictionary(["name" => "refused", "nombre" => "x"])]))->isError);
        $this->assertFalse($registry->call("create", new Dictionary(["entityName" => self::orderEntityName, "values" => new Dictionary(["number" => "A-1"])]))->isError);
        $stored = $this->context();
        $this->assertSame("Ada", $stored->fetch($this->request($stored, self::customerEntityName))->first?->valueForKey("name"));
    }

    /** @throws Throwable */
    #[Test]
    public function anUnknownEntityIsNotReportedAsADenial(): void
    {
        Application::shared()->accessPolicy = new DefaultAccessPolicy();
        $result = new ToolRegistry(new ArrayClass([$this->tool()]))->call("create", new Dictionary(["entityName" => "Nope", "values" => new Dictionary(["number" => "A-1"])]));
        $this->assertTrue($result->isError);
        $this->assertStringContainsString("Unknown entity: \"Nope\"", $result->text);
        $this->assertStringNotContainsString("Do not retry", $result->text);
    }

    /**
     * @param ManagedObjectContext|null $context
     * @param class-string<AbstractTool> $toolClass
     * @return AbstractTool
     * @throws Exception
     * @throws ReflectionException
     */
    private function tool(?ManagedObjectContext $context = null, string $toolClass = CreateTool::class): AbstractTool
    {
        $tool = new $toolClass($context ?? $this->context(), $this->descriptor());
        new ReflectionClass(AbstractTool::class)->getProperty("fieldSecurityPolicy")->setValue($tool, new FieldLevelSecurityPolicy(new AuthorizationContext(null, new ArrayClass(), false)));
        return $tool;
    }

    /**
     * @return ManagedObjectContext
     * @throws Exception
     */
    private function context(): ManagedObjectContext
    {
        $coordinator = new PersistentStoreCoordinator(self::model());
        $coordinator->addPersistentStoreWithType(PersistentStoreType::xml, null, $this->storeURL);
        $context = new ManagedObjectContext();
        $context->persistentStoreCoordinator = $coordinator;
        return $context;
    }

    /**
     * @param string $name
     * @return int
     * @throws Exception
     */
    private function seedCustomer(string $name): int
    {
        $context = $this->context();
        $customer = new CreateToolCustomerFixture($context);
        $customer->name = $name;
        $context->save();
        /** @var int */
        return $customer->objectID->referenceObject;
    }

    /**
     * @param Dictionary<mixed> $values
     * @return array<string, mixed>
     * @throws Exception
     * @throws JsonException
     * @throws ReflectionException
     */
    private function create(Dictionary $values): array
    {
        $content = $this->tool()->call(new Dictionary(["entityName" => self::orderEntityName, "values" => $values]))->first;
        $this->assertNotNull($content);
        /** @var array<string, mixed> */
        return json_decode($content->text, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param ManagedObjectContext $context
     * @param string $entityName
     * @return FetchRequest<ManagedObject>
     */
    private function request(ManagedObjectContext $context, string $entityName): FetchRequest
    {
        /** @var FetchRequest<ManagedObject> $request */
        $request = new FetchRequest();
        $request->entity = $context->persistentStoreCoordinator?->managedObjectModel?->entitiesByName[$entityName];
        return $request;
    }

    private static function model(): ManagedObjectModel
    {
        $name = new AttributeDescription();
        $name->name = "name";
        $name->type = AttributeType::string;
        $orders = new RelationshipDescription();
        $orders->name = "orders";
        $orders->lazyDestinationEntityName = self::orderEntityName;
        $orders->lazyInverseRelationshipName = "customer";
        $orders->isToMany = true;
        $orders->isOptional = false;
        $customer = new EntityDescription();
        $customer->name = self::customerEntityName;
        $customer->managedObjectClassName = CreateToolCustomerFixture::class;
        $customer->properties = new ArrayClass([$name, $orders]);
        $number = new AttributeDescription();
        $number->name = "number";
        $number->type = AttributeType::string;
        $customerRelationship = new RelationshipDescription();
        $customerRelationship->name = "customer";
        $customerRelationship->lazyDestinationEntityName = self::customerEntityName;
        $customerRelationship->lazyInverseRelationshipName = "orders";
        $order = new EntityDescription();
        $order->name = self::orderEntityName;
        $order->managedObjectClassName = CreateToolOrderFixture::class;
        $order->properties = new ArrayClass([$number, $customerRelationship]);
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([$customer, $order]);
        return $model;
    }

    /**
     * @return ModelDescriptor
     * @throws ReflectionException
     */
    private function descriptor(): ModelDescriptor
    {
        $customer = new EntitySchema(self::customerEntityName, CreateToolCustomerFixture::class, self::customerEntityName, [], new Dictionary(["name" => new AttributeSchema("name", "string", false)]), new Dictionary(["orders" => new RelationshipSchema("orders", self::orderEntityName, true, false)]));
        $order = new EntitySchema(self::orderEntityName, CreateToolOrderFixture::class, self::orderEntityName, [], new Dictionary(["number" => new AttributeSchema("number", "string", false)]), new Dictionary(["customer" => new RelationshipSchema("customer", self::customerEntityName, false, true)]));
        $schema = new ModelSchema(new Dictionary([self::customerEntityName => $customer, self::orderEntityName => $order]), new PredicateGuide([], [], []));
        $descriptor = new ReflectionClass(ModelDescriptor::class)->newInstanceWithoutConstructor();
        new ReflectionClass(ModelDescriptor::class)->getProperty("schema")->setValue($descriptor, $schema);
        return $descriptor;
    }
}
