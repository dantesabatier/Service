<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Override;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\URLFileTypeMappings;
use Sabatier\Foundation\UUID;
use Sabatier\Service\UnsupportedMediaTypeException;
use function Sabatier\Foundation\fatal_error;
use function Sabatier\Foundation\string_split_trimmed;

/**
 * Client for an OpenAI-compatible transcription endpoint, `POST /v1/audio/transcriptions`, which turns a recording into text.
 *
 * OpenAI serves that operation and so do local servers such as whisper.cpp and speaches, so `endpoint` names whichever the application chose and `key` stays `null` for a server that needs none. The model is sent when one is given; a local server may ignore it. Transport, timeouts and retries are those of every other provider client.
 *
 * The endpoint reads the audio format from the file name's extension rather than from the part's content type, and accepts only some of the extensions a format goes by. The file is therefore named with the first extension `URLFileTypeMappings` lists for the recording's MIME type that the endpoint accepts, which is not always the preferred one: WebM and Ogg audio prefer `weba` and `oga`, which the endpoint rejects, and are sent as `webm` and `ogg`.
 *
 * <code>
 * $client = new TranscriptionClient("gpt-transcribe", new URL("https://api.openai.com/v1/audio/transcriptions"), $key);
 * $client->language = "es";
 * $text = $client->transcribe($recording, "audio/webm;codecs=opus");
 * </code>
 */
final class TranscriptionClient extends ProviderClient
{
    /** @var string|null The ISO-639-1 code of the spoken language, or `null` to let the model detect it. Naming it improves accuracy. */
    public ?string $language = null;

    #[Override]
    protected string $providerDescription = "The transcription provider";

    /** @var Set<string> The extensions the endpoint reads a format from, which are its own contract and not the MIME table's. */
    private Set $acceptedFileExtensions {
        get => $this->acceptedFileExtensions ??= new Set(["flac", "m4a", "mp3", "mp4", "mpeg", "mpga", "ogg", "wav", "webm"]);
    }
    /** @var string `gpt-transcribe` takes a list of possible languages in place of the single one every other model reads. */
    private string $languageField {
        get => $this->languageField ??= str_starts_with((string)$this->model, "gpt-transcribe") ? "languages[]" : "language";
    }

    /**
     * Sends a recording and answers with what was said.
     *
     * @param string $audio The recording's bytes.
     * @param string $mimeType The recording's MIME type, parameters included, as `MediaRecorder` reports it (`audio/webm;codecs=opus`).
     * @param string|null $prompt Text the model reads as preceding the recording, which steers how it spells names it would otherwise guess.
     * @return string
     * @throws UnsupportedMediaTypeException The recording is in a format the endpoint does not read.
     * @throws LLMProviderException The provider failed, or answered without a transcript.
     */
    public function transcribe(string $audio, string $mimeType, ?string $prompt = null): string
    {
        $text = $this->send($this->buildRequest($audio, $mimeType, $prompt))["text"];
        return is_string($text) ? trim($text) : throw new LLMProviderException("$this->providerDescription answered without a transcript.");
    }

    /**
     * @param string $audio
     * @param string $mimeType
     * @param string|null $prompt
     * @return URLRequest
     * @throws UnsupportedMediaTypeException
     */
    protected function buildRequest(string $audio, string $mimeType, ?string $prompt = null): URLRequest
    {
        $boundary = "Sabatier-" . new UUID()->uuidString;
        $fields = Dictionary::dictionaryWithArray(["model" => $this->model, $this->languageField => $this->language, "prompt" => $prompt ?: null, "response_format" => "json"], false);
        $request = new URLRequest($this->endpoint ?? fatal_error("Endpoint URL must be provided for TranscriptionClient"), timeoutInterval: (float)$this->timeoutIntervalForRequest);
        $request->httpMethod = HTTPRequestMethod::post;
        $request->setValueForHttpHeaderField("multipart/form-data; boundary=$boundary", "Content-Type");
        $request->setValueForHttpHeaderField($this->key ? "Bearer $this->key" : null, "Authorization");
        $request->httpBody = $fields->map(fn(string $value, string $name): string => "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n")->join("") . "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"recording.{$this->fileExtension($mimeType)}\"\r\nContent-Type: $mimeType\r\n\r\n$audio\r\n--$boundary--\r\n";
        return $request;
    }

    /**
     * @param string $mimeType
     * @return string
     * @throws UnsupportedMediaTypeException
     */
    private function fileExtension(string $mimeType): string
    {
        return URLFileTypeMappings::shared()->extensions(string_split_trimmed($mimeType, ";")[0] ?? "")?->first(fn(string $extension): bool => $this->acceptedFileExtensions->containsElement($extension)) ?? throw new UnsupportedMediaTypeException("Recordings in $mimeType cannot be transcribed.");
    }
}
