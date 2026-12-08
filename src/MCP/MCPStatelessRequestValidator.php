<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Service\Request;
use function Sabatier\Foundation\localized_string;
use function Sabatier\Foundation\string_has_prefix;
use function Sabatier\Foundation\string_has_suffix;
use const Sabatier\Foundation\LocalizedFailureReasonErrorKey;
use const Sabatier\Service\MCPClientCapabilitiesMetaKey;
use const Sabatier\Service\MCPMethodHeader;
use const Sabatier\Service\MCPNameHeader;
use const Sabatier\Service\MCPProtocolVersionHeader;
use const Sabatier\Service\MCPProtocolVersionMetaKey;

/** @internal */
final readonly class MCPStatelessRequestValidator
{
    private const string base64Prefix = "=?base64?";
    private const string base64Suffix = "?=";

    public function validate(Request $request, MCPRequestContext $context): ?JSONRPCError
    {
        $parameters = $request->parameters;
        $method = $parameters["method"];
        if (!is_string($method) || !isset($parameters["id"])) {
            return null;
        }
        if ($context->protocolVersion === null || $context->clientCapabilities === null) {
            return "Invalid params: A stateless request must carry %s and %s in its _meta."
                    |> localized_string(...)
                    |> (fn(string $x): string => sprintf($x, MCPProtocolVersionMetaKey, MCPClientCapabilitiesMetaKey))
                    |> (fn(string $x): JSONRPCError => $this->error(JSONRPCErrorCodeInvalidParams, $x));
        }
        $protocolVersion = $context->protocolVersion;
        /** @var Dictionary<string> $expected */
        $expected = new Dictionary([MCPProtocolVersionHeader => $protocolVersion, MCPMethodHeader => $method, MCPNameHeader => $this->name($method, $parameters["params"])]);
        if (($header = $expected->keys->first(fn(string $header): bool => $this->decoded((string)$request->valueForHttpHeaderField($header)) !== $expected[$header])) !== null) {
            return $this->headerMismatch($header, $request->valueForHttpHeaderField($header), (string)$expected[$header]);
        }
        if (MCPProtocolVersion::tryFrom($protocolVersion)?->isStateless() !== true) {
            return "Unsupported protocol version: %s."
                    |> localized_string(...)
                    |> (fn(string $x): string => sprintf($x, $protocolVersion))
                    |> (fn(string $x): JSONRPCError => $this->error(JSONRPCErrorCodeUnsupportedProtocolVersion, $x, new Dictionary(["supported" => MCPProtocolVersion::statelessValues(), "requested" => $protocolVersion])));
        }
        return null;
    }

    private function name(string $method, mixed $params): ?string
    {
        $key = match ($method) {
            MCPMethod::toolsCall => "name",
            MCPMethod::resourcesRead => "uri",
            default => null,
        };
        $value = $key !== null && $params instanceof Dictionary ? $params[$key] : null;
        return is_string($value) ? $value : null;
    }

    private function decoded(string $value): ?string
    {
        if (!string_has_prefix($value, self::base64Prefix) || !string_has_suffix($value, self::base64Suffix)) {
            return $value;
        }
        $decoded = self::base64Prefix
                |> strlen(...)
                |> (fn(int $x): string => substr($value, $x, -strlen(self::base64Suffix)))
                |> (fn(string $x): string|false => base64_decode($x, true));
        return $decoded === false ? null : $decoded;
    }

    private function headerMismatch(string $header, ?string $value, string $expected): JSONRPCError
    {
        if ($value === null) {
            return "Header mismatch: The %s header is missing."
                    |> localized_string(...)
                    |> (fn(string $x): string => sprintf($x, $header))
                    |> (fn(string $x): JSONRPCError => $this->error(JSONRPCErrorCodeHeaderMismatch, $x));
        }
        return "Header mismatch: %s header value '%s' does not match body value '%s'."
                |> localized_string(...)
                |> (fn(string $x): string => sprintf($x, $header, $value, $expected))
                |> (fn(string $x): JSONRPCError => $this->error(JSONRPCErrorCodeHeaderMismatch, $x));
    }

    /**
     * @param int $code
     * @param string $reason
     * @param Dictionary<mixed>|null $data
     * @return JSONRPCError
     */
    private function error(int $code, string $reason, ?Dictionary $data = null): JSONRPCError
    {
        return new JSONRPCError(JSONRPCErrorDomain, $code, new Dictionary([LocalizedFailureReasonErrorKey => $reason]), $data, HTTPStatusCode::badRequest);
    }
}
