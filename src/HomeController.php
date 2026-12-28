<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Bundle;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use const Sabatier\Foundation\kCFBundleHumanReadableCopyright;
use const Sabatier\Foundation\kCFBundleNameKey;
use const Sabatier\Foundation\kCFBundleShortVersionStringKey;
use const Sabatier\Foundation\kCFBundleVersionKey;

/** @internal */
#[Endpoint("/", transformers: [HTMLTransformer::class])]
final class HomeController extends ViewController
{
    /** @var ArrayClass<string> */
    #[Override]
    protected ArrayClass $allowedMethods {
        get => new ArrayClass([HTTPRequestMethod::get]);
    }
    #[Override]
    protected string $name = "Home";
    #[Override]
    public bool $isProtectedContentAvailable = true;
    #[Override]
    public Bundle $bundle {
        get => $this->bundle ??= Bundle::bundleForClass(self::class);
    }
    /** @var Renderer The template belongs to the framework, so the renderer the application chose for its own does not apply. */
    #[Override]
    protected Renderer $renderer {
        get => $this->renderer ??= new Renderer($this->bundle);
    }
    #[Outlet]
    #[Override]
    public ?string $title {
        get => Bundle::main()->object(kCFBundleNameKey);
    }
    #[Outlet]
    public ?string $version {
        get => Bundle::main()->object(kCFBundleVersionKey);
    }
    #[Outlet]
    public ?string $shortVersion {
        get => Bundle::main()->object(kCFBundleShortVersionStringKey);
    }
    #[Outlet]
    public ?string $copyright {
        get => Bundle::main()->object(kCFBundleHumanReadableCopyright);
    }
}
