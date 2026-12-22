<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Exception;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Foundation\URL;
use Sabatier\Service\DefaultStaticResourcePolicy;
use const Sabatier\Service\StaticResourceMaxAgeDefault;
use const Sabatier\Service\StaticResourceOptionalMaxAgeDefault;

/**
 * Exercises DefaultStaticResourcePolicy against the real filesystem, mirroring how
 * ResourceManager resolves a request path into an absolute resource URL.
 */
final class DefaultStaticResourcePolicyTest extends TestCase
{
    private DefaultStaticResourcePolicy $policy;
    /** @var ArrayClass<URL> */
    private ArrayClass $createdItems {
        get => $this->createdItems ??= new ArrayClass();
    }
    private bool $envWritten = false;

    #[Override]
    protected function setUp(): void
    {
        $this->policy = new DefaultStaticResourcePolicy();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->createdItems->forEach(FileManager::default()->removeItem(...));
        if ($this->envWritten) {
            FileManager::default()->removeItem($this->resolve(".env"));
            $this->resetProcessInfo();
        }
    }

    /**
     * The policy reads the environment through the ProcessInfo singleton, which would go on answering for the file it read first.
     * @param string $contents
     * @throws Exception
     */
    private function writeEnv(string $contents): void
    {
        FileManager::default()->createFile("{$this->documentRoot()}.env", $contents);
        $this->envWritten = true;
        $this->resetProcessInfo();
    }

    private function resetProcessInfo(): void
    {
        $property = new ReflectionProperty(ProcessInfo::class, "processInfo");
        $property->setValue(null, null);
    }

    private function documentRoot(): string
    {
        return rtrim(FileManager::default()->documentRootDirectory->path, "/") . "/";
    }

    private function resolve(string $requestPath): URL
    {
        return FileManager::default()->documentRootDirectory->appendingPathComponent($requestPath);
    }

    private function writeFile(string $absolutePath): void
    {
        $fileManager = FileManager::default();
        $createdItem = URL::fileURL($absolutePath);
        $directory = $createdItem->deletingLastPathComponent();
        for ($current = $directory; !$fileManager->fileExists($current->path); $current = $current->deletingLastPathComponent()) {
            $createdItem = $current;
        }
        $fileManager->createDirectory($directory, true);
        $fileManager->createFile($absolutePath, "/* fixture */");
        $this->createdItems->append($createdItem);
    }

    /** @throws Exception */
    #[Test]
    public function publicBundleResourceIsCacheableImmutableWithLongMaxAge(): void
    {
        $this->writeFile("{$this->documentRoot()}vendor/__policy_probe_asset.css");
        $disposition = $this->policy->evaluate($this->resolve("/vendor/__policy_probe_asset.css"));
        $this->assertTrue($disposition->shouldHandle);
        $this->assertTrue($disposition->cacheable);
        $this->assertTrue($disposition->immutable);
        $this->assertSame(StaticResourceMaxAgeDefault, $disposition->maxAge);
    }

    /** @throws Exception */
    #[Test]
    public function uploadInSharedPublicDirectoryIsCacheableButRevalidated(): void
    {
        $this->writeFile("{$this->documentRoot()}Public/__policy_probe_upload.png");
        $disposition = $this->policy->evaluate($this->resolve("/Public/__policy_probe_upload.png"));
        $this->assertTrue($disposition->shouldHandle);
        $this->assertTrue($disposition->cacheable);
        $this->assertTrue($disposition->isProtectedContentAvailable);
        $this->assertFalse($disposition->immutable);
        $this->assertSame(0, $disposition->maxAge);
    }

    /** @throws Exception */
    #[Test]
    public function nonPublicResourceIsHandledButNotCacheable(): void
    {
        $this->writeFile("{$this->documentRoot()}tests/Fixtures/__policy_probe_private.css");
        $disposition = $this->policy->evaluate($this->resolve("/tests/Fixtures/__policy_probe_private.css"));
        $this->assertTrue($disposition->shouldHandle);
        $this->assertFalse($disposition->cacheable);
        $this->assertFalse($disposition->immutable);
        $this->assertSame(0, $disposition->maxAge);
    }

    /** @throws Exception */
    #[Test]
    public function optionalBrowserResourceIsCacheableWithShortMaxAgeAndMutable(): void
    {
        $disposition = $this->policy->evaluate($this->resolve("/favicon.ico"));
        $this->assertTrue($disposition->isOptional);
        $this->assertTrue($disposition->cacheable);
        $this->assertFalse($disposition->immutable);
        $this->assertSame(StaticResourceOptionalMaxAgeDefault, $disposition->maxAge);
    }

    /** @throws Exception */
    #[Test]
    public function missingNonOptionalResourceIsNotHandled(): void
    {
        $disposition = $this->policy->evaluate($this->resolve("/__policy_probe_missing.js"));
        $this->assertFalse($disposition->shouldHandle);
        $this->assertFalse($disposition->cacheable);
    }

    /** @throws Exception */
    #[Test]
    public function resourceInConfiguredPublicDirectoryIsCacheableImmutable(): void
    {
        $this->writeFile("{$this->documentRoot()}__PolicyProbeBuild/assets/app-ABCD1234.js");
        $this->writeEnv("STATIC_PUBLIC_DIRECTORIES=__PolicyProbeBuild");
        $disposition = new DefaultStaticResourcePolicy()->evaluate($this->resolve("/__PolicyProbeBuild/assets/app-ABCD1234.js"));
        $this->assertTrue($disposition->cacheable);
        $this->assertTrue($disposition->immutable);
        $this->assertSame(StaticResourceMaxAgeDefault, $disposition->maxAge);
    }

    /** @throws Exception */
    #[Test]
    public function resourceInUnconfiguredDirectoryIsNotCacheable(): void
    {
        $this->writeFile("{$this->documentRoot()}__PolicyProbeBuild/assets/app-ABCD1234.js");
        $this->writeEnv("STATIC_PUBLIC_DIRECTORIES=SomeOtherDir");
        $disposition = new DefaultStaticResourcePolicy()->evaluate($this->resolve("/__PolicyProbeBuild/assets/app-ABCD1234.js"));
        $this->assertTrue($disposition->shouldHandle);
        $this->assertFalse($disposition->cacheable);
    }

    /** @throws Exception */
    #[Test]
    public function existingHiddenFileIsNotHandled(): void
    {
        $this->writeFile("{$this->documentRoot()}.__policy_probe_hidden");
        $disposition = $this->policy->evaluate($this->resolve("/.__policy_probe_hidden"));
        $this->assertFalse($disposition->shouldHandle);
        $this->assertFalse($disposition->cacheable);
        $this->assertFalse($disposition->allowEmptyResponse);
    }

    /** @throws Exception */
    #[Test]
    public function fileUnderHiddenDirectoryIsNotHandled(): void
    {
        $this->writeFile("{$this->documentRoot()}.__policy_probe_dir/HEAD");
        $disposition = $this->policy->evaluate($this->resolve("/.__policy_probe_dir/HEAD"));
        $this->assertFalse($disposition->shouldHandle);
        $this->assertFalse($disposition->cacheable);
    }

    /** @throws Exception */
    #[Test]
    public function nestedHiddenFileIsNotHandled(): void
    {
        $this->writeFile("{$this->documentRoot()}__PolicyProbeNest/.__policy_probe_secret");
        $disposition = $this->policy->evaluate($this->resolve("/__PolicyProbeNest/.__policy_probe_secret"));
        $this->assertFalse($disposition->shouldHandle);
    }

    /** @throws Exception */
    #[Test]
    public function parentTraversalIsNotHandled(): void
    {
        $disposition = $this->policy->evaluate($this->resolve("/../../etc/passwd"));
        $this->assertFalse($disposition->shouldHandle);
        $this->assertFalse($disposition->cacheable);
    }

    /** @throws Exception */
    #[Test]
    public function visibleFileNextToHiddenSiblingIsHandled(): void
    {
        $this->writeFile("{$this->documentRoot()}__PolicyProbeVisible/app.css");
        $disposition = $this->policy->evaluate($this->resolve("/__PolicyProbeVisible/app.css"));
        $this->assertTrue($disposition->shouldHandle);
    }
}
