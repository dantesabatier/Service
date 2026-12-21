<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Service\JSONWebToken;
use Sabatier\Service\JSONWebTokenCoderStrategyRegistrar;
use Sabatier\Service\JSONWebTokenException;
use Sabatier\Service\JSONWebTokenHeader;
use Sabatier\Service\JSONWebTokenMLDSA65DecoderStrategy;
use Sabatier\Service\JSONWebTokenMLDSA65EncoderStrategy;
use Sabatier\Service\JSONWebTokenPayload;
use Sabatier\Service\JSONWebTokenRS256EncoderStrategy;
use Sabatier\Service\JSONWebTokenService;
use Sabatier\Service\JSONWebTokenSigningAlgorithm;
use function Sabatier\Foundation\base64_url_encode;
use function Sabatier\Foundation\string_split_trimmed;
use const Sabatier\Service\JWTSignatureAlgorithmKey;
use const Sabatier\Service\JWTSubjectKey;

final class JSONWebTokenMLDSATest extends TestCase
{
    private const string mlDSA44PrivateKey = <<<PEM
    -----BEGIN PRIVATE KEY-----
    MDQCAQAwCwYJYIZIAWUDBAMRBCKAIEEa7O3qLVw0accTpcwnQzAyLkNp6EppNqZS
    DyjypMGH
    -----END PRIVATE KEY-----
    PEM;

    private const string mlDSA65PrivateKey = <<<PEM
    -----BEGIN PRIVATE KEY-----
    MDQCAQAwCwYJYIZIAWUDBAMSBCKAIPJwQAoCn86aNYG456h3WdlkFXBERxXlGAPA
    1CjKvEvH
    -----END PRIVATE KEY-----
    PEM;

    private const string mlDSA87PrivateKey = <<<PEM
    -----BEGIN PRIVATE KEY-----
    MDQCAQAwCwYJYIZIAWUDBAMTBCKAII2+xLCml0m9hyvD5+Hw1bqrQ7T2TkeZVG6d
    FN/JCJ/f
    -----END PRIVATE KEY-----
    PEM;

    private ?string $originalAlgorithm = null;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        JSONWebTokenCoderStrategyRegistrar::register();
    }

    #[Override]
    protected function setUp(): void
    {
        if (OPENSSL_VERSION_NUMBER < 0x30500000) {
            $this->markTestSkipped("ML-DSA requires OpenSSL 3.5 or later.");
        }
        $this->originalAlgorithm = ProcessInfo::processInfo()->environment[JWTSignatureAlgorithmKey];
    }

    #[Override]
    protected function tearDown(): void
    {
        $env = ProcessInfo::processInfo()->environment;
        if ($this->originalAlgorithm !== null) {
            $env[JWTSignatureAlgorithmKey] = $this->originalAlgorithm;
        } else {
            unset($env[JWTSignatureAlgorithmKey]);
        }
    }

    /** @return array<string, array{JSONWebTokenSigningAlgorithm, string}> */
    public static function levels(): array
    {
        return [
            "ML-DSA-44" => [JSONWebTokenSigningAlgorithm::mlDSA44, self::mlDSA44PrivateKey],
            "ML-DSA-65" => [JSONWebTokenSigningAlgorithm::mlDSA65, self::mlDSA65PrivateKey],
            "ML-DSA-87" => [JSONWebTokenSigningAlgorithm::mlDSA87, self::mlDSA87PrivateKey],
        ];
    }

    #[Test]
    #[DataProvider("levels")]
    public function decodeAfterEncodePreservesTheSubject(JSONWebTokenSigningAlgorithm $algorithm, string $key): void
    {
        $svc = $this->service($algorithm, $key);
        $this->assertSame("user-42", $svc->decode($svc->encode([JWTSubjectKey => "user-42"]))->payload->subject);
    }

    #[Test]
    #[DataProvider("levels")]
    public function theTokenNamesItsLevel(JSONWebTokenSigningAlgorithm $algorithm, string $key): void
    {
        $svc = $this->service($algorithm, $key);
        $this->assertSame($algorithm->value, $svc->decode($svc->encode([JWTSubjectKey => "u"]))->header->alg);
    }

    #[Test]
    public function aTamperedSignatureIsRefused(): void
    {
        $svc = $this->service(JSONWebTokenSigningAlgorithm::mlDSA65, self::mlDSA65PrivateKey);
        $parts = new ArrayClass(string_split_trimmed($svc->encode([JWTSubjectKey => "u"]), "."));
        $parts[2] = base64_url_encode(str_repeat("A", 3309));
        $this->expectException(JSONWebTokenException::class);
        $svc->decode($parts->join("."));
    }

    #[Test]
    public function aTamperedPayloadIsRefused(): void
    {
        $svc = $this->service(JSONWebTokenSigningAlgorithm::mlDSA65, self::mlDSA65PrivateKey);
        $parts = new ArrayClass(string_split_trimmed($svc->encode([JWTSubjectKey => "u"]), "."));
        $parts[1] = base64_url_encode(json_encode([JWTSubjectKey => "intruder"], JSON_THROW_ON_ERROR));
        $this->expectException(JSONWebTokenException::class);
        $svc->decode($parts->join("."));
    }

    #[Test]
    public function aTokenSignedAtOneLevelIsRefusedAtAnother(): void
    {
        $token = $this->service(JSONWebTokenSigningAlgorithm::mlDSA44, self::mlDSA44PrivateKey)->encode([JWTSubjectKey => "u"]);
        $this->expectException(JSONWebTokenException::class);
        $this->service(JSONWebTokenSigningAlgorithm::mlDSA65, self::mlDSA65PrivateKey)->decode($token);
    }

    #[Test]
    public function thePublicKeyAloneVerifies(): void
    {
        $publicKey = (string)(openssl_pkey_get_details(openssl_pkey_get_private(self::mlDSA65PrivateKey) ?: $this->fail("The fixture must load.")) ?: [])["key"];
        $token = new JSONWebTokenMLDSA65EncoderStrategy(self::mlDSA65PrivateKey)->encode($this->token());
        $this->assertSame("u", new JSONWebTokenMLDSA65DecoderStrategy($publicKey)->decode($token)->payload->subject);
    }

    #[Test]
    public function aKeyObjectVerifies(): void
    {
        $privateKey = openssl_pkey_get_private(self::mlDSA65PrivateKey) ?: $this->fail("The fixture must load.");
        $token = new JSONWebTokenMLDSA65EncoderStrategy($privateKey)->encode($this->token());
        $this->assertSame("u", new JSONWebTokenMLDSA65DecoderStrategy($privateKey)->decode($token)->payload->subject);
    }

    #[Test]
    public function rs256SigningWithAKeyItCannotUseFailsWithTheReason(): void
    {
        try {
            new JSONWebTokenRS256EncoderStrategy(self::mlDSA65PrivateKey)->encode($this->token(JSONWebTokenSigningAlgorithm::rs256));
            $this->fail("RS256 cannot sign with an ML-DSA key.");
        } catch (InternalInconsistencyException $exception) {
            $this->assertNotSame("", $exception->getMessage());
        }
    }

    private function service(JSONWebTokenSigningAlgorithm $algorithm, string $key): JSONWebTokenService
    {
        ProcessInfo::processInfo()->environment[JWTSignatureAlgorithmKey] = $algorithm->value;
        return new JSONWebTokenService($key, "");
    }

    private function token(JSONWebTokenSigningAlgorithm $algorithm = JSONWebTokenSigningAlgorithm::mlDSA65): JSONWebToken
    {
        return new JSONWebToken(new JSONWebTokenHeader($algorithm->value), JSONWebTokenPayload::payload([JWTSubjectKey => "u"]));
    }
}
