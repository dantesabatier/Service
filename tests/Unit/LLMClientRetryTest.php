<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionMethod;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Networking\HTTPURLResponse;
use Sabatier\Foundation\URL;
use Sabatier\Service\LLM\StandardLLMClient;

/**
 * Covers how the transport classifies a provider response and paces its retries.
 *
 * `send()` itself is not exercised here: it drives a real `URLSession`, and the suite has no seam for faking one. What it decides with — which statuses are worth another attempt, and how long to wait before it — is pure and is tested directly.
 */
final class LLMClientRetryTest extends TestCase
{
    /** @throws ReflectionException */
    #[Test]
    public function rateLimitingAndServerFailuresAreWorthRetrying(): void
    {
        $this->assertTrue($this->isRetryable(HTTPStatusCode::tooManyRequests));
        $this->assertTrue($this->isRetryable(HTTPStatusCode::internalServerError));
        $this->assertTrue($this->isRetryable(HTTPStatusCode::badGateway));
        $this->assertTrue($this->isRetryable(HTTPStatusCode::serviceUnavailable));
        $this->assertTrue($this->isRetryable(HTTPStatusCode::gatewayTimeout));
        $this->assertTrue($this->isRetryable(HTTPStatusCode::requestTimeout));
    }

    /** @throws ReflectionException */
    #[Test]
    public function faultsTheCallerCausedAreNotRetried(): void
    {
        $this->assertFalse($this->isRetryable(HTTPStatusCode::unauthorized));
        $this->assertFalse($this->isRetryable(HTTPStatusCode::forbidden));
        $this->assertFalse($this->isRetryable(HTTPStatusCode::badRequest));
        $this->assertFalse($this->isRetryable(HTTPStatusCode::notFound));
        $this->assertFalse($this->isRetryable(HTTPStatusCode::ok));
    }

    /** @throws ReflectionException */
    #[Test]
    public function delayDoublesWithEveryAttempt(): void
    {
        $client = new StandardLLMClient();

        $this->assertSame(1.0, $this->retryDelay($client, 0, null));
        $this->assertSame(2.0, $this->retryDelay($client, 1, null));
        $this->assertSame(4.0, $this->retryDelay($client, 2, null));
    }

    /** @throws ReflectionException */
    #[Test]
    public function delayNeverExceedsItsCeiling(): void
    {
        $client = new StandardLLMClient();

        $this->assertSame(30.0, $this->retryDelay($client, 20, null));
    }

    /** @throws ReflectionException */
    #[Test]
    public function providersRetryAfterWinsOverTheComputedDelay(): void
    {
        $client = new StandardLLMClient();

        $this->assertSame(7.0, $this->retryDelay($client, 0, $this->responseRetryingAfter("7")));
    }

    /** @throws ReflectionException */
    #[Test]
    public function anOversizedRetryAfterIsStillCapped(): void
    {
        $client = new StandardLLMClient();

        $this->assertSame(30.0, $this->retryDelay($client, 0, $this->responseRetryingAfter("3600")));
    }

    /** @throws ReflectionException */
    #[Test]
    public function aDateFormattedRetryAfterFallsBackToTheComputedDelay(): void
    {
        $client = new StandardLLMClient();

        $this->assertSame(1.0, $this->retryDelay($client, 0, $this->responseRetryingAfter("Wed, 21 Oct 2015 07:28:00 GMT")));
    }

    /** @throws ReflectionException */
    #[Test]
    public function aFailureWithoutAStatusIsReportedAsNoResponseAtAll(): void
    {
        $this->assertSame("The LLM provider returned no response", $this->failureReason(null, null));
    }

    /** @throws ReflectionException */
    #[Test]
    public function aFailingStatusIsNamedInTheFailureReason(): void
    {
        $this->assertSame("The LLM provider returned HTTP 503", $this->failureReason(HTTPStatusCode::serviceUnavailable, null));
    }

    /** @throws ReflectionException */
    #[Test]
    public function anErrorStringIsTheWholeFailureReason(): void
    {
        $this->assertSame("unknown model", $this->failureReason(HTTPStatusCode::badRequest, "{\"error\":\"unknown model\"}"));
    }

    /** @throws ReflectionException */
    #[Test]
    public function aNestedErrorMessageIsTheWholeFailureReason(): void
    {
        $body = "{\"type\":\"error\",\"error\":{\"type\":\"rate_limit_error\",\"message\":\"Rate limit reached. Please try again in 19s.\"}}";
        $this->assertSame("Rate limit reached. Please try again in 19s.", $this->failureReason(HTTPStatusCode::tooManyRequests, $body));
    }

    /** @throws ReflectionException */
    #[Test]
    public function anErrorWrappedInAnArrayIsTheWholeFailureReason(): void
    {
        $body = "[{
  \"error\": {
    \"code\": 503,
    \"message\": \"This model is currently experiencing high demand. Please try again later.\",
    \"status\": \"UNAVAILABLE\"
  }
}
]";
        $this->assertSame("This model is currently experiencing high demand. Please try again later.", $this->failureReason(HTTPStatusCode::serviceUnavailable, $body));
    }

    /** @throws ReflectionException */
    #[Test]
    public function aBodyWithoutAnErrorMessageIsAppendedWhole(): void
    {
        $this->assertSame("The LLM provider returned HTTP 502: <html>Bad Gateway</html>", $this->failureReason(HTTPStatusCode::badGateway, "<html>Bad Gateway</html>"));
        $this->assertSame("The LLM provider returned HTTP 400: {\"error\":{\"code\":\"x\"}}", $this->failureReason(HTTPStatusCode::badRequest, "{\"error\":{\"code\":\"x\"}}"));
    }

    /** @throws ReflectionException */
    #[Test]
    public function aBlankBodyIsLeftOutOfTheFailureReason(): void
    {
        $this->assertSame("The LLM provider returned HTTP 500", $this->failureReason(HTTPStatusCode::internalServerError, "   \n  "));
    }

    /** @throws ReflectionException */
    #[Test]
    public function aBodylessFailureWithoutAStatusStillReadsCleanly(): void
    {
        $this->assertSame("The LLM provider returned no response: timed out", $this->failureReason(null, "timed out"));
    }

    /**
     * @param int|null $statusCode
     * @param string|null $data
     * @return string
     * @throws ReflectionException
     */
    private function failureReason(?int $statusCode, ?string $data): string
    {
        $client = new StandardLLMClient();
        /** @var string */
        return new ReflectionMethod($client, "failureReason")->invoke($client, $statusCode, $data);
    }

    /**
     * @param int $statusCode
     * @return bool
     * @throws ReflectionException
     */
    private function isRetryable(int $statusCode): bool
    {
        $client = new StandardLLMClient();
        /** @var bool */
        return new ReflectionMethod($client, "isRetryable")->invoke($client, $statusCode);
    }

    /**
     * @param StandardLLMClient $client
     * @param int $attempt
     * @param HTTPURLResponse|null $response
     * @return float
     * @throws ReflectionException
     */
    private function retryDelay(StandardLLMClient $client, int $attempt, ?HTTPURLResponse $response): float
    {
        /** @var float */
        return new ReflectionMethod($client, "retryDelay")->invoke($client, $attempt, $response);
    }

    private function responseRetryingAfter(string $value): HTTPURLResponse
    {
        return new HTTPURLResponse(new URL("https://example.test/v1/chat/completions"), HTTPStatusCode::tooManyRequests, null, new Dictionary(["Retry-After" => $value]));
    }
}
