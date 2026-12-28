<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Networking\HTTPURLResponse;
use Sabatier\Foundation\Networking\URLCacheStoragePolicy;
use Sabatier\Foundation\Networking\URLProtocol;
use Sabatier\Foundation\Networking\URLRequest;

final class OAuthClientDocumentProtocol extends URLProtocol
{
    public static int $statusCode = HTTPStatusCode::ok;
    public static string $body = "";
    public static int $requestCount = 0;

    #[Override]
    public static function canInit(URLRequest $request): bool
    {
        return true;
    }

    #[Override]
    public function startLoading(): void
    {
        self::$requestCount += 1;
        $this->client?->urlProtocolDidReceiveCacheStoragePolicy($this, new HTTPURLResponse($this->request->url, self::$statusCode), URLCacheStoragePolicy::notAllowed);
        $this->client?->urlProtocolDidLoad($this, self::$body);
        $this->client?->urlProtocolDidFinishLoading($this);
    }

    #[Override]
    public function stopLoading(): void
    {
    }
}
