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
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\PersistentStoreCoordinator;
use Sabatier\CoreData\PersistentStoreType;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\UUID;
use Sabatier\Service\AccessConditionResolver;
use Sabatier\Service\AccessPolicy;
use Sabatier\Service\Application;
use Sabatier\Service\AuthorizationContext;
use Sabatier\Service\FieldLevelSecurityPolicy;
use Sabatier\Service\MCP\Schema\AttributeSchema;
use Sabatier\Service\MCP\Schema\EntitySchema;
use Sabatier\Service\MCP\Schema\ModelDescriptor;
use Sabatier\Service\MCP\Schema\ModelSchema;
use Sabatier\Service\MCP\Schema\PredicateGuide;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\MCP\Tools\AbstractTool;
use Sabatier\Service\MCP\Tools\AggregateTool;
use Sabatier\Service\MCP\Tools\CountTool;
use Sabatier\Service\MCP\Tools\FetchTool;
use Sabatier\Service\MCP\Tools\GroupByTool;
use Sabatier\Service\PublicAccessPolicy;

/**
 * @property string $creationDate
 * @property int $amount
 */
final class TemporalVariableEntityFixture extends ManagedObject
{
}

/** Exercises the complete predicate path so a temporal token cannot silently reach Core Data as a literal string. */
final class TemporalVariableResolutionTest extends TestCase
{
    private const string entityName = "TemporalVariable";
    /** @var ArrayClass<URL> */
    private ArrayClass $storeURLs {
        get => $this->storeURLs ??= new ArrayClass();
    }
    private AccessPolicy $previousAccessPolicy;

    #[Override]
    protected function setUp(): void
    {
        $this->previousAccessPolicy = Application::shared()->accessPolicy;
        Application::shared()->accessPolicy = new PublicAccessPolicy();
    }

    #[Override]
    protected function tearDown(): void
    {
        Application::shared()->accessPolicy = $this->previousAccessPolicy;
        $this->storeURLs->forEach(FileManager::default()->removeItem(...));
    }

    /**
     * @return ManagedObjectContext
     * @throws Exception
     */
    private function context(): ManagedObjectContext
    {
        $creationDate = new AttributeDescription();
        $creationDate->name = "creationDate";
        $creationDate->type = AttributeType::string;

        $amount = new AttributeDescription();
        $amount->name = "amount";
        $amount->type = AttributeType::integer32;

        $entity = new EntityDescription();
        $entity->name = self::entityName;
        $entity->managedObjectClassName = TemporalVariableEntityFixture::class;
        $entity->properties = new ArrayClass([$creationDate, $amount]);

        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([$entity]);
        $coordinator = new PersistentStoreCoordinator($model);
        $identifier = new UUID()->uuidString;
        $storeURL = FileManager::default()->temporaryDirectory->appendingPathComponent("temporal-variable-resolution-$identifier.xml");
        $this->storeURLs->append($storeURL);
        $coordinator->addPersistentStoreWithType(PersistentStoreType::xml, null, $storeURL);

        $context = new ManagedObjectContext();
        $context->persistentStoreCoordinator = $coordinator;

        $matching = new TemporalVariableEntityFixture($context);
        $matching->creationDate = (string)(new AccessConditionResolver()->variables["\$WEEK_START"]);
        $matching->amount = 42;

        $other = new TemporalVariableEntityFixture($context);
        $other->creationDate = "2000-01-01";
        $other->amount = 100;
        $context->save();
        return $context;
    }

    /**
     * @return ModelDescriptor
     * @throws ReflectionException
     */
    private function descriptor(): ModelDescriptor
    {
        $attributes = new Dictionary([
            "creationDate" => new AttributeSchema("creationDate", "string", false),
            "amount" => new AttributeSchema("amount", "integer", false),
        ]);
        $entity = new EntitySchema(self::entityName, TemporalVariableEntityFixture::class, self::entityName, [], $attributes, new Dictionary());
        $schema = new ModelSchema(new Dictionary([self::entityName => $entity]), new PredicateGuide([], [], []));
        $descriptor = new ReflectionClass(ModelDescriptor::class)->newInstanceWithoutConstructor();
        new ReflectionClass(ModelDescriptor::class)->getProperty("schema")->setValue($descriptor, $schema);
        return $descriptor;
    }

    /**
     * @param AbstractTool $tool
     * @throws ReflectionException
     */
    private function disableSecurity(AbstractTool $tool): void
    {
        $policy = new FieldLevelSecurityPolicy(new AuthorizationContext(null, new ArrayClass(), false));
        new ReflectionClass(AbstractTool::class)->getProperty("fieldSecurityPolicy")->setValue($tool, $policy);
    }

    /**
     * @param ArrayClass<ContentItem> $result
     * @return array<string, mixed>
     * @throws JsonException
     */
    private function decode(ArrayClass $result): array
    {
        $content = $result->first;
        $this->assertNotNull($content);
        /** @var array<string, mixed> */
        return json_decode($content->text, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return Dictionary<mixed> */
    private function arguments(): Dictionary
    {
        return new Dictionary([
            "entityName" => self::entityName,
            "predicate" => new Dictionary(["format" => "%K == %@", "arguments" => new ArrayClass(["creationDate", "\$WEEK_START"])]),
        ]);
    }

    /** @throws Exception */
    #[Test]
    public function countResolvesTemporalPredicateArguments(): void
    {
        $tool = new CountTool($this->context(), $this->descriptor());
        $this->disableSecurity($tool);
        $this->assertSame(1, $this->decode($tool->call($this->arguments()))["count"]);
    }

    /** @throws Exception */
    #[Test]
    public function aggregateResolvesTemporalPredicateArguments(): void
    {
        $arguments = $this->arguments();
        $arguments["propertiesToFetch"] = new ArrayClass([new Dictionary(["name" => "result", "expression" => new Dictionary(["format" => "median:(%K)", "arguments" => new ArrayClass(["amount"])]), "resultType" => AttributeType::double->value])]);
        $tool = new AggregateTool($this->context(), $this->descriptor());
        $this->disableSecurity($tool);
        $decoded = $this->decode($tool->call($arguments));
        $this->assertEquals(42, $decoded["results"]["result"]);
    }

    /** @throws Exception */
    #[Test]
    public function fetchResolvesTemporalPredicateArguments(): void
    {
        $tool = new FetchTool($this->context(), $this->descriptor());
        $this->disableSecurity($tool);
        $decoded = $this->decode($tool->call($this->arguments()));
        $this->assertSame(1, $decoded["rowCount"]);
    }

    /** @throws Exception */
    #[Test]
    public function groupByResolvesTemporalPredicateArguments(): void
    {
        $arguments = $this->arguments();
        $arguments["propertiesToGroupBy"] = new ArrayClass(["creationDate"]);
        $arguments["propertiesToFetch"] = new ArrayClass(["creationDate", new Dictionary(["name" => "total", "expression" => new Dictionary(["format" => "count:(%K)", "arguments" => new ArrayClass(["amount"])]), "resultType" => AttributeType::integer64->value])]);
        $tool = new GroupByTool($this->context(), $this->descriptor());
        $this->disableSecurity($tool);
        $decoded = $this->decode($tool->call($arguments));
        $this->assertSame(1, $decoded["rowCount"]);
    }

    /**
     * The having predicate is resolved on its own line, independently of the row predicate, so it needs its
     * own case: the group predicate can regress while the row predicate keeps working.
     * @throws Exception
     */
    #[Test]
    public function groupByResolvesTemporalHavingArguments(): void
    {
        $arguments = new Dictionary([
            "entityName" => self::entityName,
            "propertiesToGroupBy" => new ArrayClass(["creationDate"]),
            "propertiesToFetch" => new ArrayClass(["creationDate", new Dictionary(["name" => "total", "expression" => new Dictionary(["format" => "count:(%K)", "arguments" => new ArrayClass(["amount"])]), "resultType" => AttributeType::integer64->value])]),
            "havingPredicate" => new Dictionary(["format" => "%K == %@", "arguments" => new ArrayClass(["creationDate", "\$WEEK_START"])]),
        ]);
        $tool = new GroupByTool($this->context(), $this->descriptor());
        $this->disableSecurity($tool);
        $decoded = $this->decode($tool->call($arguments));
        $this->assertSame(1, $decoded["rowCount"]);
    }
}
