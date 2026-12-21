<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Schema;

use Locale;
use Sabatier\Foundation\Bundle;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\ProcessInfo;
use const Sabatier\Service\MCPPredicateExamplesFilenameDefault;
use const Sabatier\Service\MCPPredicateExamplesFilenameKey;

/**
 * Builds the `PredicateGuide` included in the model schema.
 *
 * Provides the LLM with the format specifiers, comparison operators, and
 * predicate examples it needs to construct valid fetch predicates. Examples
 * are loaded from a localized JSON bundle resource; the filename can be
 * overridden via the `MCPPredicateExamplesFilenameKey` environment variable.
 */
final readonly class PredicateGuideFactory
{
    public function make(): PredicateGuide
    {
        return new PredicateGuide(
            [
                "%K" => "Key path — use dot notation to traverse relationships (e.g. \"area.name\", \"category.name\")",
                "%s" => "String, boolean, string enum value, or array (for IN and BETWEEN). For BETWEEN pass a two-element array: predicate=\"%K BETWEEN %s\", arguments=[\"creationDate\", [\"2025-01-01\", \"2025-01-31\"]]",
                "%@" => "Alias of %s (object placeholder retained for format-string compatibility).",
                "%d" => "Integer or integer enum value",
                "%f" => "Float",
            ],
            [
                "=", "!=", "<", ">", "<=", ">=",
                "CONTAINS[cd]", "LIKE[cd]", "IN", "BETWEEN",
                "AND", "OR", "NOT",
            ],
            [...$this->baseExamples(), ...$this->loadExamples()],
            $this->rules()
        );
    }

    /**
     * @return list<string>
     */
    private function rules(): array
    {
        return [
            "The number of arguments must equal the number of placeholders exactly — one element per placeholder, in the same order. %K counts as a placeholder: if %K appears twice, the key path must appear twice in arguments.",
            "Match the placeholder to the attribute type: string, boolean, mixed, array (for IN and BETWEEN) and string enum value → %s; integer, objectID and integer enum value → %d; float → %f.",
            "For an enum attribute, the schema's \"cases\" map gives each case name its value. Pass the value, never the case name: with {\"completed\": 2}, pass 2 with %d, not \"completed\" with %s.",
            "Use dot paths to filter across relationships (\"customer.name\"). For partial text search use CONTAINS[cd], never LIKE[cd] with wildcards.",
            "Pass dates as ISO 8601 strings (\"2025-01-01\").",
            "An attribute the schema marks \"transient\": true has no column behind it, so a predicate or sort descriptor that references one cannot be evaluated: fetch the candidate rows with a persistent predicate and filter or sort the transient value from the results yourself.",
            "Each sort descriptor needs a non-empty \"key\" and an optional \"ascending\" boolean (default true): [{\"key\": \"creationDate\", \"ascending\": false}].",
            "Temporal variables can stand for an argument and are resolved server-side before the placeholders are evaluated: \$TODAY and \$NOW (Y-m-d\\TH:i:s), \$WEEK_START and \$WEEK_END (Monday and Sunday), \$MONTH_START and \$MONTH_END, \$YEAR_START and \$YEAR_END, all Y-m-d except \$NOW. Example: predicate=\"%K BETWEEN %s\", arguments=[\"creationDate\", [\"\$WEEK_START\", \"\$WEEK_END\"]].",
        ];
    }

    /**
     * @return list<string>
     */
    private function baseExamples(): array
    {
        return [
            "Equality (string): predicate=\"%K = %s\", arguments=[\"name\", \"Acme\"]",
            "Equality (integer enum — pass the mapped value, never the case name): predicate=\"%K = %d\", arguments=[\"status\", 2]",
            "Equality (string enum — pass the mapped value, never the case name): predicate=\"%K = %s\", arguments=[\"status\", \"active\"]",
            "Comparison: predicate=\"%K > %d\", arguments=[\"total\", 1000]",
            "Date range with BETWEEN (preferred — key path appears once): predicate=\"%K BETWEEN %@\", arguments=[\"creationDate\", [\"2025-01-01\", \"2025-01-31\"]]",
            "Date range with AND (key path must be repeated for each %K): predicate=\"%K >= %s AND %K < %s\", arguments=[\"creationDate\", \"2025-01-01\", \"creationDate\", \"2025-02-01\"]",
            "Relationship: predicate=\"%K = %s\", arguments=[\"customer.name\", \"Acme\"]",
            "IN list: predicate=\"%K IN %@\", arguments=[\"status\", [\"active\", \"pending\"]]",
        ];
    }

    /**
     * @return list<string>
     */
    private function loadExamples(): array
    {
        $filename = ProcessInfo::processInfo()->environment[MCPPredicateExamplesFilenameKey] ?? MCPPredicateExamplesFilenameDefault;
        $bundle = Bundle::main();
        // A localized lookup only ever looks inside that language's directory, so a locale with no directory of its own would leave the guide without examples, silently. Retrying without the localization keeps `Resources/<lang>/` as the preferred location and the bundle root as the fallback.
        if (!($url = $bundle->url($filename, localization: Locale::getPrimaryLanguage(Locale::getDefault())) ?? $bundle->url($filename))) {
            return [];
        }
        if (!($contents = FileManager::default()->contents($url->path))) {
            return [];
        }
        return json_decode($contents, true) ?? [];
    }
}
