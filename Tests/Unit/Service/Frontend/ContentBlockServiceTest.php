<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Frontend;

use CodingFreaks\CfCookiemanager\Service\Frontend\ContentBlockService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ContentBlockServiceTest extends UnitTestCase
{
    private ContentBlockService $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = new ContentBlockService();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function inertCases(): array
    {
        return [
            'iframe src to data-cf-src' => [
                '<iframe src="https://www.google.com/recaptcha/api2/anchor" title="t"></iframe>',
                '<iframe title="t" data-cf-src="https://www.google.com/recaptcha/api2/anchor"></iframe>',
            ],
            'image src and srcset, data: image stays' => [
                '<img src="https://x.test/a.png" srcset="https://x.test/a2.png 2x" alt="a"><img src="data:image/png;base64,AA">',
                '<img alt="a" data-cf-src="https://x.test/a.png" data-cf-srcset="https://x.test/a2.png 2x"><img src="data:image/png;base64,AA">',
            ],
            'picture source keeps src, moves srcset' => [
                '<picture><source srcset="https://x.test/a.webp" type="image/webp"></picture>',
                '<picture><source type="image/webp" data-cf-srcset="https://x.test/a.webp"></picture>',
            ],
            'stylesheet and preload link, canonical stays' => [
                '<link rel="stylesheet" href="https://x.test/a.css"><link rel="preload" as="image" imagesrcset="https://x.test/i.png 1x"><link rel="canonical" href="https://x.test/">',
                '<link rel="stylesheet" data-cf-href="https://x.test/a.css"><link rel="preload" as="image" data-cf-imagesrcset="https://x.test/i.png 1x"><link rel="canonical" href="https://x.test/">',
            ],
            'external and inline script, the type goes to data-type' => [
                '<script src="https://www.google.com/recaptcha/api.js" async></script><script>grecaptcha.ready(f);</script><script type="module" src="https://x.test/m.js"></script>',
                '<script src="https://www.google.com/recaptcha/api.js" async type="text/plain" data-service="googlerecaptcha"></script><script type="text/plain" data-service="googlerecaptcha">grecaptcha.ready(f);</script><script type="text/plain" src="https://x.test/m.js" data-service="googlerecaptcha" data-type="module"></script>',
            ],
            'data scripts stay, a data-service of the script stays' => [
                '<script type="application/ld+json">{}</script><script type="importmap">{}</script><script type="text/x-template"><p></p></script><script data-service="own" src="https://x.test/a.js"></script>',
                '<script type="application/ld+json">{}</script><script type="importmap">{}</script><script type="text/x-template"><p></p></script><script data-service="own" src="https://x.test/a.js" type="text/plain"></script>',
            ],
            'a script text with markup is not walked' => [
                '<script>var s = "<iframe src=\'https://evil.test\'></iframe>";</script>',
                '<script type="text/plain" data-service="googlerecaptcha">var s = "<iframe src=\'https://evil.test\'></iframe>";</script>',
            ],
        ];
    }

    #[Test]
    #[DataProvider('inertCases')]
    public function makeInertHoldsBackEveryAddress(string $html, string $expected): void
    {
        $result = $this->subject->makeInert($html, 'googlerecaptcha');

        self::assertSame($expected, $result);
        self::assertSame($result, $this->subject->makeInert($result, 'googlerecaptcha'), 'idempotent');
    }

    #[Test]
    public function makeInertGivesAnElementOfAnotherServiceThatService(): void
    {
        $other = static fn(string $url): ?string => str_contains($url, 'youtube') ? 'youtube' : null;

        $result = $this->subject->makeInert('<iframe src="https://www.youtube.com/embed/x"></iframe><img src="https://x.test/a.png">', 'googlemaps', $other);

        self::assertSame('<iframe data-cf-src="https://www.youtube.com/embed/x" data-service="youtube"></iframe><img data-cf-src="https://x.test/a.png">', $result);
    }

    #[Test]
    public function makeInertKeepsTheServiceOfANestedBlock(): void
    {
        $html = '<p><script src="https://a.test/a.js"></script><div data-cf-block="content" data-service="inner"><script src="https://b.test/b.js"></script></div><iframe data-cf-block="iframe" data-service="vimeo" src="https://player.vimeo.com/video/1"></iframe></p>';

        $result = $this->subject->makeInert($html, 'outer');

        self::assertStringContainsString('<script src="https://a.test/a.js" type="text/plain" data-service="outer">', $result);
        self::assertStringContainsString('<div data-cf-block="content" data-service="inner" hidden><script src="https://b.test/b.js" type="text/plain" data-service="inner">', $result);
        self::assertStringContainsString('<iframe data-cf-block="iframe" data-service="vimeo" hidden data-cf-src="https://player.vimeo.com/video/1">', $result);
        self::assertSame($result, $this->subject->makeInert($result, 'outer'));
    }

    #[Test]
    public function wrapHidesTheMarkupAsAContentBlock(): void
    {
        self::assertSame(
            '<div data-cf-block="content" data-service="google&quot;recaptcha" hidden><form><img data-cf-src="https://x.test/a.png"></form></div>',
            $this->subject->wrap('<form><img src="https://x.test/a.png"></form>', 'google"recaptcha')
        );
    }

    #[Test]
    public function blockElementHandlesTheThreeTypes(): void
    {
        self::assertSame(
            '<div data-cf-block="content" data-service="x" class="c" hidden><iframe data-cf-src="https://x.test/f"></iframe></div>',
            $this->subject->blockElement('<div data-cf-block="content" data-service="x" class="c"><iframe src="https://x.test/f"></iframe></div>', 'x')
        );
        self::assertSame(
            '<iframe data-cf-block="iframe" data-service="youtube" hidden data-cf-src="https://www.youtube.com/embed/x" title="v"></iframe>',
            $this->subject->blockElement('<iframe data-cf-block="iframe" data-service="youtube" src="https://www.youtube.com/embed/x" title="v"></iframe>', 'youtube')
        );
        self::assertSame(
            '<img data-cf-block="image" data-service="gravatar" src="' . ContentBlockService::PIXEL . '" width="96" data-cf-src="https://www.gravatar.com/avatar/x" data-cf-srcset="https://www.gravatar.com/avatar/x?s=192 2x">',
            $this->subject->blockElement('<img data-cf-block="image" data-service="gravatar" src="https://www.gravatar.com/avatar/x" srcset="https://www.gravatar.com/avatar/x?s=192 2x" width="96">', 'gravatar')
        );
    }

    #[Test]
    public function blockElementIsIdempotent(): void
    {
        foreach ([
            '<div data-cf-block="content" data-service="x"><script>a()</script><img src="https://x.test/a.png"></div>',
            '<iframe data-cf-block="iframe" data-service="y" src="https://y.test/"></iframe>',
            '<img data-cf-block="image" data-service="z" src="https://z.test/a.png">',
        ] as $element) {
            $once = $this->subject->blockElement($element, 'x');
            self::assertSame($once, $this->subject->blockElement($once, 'x'), $element);
        }
    }

    #[Test]
    public function releaseElementRemovesTheBlockAndBringsTheAddressBack(): void
    {
        self::assertSame(
            '<div data-service="x" class="c"><p>live</p></div>',
            $this->subject->releaseElement('<div data-cf-block="content" data-service="x" hidden class="c"><p>live</p></div>')
        );
        self::assertSame(
            '<iframe data-service="y" src="https://y.test/"></iframe>',
            $this->subject->releaseElement('<iframe data-cf-block="iframe" data-service="y" hidden data-cf-src="https://y.test/"></iframe>')
        );
        self::assertSame(
            '<img data-service="z" src="https://z.test/a.png">',
            $this->subject->releaseElement('<img data-cf-block="image" data-service="z" src="' . ContentBlockService::PIXEL . '" data-cf-src="https://z.test/a.png">')
        );
    }

    #[Test]
    public function aBlockedClassKeepsTheContentVisibleAndEverythingInsideInert(): void
    {
        $element = '<div data-cf-block="content" data-service="x" data-cf-blocked-class="pending soon" class="box"><iframe src="https://x.test/f"></iframe><script src="https://x.test/a.js"></script></div>';

        $once = $this->subject->blockElement($element, 'x');

        self::assertSame(
            '<div data-cf-block="content" data-service="x" data-cf-blocked-class="pending soon" class="box pending soon"><iframe data-cf-src="https://x.test/f"></iframe><script src="https://x.test/a.js" type="text/plain" data-service="x"></script></div>',
            $once
        );
        self::assertSame($once, $this->subject->blockElement($once, 'x'), 'idempotent');
        self::assertSame(
            '<div data-service="x" class="box"><iframe data-cf-src="https://x.test/f"></iframe><script src="https://x.test/a.js" type="text/plain" data-service="x"></script></div>',
            $this->subject->releaseElement($once),
            'a required service takes the blocked classes away'
        );
    }

    #[Test]
    public function wrapTakesABlockedClassAndIgnoresInvalidNames(): void
    {
        self::assertSame(
            '<div data-cf-block="content" data-service="x" data-cf-blocked-class="cf-consent-pending" class="cf-consent-pending"><form></form></div>',
            $this->subject->wrap('<form></form>', 'x', null, ' cf-consent-pending "><script> ')
        );
        self::assertSame(
            '<div data-cf-block="content" data-service="x" hidden><form></form></div>',
            $this->subject->wrap('<form></form>', 'x', null, '"><b>')
        );
    }
}
