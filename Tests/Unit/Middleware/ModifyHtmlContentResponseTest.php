<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Middleware;

use CodingFreaks\CfCookiemanager\Middleware\ModifyHtmlContent;
use CodingFreaks\CfCookiemanager\Service\Config\ExtensionConfigurationService;
use CodingFreaks\CfCookiemanager\Utility\RenderUtility;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Service\DependencyOrderingService;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\Page\PageInformation;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

#[AllowMockObjectsWithoutExpectations]
final class ModifyHtmlContentResponseTest extends UnitTestCase
{
    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        parent::tearDown();
    }

    private function process(string $body, ?string $contentType, bool $expectRewrite): ResponseInterface
    {
        $configService = $this->createMock(ExtensionConfigurationService::class);
        $configService->method('getAll')->willReturn(['disable_plugin' => false, 'script_blocking' => 0]);

        $renderUtility = $this->createMock(RenderUtility::class);
        $renderUtility->expects($expectRewrite ? self::once() : self::never())
            ->method('cfHook')
            ->willReturn('rewritten');
        GeneralUtility::addInstance(RenderUtility::class, $renderUtility);

        $site = $this->createMock(Site::class);
        $site->method('getRootPageId')->willReturn(1);
        $pageInformation = new PageInformation();
        $pageInformation->setRootLine([['uid' => 1]]);
        $request = (new ServerRequest('https://example.org/', 'GET'))
            ->withAttribute('site', $site)
            ->withAttribute('frontend.page.information', $pageInformation);

        $stream = new Stream('php://temp', 'rw');
        $stream->write($body);
        $response = new Response($stream);
        if ($contentType !== null) {
            $response = $response->withHeader('Content-Type', $contentType);
        }
        $handler = new class ($response) implements RequestHandlerInterface {
            public function __construct(private ResponseInterface $response) {}
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        return (new ModifyHtmlContent($configService))->process($request, $handler);
    }

    /**
     * @return array<string, array{string|null, bool}>
     */
    public static function contentTypes(): array
    {
        return [
            'html' => ['text/html; charset=utf-8', true],
            'xhtml' => ['application/xhtml+xml', true],
            'no header, as before' => [null, true],
            'json' => ['application/json', false],
            'json with charset' => ['application/json; charset=utf-8', false],
            'xml' => ['application/xml', false],
            'javascript' => ['text/javascript', false],
        ];
    }

    #[Test]
    #[DataProvider('contentTypes')]
    public function onlyAnHtmlDocumentIsRewritten(?string $contentType, bool $rewritten): void
    {
        $body = '{"html":"<iframe src=\"https://www.youtube.com/embed/x\"></iframe><script src=\"https://www.google.com/recaptcha/api.js\"></script>"}';

        $response = $this->process($body, $contentType, $rewritten);

        self::assertSame($rewritten ? 'rewritten' : $body, (string)$response->getBody());
    }

    #[Test]
    public function runsInsideStaticFileCacheSoTheStaticFileHoldsTheBlockedHtml(): void
    {
        $middlewares = [];
        foreach (glob(__DIR__ . '/../../../.Build/vendor/typo3/cms-*/Configuration/RequestMiddlewares.php') ?: [] as $file) {
            $middlewares = array_replace_recursive($middlewares, (require $file)['frontend'] ?? []);
        }
        self::assertArrayHasKey('typo3/cms-frontend/content-length-headers', $middlewares, 'the core middlewares are there');

        // lochmueller/staticfilecache, branch main, Configuration/RequestMiddlewares.php (30.11.2026)
        $middlewares['staticfilecache/prepare'] = [
            'target' => 'PrepareMiddleware',
            'before' => ['typo3/cms-core/cache-timeout'],
            'after' => ['typo3/cms-frontend/site', 'typo3/cms-frontend/page-resolver', 'typo3/cms-frontend/prepare-tsfe-rendering'],
        ];
        $middlewares['staticfilecache/generate'] = ['target' => 'GenerateMiddleware', 'before' => ['staticfilecache/prepare']];
        $ownConfiguration = (require __DIR__ . '/../../../Configuration/RequestMiddlewares.php')['frontend'];
        $middlewares += $ownConfiguration;

        // The order below also came out right before by the tie-break of the ordering, the
        // constraint is what guarantees it for any set of middlewares
        self::assertContains('staticfilecache/generate', $ownConfiguration['codingfreaks/cf-cookiemanager/gdprhook']['after']);

        $order = array_keys((new DependencyOrderingService())->orderByDependencies($middlewares));
        $ours = array_search('codingfreaks/cf-cookiemanager/gdprhook', $order, true);

        // Earlier in the list is further out: the response passes gdprhook before generate writes it
        self::assertGreaterThan(array_search('staticfilecache/generate', $order, true), $ours);
        self::assertGreaterThan(array_search('typo3/cms-frontend/content-length-headers', $order, true), $ours);
    }
}
