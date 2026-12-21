<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMToolDiscovery;
use Sabatier\Service\MCP\Response\ToolDescriptor;

final class LLMToolDiscoveryTest extends TestCase
{
    #[Test]
    public function loadedToolNamesCollectsWhatTheHistoryLoadedOrCalled(): void
    {
        $history = new ArrayClass([
            new LLMMessage(LLMMessageRole::user, "task"),
            new LLMMessage(LLMMessageRole::assistant, null, new ArrayClass([
                new LLMToolCall("1", LLMToolDiscovery::toolName, new Dictionary(["tools" => new ArrayClass(["count", "fetch"])])),
                new LLMToolCall("2", "get_server_time", new Dictionary()),
            ])),
            new LLMMessage(LLMMessageRole::tool, "Loaded", toolCallId: "1"),
        ]);

        $this->assertSame(["count", "fetch", "get_server_time"], $this->discovery()->loadedToolNames($history)->array);
    }

    #[Test]
    public function loadedToolNamesIgnoresALoadAnsweredWithAFailure(): void
    {
        $history = new ArrayClass([
            new LLMMessage(LLMMessageRole::assistant, null, new ArrayClass([new LLMToolCall("1", LLMToolDiscovery::toolName, new Dictionary(["tools" => new ArrayClass(["count"])]))])),
            new LLMMessage(LLMMessageRole::tool, "Submit a plan first.", toolCallId: "1", isError: true),
        ]);

        $this->assertTrue($this->discovery()->loadedToolNames($history)->isEmpty);
    }

    #[Test]
    public function loadedToolNamesIgnoresAMalformedLoadCall(): void
    {
        $history = new ArrayClass([new LLMMessage(LLMMessageRole::assistant, null, new ArrayClass([new LLMToolCall("1", LLMToolDiscovery::toolName, new Dictionary(["tools" => "count"]))]))]);

        $this->assertTrue($this->discovery()->loadedToolNames($history)->isEmpty);
    }

    #[Test]
    public function visibleToolsKeepsTheCoreAndTheLoadedToolsInCatalogueOrder(): void
    {
        $visible = $this->discovery()->visibleTools($this->catalogue(), new ArrayClass(["get_server_time", "unknown"]));

        $this->assertSame(["describe_model", "get_server_time"], $this->names($visible));
    }

    #[Test]
    public function loaderIndexesEveryHiddenToolByItsFirstSentence(): void
    {
        $catalogue = $this->catalogue();
        $loader = $this->discovery()->loader($catalogue, $this->discovery()->visibleTools($catalogue, new ArrayClass()));

        $this->assertNotNull($loader);
        $this->assertSame(LLMToolDiscovery::toolName, $loader->name);
        $this->assertStringContainsString("- count: Counts the rows of an entity.\n- fetch: Fetches rows.\n- get_server_time: Returns the server time.", $loader->description);
        $this->assertStringNotContainsString("describe_model", $loader->description);
        $this->assertStringNotContainsString("Pass a predicate", $loader->description);
        $this->assertStringContainsString("before answering from rows, check whether one of them answers the request", $loader->description);
        $this->assertSame(["tools"], $loader->inputSchema["required"]);
    }

    #[Test]
    public function loaderIsAbsentOnceEveryToolIsVisible(): void
    {
        $catalogue = $this->catalogue();

        $this->assertNull($this->discovery()->loader($catalogue, $catalogue));
    }

    #[Test]
    public function loadReportsWhatItLoadedWhatWasAlreadyAvailableAndWhatIsUnknown(): void
    {
        $catalogue = $this->catalogue();
        $call = new LLMToolCall("1", LLMToolDiscovery::toolName, new Dictionary(["tools" => new ArrayClass(["fetch", "describe_model", "invented"])]));

        $result = $this->discovery()->load($call, $catalogue, $this->discovery()->visibleTools($catalogue, new ArrayClass()));

        $this->assertFalse($result->isError);
        $this->assertSame("Loaded: fetch. Call them from the next turn on.\nAlready available: describe_model.\nUnknown: invented. Load only names the index lists.", $result->text);
    }

    #[Test]
    public function loadOfOnlyUnknownNamesIsACorrectableFailure(): void
    {
        $catalogue = $this->catalogue();
        $call = new LLMToolCall("1", LLMToolDiscovery::toolName, new Dictionary(["tools" => new ArrayClass(["invented"])]));

        $result = $this->discovery()->load($call, $catalogue, $this->discovery()->visibleTools($catalogue, new ArrayClass()));

        $this->assertTrue($result->isError);
        $this->assertSame("Unknown: invented. Load only names the index lists.", $result->text);
    }

    #[Test]
    public function loadRejectsANameThatIsNotInAList(): void
    {
        $catalogue = $this->catalogue();
        $call = new LLMToolCall("1", LLMToolDiscovery::toolName, new Dictionary(["tools" => "fetch"]));

        $result = $this->discovery()->load($call, $catalogue, $this->discovery()->visibleTools($catalogue, new ArrayClass()));

        $this->assertTrue($result->isError);
        $this->assertStringContainsString("must be a JSON array of tool names", $result->text);
    }

    private function discovery(): LLMToolDiscovery
    {
        return new LLMToolDiscovery(new ArrayClass(["describe_model"]));
    }

    /** @return ArrayClass<ToolDescriptor> */
    private function catalogue(): ArrayClass
    {
        return new ArrayClass([
            new ToolDescriptor("describe_model", "Describes the data model.", ["type" => "object"]),
            new ToolDescriptor("count", "Counts the rows of an entity. Pass a predicate to narrow it.", ["type" => "object"]),
            new ToolDescriptor("fetch", "Fetches rows.\nPass a predicate to narrow them.", ["type" => "object"]),
            new ToolDescriptor("get_server_time", "Returns the server time.", ["type" => "object"]),
        ]);
    }

    /**
     * @param ArrayClass<ToolDescriptor> $tools
     * @return list<string>
     */
    private function names(ArrayClass $tools): array
    {
        return $tools->map(fn(ToolDescriptor $tool): string => $tool->name)->array;
    }
}
