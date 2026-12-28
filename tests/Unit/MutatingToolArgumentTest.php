<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Exception;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Foundation\Nil;
use Sabatier\Service\AccessPolicy;
use Sabatier\Service\Application;
use Sabatier\Service\MCP\Schema\ModelDescriptor;
use Sabatier\Service\MCP\Tools\AbstractTool;
use Sabatier\Service\MCP\Tools\CreateTool;
use Sabatier\Service\MCP\Tools\DeleteTool;
use Sabatier\Service\MCP\Tools\UpdateTool;
use Sabatier\Service\PublicAccessPolicy;

/**
 * Fixes the arguments each mutating tool insists on before it reaches the store, and the shape it
 * advertises to the model. Executing the mutation is not exercised: that needs a store.
 */
final class MutatingToolArgumentTest extends TestCase
{
    private AccessPolicy $previousAccessPolicy;

    #[Override]
    protected function setUp(): void
    {
        $this->previousAccessPolicy = Application::shared()->accessPolicy;
        Application::shared()->accessPolicy = new PublicAccessPolicy();
    }

    #[Override]
    protected function tearDown(): void
    {
        Application::shared()->accessPolicy = $this->previousAccessPolicy;
    }

    /** @return iterable<string, array{class-string<AbstractTool>, array<string, mixed>, string}> */
    public static function missingArgumentProvider(): iterable
    {
        yield "update without an entity" => [UpdateTool::class, ["objectID" => 1, "values" => []], "entityName is required"];
        yield "update without an objectID" => [UpdateTool::class, ["entityName" => "Order", "values" => []], "objectID is required"];
        yield "update without values" => [UpdateTool::class, ["entityName" => "Order", "objectID" => 1], "values is required"];
        yield "delete without an entity" => [DeleteTool::class, ["objectID" => 1], "entityName is required"];
        yield "delete without an objectID" => [DeleteTool::class, ["entityName" => "Order"], "objectID is required"];
        yield "create without an entity" => [CreateTool::class, ["values" => []], "entityName is required"];
        yield "create without values" => [CreateTool::class, ["entityName" => "Order"], "values is required"];
    }

    /**
     * @param class-string<AbstractTool> $toolClass
     * @param array<string, mixed> $arguments
     * @param string $expected
     * @throws Exception
     */
    #[Test]
    #[DataProvider("missingArgumentProvider")]
    public function aMissingArgumentIsRefusedBeforeTheStoreIsTouched(string $toolClass, array $arguments, string $expected): void
    {
        try {
            $this->tool($toolClass)->call(new Dictionary($arguments));
            $this->fail("A missing argument must be refused.");
        } catch (InternalInconsistencyException $exception) {
            $this->assertStringContainsString($expected, (string)$exception->error->localizedFailureReason);
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function objectValuesProvider(): iterable
    {
        yield "an object" => [new Dictionary(["note" => Nil::nil(), "isValid" => true])];
        yield "the JSON text of that object" => ["{\"note\": null, \"isValid\": true}"];
    }

    /** @throws ReflectionException */
    #[Test]
    #[DataProvider("objectValuesProvider")]
    public function valuesAreReadHoweverTheModelWroteTheObject(mixed $values): void
    {
        $read = $this->values($values);
        $this->assertTrue($read["isValid"]);
        $this->assertInstanceOf(Nil::class, $read["note"]);
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadableValuesProvider(): iterable
    {
        yield "plain text" => ["mark it as valid"];
        yield "malformed JSON" => ["{\"isValid\": tr"];
        yield "the JSON text of a list" => ["[1, 2]"];
        yield "a list" => [new ArrayClass([1, 2])];
        yield "a number" => [5];
    }

    /** @throws ReflectionException */
    #[Test]
    #[DataProvider("unreadableValuesProvider")]
    public function valuesThatAreNotAnObjectAreRefusedForTheModelToCorrect(mixed $values): void
    {
        try {
            $this->values($values);
            $this->fail("Values that are not an object must be refused.");
        } catch (InternalInconsistencyException $exception) {
            $this->assertStringContainsString("values must be a JSON object", (string)$exception->error->localizedFailureReason);
        }
    }

    /** @return iterable<string, array{class-string<AbstractTool>, string, list<string>}> */
    public static function toolShapeProvider(): iterable
    {
        yield "update" => [UpdateTool::class, "update", ["entityName", "objectID", "values"]];
        yield "delete" => [DeleteTool::class, "delete", ["entityName", "objectID"]];
        yield "create" => [CreateTool::class, "create", ["entityName", "values"]];
    }

    /**
     * @param class-string<AbstractTool> $toolClass
     * @param string $name
     * @param list<string> $required
     * @throws ReflectionException
     */
    #[Test]
    #[DataProvider("toolShapeProvider")]
    public function eachToolAdvertisesItsNameAndRequiredArguments(string $toolClass, string $name, array $required): void
    {
        $tool = $this->tool($toolClass);
        $this->assertSame($name, $tool->name);
        $this->assertSame("object", $tool->inputSchema["type"]);
        $this->assertSame($required, $tool->inputSchema["required"]);
    }

    /** @return iterable<string, array{class-string<AbstractTool>}> */
    public static function toolProvider(): iterable
    {
        yield "update" => [UpdateTool::class];
        yield "delete" => [DeleteTool::class];
        yield "create" => [CreateTool::class];
    }

    /**
     * @param class-string<AbstractTool> $toolClass
     * @throws ReflectionException
     */
    #[Test]
    #[DataProvider("toolProvider")]
    public function aMutatingToolNeverClaimsToBeReadOnly(string $toolClass): void
    {
        $tool = $this->tool($toolClass);
        $this->assertFalse($tool->isReadOnly);
    }

    /**
     * @param class-string<AbstractTool> $toolClass
     * @throws ReflectionException
     */
    #[Test]
    #[DataProvider("toolProvider")]
    public function aMutatingToolStaysWithinTheModelItKnows(string $toolClass): void
    {
        $this->assertFalse($this->tool($toolClass)->isOpenWorld);
    }

    /**
     * Every mutating tool is advertised as destructive, create included: the annotation is the
     * conservative hint a client uses to decide whether to confirm, not a claim about deletion.
     *
     * @param class-string<AbstractTool> $toolClass
     * @throws ReflectionException
     */
    #[Test]
    #[DataProvider("toolProvider")]
    public function everyMutatingToolIsAdvertisedAsDestructive(string $toolClass): void
    {
        $this->assertTrue($this->tool($toolClass)->isDestructive);
    }

    /**
     * @param mixed $values
     * @return Dictionary<mixed>
     * @throws ReflectionException
     */
    private function values(mixed $values): Dictionary
    {
        $tool = $this->tool(UpdateTool::class);
        new ReflectionProperty(AbstractTool::class, "arguments")->setValue($tool, new Dictionary(["values" => $values]));
        return new ReflectionProperty(UpdateTool::class, "values")->getValue($tool);
    }

    /**
     * @param class-string<AbstractTool> $toolClass
     * @return AbstractTool
     * @throws ReflectionException
     */
    private function tool(string $toolClass): AbstractTool
    {
        return new $toolClass(new ReflectionClass(ManagedObjectContext::class)->newInstanceWithoutConstructor(), new ReflectionClass(ModelDescriptor::class)->newInstanceWithoutConstructor());
    }
}
