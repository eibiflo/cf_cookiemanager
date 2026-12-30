<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Frontend;

use CodingFreaks\CfCookiemanager\Domain\Model\CookieCartegories;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieService;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieCartegoriesRepository;
use CodingFreaks\CfCookiemanager\Service\Frontend\ConsentModeService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Extbase\Persistence\ObjectStorage;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ConsentModeServiceTest extends UnitTestCase
{
    private const ANALYTICS = ['google' => ['analytics_storage'], 'clarity' => ['analytics_Storage'], 'uet' => []];

    private const ADVERTISING = ['google' => ['ad_storage', 'ad_user_data', 'ad_personalization'], 'clarity' => ['ad_Storage'], 'uet' => ['ad_storage']];

    /**
     * @param list<CookieCartegories> $categories
     */
    private function subjectWithCategories(array $categories): ConsentModeService
    {
        $repository = $this->createStub(CookieCartegoriesRepository::class);
        $repository->method('getAllCategories')->willReturn($categories);

        return new ConsentModeService($repository);
    }

    private function service(string $identifier, int $readonly = 0): CookieService
    {
        $service = new CookieService();
        $service->setIdentifier($identifier);
        $service->setIsReadonly($readonly);

        return $service;
    }

    private function category(string $identifier, CookieService ...$services): CookieCartegories
    {
        $storage = new ObjectStorage();
        foreach ($services as $service) {
            $storage->attach($service);
        }

        $category = new CookieCartegories();
        $category->setIdentifier($identifier);
        $category->setCookieServices($storage);

        return $category;
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function signalGroupCases(): array
    {
        return [
            'Google Analytics' => ['googleanalytics', 'externalmedia', 'analytics'],
            'Microsoft Clarity' => ['clarity', 'advertising', 'analytics'],
            'Google Ads' => ['googleads', 'analytics', 'advertising'],
            'Google Marketing Platform' => ['doubleclick', 'analytics', 'advertising'],
            'AdSense' => ['googleadsense', 'analytics', 'advertising'],
            'Microsoft UET' => ['microsoftadvertising', 'analytics', 'advertising'],
            'Tag Manager in analytics' => ['googletagmanager', 'analytics', 'analytics'],
            'Tag Manager in advertising' => ['googletagmanager', 'advertising', 'advertising'],
            'Tag Manager in another category' => ['googletagmanager', 'externalmedia', null],
            'Matomo in analytics' => ['matomo', 'analytics', null],
            'self-made service in advertising' => ['my-own-pixel', 'advertising', null],
        ];
    }

    #[Test]
    #[DataProvider('signalGroupCases')]
    public function signalGroupGoesByServiceIdentifierAndOnlyTagManagerByCategory(string $service, string $category, ?string $expected): void
    {
        self::assertSame($expected, $this->subjectWithCategories([])->signalGroupFor($service, $category));
    }

    #[Test]
    public function signalMapHoldsOnlyServicesThatGrantASignal(): void
    {
        $subject = $this->subjectWithCategories([
            $this->category('analytics', $this->service('googleanalytics'), $this->service('matomo'), $this->service('googletagmanager')),
            $this->category('advertising', $this->service('googleads'), $this->service('facebookpixel'), $this->service('my-own-pixel')),
            $this->category('externalmedia', $this->service('youtube')),
        ]);

        self::assertSame(
            [
                'googleanalytics' => self::ANALYTICS,
                'googletagmanager' => self::ANALYTICS,
                'googleads' => self::ADVERTISING,
            ],
            $subject->buildSignalMap([1], 0)
        );
    }

    #[Test]
    public function tagManagerInTwoCategoriesGetsTheKeysOfBoth(): void
    {
        $tagManager = $this->service('googletagmanager');
        $subject = $this->subjectWithCategories([
            $this->category('analytics', $tagManager),
            $this->category('advertising', $tagManager),
        ]);

        self::assertSame(
            ['googletagmanager' => [
                'google' => ['analytics_storage', 'ad_storage', 'ad_user_data', 'ad_personalization'],
                'clarity' => ['analytics_Storage', 'ad_Storage'],
                'uet' => ['ad_storage'],
            ]],
            $subject->buildSignalMap([1], 0)
        );
    }

    /**
     * The visitor cannot refuse a service in a required category or a read-only service. A
     * signal for it would be granted without a choice.
     */
    #[Test]
    public function servicesTheVisitorCannotRefuseGrantNoSignal(): void
    {
        $required = $this->category('required', $this->service('googleanalytics'));
        $required->setIsRequired(1);
        $subject = $this->subjectWithCategories([
            $required,
            $this->category('advertising', $this->service('googleads', 1)),
        ]);

        self::assertSame([], $subject->buildSignalMap([1], 0));
    }

    #[Test]
    public function switchedOffThereIsNoDefaultAndNoUpdate(): void
    {
        $subject = $this->subjectWithCategories([$this->category('analytics', $this->service('googleanalytics'))]);

        self::assertSame('', $subject->buildDefaultScript([1], 0, []));
        self::assertSame('', $subject->buildDefaultScript([1], 0, ['consent_mode_enabled' => false]));
        self::assertSame('', $subject->buildDefaultScript([1], 0, ['consent_mode_enabled' => '0']));
        self::assertSame('', $subject->buildUpdateFunction([1], 0, ['consent_mode_enabled' => '0']));
    }

    #[Test]
    public function defaultCarriesCookieNameRevisionWaitAndSignalMap(): void
    {
        $subject = $this->subjectWithCategories([$this->category('analytics', $this->service('googleanalytics'))]);

        $script = $subject->buildDefaultScript([1], 0, [
            'consent_mode_enabled' => true,
            'cookie_name' => 'my_consent',
            'revision_version' => '4',
        ]);

        self::assertStringContainsString(
            '})({"cookieName":"my_consent","revision":4,"waitForUpdate":500,"signalMap":{"googleanalytics":{"google":["analytics_storage"],"clarity":["analytics_Storage"],"uet":[]}}});',
            $script
        );
        self::assertStringContainsString("window.gtag('consent', 'default', google);", $script);
        self::assertStringContainsString("window.uetq.push('consent', 'default'", $script);
        self::assertStringContainsString("window.clarity('consentv2'", $script);
        self::assertStringNotContainsString('{{CONSENT_MODE_CONFIG}}', $script);
    }

    #[Test]
    public function defaultFallsBackToTheBannerDefaultsAndAnEmptyMapIsAnObject(): void
    {
        $subject = $this->subjectWithCategories([$this->category('analytics', $this->service('matomo'))]);

        $script = $subject->buildDefaultScript([1], 0, ['consent_mode_enabled' => '1']);

        self::assertStringContainsString('({"cookieName":"cf_cookie","revision":1,"waitForUpdate":500,"signalMap":{}})', $script);
    }

    #[Test]
    public function updateSendsAllFourGoogleKeysUetAndClarity(): void
    {
        $subject = $this->subjectWithCategories([$this->category('advertising', $this->service('microsoftadvertising'))]);

        $function = $subject->buildUpdateFunction([1], 0, ['consent_mode_enabled' => true]);

        self::assertStringStartsWith('(function (signalMap) {', $function);
        self::assertStringEndsWith('})({"microsoftadvertising":{"google":["ad_storage","ad_user_data","ad_personalization"],"clarity":["ad_Storage"],"uet":["ad_storage"]}})', $function);
        self::assertStringContainsString("['ad_storage', 'ad_user_data', 'ad_personalization', 'analytics_storage']", $function);
        self::assertStringContainsString("window.gtag('consent', 'update'", $function);
        self::assertStringContainsString("window.uetq.push('consent', 'update'", $function);
        self::assertStringContainsString("window.clarity('consentv2', clarity)", $function);
        self::assertStringContainsString('cc.allowedCategory(service)', $function);
    }
}
