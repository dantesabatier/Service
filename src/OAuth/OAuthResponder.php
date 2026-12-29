<?php

declare(strict_types=1);

namespace Sabatier\Service\OAuth;

use Override;
use Sabatier\Service\Responder;

/** @internal */
abstract class OAuthResponder extends Responder
{
    #[Override]
    public bool $isFirstResponder {
        get => parent::$isFirstResponder::get() && $this->configuration->serves($this->request->url->path);
    }
    /** @var bool Whoever arrives here does it to obtain credentials, so there are none yet. */
    #[Override]
    public bool $isProtectedContentAvailable = true;
    protected OAuthConfiguration $configuration {
        get => $this->configuration ??= new OAuthConfiguration($this->environment);
    }
}
