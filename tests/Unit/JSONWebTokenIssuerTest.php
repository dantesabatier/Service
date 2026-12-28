<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Exception;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;
use Sabatier\Service\Authorizable;
use Sabatier\Service\AuthorizationScopeBuilder;
use Sabatier\Service\JSONWebTokenCoderStrategyRegistrar;
use Sabatier\Service\JSONWebTokenIssuer;
use Sabatier\Service\JSONWebTokenService;
use const Sabatier\Service\AuthenticationScopeRefresh;

final class JSONWebTokenIssuerTest extends TestCase
{
    private const string key = "a-secret-long-enough-to-sign-a-token";

    #[Override]
    public static function setUpBeforeClass(): void
    {
        JSONWebTokenCoderStrategyRegistrar::register();
    }

    /** @throws Exception */
    #[Test]
    public function aRefreshTokenCarriesNoAuthorizationScopes(): void
    {
        $service = new JSONWebTokenService(self::key);
        // Built without its constructor, the scope builder would fail if the issuer asked it for anything.
        $issuer = new JSONWebTokenIssuer($service, new ReflectionClass(AuthorizationScopeBuilder::class)->newInstanceWithoutConstructor(), new ReflectionClass(ManagedObjectContext::class)->newInstanceWithoutConstructor());
        $payload = $service->decode($issuer->issue($this->user(), new ArrayClass([AuthenticationScopeRefresh])))->payload;
        $this->assertSame([AuthenticationScopeRefresh], $payload->technicalScopes);
        $this->assertNull($payload->authorizationScopes);
    }

    /** @throws Exception */
    #[Test]
    public function aUserWithoutRolesGetsNoAuthorizationScopes(): void
    {
        // Built without its constructor, the scope builder would fail if it looked for authorizations.
        $builder = new ReflectionClass(AuthorizationScopeBuilder::class)->newInstanceWithoutConstructor();
        $this->assertTrue($builder->build($this->user(), new ReflectionClass(ManagedObjectContext::class)->newInstanceWithoutConstructor())->isEmpty);
    }

    private function user(): Authorizable
    {
        return new class implements Authorizable {
            public string $username { get => "ada"; }
            public ?string $password { get => "secret"; }
            public bool $isEnabled { get => true; }
            public int $refreshTokenVersion { get => 1; set {} }
            public Set $roles { get => new Set(); }

            #[Override]
            public function isEqual(mixed $other): bool
            {
                return $this === $other;
            }

            #[Override]
            public static function defaultRepresentation(): Dictionary
            {
                return new Dictionary();
            }
        };
    }
}
