<?php

declare(strict_types=1);

namespace CodingFreaks\CfCookiemanager\Utility;

use CodingFreaks\CfCookiemanager\Domain\Model\Cookie;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;

/**
 * The lifetime of a cookie, in seconds and as the visitor reads it.
 *
 * The field "lifetime" tells three states apart: null is "not known", 0 is a session cookie, any
 * other number is seconds. Its predecessor "expiry" could not: 0 stood for both, and a number was
 * days when typed by hand and seconds when it came from a scan. It is still read as long as
 * "lifetime" is empty.
 *
 * An entry of Local or Session Storage ("storage_type") lasts until it is deleted or the tab is
 * closed, whatever the number says.
 */
final class CookieLifetimeUtility
{
    private const DAY = 86400;

    /** The average length of a month and a year, so 12 months are one year */
    private const MONTH = 2629800;
    private const YEAR = 31557600;

    /** Ten years. A higher number in "expiry" can only be seconds */
    private const EXPIRY_DAYS_LIMIT = 3650;

    /** How far a rounded value may be off, "6 months" for 180 days is fine, "2 months" for 75 is not */
    private const TOLERANCE = 0.02;

    /**
     * The lifetime of a cookie record in seconds.
     *
     * @return int|null Seconds, 0 for a session cookie, null when it is not known
     */
    public static function seconds(Cookie $cookie): ?int
    {
        if ($cookie->getLifetime() !== null) {
            return max(0, $cookie->getLifetime());
        }

        $expiry = $cookie->getExpiry();
        if (!is_numeric($expiry) || (int)$expiry <= 0) {
            return null;
        }

        // The scan import wrote seconds, and it is the only one that leaves the description empty
        // and fills in the domain
        $isFromScan = $cookie->getDescription() === '' && $cookie->getDomain() !== '';

        return $isFromScan || (int)$expiry > self::EXPIRY_DAYS_LIMIT
            ? (int)$expiry
            : (int)$expiry * self::DAY;
    }

    /**
     * What a source outside of the database says (preset API, scan, form data of the module).
     *
     * @param mixed $value Seconds, "session" or anything else for "not known"
     * @return int|null Seconds, 0 for a session cookie, null when it is not known
     */
    public static function normalize(mixed $value): ?int
    {
        if ($value === 'session') {
            return 0;
        }

        return is_numeric($value) && (int)$value >= 0 ? (int)$value : null;
    }

    /**
     * The lifetime of a cookie as the banner shows it, in the words of the platform's own banner.
     *
     * Web Storage has no lifetime of its own, a number on such a record is not shown.
     *
     * @param Cookie $cookie The cookie in the language of the banner
     * @param Cookie|null $defaultCookie The cookie in the default language, for a missing lifetime
     */
    public static function label(Cookie $cookie, ?Cookie $defaultCookie = null): string
    {
        if (trim($cookie->getLifetimeText()) !== '') {
            return htmlspecialchars(trim($cookie->getLifetimeText()));
        }

        // Projects that turned "expiry" into a text field keep their text
        $expiry = $cookie->getExpiry();
        if ($cookie->getLifetime() === null && is_string($expiry) && trim($expiry) !== '' && !is_numeric($expiry)) {
            return $expiry;
        }

        $webStorage = self::webStorage($cookie, $defaultCookie);
        if ($webStorage !== '') {
            return self::translate($webStorage === 'local' ? 'lifetime_local' : 'lifetime_tab');
        }

        $seconds = self::seconds($cookie) ?? ($defaultCookie !== null ? self::seconds($defaultCookie) : null);

        return $seconds === null ? self::translate('lifetime_unknown') : self::format($seconds);
    }

    /**
     * "Local Storage" or "Session Storage" as the banner shows it, an empty string for a cookie.
     *
     * @param Cookie $cookie The cookie in the language of the banner
     * @param Cookie|null $defaultCookie The cookie in the default language, for a missing type
     */
    public static function storageName(Cookie $cookie, ?Cookie $defaultCookie = null): string
    {
        $webStorage = self::webStorage($cookie, $defaultCookie);

        return $webStorage === '' ? '' : self::translate('storage_' . $webStorage);
    }

    /**
     * @return string "local", "session" or an empty string for a cookie and for a type nobody knows
     */
    public static function webStorage(Cookie $cookie, ?Cookie $defaultCookie = null): string
    {
        $type = self::normalizeStorageType($cookie->getStorageType());
        if ($type === '' && $defaultCookie !== null) {
            $type = self::normalizeStorageType($defaultCookie->getStorageType());
        }

        return $type === 'cookie' ? '' : $type;
    }

    /**
     * @param mixed $value What the API, the form data of the module or the record says
     * @return string "cookie", "local", "session" or an empty string for "not known"
     */
    public static function normalizeStorageType(mixed $value): string
    {
        return is_string($value) && in_array($value, ['cookie', 'local', 'session'], true) ? $value : '';
    }

    /**
     * Seconds as a translated text such as "30 minutes" or "6 months", "Session" for 0.
     */
    public static function format(int $seconds): string
    {
        [$unit, $value] = self::split($seconds);

        return $unit === 'session'
            ? self::translate('lifetime_session')
            : self::translate('lifetime_' . $unit . ($value === 1 ? '' : 's'), [$value]);
    }

    /**
     * Whether a visitor reads the same for both. A scan measures a second less than the provider
     * set, which is no difference worth reporting.
     */
    public static function isSame(int $first, int $second): bool
    {
        return self::split($first) === self::split($second);
    }

    /**
     * Seconds as whole days for the platform, rounded up because 0 means session there too.
     *
     * @return int|null Null when the lifetime is not known
     */
    public static function days(?int $seconds): ?int
    {
        return $seconds === null ? null : (int)ceil($seconds / self::DAY);
    }

    /**
     * @param list<int> $arguments
     */
    private static function translate(string $key, array $arguments = []): string
    {
        return (string)LocalizationUtility::translate('frontend_cookie_' . $key, 'cf_cookiemanager', $arguments);
    }

    /**
     * The largest unit that states the lifetime without distorting it.
     *
     * @return array{0: string, 1: int}
     */
    private static function split(int $seconds): array
    {
        if ($seconds <= 0) {
            return ['session', 0];
        }

        foreach (['year' => self::YEAR, 'month' => self::MONTH, 'day' => self::DAY, 'hour' => 3600, 'minute' => 60] as $unit => $length) {
            $value = (int)round($seconds / $length);
            if ($value < 1) {
                continue;
            }
            $isClose = abs($value * $length - $seconds) <= $seconds * self::TOLERANCE;
            // From ten on, a rounded number of days, hours or minutes is precise enough
            if ($isClose || ($value >= 10 && $length <= self::DAY)) {
                return [$unit, $value];
            }
        }

        return ['second', $seconds];
    }
}
