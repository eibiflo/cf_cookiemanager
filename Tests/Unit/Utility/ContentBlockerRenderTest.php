<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Utility;

use CodingFreaks\CfCookiemanager\Event\ClassifyFormEvent;
use CodingFreaks\CfCookiemanager\Service\Frontend\ServiceClassifier;
use CodingFreaks\CfCookiemanager\Utility\RenderUtility;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\AbstractLogger;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * cfHook() with the site setting content_blocker_enabled: forms with a captcha, data-cf-block
 * markup, and the passes for iframes and scripts after them. The service list is the one of the
 * CodingFreaks catalogue for the services used here.
 */
#[AllowMockObjectsWithoutExpectations]
final class ContentBlockerRenderTest extends UnitTestCase
{
    private const ON = ['script_blocking' => 0, 'content_blocker_enabled' => true];
    private const OFF = ['script_blocking' => 0];
    private const ROOT = ['uid' => 1];

    /** @var array<string, list<string>> */
    private const SERVICES = [
        'youtube' => ['.youtube.com', '.youtube-nocookie.com', '.ytimg.com'],
        'googlerecaptcha' => ['.google.com/recaptcha', 'gstatic.com/recaptcha'],
        'googlemaps' => ['.google.com/maps', 'maps.googleapis.com'],
        'cfcookiemanager' => ['[cookiemanager]'],
        'jsdelivr' => ['cdn.jsdelivr.net'],
    ];

    /** @var list<array{string, string, array<string, mixed>}> */
    public array $logged = [];

    /** @var list<ClassifyFormEvent> */
    public array $formEvents = [];

    private function subject(): RenderUtility
    {
        $classifier = $this->createMock(ServiceClassifier::class);
        $classifier->method('classifyByProvider')->willReturnCallback(static function (string $url): string|false {
            foreach (self::SERVICES as $identifier => $providers) {
                foreach ($providers as $provider) {
                    if (str_contains($url, $provider)) {
                        return $identifier;
                    }
                }
            }
            return false;
        });
        $classifier->method('knows')->willReturnCallback(static fn(string $id): bool => isset(self::SERVICES[$id]));
        $classifier->method('isRequired')->willReturnCallback(static fn(string $id): bool => $id === 'cfcookiemanager');

        $test = $this;
        $dispatcher = new class ($test) implements EventDispatcherInterface {
            public function __construct(private ContentBlockerRenderTest $test) {}
            public function dispatch(object $event): object
            {
                $event instanceof ClassifyFormEvent && $this->test->formEvents[] = $event;
                return $event;
            }
        };

        $subject = new RenderUtility($dispatcher, $this->createStub(ViewFactoryInterface::class), $classifier);
        $subject->setLogger(new class ($test) extends AbstractLogger {
            public function __construct(private ContentBlockerRenderTest $test) {}
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->test->logged[] = [(string)$level, (string)$message, $context];
            }
        });

        return $subject;
    }

    private static function fixture(string $name): string
    {
        return (string)file_get_contents(__DIR__ . '/../Fixtures/Forms/' . $name);
    }

    #[Test]
    public function aFormWithReCaptchaIsHeldBackAsAWholeAndItsScriptsWait(): void
    {
        $page = '<html><head><script src="https://www.google.com/recaptcha/api.js" async="async"></script></head><body>'
            . self::fixture('powermailcaptcha-recaptcha-v2.html') . '</body></html>';

        $result = $this->subject()->cfHook($page, self::ON, self::ROOT);

        self::assertMatchesRegularExpression('#<div data-cf-block="content" data-service="googlerecaptcha" hidden><form data-powermail-validate#', $result);
        self::assertMatchesRegularExpression('#</form></div>\s*</body>#', $result);
        self::assertStringContainsString('<script src="//www.google.com/recaptcha/api.js?hl=de" async defer type="text/plain" data-service="googlerecaptcha"></script>', $result);
        // api.js of the AssetCollector outside the form is held back by the script pass
        self::assertStringContainsString('<script src="https://www.google.com/recaptcha/api.js" async="async" type="text/plain" data-service="googlerecaptcha">', $result);
        self::assertDoesNotMatchRegularExpression('#<script(?![^>]*text/plain)[^>]*google\.com/recaptcha#', $result);
    }

    #[Test]
    public function theEvowebFormsAreHeldBackVisibleAndInvisible(): void
    {
        foreach (['evoweb-recaptcha-form-visible.html', 'evoweb-recaptcha-form-invisible.html'] as $fixture) {
            $html = '<body><script>var x;</script>' . self::fixture($fixture) . '</body>';
            $result = $this->subject()->cfHook($html, self::ON, self::ROOT);
            self::assertStringContainsString('<div data-cf-block="content" data-service="googlerecaptcha" hidden><form enctype="multipart/form-data"', $result, $fixture);
        }
    }

    #[Test]
    public function withTheSwitchOffNoFormAndNoBlockIsTouched(): void
    {
        $html = '<body><script>var x;</script>' . self::fixture('evoweb-recaptcha-form-visible.html')
            . '<div data-cf-block="content" data-service="googlemaps"><iframe src="https://www.google.com/maps/embed?pb=1"></iframe></div></body>';

        $result = $this->subject()->cfHook($html, self::OFF, self::ROOT);

        self::assertStringNotContainsString(' hidden>', $result);
        self::assertStringContainsString('<div data-cf-block="content" data-service="googlemaps"><div style="" data-service="googlemaps" data-id="https://www.google.com/maps/embed?pb=1" data-autoscale=""></div></div>', $result);
        self::assertSame([], $this->formEvents);
    }

    #[Test]
    public function aFormWithTheOptOutAttributeOrInsideABlockIsNotWrappedAgain(): void
    {
        $form = self::fixture('in2code-powermailrecaptcha.html');
        $optOut = str_replace('<form ', '<form data-script-blocking-disabled="true" ', $form);
        $html = '<body><script>var x;</script>' . $optOut
            . '<div data-cf-block="content" data-service="googlemaps">' . $form . '</div></body>';

        $result = $this->subject()->cfHook($html, self::ON, self::ROOT);

        self::assertStringContainsString('<form data-script-blocking-disabled="true" data-powermail-validate', $result);
        self::assertSame(0, substr_count($result, 'data-service="googlerecaptcha" hidden'));
        self::assertSame(1, substr_count($result, 'data-cf-block="content"'));
        // the reCAPTCHA script inside the maps block waits for its own service
        self::assertStringContainsString('api.js?hl=de" async defer type="text/plain" data-service="googlerecaptcha"', $result);
    }

    #[Test]
    public function integratorMarkupIsMadeInertAndRequiredOrUnknownServicesAreHandled(): void
    {
        $html = '<body><script>var x;</script>'
            . '<div data-cf-block="content" data-service="googlemaps" class="map"><iframe src="https://www.google.com/maps/embed?pb=1"></iframe><script>initMap()</script></div>'
            . '<iframe data-cf-block="iframe" data-service="youtube" src="https://www.youtube.com/embed/x" title="v"></iframe>'
            . '<div data-cf-block="content" data-service="cfcookiemanager" hidden><img src="https://typo14.test/a.png"></div>'
            . '<div data-cf-block="content" data-service="notinthebanner"><img src="https://x.test/a.png"></div>'
            . '<div data-cf-block="content" data-service="notinthebanner"><img src="https://x.test/b.png"></div>'
            . '<div data-cf-block="video" data-service="youtube"><img src="https://x.test/c.png"></div>'
            . '</body>';

        $result = $this->subject()->cfHook($html, self::ON, self::ROOT);

        self::assertStringContainsString('<div data-cf-block="content" data-service="googlemaps" class="map" hidden><iframe data-cf-src="https://www.google.com/maps/embed?pb=1"></iframe><script type="text/plain" data-service="googlemaps">initMap()</script></div>', $result);
        self::assertStringContainsString('<iframe data-cf-block="iframe" data-service="youtube" hidden data-cf-src="https://www.youtube.com/embed/x" title="v"></iframe>', $result);
        self::assertStringContainsString('<div data-service="cfcookiemanager"><img src="https://typo14.test/a.png"></div>', $result, 'a required service is delivered as it is');
        self::assertStringContainsString('<div data-cf-block="content" data-service="notinthebanner" hidden><img data-cf-src="https://x.test/a.png"></div>', $result, 'unknown service: blocked anyway');
        self::assertStringContainsString('<div data-cf-block="video" data-service="youtube"><img src="https://x.test/c.png"></div>', $result, 'unknown type: as written');

        $messages = array_column($this->logged, 1);
        self::assertCount(2, $messages, 'one warning per unknown service and one for the unknown type');
        self::assertStringContainsString('does not know', $messages[0]);
        self::assertSame('notinthebanner', $this->logged[0][2]['service']);
    }

    #[Test]
    public function aFormWithABlockedClassStaysVisibleButItsCaptchaWaits(): void
    {
        $form = str_replace('<form ', '<form data-cf-blocked-class="cf-consent-pending" ', self::fixture('powermailcaptcha-recaptcha-v2.html'));

        $result = $this->subject()->cfHook('<body><script>var x;</script>' . $form . '</body>', self::ON, self::ROOT);

        self::assertStringContainsString('<div data-cf-block="content" data-service="googlerecaptcha" data-cf-blocked-class="cf-consent-pending" class="cf-consent-pending"><form data-cf-blocked-class="cf-consent-pending"', $result);
        self::assertStringNotContainsString('googlerecaptcha" hidden', $result);
        self::assertStringContainsString('api.js?hl=de" async defer type="text/plain" data-service="googlerecaptcha"', $result);
        $subject = $this->subject();
        self::assertSame($result, $subject->cfHook($result, self::ON, self::ROOT));
    }

    #[Test]
    public function cfHookIsIdempotent(): void
    {
        $html = '<html><head><script src="https://www.google.com/recaptcha/api.js"></script></head><body>'
            . self::fixture('evoweb-recaptcha-form-visible.html')
            . '<iframe src="https://www.youtube.com/embed/x"></iframe>'
            . '<div data-cf-block="content" data-service="googlemaps"><iframe src="https://www.google.com/maps/embed?pb=1"></iframe></div>'
            . '<script type="module" src="https://cdn.jsdelivr.net/npm/x/m.js"></script></body></html>';
        $subject = $this->subject();

        $once = $subject->cfHook($html, self::ON, self::ROOT);

        self::assertSame($once, $subject->cfHook($once, self::ON, self::ROOT));
        self::assertDoesNotMatchRegularExpression('#\ssrc="https://(www\.youtube|www\.google|cdn\.jsdelivr)#', preg_replace('#<script[^>]*text/plain[^>]*>#', '', $once));
    }

    #[Test]
    public function replaceScriptKeepsAKnownDataServiceSkipsHeldBackScriptsAndKeepsAModule(): void
    {
        $html = '<p>x</p><script data-service="youtube" src="https://www.google.com/recaptcha/api.js"></script>'
            . '<script data-service="notinthebanner" src="https://www.google.com/recaptcha/api.js?2"></script>'
            . '<script type="text/plain" data-service="notinthebanner" src="https://www.google.com/recaptcha/api.js?3"></script>'
            . '<script type="text/plain" data-service="googlemaps" src="https://www.youtube.com/iframe_api"></script>'
            . '<script type="module" src="https://cdn.jsdelivr.net/npm/x/m.js"></script>';

        $result = $this->subject()->replaceScript($html, self::OFF, self::ROOT);

        self::assertStringContainsString('<script data-service="youtube" src="https://www.google.com/recaptcha/api.js" type="text/plain"></script>', $result);
        // A data-service the banner does not know would never be revived, it is replaced as before
        self::assertStringContainsString('<script data-service="googlerecaptcha" src="https://www.google.com/recaptcha/api.js?2" type="text/plain"></script>', $result);
        self::assertStringContainsString('<script type="text/plain" data-service="googlerecaptcha" src="https://www.google.com/recaptcha/api.js?3"></script>', $result);
        self::assertStringContainsString('<script type="text/plain" data-service="googlemaps" src="https://www.youtube.com/iframe_api"></script>', $result);
        self::assertStringContainsString('<script type="text/plain" src="https://cdn.jsdelivr.net/npm/x/m.js" data-service="jsdelivr" data-type="module"></script>', $result);
    }

    #[Test]
    public function aLargePageStaysFast(): void
    {
        $chunk = '<div class="row"><p>Text <a href="/x">link</a> <img src="/fileadmin/a.jpg" alt=""></p>'
            . '<script>var a = 1 < 2;</script><span>more</span></div>';
        $page = '<html><head><script src="/local.js"></script></head><body>'
            . str_repeat($chunk, 12000)
            . self::fixture('powermailcaptcha-recaptcha-v2.html')
            . '<div data-cf-block="content" data-service="googlemaps"><iframe src="https://www.google.com/maps/embed?pb=1"></iframe></div>'
            . str_repeat('<iframe src="https://www.youtube.com/embed/x"></iframe>', 20)
            . '<form action="/search"><input name="q"></form></body></html>';
        self::assertGreaterThan(1500000, strlen($page));
        $subject = $this->subject();

        $start = hrtime(true);
        $result = $subject->cfHook($page, self::ON, self::ROOT);
        $milliseconds = (hrtime(true) - $start) / 1e6;

        self::assertStringContainsString('data-service="googlerecaptcha" hidden><form', $result);
        // Generous for a slow CI machine: measured about 45 ms here (12000 inline scripts, the
        // worst case for the raw text scan), about 19 ms on 1.5 MB of a real TYPO3 page
        self::assertLessThan(500, $milliseconds);
    }
}
