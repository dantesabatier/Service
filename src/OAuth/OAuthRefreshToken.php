<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use function Sabatier\Foundation\base64_url_encode;
use function Sabatier\Foundation\read_random;

/**
 * Names its grant besides carrying a secret, which is what tells a token already replaced from one that never existed.
 *
 * @internal
 */
final readonly class OAuthRefreshToken
{
    private const string pattern = "/^([\w-]{43})\.([\w-]{43})$/D";
    private const int secretLength = 32;

    public string $key;
    public string $hash;

    /**
     * @param string $identifier
     * @param string $secret
     */
    public function __construct(private string $identifier, private string $secret)
    {
        $this->key = "oauth:grant:" . hash("sha256", $identifier);
        $this->hash = hash("sha256", $secret);
    }

    /** The grant takes its name from the code, so a code presented again leads to the access it already gave. */
    public static function forCode(string $code): OAuthRefreshToken
    {
        return new OAuthRefreshToken(base64_url_encode(hash("sha256", "grant:$code", true)), self::secret());
    }

    public static function parse(string $token): ?OAuthRefreshToken
    {
        return preg_match(self::pattern, $token, $matches) === 1 ? new OAuthRefreshToken($matches[1], $matches[2]) : null;
    }

    private static function secret(): string
    {
        return base64_url_encode(read_random(self::secretLength));
    }

    public function next(): OAuthRefreshToken
    {
        return new OAuthRefreshToken($this->identifier, self::secret());
    }

    public function encoded(): string
    {
        return "$this->identifier.$this->secret";
    }
}
