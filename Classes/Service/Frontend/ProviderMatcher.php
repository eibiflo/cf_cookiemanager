<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Service\Frontend;

/**
 * Whether an address belongs to one entry of a service's provider field, and how precisely.
 *
 * The provider field stays a comma separated list (catalogue and backend form alike). Until
 * 2.3.0 every entry was searched as text anywhere in the address (str_contains). That had two
 * faults: an empty entry ("a.com,") matched every address, and "x.com" matched "panomax.com"
 * and "box.com". The match now follows the platform's UrlPatternMatcher:
 *
 * - An entry shaped like a host, optionally with a path ("x.com", ".youtube.com",
 *   "www.google.com/recaptcha", "https://cdn.example.com/") matches the host of the address
 *   at a label boundary: "x.com" matches x.com and sub.x.com, not panomax.com. A leading dot,
 *   a scheme and a trailing slash change nothing. A path matches segment by segment:
 *   "/maps" matches /maps and /maps/embed, not /mapsdata. A segment "*" stands for any one
 *   non-empty segment, and a literal segment also matches "<segment>@<version>" (npm CDN).
 * - An address without a host (relative, data:, javascript:) matches no host entry. A
 *   protocol relative address ("//www.youtube.com/embed/x") has a host.
 * - An entry that is not shaped like a host ("youtube", "maps.google.com:8080",
 *   "example.com/embed?x") keeps the text search of 2.x, so a hand maintained site stays as
 *   strict as before. The caller logs it once. The placeholders of the catalogue
 *   ("[server]", "[cookiemanager]") are searched as text too, without a log entry.
 * - Two partial matches keep what the text search of 2.x found on the same host, so a site
 *   that updates does not lose a block it had. Both rank below a full host match. A host entry
 *   without a path that names a run of whole labels inside the host ("maps.google" in
 *   maps.google.com): the caller logs it, the entry should name the host. A host match whose
 *   path starts with the entry's path inside a segment ("/pagead/conversion" in
 *   /pagead/conversion.js): catalogue entries name the requests of a service and meet its
 *   script this way, so this one is not logged.
 * - An entry that occurred in the path or query of another host ("?u=https://x.com/") no
 *   longer matches there.
 * - A host entry with a path may end in one query condition "?name=prefix", as on the platform
 *   ("www.googletagmanager.com/gtag/js?id=AW-"): host and path match as above, and the first
 *   value of the query parameter "name" of the address starts with "prefix" (case-insensitive).
 *   An address without that parameter does not match. The Google tag loads from the same path
 *   for every product, only its tag ID tells Google Ads (AW-) from Google Analytics (G-). The
 *   longer entry wins against the same path without the condition.
 *
 * Several entries of several services can match one address. The most specific one wins
 * (rank()): a host at a label boundary before a run of labels before a text match, then more
 * labels in the entry's host, then a path matched by segment before one matched inside a
 * segment, then a longer path, then a longer entry. Equal ranks go to the alphabetically first
 * service identifier, so the database order no longer decides.
 */
final class ProviderMatcher
{
    /** No match. */
    public const MATCH_NONE = 0;

    /** Text search as in 2.x, for an entry that is not shaped like a host. */
    public const MATCH_TEXT = 1;

    /** Host at a label boundary, the path starts with the entry's path inside a segment. */
    public const MATCH_PARTIAL_PATH = 2;

    /** The entry names a run of whole labels inside the host, not the host itself. */
    public const MATCH_PARTIAL_HOST = 3;

    /** Host at a label boundary, path by segment. */
    public const MATCH_HOST = 4;

    /**
     * The entries of a provider field, trimmed, without empty ones.
     *
     * @return list<string>
     */
    public function split(string $providerList): array
    {
        $entries = [];
        foreach (explode(',', $providerList) as $entry) {
            $entry = trim($entry);
            if ($entry !== '') {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * One entry prepared for matching, null for an empty one.
     *
     * text is the trimmed entry for the text search, host and path the normalized host and
     * path for a host entry (both empty otherwise). query is the condition "?name=prefix" of a
     * host entry with a path, else null. warn is true for a text entry that is no catalogue
     * placeholder.
     *
     * @return array{entry: string, isHost: bool, host: string, path: string, query: array{name: string, prefix: string}|null, labels: int, warn: bool}|null
     */
    public function compile(string $entry): ?array
    {
        $entry = trim($entry);
        if ($entry === '') {
            return null;
        }

        $normalized = strtolower($entry);
        $normalized = (string)preg_replace('#^(?:https?:)?//#', '', $normalized);
        $normalized = ltrim(rtrim($normalized, '/'), '.');

        $query = null;
        if (preg_match('#^([^?]+/[^?]*)\?([a-z0-9_.-]+)=([^&\#=\s]+)$#', $normalized, $condition) === 1) {
            $normalized = rtrim($condition[1], '/');
            $query = ['name' => $condition[2], 'prefix' => $condition[3]];
        }

        $slash = strpos($normalized, '/');
        $host = $slash === false ? $normalized : substr($normalized, 0, $slash);
        $path = $slash === false ? '' : substr($normalized, $slash);

        $isHost = preg_match('/^[a-z0-9_-]+(?:\.[a-z0-9_-]+)+$/', $host) === 1
            && ($path === '' || preg_match('#^/[^?\#\s\\\\]*$#', $path) === 1);

        if (!$isHost) {
            return [
                'entry' => $entry,
                'isHost' => false,
                'host' => '',
                'path' => '',
                'query' => null,
                'labels' => 0,
                'warn' => preg_match('/^\[[^\]]*\]$/', $entry) !== 1,
            ];
        }

        return [
            'entry' => $entry,
            'isHost' => true,
            'host' => $host,
            'path' => $path,
            'query' => $query,
            'labels' => substr_count($host, '.') + 1,
            'warn' => false,
        ];
    }

    /**
     * Host and path of an address, lower case. Both are empty for an address without a host.
     *
     * url is the address as given (trimmed), for the text search. Host and path are read the
     * lenient way, so no spelling a browser still loads from the vendor slips through: HTML
     * entities decoded (the legacy iframe path hands in the attribute as written), a backslash
     * read as a slash, and http, https, ws, wss and ftp with any number of slashes after the
     * colon read as an absolute address.
     *
     * @return array{url: string, host: string, path: string, query: string}
     */
    public function parseUrl(string $url): array
    {
        $url = trim($url);
        $address = str_replace('\\', '/', trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $parsed = false;

        if (str_starts_with($address, '//')) {
            $parsed = parse_url('https:' . $address);
        } elseif (preg_match('#^(https?|wss?|ftp):/*(.*)$#is', $address, $special) === 1) {
            $parsed = parse_url($special[1] . '://' . $special[2]);
        } elseif (preg_match('#^[a-z][a-z0-9+.-]*://#i', $address) === 1) {
            $parsed = parse_url($address);
        }

        if (!is_array($parsed) || !isset($parsed['host'])) {
            return ['url' => $url, 'host' => '', 'path' => '', 'query' => ''];
        }

        return [
            'url' => $url,
            'host' => rtrim(strtolower($parsed['host']), '.'),
            'path' => strtolower($parsed['path'] ?? ''),
            'query' => (string)($parsed['query'] ?? ''),
        ];
    }

    /**
     * How an address matches one prepared entry, one of the MATCH_ constants.
     *
     * @param array{entry: string, isHost: bool, host: string, path: string, query: array{name: string, prefix: string}|null, labels: int, warn: bool} $entry
     * @param array{url: string, host: string, path: string, query: string} $url from parseUrl()
     */
    public function match(array $entry, array $url): int
    {
        if (!$entry['isHost']) {
            return str_contains($url['url'], $entry['entry']) ? self::MATCH_TEXT : self::MATCH_NONE;
        }

        if ($url['host'] === '') {
            return self::MATCH_NONE;
        }

        if ($url['host'] === $entry['host'] || str_ends_with($url['host'], '.' . $entry['host'])) {
            if ($entry['query'] !== null && !$this->queryMatches($url['query'], $entry['query'])) {
                return self::MATCH_NONE;
            }
            if ($this->pathMatches($url['path'], $entry['path'])) {
                return self::MATCH_HOST;
            }

            return str_starts_with($url['path'], $entry['path']) ? self::MATCH_PARTIAL_PATH : self::MATCH_NONE;
        }

        if ($entry['path'] === '' && str_contains('.' . $url['host'] . '.', '.' . $entry['host'] . '.')) {
            return self::MATCH_PARTIAL_HOST;
        }

        return self::MATCH_NONE;
    }

    /**
     * Whether an address matches one entry of a provider field, see match().
     */
    public function matches(string $url, string $entry): bool
    {
        $compiled = $this->compile($entry);

        return $compiled !== null && $this->match($compiled, $this->parseUrl($url)) !== self::MATCH_NONE;
    }

    /**
     * How specific a match is, compared element by element: how the host matched (at a label
     * boundary, as a run of labels, as text), the labels of the entry's host, whether the path
     * matched by segment, the length of the entry's path, the length of the entry.
     *
     * The host comes first: "www.googleadservices.com/pagead/conversion" names the Google Ads
     * script conversion.js more precisely than ".googleadservices.com", although its path only
     * matches inside a segment.
     *
     * @param array{entry: string, isHost: bool, host: string, path: string, query: array{name: string, prefix: string}|null, labels: int, warn: bool} $entry
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int}
     */
    public function rank(array $entry, int $match): array
    {
        $host = match ($match) {
            self::MATCH_HOST, self::MATCH_PARTIAL_PATH => 2,
            self::MATCH_PARTIAL_HOST => 1,
            default => 0,
        };

        return [
            $host,
            $entry['labels'],
            $match === self::MATCH_PARTIAL_PATH ? 0 : 1,
            strlen($entry['path']),
            strlen($entry['entry']),
        ];
    }

    /**
     * Whether the first value of the parameter named in the condition starts with its prefix.
     * Name and value are URL decoded, the prefix is compared case-insensitively.
     *
     * @param array{name: string, prefix: string} $condition
     */
    private function queryMatches(string $query, array $condition): bool
    {
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            if (strtolower(urldecode($parts[0])) !== $condition['name']) {
                continue;
            }

            return str_starts_with(strtolower(urldecode($parts[1] ?? '')), $condition['prefix']);
        }

        return false;
    }

    /**
     * Segment by segment from the start of the path. An empty entry path matches every path.
     */
    private function pathMatches(string $urlPath, string $entryPath): bool
    {
        $entryPath = rtrim($entryPath, '/');
        if ($entryPath === '') {
            return true;
        }
        if (!str_starts_with($urlPath, '/')) {
            return false;
        }

        $entrySegments = explode('/', substr($entryPath, 1));
        $urlSegments = explode('/', substr($urlPath, 1));
        if (count($urlSegments) < count($entrySegments)) {
            return false;
        }

        foreach ($entrySegments as $index => $segment) {
            $urlSegment = $urlSegments[$index];
            $matches = $segment === '*'
                ? $urlSegment !== ''
                : $urlSegment === $segment || ($segment !== '' && str_starts_with($urlSegment, $segment . '@'));
            if (!$matches) {
                return false;
            }
        }

        return true;
    }
}
