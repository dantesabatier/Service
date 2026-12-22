<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionMethod;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\URL;
use Sabatier\Service\Emitter;
use Sabatier\Service\Response;
use Sabatier\Service\StreamEmitter;

final class EmitterTest extends TestCase
{
    private int $bufferLevel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bufferLevel = ob_get_level();
    }

    protected function tearDown(): void
    {
        while (ob_get_level() > $this->bufferLevel) {
            ob_end_clean();
        }
        parent::tearDown();
    }

    /** @throws ReflectionException */
    #[Test]
    public function writesTheContentOutUncompressed(): void
    {
        $this->assertSame("hello", $this->capture(new Emitter(), "hello"));
    }

    /** @throws ReflectionException */
    #[Test]
    public function writesAnEmptyBodyWithoutOutput(): void
    {
        $this->assertSame("", $this->capture(new Emitter(), ""));
    }

    /** @throws ReflectionException */
    #[Test]
    public function reusesAnAlreadyOpenBufferRatherThanNestingAnother(): void
    {
        ob_start();
        ob_start();
        $level = ob_get_level();
        $this->emitContent(new Emitter(), "hello", false);
        $this->assertSame($level, ob_get_level());
        ob_end_clean();
        ob_end_clean();
    }

    /** @throws ReflectionException */
    #[Test]
    public function compressionIsOnlyConsideredWhenNoBufferIsOpenSoTheContentIsWrittenEitherWay(): void
    {
        $this->assertSame("hello", $this->captureCompressed(new Emitter(), "hello"));
    }

    /** @throws ReflectionException */
    #[Test]
    public function flushesItsOwnBufferOutToTheEnclosingOne(): void
    {
        ob_start();
        ob_start();
        $this->emitContent(new Emitter(), "hello", false);
        $inner = (string)ob_get_clean();
        $outer = (string)ob_get_clean();
        $this->assertSame("", $inner);
        $this->assertSame("hello", $outer);
    }

    /** @throws ReflectionException */
    #[Test]
    public function emittingHeadersLeavesTheResponseIntact(): void
    {
        $response = $this->response();
        new ReflectionMethod(Emitter::class, "emitHeaders")->invoke(new Emitter(), $response, new Dictionary(["X-Trace" => "abc"]), 12);
        $this->assertSame(HTTPStatusCode::ok, $response->statusCode);
    }

    /** @throws ReflectionException */
    #[Test]
    public function emittingHeadersWithoutAContentLengthIsAccepted(): void
    {
        new ReflectionMethod(Emitter::class, "emitHeaders")->invoke(new Emitter(), $this->response(), new Dictionary(["X-Trace" => "abc"]));
        $this->assertFalse(headers_sent());
    }

    /** @throws ReflectionException */
    #[Test]
    public function theStreamEmitterWritesEachChunkOnItsOwnLine(): void
    {
        $this->assertSame("first\nsecond\nthird\n", $this->capture(new StreamEmitter(), ["first", "second", "third"]));
    }

    /** @throws ReflectionException */
    #[Test]
    public function theStreamEmitterWritesNothingForAnEmptySequence(): void
    {
        $this->assertSame("", $this->capture(new StreamEmitter(), []));
    }

    /** @throws ReflectionException */
    #[Test]
    public function theStreamEmitterStringifiesEachChunk(): void
    {
        $this->assertSame("1\n2\n", $this->capture(new StreamEmitter(), [1, 2]));
    }

    private function response(): Response
    {
        return new Response(new URL("http://localhost/orders"), HTTPStatusCode::ok, new Dictionary(), null);
    }

    /**
     * Emitter flushes into the enclosing buffer and StreamEmitter leaves its output in place, so both levels are read.
     * @param Emitter $emitter
     * @param mixed $content
     * @return string
     * @throws ReflectionException
     */
    private function capture(Emitter $emitter, mixed $content): string
    {
        return $this->captureWith($emitter, $content, false);
    }

    /**
     * @param Emitter $emitter
     * @param mixed $content
     * @return string
     * @throws ReflectionException
     * @noinspection PhpSameParameterValueInspection
     */
    private function captureCompressed(Emitter $emitter, mixed $content): string
    {
        return $this->captureWith($emitter, $content, true);
    }

    /**
     * @param Emitter $emitter
     * @param mixed $content
     * @param bool $useCompression
     * @return string
     * @throws ReflectionException
     */
    private function captureWith(Emitter $emitter, mixed $content, bool $useCompression): string
    {
        ob_start();
        ob_start();
        $this->emitContent($emitter, $content, $useCompression);
        $inner = (string)ob_get_clean();
        return ob_get_clean() . $inner;
    }

    /**
     * @param Emitter $emitter
     * @param mixed $content
     * @param bool $useCompression
     * @throws ReflectionException
     */
    private function emitContent(Emitter $emitter, mixed $content, bool $useCompression): void
    {
        new ReflectionMethod($emitter::class, "emitContent")->invoke($emitter, $content, $useCompression);
    }
}
