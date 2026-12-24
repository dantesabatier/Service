<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Schema;

use Sabatier\Foundation\Dictionary;

/**
 * Applies vocabulary entries to an extracted schema, adding descriptions and aliases.
 *
 * Merges the vocabulary loaded by `VocabularyRepository` into the raw
 * `Dictionary<EntitySchema>` produced by `ModelSchemaExtractor`, replacing
 * bare names with human-readable labels.
 */
final class SchemaLocalizer
{
    /**
     * Returns the entities with the descriptions and aliases of the vocabulary, and the attributes it marks `"computed": true`: the model only knows the derived ones, not those the class recalculates in its own `willSave()`.
     *
     * @param Dictionary<EntitySchema> $entities The extracted entities, by name.
     * @param array<array-key, mixed> $vocabulary The decoded vocabulary file.
     * @return Dictionary<EntitySchema> The localized entities, by name.
     */
    public function apply(Dictionary $entities, array $vocabulary): Dictionary
    {
        $entitiesVocabulary = $vocabulary["entities"] ?? [];
        $attributesVocabulary = $vocabulary["attributes"] ?? [];
        foreach ($entities as $name => $entity) {
            $entityVocabulary = $entitiesVocabulary[$name] ?? [];
            /** @var Dictionary<AttributeSchema> $localizedAttributes */
            $localizedAttributes = new Dictionary();
            foreach ($entity->attributes as $attrName => $attribute) {
                $key = "$name.$attrName";
                $data = $attributesVocabulary[$key] ?? [];
                $localizedAttributes[$attrName] = new AttributeSchema($attribute->name, $attribute->type, $attribute->nullable, $data["description"] ?? null, $data["aliases"] ?? [], $attribute->enum, $attribute->transient, $attribute->computed || ($data["computed"] ?? false) === true, $attribute->constraints);
            }
            $entities[$name] = new EntitySchema($entity->name, $entity->className, $entityVocabulary["description"] ?? $name, $entityVocabulary["aliases"] ?? [], $localizedAttributes, $entity->relationships, $entity->abstract);
        }
        return $entities;
    }
}
