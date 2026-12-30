<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Functional;

use CodingFreaks\CfCookiemanager\Controller\CookieSettingsBackendController;
use CodingFreaks\CfCookiemanager\Service\AutoconfigurationService;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Basic functional test to verify the extension loads correctly.
 */
final class BasicTest extends FunctionalTestCase
{
    /**
     * The extension requires typo3/cms-install, and the testing framework for TYPO3 14 refuses to load it without.
     * EXT:dashboard is optional and left out on purpose, see DashboardWidgetsTest for the way with it.
     */
    protected array $coreExtensionsToLoad = [
        'install',
    ];

    protected array $testExtensionsToLoad = [
        'codingfreaks/cf-cookiemanager',
    ];

    #[Test]
    public function extensionIsLoaded(): void
    {
        $this->assertTrue(
            ExtensionManagementUtility::isLoaded('cf_cookiemanager'),
            'Extension cf_cookiemanager should be loaded'
        );
    }

    #[Test]
    public function extensionWorksWithoutDashboard(): void
    {
        $this->assertFalse(ExtensionManagementUtility::isLoaded('dashboard'));
        $this->assertInstanceOf(AutoconfigurationService::class, $this->get(AutoconfigurationService::class));
        $this->assertTrue($this->getContainer()->has(CookieSettingsBackendController::class));
        $this->assertFalse($this->getContainer()->has('dashboard.widget.consentTracking'));
    }

    #[Test]
    public function tablesAreCreated(): void
    {
        // Verify that the extension's database tables exist
        $connection = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Database\ConnectionPool::class)
            ->getConnectionForTable('tx_cfcookiemanager_domain_model_cookiecartegories');

        $schemaManager = $connection->createSchemaManager();
        $tables = $schemaManager->listTableNames();

        $this->assertContains(
            'tx_cfcookiemanager_domain_model_cookiecartegories',
            $tables,
            'Cookie categories table should exist'
        );

        $this->assertContains(
            'tx_cfcookiemanager_domain_model_cookieservice',
            $tables,
            'Cookie service table should exist'
        );
    }
}
