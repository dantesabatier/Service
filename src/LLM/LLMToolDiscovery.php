<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Service\MCP\Response\ToolDescriptor;

/**
 * Advertises a fixed core of the catalogue and lets the model load every other tool by name from an index.
 *
 * What is loaded is derived from the history rather than kept as state: a tool counts as loaded once a load
 * call in the history requested it and was not answered with a failure, or once the model called it, so a
 * conversation replayed across requests keeps its tools and the same history always advertises the same list.
 */
final readonly class LLMToolDiscovery
{
    public const string toolName = "load_tools";
    private const string argumentName = "tools";

    /** @param ArrayClass<string> $alwaysLoadedToolNames The names of the tools advertised on every turn. */
    public function __construct(public ArrayClass $alwaysLoadedToolNames)
    {
    }

    /**
     * Returns the names the history loaded, through a load call or by calling the tool.
     *
     * @param ArrayClass<LLMMessage> $history The conversation the next turn continues.
     * @return ArrayClass<string>
     */
    public function loadedToolNames(ArrayClass $history): ArrayClass
    {
        $failedCallIDs = $history->compactMap(fn(LLMMessage $message): ?string => $message->role === LLMMessageRole::tool && $message->isError ? $message->toolCallId : null);
        return $history->flatMap(fn(LLMMessage $message): ArrayClass => $message->role === LLMMessageRole::assistant ? $message->toolCalls ?? new ArrayClass() : new ArrayClass())->flatMap(fn(LLMToolCall $call): ArrayClass => match (true) {
            $call->name !== self::toolName => new ArrayClass([$call->name]),
            $failedCallIDs->containsElement($call->id) => new ArrayClass(),
            default => $this->requestedToolNames($call) ?? new ArrayClass(),
        });
    }

    /**
     * Returns the catalogue tools to advertise: the core and the loaded ones, in catalogue order.
     *
     * @param ArrayClass<ToolDescriptor> $catalogue Every tool the executor can run.
     * @param ArrayClass<string> $loadedToolNames The names already loaded.
     * @return ArrayClass<ToolDescriptor>
     */
    public function visibleTools(ArrayClass $catalogue, ArrayClass $loadedToolNames): ArrayClass
    {
        return $catalogue->filter(fn(ToolDescriptor $tool): bool => $this->alwaysLoadedToolNames->containsElement($tool->name) || $loadedToolNames->containsElement($tool->name));
    }

    /**
     * Describes the loading tool with an index of the tools not yet visible, or returns `null` when none is left.
     *
     * @param ArrayClass<ToolDescriptor> $catalogue Every tool the executor can run.
     * @param ArrayClass<ToolDescriptor> $visibleTools The tools already advertised.
     * @return ToolDescriptor|null
     */
    public function loader(ArrayClass $catalogue, ArrayClass $visibleTools): ?ToolDescriptor
    {
        $hidden = $this->hiddenTools($catalogue, $visibleTools);
        if ($hidden->isEmpty) {
            return null;
        }
        $index = $hidden->map(fn(ToolDescriptor $tool): string => "- $tool->name: {$this->summary($tool)}")->join("\n");
        return new ToolDescriptor(
            self::toolName,
            "Loads tools from the index below. They compute what fetched rows do not answer on their own: before answering from rows, check whether one of them answers the request, and load it instead of working the answer out from the data. Load every tool the task needs in one call; a loaded tool is callable with its full schema from the next turn on.\n\n$index",
            [
                "type" => "object",
                "properties" => [
                    self::argumentName => ["type" => "array", "items" => ["type" => "string"], "minItems" => 1, "description" => "The names of the tools to load, as the index lists them."],
                ],
                "required" => [self::argumentName],
                "additionalProperties" => false,
            ],
            "Load Tools"
        );
    }

    /**
     * Answers a load call: the tools it names become visible on the next turn, and a call naming none of the hidden tools is a correctable failure.
     *
     * @param LLMToolCall $call The load call the model made.
     * @param ArrayClass<ToolDescriptor> $catalogue Every tool the executor can run.
     * @param ArrayClass<ToolDescriptor> $visibleTools The tools advertised on the turn that made the call.
     * @return LLMToolExecutionResult
     */
    public function load(LLMToolCall $call, ArrayClass $catalogue, ArrayClass $visibleTools): LLMToolExecutionResult
    {
        $requested = $this->requestedToolNames($call);
        if ($requested === null) {
            return new LLMToolExecutionResult("`" . self::argumentName . "` must be a JSON array of tool names, such as [\"get_server_time\"].", true);
        }
        $hidden = $this->hiddenTools($catalogue, $visibleTools)->map(fn(ToolDescriptor $tool): string => $tool->name);
        $loaded = $requested->filter(fn(string $name): bool => $hidden->containsElement($name));
        $alreadyVisible = $requested->filter(fn(string $name): bool => $visibleTools->contains(fn(ToolDescriptor $tool): bool => $tool->name === $name));
        $unknown = $requested->filter(fn(string $name): bool => !$hidden->containsElement($name) && !$alreadyVisible->containsElement($name));
        $lines = new ArrayClass();
        if (!$loaded->isEmpty) {
            $lines->append("Loaded: {$loaded->join(", ")}. Call them from the next turn on.");
        }
        if (!$alreadyVisible->isEmpty) {
            $lines->append("Already available: {$alreadyVisible->join(", ")}.");
        }
        if (!$unknown->isEmpty) {
            $lines->append("Unknown: {$unknown->join(", ")}. Load only names the index lists.");
        }
        return new LLMToolExecutionResult($lines->join("\n"), $loaded->isEmpty && $alreadyVisible->isEmpty);
    }

    /**
     * @param LLMToolCall $call
     * @return ArrayClass<string>|null
     */
    private function requestedToolNames(LLMToolCall $call): ?ArrayClass
    {
        $names = $call->arguments[self::argumentName];
        if (!$names instanceof ArrayClass || $names->isEmpty || $names->contains(fn(mixed $name): bool => !is_string($name))) {
            return null;
        }
        /** @var ArrayClass<string> $names */
        return $names;
    }

    /**
     * @param ArrayClass<ToolDescriptor> $catalogue
     * @param ArrayClass<ToolDescriptor> $visibleTools
     * @return ArrayClass<ToolDescriptor>
     */
    private function hiddenTools(ArrayClass $catalogue, ArrayClass $visibleTools): ArrayClass
    {
        return $catalogue->filter(fn(ToolDescriptor $tool): bool => !$visibleTools->contains(fn(ToolDescriptor $visible): bool => $visible->name === $tool->name));
    }

    private function summary(ToolDescriptor $tool): string
    {
        return (preg_split("/(?<=[.!?])\s|\R/u", trim($tool->description), 2) ?: [""])[0];
    }
}
