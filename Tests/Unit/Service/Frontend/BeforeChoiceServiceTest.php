<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service\Frontend;

use CodingFreaks\CfCookiemanager\Domain\Model\CookieCartegories;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieService;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieCartegoriesRepository;
use CodingFreaks\CfCookiemanager\Service\Frontend\BeforeChoiceService;
use CodingFreaks\CfCookiemanager\Service\Frontend\ConsentModeService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Extbase\Persistence\ObjectStorage;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

#[AllowMockObjectsWithoutExpectations]
final class BeforeChoiceServiceTest extends UnitTestCase
{
    private const RECAPTCHA_STUB = "if(typeof grecaptcha === 'undefined') {  grecaptcha = {    ready: function(cb) {      const c = '___grecaptcha_cfg';      window[c] = window[c] || {};      (window[c]['fns'] = window[c]['fns'] || []).push(cb);    }  };}";

    /**
     * @param list<CookieCartegories> $categories
     */
    private function subjectWithCategories(array $categories, ?array $expectedStorages = null, ?int $expectedLanguage = null): BeforeChoiceService
    {
        $repository = $this->createMock(CookieCartegoriesRepository::class);
        $method = $repository->method('getAllCategories');
        if ($expectedStorages !== null) {
            $method->with($expectedStorages, $expectedLanguage);
        }
        $method->willReturn($categories);

        return new BeforeChoiceService($repository, new ConsentModeService($repository));
    }

    private function service(string $identifier, string $preConsentCode): CookieService
    {
        $service = new CookieService();
        $service->setIdentifier($identifier);
        $service->setPreConsentCode($preConsentCode);

        return $service;
    }

    private function category(string $identifier, CookieService ...$services): CookieCartegories
    {
        $storage = new ObjectStorage();
        foreach ($services as $service) {
            $storage->attach($service);
        }

        $category = new CookieCartegories();
        $category->setIdentifier($identifier);
        $category->setCookieServices($storage);

        return $category;
    }

    #[Test]
    public function buildScriptIsEmptyWhenNoServiceInACategoryHasAStub(): void
    {
        $subject = $this->subjectWithCategories([
            $this->category('functional', $this->service('youtube', ''), $this->service('vimeo', "  \n ")),
            $this->category('marketing'),
        ]);

        self::assertSame([], $subject->buildParts([1], 0));
        self::assertSame('', $subject->buildScript([1], 0));
    }

    #[Test]
    public function buildScriptWrapsEachStubInItsOwnTryCatch(): void
    {
        $subject = $this->subjectWithCategories([
            $this->category('functional', $this->service('googlerecaptcha', self::RECAPTCHA_STUB)),
            $this->category('marketing', $this->service('vendorb', 'window.b = 1;')),
        ]);

        self::assertSame(
            "try {\n" . self::RECAPTCHA_STUB . "\n} catch (e) {}\ntry {\nwindow.b = 1;\n} catch (e) {}",
            $subject->buildScript([1], 0)
        );
    }

    #[Test]
    public function buildPartsKeepsCategoryThenServiceOrderAndPrintsAServiceInTwoCategoriesOnce(): void
    {
        $recaptcha = $this->service('googlerecaptcha', 'window.a = 1;');
        $subject = $this->subjectWithCategories([
            $this->category('functional', $recaptcha, $this->service('vendorb', 'window.b = 1;')),
            $this->category('marketing', $this->service('vendorc', 'window.c = 1;'), $recaptcha),
        ]);

        self::assertSame(
            [
                "try {\nwindow.a = 1;\n} catch (e) {}",
                "try {\nwindow.b = 1;\n} catch (e) {}",
                "try {\nwindow.c = 1;\n} catch (e) {}",
            ],
            $subject->buildParts([1], 0)
        );
    }

    #[Test]
    public function buildPartsAsksForTheStorageAndLanguageOfThePage(): void
    {
        $subject = $this->subjectWithCategories(
            [$this->category('functional', $this->service('googlerecaptcha', 'window.a = 1;'))],
            [12],
            3
        );

        self::assertCount(1, $subject->buildParts([12], 3));
    }

    #[Test]
    public function buildFileNameCarriesLanguageAndStorage(): void
    {
        $subject = $this->subjectWithCategories([]);

        self::assertSame('cfbeforechoice2' . md5('[5]') . '.js', $subject->buildFileName([5], 2));
        self::assertNotSame($subject->buildFileName([5], 0), $subject->buildFileName([5], 1));
        self::assertNotSame($subject->buildFileName([5], 0), $subject->buildFileName([6], 0));
    }

    #[Test]
    public function publishWritesTheFileAndReturnsItsPath(): void
    {
        $storages = [987654];
        $subject = $this->subjectWithCategories([
            $this->category('functional', $this->service('googlerecaptcha', self::RECAPTCHA_STUB)),
        ]);
        $absolutePath = Environment::getPublicPath() . '/' . BeforeChoiceService::ASSET_DIRECTORY . $subject->buildFileName($storages, 0);
        $this->testFilesToDelete[] = $absolutePath;

        $path = $subject->publish($storages, 0);

        self::assertSame(BeforeChoiceService::ASSET_DIRECTORY . $subject->buildFileName($storages, 0), $path);
        self::assertFileExists($absolutePath);
        self::assertSame($subject->buildScript($storages, 0), rtrim((string)file_get_contents($absolutePath)));
    }

    #[Test]
    public function publishReturnsNullAndRemovesAnOldFileWhenThereIsNoStub(): void
    {
        $storages = [987655];
        $subject = $this->subjectWithCategories([$this->category('functional', $this->service('youtube', ''))]);
        $absolutePath = Environment::getPublicPath() . '/' . BeforeChoiceService::ASSET_DIRECTORY . $subject->buildFileName($storages, 0);
        @mkdir(dirname($absolutePath), 0777, true);
        file_put_contents($absolutePath, "try {\nwindow.old = 1;\n} catch (e) {}");

        self::assertNull($subject->publish($storages, 0));
        self::assertFileDoesNotExist($absolutePath);
    }

    #[Test]
    public function consentModeSwitchedOffAddsNoPart(): void
    {
        $subject = $this->subjectWithCategories([
            $this->category('analytics', $this->service('googleanalytics', '')),
        ]);

        self::assertSame([], $subject->buildParts([1], 0, ['consent_mode_enabled' => false]));
    }

    #[Test]
    public function consentModeDefaultIsTheFirstPartAheadOfTheVendorPlaceholders(): void
    {
        $subject = $this->subjectWithCategories([
            $this->category('security', $this->service('googlerecaptcha', 'window.a = 1;')),
            $this->category('analytics', $this->service('googleanalytics', '')),
        ]);

        $parts = $subject->buildParts([1], 0, ['consent_mode_enabled' => true]);

        self::assertCount(2, $parts);
        self::assertStringStartsWith("try {\n/*\n * Consent Mode v2 default", $parts[0]);
        self::assertStringContainsString("window.gtag('consent', 'default', google);", $parts[0]);
        self::assertStringContainsString('"signalMap":{"googleanalytics":', $parts[0]);
        self::assertStringEndsWith("\n} catch (e) {}", $parts[0]);
        self::assertSame("try {\nwindow.a = 1;\n} catch (e) {}", $parts[1]);
    }

    /**
     * Switched on, the default has to run even when no service carries a placeholder and no
     * service grants a signal: Google tags added by hand still read the denied default.
     */
    #[Test]
    public function consentModeSwitchedOnPublishesTheFileWithoutAnyPlaceholder(): void
    {
        $storages = [987656];
        $subject = $this->subjectWithCategories([$this->category('analytics', $this->service('matomo', ''))]);
        $absolutePath = Environment::getPublicPath() . '/' . BeforeChoiceService::ASSET_DIRECTORY . $subject->buildFileName($storages, 0);

        self::assertNotNull($subject->publish($storages, 0, ['consent_mode_enabled' => true]));
        self::assertStringContainsString("'consent', 'default'", (string)file_get_contents($absolutePath));
        self::assertNull($subject->publish($storages, 0, ['consent_mode_enabled' => false]));
        self::assertFileDoesNotExist($absolutePath);
    }
}
