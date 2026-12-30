<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Service;

use CodingFreaks\CfCookiemanager\Utility\CookieLifetimeUtility;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Fills in the cookie lifetimes an installation does not have yet.
 *
 * Up to 2.2.0 the preset import left the lifetime out, so every preset cookie of an updated
 * installation misses it. One click for all of them, instead of one per cookie and language.
 */
final class CookieLifetimeImportService
{
    private const TABLE = 'tx_cfcookiemanager_domain_model_cookie';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
    ) {}

    /**
     * How many cookie records {@see fill()} would change, over all languages.
     *
     * @param int $storageUid The storage page UID
     * @param array $apiCookies The cookies of the API, the language does not matter
     */
    public function countMissing(int $storageUid, array $apiCookies): int
    {
        return count($this->findMissing($storageUid, $apiCookies));
    }

    /**
     * Writes the lifetime of the API into every cookie record that has none.
     *
     * A record with a lifetime, with a value in the previous field "expiry" or excluded from
     * updates stays as it is.
     *
     * @param int $storageUid The storage page UID
     * @param array $apiCookies The cookies of the API, the language does not matter
     * @return int The number of changed records
     */
    public function fill(int $storageUid, array $apiCookies): int
    {
        $uidsByLifetime = [];
        foreach ($this->findMissing($storageUid, $apiCookies) as $uid => $lifetime) {
            $uidsByLifetime[$lifetime][] = $uid;
        }

        $changed = 0;
        foreach ($uidsByLifetime as $lifetime => $uids) {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
            $changed += (int)$queryBuilder
                ->update(self::TABLE)
                ->set('lifetime', $lifetime, true, Connection::PARAM_INT)
                ->where(
                    $queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)),
                )
                ->executeStatement();
        }

        return $changed;
    }

    /**
     * @return array<int, int> The lifetime of the API in seconds by the UID of the cookie record
     */
    private function findMissing(int $storageUid, array $apiCookies): array
    {
        $lifetimes = [];
        foreach ($apiCookies as $apiCookie) {
            $lifetime = CookieLifetimeUtility::normalize($apiCookie['expiry'] ?? null);
            if ($lifetime !== null) {
                $lifetimes[$apiCookie['service_identifier'] . '|' . $apiCookie['name']] = $lifetime;
            }
        }

        // Hidden records are included, they would miss the lifetime once somebody shows them again
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder
            ->select('uid', 'name', 'service_identifier', 'expiry')
            ->from(self::TABLE)
            ->where(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($storageUid, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('deleted', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('exclude_from_update', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->isNull('lifetime'),
            )
            ->executeQuery()
            ->fetchAllAssociative();

        $missing = [];
        foreach ($rows as $row) {
            $key = $row['service_identifier'] . '|' . $row['name'];
            if (empty($row['expiry']) && isset($lifetimes[$key])) {
                $missing[(int)$row['uid']] = $lifetimes[$key];
            }
        }

        return $missing;
    }
}
