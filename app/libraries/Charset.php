<?php
declare(strict_types=1);

/** The character set of pages and feeds, and their conversion to UTF-8. */
final class Charset
{
    /** The character set named by the last Content-Type header, if its type matches the regular expression $type. */
    public static function named(string $headers, string $type = ''): ?string
    {
        if (preg_match_all('/^Content-Type:(.*)$/im', $headers, $match) < 1) {
            return null;
        }
        $found = preg_match('!^\s*' . $type . '.*?;\s*charset\s*=\s*["\']?\s*([^\s"\';]+)!i', (string)end($match[1]), $match);
        return $found === 1 ? $match[1] : null;
    }

    /**
     * $html converted to UTF-8, from the character set named by its headers, or else by its XML declaration or a <meta>.
     * Names we cannot convert from are ignored, as browsers do: some sites send 'none' or 'utf8mb4'.
     */
    public static function toUtf8(string $html, string $headers): string
    {
        $head = substr($html, 0, 50000);
        preg_match('/^<\?xml\s[^>]*?\bencoding\s*=\s*["\']([^"\']+)/', $head, $declaration);
        preg_match_all('/<meta\s[^>]*?\bcharset\s*=\s*["\']?\s*([^\s"\'\/;>]+)/i', $head, $meta);
        $charsets = [self::named($headers), $declaration[1] ?? null, ...$meta[1]];
        foreach (array_filter($charsets, is_string(...)) as $charset) {
            $converted = self::convert($html, $charset);
            if ($converted !== null) {
                Debug::log("Character encoding: $charset");
                return $converted;
            }
            Debug::log("Character encoding not recognised, ignoring: $charset");
        }
        $charset = self::guess($html);
        Debug::log("No character encoding found, so treating as $charset");
        return self::convert($html, $charset) ?? $html;
    }

    /** Null if we cannot convert from $charset. */
    private static function convert(string $html, string $charset): ?string
    {
        $charset = strtolower($charset);
        if ($charset === 'utf-8' || $charset === 'utf8') {
            return $html;
        }
        // Browsers read these as windows-1252, which has printable characters in place of control characters.
        if (in_array($charset, ['iso-8859-1', 'iso-8850-1', 'us-ascii', 'ascii'], true)) {
            $charset = 'windows-1252';
        }
        $converted = \SimplePie\Misc::change_encoding($html, $charset, 'utf-8');
        return $converted === false ? null : $converted;
    }

    /**
     * The likely character set of a page that names none: UTF-8, unless most of its non-ASCII bytes are not part of
     * a UTF-8 sequence (one stray byte, e.g. from a truncated excerpt, does not make a page windows-1252).
     */
    private static function guess(string $html): string
    {
        $rest = preg_replace('/[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}/', '', $html, -1, $sequences);
        return preg_match_all('/[\x80-\xFF]/', (string)$rest) > $sequences ? 'windows-1252' : 'utf-8';
    }
}
