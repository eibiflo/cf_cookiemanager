<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Sync;

use CodingFreaks\CfCookiemanager\Domain\Model\Cookie;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieCartegories;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieFrontend;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieService;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieCartegoriesRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieFrontendRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieServiceRepository;
use CodingFreaks\CfCookiemanager\Service\Sync\ApiClientInterface;
use CodingFreaks\CfCookiemanager\Service\Sync\ConfigSyncService;
use CodingFreaks\CfCookiemanager\Tests\Unit\Fixtures\Localization\EchoLanguageServiceFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Localization\Locale;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Configuration\ConfigurationManager;
use TYPO3\CMS\Extbase\Persistence\ObjectStorage;
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Test case for ConfigSyncService credential guard.
 */
final class ConfigSyncServiceTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    public static function unconfiguredCredentialsProvider(): array
    {
        return [
            'empty key' => ['', 'secret'],
            'empty secret' => ['key', ''],
            'former key placeholder' => ['scantoken', 'secret'],
            'former secret placeholder' => ['key', 'scansecret'],
        ];
    }

    #[Test]
    #[DataProvider('unconfiguredCredentialsProvider')]
    public function syncConfigurationSendsNothingWithoutRealCredentials(string $apiKey, string $apiSecret): void
    {
        $apiClient = $this->createMock(ApiClientInterface::class);
        $apiClient->expects(self::never())->method('postToEndpoint');

        $subject = new ConfigSyncService(
            $this->createMock(CookieCartegoriesRepository::class),
            $this->createMock(CookieFrontendRepository::class),
            $this->createMock(CookieServiceRepository::class),
            $this->createMock(ConfigurationManager::class),
            $apiClient,
            $this->createMock(LoggerInterface::class),
        );

        $result = $subject->syncConfiguration(1, 0, [
            'scan_api_key' => $apiKey,
            'scan_api_secret' => $apiSecret,
            'end_point' => 'https://api.example.com/',
        ]);

        self::assertFalse($result->isSuccess());
    }

    public static function durationProvider(): array
    {
        return [
            'not known is not a session' => [null, '', ['expiration' => '']],
            'session' => [0, '', ['expiration' => '0']],
            'whole days' => [15552000, 'cookie', ['expiration' => '180']],
            'less than a day' => [1800, '', ['expiration' => '1', 'expirationSeconds' => '1800']],
            'Local Storage' => [null, 'local', ['expiration' => '', 'storage_type' => 'local']],
            'Session Storage' => [null, 'session', ['expiration' => '', 'storage_type' => 'session']],
        ];
    }

    /**
     * Checked as the platform receives it: the request is a form, and a form drops null.
     */
    #[Test]
    #[DataProvider('durationProvider')]
    public function thePlatformTellsUnknownSessionAndWebStorageApart(?int $lifetime, string $storageType, array $expected): void
    {
        $cookie = new Cookie();
        $cookie->setLifetime($lifetime);
        $cookie->setStorageType($storageType);

        // The translation has neither value, both come from the default language
        $duration = (new \ReflectionMethod(ConfigSyncService::class, 'buildDuration'))->invoke(null, new Cookie(), $cookie);
        parse_str(http_build_query($duration), $received);

        self::assertSame($expected, $received);
    }

    /**
     * The same values, in the cookie row of the request itself.
     */
    #[Test]
    public function theRequestCarriesLifetimeAndStorageTypeOfEachCookie(): void
    {
        $this->useEmptyTexts();
        GeneralUtility::addInstance(ContentObjectRenderer::class, $this->createMock(ContentObjectRenderer::class));
        $cookies = [];
        foreach (['_ga' => [1800, ''], '_hjid' => [null, 'local'], 'unknown' => [null, '']] as $name => [$lifetime, $storageType]) {
            $cookies[] = $cookie = new Cookie();
            $cookie->setName($name);
            $cookie->setLifetime($lifetime);
            $cookie->setStorageType($storageType);
        }
        $service = $this->createMock(CookieService::class);
        $service->method('getCookie')->willReturn($this->storage(...$cookies));
        $service->method('getName')->willReturn('Example');
        $service->method('getDsgvoLink')->willReturn('');
        $service->method('_getProperty')->willReturn(0);
        $category = $this->createMock(CookieCartegories::class);
        $category->method('getCookieServices')->willReturn($this->storage($service));
        $frontend = $this->createMock(CookieFrontend::class);
        $frontend->method('_getProperty')->willReturn(0);
        $frontends = $this->createMock(QueryResultInterface::class);
        $frontends->method('count')->willReturn(1);
        $frontends->method('valid')->willReturn(true, false);
        $frontends->method('current')->willReturn($frontend);
        $categoryRepository = $this->createMock(CookieCartegoriesRepository::class);
        $categoryRepository->method('getAllCategories')->willReturn([$category]);
        $frontendRepository = $this->createMock(CookieFrontendRepository::class);
        $frontendRepository->method('getAllFrontendsFromStorage')->willReturn($frontends);
        $serviceRepository = $this->createMock(CookieServiceRepository::class);
        $serviceRepository->method('getCookiesLanguageOverlay')->willReturnArgument(0);

        $subject = new ConfigSyncService(
            $categoryRepository,
            $frontendRepository,
            $serviceRepository,
            $this->createMock(ConfigurationManager::class),
            $this->createMock(ApiClientInterface::class),
            $this->createMock(LoggerInterface::class),
        );
        $config = (new \ReflectionMethod(ConfigSyncService::class, 'buildLanguageConfig'))->invoke($subject, 0, [1]);

        $fields = array_flip(['col1', 'expiration', 'expirationSeconds', 'storage_type']);
        $rows = array_map(
            static fn(array $row): array => array_intersect_key($row, $fields) + ['shown' => $row['additional_information']['expiry']['value']],
            $config[0]['settings_modal']['blocks'][1]['cookie_table']
        );
        self::assertSame([
            ['col1' => '_ga', 'expirationSeconds' => 1800, 'shown' => 1],
            ['col1' => '_hjid', 'storage_type' => 'local', 'shown' => ''],
            ['col1' => 'unknown', 'shown' => ''],
        ], $rows);
    }

    private function storage(object ...$objects): ObjectStorage
    {
        $storage = new ObjectStorage();
        foreach ($objects as $object) {
            $storage->attach($object);
        }

        return $storage;
    }

    private function useEmptyTexts(): void
    {
        $languageService = $this->createMock(LanguageService::class);
        $languageService->method('getLocale')->willReturn(new Locale());
        GeneralUtility::setSingletonInstance(LanguageServiceFactory::class, EchoLanguageServiceFactory::create($languageService));
        $runtimeCache = $this->createMock(FrontendInterface::class);
        $runtimeCache->method('get')->willReturn($languageService);
        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->method('getCache')->willReturn($runtimeCache);
        GeneralUtility::setSingletonInstance(CacheManager::class, $cacheManager);
    }
}
