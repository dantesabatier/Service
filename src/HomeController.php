<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Locale;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Bundle;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use function Sabatier\Foundation\localized_string;
use function Sabatier\Foundation\read_random;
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
    /** @var SecurityHeadersPolicy The page carries its own styles, which the policy of the application may not allow. Whether it can be framed is still for the application to say. */
    #[Override]
    protected SecurityHeadersPolicy $securityHeadersPolicy {
        get {
            $policy = parent::$securityHeadersPolicy::get();
            return new SecurityHeadersPolicy("default-src 'none'; img-src 'self'; style-src 'nonce-$this->nonce'; base-uri 'none'; form-action 'none'", $policy->strictTransportSecurity, $policy->xContentTypeOptions, $policy->xFrameOptions, $policy->referrerPolicy, $policy->permissionsPolicy);
        }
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
    public string $message {
        get => localized_string("The application is running.");
    }
    #[Outlet]
    public ?string $release {
        get {
            $shortVersion = Bundle::main()->object(kCFBundleShortVersionStringKey);
            $version = Bundle::main()->object(kCFBundleVersionKey);
            return $shortVersion === null ? null : sprintf(localized_string("Version %s"), $version === null ? $shortVersion : "$shortVersion ($version)");
        }
    }
    #[Outlet]
    public ?string $copyright {
        get => Bundle::main()->object(kCFBundleHumanReadableCopyright);
    }
    #[Outlet]
    private(set) string $nonce {
        get => $this->nonce ??= base64_encode(read_random(16));
    }
    #[Outlet]
    public string $language {
        get {
            $language = (string)Locale::getPrimaryLanguage(Locale::getDefault());
            return $this->bundle->localizations->containsElement($language) ? $language : "en";
        }
    }
}
