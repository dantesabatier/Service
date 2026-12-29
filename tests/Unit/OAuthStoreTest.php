<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\OAuth {

    use Sabatier\Service\Tests\Unit\APCuStandIn;

    function apcu_store(string $key, mixed $value, int $ttl): bool
    {
        APCuStandIn::$values[$key] = $value;
        APCuStandIn::$ttls[$key] = $ttl;
        return true;
    }

    function apcu_fetch(string $key, ?bool &$success = null): mixed
    {
        $success = isset(APCuStandIn::$values[$key]);
        return APCuStandIn::$values[$key] ?? false;
    }

    function apcu_delete(string $key): bool
    {
        $isDeleted = isset(APCuStandIn::$values[$key]) && !APCuStandIn::$isTakenByAnother;
        unset(APCuStandIn::$values[$key]);
        return $isDeleted;
    }

    function apcu_exists(string $key): bool
    {
        return isset(APCuStandIn::$values[$key]);
    }
}

namespace Sabatier\Service\Tests\Unit {

    use Override;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\Test;
    use PHPUnit\Framework\TestCase;
    use Redis;
    use ReflectionClass;
    use ReflectionProperty;
    use Sabatier\Foundation\Dictionary;
    use Sabatier\Service\OAuth\APCuOAuthStore;
    use Sabatier\Service\OAuth\InMemoryOAuthStore;
    use Sabatier\Service\OAuth\OAuthAuthorizationCode;
    use Sabatier\Service\OAuth\OAuthAuthorizationCodeIssuer;
    use Sabatier\Service\OAuth\OAuthGrant;
    use Sabatier\Service\OAuth\OAuthRefreshToken;
    use Sabatier\Service\OAuth\OAuthStore;
    use Sabatier\Service\OAuth\RedisOAuthStore;

    final class APCuStandIn
    {
        /** @var array<string, mixed> */
        public static array $values = [];
        /** @var array<string, int> */
        public static array $ttls = [];
        public static bool $isTakenByAnother = false;
    }

    final class RedisStandIn extends Redis
    {
        /** @var array<string, string> */
        public array $values = [];
        /** @var array<string, int> */
        public array $ttls = [];
        public ?string $keyRemovedByAnother = null;
        /** @var array<string, array<string, true>> */
        public array $sets = [];

        /**
         * @param string $key
         * @return string|false
         */
        #[Override]
        public function get($key): string|false
        {
            return $this->values[$key] ?? false;
        }

        /**
         * @param string $key
         * @param int $expire
         * @param string $value
         * @return bool
         */
        #[Override]
        public function setex($key, $expire, $value): bool
        {
            $this->values[$key] = $value;
            $this->ttls[$key] = $expire;
            unset($this->values[(string)$this->keyRemovedByAnother]);
            return true;
        }

        /**
         * @param string $key
         * @param int $timeout
         * @param string|null $mode
         * @return bool
         */
        #[Override]
        public function expire($key, $timeout, $mode = null): bool
        {
            $exists = isset($this->values[$key]);
            $this->ttls[$key] = $timeout;
            return $exists;
        }

        /**
         * @param string|array<array-key, mixed> $key
         * @param string ...$other_keys
         * @return int|false
         */
        #[Override]
        public function del($key, ...$other_keys): int|false
        {
            $count = is_string($key) && isset($this->values[$key]) ? 1 : 0;
            unset($this->values[is_string($key) ? $key : ""]);
            return $count;
        }

        /**
         * @param string $key
         * @param mixed $value
         * @param mixed ...$other_values
         * @return int|false
         */
        #[Override]
        public function sAdd($key, $value, ...$other_values): int|false
        {
            $this->sets[$key][(string)$value] = true;
            return 1;
        }

        /**
         * @param string $key
         * @return array<int, string>|false
         */
        #[Override]
        public function sMembers($key): array|false
        {
            return new Dictionary($this->sets[$key] ?? [])->keys->array;
        }

        /**
         * @param string $key
         * @param mixed $value
         * @param mixed ...$other_values
         * @return int|false
         */
        #[Override]
        public function sRem($key, $value, ...$other_values): int|false
        {
            unset($this->sets[$key][(string)$value]);
            return 1;
        }
    }

    final class OAuthStoreTest extends TestCase
    {
        private OAuthGrant $grant {
            get => $this->grant ??= new OAuthGrant("https://claude.ai/client.json", "ana", "a fingerprint", "https://api.example.com/mcp");
        }
        private OAuthAuthorizationCode $authorization {
            get => $this->authorization ??= new OAuthAuthorizationCode($this->grant, "http://localhost:3118/callback", str_repeat("a", 43));
        }

        #[Override]
        protected function setUp(): void
        {
            parent::setUp();
            APCuStandIn::$values = [];
            APCuStandIn::$ttls = [];
            APCuStandIn::$isTakenByAnother = false;
            InMemoryOAuthStore::reset();
        }

        /** @return array<string, array{OAuthStore}> */
        public static function stores(): array
        {
            return ["in memory" => [new InMemoryOAuthStore()], "in APCu" => [new APCuOAuthStore()], "in Redis" => [self::redisStore(new RedisStandIn())]];
        }

        #[Test]
        #[DataProvider("stores")]
        public function aCodeIsTakenOnce(OAuthStore $store): void
        {
            $store->storeCode("key", $this->authorization, 60);
            $this->assertEquals($this->authorization, $store->takeCode("key"));
            $this->assertNull($store->takeCode("key"));
        }

        #[Test]
        #[DataProvider("stores")]
        public function anUnknownCodeIsNotTaken(OAuthStore $store): void
        {
            $this->assertNull($store->takeCode("key"));
        }

        #[Test]
        public function anExpiredCodeIsNotTaken(): void
        {
            $store = new InMemoryOAuthStore();
            $store->storeCode("key", $this->authorization, 0);
            $this->assertNull($store->takeCode("key"));
        }

        #[Test]
        public function onlyOneOfTwoSimultaneousRequestsTakesACode(): void
        {
            $store = new APCuOAuthStore();
            $store->storeCode("key", $this->authorization, 60);
            APCuStandIn::$isTakenByAnother = true;
            $this->assertNull($store->takeCode("key"));
        }

        #[Test]
        public function aCodeIsStoredForAMinuteUnderItsHash(): void
        {
            $store = new APCuOAuthStore();
            $code = new OAuthAuthorizationCodeIssuer($store)->issue($this->authorization);
            $this->assertMatchesRegularExpression("/^[\w-]{43}$/", $code);
            $this->assertSame([OAuthAuthorizationCodeIssuer::key($code) => 60], APCuStandIn::$ttls);
            $this->assertStringNotContainsString($code, serialize(APCuStandIn::$values));
            $this->assertEquals($this->authorization, $store->takeCode(OAuthAuthorizationCodeIssuer::key($code)));
        }

        #[Test]
        public function everyCodeIsDifferent(): void
        {
            $issuer = new OAuthAuthorizationCodeIssuer(new InMemoryOAuthStore());
            $this->assertNotSame($issuer->issue($this->authorization), $issuer->issue($this->authorization));
        }

        #[Test]
        #[DataProvider("stores")]
        public function theCurrentTokenRenewsAGrantAndTheReplacedOneStillDoesForAMoment(OAuthStore $store): void
        {
            $store->storeGrant("grant", $this->grant, "one", 100);
            $this->assertEquals($this->grant, $store->grant("grant"));
            $this->assertFalse($store->rotateGrant("grant", "other", "two", 100));
            $this->assertTrue($store->rotateGrant("grant", "one", "two", 100));
            $this->assertTrue($store->rotateGrant("grant", "one", "three", 100));
            $this->assertTrue($store->rotateGrant("grant", "two", "four", 100));
            $this->assertTrue($store->rotateGrant("grant", "three", "five", 100));
            $this->assertEquals($this->grant, $store->grant("grant"));
        }

        #[Test]
        public function presentingAReplacedTokenAgainDoesNotProlongIt(): void
        {
            $redis = new RedisStandIn();
            foreach ([new APCuOAuthStore(), self::redisStore($redis)] as $store) {
                $store->storeGrant("grant", $this->grant, "one", 100);
                $store->rotateGrant("grant", "one", "two", 100);
                $this->assertSame(30, $store instanceof APCuOAuthStore ? APCuStandIn::$ttls["grant:one"] : $redis->ttls["grant:one"]);
                APCuStandIn::$ttls["grant:one"] = $redis->ttls["grant:one"] = 5;
                $this->assertTrue($store->rotateGrant("grant", "one", "three", 100));
                $this->assertSame([5, 5], [APCuStandIn::$ttls["grant:one"], $redis->ttls["grant:one"]]);
            }
        }

        #[Test]
        public function aUserHasTheGrantsTheyGaveUntilTheyEnd(): void
        {
            foreach ([new InMemoryOAuthStore(), self::redisStore(new RedisStandIn())] as $store) {
                $store->storeGrant("one", $this->grant, "hash", 100);
                $store->storeGrant("two", $this->grant, "hash", 100);
                $store->storeGrant("three", new OAuthGrant("https://claude.ai/client.json", "bruno", "a fingerprint", "https://api.example.com/mcp"), "hash", 100);
                $store->removeGrant("two");
                $this->assertSame(["one"], $store->grants("ana")->keys->array);
                $this->assertSame(["three"], $store->grants("bruno")->keys->array);
                $this->assertTrue($store->grants("carla")->isEmpty);
            }
        }

        #[Test]
        public function aGrantStoredByAnEarlierVersionIsStillRead(): void
        {
            APCuStandIn::$values["grant"] = "O:33:\"Sabatier\\Service\\OAuth\\OAuthGrant\":4:{s:16:\"clientIdentifier\";s:1:\"a\";s:7:\"subject\";s:3:\"ana\";s:21:\"credentialFingerprint\";s:1:\"b\";s:8:\"resource\";s:1:\"c\";}";
            $grant = new APCuOAuthStore()->grant("grant");
            $this->assertSame(["ana", "", null], [$grant?->subject, $grant?->clientName, $grant?->date]);
        }

        #[Test]
        #[DataProvider("stores")]
        public function aRemovedGrantIsNotRenewed(OAuthStore $store): void
        {
            $store->storeGrant("removed", $this->grant, "one", 100);
            $store->removeGrant("removed");
            $this->assertNull($store->grant("removed"));
            $this->assertFalse($store->rotateGrant("removed", "one", "two", 100));
            $this->assertNull($store->grant("removed"));
        }

        #[Test]
        public function anExpiredGrantIsNotRenewed(): void
        {
            $store = new InMemoryOAuthStore();
            $store->storeGrant("grant", $this->grant, "one", 0);
            $this->assertNull($store->grant("grant"));
            $this->assertFalse($store->rotateGrant("grant", "one", "two", 100));
        }

        #[Test]
        public function renewingExtendsTheGrantInAPCu(): void
        {
            $store = new APCuOAuthStore();
            $store->storeGrant("grant", $this->grant, "one", 100);
            $store->rotateGrant("grant", "one", "two", 200);
            $this->assertSame(200, APCuStandIn::$ttls["grant"]);
            $this->assertSame(200, APCuStandIn::$ttls["grant:two"]);
        }

        #[Test]
        public function renewingExtendsTheGrantInRedis(): void
        {
            $redis = new RedisStandIn();
            $store = self::redisStore($redis);
            $store->storeGrant("grant", $this->grant, "one", 100);
            $store->rotateGrant("grant", "one", "two", 200);
            $this->assertSame(200, $redis->ttls["grant"]);
            $this->assertSame(200, $redis->ttls["grant:two"]);
        }

        #[Test]
        public function aGrantRemovedDuringItsRenewalStaysRemovedInAPCu(): void
        {
            $store = new APCuOAuthStore();
            $store->storeGrant("grant", $this->grant, "one", 100);
            $store->removeGrant("grant");
            $store->storeGrant("grant", $this->grant, "two", 100);
            $this->assertNull($store->grant("grant"));
            $this->assertFalse($store->rotateGrant("grant", "two", "three", 100));
        }

        #[Test]
        public function aGrantRemovedDuringItsRenewalStaysRemovedInRedis(): void
        {
            $redis = new RedisStandIn();
            $store = self::redisStore($redis);
            $store->storeGrant("grant", $this->grant, "one", 100);
            $redis->keyRemovedByAnother = "grant";
            $this->assertFalse($store->rotateGrant("grant", "one", "two", 100));
            $this->assertNull($store->grant("grant"));
        }

        #[Test]
        public function removingWhatDoesNotExistLeavesNothingInAPCu(): void
        {
            new APCuOAuthStore()->removeGrant("made up");
            $this->assertSame([], APCuStandIn::$values);
        }

        #[Test]
        public function aRefreshTokenKeepsItsGrantWhenItIsReplaced(): void
        {
            $token = OAuthRefreshToken::forCode("a code");
            $next = $token->next();
            $this->assertSame($token->key, $next->key);
            $this->assertNotSame($token->hash, $next->hash);
            $this->assertSame($token->key, OAuthRefreshToken::forCode("a code")->key);
            $this->assertEquals($token, OAuthRefreshToken::parse($token->encoded()));
            $this->assertStringNotContainsString(explode(".", $token->encoded())[0], $token->key);
            $this->assertNull(OAuthRefreshToken::parse("{$token->encoded()}\n"));
            $this->assertNull(OAuthRefreshToken::parse("something else"));
        }

        private static function redisStore(Redis $redis): RedisOAuthStore
        {
            $store = new ReflectionClass(RedisOAuthStore::class)->newInstanceWithoutConstructor();
            new ReflectionProperty(RedisOAuthStore::class, "redis")->setValue($store, $redis);
            return $store;
        }
    }
}
