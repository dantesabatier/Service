<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\URLComponents;
use Sabatier\Service\BadRequestException;
use function Sabatier\Foundation\localized_string;

/** @internal */
final class OAuthAuthorizationRequest
{
    private const array fieldNames = ["response_type", "client_id", "redirect_uri", "state", "code_challenge", "code_challenge_method", "resource"];

    private(set) string $redirectURI {
        get => $this->redirectURI ??= (string)$this->parameters["redirect_uri"];
    }
    private(set) string $redirectHost {
        get => $this->redirectHost ??= (string)new URLComponents($this->redirectURI)->host;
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
        $client->allows($this->redirectURI) ?: throw new BadRequestException(sprintf(localized_string("The address to return to does not belong to %s."), $client->name));
    }

    /**
     * @param Dictionary<string> $result
     * @return string
     */
    public function location(Dictionary $result): string
    {
        $query = http_build_query($result->merging($this->parameters->filter(fn(string $value, string $name): bool => $name === "state"))->merging(["iss" => $this->issuer])->array);
        return $this->redirectURI . (str_contains($this->redirectURI, "?") ? "&" : "?") . $query;
    }
}
