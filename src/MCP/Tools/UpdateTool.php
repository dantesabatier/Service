<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Tools;

use Exception;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\UpdatePersistentSpaceOperation;
use function Sabatier\Foundation\fatal_error;
use const Sabatier\CoreData\ManagedObjectEntityNameKey;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;
use const Sabatier\Service\MCPValuesArgumentKey;

/** @internal */
final class UpdateTool extends WriteTool
{
    #[Override]
    protected(set) string $name = "update";
    #[Override]
    protected(set) array $inputSchema = [
        "type" => "object",
        "properties" => [ManagedObjectEntityNameKey => self::entityNameArgument, ManagedObjectObjectIDKey => ["type" => "integer", "description" => "Always required. The row to update."], MCPValuesArgumentKey => ["type" => "object", "description" => "Only what changes: {\"status\": 2} is a valid update, and what you omit stays as it is. Never send an attribute marked \"computed\", and meet its \"min\", \"max\", \"minLength\", \"maxLength\" and \"pattern\". " . self::relationshipRules . " A to-many relationship is always the COMPLETE list: a row you leave out is unlinked, or deleted when its deleteRule is \"cascade\". So fetch the list first. With items 7 and 8 stored, {\"items\": [{\"objectID\": 7}, {\"objectID\": 8}, {\"sku\": \"X\"}]} adds one, {\"items\": [{\"objectID\": 7, \"quantity\": 5}, {\"objectID\": 8}]} changes the first, and {\"items\": [{\"objectID\": 7}]} removes the second. When you send only relationships, add one attribute of the row itself with its current value, or what the row computes from them is not updated. A field you may not write is discarded."]],
        "required" => [ManagedObjectEntityNameKey, ManagedObjectObjectIDKey, MCPValuesArgumentKey],
    ];

    /**
     * @return ArrayClass<ContentItem>
     * @throws Exception
     */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        $entityName = $this->entityName;
        /** @var int $objectID */
        $objectID = $this->arguments[ManagedObjectObjectIDKey] ?? fatal_error("objectID is required");
        /** @var Dictionary<mixed> $values */
        $values = $this->arguments[MCPValuesArgumentKey] ?? fatal_error("values is required");
        !$values->isEmpty ?: fatal_error("values is empty: name at least one field to change.");
        $this->assertValues($entityName, $values);
        $relatedObjects = $this->relatedObjects($entityName, $values);
        $shape = $this->shapeFromValues($entityName, $values);
        $row = new UpdatePersistentSpaceOperation($this->context, $this->fieldSecurityPolicy, $this->entity($entityName), $objectID, $values, $this->loadingShape($entityName, $shape))->perform();
        unset($relatedObjects);
        return $this->jsonResult($this->answer($row, $shape));
    }
}
