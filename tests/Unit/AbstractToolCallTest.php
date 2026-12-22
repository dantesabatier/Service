<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Exception;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\MCP\Tools\AbstractTool;
use Sabatier\Service\MCP\Tools\ToolRegistry;
use Throwable;

final class AbstractToolCallTest extends TestCase
{
    /** @throws Exception */
    #[Test]
    public function aToolIsAuthorizedBeforeItsCoreRuns(): void
    {
        $tool = $this->tool(CoreCallProbeTool::class);
        $this->assertSame("executeCore", $tool->call(new Dictionary())->first?->text);
        $this->assertSame(["authorize", "executeCore"], $tool->steps->array);
    }

    /** @throws Throwable */
    #[Test]
    public function theRegistryInvokesAToolThroughCall(): void
    {
        $tool = $this->tool(CoreCallProbeTool::class);
        $steps = $tool->steps;
        $this->assertFalse(new ToolRegistry(new ArrayClass([$tool]))->call("call_probe", new Dictionary())->isError);
        $this->assertSame(["authorize", "executeCore"], $steps->array);
    }

    /**
     * @template T of CallProbeTool
     * @param class-string<T> $toolClass
     * @return T
     * @throws ReflectionException
     * @noinspection PhpIncompatibleReturnTypeInspection, PhpSameParameterValueInspection
     */
    private function tool(string $toolClass): CallProbeTool
    {
        return new ReflectionClass($toolClass)->newInstanceWithoutConstructor();
    }
}

abstract class CallProbeTool extends AbstractTool
{
    /** @var ArrayClass<string> */
    public ArrayClass $steps {
        get => $this->steps ??= new ArrayClass();
    }
    #[Override]
    protected(set) string $name = "call_probe";
    #[Override]
    protected(set) array $inputSchema = ["type" => "object"];
    #[Override]
    public ?string $authorizationResource {
        get {
            $this->steps->append("authorize");
            return null;
        }
    }

    /**
     * @param string $step
     * @return ArrayClass<ContentItem>
     */
    protected function record(string $step): ArrayClass
    {
        $this->steps->append($step);
        return new ArrayClass([new ContentItem("text", $step)]);
    }
}


final class CoreCallProbeTool extends CallProbeTool
{
    /** @return ArrayClass<ContentItem> */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        return $this->record("executeCore");
    }
}
