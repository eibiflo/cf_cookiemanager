<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Tests\Functional\Service;

use CodingFreaks\CfCookiemanager\Service\CookieLifetimeImportService;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class CookieLifetimeImportServiceTest extends FunctionalTestCase
{
    private const TABLE = 'tx_cfcookiemanager_domain_model_cookie';

    /** Required by the extension, see AutoconfigurationTranslationTest */
    protected array $coreExtensionsToLoad = ['dashboard', 'install'];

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
        ];
        foreach ($rows as $uid => $row) {
            $connection->insert(self::TABLE, $row + ['uid' => $uid, 'pid' => 1, 'name' => 'plain', 'service_identifier' => 'example', 'description' => '']);
        }
        $apiCookies = [['service_identifier' => 'example', 'name' => 'session', 'expiry' => 0], ['service_identifier' => 'example', 'name' => 'unknown', 'expiry' => null]];
        foreach (['plain', 'known', 'previousField', 'excluded', 'otherSite', 'removed'] as $name) {
            $apiCookies[] = ['service_identifier' => 'example', 'name' => $name, 'expiry' => 1800];
        }
        $subject = $this->get(CookieLifetimeImportService::class);

        self::assertSame(3, $subject->countMissing(1, $apiCookies));
        self::assertSame(3, $subject->fill(1, $apiCookies));
        self::assertSame(0, $subject->countMissing(1, $apiCookies));

        $queryBuilder = $connection->createQueryBuilder();
        $queryBuilder->getRestrictions()->removeAll();
        self::assertSame(
            [1 => 1800, 2 => 1800, 3 => 0, 4 => null, 5 => 60, 6 => null, 7 => null, 8 => null, 9 => null],
            $queryBuilder->select('uid', 'lifetime')->from(self::TABLE)->orderBy('uid')->executeQuery()->fetchAllKeyValue()
        );
    }
}
