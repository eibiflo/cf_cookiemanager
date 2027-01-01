<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Service;

use CodingFreaks\CfCookiemanager\Domain\Model\Cookie;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieCartegoriesRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieServiceRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\ScansRepository;
use CodingFreaks\CfCookiemanager\Service\Scan\ScanService;
use CodingFreaks\CfCookiemanager\Service\Sync\ApiClientInterface;
use CodingFreaks\CfCookiemanager\Service\Sync\ConfigSyncService;
use CodingFreaks\CfCookiemanager\Utility\CookieLifetimeUtility;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Extbase\Persistence\Generic\PersistenceManager;
use TYPO3\CMS\Extbase\Utility\DebuggerUtility;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;

/**
 * Service for handling autoconfiguration of cookie services based on scan results.
 * Supports the new scan report format with service classification by source.
 */
class AutoconfigurationService
{
    private const LANG_MODULE = 'LLL:EXT:cf_cookiemanager/Resources/Private/Language/locallang_module.xlf:';

    public function __construct(
        private readonly ScansRepository $scansRepository,
        private readonly PersistenceManager $persistenceManager,
        private readonly CookieCartegoriesRepository $cookieCartegoriesRepository,
        private readonly CookieServiceRepository $cookieServiceRepository,
        private readonly CookieRepository $cookieRepository,
        private readonly ApiClientInterface $apiClientService,
        private readonly ScanService $scanService,
        private readonly ConfigSyncService $configSyncService,
    ) {}

    /**
     * Prepare autoconfiguration data for display.
     * Groups services by source type: user_config, database, unknown.
     *
     * @param string $identifier Scan identifier
     * @param int $storageUID Storage page UID
     * @param int $language Language ID
     * @return array|false Configuration data or false on failure
     */
    public function autoconfigure(string $identifier, int $storageUID, int $language = 0): array|false
    {
        $newConfiguration = [];
        $newConfiguration["categories"] = $this->cookieCartegoriesRepository->getAllCategories([$storageUID], $language);

        $scan = $this->scansRepository->findByIdentCf($identifier);
        $newConfiguration["scan"] = $scan;

        if (empty($scan) || $scan->getStatus() !== "done") {
            return false;
        }

        $provider = $scan->getProvider();
        if (empty($provider)) {
            return false;
        }

        $services = json_decode($provider, true) ?: [];

        // Group services by type
        $importableServices = [];
        $configuredServices = [];
        $unknownServices = [];

        foreach ($services as $service) {
            $serviceIdentifier = $service['identifier'] ?? '';
            if (empty($serviceIdentifier)) {
                continue;
            }

            $source = $service['source'] ?? '';
            $isUnknown = $service['isUnknown'] ?? false;
            $missingInConfig = $service['missingInConfig'] ?? false;

            if ($source === 'unknown' || $isUnknown) {
                $unknownServices[$serviceIdentifier] = $service;
            } elseif ($source === 'user_config') {
                // Check for missing cookies
                $missingCookies = $this->getMissingCookies($service);
                $service['missingCookies'] = $missingCookies;
                $service['hasMissingCookies'] = count($missingCookies) > 0;
                $configuredServices[$serviceIdentifier] = $service;
            } elseif ($source === 'database' && $missingInConfig) {
                $importableServices[$serviceIdentifier] = $service;
            }
        }

        $newConfiguration["importableServices"] = $importableServices;
        $newConfiguration["configuredServices"] = $configuredServices;
        $newConfiguration["unknownServices"] = $unknownServices;

        // Keep services for backward compatibility with template
        $newConfiguration["services"] = $importableServices;

        $this->persistenceManager->persistAll();
        return $newConfiguration;
    }

    /**
     * Import services and cookies from scan results.
     *
     * @param array $arguments Form arguments
     * @param int $storageUID Storage page UID
     * @param int $language Language ID
     * @param array $extensionConfig Extension configuration for API sync
     * @return Sync\SyncResult|null Sync result or null if sync disabled
     */
    public function autoconfigureImport(array $arguments, int $storageUID, int $language = 0, array $extensionConfig = []): ?Sync\SyncResult
    {
        $con = \CodingFreaks\CfCookiemanager\Utility\HelperUtility::getDatabase();
        $scan = $this->scansRepository->findByIdentCf($arguments["identifier"]);

        if (empty($scan)) {
            return null;
        }

        $services = json_decode($scan->getProvider(), true) ?: [];

        foreach ($services as $service) {
            $serviceIdentifier = $service['identifier'] ?? '';
            if (empty($serviceIdentifier)) {
                continue;
            }

            $source = $service['source'] ?? '';
            $importType = $arguments["importType-" . $serviceIdentifier] ?? 'ignore';

            if ($importType === 'ignore') {
                continue;
            }

            // Service Import (only for database source with missingInConfig)
            if ($source === 'database' && ($service['missingInConfig'] ?? false)) {
                $this->importService($service, $arguments, $storageUID, $language, $con);
            }

            // Cookie Import (for both database and user_config sources)
            if ($source === 'database' || $source === 'user_config') {
                $this->importMissingCookies($service, $storageUID, $language);
            }
        }

        // Mark scan as imported to prevent re-import
        $scan->setStatus('imported');
        $this->scansRepository->update($scan);
        $this->persistenceManager->persistAll();

        // Clear persistence session to ensure fresh data is loaded for sync.
        // This is required because raw SQL inserts (MM relations) bypass Extbase's
        // identity map, causing stale cached objects to be used in subsequent queries.
        $this->persistenceManager->clearState();

        // Sync configuration to API after import
        if (!empty($extensionConfig)) {
            return $this->configSyncService->syncConfiguration($storageUID, $language, $extensionConfig);
        }

        return null;
    }

    /**
     * Update scan record with latest data from API.
     *
     * @param string $identifier Scan identifier
     * @param array $cf_extensionTypoScript Extension configuration
     * @return bool Success status
     */
    public function updateScan(string $identifier, array $cf_extensionTypoScript): bool
    {
        $resultArray = $this->apiClientService->fetchFromEndpoint(
            'scan/' . $identifier,
            '',
            $cf_extensionTypoScript['end_point']
        );

        if (empty($resultArray)) {
            return false;
        }

        $report = $resultArray;
        $scan = $this->scansRepository->findByIdentCf($identifier);

        if (empty($scan)) {
            return false;
        }

        $scan->setStatus($report["status"]);

        if (!empty($report["target"])) {
            $scan->setDomain($report["target"]);
        }

        if ($report["status"] === "done" && !empty($report["services"])) {
            // Remove URLs to reduce storage size, keep cookies for import
            $services = $report["services"];
            foreach ($services as $index => $service) {
                unset($services[$index]["urls"]);
            }

            $scan->setProvider(json_encode($services));
            $scan->setUnknownProvider("[]");
            $scan->setCookies("[]");
        }

        $this->scansRepository->update($scan);
        return true;
    }

    /**
     * Handles the autoconfiguration request.
     *
     * @param int $storageUID Storage page UID
     * @param array $configuration Configuration with languageID and arguments
     * @param array $cf_extensionTypoScript Extension configuration
     * @return array Result with newScan, messages, and assignToView
     */
    public function handleAutoConfiguration(int $storageUID, array $configuration, array $cf_extensionTypoScript): array
    {
        $messages = [];
        $assignToView = [];

        $languageID = $configuration["languageID"];
        if ((int)$languageID !== 0) {
            $messages[] = [
                LocalizationUtility::translate(self::LANG_MODULE . 'flash.languageOverlay.message'),
                LocalizationUtility::translate(self::LANG_MODULE . 'flash.languageOverlay.title'),
                ContextualFeedbackSeverity::NOTICE
            ];
        }

        $arguments = $configuration["arguments"];

        // Handle import form submission
        if (isset($arguments['autoconfiguration_form_configuration'])) {
            $syncResult = $this->autoconfigureImport($arguments, $storageUID, intval($languageID), $cf_extensionTypoScript);
            $messages[] = [
                LocalizationUtility::translate(self::LANG_MODULE . 'flash.autoconfigCompleted.message'),
                LocalizationUtility::translate(self::LANG_MODULE . 'flash.autoconfigCompleted.title'),
                ContextualFeedbackSeverity::OK
            ];

            // Show sync result message
            if ($syncResult !== null) {
                $messages[] = $syncResult->isSuccess()
                    ? [
                        LocalizationUtility::translate(self::LANG_MODULE . 'flash.syncComplete.message'),
                        LocalizationUtility::translate(self::LANG_MODULE . 'flash.syncComplete.title'),
                        ContextualFeedbackSeverity::OK,
                    ]
                    : [
                        LocalizationUtility::translate(self::LANG_MODULE . 'flash.syncFailed.message', arguments: [$syncResult->getMessage()]),
                        LocalizationUtility::translate(self::LANG_MODULE . 'flash.syncFailed.title'),
                        ContextualFeedbackSeverity::WARNING,
                    ];
            }
        }

        // Handle autoconfiguration view request
        if (!empty($arguments["autoconfiguration"])) {
            $result = $this->autoconfigure($arguments["identifier"], $storageUID, intval($languageID));
            if ($result !== false) {
                $messages[] = [
                    LocalizationUtility::translate(self::LANG_MODULE . 'flash.overview.message'),
                    LocalizationUtility::translate(self::LANG_MODULE . 'flash.overview.title'),
                    ContextualFeedbackSeverity::INFO
                ];
            }

            $assignToView = [
                'autoconfiguration_render' => true,
                'autoconfiguration_result' => $result,
            ];
        }

        // Handle new scan request
        $newScan = false;
        if (!empty($arguments['target'])) {
            $scanResult = $this->scanService->initiateExternalScan($arguments, $cf_extensionTypoScript);

            if ($scanResult->isSuccess()) {
                $scanModel = new \CodingFreaks\CfCookiemanager\Domain\Model\Scans();
                $scanModel->setPid($storageUID);
                $scanModel->setIdentifier($scanResult->getIdentifier());
                $scanModel->setStatus('waitingQueue');
                $this->scansRepository->add($scanModel);
                $this->persistenceManager->persistAll();
                $newScan = true;
                $messages[] = [
                    LocalizationUtility::translate(self::LANG_MODULE . 'flash.scanStarted.message'),
                    LocalizationUtility::translate(self::LANG_MODULE . 'flash.scanStarted.title'),
                    ContextualFeedbackSeverity::OK
                ];
            } else {
                $error = $scanResult->getError() ?: LocalizationUtility::translate(self::LANG_MODULE . 'flash.unknownError');
                $messages[] = [
                    $error,
                    LocalizationUtility::translate(self::LANG_MODULE . 'flash.scanError.title'),
                    ContextualFeedbackSeverity::ERROR,
                ];
            }
        }

        // Update pending scans
        if ($this->scansRepository->countAll() > 0) {
            $allScans = $this->scansRepository->findAll();
            foreach ($allScans as $scan) {
                $status = $scan->getStatus();
                if (in_array($status, ['scanning', 'waitingQueue'], true)) {
                    $this->updateScan($scan->getIdentifier(), $cf_extensionTypoScript);
                }
            }
        }

        $this->persistenceManager->persistAll();

        return [
            'newScan' => $newScan,
            'messages' => $messages,
            'assignToView' => $assignToView,
        ];
    }

    /**
     * Get cookies that are missing from local configuration.
     *
     * @param array $service Service data from scan
     * @return array Missing cookies
     */
    private function getMissingCookies(array $service): array
    {
        $missingCookies = [];

        $allCookies = array_merge(
            $service['cookies'] ?? [],
            $service['firstPartyCookies'] ?? []
        );

        foreach ($allCookies as $cookie) {
            // Cookies with matchedBy !== "user_config" are missing locally
            if (($cookie['matchedBy'] ?? '') !== 'user_config') {
                $missingCookies[] = $cookie;
            }
        }

        return $missingCookies;
    }

    /**
     * Import a service from CodingFreaks database into local configuration.
     *
     * @param array $service Service data from scan
     * @param array $arguments Form arguments
     * @param int $storageUID Storage page UID
     * @param int $language Language ID
     * @param mixed $con Database connection
     */
    private function importService(array $service, array $arguments, int $storageUID, int $language, $con): void
    {
        $serviceIdentifier = $service['identifier'];

        // Get service from CodingFreaks database
        $serviceDb = $this->cookieServiceRepository->getServiceByIdentifier($serviceIdentifier, $language,[$storageUID]);
        if (empty($serviceDb[0])) {
            return;
        }

        // Get category from form or service data
        $selectedCategory = $arguments["category-" . $serviceIdentifier] ?? null;
        $categoryIdentifier = $selectedCategory ?: ($service['category'] ?? 'externalmedia');
        $category = $this->cookieCartegoriesRepository->getCategoryByIdentifier($categoryIdentifier, $language, [$storageUID]);

        if (empty($category[0])) {
            return;
        }

        // Check if service already exists in category
        $alreadyExists = false;
        foreach ($category[0]->getCookieServices()->toArray() as $existingService) {
            if ($existingService->getIdentifier() === $serviceDb[0]->getIdentifier()) {
                $alreadyExists = true;
                break;
            }
        }

        // Handle override
        $importType = $arguments["importType-" . $serviceIdentifier] ?? 'ignore';
        if ($importType === 'override') {
            $this->cookieCartegoriesRepository->removeServiceFromCategory($category[0], $serviceDb[0]);
            $alreadyExists = false;
        }

        // Create MM relation
        if (!$alreadyExists) {
            $cuid = ($language !== 0)
                ? $category[0]->_getProperty("_localizedUid")
                : $category[0]->getUid();
            $suid = ($language !== 0)
                ? $serviceDb[0]->_getProperty("_localizedUid")
                : $serviceDb[0]->getUid();

            $sql = "INSERT INTO tx_cfcookiemanager_cookiecartegories_cookieservice_mm
                    (uid_local, uid_foreign, sorting, sorting_foreign)
                    VALUES (" . (int)$cuid . ", " . (int)$suid . ", 0, 0)";
            $con->executeQuery($sql);
        }

        if ($language === 0) {
            $this->linkTranslatedServiceToCategory($con, $category[0]->getUid(), $serviceDb[0]->getUid());
        }
    }

    /**
     * Mirror a category-service relation onto the translations of both records.
     *
     * Saving a category in the backend does this through allowLanguageSynchronization. The raw
     * MM insert of the import does not, so without it every other language showed the category
     * without its services and left those services unmanaged.
     *
     * @param mixed $con Database connection
     * @param int $categoryUid Default language category UID
     * @param int $serviceUid Default language service UID
     */
    private function linkTranslatedServiceToCategory($con, int $categoryUid, int $serviceUid): void
    {
        $categoryOverlays = $con->executeQuery(
            "SELECT uid, sys_language_uid FROM tx_cfcookiemanager_domain_model_cookiecartegories
             WHERE l10n_parent = " . (int)$categoryUid . " AND deleted = 0"
        )->fetchAllAssociative();

        foreach ($categoryOverlays as $categoryOverlay) {
            $serviceOverlayUid = $con->executeQuery(
                "SELECT uid FROM tx_cfcookiemanager_domain_model_cookieservice
                 WHERE l10n_parent = " . (int)$serviceUid . "
                 AND sys_language_uid = " . (int)$categoryOverlay['sys_language_uid'] . " AND deleted = 0"
            )->fetchOne();

            if ($serviceOverlayUid === false) {
                continue;
            }

            $exists = $con->executeQuery(
                "SELECT uid_local FROM tx_cfcookiemanager_cookiecartegories_cookieservice_mm
                 WHERE uid_local = " . (int)$categoryOverlay['uid'] . " AND uid_foreign = " . (int)$serviceOverlayUid
            )->fetchOne();

            if ($exists === false) {
                $con->executeQuery(
                    "INSERT INTO tx_cfcookiemanager_cookiecartegories_cookieservice_mm
                     (uid_local, uid_foreign, sorting, sorting_foreign)
                     VALUES (" . (int)$categoryOverlay['uid'] . ", " . (int)$serviceOverlayUid . ", 0, 0)"
                );
            }
        }
    }

    /**
     * Import missing cookies for a service.
     *
     * @param array $service Service data from scan
     * @param int $storageUID Storage page UID
     * @param int $language Language ID
     */
    private function importMissingCookies(array $service, int $storageUID, int $language): void
    {
        $serviceIdentifier = $service['identifier'];

        // Find the local CookieService to link cookies to
        $localService = $this->cookieServiceRepository->getServiceByIdentifier($serviceIdentifier, $language);
        if (empty($localService[0])) {
            return;
        }

        $serviceUid = ($language !== 0)
            ? $localService[0]->_getProperty('_localizedUid')
            : $localService[0]->getUid();

        // Collect all cookies (third-party + first-party)
        $allCookies = array_merge(
            $service['cookies'] ?? [],
            $service['firstPartyCookies'] ?? []
        );

        $con = \CodingFreaks\CfCookiemanager\Utility\HelperUtility::getDatabase();

        foreach ($allCookies as $cookieData) {
            // Only import cookies not already in user_config
            if (($cookieData['matchedBy'] ?? '') === 'user_config') {
                continue;
            }

            $cookieName = $cookieData['name'] ?? '';
            if (empty($cookieName)) {
                continue;
            }

            // Check if cookie already exists
            $existingCookie = $this->cookieRepository->findByNameAndServiceIdentifier(
                $cookieName,
                $serviceIdentifier,
                [$storageUID],
                $language
            );

            $cookieUid = null;

            if ($existingCookie !== null) {
                // Cookie exists, get its UID for MM relation check
                $cookieUid = ($language !== 0)
                    ? $existingCookie->_getProperty('_localizedUid')
                    : $existingCookie->getUid();
            } else {
                // Create new cookie
                $cookie = new Cookie();
                $cookie->setPid($storageUID);
                $cookie->setName($cookieName);
                $cookie->setDomain($cookieData['domain'] ?? '');
                $cookie->setServiceIdentifier($serviceIdentifier);
                $cookie->setPath('/');

                // Seconds, "session" or "unknown"
                $cookie->setLifetime(CookieLifetimeUtility::normalize($cookieData['lifetime'] ?? null));

                $cookie->setDescription('');

                $this->cookieRepository->add($cookie);
                $this->persistenceManager->persistAll();

                $cookieUid = $cookie->getUid();
            }

            // Create MM relation if not exists
            if ($cookieUid !== null) {
                $this->createCookieServiceRelation($con, $serviceUid, $cookieUid);
                if ($language === 0) {
                    $this->linkTranslatedCookieToService($con, (int)$serviceUid, (int)$cookieUid);
                }
            }
        }
    }

    /**
     * Give a cookie found by the scan a translation for every translation of its service.
     *
     * The preset import creates cookie translations, the scan import created the cookie in the
     * default language only, so the cookie list of every other language missed it.
     *
     * @param mixed $con Database connection
     * @param int $serviceUid Default language service UID
     * @param int $cookieUid Default language cookie UID
     */
    private function linkTranslatedCookieToService($con, int $serviceUid, int $cookieUid): void
    {
        $cookie = $con->executeQuery(
            "SELECT * FROM tx_cfcookiemanager_domain_model_cookie WHERE uid = " . (int)$cookieUid
        )->fetchAssociative();
        if ($cookie === false) {
            return;
        }

        $serviceOverlays = $con->executeQuery(
            "SELECT uid, sys_language_uid FROM tx_cfcookiemanager_domain_model_cookieservice
             WHERE l10n_parent = " . (int)$serviceUid . " AND deleted = 0"
        )->fetchAllAssociative();

        foreach ($serviceOverlays as $serviceOverlay) {
            $cookieOverlayUid = $con->executeQuery(
                "SELECT uid FROM tx_cfcookiemanager_domain_model_cookie
                 WHERE l10n_parent = " . (int)$cookieUid . "
                 AND sys_language_uid = " . (int)$serviceOverlay['sys_language_uid'] . " AND deleted = 0"
            )->fetchOne();

            if ($cookieOverlayUid === false) {
                $con->insert('tx_cfcookiemanager_domain_model_cookie', [
                    'pid' => (int)$cookie['pid'],
                    'sys_language_uid' => (int)$serviceOverlay['sys_language_uid'],
                    'l10n_parent' => (int)$cookieUid,
                    'name' => (string)$cookie['name'],
                    'domain' => (string)$cookie['domain'],
                    'path' => (string)$cookie['path'],
                    'expiry' => (int)$cookie['expiry'],
                    'lifetime' => $cookie['lifetime'] !== null ? (int)$cookie['lifetime'] : null,
                    'storage_type' => (string)$cookie['storage_type'],
                    'description' => (string)$cookie['description'],
                    'service_identifier' => (string)$cookie['service_identifier'],
                    'http_only' => (int)$cookie['http_only'],
                    'secure' => (int)$cookie['secure'],
                    'is_regex' => (int)$cookie['is_regex'],
                ]);
                $cookieOverlayUid = (int)$con->lastInsertId();
            }

            $this->createCookieServiceRelation($con, (int)$serviceOverlay['uid'], (int)$cookieOverlayUid);
        }
    }

    /**
     * Create MM relation between CookieService and Cookie if not exists.
     *
     * @param mixed $con Database connection
     * @param int $serviceUid Service UID
     * @param int $cookieUid Cookie UID
     */
    private function createCookieServiceRelation($con, int $serviceUid, int $cookieUid): void
    {
        // Check if relation already exists
        $checkSql = "SELECT uid_local FROM tx_cfcookiemanager_cookieservice_cookie_mm
                     WHERE uid_local = " . (int)$serviceUid . " AND uid_foreign = " . (int)$cookieUid;
        $result = $con->executeQuery($checkSql)->fetchOne();

        if ($result === false) {
            // Get current max sorting
            $sortingSql = "SELECT MAX(sorting) FROM tx_cfcookiemanager_cookieservice_cookie_mm
                          WHERE uid_local = " . (int)$serviceUid;
            $maxSorting = (int)$con->executeQuery($sortingSql)->fetchOne();

            // Insert new relation
            $insertSql = "INSERT INTO tx_cfcookiemanager_cookieservice_cookie_mm
                         (uid_local, uid_foreign, sorting, sorting_foreign)
                         VALUES (" . (int)$serviceUid . ", " . (int)$cookieUid . ", " . ($maxSorting + 1) . ", 0)";
            $con->executeQuery($insertSql);
        }
    }
}
