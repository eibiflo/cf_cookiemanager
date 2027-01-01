<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service;

use CodingFreaks\CfCookiemanager\Domain\Repository\CookieServiceRepository;
use CodingFreaks\CfCookiemanager\Service\FieldMappingService;
use CodingFreaks\CfCookiemanager\Service\InsertService;
use CodingFreaks\CfCookiemanager\Service\TransformationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class InsertServiceTest extends UnitTestCase
{
    /**
     * The backend module posts the changes as form data, where null becomes the string "null".
     */
    #[Test]
    public function anEmptyValueOfTheApiIsStoredAsAnEmptyString(): void
    {
        $inserted = [];
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('insert')->willReturnCallback(
            static function (string $table, array $data) use (&$inserted): int {
                $inserted = $data;
                return 1;
            }
        );
        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);
        GeneralUtility::addInstance(ConnectionPool::class, $connectionPool);

        $subject = new InsertService(
            $this->createMock(SiteFinder::class),
            new FieldMappingService(),
            new TransformationService(),
            $this->createMock(CookieServiceRepository::class),
        );
        $subject->insertServices([
            'entry' => 'services',
            'changes' => ['identifier' => 'example', 'name' => 'Example', 'pre_consent_code' => 'null', 'opt_in_code' => 'null'],
            'languageKey' => 0,
            'storage' => 1,
        ]);

        self::assertSame('Example', $inserted['name']);
        self::assertSame('', $inserted['pre_consent_code']);
        self::assertSame('', $inserted['opt_in_code']);
    }

    public static function lifetimeProvider(): array
    {
        return [
            'JSON of the setup wizard' => [1800, 1800],
            'form data of the update check' => ['1800', 1800],
            'session' => ['0', 0],
            'unknown in JSON' => [null, null],
            'unknown in form data' => ['null', null],
            'unknown in empty form data' => ['', null],
        ];
    }

    #[Test]
    #[DataProvider('lifetimeProvider')]
    public function aNewCookieTakesItsLifetimeFromTheApi(mixed $expiry, ?int $expected): void
    {
        $subject = new InsertService(
            $this->createStub(SiteFinder::class),
            new FieldMappingService(),
            new TransformationService(),
            $this->createStub(CookieServiceRepository::class),
        );
        $data = (new \ReflectionMethod($subject, 'buildInsertData'))->invoke(
            $subject,
            ['name' => 'example', 'service_identifier' => 'example', 'expiry' => $expiry],
            'cookie'
        );

        self::assertArrayHasKey('lifetime', $data);
        self::assertSame($expected, $data['lifetime']);
        self::assertArrayNotHasKey('expiry', $data);
    }

    public static function storageTypeProvider(): array
    {
        return [
            'Local Storage' => [['storage_type' => 'local'], 'local'],
            'Session Storage' => [['storage_type' => 'session'], 'session'],
            'a cookie' => [['storage_type' => 'cookie'], 'cookie'],
            'unknown in JSON' => [['storage_type' => null], ''],
            'unknown in form data' => [['storage_type' => 'null'], ''],
            'not a type' => [['storage_type' => 'indexeddb'], ''],
            'a platform from before the field' => [[], ''],
        ];
    }

    #[Test]
    #[DataProvider('storageTypeProvider')]
    public function aNewCookieTakesItsStorageTypeFromTheApi(array $api, string $expected): void
    {
        $subject = new InsertService(
            $this->createStub(SiteFinder::class),
            new FieldMappingService(),
            new TransformationService(),
            $this->createStub(CookieServiceRepository::class),
        );
        $data = (new \ReflectionMethod($subject, 'buildInsertData'))->invoke(
            $subject,
            $api + ['name' => 'example', 'service_identifier' => 'example'],
            'cookie'
        );

        self::assertSame($expected, $data['storage_type']);
    }
}
