<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Error;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Networking\HTTPURLResponse;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Foundation\Networking\URLResponse;
use Sabatier\Foundation\Networking\URLSession;
use Sabatier\Foundation\Networking\URLSessionConfiguration;
use Sabatier\Foundation\URL;
use stdClass;

/**
 * Abstract base for the clients of an AI provider's HTTP API: the transport they share, whatever the operation.
 *
 * It owns the model, endpoint and credential a client is configured with, and `send`, which delivers a built request and answers with the decoded JSON body — retrying rate limiting and server failures with exponential backoff, honoring the provider's `Retry-After`, keeping every attempt inside an `LLMExecutionDeadline` and reporting a failure in the provider's own words through `LLMProviderException`. Subclasses own the operation: `LLMClient` turns a conversation into an `LLMTurn`, `TranscriptionClient` turns a recording into text.
 *
 * @see LLMClient
 * @see TranscriptionClient
 */
abstract class ProviderClient
{
    /** @var float|int Request timeout, in seconds. Local models can take considerably longer than the shared session's default to produce a first token, so the default is generous. Override per provider. */
    public float|int $timeoutIntervalForRequest = 300.0;
    /** @var int Times a transient failure is retried before the request is given up on. Zero disables retrying. */
    public int $maximumRetryCount = 3;
    /** @var float Seconds to wait before the first retry; each further attempt doubles it. */
    public float $initialRetryDelay = 1.0;
    /** @var float Ceiling for any single wait between attempts, applied to the exponential delay and to a provider's `Retry-After` alike, so one oversized value cannot stall the run for the whole request timeout. */
    public float $maximumRetryDelay = 30.0;

    /** @var string How a failure names the provider when the provider explains nothing itself, as in "The LLM provider returned HTTP 503". */
    protected string $providerDescription = "The provider";

    /** @var URLSession The session used to send requests, configured with {@see ProviderClient::$timeoutIntervalForRequest} rather than reusing {@see URLSession::shared()}, whose default timeout is too short for local models. */
    private URLSession $session {
        get => $this->session ??= new URLSession(clone(URLSessionConfiguration::default(), [
            "timeoutIntervalForRequest" => $this->timeoutIntervalForRequest,
        ]));
    }

    /**
     * @param string|null $model The model name to request, or `null` to use the provider's default.
     * @param URL|null $endpoint The provider API endpoint, or `null` to use the provider's default.
     * @param string|null $key The provider API key, or `null` when unconfigured.
     */
    public function __construct(public readonly ?string $model = null, public readonly ?URL $endpoint = null, public readonly ?string $key = null)
    {
    }

    /**
     * Nothing must reach the caller as an empty body: a turn parsed from `[]` carries no text and no tool calls, which is exactly the shape of a model that decided to stop, so the run would be reported as complete when nothing answered it. A failing status throws, and so does a success whose body will not decode into one — a `200` carrying a truncated or non-JSON payload is a provider that failed to answer, however, it labeled the response, and it is worth another attempt.
     *
     * @param URLRequest $request The provider request to send.
     * @param LLMExecutionDeadline|null $deadline The shared run deadline, or `null` outside an agent run.
     * @return Dictionary<mixed> The decoded response body.
     * @throws LLMDeadlineExceededException The operation exhausted the agent's remaining time.
     * @throws LLMProviderException The provider failed: a status retrying cannot fix, a transport that never delivered the request, or every attempt exhausted. Carries whether a later attempt is worth making.
     */
    protected function send(URLRequest $request, ?LLMExecutionDeadline $deadline = null): Dictionary
    {
        $attempt = 0;
        while (true) {
            $deadline?->enforce();
            $data = null;
            $error = null;
            $response = null;
            $attemptRequest = $request;
            $remainingTime = $deadline?->remainingTime;
            if ($remainingTime !== null) {
                // The cURL protocol rounds timeouts to integer seconds and treats zero as unbounded, so a sub-second remainder uses one second, and the post-call check rejects a late response.
                $timeout = max(1.0, min((float)$this->timeoutIntervalForRequest, $remainingTime));
                /** @psalm-var URLRequest $attemptRequest */
                $attemptRequest = clone($request, ["timeoutInterval" => min($request->timeoutInterval, $timeout)]);
            }
            $this->session->dataTaskWithRequest($attemptRequest, function (?string $responseData, ?URLResponse $urlResponse, ?Error $err) use (&$data, &$error, &$response): void {
                $data = $responseData;
                $error = $err;
                $response = $urlResponse;
            })->resume();
            $deadline?->enforce();
            $statusCode = $response instanceof HTTPURLResponse ? $response->statusCode : null;
            if (!($error instanceof Error) && $statusCode !== null && !$this->isRetryable($statusCode)) {
                $statusCode < HTTPStatusCode::badRequest ?: throw new LLMProviderException($this->failureReason($statusCode, $data));
                $decoded = json_decode((string)$data);
                is_object($decoded) || is_array($decoded) ?: throw new LLMProviderException($this->failureReason($statusCode, $data), true);
                return $this->body($decoded);
            }
            if ($attempt >= $this->maximumRetryCount) {
                $error instanceof Error ? throw new LLMProviderException((string)$error->localizedFailureReason ?: $this->failureReason($statusCode, $data), true, $error) : throw new LLMProviderException($this->failureReason($statusCode, $data), true);
            }
            $delay = $this->retryDelay($attempt++, $response);
            $remainingTime = $deadline?->remainingTime;
            if ($remainingTime !== null && $delay >= $remainingTime) {
                throw new LLMDeadlineExceededException();
            }
            usleep((int)round($delay * 1_000_000.0));
        }
    }

    /**
     * Converts the decoded response into the body its client parses. A field sent as `null` is one the provider left out.
     *
     * @param array<array-key, mixed>|stdClass $decoded
     * @return Dictionary<mixed>
     */
    protected function body(array|stdClass $decoded): Dictionary
    {
        return Dictionary::dictionaryWithArray($decoded, false);
    }

    /**
     * Rate limiting and the 5xx family are transient by definition. A 4xx the caller caused — a bad key, an unknown model, a malformed body — returns the same answer however many times it is asked, so retrying it only delays the error. `requestTimeout` is the one 4xx that is about timing rather than the request's content.
     */
    private function isRetryable(int $statusCode): bool
    {
        return $statusCode === HTTPStatusCode::tooManyRequests || $statusCode === HTTPStatusCode::requestTimeout || $statusCode >= HTTPStatusCode::internalServerError;
    }

    /**
     * The provider's explanation, when its error body carries one, is the whole reason: the status and the surrounding JSON only repeat what the stop reason and `isRetryable` already say. OpenAI, Groq and Anthropic nest it as `error.message`, Ollama and whisper.cpp send `error` as a plain string, Gemini wraps the `error.message` object in a one-element array, and FastAPI servers such as speaches answer with `detail`. A body that is not one of those is kept whole after the status, because it is still the provider's own words.
     */
    private function failureReason(?int $statusCode, ?string $data): string
    {
        $body = trim((string)$data);
        $message = $this->providerMessage($body);
        if ($message !== null) {
            return $message;
        }
        $reason = $statusCode === null ? "$this->providerDescription returned no response" : sprintf("%s returned HTTP %d", $this->providerDescription, $statusCode);
        return $body === "" ? $reason : "$reason: $body";
    }

    private function providerMessage(string $body): ?string
    {
        $decoded = json_decode($body);
        if (is_array($decoded)) {
            $decoded = $decoded[0] ?? null;
        }
        if (!$decoded instanceof stdClass) {
            return null;
        }
        $dictionary = Dictionary::dictionaryWithArray($decoded, false);
        $error = $dictionary["error"];
        $message = $error instanceof Dictionary ? $error["message"] : $error ?? $dictionary["detail"];
        return is_string($message) && trim($message) !== "" ? trim($message) : null;
    }

    /**
     * `Retry-After` is authoritative because the provider knows when its own limit resets; guessing shorter earns another 429, and guessing longer wastes the caller's time. The header comes as either a delay in seconds or an HTTP date, and only the numeric form is honored here — a date needs a clock comparison that would make the wait depend on the skew between the two machines.
     */
    private function retryDelay(int $attempt, ?URLResponse $response): float
    {
        $retryAfter = $response instanceof HTTPURLResponse ? trim((string)$response->allHeaderFields["Retry-After"]) : "";
        if (ctype_digit($retryAfter)) {
            return min((float)$retryAfter, $this->maximumRetryDelay);
        }
        return min($this->initialRetryDelay * (float)(2 ** $attempt), $this->maximumRetryDelay);
    }
}
