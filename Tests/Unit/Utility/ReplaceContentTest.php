<?php
namespace CodingFreaks\CfCookiemanager\Tests\Functional;

use CodingFreaks\CfCookiemanager\Utility\RenderUtility;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/*
 * Can be Removed after refectoring RenderUtility
 */
#[AllowMockObjectsWithoutExpectations]
final class ReplaceContentTest extends UnitTestCase
{
    /** The site setting content_blocker_enabled on: the iframe stays in place (data-cf-src) */
    private const SWITCH_ON = ["script_blocking" => 0, "content_blocker_enabled" => 1];

    private $renderUtility;

    protected function setUp(): void
    {
        parent::setUp();
        $this->renderUtility =  $this->mockRenderUtilityWithClassifyContentMock();
    }

    #[Test]
    private function mockRenderUtilityWithClassifyContentMock(): RenderUtility
    {
        // Mock EventDispatcherInterface
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $viewFactory = $this->createStub(ViewFactoryInterface::class);

        // Create RenderUtility instance (partial mock)
        $renderUtility = $this->getMockBuilder(RenderUtility::class)
            ->setConstructorArgs([$eventDispatcher, $viewFactory])
            ->onlyMethods(['classifyContent']) // Specify the method to mock
            ->getMock();

        // Set up the mock behavior for classifyContent method
        $renderUtility
            ->method('classifyContent')
            ->willReturn('service123');

        return $renderUtility;
    }

    #[Test]
    public function testIsHTMLWithHTMLString()
    {
        // Arrange
        $html = '<p>This is an HTML string.</p>';

        // Act
        $result = $this->renderUtility->isHTML($html);

        // Assert
        $this->assertFalse($result);
    }

    #[Test]
    public function testIsHTMLWithHTMLStringWithReplaceScript()
    {
        // Arrange
        $html = '<p>This is an HTML string. <script>alert(1);</script></p>';

        // Act
        $result = $this->renderUtility->isHTML($html);

        // Assert
        $this->assertTrue($result);
    }

    #[Test]
    public function testIsHTMLWithHTMLStringWithReplaceIframe()
    {
        // Arrange
        $html = '<p>This is an HTML string. <iframe src="https://example.com" height="200" width="300" title="Iframe Example"></iframe></p>';

        // Act
        $result = $this->renderUtility->isHTML($html);

        // Assert
        $this->assertTrue($result);
    }


    #[Test]
    public function testIsHTMLWithNonHTMLString()
    {
        // Arrange
        $text = 'This is a plain text string.';

        // Act
        $result = $this->renderUtility->isHTML($text);

        // Assert
        $this->assertFalse($result);
    }

    #[Test]
    public function testReplaceScriptWithValidHtml()
    {
        // Arrange

        $html = '<script type="text/javascript" async="1" src="https://www.googletagmanager.com/gtag/js?id=XXXXX" defer="defer" ></script> \'*üöam ';

        // Act
        $result = $this->renderUtility->replaceScript($html, ["script_blocking" => 0], ["uid" => 1]);

        // Assert
        $this->assertStringContainsString('data-service="service123"', $result);
        $this->assertStringContainsString('type="text/plain"', $result);
        $this->assertStringContainsString('\'*üöam', $result);
    }

    #[Test]
    public function replaceIframesWithTheSwitchOffWritesTheDivOfVersion22(): void
    {
        $html = '<div class="test-wrapper"> <p>\'*üöam</p> <iframe width="560" height="315" src="https://www.youtube.com/embed/AuBXeF5acqE" title="YouTube video player" frameborder="0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe></div>';

        $result = $this->renderUtility->replaceIframes($html, ["script_blocking" => 0], ["uid" => 1]);

        self::assertSame(
            '<div class="test-wrapper"> <p>\'*üöam</p> <div style="height:315px; width:560px; " data-service="service123" data-id="https://www.youtube.com/embed/AuBXeF5acqE" data-autoscale=""></div></div>',
            $result
        );
    }

    #[Test]
    public function replaceIframesWithTheSwitchOffLeavesEncodedIframesAsText(): void
    {
        $html = '<div class="test-wrapper"> <iframe width="560" height="315" src="https://www.youtube.com/embed/AuBXeF5acqE" title="YouTube video player"></iframe>  //<!-- Encoded HTML String should not be encoded to HTML--> &lt;iframe width="560" height="315" src="https://www.youtube.com/embed/6ox_PSfAAnk?si=SpmiICv8vanqmzEx" title="YouTube video player" frameborder="0" allowfullscreen&gt;&lt;/iframe&gt;</div>';

        $result = $this->renderUtility->replaceIframes($html, ["script_blocking" => 0, "content_blocker_enabled" => false], ["uid" => 1]);

        self::assertStringNotContainsString('<iframe', $result);
        self::assertStringContainsString('<div style="height:315px; width:560px; " data-service="service123" data-id="https://www.youtube.com/embed/AuBXeF5acqE" data-autoscale=""></div>', $result);
        self::assertStringContainsString('&lt;iframe width="560"', $result);
        self::assertStringContainsString('&gt;&lt;/iframe&gt;', $result);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function iframeStyleProvider(): array
    {
        return [
            'style without semicolon' => ['border:0', 'border:0;height:450px; width:600px; '],
            'style with semicolon' => ['border:0;', 'border:0;height:450px; width:600px; '],
            'style with semicolon and space' => ['border:0; ', 'border:0; height:450px; width:600px; '],
            'two declarations' => ['border:0;display:block', 'border:0;display:block;height:450px; width:600px; '],
            'empty style' => ['', 'height:450px; width:600px; '],
        ];
    }

    #[Test]
    #[DataProvider('iframeStyleProvider')]
    public function replaceIframesWithTheSwitchOffSeparatesTheIframeStyleFromTheSize(string $style, string $expected): void
    {
        $html = '<iframe src="https://www.google.com/maps/embed?pb=1" style="' . $style . '" height="450" width="600" allowfullscreen></iframe>';

        $result = $this->renderUtility->replaceIframes($html, ["script_blocking" => 0], ["uid" => 1]);

        self::assertSame('<div style="' . $expected . '" data-service="service123" data-id="https://www.google.com/maps/embed?pb=1" data-autoscale=""></div>', $result);
    }

    #[Test]
    public function replaceIframesWithTheSwitchOffKeepsAStyleWithoutSizeAsWritten(): void
    {
        $html = '<iframe src="https://www.youtube.com/embed/x" style="border:0"></iframe>';

        $result = $this->renderUtility->replaceIframes($html, ["script_blocking" => 0], ["uid" => 1]);

        self::assertSame('<div style="border:0" data-service="service123" data-id="https://www.youtube.com/embed/x" data-autoscale=""></div>', $result);
    }

    #[Test]
    public function styleSeparatorAddsOneSemicolonOnlyWhenNeeded(): void
    {
        self::assertSame(';', RenderUtility::styleSeparator('border:0', 'height:1px; '));
        self::assertSame(';', RenderUtility::styleSeparator('border:0  ', 'height:1px; '));
        self::assertSame('', RenderUtility::styleSeparator('border:0;', 'height:1px; '));
        self::assertSame('', RenderUtility::styleSeparator('border:0 ; ', 'height:1px; '));
        self::assertSame('', RenderUtility::styleSeparator('border:0', ''));
        self::assertSame('', RenderUtility::styleSeparator('  ', 'height:1px; '));
    }

    #[Test]
    public function replaceIframesWithTheSwitchOffReplacesEveryCopyOfTheSameIframe(): void
    {
        $iframe = '<iframe src="https://www.youtube.com/embed/x"></iframe>';

        $result = $this->renderUtility->replaceIframes('<p>x</p>' . $iframe . '<p>y</p>' . $iframe, ["script_blocking" => 0], ["uid" => 1]);

        self::assertSame('<p>x</p><div style="" data-service="service123" data-id="https://www.youtube.com/embed/x" data-autoscale=""></div><p>y</p><div style="" data-service="service123" data-id="https://www.youtube.com/embed/x" data-autoscale=""></div>', $result);
    }

    #[Test]
    public function replaceIframesKeepsTheIframeAndMovesSrcToDataCfSrc(): void
    {
        $html = '<div class="test-wrapper"> <p>\'*üöam</p> <iframe width="560" height="315" src="https://www.youtube.com/embed/AuBXeF5acqE" title="YouTube video player" frameborder="0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe></div>';

        $result = $this->renderUtility->replaceIframes($html, self::SWITCH_ON, ["uid" => 1]);

        self::assertSame(
            '<div class="test-wrapper"> <p>\'*üöam</p> <iframe data-cf-block="iframe" data-service="service123" hidden data-cf-src="https://www.youtube.com/embed/AuBXeF5acqE" width="560" height="315" title="YouTube video player" frameborder="0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe></div>',
            $result
        );
        self::assertDoesNotMatchRegularExpression('/\ssrc=/', $result);
    }

    #[Test]
    public function replaceIframesLeavesEncodedIframesAsText(): void
    {
        $html = '<div class="test-wrapper"> <iframe width="560" height="315" src="https://www.youtube.com/embed/AuBXeF5acqE" title="YouTube video player"></iframe>  //<!-- Encoded HTML String should not be encoded to HTML--> &lt;iframe width="560" height="315" src="https://www.youtube.com/embed/6ox_PSfAAnk?si=SpmiICv8vanqmzEx" title="YouTube video player" frameborder="0" allowfullscreen&gt;&lt;/iframe&gt;</div>';

        $result = $this->renderUtility->replaceIframes($html, self::SWITCH_ON, ["uid" => 1]);

        self::assertStringContainsString('<iframe data-cf-block="iframe" data-service="service123" hidden data-cf-src="https://www.youtube.com/embed/AuBXeF5acqE"', $result);
        self::assertStringContainsString('&lt;iframe width="560" height="315" src="https://www.youtube.com/embed/6ox_PSfAAnk?si=SpmiICv8vanqmzEx"', $result);
        self::assertStringContainsString('&gt;&lt;/iframe&gt;', $result);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function iframeVariants(): array
    {
        return [
            'single quotes stay single quotes' => [
                "<iframe src='https://www.youtube.com/embed/x?a=1' title='It is \"quoted\"'></iframe>",
                "<iframe data-cf-block=\"iframe\" data-service=\"service123\" hidden data-cf-src='https://www.youtube.com/embed/x?a=1' title='It is \"quoted\"'></iframe>",
            ],
            'unquoted value gets quotes, a trailing slash stays' => [
                '<iframe src=https://www.youtube.com/embed/x/ width=100%></iframe>',
                '<iframe data-cf-block="iframe" data-service="service123" hidden data-cf-src="https://www.youtube.com/embed/x/" width=100%></iframe>',
            ],
            'src after other attributes, entities kept as written' => [
                '<iframe title="a &gt; b" class="video" src="https://www.youtube.com/embed/x?a=1&amp;b=2" loading="lazy" referrerpolicy="strict-origin"></iframe>',
                '<iframe data-cf-block="iframe" data-service="service123" hidden data-cf-src="https://www.youtube.com/embed/x?a=1&amp;b=2" title="a &gt; b" class="video" loading="lazy" referrerpolicy="strict-origin"></iframe>',
            ],
            'a ">" inside an attribute value does not end the tag' => [
                '<iframe title="x > y" src="https://www.youtube.com/embed/x"></iframe>',
                '<iframe data-cf-block="iframe" data-service="service123" hidden data-cf-src="https://www.youtube.com/embed/x" title="x > y"></iframe>',
            ],
            'own data-service and hidden are replaced, other data attributes stay' => [
                '<iframe data-service="old" hidden="hidden" data-foo="bar" src="https://www.youtube.com/embed/x"></iframe>',
                '<iframe data-cf-block="iframe" data-service="service123" hidden data-cf-src="https://www.youtube.com/embed/x" data-foo="bar"></iframe>',
            ],
            'srcdoc stays as written (known gap of the contract)' => [
                '<iframe srcdoc="<p>hi</p>" src="https://www.youtube.com/embed/x"></iframe>',
                '<iframe data-cf-block="iframe" data-service="service123" hidden data-cf-src="https://www.youtube.com/embed/x" srcdoc="<p>hi</p>"></iframe>',
            ],
            'upper case tag and attribute' => [
                '<IFRAME SRC="https://www.youtube.com/embed/x" WIDTH="300"></IFRAME>',
                '<iframe data-cf-block="iframe" data-service="service123" hidden data-cf-src="https://www.youtube.com/embed/x" WIDTH="300"></IFRAME>',
            ],
        ];
    }

    #[Test]
    #[DataProvider('iframeVariants')]
    public function replaceIframesIsRobustAgainstAttributeOrderAndQuotes(string $html, string $expected): void
    {
        self::assertSame('<p>x</p>' . $expected, $this->renderUtility->replaceIframes('<p>x</p>' . $html, self::SWITCH_ON, ["uid" => 1]));
    }

    #[Test]
    public function replaceIframesLeavesIframesWithoutSrcOrAlreadyBlockedAlone(): void
    {
        $html = '<p>x</p><iframe title="empty"></iframe><iframe src=""></iframe>'
            . '<iframe data-cf-block="iframe" data-service="youtube" hidden data-cf-src="https://www.youtube.com/embed/x"></iframe>';

        self::assertSame($html, $this->renderUtility->replaceIframes($html, self::SWITCH_ON, ["uid" => 1]));
    }

    #[Test]
    public function replaceIframesBlocksEveryCopyOfTheSameIframe(): void
    {
        $iframe = '<iframe src="https://www.youtube.com/embed/x"></iframe>';

        $result = $this->renderUtility->replaceIframes('<p>x</p>' . $iframe . '<p>y</p>' . $iframe, self::SWITCH_ON, ["uid" => 1]);

        self::assertSame(2, substr_count($result, '<iframe data-cf-block="iframe" data-service="service123" hidden data-cf-src="https://www.youtube.com/embed/x"></iframe>'));
    }

    #[Test]
    public function replaceIframesClassifiesTheDecodedSourceAndEscapesTheServiceIdentifier(): void
    {
        $eventDispatcher = $this->createStub(EventDispatcherInterface::class);
        $renderUtility = $this->getMockBuilder(RenderUtility::class)
            ->setConstructorArgs([$eventDispatcher, $this->createStub(ViewFactoryInterface::class)])
            ->onlyMethods(['classifyContent'])
            ->getMock();
        $renderUtility->expects(self::once())
            ->method('classifyContent')
            ->with('https://www.youtube.com/embed/x?a=1&b=2', ["uid" => 1])
            ->willReturn('you"tube');

        $result = $renderUtility->replaceIframes('<p>x</p><iframe src="https://www.youtube.com/embed/x?a=1&amp;b=2"></iframe>', self::SWITCH_ON, ["uid" => 1]);

        self::assertStringContainsString('data-service="you&quot;tube"', $result);
    }

    #[Test]
    public function replaceIframesLeavesAnIframeOfNoKnownServiceWithoutScriptBlocking(): void
    {
        $eventDispatcher = $this->createStub(EventDispatcherInterface::class);
        $renderUtility = $this->getMockBuilder(RenderUtility::class)
            ->setConstructorArgs([$eventDispatcher, $this->createStub(ViewFactoryInterface::class)])
            ->onlyMethods(['classifyContent'])
            ->getMock();
        $renderUtility->method('classifyContent')->willReturn(false);

        $html = '<p>x</p><iframe src="https://example.org/embed"></iframe>';

        self::assertSame($html, $renderUtility->replaceIframes($html, self::SWITCH_ON, ["uid" => 1]));
    }

}
