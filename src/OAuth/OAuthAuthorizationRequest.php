<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\URLComponents;
use Sabatier\Foundation\URLQueryItem;
use Sabatier\Service\BadRequestException;
use function Sabatier\Foundation\fatal_error;
use function Sabatier\Foundation\localized_string;

/** @internal */
final class OAuthAuthorizationRequest
{
    private const array fieldNames = ["response_type", "client_id", "redirect_uri", "state", "code_challenge", "code_challenge_method", "resource"];

    private(set) URL $redirectURI {
        get => $this->redirectURI ??= new URL((string)$this->parameters["redirect_uri"]);
    }
    private(set) string $codeChallenge {
        get => $this->codeChallenge ??= (string)$this->parameters["code_challenge"];
    }
    public ?string $error {
        get => match (true) {
            (string)$this->parameters["response_type"] === "" => "invalid_request",
            $this->parameters["response_type"] !== "code" => "unsupported_response_type",
            $this->parameters["code_challenge_method"] !== "S256", preg_match("/^[\w-]{43}$/D", $this->codeChallenge) !== 1 => "invalid_request",
            $this->parameters["resource"] !== $this->resource => "invalid_target",
            default => null
        };
    }
    /** @var Dictionary<string> What the form sends back, since the submission is validated again from the start. */
    private(set) Dictionary $fields {
        get => $this->fields ??= $this->parameters->filter(fn(string $value, string $name): bool => new Set(self::fieldNames)->containsElement($name));
    }

    /**
     * The client is answered only at an address of its own; until that is known, any problem is shown to the user instead.
     *
     * @param Dictionary<string> $parameters
     * @param OAuthClient $client
     * @param string $issuer
     * @param string $resource
     * @throws BadRequestException
     */
    public function __construct(private readonly Dictionary $parameters, public readonly OAuthClient $client, private readonly string $issuer, public readonly string $resource)
    {
        $client->allows((string)$this->parameters["redirect_uri"]) ?: throw new BadRequestException(sprintf(localized_string("The address to return to does not belong to %s."), $client->name));
    }

    public function locationWithCode(string $code): URL
    {
        return $this->location(new URLQueryItem("code", $code));
    }

    public function locationWithError(string $error): URL
    {
        return $this->location(new URLQueryItem("error", $error));
    }

    private function location(URLQueryItem $result): URL
    {
        $components = new URLComponents($this->redirectURI->absoluteString);
        $queryItems = $components->queryItems ?? new ArrayClass();
        $queryItems->append($result);
        $state = $this->parameters["state"];
        if ($state !== null) {
            $queryItems->append(new URLQueryItem("state", $state));
        }
        $queryItems->append(new URLQueryItem("iss", $this->issuer));
        $components->queryItems = $queryItems;
        return $components->url ?? fatal_error();
    }
}
