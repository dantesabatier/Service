<?php

declare(strict_types=1);

namespace Sabatier\Service\LLM;

use Sabatier\Foundation\ArrayClass;
use function Sabatier\Foundation\string_split_trimmed;

/**
 * Asks the model for a short title for a conversation, from its first exchange.
 *
 * The request carries no tools and a single user message holding the exchange as text: a history with tool calls cannot be sent without declaring those tools, and a title needs only what was asked and answered. When the provider fails or answers nothing usable, the title falls back to the start of the question, so a conversation is never left untitled because of it.
 */
final readonly class LLMConversationTitler
{
    private const string instructions = "Write a title of at most six words for this conversation, in the language the user wrote in. Reply with the title alone: no quotes, no markdown, no final period.";
    private const int maximumLength = 60;

    /** @param LLMClient $client The client that writes the title. */
    public function __construct(private LLMClient $client)
    {
    }

    /**
     * @param string $question The user's first message.
     * @param string|null $answer The model's reply to it, which tells the topic better than the question alone; null when the run produced none.
     * @return LLMTurn The title as its text, with the tokens the request consumed; no tokens when the title fell back to the question.
     */
    public function title(string $question, ?string $answer = null): LLMTurn
    {
        $exchange = $answer === null || trim($answer) === "" ? $question : "User: $question\n\nAssistant: $answer";
        try {
            $turn = $this->client->complete(new ArrayClass([new LLMMessage(LLMMessageRole::user, $exchange)]), new ArrayClass(), self::instructions);
        } catch (LLMProviderException) {
            return new LLMTurn($this->truncated($question), new ArrayClass());
        }
        $title = $this->cleaned($turn->text ?? "");
        return new LLMTurn($title === "" ? $this->truncated($question) : $title, new ArrayClass(), $turn->inputTokens, $turn->outputTokens, cacheCreationInputTokens: $turn->cacheCreationInputTokens, cacheReadInputTokens: $turn->cacheReadInputTokens);
    }

    /** The first non-empty line, without the quotes, emphasis or heading marks a model may wrap a short answer in, nor a final period. A pattern and not `trim()`, whose character list is bytes and would strip the lead byte of an accented letter or of `¿`. */
    private function cleaned(string $text): string
    {
        $line = string_split_trimmed($text, "\n")[0] ?? "";
        return $this->truncated(preg_replace("/^[\s\"'“”‘’«»*_#`]+|[\s\"'“”‘’«»*_#`.]+$/u", "", $line) ?? "");
    }

    /** Collapses whitespace and cuts on characters, not bytes: `substring_to_index` uses `substr`, which would split an accented letter in two. */
    private function truncated(string $string): string
    {
        return (preg_replace("/\s+/u", " ", $string) ?? "")
            |> trim(...)
            |> (fn(string $x): string => mb_substr($x, 0, self::maximumLength))
            |> trim(...);
    }
}
