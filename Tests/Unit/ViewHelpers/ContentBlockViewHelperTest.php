<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\ViewHelpers;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use TYPO3Fluid\Fluid\View\TemplateView;

/**
 * Rendered through Fluid itself, with the namespace cf as the extension registers it
 * (Configuration/Fluid/Namespaces.php, ext_localconf.php before TYPO3 14.1).
 */
final class ContentBlockViewHelperTest extends UnitTestCase
{
    /**
     * @param array<string, mixed> $variables
     */
    private function render(string $template, array $variables = []): string
    {
        $view = new TemplateView();
        $view->assignMultiple($variables);
        $context = $view->getRenderingContext();
        $namespaces = require __DIR__ . '/../../../Configuration/Fluid/Namespaces.php';
        foreach ($namespaces as $prefix => $phpNamespaces) {
            foreach ($phpNamespaces as $phpNamespace) {
                $context->getViewHelperResolver()->addNamespace($prefix, $phpNamespace);
            }
        }
        $context->getTemplatePaths()->setTemplateSource($template);

        return (string)$view->render();
    }

    #[Test]
    public function writesOnlyTheMarkupOfTheIntegratorContract(): void
    {
        self::assertSame(
            '<div data-cf-block="content" data-service="googlemaps"><iframe src="https://www.google.com/maps/embed?pb=1"></iframe></div>',
            $this->render('<cf:contentBlock service="googlemaps"><iframe src="https://www.google.com/maps/embed?pb=1"></iframe></cf:contentBlock>')
        );
    }

    #[Test]
    public function takesATagNameAndFurtherAttributesAndEscapesTheService(): void
    {
        self::assertSame(
            '<section class="contact" data-cf-block="content" data-service="a&quot;b">x</section>',
            $this->render('<cf:contentBlock service="{service}" tag="section" class="contact">x</cf:contentBlock>', ['service' => 'a"b'])
        );
    }

    #[Test]
    public function blockedClassBecomesTheDataAttribute(): void
    {
        self::assertSame(
            '<div data-cf-block="content" data-service="googlerecaptcha" data-cf-blocked-class="consent-pending">x</div>',
            $this->render('<cf:contentBlock service="googlerecaptcha" blockedClass="consent-pending">x</cf:contentBlock>')
        );
    }

    #[Test]
    public function anEmptyContentStillGetsAClosingTag(): void
    {
        self::assertSame(
            '<div data-cf-block="content" data-service="x"></div>',
            $this->render('<cf:contentBlock service="x"></cf:contentBlock>')
        );
    }

    #[Test]
    public function aTagThatCannotWrapContentIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1796030401);

        $this->render('<cf:contentBlock service="x" tag="script">x</cf:contentBlock>');
    }

    #[Test]
    public function theNamespaceFileRegistersCf(): void
    {
        self::assertSame(
            ['cf' => ['CodingFreaks\\CfCookiemanager\\ViewHelpers']],
            require __DIR__ . '/../../../Configuration/Fluid/Namespaces.php'
        );
    }
}
