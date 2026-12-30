<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Service\Frontend;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The services of the banner, read once per request and root page, and which of them an
 * address belongs to.
 *
 * The middleware asks for every iframe and every script of a page. Before, each question was a
 * database query of its own. Now the provider list is read on the first question and kept for
 * the rest of the request (the service is shared, one instance per request).
 *
 * Which entry matches is decided by ProviderMatcher: a host at a label boundary, a path by
 * segment, empty entries skipped, and the most specific match of all services wins (not the
 * database order). An entry that is not shaped like a host keeps the text search of 2.x and is
 * logged once per request, so is an entry that matched only a run of labels inside the host.
 *
 * ClassifyContentEvent and the deprecated classifyContent hook stay in front of this lookup, in
 * RenderUtility::classifyContent().
 */
class ServiceClassifier implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private ProviderMatcher $matcher;

    /**
     * @var array<int, list<array{identifier: string, providers: list<array{entry: string, isHost: bool, host: string, path: string, query: array{name: string, prefix: string}|null, labels: int, warn: bool}>}>>
     */
    private array $services = [];

    /**
     * Log entries already written in this request, so a page with ten iframes logs an entry once.
     *
     * @var array<string, true>
     */
    private array $loggedWarnings = [];

    /**
     * @var array<int, array<string, bool>> identifier => required
     */
    private array $required = [];

    public function __construct(?ProviderMatcher $matcher = null)
    {
        $this->matcher = $matcher ?? new ProviderMatcher();
    }

    /**
     * The identifier of the service an address belongs to, or false if none. Of several matching
     * services the one with the most specific entry wins, equal ones go to the alphabetically
     * first identifier (ProviderMatcher::rank()).
     */
    public function classifyByProvider(string $url, int $rootPageId): string|false
    {
        $address = $this->matcher->parseUrl($url);
        $best = null;
        $bestRank = null;

        foreach ($this->services($rootPageId) as $service) {
            foreach ($service['providers'] as $provider) {
                $match = $this->matcher->match($provider, $address);
                if ($match === ProviderMatcher::MATCH_NONE) {
                    continue;
                }

                if ($match === ProviderMatcher::MATCH_PARTIAL_HOST) {
                    $this->warnOnce(
                        'labels:' . $service['identifier'] . ':' . $provider['entry'],
                        'cf_cookiemanager: provider entry "{entry}" of service "{service}" matched the host "{host}" only in part. Write the full host (for example maps.google.com) or a parent domain (google.com).',
                        ['entry' => $provider['entry'], 'service' => $service['identifier'], 'host' => $address['host']]
                    );
                }

                $rank = $this->matcher->rank($provider, $match);
                $comparison = $bestRank === null ? 1 : $rank <=> $bestRank;
                if ($comparison > 0 || ($comparison === 0 && strcmp($service['identifier'], (string)$best) < 0)) {
                    $best = $service['identifier'];
                    $bestRank = $rank;
                }
            }
        }

        return $best ?? false;
    }

    /**
     * Whether the banner of this root page has the service in one of its categories.
     */
    public function knows(string $identifier, int $rootPageId): bool
    {
        foreach ($this->services($rootPageId) as $service) {
            if ($service['identifier'] === $identifier) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the visitor cannot decline the service: it sits in a required category or is
     * read-only. Its content is never held back by a content block.
     */
    public function isRequired(string $identifier, int $rootPageId): bool
    {
        if (!isset($this->required[$rootPageId])) {
            $this->required[$rootPageId] = $this->fetchRequired($rootPageId);
        }

        return $this->required[$rootPageId][$identifier] ?? false;
    }

    /**
     * Forgets what was read, for a long running process or a test.
     */
    public function reset(): void
    {
        $this->services = [];
        $this->required = [];
        $this->loggedWarnings = [];
    }

    /**
     * The services linked to a category of the banner, with their provider entries prepared for
     * ProviderMatcher. Empty entries ("a.com,") are skipped, they matched every address before.
     *
     * @return list<array{identifier: string, providers: list<array{entry: string, isHost: bool, host: string, path: string, query: array{name: string, prefix: string}|null, labels: int, warn: bool}>}>
     */
    private function services(int $rootPageId): array
    {
        if (isset($this->services[$rootPageId])) {
            return $this->services[$rootPageId];
        }

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tx_cfcookiemanager_domain_model_cookieservice');
        $queryBuilder->select('provider', 'identifier', 'service.pid')
            ->from('tx_cfcookiemanager_domain_model_cookieservice', 'service')
            ->innerJoin(
                'service',
                'tx_cfcookiemanager_cookiecartegories_cookieservice_mm',
                'mm',
                $queryBuilder->expr()->eq('mm.uid_foreign', 'service.uid')
            )
            ->where(
                $queryBuilder->expr()->isNotNull('mm.uid_local'),
                $queryBuilder->expr()->eq('service.pid', $queryBuilder->createNamedParameter($rootPageId, Connection::PARAM_INT))
            );

        $services = [];
        foreach ($queryBuilder->executeQuery()->fetchAllAssociative() as $row) {
            $identifier = (string)($row['identifier'] ?? '');
            $providers = [];
            foreach ($this->matcher->split((string)($row['provider'] ?? '')) as $entry) {
                $provider = $this->matcher->compile($entry);
                if ($provider === null) {
                    continue;
                }
                if ($provider['warn']) {
                    $this->warnOnce(
                        'text:' . $identifier . ':' . $entry,
                        'cf_cookiemanager: provider entry "{entry}" of service "{service}" is not a host (like example.com or www.example.com/path). It is matched as text anywhere in the address, as before.',
                        ['entry' => $entry, 'service' => $identifier]
                    );
                }
                $providers[] = $provider;
            }
            $services[] = ['identifier' => $identifier, 'providers' => $providers];
        }

        return $this->services[$rootPageId] = $services;
    }

    /**
     * @return array<string, bool>
     */
    private function fetchRequired(int $rootPageId): array
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tx_cfcookiemanager_domain_model_cookieservice');
        $queryBuilder->select('service.identifier', 'service.is_readonly', 'category.is_required')
            ->from('tx_cfcookiemanager_domain_model_cookieservice', 'service')
            ->innerJoin(
                'service',
                'tx_cfcookiemanager_cookiecartegories_cookieservice_mm',
                'mm',
                $queryBuilder->expr()->eq('mm.uid_foreign', 'service.uid')
            )
            ->innerJoin(
                'mm',
                'tx_cfcookiemanager_domain_model_cookiecartegories',
                'category',
                $queryBuilder->expr()->eq('category.uid', 'mm.uid_local')
            )
            ->where(
                $queryBuilder->expr()->eq('service.pid', $queryBuilder->createNamedParameter($rootPageId, Connection::PARAM_INT))
            );

        $required = [];
        foreach ($queryBuilder->executeQuery()->fetchAllAssociative() as $row) {
            $identifier = (string)($row['identifier'] ?? '');
            $isRequired = (int)($row['is_readonly'] ?? 0) === 1 || (int)($row['is_required'] ?? 0) === 1;
            $required[$identifier] = ($required[$identifier] ?? false) || $isRequired;
        }

        return $required;
    }

    /**
     * @param array<string, string> $context
     */
    private function warnOnce(string $key, string $message, array $context): void
    {
        if (isset($this->loggedWarnings[$key])) {
            return;
        }
        $this->loggedWarnings[$key] = true;
        $this->logger?->warning($message, $context);
    }
}
