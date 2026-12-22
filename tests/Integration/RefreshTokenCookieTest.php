<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\ObjectClass;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Foundation\URL;
use Sabatier\Service\AccessEvaluator;
use Sabatier\Service\AccessEvaluatorChain;
use Sabatier\Service\AuthenticationManager;
use Sabatier\Service\AuthenticationScheme;
use Sabatier\Service\AuthorizationHeader;
use Sabatier\Service\JSONWebTokenAccessTimeEvaluator;
use Sabatier\Service\JSONWebTokenRefreshTimeEvaluator;
use Sabatier\Service\RefreshTokenCookie;
use Sabatier\Service\RefreshTokenCookieTransformer;
use Sabatier\Service\Response;
use Sabatier\Service\ResponseTransformerContext;
use const Sabatier\Service\JWTPrivateKey;
use const Sabatier\Service\JWTRefreshValidityTimeIntervalKey;
use const Sabatier\Service\RefreshTokenCookieName;

/**
 * The refresh token leaves the page's reach only if the cookie alone can renew a session: the
 * header must not, and an expired token must not either.
 */
final class RefreshTokenCookieTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server;
    /** @var array<string, mixed> */
    private array $cookies;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $this->cookies = $_COOKIE;
        ProcessInfo::processInfo()->environment[JWTPrivateKey] = "a-secret-long-enough-to-sign-the-tokens";
        ProcessInfo::processInfo()->environment[JWTRefreshValidityTimeIntervalKey] = "604800";
    }

    #[Override]
    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_COOKIE = $this->cookies;
        unset(ProcessInfo::processInfo()->environment[JWTPrivateKey], ProcessInfo::processInfo()->environment[JWTRefreshValidityTimeIntervalKey]);
        ObjectClass::$staticAssociatedValues = [];
        parent::tearDown();
    }

    #[Test]
    public function theCookieIsOutOfReachOfScriptsAndOfPlainHTTP(): void
    {
        $this->assertSame("refreshToken=issued; Path=/; Max-Age=604800; Secure; HttpOnly; SameSite=Lax", new RefreshTokenCookie("issued", 604800)->headerValue());
    }

    #[Test]
    public function anEmptyCookieTellsTheClientToDiscardIt(): void
    {
        $this->assertSame("refreshToken=; Path=/; Max-Age=0; Secure; HttpOnly; SameSite=Lax", new RefreshTokenCookie()->headerValue());
    }

    #[Test]
    public function theTransformerWritesTheCookieOfTheContext(): void
    {
        $cookie = new RefreshTokenCookie("issued", 60);
        $this->assertSame($cookie->headerValue(), $this->transform($cookie)->allHeaderFields["Set-Cookie"]);
    }

    #[Test]
    public function aResponseWithoutACookiePassesThrough(): void
    {
        $this->assertNull($this->transform(null)->allHeaderFields["Set-Cookie"]);
    }

    #[Test]
    public function theRefreshReadsItsTokenFromTheCookieAndIgnoresTheHeader(): void
    {
        $_COOKIE[RefreshTokenCookieName] = "from-cookie";
        $header = $this->authorizationHeader("/refresh");
        $this->assertSame(AuthenticationScheme::bearer, $header->scheme);
        $this->assertSame("from-cookie", $header->value);
    }

    #[Test]
    public function theRefreshCarriesNoCredentialsWithoutTheCookie(): void
    {
        unset($_COOKIE[RefreshTokenCookieName]);
        $this->assertSame("", $this->authorizationHeader("/refresh")->value);
    }

    #[Test]
    public function anyOtherActionReadsTheHeaderAndIgnoresTheCookie(): void
    {
        $_COOKIE[RefreshTokenCookieName] = "from-cookie";
        $this->assertSame("from-header", $this->authorizationHeader("/logout")->value);
    }

    #[Test]
    public function theRefreshReadsTheHeaderWhenTheTokensAreNotSeparate(): void
    {
        unset(ProcessInfo::processInfo()->environment[JWTRefreshValidityTimeIntervalKey]);
        $_COOKIE[RefreshTokenCookieName] = "from-cookie";
        $this->assertSame("from-header", $this->authorizationHeader("/refresh")->value);
    }

    #[Test]
    public function aSeparateRefreshTokenExpires(): void
    {
        $evaluators = $this->evaluatorClasses();
        $this->assertContains(JSONWebTokenAccessTimeEvaluator::class, $evaluators);
        $this->assertNotContains(JSONWebTokenRefreshTimeEvaluator::class, $evaluators);
    }

    private function transform(?RefreshTokenCookie $cookie): Response
    {
        return new RefreshTokenCookieTransformer(new Response(new URL("http://localhost/login")), new ResponseTransformerContext(refreshTokenCookie: $cookie))->response;
    }

    private function authorizationHeader(string $path): AuthorizationHeader
    {
        $header = new ReflectionProperty(AuthenticationManager::class, "authorizationHeader")->getValue($this->manager($path));
        $this->assertInstanceOf(AuthorizationHeader::class, $header);
        return $header;
    }

    /** @return list<class-string<AccessEvaluator>> */
    private function evaluatorClasses(): array
    {
        $evaluator = $this->manager("/refresh")->accessEvaluator;
        $this->assertInstanceOf(AccessEvaluatorChain::class, $evaluator);
        /** @var list<class-string<AccessEvaluator>> */
        return $evaluator->evaluators->map(fn(AccessEvaluator $evaluator): string => $evaluator::class)->array;
    }

    private function manager(string $path): AuthenticationManager
    {
        ObjectClass::$staticAssociatedValues = [];
        $_SERVER["HTTP_HOST"] = "localhost";
        $_SERVER["REQUEST_URI"] = $path;
        $_SERVER["REQUEST_METHOD"] = HTTPRequestMethod::post;
        $_SERVER["HTTP_AUTHORIZATION"] = "Bearer from-header";
        return new AuthenticationManager();
    }
}
