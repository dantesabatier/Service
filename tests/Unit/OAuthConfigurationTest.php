<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\OAuth\OAuthConfiguration;
use const Sabatier\Service\JWTIssuerEnvironmentKey;
use const Sabatier\Service\JWTPrivateKey;
use const Sabatier\Service\MCPOAuthClientHostsKey;
use const Sabatier\Service\MCPOAuthEnabledKey;
use const Sabatier\Service\MCPTokenAudienceKey;

final class OAuthConfigurationTest extends TestCase
{
    #[Test]
    public function aKeyAnIssuerAndAnAudienceEnableIt(): void
    {
        $this->assertTrue($this->configuration()->isEnabled);
    }

    /** @return array<string, array{string, string}> */
    public static function insufficientSettings(): array
    {
        return [
            "turned off" => [MCPOAuthEnabledKey, "false"],
            "no key" => [JWTPrivateKey, ""],
            "no issuer" => [JWTIssuerEnvironmentKey, ""],
            "an issuer that is not a URL" => [JWTIssuerEnvironmentKey, "raya"],
            "an issuer with a path" => [JWTIssuerEnvironmentKey, "https://api.example.com/auth"],
            "an issuer without TLS" => [JWTIssuerEnvironmentKey, "http://api.example.com"],
            "no audience" => [MCPTokenAudienceKey, ""],
            "an audience that is a label" => [MCPTokenAudienceKey, "raya.mcp"],
            "an audience of another scheme" => [MCPTokenAudienceKey, "file:///mcp"],
            "an audience without TLS" => [MCPTokenAudienceKey, "http://api.example.com/mcp"],
            "an audience on a host that begins like the device" => [MCPTokenAudienceKey, "http://localhost.example.com/mcp"],
            "an audience that is not the endpoint" => [MCPTokenAudienceKey, "https://api.example.com/other"],
        ];
    }

    #[Test]
    #[DataProvider("insufficientSettings")]
    public function anythingLessLeavesItDisabled(string $key, string $value): void
    {
        $this->assertFalse($this->configuration([$key => $value])->isEnabled);
    }

    #[Test]
    public function theMetadataHangsFromTheOriginOfTheResource(): void
    {
        $this->assertSame("https://api.example.com/.well-known/oauth-protected-resource/mcp", (string)$this->configuration()->resourceMetadataURL);
    }

    #[Test]
    public function thePortIsPartOfTheOrigin(): void
    {
        $configuration = $this->configuration([JWTIssuerEnvironmentKey => "http://localhost:8001", MCPTokenAudienceKey => "http://localhost:8001/mcp"]);
        $this->assertTrue($configuration->isEnabled);
        $this->assertSame("http://localhost:8001/.well-known/oauth-protected-resource/mcp", (string)$configuration->resourceMetadataURL);
        $this->assertSame("http://localhost:8001/authorize", (string)$configuration->endpoint("/authorize"));
    }

    #[Test]
    public function theIssuerIsKeptAsConfiguredSinceClientsCompareItLiterally(): void
    {
        $configuration = $this->configuration([JWTIssuerEnvironmentKey => "https://api.example.com/"]);
        $this->assertSame("https://api.example.com/", $configuration->issuer);
        $this->assertSame("https://api.example.com/token", (string)$configuration->endpoint("/token"));
    }

    #[Test]
    public function theKnownClientsAreAcceptedUntilOthersAreConfigured(): void
    {
        $this->assertSame(["claude.ai", "chatgpt.com", "opencode.ai"], $this->configuration()->clientHosts->array);
        $this->assertSame(["claude.ai", "chatgpt.com", "opencode.ai"], $this->configuration([MCPOAuthClientHostsKey => ""])->clientHosts->array);
        $this->assertSame(["one.example", "two.example"], $this->configuration([MCPOAuthClientHostsKey => " One.example, two.example "])->clientHosts->array);
    }

    /**
     * @param array<string, string> $overrides
     * @return OAuthConfiguration
     */
    private function configuration(array $overrides = []): OAuthConfiguration
    {
        return new OAuthConfiguration(new Dictionary([JWTPrivateKey => "a-secret-long-enough-to-sign-the-tokens", JWTIssuerEnvironmentKey => "https://api.example.com", MCPTokenAudienceKey => "https://api.example.com/mcp"])->merging($overrides));
    }
}
