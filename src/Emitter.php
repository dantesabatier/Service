<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Sabatier\Foundation\Dictionary;
use function Sabatier\Foundation\human_readable_value;

/**
 * Handles emitting an HTTP response to the client, including Content-Length support.
 */
class Emitter
{
    /**
     * Sends the response to the client and ends the process.
     *
     * @param Response $response The response whose status and body are sent.
     * @param Dictionary<mixed> $headers The headers to send.
     * @param string|null $content The body already serialized, or `null` for none.
     * @param bool $useCompression Whether the body may be compressed when the client accepts it.
     */
    public function emit(Response $response, Dictionary $headers, ?string $content = null, bool $useCompression = true): never
    {
        $content ??= "";
        // A stream already sent its status and part of its batches: the response, an error by now, is delivered as its last line.
        if (stream_has_started()) {
            echo "$content\n";
            flush();
            exit(0);
        }
        $contentLength = strlen($content);
        $this->emitHeaders($response, $headers, $contentLength);
        $this->emitContent($content, $useCompression);
        exit(0);
    }

    protected function emitHeaders(Response $response, Dictionary $headers, int $contentLength = 0): void
    {
        if (headers_sent()) {
            die();
        }
        header(sprintf("%s %s %s", $response->httpVersion, $response->statusCode, Response::localizedString($response->statusCode)));
        foreach ($headers as $key => $value) {
            $value
                |> human_readable_value(...)
                |> (fn(string $x): string => sprintf("%s: %s", $key, $x))
                |> header(...);
        }
        if ($contentLength > 0) {
            header(sprintf("Content-Length: %d", $contentLength));
        }
    }

    protected function emitContent(mixed $content, bool $useCompression = true): void
    {
        if ($useCompression && !ob_get_level()) {
            ob_start("ob_gzhandler");
        } elseif (!ob_get_level()) {
            ob_start();
        }
        echo $content;
        ob_flush();
        flush();
    }
}
