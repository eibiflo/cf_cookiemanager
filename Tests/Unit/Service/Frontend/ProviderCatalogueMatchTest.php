<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Frontend;

use CodingFreaks\CfCookiemanager\Service\Frontend\ProviderMatcher;
use CodingFreaks\CfCookiemanager\Service\Frontend\ServiceClassifier;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * The provider entries of the CodingFreaks catalogue (Fixtures/ProviderCatalogue/services.json,
 * copied from the platform) against real embed addresses and against hosts that only look alike.
 *
 * Every service of the catalogue is in the banner at once, so the ranking between overlapping
 * entries (jsDelivr and Friendly Captcha, Tag Manager and Analytics) is part of the test, in the
 * order of the file and reversed.
 */
#[AllowMockObjectsWithoutExpectations]
final class ProviderCatalogueMatchTest extends UnitTestCase
{
    private const PLACEHOLDERS = ['[cookiemanager]', '[server]', '[shopify-analytics]', '[shopify-marketing]', '[shopify-preferences]'];

    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        parent::tearDown();
    }

    /**
     * @return list<array{identifier: string, name: string, provider: string}>
     */
    private static function catalogue(): array
    {
        $file = __DIR__ . '/../../Fixtures/ProviderCatalogue/services.json';

        return json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['services'];
    }

    /**
     * A classifier whose banner holds every service of the catalogue.
     */
    private function classifierWithTheCatalogue(bool $reversed): ServiceClassifier
    {
        $rows = array_map(
            static fn(array $service): array => ['identifier' => $service['identifier'], 'provider' => $service['provider']],
            self::catalogue()
        );
        $rows = $reversed ? array_reverse($rows) : $rows;

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('innerJoin')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('expr')->willReturn($this->createMock(ExpressionBuilder::class));
        $queryBuilder->method('createNamedParameter')->willReturn(':p');
        $result = $this->createMock(Result::class);
        $result->method('fetchAllAssociative')->willReturn($rows);
        $queryBuilder->method('executeQuery')->willReturn($result);

        $pool = $this->createMock(ConnectionPool::class);
        $pool->method('getQueryBuilderForTable')->willReturn($queryBuilder);
        GeneralUtility::addInstance(ConnectionPool::class, $pool);

        return new ServiceClassifier();
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function embedAddressProvider(): array
    {
        return [
            ['https://api.adinplay.com/libs/aiptag/pub/JTE/tag.min.js', 'adinplay'],
            ['https://imagesrv.adition.com/js/adition.js', 'adition'],
            ['https://ad13.adfarm1.adition.com/s?prf=1', 'adition'],
            ['https://assets.adobedtm.com/a1b2c3/launch-EN0123.min.js', 'adobetags'],
            ['https://analytics.ahrefs.com/analytics.js', 'ahrefs'],
            ['https://anchor.fm/acme/embed/episodes/Episode-1-e1abc', 'anchorfm'],
            ['https://calendly.com/acme/30min?embed_type=Inline', 'calendly'],
            ['https://assets.calendly.com/assets/external/widget.js', 'calendly'],
            ['https://www.clarity.ms/tag/abcdef123', 'clarity'],
            ['https://c.bing.com/c.gif?uid=1', 'clarity'],
            ['https://moderate.cleantalk.org/ct-bot-detector-wrapper.js', 'cleantalk'],
            ['https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.1/jquery.min.js', 'cloudflarecdn'],
            ['https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', 'cloudflareturnstile'],
            ['https://www.dailymotion.com/embed/video/x8abcd', 'dailymotion'],
            ['https://geo.dailymotion.com/player.html?video=x8abcd', 'dailymotion'],
            ['https://acme.disqus.com/embed.js', 'disqus'],
            ['https://c.disquscdn.com/next/embed/common.bundle.js', 'disqus'],
            ['https://securepubads.g.doubleclick.net/tag/js/gpt.js', 'doubleclick'],
            ['https://imasdk.googleapis.com/js/sdkloader/ima3.js', 'doubleclick'],
            ['https://www.facebook.com/plugins/page.php?href=https%3A%2F%2Fwww.facebook.com%2Facme', 'facebook'],
            ['https://connect.facebook.net/en_US/fbevents.js', 'facebookpixel'],
            ['https://www.facebook.com/tr?id=123&ev=PageView&noscript=1', 'facebookpixel'],
            ['https://acme.global.ssl.fastly.net/app.js', 'fastly'],
            ['https://cdn.jsdelivr.net/npm/friendly-challenge@0.9.18/widget.module.min.js', 'friendlycaptcha'],
            ['https://cdn.jsdelivr.net/npm/@friendlycaptcha/sdk@0.1.8/site.min.js', 'friendlycaptcha'],
            ['https://eu-api.friendlycaptcha.eu/api/v1/puzzle', 'friendlycaptcha'],
            ['https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js', 'jsdelivr'],
            ['https://www.googleadservices.com/pagead/conversion_async.js', 'googleads'],
            ['https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-1', 'googleadsense'],
            ['https://www.googletagmanager.com/gtag/js?id=G-ABC123', 'googleanalytics'],
            ['https://www.googletagmanager.com/gtag/js?id=GT-ABC123', 'googleanalytics'],
            ['https://www.googletagmanager.com/gtag/js?id=AW-18358555093', 'googleads'],
            ['https://www.googletagmanager.com/gtag/js?l=dataLayer&id=AW-18358555093', 'googleads'],
            ['https://www.googletagmanager.com/gtag/js?id=DC-1234567', 'doubleclick'],
            ['https://www.googletagmanager.com/gtm.js?id=GTM-ABC', 'googletagmanager'],
            ['https://www.googletagmanager.com/ns.html?id=GTM-ABC', 'googletagmanager'],
            ['https://www.google-analytics.com/analytics.js', 'googleanalytics'],
            ['https://fonts.googleapis.com/css2?family=Roboto', 'googlefonts'],
            ['https://fonts.gstatic.com/s/roboto/v30/x.woff2', 'googlefonts'],
            ['https://docs.google.com/forms/d/e/1FAIpQL/viewform?embedded=true', 'googleforms'],
            ['https://www.google.com/maps/embed?pb=!1m18', 'googlemaps'],
            ['https://maps.google.com/maps?q=Vienna&output=embed', 'googlemaps'],
            ['https://maps.googleapis.com/maps/api/js?key=X', 'googlemaps'],
            ['https://www.google.com/recaptcha/api.js', 'googlerecaptcha'],
            ['https://www.google.com/recaptcha/enterprise.js?render=x', 'googlerecaptchaenterprise'],
            ['https://www.gstatic.com/recaptcha/releases/abc/recaptcha__de.js', 'googlerecaptcha'],
            ['https://secure.gravatar.com/avatar/abc?s=96', 'gravatar'],
            ['https://js.hcaptcha.com/1/api.js', 'hcaptcha'],
            ['https://static.hotjar.com/c/hotjar-123.js?sv=6', 'hotjar'],
            ['https://e.issuu.com/embed.html?d=acme', 'issuu'],
            ['https://code.jquery.com/jquery-3.7.1.min.js', 'jquerycdn'],
            ['https://cdn.lightwidget.com/widgets/lightwidget.js', 'lightwidget'],
            ['https://platform.linkedin.com/in.js', 'linkedin'],
            ['https://snap.licdn.com/li.lms-analytics/insight.min.js', 'linkedin'],
            ['https://b-code.liadm.com/lc2.js', 'liveintent'],
            ['https://my.matterport.com/show/?m=abc', 'matterport'],
            ['https://bat.bing.com/bat.js', 'microsoftadvertising'],
            ['https://www.panomax.com/embed/acme', 'panomax'],
            ['https://acme.panomax.com/', 'panomax'],
            ['https://assets.pinterest.com/js/pinit.js', 'pinterest'],
            ['https://i.pinimg.com/originals/a.jpg', 'pinterest'],
            ['https://s.pinimg.com/ct/core.js', 'pinteresttag'],
            ['https://ads.qualitymedianetwork.de/delivery/x.js', 'qualitymedianetwork'],
            ['https://secure.quantserve.com/quant.js', 'quantserve'],
            ['https://www.scribd.com/embeds/123/content', 'scribd'],
            ['https://cdn.shopify.com/s/files/x.js', 'shopify'],
            ['https://acme.myshopify.com/products/x', 'shopify'],
            ['https://sketchfab.com/models/abc/embed', 'sketchfab'],
            ['https://www.slideshare.net/slideshow/embed_code/key/abc', 'slideshare'],
            ['https://w.soundcloud.com/player/?url=https%3A//api.soundcloud.com/tracks/1', 'soundcloud'],
            ['https://open.spotify.com/embed/track/abc', 'spotify'],
            ['https://www.tripadvisor.de/WidgetEmbed-x', 'tripadvisor'],
            ['https://www.jscache.com/wejs?wtype=x', 'tripadvisor'],
            ['https://player.twitch.tv/?channel=acme&parent=example.org', 'twitch'],
            ['https://platform.twitter.com/widgets.js', 'twitter'],
            ['https://x.com/acme/status/1', 'twitter'],
            ['https://pbs.twimg.com/media/a.jpg', 'twitter'],
            ['https://form.typeform.com/to/abc', 'typeform'],
            ['https://embed.typeform.com/next/embed.js', 'typeform'],
            ['https://hb.vntsm.io/x.js', 'venatusmedia'],
            ['https://player.vimeo.com/video/123', 'vimeo'],
            ['https://i.vimeocdn.com/video/1.jpg', 'vimeo'],
            ['https://walls.io/acme', 'wallsio'],
            ['https://cdn.by.wonderpush.com/sdk/1.1/wonderpush-loader.min.js', 'wonderpush'],
            ['https://mc.yandex.ru/metrika/tag.js', 'yandex'],
            ['https://www.youtube.com/embed/abc', 'youtube'],
            ['https://www.youtube-nocookie.com/embed/abc', 'youtube'],
            ['//www.youtube.com/embed/abc', 'youtube'],
            ['https://youtube.com/embed/abc', 'youtube'],
            ['https://i.ytimg.com/vi/abc/hqdefault.jpg', 'youtube'],
            ['https://yt3.ggpht.com/abc', 'youtube'],
            ['https://www.google.com/js/th/abc.js', 'youtube'],
            ['https://www.gstatic.com/youtube/img/x.png', 'youtube'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string|false}>
     */
    public static function nearMissProvider(): array
    {
        return [
            'box.com is not x.com' => ['https://app.box.com/embed/s/abc', false],
            'dropbox.com is not x.com' => ['https://www.dropbox.com/s/abc', false],
            'wix.com is not x.com' => ['https://www.wix.com/x', false],
            'yandex.com is not x.com' => ['https://yandex.com/x', 'yandex'],
            'abc.bing.com is not c.bing.com' => ['https://abc.bing.com/x', false],
            'free.issuu.com is not e.issuu.com' => ['https://free.issuu.com/x', false],
            'fakeshopify.com is not shopify.com' => ['https://cdn.fakeshopify.com/x.js', false],
            'recaptcha.net is not in the catalogue' => ['https://www.recaptcha.net/recaptcha/api.js', false],
            'a vendor host in the query' => ['https://example.org/share?u=https://www.youtube.com/embed/abc', false],
            'own relative script' => ['/typo3conf/ext/site/Resources/Public/youtube.com.js', false],
            'no scheme is relative' => ['www.youtube.com/embed/abc', false],
            'another npm package on jsDelivr' => ['https://cdn.jsdelivr.net/npm/friendly-challenge-evil@1.0.0/x.js', 'jsdelivr'],
            'another Facebook path' => ['https://www.facebook.com/translate', 'facebookpixel'],
        ];
    }

    #[Test]
    #[DataProvider('embedAddressProvider')]
    public function aRealEmbedAddressGoesToItsService(string $url, string $expected): void
    {
        self::assertSame($expected, $this->classifierWithTheCatalogue(false)->classifyByProvider($url, 1));
        self::assertSame($expected, $this->classifierWithTheCatalogue(true)->classifyByProvider($url, 1), 'reversed database order');
    }

    #[Test]
    #[DataProvider('nearMissProvider')]
    public function aHostThatOnlyLooksAlikeDoesNotGoToTheService(string $url, string|false $expected): void
    {
        self::assertSame($expected, $this->classifierWithTheCatalogue(false)->classifyByProvider($url, 1));
        self::assertSame($expected, $this->classifierWithTheCatalogue(true)->classifyByProvider($url, 1), 'reversed database order');
    }

    #[Test]
    public function everyCatalogueEntryIsAHostOrAPlaceholder(): void
    {
        $matcher = new ProviderMatcher();
        $services = self::catalogue();
        self::assertGreaterThanOrEqual(68, count($services));

        foreach ($services as $service) {
            $entries = $matcher->split($service['provider']);
            self::assertNotSame([], $entries, $service['identifier'] . ' has no entry');
            foreach ($entries as $entry) {
                $compiled = $matcher->compile($entry);
                self::assertNotNull($compiled);
                self::assertFalse($compiled['warn'], $service['identifier'] . ': "' . $entry . '" would be logged as no host');
                if (!$compiled['isHost']) {
                    self::assertContains($entry, self::PLACEHOLDERS, $service['identifier']);
                }
            }
        }
    }

    #[Test]
    public function everyCatalogueHostEntryMatchesItsHostAndNoLookAlike(): void
    {
        $matcher = new ProviderMatcher();

        foreach (self::catalogue() as $service) {
            foreach ($matcher->split($service['provider']) as $entry) {
                $compiled = $matcher->compile($entry);
                if ($compiled === null || !$compiled['isHost']) {
                    continue;
                }
                $address = $compiled['host'] . $compiled['path'];
                $label = $service['identifier'] . ': "' . $entry . '" against ';

                $query = $compiled['query'] === null ? '' : '?' . $compiled['query']['name'] . '=' . strtoupper($compiled['query']['prefix']) . '123';

                foreach (['https://' . $address . '/x.js', 'https://www.' . $address . '/x.js', '//' . $address . '/x', 'HTTPS://' . strtoupper($compiled['host']) . $compiled['path'] . '/x'] as $url) {
                    $url .= $query;
                    self::assertSame(ProviderMatcher::MATCH_HOST, $matcher->match($compiled, $matcher->parseUrl($url)), $label . $url);
                }
                foreach (['https://x' . $address . '/x.js', 'https://not-' . $address . '/x.js', 'https://example.org/?u=https://' . $address . '/x.js', '/' . $address . '/x.js'] as $url) {
                    self::assertSame(ProviderMatcher::MATCH_NONE, $matcher->match($compiled, $matcher->parseUrl($url)), $label . $url);
                }
            }
        }
    }
}
