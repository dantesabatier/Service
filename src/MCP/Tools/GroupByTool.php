<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Tools;

use Override;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\FetchRequestResultType;
use const Sabatier\CoreData\ManagedObjectEntityNameKey;

/** @internal */
class GroupByTool extends FetchTool
{
    /** @var array<array-key, mixed> The arguments a grouped or computed query adds to the ordinary ones. */
    protected const array computationSchema = [
        "propertiesToFetch" => ["type" => "array", "description" => "What each row holds: an attribute name, or a computed property {\"name\": \"revenue\", \"expression\": {\"format\": \"sum:(%K)\", \"arguments\": [\"total\"]}, \"resultType\": 2}. Functions are Core Data expression functions — sum:, average:, min:, max:, count:, median:, mode:, stddev:. resultType is the attribute type of the result: 2 integer, 4 double."],
        "propertiesToGroupBy" => ["type" => "array", "description" => "Attribute names to group by, e.g. [\"creationDate\"]. Every grouped key path must also appear in propertiesToFetch."],
        "havingPredicate" => ["type" => "object", "description" => "Filters the groups after aggregating. Repeat the expression of the computed property, not its name: {\"format\": \"sum:(%K) > %d\", \"arguments\": [\"total\", 1000]}. Filter raw rows with predicate instead."],
    ];

    #[Override]
    protected(set) string $name = "group_by";
    #[Override]
    protected(set) array $inputSchema = ["type" => "object", "properties" => [...self::requestSchema, ...self::computationSchema], "required" => [ManagedObjectEntityNameKey, "propertiesToFetch", "propertiesToGroupBy"]];
    /** @var FetchRequest A grouped or computed query answers dictionaries, one per group, rather than objects. */
    #[Override]
    protected FetchRequest $fetchRequest {
        get {
            $request = parent::$fetchRequest::get();
            $request->resultType = FetchRequestResultType::dictionaryResultType;
            return $request;
        }
    }

    /**
     * @param int $rowCount How many rows came back.
     * @return string
     */
    #[Override]
    protected function summary(int $rowCount): string
    {
        $ending = $this->isLimitReached($rowCount) ? ", which is the fetchLimit: there may be more, so do not report it as the total. Omit fetchLimit to get them all" : " — result is final, do not retry";
        return "Grouped {$this->arguments[ManagedObjectEntityNameKey]}. $rowCount group(s) returned$ending";
    }
}
