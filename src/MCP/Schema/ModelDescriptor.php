<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Schema;

/** Describes the data model to an MCP client: its entities, localized, and the guide to writing predicates over them. */
final class ModelDescriptor
{
    /** @var ModelSchema The localized schema, built once. */
    private(set) ModelSchema $schema {
        get => $this->schema ??= new ModelSchema($this->localizer->apply($this->extractor->extract(), $this->vocabulary->load()), $this->predicateGuide->make());
    }

    /**
     * @param ModelSchemaExtractor $extractor Reads the schema off the managed object model.
     * @param VocabularyRepository $vocabulary Supplies the localized names.
     * @param SchemaLocalizer $localizer Applies the vocabulary to the schema.
     * @param PredicateGuideFactory $predicateGuide Builds the predicate syntax guide.
     */
    public function __construct(private readonly ModelSchemaExtractor $extractor, private readonly VocabularyRepository $vocabulary, private readonly SchemaLocalizer $localizer, private readonly PredicateGuideFactory $predicateGuide)
    {
    }
}
