<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Tools;

use Exception;
use Override;
use Sabatier\CoreData\FetchRequest;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\MCP\ToolCallToFetchRequestAdapter;
use Sabatier\Service\ReadPersistentSpaceOperation;
use const Sabatier\CoreData\ManagedObjectEntityNameKey;
use const Sabatier\Service\MCPPredicateArgumentKey;

/**
 * @internal
 * @psalm-consistent-constructor
 * @phpstan-consistent-constructor
 */
class FetchTool extends AbstractTool
{
    /** @var array<array-key, mixed> The arguments every query tool accepts, named after the fetch request properties they set. */
    protected const array requestSchema = [
        ManagedObjectEntityNameKey => ["type" => "string", "description" => "Required. Entity name from the data model — call describe_model first if unsure."],
        MCPPredicateArgumentKey => ["type" => "object", "description" => "Filters the rows: {\"format\": \"%K == %@\", \"arguments\": [...]}. %K for key paths, %@ for strings/objects, %d for integers, %f for floats, one argument per placeholder in order."],
        "serialization" => ["type" => "object", "description" => "The shape of each row, nested to any depth: {\"name\": true, \"customer\": {\"name\": true}}. objectID and entityName come back on every row and every nested object without asking: never list them, and to follow a relationship name at least one of its real attributes. Omit to return every attribute."],
        "sortDescriptors" => ["type" => "array", "description" => "Sort order: [{\"key\": \"creationDate\", \"ascending\": false}]."],
        "fetchLimit" => ["type" => "integer", "description" => "Maximum rows to return. Omit for all of them."],
        "fetchOffset" => ["type" => "integer"],
        "fetchBatchSize" => ["type" => "integer"],
        "includesSubentities" => ["type" => "boolean", "description" => "Whether a fetch on an abstract entity includes the rows of its concrete sub-entities. True by default."],
        "returnsDistinctResults" => ["type" => "boolean"],
    ];

    #[Override]
    protected(set) string $name = "fetch";
    #[Override]
    protected(set) bool $isReadOnly = true;
    #[Override]
    protected(set) bool $isOpenWorld = false;
    #[Override]
    protected(set) array $inputSchema = ["type" => "object", "properties" => self::requestSchema, "required" => [ManagedObjectEntityNameKey]];
    /** @var FetchRequest The request this call reads through, built from the arguments the way `ReadPersistentSpaceResponseStrategy` builds one from an HTTP request. */
    protected FetchRequest $fetchRequest {
        get => $this->fetchRequest ??= new ToolCallToFetchRequestAdapter($this->arguments, $this->context)->fetchRequest;
    }

    /**
     * @return ArrayClass<ContentItem>
     * @throws Exception
     */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        $rows = new ReadPersistentSpaceOperation($this->context, $this->fieldSecurityPolicy, $this->fetchRequest)->perform();
        return $this->jsonResult(["rowCount" => $rows->count, "results" => $rows, "summary" => $this->summary($rows->count)]);
    }

    /**
     * It is placed last in the result, after the rows, deliberately: a model attends most to the beginning and the end of what it is given, and the summary is where the "this is the whole answer, do not run the same query again" instruction lives. Ahead of the rows it lands in the middle — the one position that gets read least, and precisely where a long result set buries it.
     *
     * @param int $rowCount How many rows came back.
     * @return string
     */
    protected function summary(int $rowCount): string
    {
        $parts = new ArrayClass(["Fetched {$this->arguments[ManagedObjectEntityNameKey]}"]);
        if (($predicate = $this->arguments[MCPPredicateArgumentKey]) instanceof Dictionary) {
            $parts->append("filter: {$predicate["format"]}");
        }
        $parts->append($this->isLimitReached($rowCount) ? "$rowCount row(s) returned, which is the fetchLimit: there may be more, so do not report it as the total. Use count to know how many there are, or omit fetchLimit to get them all" : "$rowCount row(s) returned — result is final, do not retry");
        return $parts->join(". ");
    }

    protected function isLimitReached(int $rowCount): bool
    {
        $limit = $this->fetchRequest->fetchLimit;
        return $limit > 0 && $rowCount >= $limit;
    }
}
