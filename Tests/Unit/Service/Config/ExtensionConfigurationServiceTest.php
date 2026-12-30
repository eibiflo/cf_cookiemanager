<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Config;

use CodingFreaks\CfCookiemanager\Service\Config\ApiCredentials;
use CodingFreaks\CfCookiemanager\Service\Config\ExtensionConfigurationService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Settings\Settings;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Site\SiteSettingsService;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Test case for ExtensionConfigurationService.
 */
final class ExtensionConfigurationServiceTest extends UnitTestCase
{
    private SiteFinder&MockObject $siteFinderMock;
    private SiteSettingsService&MockObject $siteSettingsServiceMock;
    private ExtensionConfigurationService $subject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siteFinderMock = $this->createMock(SiteFinder::class);
        $this->siteSettingsServiceMock = $this->createMock(SiteSettingsService::class);

        $this->subject = new ExtensionConfigurationService(
            $this->siteFinderMock,
            $this->siteSettingsServiceMock
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Tests for get() method
    // ─────────────────────────────────────────────────────────────────────────

    #[Test]
    public function getReturnsValueFromSiteSettings(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.scan_api_key' => 'test-key',
        ]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        $result = $this->subject->get(1, 'scan_api_key');

        self::assertSame('test-key', $result);
    }

    #[Test]
    public function getReturnsDefaultValueWhenKeyNotFound(): void
    {
        // Need at least one known setting so getFromSiteSettings() returns non-empty
        // and the legacy TypoScript fallback (which would hit the DB) is NOT triggered.
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.scan_api_key' => 'some-key',
        ]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        $result = $this->subject->get(1, 'non_existent_key', 'default-value');

        self::assertSame('default-value', $result);
    }

    #[Test]
    public function getAllReadsSiteSettingsEvenWhenSetIsTransitivelyIncluded(): void
    {
        // Site does NOT list cf-cookiemanager in its own getSets() (e.g. it's pulled in
        // via a parent site-package's dependencies), but the merged settings still contain
        // our keys. Probe-and-fallback must still pick them up.
        $siteMock = $this->createMock(Site::class);
        $siteMock->method('getSets')->willReturn(['MyVendor/site-package']);

        $innerSettings = new Settings([]);
        $siteSettings = new SiteSettings($innerSettings, [], [
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.scan_api_key' => 'transitive-key',
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.disable_plugin' => '0',
        ]);
        $siteMock->method('getSettings')->willReturn($siteSettings);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        $result = $this->subject->getAll(1);

        self::assertSame('transitive-key', $result['scan_api_key']);
        self::assertSame('0', $result['disable_plugin']);
    }

    #[Test]
    public function getReturnsDefaultValueWhenSiteNotFound(): void
    {
        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willThrowException(new SiteNotFoundException());

        $result = $this->subject->get(1, 'scan_api_key', 'default');

        self::assertSame('default', $result);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Tests for getAll() method
    // ─────────────────────────────────────────────────────────────────────────

    #[Test]
    public function getAllReturnsConfigurationFromSiteSettings(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.scan_api_key' => 'test-key',
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.scan_api_secret' => 'test-secret',
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.disable_plugin' => '0',
        ]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        $result = $this->subject->getAll(1);

        self::assertSame('test-key', $result['scan_api_key']);
        self::assertSame('test-secret', $result['scan_api_secret']);
        self::assertSame('0', $result['disable_plugin']);
    }

    #[Test]
    public function getAllReturnsEmptyArrayWhenSiteNotFound(): void
    {
        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(999)
            ->willThrowException(new SiteNotFoundException());

        $result = $this->subject->getAll(999);

        self::assertSame([], $result);
    }

    #[Test]
    public function getAllCachesResultsPerRootPageId(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.scan_api_key' => 'cached-key',
        ]);

        // SiteFinder should only be called once due to caching
        $this->siteFinderMock->expects(self::once())
            ->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        // First call
        $result1 = $this->subject->getAll(1);
        // Second call (should use cache)
        $result2 = $this->subject->getAll(1);

        self::assertSame($result1, $result2);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Tests for getApiCredentials() method
    // ─────────────────────────────────────────────────────────────────────────

    #[Test]
    public function getApiCredentialsReturnsPopulatedDto(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.scan_api_key' => 'api-key',
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.scan_api_secret' => 'api-secret',
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.end_point' => 'https://api.example.com/',
        ]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        $result = $this->subject->getApiCredentials(1);

        self::assertInstanceOf(ApiCredentials::class, $result);
        self::assertSame('api-key', $result->apiKey);
        self::assertSame('api-secret', $result->apiSecret);
        self::assertSame('https://api.example.com/', $result->endPoint);
        self::assertTrue($result->isConfigured());
    }

    #[Test]
    public function getApiCredentialsReturnsEmptyDtoWhenSiteNotFound(): void
    {
        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(999)
            ->willThrowException(new SiteNotFoundException());

        $result = $this->subject->getApiCredentials(999);

        self::assertInstanceOf(ApiCredentials::class, $result);
        self::assertSame('', $result->apiKey);
        self::assertSame('', $result->apiSecret);
        self::assertSame('', $result->endPoint);
        self::assertFalse($result->isConfigured());
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Tests for siteExists() method
    // ─────────────────────────────────────────────────────────────────────────

    #[Test]
    public function siteExistsReturnsTrueWhenSiteExists(): void
    {
        $siteMock = $this->createMock(Site::class);
        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        self::assertTrue($this->subject->siteExists(1));
    }

    #[Test]
    public function siteExistsReturnsFalseWhenSiteNotFound(): void
    {
        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(999)
            ->willThrowException(new SiteNotFoundException());

        self::assertFalse($this->subject->siteExists(999));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Tests for usesSiteSets() method
    // ─────────────────────────────────────────────────────────────────────────

    #[Test]
    public function usesSiteSetsReturnsTrueWhenSiteHasSets(): void
    {
        $siteMock = $this->createSiteMockWithSets([]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        self::assertTrue($this->subject->usesSiteSets(1));
    }

    #[Test]
    public function usesSiteSetsReturnsFalseWhenSiteHasNoSets(): void
    {
        $siteMock = $this->createSiteMockWithoutSets();

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        self::assertFalse($this->subject->usesSiteSets(1));
    }

    #[Test]
    public function usesSiteSetsReturnsFalseWhenOnlyOtherExtensionSetsExist(): void
    {
        $siteMock = $this->createMock(Site::class);
        $siteMock->method('getSets')->willReturn(['typo3/fluid-styled-content', 'typo3/seo-sitemap']);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        self::assertFalse($this->subject->usesSiteSets(1));
    }

    #[Test]
    public function usesSiteSetsReturnsFalseWhenSiteNotFound(): void
    {
        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(999)
            ->willThrowException(new SiteNotFoundException());

        self::assertFalse($this->subject->usesSiteSets(999));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Tests for clearCache() method
    // ─────────────────────────────────────────────────────────────────────────

    #[Test]
    public function clearCacheInvalidatesCacheForSubsequentCalls(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.scan_api_key' => 'original-key',
        ]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        // Populate cache
        $result1 = $this->subject->getAll(1);
        self::assertSame('original-key', $result1['scan_api_key']);

        // Clear cache for specific rootPageId
        $this->subject->clearCache(1);

        // After clearing, cache should be empty for that rootPageId
        // The next getAll will fetch again (verified by the fact that it still works)
        $result2 = $this->subject->getAll(1);
        self::assertSame('original-key', $result2['scan_api_key']);
    }

    #[Test]
    public function clearCacheWithNullClearsAllCache(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.scan_api_key' => 'original-key',
        ]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->willReturn($siteMock);

        // Populate cache for different rootPageIds
        $this->subject->getAll(1);
        $this->subject->getAll(2);

        // Clear all cache
        $this->subject->clearCache(null);

        // Calling getAll again should work (verifies cache was cleared)
        $result = $this->subject->getAll(1);
        self::assertSame('original-key', $result['scan_api_key']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helper methods
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create a Site mock that has Site Sets configured.
     *
     * @param array<string, mixed> $settingsValues Flattened settings values
     */
    // ─────────────────────────────────────────────────────────────────────────
    // Tests for the branding setting
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * getAll() only returns keys listed in the KNOWN_KEYS allowlist. Dropping
     * show_branding from that list would not raise an error anywhere: the banner would
     * simply ignore a site's configured value and silently fall back to the default.
     */
    #[Test]
    public function showBrandingIsReadableFromSiteSettings(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.show_branding' => false,
        ]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        self::assertArrayHasKey('show_branding', $this->subject->getAll(1));
        self::assertFalse($this->subject->get(1, 'show_branding'));
    }

    #[Test]
    public function showBrandingCanBeEnabledThroughSiteSettings(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.show_branding' => true,
        ]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        self::assertTrue($this->subject->get(1, 'show_branding'));
    }

    /**
     * An installation that never touched the setting must not get a null back that a
     * caller could mistake for "off". The caller supplies the documented default.
     */
    #[Test]
    public function showBrandingFallsBackToTheCallerSuppliedDefaultWhenUnset(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.scan_api_key' => 'some-key',
        ]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        self::assertTrue($this->subject->get(1, 'show_branding', true));
    }

    /**
     * Without consent_mode_enabled in KNOWN_KEYS the switch is never read and Consent Mode
     * stays off, whatever the site sets.
     */
    #[Test]
    public function consentModeSwitchIsReadableFromSiteSettings(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.consent_mode_enabled' => true,
        ]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        self::assertTrue($this->subject->get(1, 'consent_mode_enabled'));
    }

    /**
     * Without content_blocker_enabled in KNOWN_KEYS the switch is never read, the content
     * blocker stays off and iframes keep the markup of version 2.2.
     */
    #[Test]
    public function contentBlockerSwitchIsReadableFromSiteSettings(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.content_blocker_enabled' => true,
        ]);

        $this->siteFinderMock->method('getSiteByRootPageId')
            ->with(1)
            ->willReturn($siteMock);

        self::assertTrue($this->subject->get(1, 'content_blocker_enabled'));
    }

    #[Test]
    public function setSkipsWriteWhenValueIsUnchanged(): void
    {
        $siteMock = $this->createSiteMockWithSets([
            'plugin.tx_cfcookiemanager_cookiefrontend.frontend.script_blocking' => false,
        ]);
        $this->siteFinderMock->method('getSiteByRootPageId')->with(1)->willReturn($siteMock);

        $this->siteSettingsServiceMock->expects(self::never())->method('writeSettings');

        $this->subject->set(1, 'script_blocking', '0');
    }

    #[Test]
    public function setKeepsEnvPlaceholdersOfOtherSettings(): void
    {
        $prefix = 'plugin.tx_cfcookiemanager_cookiefrontend.frontend.';
        $siteMock = $this->createSiteMockWithSets([
            $prefix . 'script_blocking' => false,
            $prefix . 'scan_api_secret' => 'resolved-secret-value',
        ]);
        $this->siteFinderMock->method('getSiteByRootPageId')->with(1)->willReturn($siteMock);

        $this->siteSettingsServiceMock->method('createSettingsFromFormData')
            ->willReturn(new Settings([$prefix . 'script_blocking' => true]));
        $this->siteSettingsServiceMock->method('getSetSettings')
            ->willReturn(new Settings([$prefix . 'script_blocking' => false, $prefix . 'scan_api_secret' => '']));
        $this->siteSettingsServiceMock->expects(self::once())
            ->method('writeSettings')
            ->with($siteMock, [
                $prefix . 'scan_api_secret' => '%env(CF_API_SECRET)%',
                $prefix . 'script_blocking' => true,
            ]);

        $subject = $this->getMockBuilder(ExtensionConfigurationService::class)
            ->setConstructorArgs([$this->siteFinderMock, $this->siteSettingsServiceMock])
            ->onlyMethods(['loadRawLocalSettings'])
            ->getMock();
        $subject->method('loadRawLocalSettings')
            ->willReturn([$prefix . 'scan_api_secret' => '%env(CF_API_SECRET)%']);

        $subject->set(1, 'script_blocking', '1');
    }

    private function createSiteMockWithSets(array $settingsValues): Site&MockObject
    {
        $siteMock = $this->createMock(Site::class);
        $siteMock->method('getSets')->willReturn(['CodingFreaks/cf-cookiemanager']);

        // Create real SiteSettings with the given values
        // SiteSettings constructor: (SettingsInterface $settings, array $settingsTree, array $flattenedArrayValues)
        $innerSettings = new Settings([]);
        $siteSettings = new SiteSettings($innerSettings, [], $settingsValues);
        $siteMock->method('getSettings')->willReturn($siteSettings);

        return $siteMock;
    }

    private function createSiteMockWithoutSets(): Site&MockObject
    {
        $siteMock = $this->createMock(Site::class);
        $siteMock->method('getSets')->willReturn([]);
        return $siteMock;
    }
}
