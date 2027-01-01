<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Service;

use CodingFreaks\CfCookiemanager\Utility\CookieLifetimeUtility;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Fills in the cookie lifetimes and storage types an installation does not have yet.
 *
 * Up to 2.2.0 the preset import left both out, so every preset cookie of an updated
 * installation misses them. One click for all of them, instead of one per cookie and language.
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
     * Writes the lifetime and the storage type of the API into every cookie record that has none.
     *
     * A record with a lifetime, with a value in the previous field "expiry" or excluded from
     * updates stays as it is. The storage type of Web Storage is also added to a record with the
     * same lifetime as the API, but not to one with its own: the banner would stop showing it.
     *
     * @param int $storageUid The storage page UID
     * @param array $apiCookies The cookies of the API, the language does not matter
     * @return int The number of changed records
     */
    public function fill(int $storageUid, array $apiCookies): int
    {
        $uidsByValues = [];
        foreach ($this->findMissing($storageUid, $apiCookies) as $uid => $values) {
            $uidsByValues[json_encode($values, JSON_THROW_ON_ERROR)][] = $uid;
        }

        $changed = 0;
        foreach ($uidsByValues as $values => $uids) {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
            $queryBuilder
                ->update(self::TABLE)
                ->where(
                    $queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)),
                );
            foreach (json_decode($values, true, 2, JSON_THROW_ON_ERROR) as $column => $value) {
                $queryBuilder->set($column, $value, true, is_int($value) ? Connection::PARAM_INT : Connection::PARAM_STR);
            }
            $changed += (int)$queryBuilder->executeStatement();
        }

        return $changed;
    }

    /**
     * @return array<int, array{lifetime?: int, storage_type?: string}> The missing values by the UID of the cookie record
     */
    private function findMissing(int $storageUid, array $apiCookies): array
    {
        $known = [];
        foreach ($apiCookies as $apiCookie) {
            $storageType = CookieLifetimeUtility::normalizeStorageType($apiCookie['storage_type'] ?? null);
            $key = $apiCookie['service_identifier'] . '|' . $apiCookie['name'];
            $known[$key] = [
                // A name can be listed twice, a missing lifetime says nothing against a known one
                'lifetime' => CookieLifetimeUtility::normalize($apiCookie['expiry'] ?? null) ?? $known[$key]['lifetime'] ?? null,
                // "cookie" reads the same as no type, so it is nothing to fill in
                'storage_type' => $storageType === 'cookie' ? '' : $storageType,
            ];
        }

        // Hidden records are included, they would miss the values once somebody shows them again
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder
            ->select('uid', 'name', 'service_identifier', 'expiry', 'lifetime', 'storage_type')
            ->from(self::TABLE)
            ->where(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($storageUid, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('deleted', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('exclude_from_update', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->isNull('lifetime'),
                    $queryBuilder->expr()->eq('storage_type', $queryBuilder->createNamedParameter('')),
                ),
            )
            ->executeQuery()
            ->fetchAllAssociative();

        $missing = [];
        foreach ($rows as $row) {
            $api = $known[$row['service_identifier'] . '|' . $row['name']] ?? null;
            if ($api === null) {
                continue;
            }

            $hasNoLifetime = $row['lifetime'] === null && empty($row['expiry']);
            $values = [];
            if ($hasNoLifetime && $api['lifetime'] !== null) {
                $values['lifetime'] = $api['lifetime'];
            }
            $isOfTheApi = $hasNoLifetime || ($row['lifetime'] !== null && (int)$row['lifetime'] === $api['lifetime']);
            if ($row['storage_type'] === '' && $api['storage_type'] !== '' && $isOfTheApi) {
                $values['storage_type'] = $api['storage_type'];
            }
            if ($values !== []) {
                $missing[(int)$row['uid']] = $values;
            }
        }

        return $missing;
    }
}
