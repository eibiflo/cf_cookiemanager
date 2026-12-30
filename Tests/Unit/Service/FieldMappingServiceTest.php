<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service;

use CodingFreaks\CfCookiemanager\Service\FieldMappingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Test case for FieldMappingService.
 */
final class FieldMappingServiceTest extends UnitTestCase
{
    private FieldMappingService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new FieldMappingService();
    }

    #[Test]
    public function getFieldMappingReturnsArrayForFrontends(): void
    {
        $mapping = $this->service->getFieldMapping('frontends');

        self::assertIsArray($mapping);
        self::assertArrayHasKey('identifier', $mapping);
        self::assertArrayHasKey('name', $mapping);
        self::assertArrayHasKey('titleConsentModal', $mapping);
    }

    #[Test]
    public function getFieldMappingReturnsArrayForCategories(): void
    {
        $mapping = $this->service->getFieldMapping('categories');

        self::assertIsArray($mapping);
        self::assertArrayHasKey('title', $mapping);
        self::assertArrayHasKey('identifier', $mapping);
        self::assertArrayHasKey('description', $mapping);
        self::assertArrayHasKey('isRequired', $mapping);
    }

    #[Test]
    public function getFieldMappingReturnsArrayForServices(): void
    {
        $mapping = $this->service->getFieldMapping('services');

        self::assertIsArray($mapping);
        self::assertArrayHasKey('name', $mapping);
        self::assertArrayHasKey('identifier', $mapping);
        self::assertArrayHasKey('optInCode', $mapping);
        self::assertArrayHasKey('dsgvoLink', $mapping);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function contentBlockerTextProvider(): array
    {
        return [
            'load button' => ['contentBlockerLoadBtn', 'content_blocker_load_btn'],
            'details' => ['contentBlockerDetails', 'content_blocker_details'],
            'withdrawal hint' => ['contentBlockerWithdrawal', 'content_blocker_withdrawal'],
        ];
    }

    #[Test]
    #[DataProvider('contentBlockerTextProvider')]
    public function contentBlockerTextsAreMappedFromTheFrontendsEndpointWithNullAsEmpty(string $localField, string $apiField): void
    {
        $mapping = $this->service->getFieldMapping('frontends');

        self::assertSame(['special' => 'null-or-empty', 'mapping' => $apiField], $mapping[$localField] ?? null);
        self::assertSame($apiField, $this->service->camelToSnake($localField));
    }

    #[Test]
    public function preConsentCodeIsMappedFromTheApiWithLineBreakNormalization(): void
    {
        $mapping = $this->service->getFieldMapping('services');

        self::assertSame(
            ['special' => 'normalize-line-breaks', 'mapping' => 'pre_consent_code'],
            $mapping['preConsentCode'] ?? null
        );
        self::assertSame('pre_consent_code', $this->service->camelToSnake('preConsentCode'));
    }

    #[Test]
    public function getFieldMappingReturnsArrayForCookie(): void
    {
        $mapping = $this->service->getFieldMapping('cookie');

        self::assertIsArray($mapping);
        self::assertArrayHasKey('name', $mapping);
        self::assertArrayHasKey('httpOnly', $mapping);
        self::assertArrayHasKey('isRegex', $mapping);
    }

    #[Test]
    public function getFieldMappingReturnsEmptyArrayForInvalidEndpoint(): void
    {
        $mapping = $this->service->getFieldMapping('invalid');

        self::assertSame([], $mapping);
    }

    #[Test]
    #[DataProvider('endpointToTableProvider')]
    public function mapEndpointToTableReturnsCorrectTable(string $endpoint, string|false $expected): void
    {
        self::assertSame($expected, $this->service->mapEndpointToTable($endpoint));
    }

    public static function endpointToTableProvider(): array
    {
        return [
            'frontends' => ['frontends', 'tx_cfcookiemanager_domain_model_cookiefrontend'],
            'categories' => ['categories', 'tx_cfcookiemanager_domain_model_cookiecartegories'],
            'services' => ['services', 'tx_cfcookiemanager_domain_model_cookieservice'],
            'cookie' => ['cookie', 'tx_cfcookiemanager_domain_model_cookie'],
            'invalid' => ['invalid', false],
        ];
    }

    #[Test]
    public function getAvailableEndpointsReturnsAllEndpoints(): void
    {
        $endpoints = $this->service->getAvailableEndpoints();

        self::assertContains('frontends', $endpoints);
        self::assertContains('categories', $endpoints);
        self::assertContains('services', $endpoints);
        self::assertContains('cookie', $endpoints);
        self::assertCount(4, $endpoints);
    }

    #[Test]
    #[DataProvider('camelToSnakeProvider')]
    public function camelToSnakeConvertsCorrectly(string $input, string $expected): void
    {
        self::assertSame($expected, $this->service->camelToSnake($input));
    }

    public static function camelToSnakeProvider(): array
    {
        return [
            'simple camelCase' => ['titleConsentModal', 'title_consent_modal'],
            'single word' => ['title', 'title'],
            'multiple capitals' => ['iframeEmbedUrl', 'iframe_embed_url'],
            'starts with lowercase' => ['optInCode', 'opt_in_code'],
        ];
    }

    #[Test]
    #[DataProvider('snakeToCamelProvider')]
    public function snakeToCamelConvertsCorrectly(string $input, string $expected): void
    {
        self::assertSame($expected, $this->service->snakeToCamel($input));
    }

    public static function snakeToCamelProvider(): array
    {
        return [
            'simple snake_case' => ['title_consent_modal', 'titleConsentModal'],
            'single word' => ['title', 'title'],
            'multiple underscores' => ['iframe_embed_url', 'iframeEmbedUrl'],
        ];
    }

    #[Test]
    public function getApiFieldNameReturnsStringForSimpleMapping(): void
    {
        $result = $this->service->getApiFieldName('simple_field');

        self::assertSame('simple_field', $result);
    }

    #[Test]
    public function getApiFieldNameReturnsMappingFromArray(): void
    {
        $mapping = [
            'special' => 'strip-tags',
            'mapping' => 'description_consent_modal',
        ];

        $result = $this->service->getApiFieldName($mapping);

        self::assertSame('description_consent_modal', $result);
    }

    #[Test]
    public function hasSpecialHandlingReturnsTrueForArrayWithSpecial(): void
    {
        $mapping = [
            'special' => 'strip-tags',
            'mapping' => 'field',
        ];

        self::assertTrue($this->service->hasSpecialHandling($mapping));
    }

    #[Test]
    public function hasSpecialHandlingReturnsFalseForString(): void
    {
        self::assertFalse($this->service->hasSpecialHandling('simple_field'));
    }

    #[Test]
    public function hasSpecialHandlingReturnsFalseForArrayWithoutSpecial(): void
    {
        $mapping = ['mapping' => 'field'];

        self::assertFalse($this->service->hasSpecialHandling($mapping));
    }

    #[Test]
    public function getSpecialHandlingTypeReturnsTypeForArrayWithSpecial(): void
    {
        $mapping = [
            'special' => 'normalize-line-breaks',
            'mapping' => 'field',
        ];

        self::assertSame('normalize-line-breaks', $this->service->getSpecialHandlingType($mapping));
    }

    #[Test]
    public function getSpecialHandlingTypeReturnsNullForString(): void
    {
        self::assertNull($this->service->getSpecialHandlingType('simple_field'));
    }

    /**
     * Every flag field the API delivers as a JSON boolean needs the
     * int-to-bool handling, otherwise the local int value never matches and
     * the record shows up as changed on every update check.
     */
    #[Test]
    #[DataProvider('booleanFlagFieldProvider')]
    public function booleanFlagFieldsUseIntToBoolHandling(string $endpoint, string $localField): void
    {
        $mapping = $this->service->getFieldMapping($endpoint);

        self::assertArrayHasKey($localField, $mapping);
        self::assertTrue($this->service->hasSpecialHandling($mapping[$localField]));
        self::assertSame('int-to-bool', $this->service->getSpecialHandlingType($mapping[$localField]));
    }

    public static function booleanFlagFieldProvider(): array
    {
        return [
            'categories isRequired' => ['categories', 'isRequired'],
            'cookie httpOnly' => ['cookie', 'httpOnly'],
            'cookie secure' => ['cookie', 'secure'],
            'cookie isRegex' => ['cookie', 'isRegex'],
        ];
    }

    /**
     * The special handling must not change the API field name a mapping
     * resolves to.
     */
    #[Test]
    #[DataProvider('booleanFlagApiFieldProvider')]
    public function booleanFlagFieldsKeepTheirApiFieldName(
        string $endpoint,
        string $localField,
        string $expectedApiField
    ): void {
        $mapping = $this->service->getFieldMapping($endpoint);

        self::assertSame($expectedApiField, $this->service->getApiFieldName($mapping[$localField]));
    }

    public static function booleanFlagApiFieldProvider(): array
    {
        return [
            'categories isRequired' => ['categories', 'isRequired', 'is_required'],
            'cookie httpOnly' => ['cookie', 'httpOnly', 'http_only'],
            'cookie secure' => ['cookie', 'secure', 'secure'],
            'cookie isRegex' => ['cookie', 'isRegex', 'is_regex'],
        ];
    }
}
