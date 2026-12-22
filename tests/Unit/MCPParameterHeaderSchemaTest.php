<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Service\MCP\MCPParameterHeader;
use Sabatier\Service\MCP\MCPParameterHeaderSchema;

final class MCPParameterHeaderSchemaTest extends TestCase
{
    #[Test]
    public function aSchemaWithoutAnnotationsDeclaresNoHeaders(): void
    {
        $this->assertTrue(new MCPParameterHeaderSchema()->headers(["type" => "object", "properties" => ["query" => ["type" => "string"]]])->isEmpty);
    }

    #[Test]
    public function annotationsAreFoundThroughNestedProperties(): void
    {
        $headers = new MCPParameterHeaderSchema()->headers(["type" => "object", "properties" => [
            "region" => ["type" => "string", "x-mcp-header" => "Region"],
            "filter" => ["type" => "object", "properties" => ["priority" => ["type" => "integer", "x-mcp-header" => "Priority"]]],
        ]]);

        $this->assertSame(["Mcp-Param-Region", "Mcp-Param-Priority"], $headers->map(fn(MCPParameterHeader $header): string => $header->field())->array);
        $this->assertSame(["filter", "priority"], $headers[1]->path->array);
    }

    #[Test]
    public function anAnnotationNamedLikeAKeywordIsStillAProperty(): void
    {
        $headers = new MCPParameterHeaderSchema()->headers(["type" => "object", "properties" => ["items" => ["type" => "boolean", "x-mcp-header" => "Items"]]]);

        $this->assertSame(["items"], $headers[0]->path->array);
    }

    #[Test]
    public function examplesAndDefaultsAreDataNotSchemas(): void
    {
        $schema = ["type" => "object", "properties" => ["query" => ["type" => "string", "default" => ["x-mcp-header" => 1], "examples" => [["x-mcp-header" => "Query"]]]]];

        $this->assertTrue(new MCPParameterHeaderSchema()->headers($schema)->isEmpty);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidSchemaProvider(): iterable
    {
        yield "on the root" => [["type" => "object", "x-mcp-header" => "Root"], "not reachable through properties alone"];
        yield "under items" => [["type" => "object", "properties" => ["tags" => ["type" => "array", "items" => ["type" => "string", "x-mcp-header" => "Tag"]]]], "not reachable through properties alone"];
        yield "under oneOf" => [["type" => "object", "oneOf" => [["properties" => ["mode" => ["type" => "string", "x-mcp-header" => "Mode"]]]]], "not reachable through properties alone"];
        yield "under a definition" => [["type" => "object", "\$defs" => ["mode" => ["type" => "string", "x-mcp-header" => "Mode"]]], "not reachable through properties alone"];
        yield "an empty name" => [["type" => "object", "properties" => ["mode" => ["type" => "string", "x-mcp-header" => ""]]], "the x-mcp-header of mode is not an HTTP header name"];
        yield "a name with a space" => [["type" => "object", "properties" => ["mode" => ["type" => "string", "x-mcp-header" => "Run Mode"]]], "the x-mcp-header of mode is not an HTTP header name"];
        yield "a name ending in a newline" => [["type" => "object", "properties" => ["mode" => ["type" => "string", "x-mcp-header" => "Mode\n"]]], "the x-mcp-header of mode is not an HTTP header name"];
        yield "a name that is not a string" => [["type" => "object", "properties" => ["mode" => ["type" => "string", "x-mcp-header" => 7]]], "the x-mcp-header of mode is not an HTTP header name"];
        yield "a number" => [["type" => "object", "properties" => ["mass" => ["type" => "number", "x-mcp-header" => "Mass"]]], "the x-mcp-header of mass annotates a property that is not an integer, string or boolean"];
        yield "an untyped property" => [["type" => "object", "properties" => ["mass" => ["x-mcp-header" => "Mass"]]], "the x-mcp-header of mass annotates a property that is not an integer, string or boolean"];
        yield "a name declared twice in different case" => [["type" => "object", "properties" => ["a" => ["type" => "string", "x-mcp-header" => "Region"], "b" => ["type" => "string", "x-mcp-header" => "region"]]], "the x-mcp-header region is declared more than once"];
    }

    /**
     * @param array<string, mixed> $schema
     * @param string $reason
     */
    #[Test]
    #[DataProvider("invalidSchemaProvider")]
    public function anInvalidAnnotationIsRefusedWithItsReason(array $schema, string $reason): void
    {
        $this->expectException(InternalInconsistencyException::class);
        $this->expectExceptionMessage($reason);

        new MCPParameterHeaderSchema()->headers($schema);
    }

    /** @return iterable<string, array{mixed, string|null}> */
    public static function valueProvider(): iterable
    {
        yield "a string" => ["us-west", "us-west"];
        yield "an integer" => [42, "42"];
        yield "a negative integer" => [-7, "-7"];
        yield "the largest safe integer" => [9007199254740991, "9007199254740991"];
        yield "an integer above the safe range" => [9007199254740992, null];
        yield "an integer below the safe range" => [-9007199254740992, null];
        yield "a whole float" => [3.0, "3"];
        yield "a fractional float" => [3.5, null];
        yield "true" => [true, "true"];
        yield "false" => [false, "false"];
        yield "a string a header cannot carry" => ["café", "=?base64?Y2Fmw6k=?="];
        yield "a value of another type" => [["us-west"], null];
    }

    #[Test]
    #[DataProvider("valueProvider")]
    public function anArgumentIsConvertedToItsHeaderValue(mixed $argument, ?string $expected): void
    {
        $this->assertSame($expected, new MCPParameterHeader("Region", new ArrayClass(["region"]))->value(new Dictionary(["region" => $argument])));
    }

    #[Test]
    public function aNestedArgumentIsReadAlongItsPath(): void
    {
        $this->assertSame("3", new MCPParameterHeader("Priority", new ArrayClass(["filter", "priority"]))->value(Dictionary::dictionaryWithArray(["filter" => ["priority" => 3]], false)));
    }

    #[Test]
    public function anAbsentArgumentOmitsTheHeader(): void
    {
        $header = new MCPParameterHeader("Priority", new ArrayClass(["filter", "priority"]));

        $this->assertNull($header->value(new Dictionary()));
        $this->assertNull($header->value(new Dictionary(["filter" => "high"])));
    }
}
