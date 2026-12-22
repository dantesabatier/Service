<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\URL;
use Sabatier\Service\Emitter;
use Sabatier\Service\Response;
use Sabatier\Service\StreamEmitter;
use Sabatier\Service\StreamResponse;

final class StreamResponseTest extends TestCase
{
    #[Test]
    public function announcesItselfAsAnUncachedNDJSONStream(): void
    {
        $headerFields = $this->response(new ArrayClass([1]), 1)->allHeaderFields;
        $this->assertSame("application/x-ndjson; charset=utf-8", $headerFields["Content-Type"]);
        $this->assertSame("no-cache", $headerFields["Cache-Control"]);
    }

    /**
     * Chunking is the web server's to apply to a body without a Content-Length. Declared by the application, the
     * header announces a framing the body does not carry, and a client reading the chunks fails on the first one.
     */
    #[Test]
    public function leavesTheTransferEncodingToTheServer(): void
    {
        $this->assertNull($this->response(new ArrayClass([1]), 1)->allHeaderFields["Transfer-Encoding"]);
    }

    #[Test]
    public function streamsThroughTheStreamEmitter(): void
    {
        $this->assertInstanceOf(StreamEmitter::class, $this->response(new ArrayClass([1]), 1)->emitter);
    }

    #[Test]
    public function emitsOneChunkPerFullBatch(): void
    {
        $this->assertSame(["[1,2]", "[3,4]"], $this->chunks(new ArrayClass([1, 2, 3, 4]), 2));
    }

    #[Test]
    public function theTrailingPartialBatchIsEmittedToo(): void
    {
        $this->assertSame(["[1,2]", "[3,4]", "[5]\n"], $this->chunks(new ArrayClass([1, 2, 3, 4, 5]), 2));
    }

    #[Test]
    public function aBodyShorterThanOneBatchIsASingleChunk(): void
    {
        $this->assertSame(["[1,2]\n"], $this->chunks(new ArrayClass([1, 2]), 5));
    }

    #[Test]
    public function anEmptyBodyEmitsNothingAtAll(): void
    {
        $this->assertSame([], $this->chunks(new ArrayClass(), 2));
    }

    #[Test]
    public function aBatchSizeOfOneEmitsEveryItemSeparately(): void
    {
        $this->assertSame(["[1]", "[2]", "[3]"], $this->chunks(new ArrayClass([1, 2, 3]), 1));
    }

    #[Test]
    public function theTransformIsAppliedToEveryItem(): void
    {
        $this->assertSame(["[2,4]", "[6]\n"], $this->chunks(new ArrayClass([1, 2, 3]), 2, fn(int $item): int => $item * 2));
    }

    #[Test]
    public function withoutATransformTheItemsAreSerializedAsTheyCame(): void
    {
        $this->assertSame(["[\"a\",\"b\"]\n"], $this->chunks(new ArrayClass(["a", "b"]), 4));
    }

    #[Test]
    public function zeroFractionsSurviveSerialization(): void
    {
        $this->assertSame(["[1.0,2.5]\n"], $this->chunks(new ArrayClass([1.0, 2.5]), 4));
    }

    #[Test]
    public function iteratingTwiceReplaysTheWholeStream(): void
    {
        $response = $this->response(new ArrayClass([1, 2, 3]), 2);
        $this->assertSame(iterator_to_array($response->getIterator()), iterator_to_array($response->getIterator()));
    }

    /**
     * The body is a lazy collection, not the string an emitter takes as content: the stream emitter walks the
     * response itself, so sending hands it no content. Passing the body failed the emitter's type before any
     * batch went out.
     */
    #[Test]
    public function sendingHandsTheEmitterNoContent(): void
    {
        $response = $this->response(new ArrayClass([1, 2, 3]), 2);
        $response->emitter = new class extends Emitter {
            #[Override]
            public function emit(Response $response, Dictionary $headers, ?string $content = null, bool $useCompression = true): never
            {
                throw new RuntimeException(get_debug_type($content));
            }
        };
        $this->expectExceptionObject(new RuntimeException("null"));
        $response->send();
    }

    /**
     * @param ArrayClass<mixed> $body
     * @param int $chunkSize
     * @param callable|null $transform
     * @return list<string>
     */
    private function chunks(ArrayClass $body, int $chunkSize, ?callable $transform = null): array
    {
        return iterator_to_array($this->response($body, $chunkSize, $transform)->getIterator(), false);
    }

    /**
     * @param ArrayClass<mixed> $body
     * @param int $chunkSize
     * @param callable|null $transform
     * @return StreamResponse
     */
    private function response(ArrayClass $body, int $chunkSize, ?callable $transform = null): StreamResponse
    {
        return new StreamResponse(new URL("http://localhost/orders"), $body, $chunkSize, $transform === null ? null : $transform(...));
    }
}
