<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\PersistentStoreCoordinator;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\MCP\ToolCallToFetchRequestAdapter;

final class ToolCallToFetchRequestAdapterTest extends TestCase
{
    private const string entityName = "AdaptedEntity";

    /**
     * @param string $format
     * @param list<mixed> $arguments
     * @throws Exception
     */
    #[Test]
    #[DataProvider("matchingPredicates")]
    public function acceptsOneArgumentPerPlaceholder(string $format, array $arguments): void
    {
        $this->assertNotNull($this->fetchRequest(["predicate" => $this->format($format, $arguments)])->predicate);
    }

    /** @return iterable<string, array{string, list<mixed>}> */
    public static function matchingPredicates(): iterable
    {
        yield "every value as an argument" => ["%K = %d AND %K = %s", ["n", 1, "label", "a"]];
        yield "a key path written in the format" => ["n = %d", [1]];
        yield "no placeholders" => ["n = 1 AND label = nil", []];
        yield "a null argument" => ["%K = %@", ["label", null]];
        yield "a list counts as one" => ["%K IN %@", ["n", new ArrayClass([1, 2, 3])]];
        yield "a percent sign inside single quotes" => ["label = '%d' AND n = %d", [1]];
        yield "a percent sign inside double quotes" => ["label = \"%K\" AND n = %d", [1]];
        yield "an escaped quote before a placeholder" => ["label = 'it\\'s %s' AND n = %d", [1]];
    }

    /**
     * @param string $format
     * @param list<mixed> $arguments
     * @param string $message
     * @throws Exception
     */
    #[Test]
    #[DataProvider("mismatchedPredicates")]
    public function rejectsArgumentsThatDoNotMatchThePlaceholders(string $format, array $arguments, string $message): void
    {
        $this->expectExceptionMessage($message);
        $this->fetchRequest(["predicate" => $this->format($format, $arguments)]);
    }

    /** @return iterable<string, array{string, list<mixed>, string}> */
    public static function mismatchedPredicates(): iterable
    {
        yield "the key path both written and passed" => ["%K = %d AND n = %d", ["n", 0, "n", 732], "The number of arguments (4) does not match the number of placeholders (3)"];
        yield "a missing value" => ["%K = %d AND n = %d", ["n", 0], "The number of arguments (2) does not match the number of placeholders (3)"];
        yield "arguments without placeholders" => ["n = 1", [1], "The number of arguments (1) does not match the number of placeholders (0)"];
    }

    /** @throws Exception */
    #[Test]
    public function rejectsAMismatchInTheHavingPredicate(): void
    {
        $this->expectExceptionMessage("does not match the number of placeholders (2)");
        $this->fetchRequest(["havingPredicate" => $this->format("%K > %d", ["n"])]);
    }

    /** @throws Exception */
    #[Test]
    public function rejectsAMismatchInAComputedProperty(): void
    {
        $this->expectExceptionMessage("does not match the number of placeholders (1)");
        $this->fetchRequest(["propertiesToFetch" => new ArrayClass([new Dictionary(["name" => "total", "expression" => $this->format("sum:(%K)", ["n", "label"])])])]);
    }

    /**
     * @param string $format
     * @param list<mixed> $arguments
     * @return Dictionary<mixed>
     */
    private function format(string $format, array $arguments): Dictionary
    {
        return new Dictionary(["format" => $format, "arguments" => new ArrayClass($arguments)]);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return FetchRequest
     * @throws Exception
     */
    private function fetchRequest(array $arguments): FetchRequest
    {
        $n = new AttributeDescription();
        $n->name = "n";
        $n->type = AttributeType::integer32;
        $label = new AttributeDescription();
        $label->name = "label";
        $label->type = AttributeType::string;
        $entity = new EntityDescription();
        $entity->name = self::entityName;
        $entity->properties = new ArrayClass([$n, $label]);
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([$entity]);
        $context = new ManagedObjectContext();
        $context->persistentStoreCoordinator = new PersistentStoreCoordinator($model);
        return new ToolCallToFetchRequestAdapter(new Dictionary(["entityName" => self::entityName, ...$arguments]), $context)->fetchRequest;
    }
}
