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

    private function cookie(?int $lifetime, mixed $expiry = 0, string $description = '', string $domain = '', string $text = ''): Cookie
    {
        $cookie = new Cookie();
        $cookie->setLifetime($lifetime);
        $cookie->_setProperty('expiry', $expiry);
        $cookie->setDescription($description);
        $cookie->setDomain($domain);
        $cookie->setLifetimeText($text);

        return $cookie;
    }

    /**
     * Texts come from the English file, so the test also fails for a missing unit.
     */
    private function useEnglishTexts(): void
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../Resources/Private/Language/locallang.xlf');
        $texts = [];
        foreach ($xml->file->body->{'trans-unit'} as $unit) {
            $texts[(string)$unit['id']] = (string)$unit->source;
        }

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
    public function labelIsEmptyForAnUnknownLifetime(): void
    {
        self::assertSame('', CookieLifetimeUtility::label($this->cookie(null), $this->cookie(null)));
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
        self::assertSame(0, CookieLifetimeUtility::days(null));
        self::assertSame(0, CookieLifetimeUtility::days(0));
        self::assertSame(1, CookieLifetimeUtility::days(1800));
        self::assertSame(180, CookieLifetimeUtility::days(15551999));
    }

    /**
     * Every language of the banner has every unit, each number with its placeholder.
     */
    #[Test]
    public function everyTranslationHasAllUnits(): void
    {
        $directory = __DIR__ . '/../../../Resources/Private/Language/';
        foreach (['locallang.xlf' => 'source', 'de.locallang.xlf' => 'target', 'da.locallang.xlf' => 'target'] as $file => $element) {
            $units = [];
            foreach (simplexml_load_file($directory . $file)->file->body->{'trans-unit'} as $unit) {
                $units[(string)$unit['id']] = (string)$unit->{$element};
            }
            self::assertNotEmpty($units['frontend_cookie_lifetime_session'] ?? '', $file);
            foreach (['second', 'minute', 'hour', 'day', 'month', 'year'] as $name) {
                self::assertStringStartsWith('%d ', $units['frontend_cookie_lifetime_' . $name] ?? '', $file . ' ' . $name);
                self::assertStringStartsWith('%d ', $units['frontend_cookie_lifetime_' . $name . 's'] ?? '', $file . ' ' . $name . 's');
            }
        }
    }
}
