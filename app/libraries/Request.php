<?php
declare(strict_types=1);

enum Accept: string { case Auto = 'auto'; case Html = 'html'; case Feed = 'feed'; }
enum Links: string { case Preserve = 'preserve'; case Footnotes = 'footnotes'; case Remove = 'remove'; }
enum Language: int { case Ignore = 0; case Declared = 1; case GuessIfMissing = 2; case AlwaysGuess = 3; }
enum DebugOutput { case None; case Steps; case RawHtml; case ParsedHtml; }

/**
 * The form of the content in the feed.
 * @phpstan-sealed NoContent|HtmlContent|TextContent
 */
interface ContentForm {}
final readonly class NoContent implements ContentForm {}
final readonly class HtmlContent implements ContentForm {}
final readonly class TextContent implements ContentForm { public function __construct(public int $width) {} }

/** What a request asks for, as far as the options allow it. */
final readonly class Request
{
    private function __construct(
        public string $url,
        /** False: for the feed endpoint. True: for extract.php, which answers with one article. */
        public bool $isArticle,
        public DebugOutput $debug,
        /** The number (or name) of the access key in the options, if the request has a valid one. */
        public int|string|null $key,
        /** The request has the key itself, which must not stay in the address of a feed. */
        public bool $showsKey,
        public Accept $accept,
        public bool $json,
        public int $max,
        public ContentForm $content,
        public bool $summary,
        public Links $links,
        public bool $images,
        public bool $feedTitles,
        public bool $effectiveUrl,
        public bool $excludeFailed,
        public Language $language,
        public bool $filter,
        /** The page, if extract.php was given it. */
        public ?string $html,
    ) {
    }

    /** @param array<mixed> $query the request's parameters */
    public static function from(Options $options, array $query, bool $isArticle): self
    {
        $q = array_filter($query, is_string(...));
        $debug = self::debug($options, $query['debug'] ?? null);
        $url = self::url($query['url'] ?? null);
        $fullKey = array_find_key($options->api_keys, static fn(string $key) => $key !== '' && hash_equals($key, $q['key'] ?? ''));
        $key = $fullKey ?? self::keyByHash($options, $url, $q);
        if ($key === null) {
            self::refuseWithoutKey($options, $query['key'] ?? '');
        }
        if (!new UrlPolicy($options)->allows($url)) {
            throw new Refused($options->blocked_message, 403);
        }
        return new self(
            url: $url,
            isArticle: $isArticle,
            debug: $debug,
            key: $key,
            showsKey: $fullKey !== null && !$isArticle && ($q['key_redirect'] ?? '') !== '0',
            accept: self::accept($q),
            json: ($q['format'] ?? '') === 'json',
            max: self::max($options, $q['max'] ?? null, $key !== null),
            content: self::content($options, $q['content'] ?? ''),
            summary: Options::decide($options->summary, ($q['summary'] ?? '') === '1'),
            links: Links::tryFrom($q['links'] ?? '') ?? Links::Preserve,
            images: !in_array($q['images'] ?? '', ['0', 'remove'], true),
            feedTitles: Options::decide($options->favour_feed_titles, ($q['use_extracted_title'] ?? '0') === '0'),
            effectiveUrl: Options::decide($options->favour_effective_url, ($q['use_effective_url'] ?? '0') !== '0'),
            excludeFailed: Options::decide($options->exclude_items_on_fail, ($q['exc'] ?? '') === '1'),
            language: self::language($options, $q['lang'] ?? $q['l'] ?? '1'),
            filter: self::filter($options, $query['xss'] ?? null, $isArticle),
            html: $isArticle ? $q['inputhtml'] ?? null : null,
        );
    }

    private static function debug(Options $options, mixed $asked): DebugOutput
    {
        if ($asked !== null && $options->debug !== true && $options->debug !== 'user') {
            throw new Refused('Debugging is disabled.');
        }
        return match ($asked) {
            null => DebugOutput::None,
            'rawhtml' => DebugOutput::RawHtml,
            'parsedhtml' => DebugOutput::ParsedHtml,
            default => DebugOutput::Steps,
        };
    }

    private static function url(mixed $given): string
    {
        if ($given === null) {
            throw new Refused('No URL supplied');
        }
        // sec:// and feed:// are short for https:// and http://, which is also meant if there is no scheme.
        $url = (string)preg_replace(['!^sec://!i', '!^feed://!i'], ['https://', 'http://'], is_string($given) ? trim($given) : '');
        $hasScheme = preg_match('!^[a-z][a-z0-9+.\-]*://!i', $url) === 1;
        $url = SafeHttpUrl::normalise($hasScheme ? $url : "http://$url");
        if (!is_string($url)) {
            throw new Refused('Invalid URL supplied', 400);
        }
        Debug::log("Supplied URL: $url");
        return $url;
    }

    private static function refuseWithoutKey(Options $options, mixed $given): void
    {
        if ($options->key_required) {
            throw new Refused('A valid key must be supplied');
        }
        if ($given !== '') {
            throw new Refused('The entered key is invalid');
        }
    }

    /** @param array<string> $q */
    private static function accept(array $q): Accept
    {
        $default = in_array($q['html'] ?? '', ['1', 'true'], true) ? Accept::Html : Accept::Auto;
        return Accept::tryFrom(strtolower($q['accept'] ?? '')) ?? $default;
    }

    /** @param array<string> $q */
    private static function keyByHash(Options $options, string $url, array $q): ?string
    {
        $key = $q['key'] ?? '';
        $secret = $options->api_keys[$key] ?? '';
        return $secret !== '' && isset($q['hash']) && hash_equals(self::hash($secret, $url), $q['hash']) ? $key : null;
    }

    /** What proves that a link to the feed was made with the access key $secret. */
    public static function hash(string $secret, string $url): string
    {
        return sha1($secret . $url); // @phpstan-ignore disallowed.function (clients make this hash themselves)
    }

    private static function max(Options $options, ?string $asked, bool $hasKey): int
    {
        [$default, $most] = $hasKey
            ? [$options->default_entries_with_key, $options->max_entries_with_key]
            : [$options->default_entries, $options->max_entries];
        return max(1, $asked === null ? $default : min((int)$asked, $most)); // SimplePie gives all items for 0
    }

    private static function content(Options $options, string $asked): ContentForm
    {
        $width = HtmlToText::widthFromParameter($asked);
        return match (true) {
            !Options::decide($options->content, $asked !== '0') => new NoContent(),
            $width !== null => new TextContent($width),
            default => new HtmlContent(),
        };
    }

    private static function language(Options $options, string $asked): Language
    {
        return Language::tryFrom((int)($options->detect_language === 'user' ? $asked : $options->detect_language)) ?? Language::Declared;
    }

    /** extract.php filters unless the request has xss=0, and the feed endpoint only if it has xss. */
    private static function filter(Options $options, mixed $asked, bool $isArticle): bool
    {
        $filter = Options::decide($options->xss_filter, ($asked ?? ($isArticle ? '1' : '0')) !== '0');
        if (!$filter && $asked !== null && $asked !== '0') {
            throw new Refused('XSS filtering is disabled in config');
        }
        return $filter;
    }
}
