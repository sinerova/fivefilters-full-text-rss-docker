<?php
declare(strict_types=1);

/**
 * Host name matching for the allowed_hosts option.
 *
 * A host matches an entry when it is equal to it or is a subdomain of it
 * (comparison at label boundaries, never a substring match). Case, a trailing dot
 * and IDN spelling are ignored.
 */
final class HostList
{
    public static function normalise(string $host): string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        $isAscii = preg_match('/[^\x00-\x7f]/', $host) !== 1;
        return ($isAscii ? null : Uri\WhatWg\Url::parse("http://$host/")?->getAsciiHost()) ?? $host;
    }

    /** @param list<string> $list */
    public static function matches(string $host, array $list): bool
    {
        $host = self::normalise($host);
        return $host !== '' && array_any($list, static function (string $entry) use ($host): bool {
            $entry = ltrim(self::normalise($entry), '.');
            return $entry !== '' && str_ends_with(".$host", ".$entry");
        });
    }

    /**
     * True if the URL's host is covered by $list. URLs without a host never match.
     *
     * @param list<string> $list
     */
    public static function urlMatches(string $url, array $list): bool
    {
        return self::matches((string)parse_url($url, PHP_URL_HOST), $list);
    }
}
