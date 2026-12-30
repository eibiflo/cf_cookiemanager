<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Dashboard\WidgetRegistry;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * EXT:dashboard is optional. With it both widgets are there, under the identifiers the dashboards of the
 * backend users refer to. The way without it is covered in BasicTest.
 */
final class DashboardWidgetsTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = [
        'dashboard',
        'install',
    ];

    protected array $testExtensionsToLoad = [
        'codingfreaks/cf-cookiemanager',
    ];

    #[Test]
    public function bothWidgetsAreRegistered(): void
    {
        $backendUser = $this->createStub(BackendUserAuthentication::class);
        $backendUser->method('check')->willReturn(true);
        $GLOBALS['BE_USER'] = $backendUser;

        $widgets = $this->get(WidgetRegistry::class)->getAvailableWidgets();

        $this->assertArrayHasKey('consentTracking', $widgets);
        $this->assertArrayHasKey('consentTrackingDonutAcceptTypes', $widgets);
        $this->assertTrue($this->getContainer()->has('dashboard.widget.consentTracking'));
        $this->assertSame('Cookie Consent Tracking', $widgets['consentTracking']->getTitle());
    }
}
