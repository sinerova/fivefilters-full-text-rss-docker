<?php
declare(strict_types=1);

/** What to make a feed of: a feed, or a page, which becomes a feed with one item. */
final readonly class Channel
{
    /** @param list<Entry> $entries */
    private function __construct(
        public bool $isPage,
        public string $title,
        public string $description,
        public string $link,
        public ?string $language,
        public ?string $image,
        public ?int $ttl,
        public array $entries,
    ) {
    }

    public static function ofPage(string $url): self
    {
        return new self(true, '', self::plain("Content extracted from $url"), $url, null, null, null, [new Entry($url, null)]);
    }

    /** The start of a web page, which SimplePie would read to the end, using much memory. */
    private const string WEB_PAGE = '/^(?:\xEF\xBB\xBF)?(?:\s++|<\?xml[^>]*+>|<!--.*?-->)*+<(?:!doctype\s+html|html)\b/is';

    /** The feed in $response, or null if it has none. SimplePie gets the text only, so it never opens a connection or a file. */
    public static function ofFeed(Response $response, int $max): ?self
    {
        if (preg_match(self::WEB_PAGE, $response->body) === 1) {
            return null;
        }
        // Its clean-up of HTML is ours: HtmlSanitizer, with the options and the site's rules.
        $sanitize = new class extends \SimplePie\Sanitize {
            /** @param string $data */
            public function sanitize($data, $type, $base = ''): string
            {
                return $data;
            }
        };
        // An xml:base can be relative to the feed's address, which SimplePie does not know.
        $parser = new class extends \SimplePie\Parser {
            public static string $feedUrl = '';

            public function parse(string &$data, string $encoding, string $url = ''): bool
            {
                $this->xml_base = [self::$feedUrl];
                return parent::parse($data, $encoding, $url);
            }
        };
        $parser::$feedUrl = $response->url;
        $feed = new \SimplePie\SimplePie();
        $feed->get_registry()->register(\SimplePie\Parser::class, $parser::class, true);
        $feed->get_registry()->register(\SimplePie\Sanitize::class, $sanitize::class, true);
        $feed->sanitize = $sanitize;
        $feed->enable_cache(false);
        $feed->set_stupidly_fast(true);
        $feed->enable_order_by_date(false);
        $feed->set_url_replacements([]);
        $feed->set_raw_data($response->body);
        // A character set named for XML (or for a feed sent as HTML) comes before the one that the feed declares.
        $charset = Charset::named($response->headers, '(?:application|text)/(?:xml|html|[^;\s]*\+xml)');
        if ($charset !== null) {
            $feed->set_input_encoding($charset);
        }
        if (!@$feed->init()) {
            return null;
        }
        $ttl = $feed->get_channel_tags(\SimplePie\SimplePie::NAMESPACE_RSS_20, 'ttl');
        return new self(
            isPage: false,
            title: self::plain($feed->get_title()),
            description: self::plain($feed->get_description()),
            link: (string)$feed->get_link(),
            language: $feed->get_language(),
            image: $feed->get_image_url(),
            ttl: $ttl === null ? null : (int)self::text($ttl[0]['data'] ?? null),
            entries: array_map(static fn(\SimplePie\Item $item) => new Entry(self::address($feed, $item, $response->url), $item), array_values($feed->get_items(0, $max))),
        );
    }

    /** Of the <link> in an item, in SimplePie's order: Atom 1.0 and 0.3, RSS 1.0, 0.90 and 2.0. */
    private const array LINK_NAMESPACES = [
        \SimplePie\SimplePie::NAMESPACE_ATOM_10, \SimplePie\SimplePie::NAMESPACE_ATOM_03,
        \SimplePie\SimplePie::NAMESPACE_RSS_10, \SimplePie\SimplePie::NAMESPACE_RSS_090, \SimplePie\SimplePie::NAMESPACE_RSS_20,
    ];

    /** The item's address. A relative link is resolved, but not a guid, which need not be an address. */
    private static function address(\SimplePie\SimplePie $feed, \SimplePie\Item $item, string $feedUrl): string
    {
        $address = trim((string)$item->get_permalink());
        $tags = static fn(string $namespace): array => $address === '' ? [] : $item->get_item_tags($namespace, 'link') ?? [];
        $links = array_merge(...array_map($tags, self::LINK_NAMESPACES));
        $link = array_find($links, static fn(array $link) => self::alternate($link) === $address);
        return $link === null ? $address : Urls::resolve(Urls::resolve($feedUrl, $feed->get_base($link)) ?? $feedUrl, $address) ?? $address;
    }

    /**
     * The address in a link to the item itself, or '' in one to something else, such as a related page.
     *
     * @param array<mixed> $link a <link> as SimplePie gives it
     */
    private static function alternate(array $link): string
    {
        $attributes = is_array($link['attribs'] ?? null) ? $link['attribs'][''] ?? null : null;
        $attributes = is_array($attributes) ? $attributes : [];
        $relation = self::text($attributes['rel'] ?? 'alternate');
        $isAlternate = in_array($relation, ['alternate', \SimplePie\SimplePie::IANA_LINK_RELATIONS_REGISTRY . 'alternate'], true);
        return $isAlternate ? self::text($attributes['href'] ?? $link['data'] ?? null) : '';
    }

    /** A value that SimplePie gives as it found it. */
    public static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /** Text that a reader may show as HTML, without tags. */
    public static function plain(?string $text): string
    {
        return trim(HtmlSanitizer::stripTags(htmlspecialchars_decode((string)$text, ENT_QUOTES)));
    }
}

/** An item of a feed, or a page (without $item). */
final readonly class Entry
{
    /** The address, or '' if it has none that we can fetch. */
    public string $url;

    public function __construct(public string $permalink, public ?\SimplePie\Item $item)
    {
        // Some feeds have the colons in a path encoded, and some sites expect them as they are.
        $decoded = htmlspecialchars_decode(trim($permalink));
        $path = explode('?', $decoded, 2)[0];
        $this->url = Urls::http($item === null ? $permalink : str_replace('%3A', ':', $path) . substr($decoded, strlen($path)));
    }
}
