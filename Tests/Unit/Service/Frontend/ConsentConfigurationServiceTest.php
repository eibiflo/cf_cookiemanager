<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Frontend;

use CodingFreaks\CfCookiemanager\Domain\Model\CookieCartegories;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieService;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieCartegoriesRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieFrontendRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieServiceRepository;
use CodingFreaks\CfCookiemanager\Service\Frontend\ConsentConfigurationService;
use CodingFreaks\CfCookiemanager\Service\VariableReplacerService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use TYPO3\CMS\Extbase\Persistence\ObjectStorage;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

#[AllowMockObjectsWithoutExpectations]
final class ConsentConfigurationServiceTest extends UnitTestCase
{
    private function subject(CookieService ...$services): ConsentConfigurationService
    {
        $storage = new ObjectStorage();
        foreach ($services as $service) {
            $storage->attach($service);
        }
        $category = new CookieCartegories();
        $category->setIdentifier('security');
        $category->setCookieServices($storage);

        $categories = $this->createMock(CookieCartegoriesRepository::class);
        $categories->method('getAllCategories')->willReturn([$category]);

        return new ConsentConfigurationService(
            $this->createMock(CookieFrontendRepository::class),
            $categories,
            $this->createMock(CookieServiceRepository::class),
            new VariableReplacerService(),
            new NullLogger(),
        );
    }

    private function service(string $identifier, string $optIn, string $optOut = ''): CookieService
    {
        $service = new CookieService();
        $service->setIdentifier($identifier);
        $service->setOptInCode($optIn);
        $service->setOptOutCode($optOut);

        return $service;
    }

    /**
     * The opt-in code of reCAPTCHA in the catalogue up to 2.2 threw when its script was not there
     * yet, and nothing after it ran: no other service, no reload after a withdrawal.
     */
    #[Test]
    public function theCodeOfEachServiceRunsInItsOwnTryBlock(): void
    {
        $script = $this->subject(
            $this->service('googlerecaptcha', "grecaptcha.render('recaptcha-container');", 'stopFirst();'),
            $this->service('youtube', 'startSecond(); // a comment at the end'),
        )->buildOptInConfiguration([1], 0);

        $blocks = array_values(array_filter(preg_split('/\n  try\{/', $script)));
        self::assertCount(2, $blocks);

        foreach ([['googlerecaptcha', 'grecaptcha.render'], ['youtube', 'startSecond();']] as $index => [$identifier, $code]) {
            self::assertStringContainsString($code, $blocks[$index]);
            self::assertMatchesRegularExpression(
                '/\n  \}\n  \}catch\(cf_error\)\{ console\.error\(\'CookieConsent: error in the code of service ' . $identifier . '\', cf_error\); \}$/',
                $blocks[$index]
            );
        }
        self::assertStringContainsString('stopFirst();', $blocks[0]);
    }
}
