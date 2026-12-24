<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Tools;

use Exception;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\AuthorizationType;
use Sabatier\Service\CreatePersistentSpaceOperation;
use Sabatier\Service\MCP\Response\ContentItem;
use function Sabatier\Foundation\fatal_error;
use const Sabatier\CoreData\ManagedObjectEntityNameKey;
use const Sabatier\Service\MCPValuesArgumentKey;

/** @internal */
final class CreateTool extends WriteTool
{
    #[Override]
    protected(set) string $name = "create";
    #[Override]
    protected(set) array $inputSchema = [
        "type" => "object",
        "properties" => [ManagedObjectEntityNameKey => self::entityNameArgument, MCPValuesArgumentKey => ["type" => "object", "description" => "The attributes and relationships of the new row, its related objects included: the whole graph is written in this one call. Send what the user gave. An attribute you omit takes its default — or empty, 0 or now — even when it is not nullable, which only means it refuses null. Never send one marked \"computed\", and meet its \"min\", \"max\", \"minLength\", \"maxLength\" and \"pattern\". " . self::relationshipRules . " Example: {\"number\": \"A-1\", \"customer\": {\"objectID\": 42}, \"items\": [{\"sku\": \"X\", \"quantity\": 2}]} links a customer that exists and creates one item. A field you may not write is discarded."]],
        "required" => [ManagedObjectEntityNameKey, MCPValuesArgumentKey],
    ];
    #[Override]
    public AuthorizationType $authorizationAction {
        get => AuthorizationType::create;
    }

    /**
     * @return ArrayClass<ContentItem>
     * @throws Exception
     */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        $entityName = $this->entityName;
        /** @var Dictionary<mixed> $values */
        $values = $this->arguments[MCPValuesArgumentKey] ?? fatal_error("values is required");
        $entity = $this->entity($entityName);
        $this->assertConcreteEntity($entity);
        $this->assertValues($entityName, $values);
        $relatedObjects = $this->relatedObjects($entityName, $values);
        $shape = $this->shapeFromValues($entityName, $values);
        $row = new CreatePersistentSpaceOperation($this->context, $this->fieldSecurityPolicy, $entity, $values, $this->loadingShape($entityName, $shape))->perform();
        unset($relatedObjects);
        return $this->jsonResult($this->answer($row, $shape));
    }
}
