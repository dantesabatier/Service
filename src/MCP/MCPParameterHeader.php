<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;

/** @internal */
final readonly class MCPParameterHeader
{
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

    /** @param Dictionary<mixed> $arguments */
    public function value(Dictionary $arguments): ?string
    {
        $value = $this->path->reduce($arguments,
            /** @param mixed $node */
            fn(mixed &$node, string $key): mixed => $node = $node instanceof Dictionary ? $node[$key] : null);
        $text = match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? "true" : "false",
            is_int($value) => (string)$value,
            is_float($value) && floor($value) === $value => (string)(int)$value,
            default => null,
        };
        return $text === null ? null : new MCPHeaderValue($text)->encoded;
    }
}
