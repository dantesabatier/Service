<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Bundle;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\Predicates\Predicate;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Foundation\URL;
use Sabatier\Service\MCP\Schema\PredicateGuideFactory;
use const Sabatier\Service\MCPPredicateExamplesFilenameDefault;
use const Sabatier\Service\MCPPredicateExamplesFilenameKey;

final class PredicateGuideFactoryTest extends TestCase
{
    /** @var ArrayClass<URL> */
    private ArrayClass $writtenURLs;
    private bool $envWritten = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writtenURLs = new ArrayClass();
    }

    /** @throws Exception */
    protected function tearDown(): void
    {
        $this->writtenURLs->forEach(fn(URL $url) => FileManager::default()->removeItem($url));
        if ($this->envWritten) {
            FileManager::default()->removeItem($this->environmentURL());
            $this->resetProcessInfo();
            $this->envWritten = false;
        }
        parent::tearDown();
    }

    #[Test]
    public function describesEveryFormatPlaceholderTheAdapterAccepts(): void
    {
        $guide = new PredicateGuideFactory()->make();
        $this->assertSame(["%K", "%s", "%@", "%d", "%f"], array_keys($guide->placeholders));
        $this->assertStringContainsString("Key path", $guide->placeholders["%K"]);
    }

    #[Test]
    public function listsTheComparisonAndLogicalOperators(): void
    {
        $operators = new ArrayClass(new PredicateGuideFactory()->make()->operators);
        new ArrayClass(["=", "!=", "<", ">", "<=", ">=", "CONTAINS[cd]", "LIKE[cd]", "IN", "BETWEEN", "ANY", "ALL", "NONE", "AND", "OR", "NOT"])->forEach(fn(string $operator) => $this->assertTrue($operators->containsElement($operator), "missing operator $operator"));
    }

    #[Test]
    public function alwaysCarriesTheBaseExamples(): void
    {
        $examples = new ArrayClass(new PredicateGuideFactory()->make()->examples);
        $this->assertSame(17, $examples->count);
        $this->assertNotNull($examples->first(fn(string $example): bool => str_contains($example, "BETWEEN")));
        $this->assertNotNull($examples->first(fn(string $example): bool => str_contains($example, "IN list")));
        $this->assertNotNull($examples->first(fn(string $example): bool => str_contains($example, "NOT %K IN %@")));
        $this->assertNotNull($examples->first(fn(string $example): bool => str_contains($example, "predicate=\"%K = nil\"")));
        $this->assertNotNull($examples->first(fn(string $example): bool => str_contains($example, "(%K = nil OR NOT %K IN %@)")));
        $this->assertNull($examples->first(fn(string $example): bool => str_contains($example, "BETWEEN") && str_contains($example, "Date")));
    }

    /** @throws Exception */
    #[Test]
    public function everyBaseExampleIsAPredicateThatParses(): void
    {
        new ArrayClass(new PredicateGuideFactory()->make()->examples)->forEach(fn(string $example) => $this->assertNotNull($this->predicate($example), $example));
    }

    /**
     * @param string $title
     * @param bool $matchesBoth
     * @param bool $matchesLarge
     * @param bool $matchesNone
     * @param bool $matchesThree
     * @throws Exception
     */
    #[Test]
    #[DataProvider("relationshipExamples")]
    public function theExamplesOfARelationshipMeanWhatTheySay(string $title, bool $matchesBoth, bool $matchesLarge, bool $matchesNone, bool $matchesThree): void
    {
        $example = new ArrayClass(new PredicateGuideFactory()->make()->examples)->first(fn(string $example): bool => str_starts_with($example, $title));
        $this->assertNotNull($example);
        $predicate = $this->predicate($example);
        $this->assertNotNull($predicate);
        $small = new Dictionary(["name" => "Logo", "quantity" => 5]);
        $large = new Dictionary(["name" => "Cap", "quantity" => 500]);
        $this->assertSame($matchesBoth, $predicate->evaluate(new Dictionary(["products" => new ArrayClass([$small, $large])])));
        $this->assertSame($matchesLarge, $predicate->evaluate(new Dictionary(["products" => new ArrayClass([$large])])));
        $this->assertSame($matchesThree, $predicate->evaluate(new Dictionary(["products" => new ArrayClass([$small, $large, new Dictionary(["name" => "Big logo", "quantity" => 200])])])));
        $this->assertSame($matchesNone, $predicate->evaluate(new Dictionary(["products" => new ArrayClass()])));
    }

    /** @return iterable<string, array{string, bool, bool, bool, bool}> */
    public static function relationshipExamples(): iterable
    {
        yield "ANY" => ["At least one of", true, true, false, true];
        yield "ALL" => ["Every related object", false, true, false, false];
        yield "NONE" => ["No related object", false, true, true, false];
        yield "@count" => ["How many related", false, false, false, true];
        yield "@sum" => ["A total over", true, true, false, true];
        yield "SUBQUERY" => ["Several conditions", false, false, false, true];
    }

    #[Test]
    public function carriesTheRulesEveryPredicateMustFollow(): void
    {
        $rules = new ArrayClass(new PredicateGuideFactory()->make()->rules);
        $this->assertNotNull($rules->first(fn(string $rule): bool => str_contains($rule, "one element per placeholder")));
        $this->assertNotNull($rules->first(fn(string $rule): bool => str_contains($rule, "transient")));
        $this->assertNotNull($rules->first(fn(string $rule): bool => str_contains($rule, "never \"%K NOT IN %@\"")));
        $this->assertNotNull($rules->first(fn(string $rule): bool => str_contains($rule, "never with SQL's IS NULL")));
        $this->assertNotNull($rules->first(fn(string $rule): bool => str_contains($rule, "the day after the last one")));
        $this->assertNotNull($rules->first(fn(string $rule): bool => str_contains($rule, "\$WEEK_START")));
    }

    #[Test]
    public function serializesTheRulesFirst(): void
    {
        $this->assertSame(["rules", "placeholders", "operators", "examples"], array_keys(new PredicateGuideFactory()->make()->jsonSerialize()));
    }

    /** @throws Exception */
    #[Test]
    public function appendsTheExamplesFoundInTheBundleResource(): void
    {
        $this->writeExamples("predicate_guide_fixture.json", "[\"Fixture: predicate=\\\"%K = %s\\\"\"]");
        $examples = new ArrayClass(new PredicateGuideFactory()->make()->examples);
        $this->assertSame(18, $examples->count);
        $this->assertStringContainsString("Fixture:", (string)$examples->last);
    }

    /** @throws Exception */
    #[Test]
    public function fallsBackToTheBaseExamplesWhenTheResourceIsAbsent(): void
    {
        $this->useExamplesFilename("predicate_guide_absent.json");
        $this->assertSame(17, new ArrayClass(new PredicateGuideFactory()->make()->examples)->count);
    }

    /** @throws Exception */
    #[Test]
    public function fallsBackToTheBaseExamplesWhenTheResourceIsEmpty(): void
    {
        $this->writeExamples("predicate_guide_empty.json", "");
        $this->assertSame(17, new ArrayClass(new PredicateGuideFactory()->make()->examples)->count);
    }

    /** @throws Exception */
    #[Test]
    public function fallsBackToTheBaseExamplesWhenTheResourceIsNotValidJSON(): void
    {
        $this->writeExamples("predicate_guide_broken.json", "{not json");
        $this->assertSame(17, new ArrayClass(new PredicateGuideFactory()->make()->examples)->count);
    }

    /** @throws Exception */
    #[Test]
    public function readsTheDefaultFilenameWhenTheEnvironmentNamesNone(): void
    {
        $url = (Bundle::main()->resourceURL ?? Bundle::main()->bundleURL)->appendingPathComponent(MCPPredicateExamplesFilenameDefault);
        FileManager::default()->createFile($url->path, "[\"Default filename copy\"]");
        $this->writtenURLs->append($url);
        $this->resetProcessInfo();
        $examples = new ArrayClass(new PredicateGuideFactory()->make()->examples);
        $this->assertSame(18, $examples->count);
        $this->assertStringContainsString("Default filename copy", (string)$examples->last);
    }

    /** @throws Exception */
    #[Test]
    public function prefersTheLocalizedResourceOverTheBundleRoot(): void
    {
        $this->writeExamples("predicate_guide_localized.json", "[\"Root copy\"]");
        $this->writeExamples("predicate_guide_localized.json", "[\"Localized copy\"]", "en");
        $examples = new ArrayClass(new PredicateGuideFactory()->make()->examples);
        $this->assertStringContainsString("Localized copy", (string)$examples->last);
    }

    /**
     * @param string $example
     * @return Predicate|null
     * @throws Exception
     */
    private function predicate(string $example): ?Predicate
    {
        $this->assertSame(1, preg_match("/predicate=\"(.*)\", arguments=(\[.*])$/", $example, $matches), $example);
        return Predicate::format($matches[1], ArrayClass::arrayWithArray(json_decode($matches[2], true, flags: JSON_THROW_ON_ERROR)));
    }

    /**
     * @param string $filename
     * @param string $contents
     * @param string|null $localization
     * @throws Exception
     */
    private function writeExamples(string $filename, string $contents, ?string $localization = null): void
    {
        $directoryURL = Bundle::main()->resourceURL ?? Bundle::main()->bundleURL;
        if ($localization) {
            $directoryURL = $directoryURL->appendingPathComponent($localization);
        }
        $url = $directoryURL->appendingPathComponent($filename);
        FileManager::default()->createFile($url->path, $contents);
        $this->writtenURLs->append($url);
        $this->useExamplesFilename($filename);
    }

    /**
     * @param string $filename
     * @throws Exception
     */
    private function useExamplesFilename(string $filename): void
    {
        $key = MCPPredicateExamplesFilenameKey;
        FileManager::default()->createFile($this->environmentURL()->path, "$key=$filename\n");
        $this->envWritten = true;
        $this->resetProcessInfo();
    }

    private function environmentURL(): URL
    {
        return FileManager::default()->documentRootDirectory->appendingPathComponent(".env");
    }

    private function resetProcessInfo(): void
    {
        new ReflectionProperty(ProcessInfo::class, "processInfo")->setValue(null, null);
    }
}
