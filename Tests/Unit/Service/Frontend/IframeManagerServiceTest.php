<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Frontend;

use CodingFreaks\CfCookiemanager\Domain\Model\CookieCartegories;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieService;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieCartegoriesRepository;
use CodingFreaks\CfCookiemanager\Service\Frontend\IframeManagerService;
use CodingFreaks\CfCookiemanager\Service\ThumbnailService;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Extbase\Persistence\ObjectStorage;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * What the content blocker placeholder reads from the iframemanager configuration.
 */
final class IframeManagerServiceTest extends UnitTestCase
{
    private function subject(): IframeManagerService
    {
        $service = new CookieService();
        $service->setIdentifier('youtube');
        $service->setName('YouTube');
        $service->setIframeNotice('We use YouTube to embed videos on our website');
        $service->setIframeLoadBtn('Load YouTube videos');
        $service->setIframeLoadAllBtn('Load All');
        $services = new ObjectStorage();
        $services->attach($service);
        $category = new CookieCartegories();
        $category->setIdentifier('externalmedia');
        $category->setCookieServices($services);

        $categories = $this->createStub(CookieCartegoriesRepository::class);
        $categories->method('getAllCategories')->willReturn([$category]);

        return new IframeManagerService(
            $categories,
            $this->createStub(ThumbnailService::class),
            $this->createStub(LoggerInterface::class),
        );
    }

    #[Test]
    public function eachServiceCarriesItsNameForThePlaceholder(): void
    {
        $config = $this->subject()->buildConfiguration([1], 0, ['frontend' => ['thumbnail_api_enabled' => 0]]);

        self::assertStringContainsString('youtube:{label:"YouTube",embedUrl:"{data-id}"', $config);
        self::assertStringContainsString('notice:"We use YouTube to embed videos on our website",loadBtn:"Load YouTube videos"', $config);
        self::assertStringEndsWith('manager.run(iframemanagerconfig);', $config);
    }

    #[Test]
    public function theTextsOfTheLanguageGoIntoTheConfiguration(): void
    {
        $config = $this->subject()->buildConfiguration(
            [1],
            1,
            ['frontend' => ['thumbnail_api_enabled' => 0]],
            null,
            ['loadBtn' => '{service} laden', 'details' => 'Details', 'withdrawal' => 'Sie können Ihre Einwilligung jederzeit in den Cookie-Einstellungen widerrufen.']
        );

        self::assertStringContainsString(
            'texts:{loadBtn:"{service} laden",details:"Details",withdrawal:"Sie k\\u00f6nnen Ihre Einwilligung jederzeit in den Cookie-Einstellungen widerrufen."}',
            $config
        );
    }

    #[Test]
    public function withoutTextsTheConfigurationCarriesAnEmptyObject(): void
    {
        $config = $this->subject()->buildConfiguration([1], 0, ['frontend' => ['thumbnail_api_enabled' => 0]]);

        self::assertStringContainsString('texts:{}', $config);
    }
}
