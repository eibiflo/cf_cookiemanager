<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Frontend;

use CodingFreaks\CfCookiemanager\Service\Frontend\ProviderMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ProviderMatcherTest extends UnitTestCase
{
    private ProviderMatcher $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = new ProviderMatcher();
    }

    #[Test]
    public function splitTrimsAndDropsEmptyEntries(): void
    {
        self::assertSame(['youtube.com', 'youtube-nocookie.com'], $this->subject->split('youtube.com, youtube-nocookie.com,'));
        self::assertSame(['a.com', 'b.com'], $this->subject->split(' a.com ,, ,b.com '));
        self::assertSame([], $this->subject->split(''));
        self::assertSame([], $this->subject->split(' , ,'));
    }

    #[Test]
    public function aQueryConditionIsAHostEntryWithoutWarning(): void
    {
        $compiled = $this->subject->compile('www.googletagmanager.com/gtag/js?id=AW-');
        self::assertNotNull($compiled);
        self::assertTrue($compiled['isHost']);
        self::assertFalse($compiled['warn']);
        self::assertSame('/gtag/js', $compiled['path']);
        self::assertSame(['name' => 'id', 'prefix' => 'aw-'], $compiled['query']);
    }

    #[Test]
    public function aQueryConditionWithoutPathOrWithTwoConditionsStaysText(): void
    {
        self::assertFalse($this->subject->compile('www.googletagmanager.com?id=AW-')['isHost']);
        self::assertFalse($this->subject->compile('www.googletagmanager.com/gtag/js?id=AW-&l=x')['isHost']);
    }

    #[Test]
    public function anEmptyEntryMatchesNothing(): void
    {
        self::assertNull($this->subject->compile(''));
        self::assertNull($this->subject->compile('   '));
        self::assertFalse($this->subject->matches('https://example.org/', ''));
        self::assertFalse($this->subject->matches('https://example.org/', ' '));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function matchProvider(): array
    {
        return [
            'host itself' => ['https://x.com/acme/status/1', 'x.com', ProviderMatcher::MATCH_HOST],
            'subdomain' => ['https://platform.x.com/widgets.js', 'x.com', ProviderMatcher::MATCH_HOST],
            'not inside a label (panomax)' => ['https://www.panomax.com/embed/acme', 'x.com', ProviderMatcher::MATCH_NONE],
            'not inside a label (box)' => ['https://app.box.com/embed/s/abc', 'x.com', ProviderMatcher::MATCH_NONE],
            'not in the query of another host' => ['https://example.org/share?u=https://x.com/a', 'x.com', ProviderMatcher::MATCH_NONE],
            'leading dot, subdomain' => ['https://www.youtube.com/embed/abc', '.youtube.com', ProviderMatcher::MATCH_HOST],
            'leading dot, bare domain' => ['https://youtube.com/embed/abc', '.youtube.com', ProviderMatcher::MATCH_HOST],
            'protocol relative' => ['//www.youtube.com/embed/abc', '.youtube.com', ProviderMatcher::MATCH_HOST],
            'upper case' => ['HTTPS://WWW.YOUTUBE.COM/embed/abc', 'youtube.com', ProviderMatcher::MATCH_HOST],
            'scheme and trailing slash in the entry' => ['https://my.matterport.com/show/?m=1', 'https://matterport.com/', ProviderMatcher::MATCH_HOST],
            'port in the address' => ['https://www.youtube.com:443/embed/abc', 'youtube.com', ProviderMatcher::MATCH_HOST],
            'entities as written in the attribute' => ['https:&#x2F;&#x2F;www.youtube.com&#x2F;embed&#x2F;abc', '.youtube.com', ProviderMatcher::MATCH_HOST],
            'backslashes' => ['https:\\\\www.youtube.com\\embed\\abc', '.youtube.com', ProviderMatcher::MATCH_HOST],
            'one slash after the scheme' => ['https:/www.youtube.com/embed/abc', '.youtube.com', ProviderMatcher::MATCH_HOST],
            'relative address' => ['/typo3conf/ext/site/youtube.com.js', 'youtube.com', ProviderMatcher::MATCH_NONE],
            'query condition met' => ['https://www.googletagmanager.com/gtag/js?id=AW-123', 'www.googletagmanager.com/gtag/js?id=AW-', ProviderMatcher::MATCH_HOST],
            'query condition, lower case id' => ['https://www.googletagmanager.com/gtag/js?id=aw-123', 'www.googletagmanager.com/gtag/js?id=AW-', ProviderMatcher::MATCH_HOST],
            'query condition, second parameter' => ['https://www.googletagmanager.com/gtag/js?l=dl&amp;id=AW-123', 'www.googletagmanager.com/gtag/js?id=AW-', ProviderMatcher::MATCH_HOST],
            'query condition, other prefix' => ['https://www.googletagmanager.com/gtag/js?id=G-123', 'www.googletagmanager.com/gtag/js?id=AW-', ProviderMatcher::MATCH_NONE],
            'query condition, first value counts' => ['https://www.googletagmanager.com/gtag/js?id=G-1&id=AW-2', 'www.googletagmanager.com/gtag/js?id=AW-', ProviderMatcher::MATCH_NONE],
            'query condition, name must be whole' => ['https://www.googletagmanager.com/gtag/js?tid=AW-123', 'www.googletagmanager.com/gtag/js?id=AW-', ProviderMatcher::MATCH_NONE],
            'query condition, no query' => ['https://www.googletagmanager.com/gtag/js', 'www.googletagmanager.com/gtag/js?id=AW-', ProviderMatcher::MATCH_NONE],
            'query condition, other path' => ['https://www.googletagmanager.com/gtm.js?id=AW-123', 'www.googletagmanager.com/gtag/js?id=AW-', ProviderMatcher::MATCH_NONE],
            'address without scheme is relative' => ['www.youtube.com/embed/abc', 'youtube.com', ProviderMatcher::MATCH_NONE],
            'data address' => ['data:text/html,youtube.com', 'youtube.com', ProviderMatcher::MATCH_NONE],
            'path by segment' => ['https://www.google.com/maps/embed?pb=1', '.google.com/maps', ProviderMatcher::MATCH_HOST],
            'path exactly' => ['https://www.facebook.com/tr?id=1', 'www.facebook.com/tr', ProviderMatcher::MATCH_HOST],
            'path inside a segment is partial' => ['https://www.googleadservices.com/pagead/conversion_async.js', 'www.googleadservices.com/pagead/conversion', ProviderMatcher::MATCH_PARTIAL_PATH],
            'other path on the host' => ['https://www.google.com/recaptcha/api.js', '.google.com/maps', ProviderMatcher::MATCH_NONE],
            'path on another host' => ['https://www.google.de/maps/embed', '.google.com/maps', ProviderMatcher::MATCH_NONE],
            'npm version segment' => ['https://cdn.jsdelivr.net/npm/friendly-challenge@0.9.18/widget.module.min.js', 'cdn.jsdelivr.net/npm/friendly-challenge', ProviderMatcher::MATCH_HOST],
            'npm scope' => ['https://cdn.jsdelivr.net/npm/@friendlycaptcha/sdk@0.1.8/site.min.js', 'cdn.jsdelivr.net/npm/@friendlycaptcha', ProviderMatcher::MATCH_HOST],
            'wildcard segment' => ['https://connect.facebook.net/en_US/sdk.js', 'connect.facebook.net/*/sdk.js', ProviderMatcher::MATCH_HOST],
            'wildcard segment, other file' => ['https://connect.facebook.net/en_US/fbevents.js', 'connect.facebook.net/*/sdk.js', ProviderMatcher::MATCH_NONE],
            'run of labels inside the host' => ['https://maps.google.com/maps?q=Vienna', 'maps.google', ProviderMatcher::MATCH_PARTIAL_HOST],
            'run of labels needs whole labels' => ['https://www.google.com/', 'google.co', ProviderMatcher::MATCH_NONE],
            'text entry without dot' => ['https://www.youtube.com/embed/abc', 'youtube', ProviderMatcher::MATCH_TEXT],
            'text entry with a query' => ['https://example.org/embed?x=1', 'example.org/embed?x', ProviderMatcher::MATCH_TEXT],
            'text entry with a port' => ['https://maps.example.com:8080/a', 'maps.example.com:8080', ProviderMatcher::MATCH_TEXT],
            'text entry is case sensitive as before' => ['https://www.YouTube.com/embed/abc', 'youtube', ProviderMatcher::MATCH_NONE],
            'text entry matches a relative address as before' => ['/fileadmin/youtube/player.js', 'youtube', ProviderMatcher::MATCH_TEXT],
            'placeholder of the catalogue' => ['https://example.org/', '[server]', ProviderMatcher::MATCH_NONE],
        ];
    }

    #[Test]
    #[DataProvider('matchProvider')]
    public function matchesByHostAndPath(string $url, string $entry, int $expected): void
    {
        $compiled = $this->subject->compile($entry);

        self::assertNotNull($compiled);
        self::assertSame($expected, $this->subject->match($compiled, $this->subject->parseUrl($url)));
    }

    #[Test]
    public function onlyATextEntryThatIsNoPlaceholderIsFlagged(): void
    {
        self::assertTrue($this->subject->compile('youtube')['warn']);
        self::assertTrue($this->subject->compile('example.org/embed?x')['warn']);
        self::assertFalse($this->subject->compile('[server]')['warn']);
        self::assertFalse($this->subject->compile('[shopify-analytics]')['warn']);
        self::assertFalse($this->subject->compile('youtube.com')['warn']);
        self::assertFalse($this->subject->compile('.google.com/maps')['warn']);
    }

    #[Test]
    public function parseUrlKeepsHostAndPathOnlyForAbsoluteAddresses(): void
    {
        self::assertSame(['url' => '//www.youtube.com/embed/x', 'host' => 'www.youtube.com', 'path' => '/embed/x', 'query' => ''], $this->subject->parseUrl(' //www.youtube.com/embed/x '));
        self::assertSame(['url' => 'https://WWW.Example.org./A', 'host' => 'www.example.org', 'path' => '/a', 'query' => ''], $this->subject->parseUrl('https://WWW.Example.org./A'));
        self::assertSame(['url' => 'images/a.png', 'host' => '', 'path' => '', 'query' => ''], $this->subject->parseUrl('images/a.png'));
        self::assertSame(['url' => 'javascript:void(0)', 'host' => '', 'path' => '', 'query' => ''], $this->subject->parseUrl('javascript:void(0)'));
    }

    #[Test]
    public function aMoreSpecificEntryRanksHigher(): void
    {
        $rank = function (string $url, string $entry): array {
            $compiled = $this->subject->compile($entry);
            return $this->subject->rank($compiled, $this->subject->match($compiled, $this->subject->parseUrl($url)));
        };

        // More labels in the host
        self::assertGreaterThan(
            $rank('https://assets.adobedtm.com/launch.js', 'adobedtm.com'),
            $rank('https://assets.adobedtm.com/launch.js', 'assets.adobedtm.com')
        );
        // Same host, a path
        self::assertGreaterThan(
            $rank('https://cdn.jsdelivr.net/npm/friendly-challenge@1/w.js', 'cdn.jsdelivr.net'),
            $rank('https://cdn.jsdelivr.net/npm/friendly-challenge@1/w.js', 'cdn.jsdelivr.net/npm/friendly-challenge')
        );
        // A path inside a segment loses against the same host without a path
        self::assertGreaterThan(
            $rank('https://cdn.jsdelivr.net/npm/friendly-challenge-evil@1/w.js', 'cdn.jsdelivr.net/npm/friendly-challenge'),
            $rank('https://cdn.jsdelivr.net/npm/friendly-challenge-evil@1/w.js', 'cdn.jsdelivr.net')
        );
        // The host first: three labels inside a segment beat two labels by segment
        self::assertGreaterThan(
            $rank('https://www.googleadservices.com/pagead/conversion.js', '.googleadservices.com'),
            $rank('https://www.googleadservices.com/pagead/conversion.js', 'www.googleadservices.com/pagead/conversion')
        );
        // A full host beats a run of labels, which beats a text match
        self::assertGreaterThan(
            $rank('https://maps.google.com/maps', 'maps.google'),
            $rank('https://maps.google.com/maps', 'google.com')
        );
        self::assertGreaterThan(
            $rank('https://maps.google.com/maps?q=1', 'maps.google.com/maps?'),
            $rank('https://maps.google.com/maps?q=1', 'maps.google')
        );
        self::assertSame(0, $rank('https://maps.google.com/maps?q=1', 'maps.google.com/maps?')[1]);
    }
}
