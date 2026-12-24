<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Schema;

use JsonSerializable;
use Override;

/**
 * Describes an attribute on an entity in the model schema returned by describe_model.
 */
final readonly class AttributeSchema implements JsonSerializable
{
    /**
     * @param string $name The attribute name.
     * @param string $type The JSON Schema type of its values.
     * @param bool $nullable Whether it accepts no value.
     * @param string|null $label The localized description, or `null` when the vocabulary has none.
     * @param list<string> $aliases Other words a user may call it by.
     * @param EnumSchema|null $enum The values it accepts, or `null` when it is not an enum.
     * @param bool $transient Whether it is computed rather than stored.
     * @param bool $computed Whether the system writes it on every save, over any value sent for it.
     * @param array<string, int|float|string> $constraints What a value must meet to be saved: `min`, `max`, `minLength`, `maxLength` or `pattern`.
     */
    public function __construct(public string $name, public string $type, public bool $nullable, public ?string $label = null, public array $aliases = [], public ?EnumSchema $enum = null, public bool $transient = false, public bool $computed = false, public array $constraints = [])
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $data = ["type" => $this->type, "nullable" => $this->nullable];
        // Declared only when true: a transient attribute cannot be used in a predicate or a sort descriptor against a SQL store, and the client has no other way to tell one apart. Persisted attributes are the majority, so marking only the exception keeps the schema short.
        if ($this->transient) {
            $data["transient"] = true;
        }
        if ($this->computed) {
            $data["computed"] = true;
        }
        $data = [...$data, ...$this->constraints];
        if ($this->label !== null) {
            $data["es"] = $this->label;
        }
        if ($this->aliases !== []) {
            $data["aliases"] = $this->aliases;
        }
        if ($this->enum !== null) {
            $data["enumClass"] = $this->enum->className;
            $data["cases"] = $this->enum->cases;
        }
        return $data;
    }
}
