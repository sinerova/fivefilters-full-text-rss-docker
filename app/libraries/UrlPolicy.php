<?php
declare(strict_types=1);

/** Which addresses the operator lets the service fetch: allowed_hosts, or else allowed_urls, or else not blocked_urls. */
final readonly class UrlPolicy
{
    public function __construct(private Options $options)
    {
    }

    public function allows(string $url): bool
    {
        $options = $this->options;
        $allowed = match (true) {
            $options->allowed_hosts !== [] => HostList::urlMatches($url, $options->allowed_hosts),
            $options->allowed_urls !== [] => self::containsAny($url, $options->allowed_urls),
            default => !self::containsAny($url, $options->blocked_urls),
        };
        if (!$allowed) {
            Debug::log("URL blocked: $url");
        }
        return $allowed;
    }

    /** @param list<string> $parts */
    private static function containsAny(string $url, array $parts): bool
    {
        return array_any($parts, static fn(string $part) => self::contains($url, $part));
    }

    /** Is $part, an entry of allowed_urls or blocked_urls, in $url? The entry may be international (bücher.example/café). */
    public static function contains(string $url, string $part): bool
    {
        if (stristr($url, $part) !== false) {
            return true;
        }
        $unicode = preg_match('/[^\x00-\x7F]/', $part) === 1 ? Uri\WhatWg\Url::parse($url)?->toUnicodeString() : null;
        return $unicode !== null && mb_stripos(rawurldecode($unicode), $part, 0, 'UTF-8') !== false;
    }
}
