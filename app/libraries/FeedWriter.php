<?php
declare(strict_types=1);

/*
 * Feed output for Full-Text RSS.
 *
 * Collects the channel and its items, and writes them as RSS 2.0 or JSON.
 */

/** @phpstan-import-type Attributes from FeedItem */
final class FeedWriter
{
    private const string NAMESPACES = 'xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/"'
        . ' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:media="http://search.yahoo.com/mrss/"';
    /** The fields of extract.php's JSON, in order, and the item's element for each (null: computed). */
    private const array SIMPLE_JSON = [
        'title' => 'title', 'excerpt' => null, 'date' => null, 'author' => 'dc_creator', 'language' => 'dc_language',
        'url' => 'link', 'effective_url' => 'dc_identifier', 'domain' => null, 'word_count' => null,
        'og_url' => 'og_url', 'og_title' => 'og_title', 'og_description' => 'og_description', 'og_image' => 'og_image', 'og_type' => 'og_type',
        'twitter_card' => 'twitter_card', 'twitter_site' => 'twitter_site', 'twitter_creator' => 'twitter_creator',
        'twitter_image' => 'twitter_image', 'twitter_title' => 'twitter_title', 'twitter_description' => 'twitter_description',
        'content' => 'description',
    ];
    /** Elements that can be a part of a word, as in H<sub>2</sub>O. */
    private const string INLINE = 'a|abbr|b|bdi|bdo|cite|code|data|del|dfn|em|i|ins|kbd|mark|q|s|samp|small|span|strong|sub|sup|time|u|var|wbr';

    /** @var list<FeedItem> */
    private array $items = [];

    /**
     * @param string $source the address of the original feed or page
     * @param string $self the address of this feed
     * @param string $image the address of the channel's image
     */
    public function __construct(
        public string $title,
        private readonly string $description,
        private readonly string $link,
        private readonly string $source,
        private readonly string $self,
        private readonly ?int $ttl = null,
        private readonly string $image = '',
    ) {
    }

    public function addItem(FeedItem $item): void
    {
        $this->items[] = $item;
    }

    /**
     * An XML element.
     *
     * @param Attributes $attributes
     */
    public static function node(string $name, string|int|float|bool|null $text, array $attributes = []): string
    {
        $tag = $name;
        foreach ($attributes as $key => $value) {
            $tag .= " $key=\"" . self::escape((string)$value) . '"';
        }
        return "<$tag>" . self::escape((string)$text) . "</$name>\n";
    }

    /** Invalid UTF-8 becomes U+FFFD, and characters that XML does not allow "_". */
    private static function escape(string $text): string
    {
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // The text is valid UTF-8 now. Without /u, PCRE need not check that again: \xEF\xBF\xBE and \xEF\xBF\xBF are U+FFFE and U+FFFF.
        return (string)preg_replace('/(?:[\x00-\x08\x0B\x0C\x0E-\x1F]|\xEF\xBF[\xBE\xBF])+/', '_', $text);
    }

    /**
     * The channel's own elements, as in the JSON output.
     *
     * @return array<string, string|int|array<string, string>>
     */
    private function channel(): array
    {
        $title = self::first($this->title, 'RSS2 Feed');
        $link = self::first(Urls::http($this->link), Urls::http($this->source), 'http://localhost/');
        $image = Urls::http($this->image);
        return ['title' => $title, 'link' => $link, 'description' => self::first($this->description, $title)]
            + ($this->ttl === null ? [] : ['ttl' => $this->ttl])
            + ($image === '' ? [] : ['image' => ['title' => $title, 'link' => $link, 'url' => $image]]);
    }

    /** The atom:link elements: this feed, the original, and a page to subscribe at. */
    private function links(): string
    {
        $self = urlencode($this->self);
        $links = [
            [$this->self, 'self', ['type' => 'application/rss+xml']],
            [$this->source, 'alternate', ['title' => 'Source URL']],
            ["http://www.subtome.com/#/subscribe?feeds=$self&back=$self", 'related', ['title' => 'Subscribe to feed']],
        ];
        $xml = '';
        foreach ($links as [$url, $rel, $attributes]) {
            $href = Urls::http($url);
            $xml .= $href === '' ? '' : self::node('atom:link', '', ['href' => $href, 'rel' => $rel] + $attributes);
        }
        return $xml;
    }

    /** The first of $texts that is not empty ("0" is not). */
    private static function first(string ...$texts): string
    {
        return array_find($texts, static fn(string $text) => $text !== '') ?? '';
    }

    public function rssDocument(): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"utf-8\" ?>\n<?xml-stylesheet type=\"text/xsl\" href=\"css/feed.xsl\"?>\n"; // for browsers
        $xml .= '<rss version="2.0" ' . self::NAMESPACES . ">\n<channel>\n";
        foreach ($this->channel() as $name => $value) {
            $xml .= is_array($value)
                ? "<$name>" . implode('', array_map(self::node(...), array_keys($value), $value)) . "</$name>\n"
                : self::node($name, $value);
        }
        $xml .= $this->links();
        foreach ($this->items as $item) {
            $xml .= $item->buildRss();
        }
        return $xml . "</channel>\n</rss>";
    }

    /** { "rss": { "@attributes": {"version": "2.0"}, "channel": {...} } } */
    public function jsonDocument(): string
    {
        $channel = $this->channel();
        $items = array_map(static fn(FeedItem $item) => (object)$item->buildJson(), $this->items);
        if ($items !== []) {
            $channel['item'] = count($items) === 1 ? $items[0] : $items;
        }
        return self::json(['rss' => ['@attributes' => ['version' => '2.0'], 'channel' => $channel]]);
    }

    /**
     * The JSON of extract.php: fields of the first item only.
     *
     * @param bool $hasExcerpt the item's description is an excerpt, and the content, if any, is in content:encoded
     * @param bool $isText the content is plain text, not HTML
     */
    public function articleDocument(bool $hasExcerpt, bool $isText): string
    {
        $item = isset($this->items[0]) ? $this->items[0]->buildJson() : [];
        $simple = array_map(static fn(?string $element) => $item[$element ?? ''] ?? null, self::SIMPLE_JSON);
        $url = $simple['effective_url'];
        $simple['domain'] = preg_replace('/^www\./', '', strtolower((string)parse_url(is_string($url) ? $url : '', PHP_URL_HOST)));
        if ($hasExcerpt) {
            $simple['excerpt'] = $item['description'] ?? null;
            $simple['content'] = $item['content_encoded'] ?? null;
        }
        if (is_string($simple['content'])) {
            $simple['word_count'] = self::words($isText ? $simple['content'] : self::textOf($simple['content']));
        }
        $date = $item['pubDate'] ?? null;
        if (is_string($date)) {
            $simple['date'] = gmdate(DATE_ATOM, (int)strtotime($date));
        }
        return self::json($simple);
    }

    /** The text of HTML, with a space where anything but an INLINE element starts or ends: <p>One</p><p>two</p> */
    private static function textOf(string $html): string
    {
        $html = (string)preg_replace('~<(?!/?(?:' . self::INLINE . ')[\s/>])~i', ' <', $html);
        return html_entity_decode(HtmlSanitizer::stripTags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function words(string $text): int
    {
        return count((array)preg_split('/[\s\pZ]+/u', mb_scrub($text, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY));
    }

    /** @param array<string, mixed> $document */
    private static function json(array $document): string
    {
        return (string)json_encode($document, JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
