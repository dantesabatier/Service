<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Schema;

use BackedEnum;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\Foundation\Dictionary;

/** Creates the schema of an attribute, with the enum its `validate` method declares when it has one. */
final class AttributeSchemaFactory
{
    /**
     * Creates the schema of one attribute.
     *
     * @param string $className The managed object class that declares the attribute.
     * @param string $name The attribute name.
     * @param AttributeDescription $attribute The attribute as the model describes it.
     * @return AttributeSchema The schema an MCP client reads.
     */
    public function make(string $className, string $name, AttributeDescription $attribute): AttributeSchema
    {
        if ($enum = $this->resolveEnum($className, $name)) {
            return new AttributeSchema($name, "enum", $attribute->isOptional, enum: $enum, transient: $attribute->isTransient);
        }
        return new AttributeSchema($name, $this->mapType($attribute->type), $attribute->isOptional, transient: $attribute->isTransient);
    }

    private function mapType(AttributeType $type): string
    {
        return match ($type) {
            AttributeType::integer16, AttributeType::integer32, AttributeType::integer64 => "integer",
            AttributeType::float, AttributeType::double, AttributeType::decimal => "float",
            AttributeType::boolean => "boolean",
            AttributeType::date => "date",
            AttributeType::string, AttributeType::uuid, AttributeType::uri => "string",
            default => "mixed",
        };
    }

    private function resolveEnum(string $className, string $attribute): ?EnumSchema
    {
        if (!class_exists($className)) {
            return null;
        }
        $reflection = new ReflectionClass($className);
        $method = "validate" . ucfirst($attribute);
        if (!$reflection->hasMethod($method)) {
            return null;
        }
        $parameter = $reflection->getMethod($method)->getParameters()[0] ?? null;
        $type = $parameter?->getType();
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $candidate) {
            if ($candidate instanceof ReflectionNamedType && enum_exists($candidate->getName())) {
                /** @var class-string<BackedEnum> $enum */
                $enum = $candidate->getName();
                /** @var Dictionary<string|int> $cases */
                $cases = new Dictionary();
                foreach ($enum::cases() as $case) {
                    $cases[$case->name] = $case->value;
                }
                return new EnumSchema($enum, $cases);
            }
        }
        return null;
    }
}
