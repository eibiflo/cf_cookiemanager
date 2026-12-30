<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Service\Frontend;

use CodingFreaks\CfCookiemanager\Domain\Model\CookieService;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieCartegoriesRepository;
use CodingFreaks\CfCookiemanager\Utility\AssetFileUtility;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Builds the one script that has to run before the visitor's choice: the Consent Mode v2
 * default (ConsentModeService, only when switched on) and the vendor placeholders.
 *
 * Some vendor scripts are called by other page code while the banner still holds
 * the vendor script back. Contact Form 7 and similar form plugins call
 * grecaptcha.ready() on page load, throw while api.js is blocked, and the form can
 * never be sent, not even after consent. The vendor documents a placeholder for
 * that case. It comes from the platform catalogue as pre_consent_code, is stored
 * per service and must never load or send anything.
 *
 * Which services: the same ones the banner switches, see
 * ConsentConfigurationService::buildOptInConfiguration(): every service assigned to
 * a category of the storage, category order, then service order. The placeholder
 * is printed for each of them unconditionally. The page is cached for all
 * visitors, so there is no "already accepted" filter here. Each placeholder checks
 * itself (typeof grecaptcha === 'undefined'), the real script replaces it once it
 * is loaded.
 *
 * Each part sits in its own try { } catch (e) {}, so a broken one stops neither
 * the next one nor the banner.
 *
 * The script goes into a file under typo3temp/assets/ and not inline: an inline
 * script needs a CSP nonce or hash, and a cached page would carry it for every
 * visitor. The file name carries the language and the storage, like the
 * cookieconfig file of CookieFrontendController::listAction().
 */
final class BeforeChoiceService
{
    /**
     * Directory of the generated file, relative to the public path.
     */
    public const ASSET_DIRECTORY = 'typo3temp/assets/';

    public function __construct(
        private readonly CookieCartegoriesRepository $cookieCartegoriesRepository,
        private readonly ConsentModeService $consentModeService,
    ) {}

    /**
     * Every part of the script before the choice, in the order it has to run, each one wrapped.
     *
     * The Consent Mode v2 default comes first, ahead of the vendor placeholders: Google tags
     * read the default when they start (ConsentModeService). It is there only when the site
     * switched Consent Mode on.
     *
     * @param array<int> $storages Storage page IDs
     * @param int $langId Language ID
     * @param array<string, mixed> $frontendConfig ExtensionConfigurationService::getAll() of the site
     * @return list<string> The wrapped parts, empty when nothing has to run before the choice
     */
    public function buildParts(array $storages, int $langId, array $frontendConfig = []): array
    {
        $parts = [];

        $consentModeDefault = $this->consentModeService->buildDefaultScript($storages, $langId, $frontendConfig);
        if ($consentModeDefault !== '') {
            $parts[] = $this->wrapPart($consentModeDefault);
        }

        foreach ($this->collectVendorPlaceholders($storages, $langId) as $code) {
            $parts[] = $this->wrapPart($code);
        }

        return $parts;
    }

    /**
     * The complete script before the choice, or '' when no part has to run.
     *
     * @param array<int> $storages Storage page IDs
     * @param int $langId Language ID
     * @param array<string, mixed> $frontendConfig ExtensionConfigurationService::getAll() of the site
     */
    public function buildScript(array $storages, int $langId, array $frontendConfig = []): string
    {
        return implode("\n", $this->buildParts($storages, $langId, $frontendConfig));
    }

    /**
     * Write the script before the choice to its file and return the path to include.
     *
     * Returns null when no part has to run: then there is no file and no tag. A file left over
     * from an earlier state (the last placeholder was removed) is deleted. The file is only
     * rewritten when its content changed.
     *
     * @param array<int> $storages Storage page IDs
     * @param int $langId Language ID
     * @param array<string, mixed> $frontendConfig ExtensionConfigurationService::getAll() of the site
     * @return string|null The path relative to the public path, or null
     */
    public function publish(array $storages, int $langId, array $frontendConfig = []): ?string
    {
        $script = $this->buildScript($storages, $langId, $frontendConfig);
        $relativePath = self::ASSET_DIRECTORY . $this->buildFileName($storages, $langId);
        $absolutePath = Environment::getPublicPath() . '/' . $relativePath;

        if ($script === '') {
            if (is_file($absolutePath)) {
                unlink($absolutePath);
            }
            return null;
        }

        return AssetFileUtility::write($absolutePath, $script) ? $relativePath : null;
    }

    /**
     * File name per language and storage.
     *
     * @param array<int> $storages Storage page IDs
     * @param int $langId Language ID
     */
    public function buildFileName(array $storages, int $langId): string
    {
        return 'cfbeforechoice' . $langId . md5((string)json_encode($storages)) . '.js';
    }

    /**
     * Wrap one part so an error in it stays inside it.
     */
    public function wrapPart(string $code): string
    {
        return "try {\n" . $code . "\n} catch (e) {}";
    }

    /**
     * The placeholder code of every service in a banner category, each service once.
     *
     * @param array<int> $storages Storage page IDs
     * @param int $langId Language ID
     * @return list<string>
     */
    private function collectVendorPlaceholders(array $storages, int $langId): array
    {
        $placeholders = [];

        foreach ($this->cookieCartegoriesRepository->getAllCategories($storages, $langId) as $category) {
            foreach ($category->getCookieServices() as $service) {
                if (!$service instanceof CookieService) {
                    continue;
                }

                $code = trim((string)$service->getPreConsentCode());
                // A service in two categories is printed once
                if ($code !== '' && !isset($placeholders[$service->getIdentifier()])) {
                    $placeholders[$service->getIdentifier()] = $code;
                }
            }
        }

        return array_values($placeholders);
    }
}
