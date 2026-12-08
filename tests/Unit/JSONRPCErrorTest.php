<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Service\MCP\JSONRPCError;
use const Sabatier\Service\MCP\JSONRPCErrorCodeHeaderMismatch;
use const Sabatier\Service\MCP\JSONRPCErrorCodeMethodNotFound;
use const Sabatier\Service\MCP\JSONRPCErrorCodeMissingRequiredClientCapability;
use const Sabatier\Service\MCP\JSONRPCErrorCodeUnsupportedProtocolVersion;
use const Sabatier\Service\MCP\JSONRPCErrorDomain;

final class JSONRPCErrorTest extends TestCase
{
    #[Test]
    public function anErrorWithoutDataSerializesCodeAndMessageOnly(): void
    {
        $error = new JSONRPCError(JSONRPCErrorDomain, JSONRPCErrorCodeMethodNotFound);

        $this->assertSame(["code", "message"], $error->jsonSerialize()->keys->array);
        $this->assertNull($error->statusCode);
    }

    #[Test]
    public function anErrorCarriesItsDataAndStatus(): void
    {
        $data = new Dictionary(["supported" => new ArrayClass(["2026-07-28"]), "requested" => "2099-01-01"]);
        $error = new JSONRPCError(JSONRPCErrorDomain, JSONRPCErrorCodeUnsupportedProtocolVersion, data: $data, statusCode: HTTPStatusCode::badRequest);

        $serialized = $error->jsonSerialize();

        $this->assertSame(JSONRPCErrorCodeUnsupportedProtocolVersion, $serialized["code"]);
        $this->assertSame($data, $serialized["data"]);
        $this->assertSame(HTTPStatusCode::badRequest, $error->statusCode);
    }

    #[Test]
    public function theStatelessErrorCodesHaveTheirOwnMessages(): void
    {
        $this->assertStringStartsWith("Header mismatch", (string)new JSONRPCError(JSONRPCErrorDomain, JSONRPCErrorCodeHeaderMismatch)->localizedFailureReason);
        $this->assertStringStartsWith("Missing required client capability", (string)new JSONRPCError(JSONRPCErrorDomain, JSONRPCErrorCodeMissingRequiredClientCapability)->localizedFailureReason);
        $this->assertStringStartsWith("Unsupported protocol version", (string)new JSONRPCError(JSONRPCErrorDomain, JSONRPCErrorCodeUnsupportedProtocolVersion)->localizedFailureReason);
    }
}
