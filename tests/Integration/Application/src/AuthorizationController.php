<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration\Application\src;

use Sabatier\Service\Endpoint;
use Sabatier\Service\HTMLTransformer;
use Sabatier\Service\NoCacheHeaderTransformer;
use const Sabatier\Service\OAuthAuthorizationEndpointPath;

#[Endpoint(OAuthAuthorizationEndpointPath, [HTMLTransformer::class, NoCacheHeaderTransformer::class])]
final class AuthorizationController extends \Sabatier\Service\OAuth\AuthorizationController
{
}
