<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Frontend;

use CodingFreaks\CfCookiemanager\Event\ClassifyFormEvent;
use CodingFreaks\CfCookiemanager\Service\Frontend\FormServiceDetector;
use CodingFreaks\CfCookiemanager\Utility\HtmlTagWalker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * The fixtures under Tests/Unit/Fixtures/Forms/ are the original markup of the captcha
 * integrations, each with its source and date in its header comment.
 */
final class FormServiceDetectorTest extends UnitTestCase
{
    private const FIXTURES = __DIR__ . '/../../Fixtures/Forms/';

    /** @var list<ClassifyFormEvent> */
    private array $events = [];

    /**
     * The services of the CodingFreaks catalogue for the address of a script.
     */
    private static function classify(string $url): string|false
    {
        return match (true) {
            str_contains($url, '.google.com/recaptcha/enterprise') => 'googlerecaptchaenterprise',
            str_contains($url, '.google.com/recaptcha'), str_contains($url, 'gstatic.com/recaptcha') => 'googlerecaptcha',
            str_contains($url, 'cdn.jsdelivr.net') => 'jsdelivr',
            default => false,
        };
    }

    /**
     * @param list<string> $known services the banner knows and the visitor can decline
     */
    private function detect(string $formHtml, array $known, ?\Closure $listener = null): ?string
    {
        $dispatcher = new class ($this->events, $listener) implements EventDispatcherInterface {
            public function __construct(private array &$events, private ?\Closure $listener) {}
            public function dispatch(object $event): object
            {
                $this->events[] = $event;
                $this->listener !== null && ($this->listener)($event);
                return $event;
            }
        };

        return (new FormServiceDetector($dispatcher))->detect(
            $formHtml,
            1,
            static fn(string $url): string|false => self::classify($url),
            static fn(string $service): bool => in_array($service, $known, true)
        );
    }

    /**
     * @return list<string>
     */
    private static function formsOf(string $fixture): array
    {
        $html = (string)file_get_contents(self::FIXTURES . $fixture);
        $forms = [];
        foreach (HtmlTagWalker::findElements($html, 'form', HtmlTagWalker::rawTextRanges($html)) as $form) {
            $forms[] = substr($html, $form['start'], (int)$form['end'] - $form['start']);
        }
        return $forms;
    }

    /**
     * @return array<string, array{string, list<string>, string|null, list<string>}>
     */
    public static function fixtures(): array
    {
        $catalogue = ['googlerecaptcha', 'googlerecaptchaenterprise', 'jsdelivr'];
        $all = array_merge($catalogue, ['hcaptcha', 'cloudflareturnstile', 'friendlycaptcha']);

        return [
            'evoweb EXT:form visible' => ['evoweb-recaptcha-form-visible.html', $catalogue, 'googlerecaptcha', ['g-recaptcha']],
            'evoweb EXT:form invisible on the submit button' => ['evoweb-recaptcha-form-invisible.html', $catalogue, 'googlerecaptcha', ['g-recaptcha']],
            'powermailcaptcha reCAPTCHA v2' => ['powermailcaptcha-recaptcha-v2.html', $catalogue, 'googlerecaptcha', ['g-recaptcha']],
            'powermailcaptcha reCAPTCHA v3' => ['powermailcaptcha-recaptcha-v3.html', $catalogue, 'googlerecaptcha', ['powermail-gRecaptcha', 'g-recaptcha-response']],
            'in2code powermailrecaptcha' => ['in2code-powermailrecaptcha.html', $catalogue, 'googlerecaptcha', ['g-recaptcha']],
            'reCAPTCHA unknown to the banner' => ['powermailcaptcha-recaptcha-v2.html', ['jsdelivr'], null, ['g-recaptcha']],
            'only Enterprise in the banner' => ['evoweb-recaptcha-form-visible.html', ['googlerecaptchaenterprise'], 'googlerecaptchaenterprise', ['g-recaptcha']],
            'hCaptcha, not in the catalogue yet' => ['powermailcaptcha-hcaptcha.html', $catalogue, null, ['h-captcha']],
            'hCaptcha once the banner knows it' => ['powermailcaptcha-hcaptcha.html', $all, 'hcaptcha', ['h-captcha']],
            'Turnstile once the banner knows it' => ['powermailcaptcha-turnstile.html', $all, 'cloudflareturnstile', ['cf-turnstile']],
            'Friendly Captcha: the jsdelivr script does not make it a jsdelivr form' => ['powermailcaptcha-friendlycaptcha.html', $catalogue, null, ['frc-captcha']],
            'Friendly Captcha once the banner knows it' => ['powermailcaptcha-friendlycaptcha.html', $all, 'friendlycaptcha', ['frc-captcha']],
        ];
    }

    /**
     * @param list<string> $known
     * @param list<string> $markers
     */
    #[Test]
    #[DataProvider('fixtures')]
    public function detectsTheCaptchaOfTheOriginalMarkup(string $fixture, array $known, ?string $expected, array $markers): void
    {
        $forms = self::formsOf($fixture);
        self::assertCount(1, $forms);

        self::assertSame($expected, $this->detect($forms[0], $known));
        self::assertSame($markers, $this->events[0]->getMarkers());
    }

    #[Test]
    public function formsWithoutCaptchaStayAsTheyAre(): void
    {
        $forms = self::formsOf('plain-forms-without-captcha.html');
        self::assertCount(3, $forms);

        foreach ($forms as $form) {
            self::assertNull($this->detect($form, ['googlerecaptcha', 'jsdelivr']));
        }
        self::assertCount(3, $this->events, 'every form is offered to ClassifyFormEvent');
        self::assertSame([], $this->events[2]->getMarkers(), 'the class g-recaptcha without data-sitekey is no marker');
    }

    #[Test]
    public function aListenerCanNameOrClearTheService(): void
    {
        $plain = self::formsOf('plain-forms-without-captcha.html')[0];
        $captcha = self::formsOf('evoweb-recaptcha-form-visible.html')[0];

        self::assertSame('typeform', $this->detect($plain, ['typeform'], static fn(ClassifyFormEvent $e) => $e->setServiceIdentifier('typeform')));
        self::assertNull($this->detect($captcha, ['googlerecaptcha'], static fn(ClassifyFormEvent $e) => $e->setServiceIdentifier(null)));
        self::assertNull(
            $this->detect($plain, ['googlerecaptcha'], static fn(ClassifyFormEvent $e) => $e->setServiceIdentifier('notinthebanner')),
            'a service the banner does not know holds nothing back'
        );
    }

    #[Test]
    public function theScriptOfEnterpriseDecidesBetweenBothReCaptchaServices(): void
    {
        $form = '<form><script src="https://www.google.com/recaptcha/enterprise.js"></script><div class="g-recaptcha" data-sitekey="k"></div></form>';

        self::assertSame('googlerecaptchaenterprise', $this->detect($form, ['googlerecaptcha', 'googlerecaptchaenterprise']));
    }
}
