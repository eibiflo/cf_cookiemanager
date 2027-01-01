<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service;

use CodingFreaks\CfCookiemanager\Domain\Model\Cookie;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieFrontend;
use CodingFreaks\CfCookiemanager\Domain\Model\CookieService;
use CodingFreaks\CfCookiemanager\Service\ComparisonService;
use CodingFreaks\CfCookiemanager\Service\FieldMappingService;
use CodingFreaks\CfCookiemanager\Service\TransformationService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Test case for ComparisonService.
 */
#[AllowMockObjectsWithoutExpectations]
final class ComparisonServiceTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    private ComparisonService $comparisonService;
    private FieldMappingService $fieldMappingService;
    private TransformationService $transformationService;

    protected function setUp(): void
    {
        parent::setUp();

        // Create real instances - these services have no external dependencies
        $this->fieldMappingService = new FieldMappingService();
        $this->transformationService = new TransformationService();
        $this->comparisonService = new ComparisonService(
            $this->fieldMappingService,
            $this->transformationService
        );
    }

    #[Test]
    public function compareRecordsReturnsTrueWhenRecordsMatch(): void
    {
        $localRecord = $this->createMock(Cookie::class);
        $localRecord->method('getName')->willReturn('testCookie');
        $localRecord->method('getHttpOnly')->willReturn(1);
        $localRecord->method('getDomain')->willReturn('');
        $localRecord->method('getSecure')->willReturn(0);
        $localRecord->method('getPath')->willReturn('/');
        $localRecord->method('getDescription')->willReturn('Hello world');
        $localRecord->method('getIsRegex')->willReturn(true);
        $localRecord->method('getServiceIdentifier')->willReturn('testService');

        $apiRecord = [
            'name' => 'testCookie',
            'http_only' => 1,
            'domain' => '',
            'secure' => 0,
            'path' => '/',
            'description' => 'Hello world',
            'is_regex' => true,
            'service_identifier' => 'testService',
        ];

        $result = $this->comparisonService->compareRecords($localRecord, $apiRecord, 'cookie');

        self::assertTrue($result);
    }

    #[Test]
    public function compareRecordsReturnsFalseWhenRecordsDiffer(): void
    {
        $localRecord = $this->createMock(Cookie::class);
        $localRecord->method('getName')->willReturn('testCookie');
        $localRecord->method('getHttpOnly')->willReturn(1);
        $localRecord->method('getDomain')->willReturn('');
        $localRecord->method('getSecure')->willReturn(0);
        $localRecord->method('getPath')->willReturn('/');
        $localRecord->method('getDescription')->willReturn('Hello world');
        $localRecord->method('getIsRegex')->willReturn(true);
        $localRecord->method('getServiceIdentifier')->willReturn('testService Changed');

        $apiRecord = [
            'name' => 'testCookie Changed',
            'http_only' => 1,
            'domain' => '',
            'secure' => 0,
            'path' => '/',
            'description' => 'Hello world',
            'is_regex' => true,
            'service_identifier' => 'testService',
        ];

        $result = $this->comparisonService->compareRecords($localRecord, $apiRecord, 'cookie');

        self::assertFalse($result);
    }

    #[Test]
    public function getChangedFieldsReturnsArrayOfDifferences(): void
    {
        $localRecord = $this->createMock(CookieService::class);
        $localRecord->method('_getCleanProperties')->willReturn([
            'name' => 'testService',
            'identifier' => 'testIdentifier',
            'description' => 'Service description',
            'provider' => 'Service provider',
            'optInCode' => 'opt-in code',
            'optOutCode' => 'opt-out code',
            'fallbackCode' => 'fallback code',
            'dsgvoLink' => 'https://example.com _blank',
            'iframeEmbedUrl' => 'https://embed.example.com',
            'iframeThumbnailUrl' => 'https://thumbnail.example.com',
            'iframeNotice' => 'Notice text',
            'iframeLoadBtn' => 'Load button text',
            'iframeLoadAllBtn' => 'Load all button text',
            'categorySuggestion' => 'Category suggestion',
        ]);

        $apiRecord = [
            'name' => 'differentService Name',
            'identifier' => 'testIdentifier',
            'description' => 'Service description changed',
            'provider' => 'Service provider',
            'opt_in_code' => "function(){console.log('Hello World')}",
            'opt_out_code' => 'opt-out code',
            'fallback_code' => 'fallback code',
            'dsgvo_link' => 'https://coding-freaks.com/',
            'iframe_embed_url' => 'https://embed.example.com',
            'iframe_thumbnail_url' => 'https://thumbnail.example.com',
            'iframe_notice' => 'Notice text',
            'iframe_load_btn' => 'Load button text',
            'iframe_load_all_btn' => 'Load all button text',
            'category_suggestion' => 'Category suggestion',
        ];

        $fieldMapping = $this->comparisonService->getFieldMapping('services');
        $changedFields = $this->comparisonService->getChangedFields($localRecord, $apiRecord, $fieldMapping);

        self::assertArrayHasKey('name', $changedFields);
        self::assertArrayHasKey('dsgvoLink', $changedFields);
        self::assertArrayHasKey('description', $changedFields);
        self::assertArrayHasKey('optInCode', $changedFields);

        self::assertSame('testService', $changedFields['name']['local']);
        self::assertSame('differentService Name', $changedFields['name']['api']);
    }

    #[Test]
    public function compareDataIdentifiesUpdatedRecords(): void
    {
        $uriBuilderMock = $this->createMock(UriBuilder::class);
        $uriBuilderMock->method('buildUriFromRoute')->willReturn('');
        GeneralUtility::setSingletonInstance(UriBuilder::class, $uriBuilderMock);

        $localRecord = $this->createMock(CookieService::class);
        $localRecord->method('getIdentifier')->willReturn('testIdentifier');
        $localRecord->method('getName')->willReturn('testService');
        $localRecord->method('getExcludeFromUpdate')->willReturn(false);
        $localRecord->method('getUid')->willReturn(1);
        $localRecord->method('_getProperty')->willReturn(1);
        $localRecord->method('_getCleanProperties')->willReturn([
            'name' => 'testService',
            'identifier' => 'testIdentifier',
            'description' => 'Service description',
            'provider' => 'Service provider',
            'optInCode' => 'opt-in code',
            'optOutCode' => 'opt-out code',
            'fallbackCode' => 'fallback code',
            'dsgvoLink' => 'https://example.com _blank',
            'iframeEmbedUrl' => 'https://embedchanged.example.com',
            'iframeThumbnailUrl' => 'https://thumbnail.example.com',
            'iframeNotice' => 'Notice text',
            'iframeLoadBtn' => 'Load button text',
            'iframeLoadAllBtn' => 'Load all button text',
            'categorySuggestion' => 'Category suggestion',
        ]);

        $localData = [$localRecord];

        $apiRecord = [
            'name' => 'differentService',
            'identifier' => 'testIdentifier',
            'description' => 'Service description',
            'provider' => 'Service provider',
            'opt_in_code' => 'opt-in code',
            'opt_out_code' => 'opt-out code',
            'fallback_code' => 'fallback code',
            'dsgvo_link' => 'https://example.com',
            'iframe_embed_url' => 'https://embed.example.com',
            'iframe_thumbnail_url' => 'https://thumbnail.example.com',
            'iframe_notice' => 'Notice text',
            'iframe_load_btn' => 'Load button text',
            'iframe_load_all_btn' => 'Load all button text',
            'category_suggestion' => 'Category suggestion',
        ];

        $apiData = [$apiRecord];
        $differences = $this->comparisonService->compareData($localData, $apiData, 'services');

        self::assertCount(1, $differences);
        self::assertSame('updated', $differences[0]['status']);
        self::assertArrayHasKey('reviews', $differences[0]);
    }

    #[Test]
    public function compareDataIdentifiesNewRecords(): void
    {
        $localData = [];

        $apiRecord = [
            'name' => 'newService',
            'identifier' => 'newIdentifier',
            'description' => 'New service description',
            'provider' => 'Provider',
            'opt_in_code' => '',
            'opt_out_code' => '',
            'fallback_code' => '',
            'dsgvo_link' => '',
            'iframe_embed_url' => '',
            'iframe_thumbnail_url' => '',
            'iframe_notice' => '',
            'iframe_load_btn' => '',
            'iframe_load_all_btn' => '',
            'category_suggestion' => '',
        ];

        $differences = $this->comparisonService->compareData($localData, [$apiRecord], 'services');

        self::assertCount(1, $differences);
        self::assertSame('new', $differences[0]['status']);
        self::assertNull($differences[0]['local']);
        self::assertSame($apiRecord, $differences[0]['api']);
    }

    #[Test]
    public function findLocalRecordByIdentifierFindsMatchingRecord(): void
    {
        $localRecord = $this->createMock(CookieService::class);
        $localRecord->method('getIdentifier')->willReturn('testIdentifier');

        $result = $this->comparisonService->findLocalRecordByIdentifier(
            [$localRecord],
            'testIdentifier'
        );

        self::assertSame($localRecord, $result);
    }

    #[Test]
    public function findLocalRecordByIdentifierReturnsNullWhenNotFound(): void
    {
        $localRecord = $this->createMock(CookieService::class);
        $localRecord->method('getIdentifier')->willReturn('otherIdentifier');

        $result = $this->comparisonService->findLocalRecordByIdentifier(
            [$localRecord],
            'testIdentifier'
        );

        self::assertNull($result);
    }

    #[Test]
    public function findLocalRecordByIdentifierHandlesCookieSpecialIdentifier(): void
    {
        $localRecord = $this->createMock(Cookie::class);
        $localRecord->method('getServiceIdentifier')->willReturn('service1');
        $localRecord->method('getName')->willReturn('cookie1');

        $result = $this->comparisonService->findLocalRecordByIdentifier(
            [$localRecord],
            'service1|#####|cookie1'
        );

        self::assertSame($localRecord, $result);
    }

    /**
     * A service as the platform sends it, without a code before the choice.
     *
     * @return array<string, mixed>
     */
    private static function serviceApiRecordWithoutPreConsentCode(): array
    {
        return [
            'name' => 'Google reCAPTCHA',
            'identifier' => 'googlerecaptcha',
            'description' => 'Bot protection',
            'provider' => 'Google',
            'opt_in_code' => "line1\nline2",
            'opt_out_code' => '',
            'fallback_code' => '',
            'dsgvo_link' => 'https://policies.google.com/privacy',
            'iframe_embed_url' => '',
            'iframe_thumbnail_url' => '',
            'iframe_notice' => '',
            'iframe_load_btn' => '',
            'iframe_load_all_btn' => '',
            'category_suggestion' => 'functional',
        ];
    }

    /**
     * The local record that matches serviceApiRecordWithoutPreConsentCode(), as Extbase loads it.
     */
    private function localServiceWithoutPreConsentCode(): CookieService
    {
        $service = new CookieService();
        $service->setName('Google reCAPTCHA');
        $service->setIdentifier('googlerecaptcha');
        $service->setDescription('Bot protection');
        $service->setProvider('Google');
        $service->setOptInCode('line1line2');
        $service->setDsgvoLink('https://policies.google.com/privacy _blank');
        $service->setCategorySuggestion('functional');
        $service->_memorizeCleanState();

        return $service;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function apiRecordWithoutPreConsentCodeProvider(): array
    {
        $missing = self::serviceApiRecordWithoutPreConsentCode();
        $null = $missing + ['pre_consent_code' => null];
        $empty = $missing + ['pre_consent_code' => ''];

        return [
            'key missing (platform from before the field)' => [$missing],
            'null (service without a stub)' => [$null],
            'empty string' => [$empty],
        ];
    }

    #[Test]
    #[DataProvider('apiRecordWithoutPreConsentCodeProvider')]
    public function compareRecordsTreatsMissingOrNullPreConsentCodeAsEmpty(array $apiRecord): void
    {
        $localRecord = $this->localServiceWithoutPreConsentCode();

        self::assertSame('', $localRecord->getPreConsentCode());
        self::assertTrue($this->comparisonService->compareRecords($localRecord, $apiRecord, 'services'));
    }

    #[Test]
    #[DataProvider('apiRecordWithoutPreConsentCodeProvider')]
    public function compareDataReportsNoUpdateForMissingOrNullPreConsentCode(array $apiRecord): void
    {
        $differences = $this->comparisonService->compareData(
            [$this->localServiceWithoutPreConsentCode()],
            [$apiRecord],
            'services'
        );

        self::assertSame([], $differences);
    }

    #[Test]
    #[DataProvider('apiRecordWithoutPreConsentCodeProvider')]
    public function getChangedFieldsDoesNotListAMissingOrNullPreConsentCode(array $apiRecord): void
    {
        $apiRecord['name'] = 'Google reCAPTCHA renamed';
        $fieldMapping = $this->comparisonService->getFieldMapping('services');

        $changedFields = $this->comparisonService->getChangedFields(
            $this->localServiceWithoutPreConsentCode(),
            $apiRecord,
            $fieldMapping
        );

        self::assertSame(['name'], array_keys($changedFields));
    }

    #[Test]
    public function compareDataReportsANewPreConsentCodeAsUpdate(): void
    {
        $uriBuilderMock = $this->createMock(UriBuilder::class);
        $uriBuilderMock->method('buildUriFromRoute')->willReturn('');
        GeneralUtility::setSingletonInstance(UriBuilder::class, $uriBuilderMock);

        $localRecord = $this->getMockBuilder(CookieService::class)
            ->onlyMethods(['getUid'])
            ->getMock();
        $localRecord->method('getUid')->willReturn(7);
        $localRecord->setName('Google reCAPTCHA');
        $localRecord->setIdentifier('googlerecaptcha');
        $localRecord->setDescription('Bot protection');
        $localRecord->setProvider('Google');
        $localRecord->setOptInCode('line1line2');
        $localRecord->setDsgvoLink('https://policies.google.com/privacy _blank');
        $localRecord->setCategorySuggestion('functional');
        $localRecord->_memorizeCleanState();

        $apiRecord = self::serviceApiRecordWithoutPreConsentCode();
        $apiRecord['pre_consent_code'] = "if(typeof grecaptcha === 'undefined') {\n  grecaptcha = {};\n}";

        $differences = $this->comparisonService->compareData([$localRecord], [$apiRecord], 'services');

        self::assertCount(1, $differences);
        self::assertSame('updated', $differences[0]['status']);
        self::assertSame(['preConsentCode'], array_keys($differences[0]['reviews']));
        self::assertSame('', $differences[0]['reviews']['preConsentCode']['local']);
        self::assertSame(
            "if(typeof grecaptcha === 'undefined') {  grecaptcha = {};}",
            $differences[0]['reviews']['preConsentCode']['api']
        );
    }

    /**
     * A frontend as the platform sends it, without the content blocker texts.
     *
     * @return array<string, mixed>
     */
    private static function frontendApiRecordWithoutContentBlockerTexts(): array
    {
        return [
            'identifier' => 'de',
            'name' => 'Meine Website',
            'title_consent_modal' => 'Cookies',
            'description_consent_modal' => 'Wir verwenden Cookies',
            'primary_btn_text_consent_modal' => 'Alle akzeptieren',
            'secondary_btn_text_consent_modal' => 'Einstellungen',
            'primary_btn_role_consent_modal' => 'accept_all',
            'secondary_btn_role_consent_modal' => 'settings',
            'title_settings' => 'Einstellungen',
            'accept_all_btn_settings' => 'Alle akzeptieren',
            'close_btn_settings' => 'Schließen',
            'save_btn_settings' => 'Speichern',
            'reject_all_btn_settings' => 'Alle ablehnen',
            'col1_header_settings' => 'Name',
            'col2_header_settings' => 'Domain',
            'col3_header_settings' => 'Ablauf',
            'blocks_title' => 'Cookie-Nutzung',
            'blocks_description' => 'Beschreibung',
        ];
    }

    /**
     * The local frontend that matches frontendApiRecordWithoutContentBlockerTexts().
     */
    private function localFrontendWithoutContentBlockerTexts(): CookieFrontend
    {
        $frontend = $this->getMockBuilder(CookieFrontend::class)
            ->onlyMethods(['getUid'])
            ->getMock();
        $frontend->method('getUid')->willReturn(3);
        $frontend->setIdentifier('de');
        $frontend->setName('Meine Website');
        $frontend->setTitleConsentModal('Cookies');
        $frontend->setDescriptionConsentModal('Wir verwenden Cookies');
        $frontend->setPrimaryBtnTextConsentModal('Alle akzeptieren');
        $frontend->setSecondaryBtnTextConsentModal('Einstellungen');
        $frontend->setPrimaryBtnRoleConsentModal('accept_all');
        $frontend->setSecondaryBtnRoleConsentModal('settings');
        $frontend->setTitleSettings('Einstellungen');
        $frontend->setAcceptAllBtnSettings('Alle akzeptieren');
        $frontend->setCloseBtnSettings('Schließen');
        $frontend->setSaveBtnSettings('Speichern');
        $frontend->setRejectAllBtnSettings('Alle ablehnen');
        $frontend->setCol1HeaderSettings('Name');
        $frontend->setCol2HeaderSettings('Domain');
        $frontend->setCol3HeaderSettings('Ablauf');
        $frontend->setBlocksTitle('Cookie-Nutzung');
        $frontend->setBlocksDescription('Beschreibung');
        $frontend->_memorizeCleanState();

        return $frontend;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function frontendApiRecordWithoutContentBlockerTextsProvider(): array
    {
        $missing = self::frontendApiRecordWithoutContentBlockerTexts();
        $texts = ['content_blocker_load_btn', 'content_blocker_details', 'content_blocker_withdrawal'];

        return [
            'keys missing (platform from before the fields)' => [$missing],
            'null (language without the texts)' => [$missing + array_fill_keys($texts, null)],
            'empty string' => [$missing + array_fill_keys($texts, '')],
        ];
    }

    #[Test]
    #[DataProvider('frontendApiRecordWithoutContentBlockerTextsProvider')]
    public function compareDataReportsNoFrontendUpdateForMissingOrNullContentBlockerTexts(array $apiRecord): void
    {
        $localRecord = $this->localFrontendWithoutContentBlockerTexts();

        self::assertTrue($this->comparisonService->compareRecords($localRecord, $apiRecord, 'frontends'));
        self::assertSame([], $this->comparisonService->compareData([$localRecord], [$apiRecord], 'frontends'));
    }

    #[Test]
    public function compareDataReportsNewContentBlockerTextsAsFrontendUpdate(): void
    {
        $uriBuilderMock = $this->createMock(UriBuilder::class);
        $uriBuilderMock->method('buildUriFromRoute')->willReturn('');
        GeneralUtility::setSingletonInstance(UriBuilder::class, $uriBuilderMock);

        $apiRecord = self::frontendApiRecordWithoutContentBlockerTexts();
        $apiRecord['content_blocker_load_btn'] = '{service} laden';
        $apiRecord['content_blocker_details'] = 'Details';
        $apiRecord['content_blocker_withdrawal'] = 'Sie können Ihre Einwilligung jederzeit in den Cookie-Einstellungen widerrufen.';

        $differences = $this->comparisonService->compareData([$this->localFrontendWithoutContentBlockerTexts()], [$apiRecord], 'frontends');

        self::assertCount(1, $differences);
        self::assertSame('updated', $differences[0]['status']);
        self::assertSame(
            ['contentBlockerLoadBtn', 'contentBlockerDetails', 'contentBlockerWithdrawal'],
            array_keys($differences[0]['reviews'])
        );
        self::assertSame('', $differences[0]['reviews']['contentBlockerLoadBtn']['local']);
        self::assertSame('{service} laden', $differences[0]['reviews']['contentBlockerLoadBtn']['api']);
    }

    #[Test]
    public function getFieldMappingDelegatesToFieldMappingService(): void
    {
        $mapping = $this->comparisonService->getFieldMapping('categories');

        self::assertIsArray($mapping);
        self::assertArrayHasKey('title', $mapping);
        self::assertArrayHasKey('identifier', $mapping);
    }

    #[Test]
    public function camelToSnakeDelegatesToFieldMappingService(): void
    {
        $result = $this->comparisonService->camelToSnake('titleConsentModal');

        self::assertSame('title_consent_modal', $result);
    }

    public static function lifetimeProvider(): array
    {
        return [
            'same lifetime' => [1800, 0, 1800, []],
            'a scan measured one second less' => [15551999, 0, 15552000, []],
            'the API does not know it' => [1800, 0, null, []],
            'a session cookie the API does not know' => [0, 0, null, []],
            'missing locally, filled in with one click instead' => [null, 0, 1800, []],
            'missing on both sides' => [null, 0, null, []],
            'days in the previous field' => [null, 30, 2592000, []],
            'changed' => [1800, 0, 86400, ['lifetime' => ['local' => 1800, 'api' => 86400]]],
            'session became persistent' => [0, 0, 86400, ['lifetime' => ['local' => 0, 'api' => 86400]]],
            'changed against the previous field' => [null, 30, 86400, ['lifetime' => ['local' => 2592000, 'api' => 86400]]],
        ];
    }

    #[Test]
    #[DataProvider('lifetimeProvider')]
    public function aLifetimeIsOnlyAChangeWhenBothSidesKnowADifferentOne(?int $lifetime, int $expiry, ?int $apiExpiry, array $expected): void
    {
        $cookie = new Cookie();
        $cookie->setName('testCookie');
        $cookie->setServiceIdentifier('testService');
        $cookie->setPath('/');
        $cookie->setDescription('Hello world');
        $cookie->setExpiry($expiry);
        $cookie->setLifetime($lifetime);
        $cookie->_memorizeCleanState();

        $apiRecord = [
            'name' => 'testCookie', 'http_only' => 0, 'domain' => '', 'secure' => 0, 'path' => '/',
            'description' => 'Hello world', 'is_regex' => false, 'service_identifier' => 'testService',
            'expiry' => $apiExpiry,
        ];
        $changed = $this->comparisonService->getChangedFields($cookie, $apiRecord, $this->fieldMappingService->getFieldMapping('cookie'));

        self::assertSame($expected, array_intersect_key($changed, ['lifetime' => true]));
        self::assertSame($changed === [], $this->comparisonService->compareRecords($cookie, $apiRecord, 'cookie'));
    }

    public static function storageTypeProvider(): array
    {
        return [
            'same type' => ['local', ['storage_type' => 'local'], []],
            'a cookie, not set locally' => ['', ['storage_type' => 'cookie'], []],
            'missing locally, filled in with one click instead' => ['', ['storage_type' => 'local'], []],
            'the API does not know it' => ['local', ['storage_type' => null], []],
            'a platform from before the field' => ['session', [], []],
            'changed' => ['local', ['storage_type' => 'session'], ['storageType' => ['local' => 'local', 'api' => 'session']]],
            'set to cookie by hand' => ['cookie', ['storage_type' => 'local'], ['storageType' => ['local' => 'cookie', 'api' => 'local']]],
        ];
    }

    #[Test]
    #[DataProvider('storageTypeProvider')]
    public function aStorageTypeIsOnlyAChangeWhenBothSidesKnowADifferentOne(string $storageType, array $api, array $expected): void
    {
        $cookie = new Cookie();
        $cookie->setName('testCookie');
        $cookie->setServiceIdentifier('testService');
        $cookie->setPath('/');
        $cookie->setStorageType($storageType);
        $cookie->_memorizeCleanState();

        $apiRecord = $api + [
            'name' => 'testCookie', 'http_only' => 0, 'domain' => '', 'secure' => 0, 'path' => '/',
            'description' => '', 'is_regex' => false, 'service_identifier' => 'testService', 'expiry' => null,
        ];
        $changed = $this->comparisonService->getChangedFields($cookie, $apiRecord, $this->fieldMappingService->getFieldMapping('cookie'));

        self::assertSame($expected, array_intersect_key($changed, ['storageType' => true]));
        self::assertSame($changed === [], $this->comparisonService->compareRecords($cookie, $apiRecord, 'cookie'));
    }
}
