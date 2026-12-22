<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionMethod;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Foundation\URL;
use Sabatier\Service\LLM\TranscriptionClient;
use Sabatier\Service\UnsupportedMediaTypeException;

/**
 * Covers what `TranscriptionClient` puts on the wire and how its failures read. `send()` drives a real `URLSession`, as `LLMClientRetryTest` explains, so the request is built and inspected directly.
 *
 * - The endpoint reads the audio format from the file name, and rejects the extensions `URLFileTypeMappings` prefers for WebM and Ogg audio (`weba`, `oga`); a recording from `MediaRecorder` must reach it named `.webm` or `.ogg`, whatever codec parameters its MIME type carries. The name comes from the MIME table, so `.webm` depends on Foundation listing it for `audio/webm`.
 * - A local server needs no credential, so a missing key sends no `Authorization` header rather than an empty bearer token, and a language left to detection is not sent as an empty field the endpoint would read as a language code.
 * - A failure the provider does not explain names the transcription provider, not the LLM provider the shared transport used to name for every client; and the `detail` that FastAPI servers such as speaches answer with is the provider's own explanation.
 */
final class TranscriptionClientTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function mimeTypes(): array
    {
        return [
            "WebM with Opus, as Chromium and Electron record" => ["audio/webm;codecs=opus", "webm"],
            "Ogg with Opus, as Firefox records" => ["audio/ogg; codecs=opus", "ogg"],
            "MP4, as Safari records" => ["audio/mp4", "m4a"],
            "MPEG" => ["audio/mpeg", "mpga"],
            "WAV, as browsers report it" => ["audio/wav", "wav"],
            "FLAC, as browsers report it" => ["audio/flac", "flac"],
            "MIME type in capitals" => ["Audio/WebM", "webm"],
        ];
    }

    /**
     * @param string $mimeType
     * @param string $extension
     * @throws ReflectionException
     */
    #[Test]
    #[DataProvider("mimeTypes")]
    public function theRecordingIsNamedWithAnExtensionTheEndpointAccepts(string $mimeType, string $extension): void
    {
        $request = $this->buildRequest(new TranscriptionClient(endpoint: $this->endpoint()), $mimeType);

        $this->assertStringContainsString("name=\"file\"; filename=\"recording.$extension\"\r\nContent-Type: $mimeType\r\n\r\nRECORDING\r\n", (string)$request->httpBody);
    }

    /** @throws ReflectionException */
    #[Test]
    public function theRequestIsAMultipartPostWhoseBoundaryClosesTheBody(): void
    {
        $request = $this->buildRequest(new TranscriptionClient(endpoint: $this->endpoint()));
        $contentType = (string)$request->valueForHttpHeaderField("Content-Type");
        $boundary = substr($contentType, strlen("multipart/form-data; boundary="));

        $this->assertSame(HTTPRequestMethod::post, $request->httpMethod);
        $this->assertSame("https://example.test/v1/audio/transcriptions", $request->url->absoluteString);
        $this->assertMatchesRegularExpression("/^multipart\/form-data; boundary=\S+$/", $contentType);
        $this->assertStringStartsWith("--$boundary\r\n", (string)$request->httpBody);
        $this->assertStringEndsWith("\r\n--$boundary--\r\n", (string)$request->httpBody);
    }

    /** @throws ReflectionException */
    #[Test]
    public function theModelLanguagePromptAndCredentialTravelWithTheRecording(): void
    {
        $client = new TranscriptionClient("whisper-1", $this->endpoint(), "secret-key");
        $client->language = "es";
        $request = $this->buildRequest($client, prompt: "Entities: Project, Model.");
        $body = (string)$request->httpBody;

        $this->assertSame("Bearer secret-key", $request->valueForHttpHeaderField("Authorization"));
        $this->assertStringContainsString("name=\"model\"\r\n\r\nwhisper-1\r\n", $body);
        $this->assertStringContainsString("name=\"language\"\r\n\r\nes\r\n", $body);
        $this->assertStringContainsString("name=\"prompt\"\r\n\r\nEntities: Project, Model.\r\n", $body);
        $this->assertStringContainsString("name=\"response_format\"\r\n\r\njson\r\n", $body);
    }

    /** @throws ReflectionException */
    #[Test]
    public function theLanguageTravelsAsAListToTheModelThatTakesOne(): void
    {
        $client = new TranscriptionClient("gpt-transcribe", $this->endpoint());
        $this->assertStringNotContainsString("name=\"language", (string)$this->buildRequest($client)->httpBody);
        $client->language = "es";
        $body = (string)$this->buildRequest($client)->httpBody;

        $this->assertStringContainsString("name=\"languages[]\"\r\n\r\nes\r\n", $body);
        $this->assertStringNotContainsString("name=\"language\"", $body);
    }

    /** @throws ReflectionException */
    #[Test]
    public function whatAServerNeedingNoneWasNotGivenIsLeftOut(): void
    {
        $request = $this->buildRequest(new TranscriptionClient(endpoint: $this->endpoint(), key: ""), prompt: "");
        $body = (string)$request->httpBody;

        $this->assertNull($request->valueForHttpHeaderField("Authorization"));
        $this->assertStringNotContainsString("name=\"model\"", $body);
        $this->assertStringNotContainsString("name=\"language\"", $body);
        $this->assertStringNotContainsString("name=\"prompt\"", $body);
    }

    /** @throws ReflectionException */
    #[Test]
    public function aFormatTheEndpointCannotReadIsRefusedBeforeSending(): void
    {
        $this->expectException(UnsupportedMediaTypeException::class);

        $this->buildRequest(new TranscriptionClient(endpoint: $this->endpoint()), "video/quicktime");
    }

    /** @throws ReflectionException */
    #[Test]
    public function aTypeTheMIMETableDoesNotKnowIsRefusedBeforeSending(): void
    {
        $this->expectException(UnsupportedMediaTypeException::class);

        $this->buildRequest(new TranscriptionClient(endpoint: $this->endpoint()), "audio/x-unknown;codecs=opus");
    }

    /** @throws ReflectionException */
    #[Test]
    public function anUnexplainedFailureNamesTheTranscriptionProvider(): void
    {
        $this->assertSame("The transcription provider returned HTTP 503", $this->failureReason(HTTPStatusCode::serviceUnavailable, null));
    }

    /** @throws ReflectionException */
    #[Test]
    public function aFastAPIDetailIsTheWholeFailureReason(): void
    {
        $this->assertSame("Model not found.", $this->failureReason(422, "{\"detail\":\"Model not found.\"}"));
    }

    private function endpoint(): URL
    {
        return new URL("https://example.test/v1/audio/transcriptions");
    }

    /**
     * @param TranscriptionClient $client
     * @param string $mimeType
     * @param string|null $prompt
     * @return URLRequest
     * @throws ReflectionException
     */
    private function buildRequest(TranscriptionClient $client, string $mimeType = "audio/webm", ?string $prompt = null): URLRequest
    {
        /** @var URLRequest */
        return new ReflectionMethod($client, "buildRequest")->invoke($client, "RECORDING", $mimeType, $prompt);
    }

    /**
     * @param int|null $statusCode
     * @param string|null $data
     * @return string
     * @throws ReflectionException
     */
    private function failureReason(?int $statusCode, ?string $data): string
    {
        $client = new TranscriptionClient(endpoint: $this->endpoint());
        /** @var string */
        return new ReflectionMethod($client, "failureReason")->invoke($client, $statusCode, $data);
    }
}
