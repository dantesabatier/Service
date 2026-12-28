<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Networking\HTTPURLResponse;
use Sabatier\Foundation\Networking\URLProtocol;
use Sabatier\Foundation\Networking\URLRequest;
use Sabatier\Foundation\Networking\URLResponse;
use Sabatier\Foundation\Networking\URLSession;
use Sabatier\Foundation\Networking\URLSessionConfiguration;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\URL;
use Sabatier\Service\BadRequestException;
use function Sabatier\Foundation\localized_string;

/**
 * A client is identified by the HTTPS address of a document that describes it, so its host is what tells who it is.
 *
 * @internal
 */
final class OAuthClientResolver
{
    private const string identifierPattern = "/^https:\/\/([a-z0-9.-]+)((?:\/(?!\.{1,2}(?:\/|$))[\w.~%-]+)+)$/D";
    private const float timeoutInterval = 5.0;
    private const int maximumDocumentLength = 5120;
    private const int maximumNameLength = 80;

    private URLSession $session {
        get => $this->session ??= new URLSession(clone(URLSessionConfiguration::default(), ["timeoutIntervalForRequest" => self::timeoutInterval, "httpShouldSetCookies" => false, "protocolClasses" => new ArrayClass([$this->protocolClass])]));
    }

    /**
     * @param Set<string> $allowedHosts
     * @param class-string<URLProtocol> $protocolClass
     */
    public function __construct(private readonly Set $allowedHosts, private readonly string $protocolClass = OAuthClientURLProtocol::class)
    {
    }

    /**
     * @param string $identifier
     * @return OAuthClient
     * @throws BadRequestException
     */
    public function resolve(string $identifier): OAuthClient
    {
        preg_match(self::identifierPattern, $identifier, $matches) === 1 ?: throw new BadRequestException(localized_string("The application did not identify itself with a valid address."));
        $host = $matches[1];
        $this->allowedHosts->containsElement($host) ?: throw new BadRequestException(sprintf(localized_string("This server does not accept applications from %s."), $host));
        $document = $this->document($identifier);
        $redirectURIs = $document["redirect_uris"];
        $document["client_id"] === $identifier && $redirectURIs instanceof ArrayClass ?: throw new BadRequestException(sprintf(localized_string("The application could not be verified with %s. Try again in a few minutes."), $host));
        $name = $document["client_name"];
        return new OAuthClient($identifier, is_string($name) && trim($name) !== "" ? mb_strimwidth(trim($name), 0, self::maximumNameLength, "…") : $host, $redirectURIs->filter(fn(mixed $redirectURI): bool => is_string($redirectURI)));
    }

    /**
     * @param string $identifier
     * @return Dictionary<mixed>
     */
    private function document(string $identifier): Dictionary
    {
        $data = null;
        $response = null;
        $request = new URLRequest(new URL($identifier), timeoutInterval: self::timeoutInterval);
        $request->setValueForHttpHeaderField("application/json", "Accept");
        $this->session->dataTaskWithRequest($request, function (?string $responseData, ?URLResponse $urlResponse) use (&$data, &$response): void {
            $data = $responseData;
            $response = $urlResponse;
        })->resume();
        if (!$response instanceof HTTPURLResponse || $response->statusCode !== HTTPStatusCode::ok || strlen((string)$data) > self::maximumDocumentLength) {
            return new Dictionary();
        }
        $document = json_decode((string)$data, true);
        return Dictionary::dictionaryWithArray(is_array($document) ? $document : []);
    }
}
