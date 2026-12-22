<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\ArrayClass;

/** @internal */
final readonly class EventStreamParser
{
    /**
     * The text after the last blank line is an event the stream never finished, which the SSE specification discards.
     *
     * @param string $body
     * @return ArrayClass<string>
     */
    public function parse(string $body): ArrayClass
    {
        $blocks = new ArrayClass(explode("\n\n", str_replace(["\r\n", "\r"], "\n", $body)));
        $blocks->removeLast(1);
        return $blocks->compactMap($this->data(...));
    }

    private function data(string $block): ?string
    {
        $data = new ArrayClass(explode("\n", $block))->compactMap($this->dataLine(...));
        return $data->isEmpty ? null : $data->join("\n");
    }

    private function dataLine(string $line): ?string
    {
        [$field, $value] = explode(":", $line, 2) + [1 => ""];
        if ($field !== "data") {
            return null;
        }
        return str_starts_with($value, " ") ? substr($value, 1) : $value;
    }
}
