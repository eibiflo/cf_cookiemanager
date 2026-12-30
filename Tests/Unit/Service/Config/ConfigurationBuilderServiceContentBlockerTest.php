<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Config;

use CodingFreaks\CfCookiemanager\Domain\Model\CookieFrontend;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieFrontendRepository;
use CodingFreaks\CfCookiemanager\Service\Config\ConfigurationBuilderService;
use CodingFreaks\CfCookiemanager\Service\Config\ExtensionConfigurationService;
use CodingFreaks\CfCookiemanager\Service\Frontend\ConsentConfigurationService;
use CodingFreaks\CfCookiemanager\Service\Frontend\ConsentModeService;
use CodingFreaks\CfCookiemanager\Service\Frontend\ExternalScriptService;
use CodingFreaks\CfCookiemanager\Service\Frontend\IframeManagerService;
use CodingFreaks\CfCookiemanager\Service\Frontend\TrackingService;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\LinkHandling\LinkService;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * The visitor texts of the content blocker placeholder, read from the frontend record.
 */
final class ConfigurationBuilderServiceContentBlockerTest extends UnitTestCase
{
    /**
     * @param list<CookieFrontend> $frontends
     */
    private function subject(array $frontends): ConfigurationBuilderService
    {
        $repository = $this->createMock(CookieFrontendRepository::class);
        $repository->expects(self::once())
            ->method('getFrontendBySysLanguage')
            ->with(1, [7])
            ->willReturn($frontends);

        return new ConfigurationBuilderService(
            $repository,
            $this->unusedCollaborator(ConsentConfigurationService::class),
            $this->unusedCollaborator(IframeManagerService::class),
            $this->unusedCollaborator(ExternalScriptService::class),
            $this->unusedCollaborator(TrackingService::class),
            $this->createStub(ExtensionConfigurationService::class),
            $this->createStub(AssetCollector::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(LinkService::class),
            $this->unusedCollaborator(ConsentModeService::class),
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
    public function theTextsComeFromTheFrontendRecordOfTheLanguage(): void
    {
        $frontend = new CookieFrontend();
        $frontend->setContentBlockerLoadBtn(' {service} laden ');
        $frontend->setContentBlockerDetails('Details');
        $frontend->setContentBlockerWithdrawal('Sie können Ihre Einwilligung jederzeit in den Cookie-Einstellungen widerrufen.');

        self::assertSame(
            [
                'loadBtn' => '{service} laden',
                'details' => 'Details',
                'withdrawal' => 'Sie können Ihre Einwilligung jederzeit in den Cookie-Einstellungen widerrufen.',
            ],
            $this->subject([$frontend])->buildContentBlockerTexts(1, [7])
        );
    }

    #[Test]
    public function aRecordWithoutTextsAndNoRecordBothLeaveTheTextsEmpty(): void
    {
        $empty = ['loadBtn' => '', 'details' => '', 'withdrawal' => ''];

        self::assertSame($empty, $this->subject([new CookieFrontend()])->buildContentBlockerTexts(1, [7]));
        self::assertSame($empty, $this->subject([])->buildContentBlockerTexts(1, [7]));
    }
}
