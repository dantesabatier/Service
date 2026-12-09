<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;

/** @internal */
final readonly class MCPParameterHeader
{
    private const int maximumSafeInteger = 9007199254740991;

    /**
     * @param string $name
     * @param ArrayClass<string> $path
     */
    public function __construct(public string $name, public ArrayClass $path)
    {
    }

    public function field(): string
    {
        return "Mcp-Param-$this->name";
    }

    /**
     * @param Dictionary<mixed> $arguments
     * @return string|null
     */
    public function value(Dictionary $arguments): ?string
    {
        $value = $this->path->reduce($arguments,
            /**
             * @param mixed $node
             * @param string $key
             * @return mixed
             */
            fn(mixed &$node, string $key): mixed => $node = $node instanceof Dictionary ? $node[$key] : null);
        $text = match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? "true" : "false",
            is_int($value) && abs($value) <= self::maximumSafeInteger => (string)$value,
            is_float($value) && floor($value) === $value && abs($value) <= self::maximumSafeInteger => (string)(int)$value,
            default => null,
        };
        return $text === null ? null : new MCPHeaderValue($text)->encoded;
    }
}
