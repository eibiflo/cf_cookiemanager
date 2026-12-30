<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Service\Frontend;

use CodingFreaks\CfCookiemanager\Domain\Model\CookieCartegories;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieService;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieCartegoriesRepository;

/**
 * Google Consent Mode v2, Basic: the default before the choice and the update after it.
 *
 * Switched on per site with plugin.tx_cfcookiemanager_cookiefrontend.frontend.consent_mode_enabled
 * (off by default). Off, this service adds nothing to the page.
 *
 * ## Which service grants which signal
 *
 * Fixed in code, by service identifier. TYPO3 services carry the catalogue identifiers of the
 * CodingFreaks platform (dataset sync and presets), so the table is the platform's table:
 * {@see self::SIGNAL_GROUP_BY_SERVICE} and {@see self::SIGNALS_BY_GROUP}. Google Tag Manager
 * fires whatever tags its container holds, so it gets the group of the category it sits in
 * ({@see self::SIGNAL_GROUP_BY_CATEGORY}). Any other service gets no signal, also a self-made
 * one and also Matomo: accepting a non-Google analytics tool must never grant Google
 * analytics_storage. That is why the map goes by service and never by category alone.
 *
 * A service in a required category, and a read-only service, gets no signal either: the
 * visitor cannot refuse it, so it would grant a signal nobody chose. The platform skips
 * read-only categories the same way.
 *
 * The consent cookie of the banner holds the accepted service identifiers in `categories`,
 * so the signal map is keyed by service identifier.
 *
 * ## Where it goes
 *
 * The default is the first part of the script before the choice ({@see BeforeChoiceService}):
 * a file, so the CSP needs no nonce and a cached page serves the same file to every visitor.
 * It reads the stored choice itself, so a returning visitor who granted gets the granted
 * default before any Google tag starts. The update runs at the start of onAccept (first
 * choice, and every page view with a valid choice) and onChange, before the opt-in code of
 * the services ({@see \CodingFreaks\CfCookiemanager\Service\Config\ConfigurationBuilderService::buildConsentCallbacks()}).
 *
 * Only Basic: nothing here loads a Google, Microsoft or Clarity script. The services' own
 * opt-in code still decides when a tag loads.
 */
final class ConsentModeService
{
    /**
     * Setting key (without prefix) of the switch.
     */
    public const SETTING_KEY = 'consent_mode_enabled';

    /**
     * Service identifier => signal group. Mirrors the platform's table
     * (Consentmoduslage::SIGNALVORBELEGUNG): Google Analytics and Microsoft Clarity measure,
     * Google Ads, Google Marketing Platform, AdSense and Microsoft UET advertise.
     *
     * @var array<string, string>
     */
    public const SIGNAL_GROUP_BY_SERVICE = [
        'googleanalytics' => 'analytics',
        'clarity' => 'analytics',
        'microsoftadvertising' => 'advertising',
        'doubleclick' => 'advertising',
        'googleadsense' => 'advertising',
        'googleads' => 'advertising',
    ];

    /**
     * The services that get the group of their category instead of a fixed one.
     *
     * @var list<string>
     */
    public const SERVICES_BY_CATEGORY = ['googletagmanager'];

    /**
     * Category identifier => signal group, for {@see self::SERVICES_BY_CATEGORY} only.
     * Mirrors the platform's Consentmoduslage::NACH_KATEGORIE. In any other category Google
     * Tag Manager gets no signal.
     *
     * @var array<string, string>
     */
    public const SIGNAL_GROUP_BY_CATEGORY = [
        'analytics' => 'analytics',
        'advertising' => 'advertising',
    ];

    /**
     * Signal group => the keys it grants per vendor. Mirrors the platform's Signalkarte::GRUPPEN:
     * Microsoft documents no UET key for analytics, Clarity spells its keys with a capital S.
     *
     * @var array<string, array{google: list<string>, clarity: list<string>, uet: list<string>}>
     */
    public const SIGNALS_BY_GROUP = [
        'analytics' => [
            'google' => ['analytics_storage'],
            'clarity' => ['analytics_Storage'],
            'uet' => [],
        ],
        'advertising' => [
            'google' => ['ad_storage', 'ad_user_data', 'ad_personalization'],
            'clarity' => ['ad_Storage'],
            'uet' => ['ad_storage'],
        ],
    ];

    /**
     * Milliseconds Google tags wait for an update after the default, like the platform.
     */
    public const WAIT_FOR_UPDATE = 500;

    /**
     * The two script templates, relative to the extension root.
     */
    private const DEFAULT_TEMPLATE = 'Resources/Private/JavaScript/ConsentModeDefault.js';

    private const UPDATE_TEMPLATE = 'Resources/Private/JavaScript/ConsentModeUpdate.js';

    /**
     * Runtime cache of the signal map per storage and language. The default and the update
     * are built in the same request.
     *
     * @var array<string, array<string, array{google: list<string>, clarity: list<string>, uet: list<string>}>>
     */
    private array $signalMapCache = [];

    public function __construct(
        private readonly CookieCartegoriesRepository $cookieCartegoriesRepository,
    ) {}

    /**
     * Whether the switch is on in the given frontend configuration (ExtensionConfigurationService::getAll()).
     *
     * @param array<string, mixed> $frontendConfig
     */
    public function isEnabled(array $frontendConfig): bool
    {
        return (bool)($frontendConfig[self::SETTING_KEY] ?? false);
    }

    /**
     * The signal group of one service in one category, or null when it grants no signal.
     */
    public function signalGroupFor(string $serviceIdentifier, string $categoryIdentifier): ?string
    {
        if (isset(self::SIGNAL_GROUP_BY_SERVICE[$serviceIdentifier])) {
            return self::SIGNAL_GROUP_BY_SERVICE[$serviceIdentifier];
        }

        if (in_array($serviceIdentifier, self::SERVICES_BY_CATEGORY, true)) {
            return self::SIGNAL_GROUP_BY_CATEGORY[$categoryIdentifier] ?? null;
        }

        return null;
    }

    /**
     * Service identifier => the keys it grants per vendor, for every service of the banner that
     * grants a signal. A service in two categories gets the keys of both.
     *
     * @param array<int> $storages Storage page IDs
     * @param int $langId Language ID
     * @return array<string, array{google: list<string>, clarity: list<string>, uet: list<string>}>
     */
    public function buildSignalMap(array $storages, int $langId): array
    {
        $cacheKey = $langId . '|' . json_encode($storages);
        if (isset($this->signalMapCache[$cacheKey])) {
            return $this->signalMapCache[$cacheKey];
        }

        $map = [];

        foreach ($this->cookieCartegoriesRepository->getAllCategories($storages, $langId) as $category) {
            if (!$category instanceof CookieCartegories || (int)$category->getIsRequired() === 1) {
                continue;
            }

            foreach ($category->getCookieServices() as $service) {
                if (!$service instanceof CookieService || (int)$service->getIsReadonly() === 1) {
                    continue;
                }

                $identifier = (string)$service->getIdentifier();
                $group = $this->signalGroupFor($identifier, (string)$category->getIdentifier());
                if ($group === null) {
                    continue;
                }

                $entry = $map[$identifier] ?? ['google' => [], 'clarity' => [], 'uet' => []];
                foreach (self::SIGNALS_BY_GROUP[$group] as $vendor => $keys) {
                    $entry[$vendor] = array_values(array_unique(array_merge($entry[$vendor], $keys)));
                }
                $map[$identifier] = $entry;
            }
        }

        return $this->signalMapCache[$cacheKey] = $map;
    }

    /**
     * The default part of the script before the choice, or '' when the switch is off.
     *
     * Cookie name and revision are read the way ConfigurationBuilderService::buildBasisConfiguration()
     * passes them to the banner, so the default and the banner agree on what a valid choice is.
     *
     * @param array<int> $storages Storage page IDs
     * @param int $langId Language ID
     * @param array<string, mixed> $frontendConfig ExtensionConfigurationService::getAll() of the site
     */
    public function buildDefaultScript(array $storages, int $langId, array $frontendConfig): string
    {
        if (!$this->isEnabled($frontendConfig)) {
            return '';
        }

        $revision = (int)($frontendConfig['revision_version'] ?? 1);

        $config = [
            'cookieName' => (string)($frontendConfig['cookie_name'] ?? 'cf_cookie'),
            // The banner keeps revision 0 for a negative value (consent.js, _setConfig)
            'revision' => $revision > -1 ? $revision : 0,
            'waitForUpdate' => self::WAIT_FOR_UPDATE,
            'signalMap' => $this->signalMapForJson($storages, $langId),
        ];

        return $this->fillTemplate(self::DEFAULT_TEMPLATE, "'{{CONSENT_MODE_CONFIG}}'", $config);
    }

    /**
     * A function expression that sends the update for the current choice, or '' when the switch
     * is off. ConfigurationBuilderService assigns it to a variable and calls it first in onAccept
     * and onChange.
     *
     * @param array<int> $storages Storage page IDs
     * @param int $langId Language ID
     * @param array<string, mixed> $frontendConfig ExtensionConfigurationService::getAll() of the site
     */
    public function buildUpdateFunction(array $storages, int $langId, array $frontendConfig): string
    {
        if (!$this->isEnabled($frontendConfig)) {
            return '';
        }

        return $this->fillTemplate(self::UPDATE_TEMPLATE, "'{{CONSENT_MODE_SIGNAL_MAP}}'", $this->signalMapForJson($storages, $langId));
    }

    /**
     * The signal map as it goes into JSON: an empty map is an object, not an array.
     *
     * @param array<int> $storages
     */
    private function signalMapForJson(array $storages, int $langId): array|\stdClass
    {
        $map = $this->buildSignalMap($storages, $langId);

        return $map === [] ? new \stdClass() : $map;
    }

    private function fillTemplate(string $template, string $placeholder, mixed $data): string
    {
        $path = dirname(__DIR__, 3) . '/' . $template;
        $content = is_file($path) ? (string)file_get_contents($path) : '';
        if ($content === '') {
            return '';
        }

        return str_replace($placeholder, (string)json_encode($data, JSON_UNESCAPED_SLASHES), trim($content));
    }
}
