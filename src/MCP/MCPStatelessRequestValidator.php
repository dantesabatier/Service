<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\ArrayClass;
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
            return $this->error(JSONRPCErrorCodeInvalidParams, sprintf(localized_string("Invalid params: A stateless request must carry %s and %s in its _meta."), MCPProtocolVersionMetaKey, MCPClientCapabilitiesMetaKey));
        }
        /** @var Dictionary<string> $expected */
        $expected = new Dictionary([MCPProtocolVersionHeader => $context->protocolVersion, MCPMethodHeader => $method, MCPNameHeader => $this->name($method, $parameters["params"])]);
        if (($header = $expected->keys->first(fn(string $header): bool => $this->decoded((string)$request->valueForHttpHeaderField($header)) !== $expected[$header])) !== null) {
            return $this->headerMismatch($header, $request->valueForHttpHeaderField($header), (string)$expected[$header]);
        }
        if (MCPProtocolVersion::tryFrom($context->protocolVersion)?->isStateless() !== true) {
            return $this->error(JSONRPCErrorCodeUnsupportedProtocolVersion, sprintf(localized_string("Unsupported protocol version: %s."), $context->protocolVersion), new Dictionary(["supported" => $this->supportedVersions(), "requested" => $context->protocolVersion]));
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
        $decoded = base64_decode(substr($value, strlen(self::base64Prefix), -strlen(self::base64Suffix)), true);
        return $decoded === false ? null : $decoded;
    }

    /** @return ArrayClass<string> */
    private function supportedVersions(): ArrayClass
    {
        return new ArrayClass(MCPProtocolVersion::cases())->filter(fn(MCPProtocolVersion $version): bool => $version->isStateless())->map(fn(MCPProtocolVersion $version): string => $version->value);
    }

    private function headerMismatch(string $header, ?string $value, string $expected): JSONRPCError
    {
        if ($value === null) {
            return $this->error(JSONRPCErrorCodeHeaderMismatch, sprintf(localized_string("Header mismatch: The %s header is missing."), $header));
        }
        return $this->error(JSONRPCErrorCodeHeaderMismatch, sprintf(localized_string("Header mismatch: %s header value '%s' does not match body value '%s'."), $header, $value, $expected));
    }

    /**
     * @param int $code
     * @param string $reason
     * @param Dictionary<mixed>|null $data
     */
    private function error(int $code, string $reason, ?Dictionary $data = null): JSONRPCError
    {
        return new JSONRPCError(JSONRPCErrorDomain, $code, new Dictionary([LocalizedFailureReasonErrorKey => $reason]), $data, HTTPStatusCode::badRequest);
    }
}
