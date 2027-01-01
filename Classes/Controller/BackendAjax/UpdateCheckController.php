<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Controller\BackendAjax;

use CodingFreaks\CfCookiemanager\Domain\Repository\CookieCartegoriesRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieFrontendRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieRepository;
use CodingFreaks\CfCookiemanager\Domain\Repository\CookieServiceRepository;
use CodingFreaks\CfCookiemanager\Service\ComparisonService;
use CodingFreaks\CfCookiemanager\Service\CookieLifetimeImportService;
use CodingFreaks\CfCookiemanager\Service\InsertService;
use CodingFreaks\CfCookiemanager\Service\SiteService;
use CodingFreaks\CfCookiemanager\Service\TransformationService;
use CodingFreaks\CfCookiemanager\Utility\CookieLifetimeUtility;
use CodingFreaks\CfCookiemanager\Service\Sync\ApiClientService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;

final class UpdateCheckController
{
    private const LANG_MODULE = 'LLL:EXT:cf_cookiemanager/Resources/Private/Language/locallang_module.xlf:';


    private $apiEndpoints = [
        "frontends",
        "categories",
        "services",
        "cookie",
    ];

    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly ApiClientService $apiClientService,
        private readonly CookieCartegoriesRepository $cookieCartegoriesRepository,
        private readonly CookieServiceRepository $cookieServiceRepository,
        private readonly CookieRepository $cookieRepository,
        private readonly CookieFrontendRepository $cookieFrontendRepository,
        private readonly ComparisonService $comparisonService,
        private readonly InsertService $insertService,
        private readonly SiteService $siteService,
        private readonly TransformationService $transformationService,
        private readonly CookieLifetimeImportService $cookieLifetimeImportService,
    ) {}

    /**
     * Checks if there are any updates in the provided changes array.
     *
     * This method iterates through the changes array to determine if there are any updates.
     * It returns true if any updates are found, otherwise false.
     *
     * @param array $changes The array containing changes to be checked.
     * @return bool True if updates are found, false otherwise.
     */
    private function checkForUpdates(array $changes): bool
    {
        foreach ($changes as $languageChanges) {
            foreach ($languageChanges as $endpointChanges) {
                if (!empty($endpointChanges)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Check for updates in the CodingFreaks cookie API and the local database.
     *
     * This method checks for updates by comparing data from the CodingFreaks cookie API and the local database.
     * It returns a response indicating whether updates are available and the details of the changes.
     *
     * @param ServerRequestInterface $request The request object containing the necessary parameters.
     * @return ResponseInterface The response object indicating the result of the update check.
     * @throws \InvalidArgumentException If the storage UID is not provided in the request.
     */
    public function checkForUpdatesAction(ServerRequestInterface $request): ResponseInterface
    {
        //Get Site Constants
        $storageUid = $request->getQueryParams()['storageUid'] ?? null;
        $endPointURL = $request->getQueryParams()['endPointURL'] ?? null;
        if ($storageUid === null) {
            throw new \InvalidArgumentException('Ups an error, no storageUid provided', 1736960651);
        }
        if ($endPointURL === null) {
            throw new \InvalidArgumentException('Ups an error, no API Url provided', 1736960652);
        }
        $response = $this->responseFactory->createResponse()->withHeader('Content-Type', 'application/json; charset=utf-8');
        $languages = $this->siteService->getPreviewLanguages((int)$storageUid, $this->getBackendUser());
        $changes = [];
        $languageMap = [];
        $apiCookies = [];

        foreach ($languages as $langKey => $language) {
            $mappingArray = [
                'api' => [],
                'local' => []
            ];
            $languageMap[$langKey] = $language;

            foreach ($this->apiEndpoints as $apiEndpoint) {
                $apiResponse = $this->apiClientService->fetchFromEndpoint($apiEndpoint, $language['locale-short'], $endPointURL);


                if(empty($apiResponse)){
                    $response->getBody()->write(json_encode(
                        [
                            'updatesAvailable' => false,
                            'error' => "API Endpoint error or not reachable, maybe firewall issues or changed Endpoint, check your Cookie Settings Configuration in Extension Settings",
                        ], JSON_THROW_ON_ERROR));
                    return $response;
                }

                $mappingArray['api'][$apiEndpoint] = $apiResponse;
                switch ($apiEndpoint) {
                    case 'frontends':
                        $mappingArray['local'][$apiEndpoint] = $this->cookieFrontendRepository->getFrontendBySysLanguage($langKey, [$storageUid]);
                        break;
                    case 'categories':
                        $mappingArray['local'][$apiEndpoint] = $this->cookieCartegoriesRepository->getAllCategories([$storageUid], $langKey);
                        break;
                    case 'services':
                        $mappingArray['local'][$apiEndpoint] = $this->cookieServiceRepository->getServicesBySysLanguage([$storageUid], $langKey);
                        break;
                    case 'cookie':
                        $mappingArray['local'][$apiEndpoint] = $this->cookieRepository->getCookieBySysLanguage([$storageUid], $langKey);
                        break;
                }
            }


            foreach ($this->apiEndpoints as $apiEndpoint) {
                $changes[$langKey][$apiEndpoint] = $this->comparisonService->compareData(
                    $mappingArray['local'][$apiEndpoint],
                    $mappingArray['api'][$apiEndpoint],
                    $apiEndpoint
                );
            }
            $apiCookies = $mappingArray['api']['cookie'];
        }

        // Over all languages at once, the API sends the same lifetime and storage type for each of them
        $missingLifetimes = $this->cookieLifetimeImportService->countMissing((int)$storageUid, $apiCookies);


        $response->getBody()->write(json_encode(
            [
                'updatesAvailable' => $missingLifetimes > 0 || $this->checkForUpdates($changes),
                'missingLifetimes' => $missingLifetimes,
                'changes' => $changes,
                'languages' => $languageMap
            ]
            , JSON_THROW_ON_ERROR));
        return $response;
    }

    /**
     * Updates a dataset in the local database based on the provided changes.
     *
     * This method updates a dataset in the local database by applying the changes provided in the request.
     * It maps the entry to the corresponding local table and updates the fields with the new values.
     *
     * @param ServerRequestInterface $request The server request containing the necessary parameters.
     * @return ResponseInterface The response indicating the success or failure of the update operation.
     */
    public function updateDatasetAction(ServerRequestInterface $request): ResponseInterface
    {
        $parsedBody = $request->getParsedBody();
        $datasetId = $parsedBody['datasetId'] ?? null;
        $entry = $parsedBody['entry'] ?? null;
        $changes = $parsedBody['changes'] ?? null;

        if ($datasetId === null || $entry === null || $changes === null) {
            $response = $this->responseFactory->createResponse(400)->withHeader('Content-Type', 'application/json; charset=utf-8');
            $response->getBody()->write(json_encode(
                [
                    'updateSuccess' => false,
                    'error' => LocalizationUtility::translate(self::LANG_MODULE . 'error.request')
                ],
                JSON_THROW_ON_ERROR
            ));
            return $response;
        }

        // Perform the update logic
        $tableName = $this->comparisonService->mapEntryToLocalTable($entry); // Replace with your actual table name
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable($tableName);


        $fieldMapping = $this->comparisonService->getFieldMapping($entry);

        $updateData = [];
        foreach ($changes as $field => $values) {
            $snakeCaseField = $this->comparisonService->camelToSnake($field);
            if($values['api'] === "null" or $values['api'] === null){
                $values['api'] = "";
            }

            // Flag fields travel as form data, so a JSON boolean arrives as the
            // string "true" or "false" and has to become an int again.
            $mapping = $fieldMapping[$field] ?? null;
            if ($mapping !== null && $this->comparisonService->getSpecialHandlingType($mapping) === 'int-to-bool') {
                $values['api'] = $this->transformationService->normalizeFlagForStorage($values['api']);
            }
            if ($field === 'lifetime') {
                $values['api'] = CookieLifetimeUtility::normalize($values['api']);
            }

            $updateData[$snakeCaseField] = $values['api']; // Use the API value for the update
        }


        $connection->update(
            $tableName,
            $updateData,
            ['uid' => $datasetId] // Assuming 'uid' is the primary key
        );


        $response = $this->responseFactory->createResponse()->withHeader('Content-Type', 'application/json; charset=utf-8');
        $response->getBody()->write(json_encode(
            [
                'updateSuccess' => true,
                'datasetId' => $datasetId,
                'entry' => $entry
            ],
            JSON_THROW_ON_ERROR
        ));
        return $response;
    }


    /**
     * Fills in the lifetime and the storage type of every cookie that has none, in all languages.
     *
     * @param ServerRequestInterface $request The server request with "storageUid" and "endPointURL"
     * @return ResponseInterface The number of changed records or an error
     */
    public function fillLifetimesAction(ServerRequestInterface $request): ResponseInterface
    {
        $parsedBody = $request->getParsedBody();
        $storageUid = (int)($parsedBody['storageUid'] ?? 0);
        $endPointURL = (string)($parsedBody['endPointURL'] ?? '');

        if ($storageUid === 0 || $endPointURL === '') {
            $result = ['fillSuccess' => false, 'error' => LocalizationUtility::translate(self::LANG_MODULE . 'error.request')];
            $status = 400;
        } else {
            $apiCookies = $this->apiClientService->fetchFromEndpoint('cookie', 'en', $endPointURL);
            $result = $apiCookies === []
                ? ['fillSuccess' => false, 'error' => 'API Endpoint error or not reachable, maybe firewall issues or changed Endpoint, check your Cookie Settings Configuration in Extension Settings']
                : ['fillSuccess' => true, 'filled' => $this->cookieLifetimeImportService->fill($storageUid, $apiCookies)];
            $status = 200;
        }

        $response = $this->responseFactory->createResponse($status)->withHeader('Content-Type', 'application/json; charset=utf-8');
        $response->getBody()->write(json_encode($result, JSON_THROW_ON_ERROR));

        return $response;
    }

    /**
     * Inserts a dataset into the local database based if new.
     *
     * This method inserts a dataset into the local database by applying the data provided in the request.
     * It maps the entry to the corresponding local table and inserts the new values.
     *
     * @param ServerRequestInterface $request The server request containing the necessary parameters.
     * @return ResponseInterface The response indicating the success or failure of the insert operation.
     */
    public function insertDatasetAction(ServerRequestInterface $request): ResponseInterface
    {
        $parsedBody = $request->getParsedBody();
        $entry = $parsedBody['entry'] ?? null;
        $changesApi = $parsedBody['changes'] ?? null;
        $languageKey = $parsedBody['languageKey'] ?? null;
        // The module posts the storage as "storageUid", same as the update check.
        $storage = isset($parsedBody['storageUid']) ? (int)$parsedBody['storageUid'] : null;

        if ($entry === null || $changesApi === null || $languageKey === null || $storage === null) {
            $response = $this->responseFactory->createResponse(400)->withHeader('Content-Type', 'application/json; charset=utf-8');
            $response->getBody()->write(json_encode(
                [
                    'insertSuccess' => false,
                    'error' => LocalizationUtility::translate(self::LANG_MODULE . 'error.request')
                ],
                JSON_THROW_ON_ERROR
            ));
            return $response;
        }

        $this->insertService->setStorageUid($storage);

        $data = [
            'entry' => $entry,
            'changes' => $changesApi,
            'languageKey' => $languageKey,
            'storage' => $storage
        ];

        try {
            $success = false;
            if($entry === 'categories') {
                $success = $this->insertService->insertCategory($data);
            } else if($entry === 'frontends') {
                $success =  $this->insertService->insertFrontends($data);
            } else if($entry === 'services') {
                $success =  $this->insertService->insertServices($data);
            } else if($entry === "cookie") {
                $success =  $this->insertService->insertCookies($data);
            }


            $response = $this->responseFactory->createResponse()->withHeader('Content-Type', 'application/json; charset=utf-8');
            $response->getBody()->write(json_encode(
                [
                    'insertSuccess' => $success,
                ],
                JSON_THROW_ON_ERROR
            ));
        } catch (\Exception $e) {
            $response = $this->responseFactory->createResponse(500)->withHeader('Content-Type', 'application/json; charset=utf-8');
            $response->getBody()->write(json_encode(
                [
                    'insertSuccess' => false,
                    'error' => $e->getMessage()
                ],
                JSON_THROW_ON_ERROR
            ));
        }

        return $response;
    }

    /**
     * Retrieves the current backend user.
     *
     * This method returns the current backend user authentication object.
     * It is used to get information about the logged-in backend user.
     *
     * @return BackendUserAuthentication The backend user authentication object.
     */
    protected function getBackendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}