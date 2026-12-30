<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Unit\Service;

use CodingFreaks\CfCookiemanager\Domain\Repository\CookieServiceRepository;
use CodingFreaks\CfCookiemanager\Service\FieldMappingService;
use CodingFreaks\CfCookiemanager\Service\InsertService;
use CodingFreaks\CfCookiemanager\Service\TransformationService;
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
            new TransformationService(new FieldMappingService()),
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
}
