<?php
declare(strict_types=1);

/*
 * Feed output for Full-Text RSS.
 *
 * Collects the channel and its items, and writes them as RSS 2.0 or JSON.
 */

require_once __DIR__ . '/FeedItem.php';

const RSS2 = 1;
const JSON = 2;
const JSONP = 3;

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

    private bool $simpleJson = false;
    /** @var list<FeedItem> */
    private array $items = [];
    private string $title = '';
    private string $description = '';
    private string $link = '';
    private ?int $ttl = null;
    /** @var array{title: string, link: string, url: string} */
    private array $image = ['title' => '', 'link' => '', 'url' => ''];
    private string $xsl = '';
    /** @var array<string, array<string, string>> attributes of the atom:link elements, by rel */
    private array $links = ['self' => [], 'alternate' => [], 'related' => []];

    public function __construct(private int $format = RSS2)
    {
    }

    public function setFormat(int $format): void
    {
        $this->format = $format;
    }

    public function enableSimpleJson(): void
    {
        $this->simpleJson = true;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function setDescription(string $description): void
    {
        $this->description = $description;
    }

    public function setLink(string $link): void
    {
        $this->link = self::sanitizeHttpUrl($link);
    }

    public function setTtl(int $ttl): void
    {
        $this->ttl = $ttl;
    }

    public function setImage(string $title, string $link, string $url): void
    {
        $this->image = ['title' => $title, 'link' => self::sanitizeHttpUrl($link), 'url' => self::sanitizeHttpUrl($url)];
    }

    public function setXsl(string $xsl): void
    {
        $this->xsl = $xsl;
    }

    public function setSelf(string $url): void
    {
        $this->setAtomLink('self', $url, ['type' => 'application/rss+xml']);
    }

    public function setAlternate(string $url, string $title): void
    {
        $this->setAtomLink('alternate', $url, $title === '' ? [] : ['title' => $title]);
    }

    public function setRelated(string $url, string $title): void
    {
        $this->setAtomLink('related', $url, $title === '' ? [] : ['title' => $title]);
    }

    /** @param array<string, string> $attributes */
    private function setAtomLink(string $rel, string $url, array $attributes): void
    {
        $href = self::sanitizeHttpUrl($url);
        $this->links[$rel] = $href === '' ? [] : ['href' => $href, 'rel' => $rel] + $attributes;
    }

    public function createNewItem(): FeedItem
    {
        return new FeedItem();
    }

    public function addItem(FeedItem $item): void
    {
        $this->items[] = $item;
    }

    /**
     * Sends the headers and the feed body.
     */
    public function generateFeed(): void
    {
        $type = match ($this->format) {
            JSON => 'application/json',
            JSONP => 'application/javascript',
            default => 'text/xml',
        };
        header("Content-type: $type; charset=UTF-8");
        // line prevents Chrome 20 prompting download
        // used by Google: https://news.google.com/news/feeds?ned=us&topic=b&output=rss
        header('X-content-type-options: nosniff');
        echo $this->format === RSS2
            ? $this->rssDocument()
            : json_encode($this->simpleJson ? $this->simpleDocument() : $this->jsonDocument(), JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Accept only http:// or https:// URLs without control characters.
     */
    public static function sanitizeHttpUrl(mixed $url): string
    {
        $url = is_string($url) ? trim($url, " \t\r\n\0\x0B") : '';
        return preg_match('/^https?:\/\/[^\x00-\x1f\x7f]+$/iD', $url) === 1 ? $url : '';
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
        $link = self::first($this->link, $this->links['alternate']['href'] ?? '', 'http://localhost/');
        $channel = ['title' => $title, 'link' => $link, 'description' => self::first($this->description, $title)];
        if ($this->ttl !== null) {
            $channel['ttl'] = $this->ttl;
        }
        if ($this->image['url'] !== '') {
            $channel['image'] = [
                'title' => self::first($this->image['title'], $title),
                'link' => self::first($this->image['link'], $link),
                'url' => $this->image['url'],
            ];
        }
        return $channel;
    }

    /** The first of $texts that is not empty ("0" is not). */
    private static function first(string ...$texts): string
    {
        return array_find($texts, static fn(string $text) => $text !== '') ?? '';
    }

    public function rssDocument(): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"utf-8\" ?>\n";
        if ($this->xsl !== '') {
            $xml .= '<?xml-stylesheet type="text/xsl" href="' . self::escape($this->xsl) . "\"?>\n";
        }
        $xml .= '<rss version="2.0" ' . self::NAMESPACES . ">\n<channel>\n";
        foreach ($this->channel() as $name => $value) {
            $xml .= is_array($value)
                ? "<$name>" . implode('', array_map(self::node(...), array_keys($value), $value)) . "</$name>\n"
                : self::node($name, $value);
        }
        foreach (array_filter($this->links) as $attributes) {
            $xml .= self::node('atom:link', '', $attributes);
        }
        foreach ($this->items as $item) {
            $xml .= $item->buildRss();
        }
        return $xml . "</channel>\n</rss>";
    }

    /**
     * { "rss": { "@attributes": {"version": "2.0"}, "channel": {...} } }
     *
     * @return array{rss: array{'@attributes': array{version: string}, channel: object}}
     */
    public function jsonDocument(): array
    {
        $channel = $this->channel();
        $items = array_map(static fn(FeedItem $item) => (object)$item->buildJson(), $this->items);
        if ($items !== []) {
            $channel['item'] = count($items) === 1 ? $items[0] : $items;
        }
        return ['rss' => ['@attributes' => ['version' => '2.0'], 'channel' => (object)$channel]];
    }

    /**
     * Reduced JSON used by the "simple" mode: fields of the first item only.
     *
     * @return array<string, mixed>
     */
    private function simpleDocument(): array
    {
        $item = isset($this->items[0]) ? $this->items[0]->buildJson() : [];
        $simple = array_map(static fn(?string $element) => $item[$element ?? ''] ?? null, self::SIMPLE_JSON);
        $url = $simple['effective_url'];
        $simple['domain'] = preg_replace('/^www\./', '', strtolower((string)parse_url(is_string($url) ? $url : '', PHP_URL_HOST)));
        $content = $item['content_encoded'] ?? null;
        if (is_string($content)) {
            $simple['excerpt'] = $simple['content'];
            $simple['content'] = $content;
            $simple['word_count'] = count((array)preg_split('!\s+!', strip_tags($content), -1, PREG_SPLIT_NO_EMPTY));
        }
        $date = $item['pubDate'] ?? null;
        if (is_string($date)) {
            $simple['date'] = gmdate(DATE_ATOM, (int)strtotime($date));
        }
        return $simple;
    }
}
