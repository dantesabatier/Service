<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use InvalidArgumentException;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\CompareOptions;
use Sabatier\Foundation\Dictionary;
use function Sabatier\Foundation\string_matches;

/** @internal */
final readonly class MCPParameterHeaderSchema
{
    private const string annotation = "x-mcp-header";
    private const string properties = "properties";
    private const string token = "[!#$%&'*+.^_`|~0-9A-Za-z-]+";

    /**
     * @param array<array-key, mixed> $inputSchema
     * @return ArrayClass<MCPParameterHeader>
     * @throws InvalidArgumentException When an annotation violates the revision's constraints.
     */
    public function headers(array $inputSchema): ArrayClass
    {
        $headers = $this->collect(Dictionary::dictionaryWithArray($inputSchema, false), new ArrayClass(), true);
        $names = $headers->map(fn(MCPParameterHeader $header): string => strtolower($header->name));
        $duplicate = $names->first(fn(string $name, int $index): bool => $names->firstIndex(fn(string $other): bool => $other === $name) !== $index);
        return $duplicate === null ? $headers : throw new InvalidArgumentException("the x-mcp-header $duplicate is declared more than once");
    }

    /**
     * @param mixed $node
     * @param ArrayClass<string> $path
     * @param bool $isReachable
     * @return ArrayClass<MCPParameterHeader>
     */
    private function collect(mixed $node, ArrayClass $path, bool $isReachable): ArrayClass
    {
        return match (true) {
            $node instanceof Dictionary => $this->schema($node, $path, $isReachable),
            $node instanceof ArrayClass => $node->flatMap(fn(mixed $element): ArrayClass => $this->collect($element, $path, false)),
            default => new ArrayClass(),
        };
    }

    /**
     * @param Dictionary<mixed> $schema
     * @param ArrayClass<string> $path
     * @param bool $isReachable
     * @return ArrayClass<MCPParameterHeader>
     */
    private function schema(Dictionary $schema, ArrayClass $path, bool $isReachable): ArrayClass
    {
        $name = $schema[self::annotation];
        $own = $name === null ? new ArrayClass() : new ArrayClass([$this->header($name, $schema, $path, $isReachable)]);
        return $own->appendingContentsOf($schema->keys->flatMap(function (string $keyword) use ($schema, $path, $isReachable): ArrayClass {
            $value = $schema[$keyword];
            return match (true) {
                $keyword === self::properties && $value instanceof Dictionary => $this->properties($value, $path, $isReachable),
                new ArrayClass(["enum", "const", "default", "examples"])->containsElement($keyword) => new ArrayClass(),
                default => $this->collect($value, $path, false),
            };
        }));
    }

    /**
     * @param Dictionary<mixed> $properties
     * @param ArrayClass<string> $path
     * @param bool $isReachable
     * @return ArrayClass<MCPParameterHeader>
     */
    private function properties(Dictionary $properties, ArrayClass $path, bool $isReachable): ArrayClass
    {
        return $properties->keys->flatMap(fn(string $property): ArrayClass => $this->collect($properties[$property], $path->appending($property), $isReachable));
    }

    /**
     * @param mixed $name
     * @param Dictionary<mixed> $schema
     * @param ArrayClass<string> $path
     * @param bool $isReachable
     * @return MCPParameterHeader
     */
    private function header(mixed $name, Dictionary $schema, ArrayClass $path, bool $isReachable): MCPParameterHeader
    {
        $property = $path->join(".");
        return match (true) {
            !$isReachable || $path->isEmpty => throw new InvalidArgumentException("an x-mcp-header is not reachable through properties alone"),
            !is_string($name) || !ctype_print($name) || !string_matches($name, self::token, CompareOptions::quoted) => throw new InvalidArgumentException("the x-mcp-header of $property is not an HTTP header name"),
            !new ArrayClass(["integer", "string", "boolean"])->containsElement($schema["type"]) => throw new InvalidArgumentException("the x-mcp-header of $property annotates a property that is not an integer, string or boolean"),
            default => new MCPParameterHeader($name, $path),
        };
    }
}
