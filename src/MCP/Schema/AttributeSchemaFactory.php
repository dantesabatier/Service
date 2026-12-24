<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Schema;

use BackedEnum;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\DerivedAttributeDescription;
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
        $isComputed = $attribute instanceof DerivedAttributeDescription;
        if ($enum = $this->resolveEnum($className, $name)) {
            return new AttributeSchema($name, "enum", $attribute->isOptional, enum: $enum, transient: $attribute->isTransient, computed: $isComputed);
        }
        return new AttributeSchema($name, $this->mapType($attribute->type), $attribute->isOptional, transient: $attribute->isTransient, computed: $isComputed, constraints: $isComputed ? [] : $this->constraints($attribute));
    }

    /**
     * @param AttributeDescription $attribute
     * @return array<string, int|float|string>
     */
    private function constraints(AttributeDescription $attribute): array
    {
        $isString = $attribute->type === AttributeType::string;
        $constraints = [];
        if (is_int($minValue = $attribute->minValue) || is_float($minValue)) {
            $constraints[$isString ? "minLength" : "min"] = $minValue;
        }
        if (is_int($maxValue = $attribute->maxValue) || is_float($maxValue)) {
            $constraints[$isString ? "maxLength" : "max"] = $maxValue;
        }
        if ($attribute->regex !== null) {
            $constraints["pattern"] = $attribute->regex;
        }
        return $constraints;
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
