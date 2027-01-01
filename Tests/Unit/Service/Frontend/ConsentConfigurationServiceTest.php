<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Frontend;

use CodingFreaks\CfCookiemanager\Domain\Model\Cookie;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieCartegories;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieService;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieCartegoriesRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieFrontendRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieServiceRepository;
use CodingFreaks\CfCookiemanager\Service\Frontend\ConsentConfigurationService;
use CodingFreaks\CfCookiemanager\Service\VariableReplacerService;
use CodingFreaks\CfCookiemanager\Tests\Unit\Fixtures\Localization\EchoLanguageServiceFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Localization\Locale;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Persistence\ObjectStorage;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

#[AllowMockObjectsWithoutExpectations]
final class ConsentConfigurationServiceTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    /** Every text is its own key */
    private function useKeysAsTexts(): void
    {
        $languageService = $this->createMock(LanguageService::class);
        // See CookieLifetimeUtilityTest for the differences between TYPO3 13 and 14
        if (method_exists(LanguageService::class, 'translate')) {
            $languageService->method('translate')->willReturnArgument(0);
        }
        $languageService->method('sL')->willReturnCallback(static fn(string $key): string => substr($key, (int)strrpos($key, ':') + 1));
        $languageService->method('getLocale')->willReturn(new Locale());
        GeneralUtility::setSingletonInstance(LanguageServiceFactory::class, EchoLanguageServiceFactory::create($languageService));
        $runtimeCache = $this->createMock(FrontendInterface::class);
        $runtimeCache->method('get')->willReturn($languageService);
        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->method('getCache')->willReturn($runtimeCache);
        GeneralUtility::setSingletonInstance(CacheManager::class, $cacheManager);
    }

    private function subject(CookieService ...$services): ConsentConfigurationService
    {
        $storage = new ObjectStorage();
        foreach ($services as $service) {
            $storage->attach($service);
        }
        $category = new CookieCartegories();
        $category->setIdentifier('security');
        $category->setCookieServices($storage);

        $categories = $this->createMock(CookieCartegoriesRepository::class);
        $categories->method('getAllCategories')->willReturn([$category]);

        return new ConsentConfigurationService(
            $this->createMock(CookieFrontendRepository::class),
            $categories,
            $this->createMock(CookieServiceRepository::class),
            new VariableReplacerService(),
            new NullLogger(),
        );
    }

    private function service(string $identifier, string $optIn, string $optOut = ''): CookieService
    {
        $service = new CookieService();
        $service->setIdentifier($identifier);
        $service->setOptInCode($optIn);
        $service->setOptOutCode($optOut);

        return $service;
    }

    /**
     * The opt-in code of reCAPTCHA in the catalogue up to 2.2 threw when its script was not there
     * yet, and nothing after it ran: no other service, no reload after a withdrawal.
     */
    #[Test]
    public function theCodeOfEachServiceRunsInItsOwnTryBlock(): void
    {
        $script = $this->subject(
            $this->service('googlerecaptcha', "grecaptcha.render('recaptcha-container');", 'stopFirst();'),
            $this->service('youtube', 'startSecond(); // a comment at the end'),
        )->buildOptInConfiguration([1], 0);

        $blocks = array_values(array_filter(preg_split('/\n  try\{/', $script)));
        self::assertCount(2, $blocks);

        foreach ([['googlerecaptcha', 'grecaptcha.render'], ['youtube', 'startSecond();']] as $index => [$identifier, $code]) {
            self::assertStringContainsString($code, $blocks[$index]);
            self::assertMatchesRegularExpression(
                '/\n  \}\n  \}catch\(cf_error\)\{ console\.error\(\'CookieConsent: error in the code of service ' . $identifier . '\', cf_error\); \}$/',
                $blocks[$index]
            );
        }
        self::assertStringContainsString('stopFirst();', $blocks[0]);
    }

    public static function storageTypeProvider(): array
    {
        return [
            'Local Storage' => ['local', 'frontend_cookie_lifetime_local', 'frontend_cookie_storage_local'],
            'Session Storage' => ['session', 'frontend_cookie_lifetime_tab', 'frontend_cookie_storage_session'],
            'a cookie' => ['cookie', 'frontend_cookie_lifetime_unknown', null],
            'not set' => ['', 'frontend_cookie_lifetime_unknown', null],
        ];
    }

    /**
     * "col1" stays the bare name, the banner deletes the cookies of a withdrawn service by it.
     */
    #[Test]
    #[DataProvider('storageTypeProvider')]
    public function webStorageIsNamedInTheDetailsAndNotInTheName(string $storageType, string $expiry, ?string $storage): void
    {
        $this->useKeysAsTexts();
        $cookie = new Cookie();
        $cookie->setStorageType($storageType);
        // The translation has no type of its own, it comes from the default language
        $translation = new Cookie();
        $translation->setName('_hjid');

        $entry = (new \ReflectionMethod(ConsentConfigurationService::class, 'buildCookieEntry'))->invoke(
            $this->subject(),
            $translation,
            $cookie,
            $this->service('hotjar', ''),
            $this->createMock(ContentObjectRenderer::class),
            ''
        );

        self::assertSame('_hjid', $entry['col1']);
        self::assertSame('_hjid', $entry['additional_information']['name']['value']);
        self::assertSame($expiry, $entry['additional_information']['expiry']['value']);
        self::assertSame($storage, $entry['additional_information']['storage']['value'] ?? null);
    }
}
