<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Utility;

use CodingFreaks\CfCookiemanager\Domain\Model\Cookie;
use CodingFreaks\CfCookiemanager\Tests\Unit\Fixtures\Localization\EchoLanguageServiceFactory;
use CodingFreaks\CfCookiemanager\Utility\CookieLifetimeUtility;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Localization\Locale;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

#[AllowMockObjectsWithoutExpectations]
final class CookieLifetimeUtilityTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    private function cookie(?int $lifetime, mixed $expiry = 0, string $description = '', string $domain = '', string $text = '', string $storageType = ''): Cookie
    {
        $cookie = new Cookie();
        $cookie->setLifetime($lifetime);
        $cookie->_setProperty('expiry', $expiry);
        $cookie->setDescription($description);
        $cookie->setDomain($domain);
        $cookie->setLifetimeText($text);
        $cookie->setStorageType($storageType);

        return $cookie;
    }

    /**
     * Texts come from the English file, so the test also fails for a missing unit.
     */
    private function useEnglishTexts(): void
    {
        $texts = self::texts('locallang.xlf', 'source');

        $languageService = $this->createMock(LanguageService::class);
        // TYPO3 13 resolves the label through sL(), TYPO3 14 through translate(), which 13 does not have
        if (method_exists(LanguageService::class, 'translate')) {
            $languageService->method('translate')->willReturnCallback(
                static fn(string $key, string $domain, array $arguments = []): string => sprintf($texts[$key], ...$arguments)
            );
        }
        $languageService->method('sL')->willReturnCallback(
            static fn(string $key): string => $texts[substr($key, (int)strrpos($key, ':') + 1)]
        );
        $languageService->method('getLocale')->willReturn(new Locale());
        GeneralUtility::setSingletonInstance(LanguageServiceFactory::class, EchoLanguageServiceFactory::create($languageService));

        // TYPO3 13 keeps the built LanguageService in the runtime cache, see AutoconfigurationServiceTest
        $runtimeCache = $this->createMock(FrontendInterface::class);
        $runtimeCache->method('get')->willReturn($languageService);
        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->method('getCache')->willReturn($runtimeCache);
        GeneralUtility::setSingletonInstance(CacheManager::class, $cacheManager);
    }

    /**
     * @return array<string, string>
     */
    private static function texts(string $file, string $element): array
    {
        $texts = [];
        foreach (simplexml_load_file(__DIR__ . '/../../../Resources/Private/Language/' . $file)->file->body->{'trans-unit'} as $unit) {
            $texts[(string)$unit['id']] = (string)$unit->{$element};
        }

        return $texts;
    }

    public static function secondsProvider(): array
    {
        return [
            'the new field wins' => [1800, 365, '', '', 1800],
            'a session cookie' => [0, 365, '', '', 0],
            'nothing known' => [null, 0, '', '', null],
            'days typed by hand' => [null, 365, 'Text', '', 31536000],
            'days typed by hand without a description' => [null, 30, '', '', 2592000],
            'seconds of a scan' => [null, 1799, '', '.example.com', 1799],
            'seconds of a scan with a description added later' => [null, 15551999, 'Text', '.example.com', 15551999],
            'text of a project' => [null, '6 months', '', '', null],
        ];
    }

    #[Test]
    #[DataProvider('secondsProvider')]
    public function secondsReadsThePreviousFieldWhileTheNewOneIsEmpty(?int $lifetime, mixed $expiry, string $description, string $domain, ?int $expected): void
    {
        self::assertSame($expected, CookieLifetimeUtility::seconds($this->cookie($lifetime, $expiry, $description, $domain)));
    }

    public static function formatProvider(): array
    {
        return [
            [0, 'Session'],
            [10, '10 seconds'],
            [59, '1 minute'],
            [60, '1 minute'],
            [1793, '30 minutes'],
            [1799, '30 minutes'],
            [3600, '1 hour'],
            [5400, '90 minutes'],
            [21593, '6 hours'],
            [86393, '1 day'],
            [604800, '7 days'],
            [1209600, '14 days'],
            [1252800, '15 days'],
            [2592000, '1 month'],
            [6480000, '75 days'],
            [7776000, '3 months'],
            [15551999, '6 months'],
            [31104000, '1 year'],
            [31535999, '1 year'],
            [33955200, '13 months'],
            [34560000, '13 months'],
            [63072000, '2 years'],
            [946080000, '30 years'],
        ];
    }

    #[Test]
    #[DataProvider('formatProvider')]
    public function formatUsesTheUnitAVisitorUnderstands(int $seconds, string $expected): void
    {
        $this->useEnglishTexts();

        self::assertSame($expected, CookieLifetimeUtility::format($seconds));
    }

    #[Test]
    public function labelSaysThatALifetimeIsNotSpecified(): void
    {
        $this->useEnglishTexts();

        self::assertSame('Not specified', CookieLifetimeUtility::label($this->cookie(null), $this->cookie(null)));
    }

    public static function storageTypeProvider(): array
    {
        return [
            'Local Storage' => ['local', null, 'Until deleted', 'Local Storage'],
            'Local Storage, whatever the number says' => ['local', 2592000, 'Until deleted', 'Local Storage'],
            'Session Storage' => ['session', null, 'Until the tab is closed', 'Session Storage'],
            'a cookie' => ['cookie', 0, 'Session', ''],
            'not set' => ['', 1800, '30 minutes', ''],
            'not a type' => ['indexeddb', 1800, '30 minutes', ''],
        ];
    }

    #[Test]
    #[DataProvider('storageTypeProvider')]
    public function webStorageHasItsOwnLifetimeAndItsOwnName(string $storageType, ?int $lifetime, string $label, string $name): void
    {
        $this->useEnglishTexts();
        $cookie = $this->cookie($lifetime, storageType: $storageType);

        self::assertSame($label, CookieLifetimeUtility::label($cookie));
        self::assertSame($name, CookieLifetimeUtility::storageName($cookie));
    }

    #[Test]
    public function aTranslationWithoutAStorageTypeTakesItFromTheDefaultLanguage(): void
    {
        $this->useEnglishTexts();
        $default = $this->cookie(null, storageType: 'local');

        self::assertSame('Until deleted', CookieLifetimeUtility::label($this->cookie(null), $default));
        self::assertSame('Local Storage', CookieLifetimeUtility::storageName($this->cookie(null), $default));
    }

    #[Test]
    public function labelPrefersTheTextOverTheStorageType(): void
    {
        self::assertSame('1 year', CookieLifetimeUtility::label($this->cookie(null, text: '1 year', storageType: 'local')));
        self::assertSame('6 Monate', CookieLifetimeUtility::label($this->cookie(null, '6 Monate', storageType: 'local')));
    }

    #[Test]
    public function labelTakesAMissingLifetimeFromTheDefaultLanguageButNotItsText(): void
    {
        $this->useEnglishTexts();

        self::assertSame('1 day', CookieLifetimeUtility::label($this->cookie(null), $this->cookie(86400, text: 'until logout')));
    }

    #[Test]
    public function labelPrefersTheTextAndEscapesIt(): void
    {
        self::assertSame('until logout &lt;b&gt;', CookieLifetimeUtility::label($this->cookie(86400, text: ' until logout <b> ')));
    }

    #[Test]
    public function labelKeepsTheTextOfAProjectThatTurnedExpiryIntoATextField(): void
    {
        self::assertSame('6 Monate', CookieLifetimeUtility::label($this->cookie(null, '6 Monate')));
    }

    public static function normalizeProvider(): array
    {
        return [
            ['session', 0], ['unknown', null], [null, null], ['', null], ['null', null], ['1800', 1800], [1800, 1800], [0, 0], ['0', 0], [-1, null],
        ];
    }

    #[Test]
    #[DataProvider('normalizeProvider')]
    public function normalizeTellsUnknownFromSession(mixed $value, ?int $expected): void
    {
        self::assertSame($expected, CookieLifetimeUtility::normalize($value));
    }

    #[Test]
    public function daysAreRoundedUpBecauseZeroMeansSession(): void
    {
        self::assertNull(CookieLifetimeUtility::days(null));
        self::assertSame(0, CookieLifetimeUtility::days(0));
        self::assertSame(1, CookieLifetimeUtility::days(1800));
        self::assertSame(180, CookieLifetimeUtility::days(15551999));
    }

    /**
     * The same words as the banner of the CookieAPI platform, see "cookieDeclaration" in its texts.
     */
    public static function platformWordingProvider(): array
    {
        return [
            ['locallang.xlf', 'source', ['Not specified', 'Until deleted', 'Until the tab is closed', 'Local Storage', 'Session Storage']],
            ['de.locallang.xlf', 'target', ['Keine Angabe', 'Bis zur Löschung', 'Bis der Tab geschlossen wird', 'Local Storage', 'Session Storage']],
            ['da.locallang.xlf', 'target', ['Ikke angivet', 'Indtil sletning', 'Indtil fanen lukkes', 'Local Storage', 'Session Storage']],
        ];
    }

    #[Test]
    #[DataProvider('platformWordingProvider')]
    public function theTextsMatchTheBannerOfThePlatform(string $file, string $element, array $expected): void
    {
        $texts = self::texts($file, $element);

        self::assertSame($expected, array_map(
            static fn(string $key): string => $texts['frontend_cookie_' . $key] ?? '',
            ['lifetime_unknown', 'lifetime_local', 'lifetime_tab', 'storage_local', 'storage_session']
        ));
        self::assertNotEmpty($texts['frontend_cookie_storage'] ?? '');
    }

    /**
     * Every language of the banner has every unit, each number with its placeholder.
     */
    #[Test]
    public function everyTranslationHasAllUnits(): void
    {
        foreach (['locallang.xlf' => 'source', 'de.locallang.xlf' => 'target', 'da.locallang.xlf' => 'target'] as $file => $element) {
            $units = self::texts($file, $element);
            self::assertNotEmpty($units['frontend_cookie_lifetime_session'] ?? '', $file);
            foreach (['second', 'minute', 'hour', 'day', 'month', 'year'] as $name) {
                self::assertStringStartsWith('%d ', $units['frontend_cookie_lifetime_' . $name] ?? '', $file . ' ' . $name);
                self::assertStringStartsWith('%d ', $units['frontend_cookie_lifetime_' . $name . 's'] ?? '', $file . ' ' . $name . 's');
            }
        }
    }
}
