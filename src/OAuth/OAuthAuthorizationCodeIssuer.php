<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use function Sabatier\Foundation\base64_url_encode;
use function Sabatier\Foundation\read_random;
use const Sabatier\Service\OAuthAuthorizationCodeTTL;

/**
 * The store only ever sees a hash, so reading it does not reveal a code that can be exchanged.
 *
 * @internal
 */
final readonly class OAuthAuthorizationCodeIssuer
{
    private const int codeLength = 32;

    /** @param OAuthStore $store */
    public function __construct(private OAuthStore $store)
    {
    }

    public static function key(string $code): string
    {
        return "oauth:code:" . hash("sha256", $code);
    }

    public function issue(OAuthAuthorizationCode $authorization): string
    {
        $code = base64_url_encode(read_random(self::codeLength));
        $this->store->storeCode(self::key($code), $authorization, OAuthAuthorizationCodeTTL);
        return $code;
    }
}
