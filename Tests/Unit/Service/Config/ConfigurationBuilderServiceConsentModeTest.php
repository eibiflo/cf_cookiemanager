<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Config;

use CodingFreaks\CfCookiemanager\Domain\Model\CookieCartegories;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieService;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieCartegoriesRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieFrontendRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieServiceRepository;
use CodingFreaks\CfCookiemanager\Service\Config\ConfigurationBuilderService;
use CodingFreaks\CfCookiemanager\Service\Config\ExtensionConfigurationService;
use CodingFreaks\CfCookiemanager\Service\Frontend\ConsentConfigurationService;
use CodingFreaks\CfCookiemanager\Service\Frontend\ConsentModeService;
use CodingFreaks\CfCookiemanager\Service\Frontend\ExternalScriptService;
use CodingFreaks\CfCookiemanager\Service\Frontend\IframeManagerService;
use CodingFreaks\CfCookiemanager\Service\Frontend\TrackingService;
use CodingFreaks\CfCookiemanager\Service\VariableReplacerService;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\LinkHandling\LinkService;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Extbase\Persistence\ObjectStorage;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * The Consent Mode update and the content blocker sync in the generated callbacks.
 */
final class ConfigurationBuilderServiceConsentModeTest extends UnitTestCase
{
    private ConfigurationBuilderService $subject;

    protected function setUp(): void
    {
        parent::setUp();

        $service = new CookieService();
        $service->setIdentifier('googleanalytics');
        $service->setOptInCode("window.gaLoaded = true;");
        $services = new ObjectStorage();
        $services->attach($service);
        $category = new CookieCartegories();
        $category->setIdentifier('analytics');
        $category->setCookieServices($services);

        $categories = $this->createStub(CookieCartegoriesRepository::class);
        $categories->method('getAllCategories')->willReturn([$category]);

        $consentConfigurationService = new ConsentConfigurationService(
            $this->createStub(CookieFrontendRepository::class),
            $categories,
            $this->createStub(CookieServiceRepository::class),
            new VariableReplacerService(),
            $this->createStub(LoggerInterface::class),
        );

        $this->subject = new ConfigurationBuilderService(
            $this->createStub(CookieFrontendRepository::class),
            $consentConfigurationService,
            $this->unusedCollaborator(IframeManagerService::class),
            $this->unusedCollaborator(ExternalScriptService::class),
            $this->unusedCollaborator(TrackingService::class),
            $this->createStub(ExtensionConfigurationService::class),
            $this->createStub(AssetCollector::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(LinkService::class),
            new ConsentModeService($categories),
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $className
     * @return T
     */
    private function unusedCollaborator(string $className): object
    {
        return (new \ReflectionClass($className))->newInstanceWithoutConstructor();
    }

    #[Test]
    public function switchedOffTheCallbacksCarryOnlyTheServiceCodeAndTheContentBlockerSync(): void
    {
        $callbacks = $this->subject->buildConsentCallbacks([1], 0, ['consent_mode_enabled' => false]);

        self::assertStringNotContainsString('cf_consent_mode_update', $callbacks);
        self::assertStringNotContainsString("'consent', 'update'", $callbacks);
        self::assertStringContainsString('window.gaLoaded = true;', $callbacks);
        self::assertStringContainsString(
            "cf_cookieconfig.onBeforeScripts = function(cookie){ return !!(manager && typeof manager.syncContentBlocks === 'function' && manager.syncContentBlocks(cookie)); };",
            $callbacks
        );
    }

    #[Test]
    public function switchedOnTheUpdateRunsOnceBeforeTheContentBlockerAndThePageScripts(): void
    {
        $callbacks = $this->subject->buildConsentCallbacks([1], 0, ['consent_mode_enabled' => true]);

        self::assertStringStartsWith('var cf_consent_mode_update = (function (signalMap) {', $callbacks);
        self::assertStringContainsString("window.gtag('consent', 'update'", $callbacks);
        self::assertStringContainsString('})({"googleanalytics":{"google":["analytics_storage"],"clarity":["analytics_Storage"],"uet":[]}});', $callbacks);

        // consent.js calls onBeforeScripts before it revives type="text/plain" scripts and before
        // onAccept or onChange, so the update sits there and only there
        self::assertStringContainsString(
            "cf_cookieconfig.onBeforeScripts = function(cookie){ cf_consent_mode_update(); return !!(manager && typeof manager.syncContentBlocks === 'function' && manager.syncContentBlocks(cookie)); };",
            $callbacks
        );
        self::assertSame(1, substr_count($callbacks, 'cf_consent_mode_update();'));

        foreach (['cf_cookieconfig.onAccept = function(){', 'cf_cookieconfig.onChange = function(cookie, changed_preferences){'] as $callback) {
            self::assertStringContainsString($callback, $callbacks);
        }
        self::assertLessThan(
            (int)strpos($callbacks, 'cf_cookieconfig.onAccept'),
            (int)strpos($callbacks, 'cf_cookieconfig.onBeforeScripts')
        );
    }
}
