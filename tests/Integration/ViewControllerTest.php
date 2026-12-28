<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Locale;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Sabatier\Foundation\Bundle;
use Sabatier\Foundation\ObjectClass;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Service\Application;
use Sabatier\Service\HomeController;
use Sabatier\Service\Outlet;
use Sabatier\Service\Renderer;
use Sabatier\Service\SecurityHeadersPolicy;
use Sabatier\Service\ViewController;
use const Sabatier\Service\JWTPrivateKey;

final class OutletProbeViewController extends ViewController
{
    #[Outlet]
    public string $username = "ada";
    #[Outlet]
    public int $unreadCount = 3;
    public string $secret = "not an outlet";

    public bool $willLoadCalled = false;
    public bool $didLoadCalled = false;

    public function viewWillLoad(): void
    {
        $this->willLoadCalled = true;
    }

    public function viewDidLoad(): void
    {
        $this->didLoadCalled = true;
    }
}

final class RenamedProbeViewController extends ViewController
{
    protected string $name {
        get => "custom-template";
    }
}

final class ViewControllerTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $_SERVER["HTTP_HOST"] = "localhost";
        $_SERVER["REQUEST_URI"] = "/Home";
        $_SERVER["REQUEST_METHOD"] = "GET";
        ObjectClass::$staticAssociatedValues = [];
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        ObjectClass::$staticAssociatedValues = [];
        parent::tearDown();
    }

    #[Test]
    public function theTemplateIsNamedAfterTheControllerByDefault(): void
    {
        $this->assertSame("OutletProbeViewController", $this->templateName(new OutletProbeViewController()));
    }

    #[Test]
    public function aControllerMayDecoupleItsTemplateFromItsClassName(): void
    {
        $this->assertSame("custom-template", $this->templateName(new RenamedProbeViewController()));
    }

    #[Test]
    public function onlyAnnotatedPropertiesReachTheTemplate(): void
    {
        $context = $this->context(new OutletProbeViewController());
        $this->assertArrayHasKey("username", $context);
        $this->assertArrayHasKey("unreadCount", $context);
        $this->assertArrayNotHasKey("secret", $context);
    }

    #[Test]
    public function eachOutletCarriesItsCurrentValue(): void
    {
        $controller = new OutletProbeViewController();
        $controller->username = "grace";
        $context = $this->context($controller);
        $this->assertSame("grace", $context["username"]);
        $this->assertSame(3, $context["unreadCount"]);
    }

    #[Test]
    public function theTitleIsAnOutletOfItsOwn(): void
    {
        $this->assertArrayHasKey("title", $this->context(new OutletProbeViewController()));
    }

    #[Test]
    public function theContextIsBuiltOnceAndReused(): void
    {
        $controller = new OutletProbeViewController();
        $first = $this->context($controller);
        $controller->username = "changed after the first read";
        $this->assertSame($first, $this->context($controller));
    }

    #[Test]
    public function theTitleDefaultsToTheBundleName(): void
    {
        $this->assertSame(Bundle::main()->object("CFBundleName"), new OutletProbeViewController()->title);
    }

    #[Test]
    public function anAssignedTitleIsKept(): void
    {
        $controller = new OutletProbeViewController();
        $controller->title = "Dashboard";
        $this->assertSame("Dashboard", $controller->title);
    }

    #[Test]
    public function theTemplateBundleIsTheMainBundleByDefault(): void
    {
        $this->assertSame(Bundle::main(), new OutletProbeViewController()->bundle);
    }

    #[Test]
    public function noViewIsLoadedUntilItIsAskedFor(): void
    {
        $controller = new OutletProbeViewController();
        $this->assertFalse($controller->isViewLoaded);
        $this->assertFalse($controller->willLoadCalled);
        $this->assertFalse($controller->didLoadCalled);
    }

    #[Test]
    public function theRendererIsSwappableForTheWholeApplication(): void
    {
        $this->assertSame(Renderer::class, ViewController::$rendererClass);
    }

    #[Test]
    public function aControllerMayKeepItsOwnRenderer(): void
    {
        $rendererClass = ViewController::$rendererClass;
        ViewController::$rendererClass = get_class(new class (Bundle::main()) extends Renderer {});
        try {
            $this->assertInstanceOf(ViewController::$rendererClass, new OutletProbeViewController()->view->renderer);
            $this->assertSame(Renderer::class, get_class(new HomeController()->view->renderer));
        } finally {
            ViewController::$rendererClass = $rendererClass;
        }
    }

    #[Test]
    public function theHomePageAllowsItsOwnStylesWhateverTheApplicationAllows(): void
    {
        $application = Application::shared();
        $securityHeadersPolicy = $application->securityHeadersPolicy;
        $environment = ProcessInfo::processInfo()->environment;
        $privateKey = $environment[JWTPrivateKey];
        $environment[JWTPrivateKey] = "a-secret-long-enough-to-sign-the-tokens";
        $application->securityHeadersPolicy = new SecurityHeadersPolicy(contentSecurityPolicy: "default-src 'self'", xFrameOptions: "DENY");
        $_SERVER["REQUEST_URI"] = "/";
        try {
            $response = new HomeController()->response;
        } finally {
            $application->securityHeadersPolicy = $securityHeadersPolicy;
            $environment[JWTPrivateKey] = $privateKey;
        }
        $this->assertSame("DENY", $response->allHeaderFields["X-Frame-Options"]);
        $this->assertSame(1, preg_match("/<style>(.+)<\/style>/s", (string)$response->body, $matches));
        $this->assertStringNotContainsString("\r", $matches[1]);
        $hash = base64_encode(hash("sha256", $matches[1], true));
        $this->assertStringContainsString("style-src 'sha256-$hash'", (string)$response->allHeaderFields["Content-Security-Policy"]);
    }

    #[Test]
    public function theHomePageIsTheSameOnEveryRequest(): void
    {
        $this->assertSame(new HomeController()->view->render(), new HomeController()->view->render());
    }

    #[Test]
    public function theHomePageOfAnApplicationWithoutANameIsTitledWithItsMessage(): void
    {
        $controller = new HomeController();
        $page = new Renderer($controller->bundle)->render("Home", [...$this->context($controller), "title" => null]);
        $message = htmlspecialchars($controller->message);
        $this->assertStringContainsString("<title>$message</title>", $page);
        $this->assertStringContainsString("<h1>$message</h1>", $page);
        $this->assertStringNotContainsString("<p>", $page);
    }

    #[Test]
    public function theHomePageAnswersInTheLanguageOfTheApplication(): void
    {
        $locale = Locale::getDefault();
        try {
            foreach (["es_MX" => "es", "en_US" => "en", "fr_FR" => "en"] as $identifier => $language) {
                Locale::setDefault($identifier);
                $this->assertStringContainsString("<html lang=\"$language\">", new HomeController()->view->render());
            }
        } finally {
            Locale::setDefault($locale);
        }
    }

    private function templateName(ViewController $controller): string
    {
        /** @var string */
        return new ReflectionProperty(ViewController::class, "name")->getValue($controller);
    }

    /**
     * @param ViewController $controller
     * @return array<string, mixed>
     */
    private function context(ViewController $controller): array
    {
        /** @var array<string, mixed> */
        return new ReflectionProperty(ViewController::class, "context")->getValue($controller);
    }
}
