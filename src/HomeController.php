<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Locale;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Bundle;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use function Sabatier\Foundation\fatal_error;
use function Sabatier\Foundation\localized_string;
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
            $hash = base64_encode(hash("sha256", $this->styles, true));
            return new SecurityHeadersPolicy("default-src 'none'; img-src 'self'; style-src 'sha256-$hash'; base-uri 'none'; form-action 'none'", $policy->strictTransportSecurity, $policy->xContentTypeOptions, $policy->xFrameOptions, $policy->referrerPolicy, $policy->permissionsPolicy);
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
    /** @var string The style sheet of the page, with the line endings a browser normalizes it to before checking its hash. */
    #[Outlet]
    private(set) string $styles {
        get => $this->styles ??= str_replace("\r\n", "\n", FileManager::default()->contents((string)$this->bundle->path("Home", "css")) ?? fatal_error("\"Home.css\" could not be read from the bundle of the framework."));
    }
    #[Outlet]
    public string $language {
        get {
            $language = (string)Locale::getPrimaryLanguage(Locale::getDefault());
            return $this->bundle->localizations->containsElement($language) ? $language : "en";
        }
    }
}
