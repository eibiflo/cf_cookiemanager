<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Service\Config;

use CodingFreaks\CfCookiemanager\Domain\Model\CookieFrontend;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieFrontendRepository;
use CodingFreaks\CfCookiemanager\Service\Frontend\ConsentConfigurationService;
use CodingFreaks\CfCookiemanager\Service\Frontend\ConsentModeService;
use CodingFreaks\CfCookiemanager\Service\Frontend\ExternalScriptService;
use CodingFreaks\CfCookiemanager\Service\Frontend\IframeManagerService;
use CodingFreaks\CfCookiemanager\Service\Frontend\TrackingService;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\LinkHandling\LinkService;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Extbase\Utility\DebuggerUtility;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;

/**
 * Service for building the complete cookie consent configuration.
 *
 * Orchestrates all frontend services to generate the final JavaScript configuration.
 *
 * Extracted from:
 * - CookieFrontendRepository::getRenderedConfig()
 * - CookieFrontendRepository::basisconfig()
 */
final class ConfigurationBuilderService
{
    /**
     * Static, parameter-free URL used by the optional "Cookie-Banner by CodingFreaks"
     * notice. The banner renders before consent is given, so nothing here may ever be
     * requested by the browser - this string is rendered as an href and nothing else.
     */
    private const BRANDING_URL = 'https://coding-freaks.com/?ref=cf_cookiemanager';

    private const BRANDING_LABEL_KEY = 'LLL:EXT:cf_cookiemanager/Resources/Private/Language/locallang.xlf:branding.poweredBy';

    public function __construct(
        private readonly CookieFrontendRepository $cookieFrontendRepository,
        private readonly ConsentConfigurationService $consentConfigurationService,
        private readonly IframeManagerService $iframeManagerService,
        private readonly ExternalScriptService $externalScriptService,
        private readonly TrackingService $trackingService,
        private readonly ExtensionConfigurationService $configService,
        private readonly AssetCollector $assetCollector,
        private readonly LoggerInterface $logger,
        private readonly LinkService $linkService,
        private readonly ConsentModeService $consentModeService,
    ) {}

    /**
     * Build the complete cookie consent JavaScript configuration.
     *
     * @param ServerRequestInterface $request The current request
     * @param int $langId Language ID
     * @param bool $inline Whether to wrap in window.load event
     * @param array $storages Storage page IDs
     * @param string $trackingUrl Tracking endpoint URL
     * @param array $extensionConfig Extension configuration (CONFIGURATION_TYPE_FRAMEWORK)
     * @return string The complete JavaScript configuration
     */
    public function buildConfiguration(
        ServerRequestInterface $request,
        int $langId,
        bool $inline,
        array $storages,
        string $trackingUrl,
        array $extensionConfig
    ): string {
        // Register external scripts
        $this->externalScriptService->collectAndRegisterScripts($storages, $langId);

        // Build configuration
        $config = $this->buildConfigurationScript($request, $langId, $storages, $trackingUrl, $extensionConfig);

        // Wrap in window.load if inline
        if ($inline) {
            $config = "window.addEventListener('load', function() { {$config} }, false);";
        }

        return $config;
    }

    /**
     * Build the core configuration script.
     */
    private function buildConfigurationScript(
        ServerRequestInterface $request,
        int $langId,
        array $storages,
        string $trackingUrl,
        array $extensionConfig
    ): string {
        $config = 'var cc;';

        // Add modal templates
        $config .= $this->buildTemplateVariables($extensionConfig);

        // Initialize manager variable
        $config .= 'var manager;';

        // Build basis configuration
        $config .= 'var cf_cookieconfig = ' . $this->buildBasisConfiguration($request, $langId, $storages) . ';';

        // Add language configuration
        $config .= 'cf_cookieconfig.languages = ' . $this->consentConfigurationService->buildLanguageConfiguration($langId, $storages) . ';';

        // Initialize IframeManager
        $iframeConfig = $this->iframeManagerService->buildConfiguration(
            $storages,
            $langId,
            $extensionConfig,
            $request,
            $this->buildContentBlockerTexts($langId, $storages)
        );
        $config .= 'manager = iframemanager(); ' . $iframeConfig . ' ';

        // Add onAccept and onChange callbacks
        $config .= $this->buildConsentCallbacks($storages, $langId, $this->getFrontendConfig($request));

        // Add tracking callback if enabled
        $config .= $this->buildTrackingCallback($extensionConfig, $trackingUrl);

        // Initialize cookie consent, the content blocker needs the banner API before cc.run()
        $config .= 'cc = initCookieConsent();';
        $config .= "if (manager && typeof manager.setConsent === 'function') { manager.setConsent(cc); }";
        $config .= 'cc.run(cf_cookieconfig);';

        return $config;
    }

    /**
     * Build the callbacks of the banner: onBeforeScripts, then onAccept and onChange with the
     * opt-in and opt-out code of every service.
     *
     * consent.js calls onBeforeScripts right before it revives the page scripts
     * (type="text/plain" with data-service), on every page view with a valid choice and whenever
     * a choice is stored. Both onAccept and onChange run after those scripts. The order is
     * therefore: Consent Mode update, content blocker sync, page scripts, opt-in code. So neither
     * a Google tag in the page HTML nor a service's opt-in code runs ahead of the signal, and a
     * widget script finds its frame released. The update is sent once per page view or choice,
     * only here: every onAccept and onChange is preceded by exactly one onBeforeScripts.
     *
     * The return value of the content blocker sync tells consent.js to reload the page after a
     * released content block was withdrawn. A withdrawn iframe is blocked again
     * in place, without reload, as in the banner library.
     *
     * @param array<int> $storages Storage page IDs
     * @param int $langId Language ID
     * @param array<string, mixed> $frontendConfig ExtensionConfigurationService::getAll() of the site
     */
    public function buildConsentCallbacks(array $storages, int $langId, array $frontendConfig): string
    {
        $optInConfig = $this->consentConfigurationService->buildOptInConfiguration($storages, $langId);
        $config = '';
        $beforeScripts = '';

        $consentModeUpdate = $this->consentModeService->buildUpdateFunction($storages, $langId, $frontendConfig);
        if ($consentModeUpdate !== '') {
            $config .= 'var cf_consent_mode_update = ' . $consentModeUpdate . ';';
            $beforeScripts .= ' cf_consent_mode_update();';
        }

        $beforeScripts .= " return !!(manager && typeof manager.syncContentBlocks === 'function' && manager.syncContentBlocks(cookie));";
        $config .= 'cf_cookieconfig.onBeforeScripts = function(cookie){' . $beforeScripts . ' };';
        $config .= 'cf_cookieconfig.onAccept = function(){ ' . $optInConfig . ' };';
        $config .= 'cf_cookieconfig.onChange = function(cookie, changed_preferences){ ' . $optInConfig . ' };';

        return $config;
    }

    /**
     * The visitor texts of the content blocker placeholder from the frontend record of the
     * language. A missing or empty text stays empty: iframemanager.js falls back to the English
     * default of the banner library then.
     *
     * @param array<int> $storages Storage page IDs
     * @return array{loadBtn: string, details: string, withdrawal: string}
     */
    public function buildContentBlockerTexts(int $langId, array $storages): array
    {
        $frontendSettings = $this->cookieFrontendRepository->getFrontendBySysLanguage($langId, $storages);
        $frontend = $frontendSettings[0] ?? null;

        if (!$frontend instanceof CookieFrontend) {
            return ['loadBtn' => '', 'details' => '', 'withdrawal' => ''];
        }

        return [
            'loadBtn' => trim((string)$frontend->getContentBlockerLoadBtn()),
            'details' => trim((string)$frontend->getContentBlockerDetails()),
            'withdrawal' => trim((string)$frontend->getContentBlockerWithdrawal()),
        ];
    }

    /**
     * Build the basis configuration object.
     */
    public function buildBasisConfiguration(ServerRequestInterface $request, int $langId, array $storages): string
    {
        // Get frontend configuration using the ExtensionConfigurationService
        $frontendConfig = $this->getFrontendConfig($request);
        $frontendSettings = $this->cookieFrontendRepository->getFrontendBySysLanguage($langId, $storages);

        $config = [
            'current_lang' => (string)$langId,
            'autoclear_cookies' => true,
            'cookie_name' => $this->getConfigValue($frontendConfig, 'cookie_name', 'cf_cookie'),
            'revision' => $this->getConfigValue($frontendConfig, 'revision_version', 1),
            'cookie_expiration' => $this->getConfigValue($frontendConfig, 'cookie_expiration', 365),
            'cookie_path' => $this->getConfigValue($frontendConfig, 'cookie_path', '/'),
            'hide_from_bots' => (bool)$this->getConfigValue($frontendConfig, 'hide_from_bots', false),
            'page_scripts' => true,
            'autorun' => (bool)$this->getConfigValue($frontendConfig, 'autorun_consent', false),
            'force_consent' => (bool)$this->getConfigValue($frontendConfig, 'force_consent', false),
        ];

        // Optional branding notice. Defaults to true so installations that never set the
        // constant keep showing it; an explicit "0" switches it off without any code change.
        $config['show_branding'] = (bool)$this->getConfigValue($frontendConfig, 'show_branding', true);
        if ($config['show_branding']) {
            $config['branding_label'] = $this->getBrandingLabel();
            $config['branding_url'] = self::BRANDING_URL;
        }

        // Add GUI options from frontend settings
        if (!empty($frontendSettings[0])) {
            $frontend = $frontendSettings[0];
            $config['gui_options'] = [
                'consent_modal' => [
                    'layout' => $frontend->getLayoutConsentModal(),
                    'position' => $frontend->getPositionConsentModal(),
                    'transition' => $frontend->getTransitionConsentModal(),
                ],
                'settings_modal' => [
                    'layout' => $frontend->getLayoutSettings(),
                    'position' => $frontend->getPositionSettings(),
                    'transition' => $frontend->getTransitionSettings(),
                ],
            ];

            if ($frontendConfig['no_autorun_on_legal'] ?? false) {
                $config['autorun'] = $this->setFalseIfLegalPage($request, $frontend, $config['autorun']);
            }
        }

        // Add cookie domain if set
        $cookieDomain = $this->getConfigValue($frontendConfig, 'cookie_domain', '');
        if (!empty($cookieDomain)) {
            $config['cookie_domain'] = $cookieDomain;
        }

        // Convert to JS object notation
        $jsonConfig = json_encode($config, JSON_FORCE_OBJECT);
        return preg_replace('/"(\w+)":/', '$1:', $jsonConfig);
    }

    /**
     * Resolve the branding label, falling back to the literal brand name.
     *
     * Deliberately defensive: this label is cosmetic, but it is resolved while building
     * the consent configuration. If a translation lookup ever failed here (a broken
     * deployment, a missing language context) an uncaught error would take the entire
     * cookie banner down with it, which would leave the site without consent handling.
     * A missing label is an acceptable degradation; a missing banner is not.
     */
    private function getBrandingLabel(): string
    {
        $fallback = 'Cookie-Banner by CodingFreaks';

        try {
            $label = LocalizationUtility::translate(self::BRANDING_LABEL_KEY);
        } catch (\Throwable $e) {
            $this->logger->warning('Could not resolve the branding label, using the default', ['error' => $e->getMessage()]);
            return $fallback;
        }

        return !empty($label) ? $label : $fallback;
    }

    /**
     * Build template variable declarations.
     */
    private function buildTemplateVariables(array $extensionConfig): string
    {
        $config = '';
        $templates = [
            'cf_consentmodal_template' => 'CF_CONSENTMODAL_TEMPLATE',
            'cf_settingsmodal_template' => 'CF_SETTINGSMODAL_TEMPLATE',
            'cf_settingsmodal_category_template' => 'CF_SETTINGSMODAL_CATEGORY_TEMPLATE',
        ];

        foreach ($templates as $configKey => $jsVar) {
            if (!empty($extensionConfig['frontend'][$configKey])) {
                $templatePath = ExtensionManagementUtility::resolvePackagePath($extensionConfig['frontend'][$configKey]);

                if (file_exists($templatePath)) {
                    $templateContent = file_get_contents($templatePath);
                    $config .= "var {$jsVar} = `{$templateContent}`;";
                }
            }
        }

        return $config;
    }

    /**
     * Build tracking callback if enabled.
     *
     * consent.js calls onConsent whenever it stores a choice: "first" for the first choice in the
     * banner, "change" for a changed one, "load" for the click on "Load" in a content blocker
     * placeholder. Each is one row in the local consent log, nothing leaves
     * the site.
     */
    public function buildTrackingCallback(array $extensionConfig, string $trackingUrl): string
    {
        $trackingEnabled = !empty($extensionConfig['frontend']['tracking_enabled'])
            && (int)$extensionConfig['frontend']['tracking_enabled'] === 1;

        if (!$trackingEnabled) {
            return '';
        }

        $obfuscate = !empty($extensionConfig['frontend']['tracking_obfuscate'])
            && (int)$extensionConfig['frontend']['tracking_obfuscate'] === 1;

        $trackingJs = $this->trackingService->generateTrackingScript($trackingUrl, $obfuscate);

        return "cf_cookieconfig.onConsent = function(consent_event, user_preferences, cookie){ {$trackingJs} };";
    }

    /**
     * Get frontend configuration using the ExtensionConfigurationService.
     */
    private function getFrontendConfig(ServerRequestInterface $request): array
    {
        try {
            /** @var Site|null $site */
            $site = $request->getAttribute('site');
            if ($site === null) {
                return [];
            }

            return $this->configService->getAll($site->getRootPageId());
        } catch (\Exception $e) {
            $this->logger->warning('Could not load frontend configuration', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Get a configuration value with fallback.
     */
    private function getConfigValue(array $config, string $key, mixed $default): mixed
    {
        if (!isset($config[$key])) {
            return $default;
        }

        $value = $config[$key];

        // Handle boolean conversion
        if (is_bool($default)) {
            return (bool)$value;
        }

        // Handle integer conversion
        if (is_int($default)) {
            return (int)$value;
        }

        return $value;
    }

    /**
     * Returns false if the current page is a configured legal page (impress or data policy).
     * If not links are set, or pageUids can not be resolved the default value is returned.
     */
    private function setFalseIfLegalPage(ServerRequestInterface $request, CookieFrontend $frontendSettings, bool $defaultValue): bool
    {
        $currentPageUid = $request->getAttribute('routing')?->getPageId();
        if (!is_int($currentPageUid)) {
            return $defaultValue;
        }

        try {
            $impressLinkPageId = $this->linkService->resolveByStringRepresentation($frontendSettings->getImpressLink())['pageuid'] ?? null;
            if (is_int($impressLinkPageId) && $currentPageUid === $impressLinkPageId) {
                return false;
            }
        } catch (\Exception $e) {
            // not set or invalid syntax -> ignore
        }

        try {
            $dataPolicyLinkPageId = $this->linkService->resolveByStringRepresentation($frontendSettings->getDataPolicyLink())['pageuid'] ?? null;
            if (is_int($dataPolicyLinkPageId) && $currentPageUid === $dataPolicyLinkPageId) {
                return false;
            }
        } catch (\Exception $e) {
            // not set or invalid syntax -> ignore
        }

        return $defaultValue;
    }
}
