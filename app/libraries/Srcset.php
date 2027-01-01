<?php
declare(strict_types=1);

use Uri\WhatWg\Url;

/** srcset attributes: relative URLs made absolute, and only http(s) ones kept. */
final class Srcset
{
    public const int MAX_LENGTH = 16384;
    public const int MAX_CANDIDATES = 50;

    /**
     * $srcset with every URL made absolute against $base. Candidates that are not http(s) then, or whose descriptor is not
     * "<n>w" or "<n>x", are dropped. Returns '' if nothing usable is left or the value is oversized.
     */
    public static function absolutize(string $srcset, string|Url $base): string
    {
        // an invalid base resolves nothing, so relative URLs are dropped as without one
        return self::filter($srcset, is_string($base) ? Url::parse($base) : $base);
    }

    /**
     * Like absolutize(), but without a base: relative URLs are dropped too. For the XSS filter, so that what was not made
     * absolute cannot have javascript:, data: or file:// candidates.
     */
    public static function sanitize(string $srcset): string
    {
        return self::filter($srcset, null);
    }

    private static function filter(string $srcset, ?Url $base): string
    {
        if (strlen($srcset) > self::MAX_LENGTH) {
            return '';
        }
        $kept = [];
        foreach (self::parse($srcset) as [$url, $descriptor]) {
            if (preg_match('!^https?://!i', $url) !== 1) {
                $url = ($base === null ? null : Url::parse($url, $base))?->toAsciiString() ?? '';
            }
            if (preg_match('!^https?://\S*[^\s,]$!i', $url) === 1 && preg_match('/^(\d+(\.\d+)?[wx])?$/iD', $descriptor) === 1) {
                $kept[] = rtrim("$url $descriptor");
            }
        }
        return implode(', ', $kept);
    }

    /**
     * Follows the HTML parsing rules in outline: a candidate URL is a run of non-whitespace (it may contain commas), trailing
     * commas end the candidate, and the descriptor runs to the next comma outside parentheses.
     *
     * @return list<array{string, string}> URLs and their descriptors
     */
    public static function parse(string $srcset): array
    {
        preg_match_all('/[\s,]*+(?:(\S*[^\s,]),+(?=\s|$)|(\S+)((?:\([^)]*+\)?|[^,(])*+))/', $srcset, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $candidates = [];
        foreach (array_slice($matches, 0, self::MAX_CANDIDATES) as $match) {
            $candidates[] = [$match[1] ?? $match[2] ?? '', trim($match[3] ?? '')];
        }
        return $candidates;
    }
}
