<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Functional\Service;

use CodingFreaks\CfCookiemanager\Domain\Model\Cookie;
use CodingFreaks\CfCookiemanager\Service\CookieLifetimeImportService;
use CodingFreaks\CfCookiemanager\Utility\CookieLifetimeUtility;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Extbase\Persistence\Generic\Mapper\DataMapper;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class CookieLifetimeImportServiceTest extends FunctionalTestCase
{
    private const TABLE = 'tx_cfcookiemanager_domain_model_cookie';

    /** Required by the extension, see AutoconfigurationTranslationTest */
    protected array $coreExtensionsToLoad = ['install'];

    protected array $testExtensionsToLoad = ['codingfreaks/cf-cookiemanager'];

    #[Test]
    public function onlyRecordsWithoutAnyLifetimeAreFilledInEveryLanguage(): void
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);
        // The rows leave out columns that have no default in strict mode
        $connection->executeStatement("SET SESSION sql_mode = ''");
        $rows = [
            1 => [],
            2 => ['sys_language_uid' => 1, 'l10n_parent' => 1],
            3 => ['name' => 'session'],
            4 => ['name' => 'unknown'],
            5 => ['name' => 'known', 'lifetime' => 60],
            6 => ['name' => 'previousField', 'expiry' => 30],
            7 => ['name' => 'excluded', 'exclude_from_update' => 1],
            8 => ['name' => 'otherSite', 'pid' => 2],
            9 => ['name' => 'removed', 'deleted' => 1],
            10 => ['name' => 'localStorage'],
            11 => ['name' => 'localStorage', 'sys_language_uid' => 1, 'l10n_parent' => 10],
            12 => ['name' => 'localStorageKnown', 'lifetime' => 1800],
            13 => ['name' => 'localStorageOwn', 'lifetime' => 60],
            14 => ['name' => 'localStorageByHand', 'storage_type' => 'cookie', 'lifetime' => 1800],
            15 => ['name' => 'localStorageExcluded', 'exclude_from_update' => 1],
        ];
        foreach ($rows as $uid => $row) {
            $connection->insert(self::TABLE, $row + ['uid' => $uid, 'pid' => 1, 'name' => 'plain', 'service_identifier' => 'example', 'description' => '']);
        }
        $apiCookies = [['service_identifier' => 'example', 'name' => 'session', 'expiry' => 0], ['service_identifier' => 'example', 'name' => 'unknown', 'expiry' => null]];
        foreach (['plain', 'known', 'previousField', 'excluded', 'otherSite', 'removed'] as $name) {
            $apiCookies[] = ['service_identifier' => 'example', 'name' => $name, 'expiry' => 1800];
        }
        $apiCookies[] = ['service_identifier' => 'example', 'name' => 'localStorage', 'expiry' => null, 'storage_type' => 'local'];
        // Listed twice: the second row without a lifetime takes nothing away
        $apiCookies[] = ['service_identifier' => 'example', 'name' => 'plain', 'expiry' => null, 'storage_type' => 'cookie'];
        foreach (['Known', 'Own', 'ByHand', 'Excluded'] as $name) {
            $apiCookies[] = ['service_identifier' => 'example', 'name' => 'localStorage' . $name, 'expiry' => 1800, 'storage_type' => 'local'];
        }
        $subject = $this->get(CookieLifetimeImportService::class);

        self::assertSame(6, $subject->countMissing(1, $apiCookies));
        self::assertSame(6, $subject->fill(1, $apiCookies));
        self::assertSame(0, $subject->countMissing(1, $apiCookies));

        $queryBuilder = $connection->createQueryBuilder();
        $queryBuilder->getRestrictions()->removeAll();
        self::assertSame(
            [1 => 1800, 2 => 1800, 3 => 0, 4 => null, 5 => 60, 6 => null, 7 => null, 8 => null, 9 => null, 10 => null, 11 => null, 12 => 1800, 13 => 60, 14 => 1800, 15 => null],
            $queryBuilder->select('uid', 'lifetime')->from(self::TABLE)->orderBy('uid')->executeQuery()->fetchAllKeyValue()
        );
        self::assertSame(
            [10 => 'local', 11 => 'local', 12 => 'local', 14 => 'cookie'],
            array_filter($queryBuilder->select('uid', 'storage_type')->executeQuery()->fetchAllKeyValue())
        );
    }

    #[Test]
    public function aRecordTellsTheBannerWhereItsEntryIsStored(): void
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);
        $connection->executeStatement("SET SESSION sql_mode = ''");
        foreach ([1 => 'local', 2 => 'session', 3 => ''] as $uid => $storageType) {
            $connection->insert(self::TABLE, ['uid' => $uid, 'pid' => 1, 'name' => 'plain', 'description' => '', 'storage_type' => $storageType]);
        }

        $rows = $connection->select(['*'], self::TABLE, [], [], ['uid' => 'ASC'])->fetchAllAssociative();
        $shown = array_map(
            static fn(Cookie $cookie): array => [CookieLifetimeUtility::label($cookie), CookieLifetimeUtility::storageName($cookie)],
            $this->get(DataMapper::class)->map(Cookie::class, $rows)
        );

        self::assertSame([['Until deleted', 'Local Storage'], ['Until the tab is closed', 'Session Storage'], ['Not specified', '']], $shown);
    }
}
