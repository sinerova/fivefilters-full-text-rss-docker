<?php
/*
 * Feed output for Full-Text RSS.
 *
 * Collects the channel and its items, and writes them as RSS 2.0 or JSON.
 */

require_once __DIR__ . '/FeedItem.php';

define('RSS2', 1);
define('JSON', 2);
define('JSONP', 3);

class FeedWriter
{
    private $format;
    private $simpleJson = false;
    private $items = array();
    private $title = 'RSS2 Feed';
    private $description = null;
    private $link = null;
    private $ttl = null;
    private $image = null;
    private $xsl = null;
    private $self = null;
    private $alternate = null;
    private $related = null;

    public function __construct($format = RSS2)
    {
        $this->format = $format;
    }

    public function setFormat($format)
    {
        $this->format = $format;
    }

    public function enableSimpleJson($enable = true)
    {
        $this->simpleJson = $enable;
    }

    public function setTitle($title)
    {
        $this->title = (string)$title;
    }

    public function setDescription($description)
    {
        $this->description = (string)$description;
    }

    public function setLink($link)
    {
        $this->link = (string)$link;
    }

    public function setTtl($ttl)
    {
        $this->ttl = (int)$ttl;
    }

    public function setImage($title, $link, $url)
    {
        $this->image = array('title' => (string)$title, 'link' => (string)$link, 'url' => (string)$url);
    }

    public function setXsl($xsl)
    {
        $this->xsl = $xsl;
    }

    public function setSelf($url)
    {
        $this->self = $url;
    }

    public function setAlternate($url, $title)
    {
        $this->alternate = array('url' => $url, 'title' => $title);
    }

    public function setRelated($url, $title)
    {
        $this->related = array('url' => $url, 'title' => $title);
    }

    public function createNewItem()
    {
        return new FeedItem();
    }

    public function addItem($item)
    {
        $this->items[] = $item;
    }

    /**
     * Sends the headers and the feed body.
     */
    public function generateFeed()
    {
        if ($this->format === JSON || $this->format === JSONP) {
            header('Content-type: ' . ($this->format === JSON ? 'application/json' : 'application/javascript') . '; charset=UTF-8');
            header('X-content-type-options: nosniff');
            $doc = $this->jsonDocument();
            echo json_encode($this->simpleJson ? $this->simpleDocument($doc) : $doc, JSON_INVALID_UTF8_SUBSTITUTE);
            return;
        }
        header('Content-type: text/xml; charset=UTF-8');
        // line prevents Chrome 20 prompting download
        // used by Google: https://news.google.com/news/feeds?ned=us&topic=b&output=rss
        header('X-content-type-options: nosniff');
        echo $this->rssDocument();
    }

    /**
     * Accept only http:// or https:// URLs without control characters.
     */
    public static function sanitizeHttpUrl($url)
    {
        if (!is_string($url)) {
            return '';
        }
        $url = trim($url, " \t\r\n\0\x0B");
        if ($url === '' || preg_match('/[\x00-\x1f\x7f]/', $url)) {
            return '';
        }
        if (!preg_match('/^https?:\/\/.+/i', $url)) {
            return '';
        }
        return $url;
    }

    private const NAMESPACES = array(
        'xmlns:atom' => 'http://www.w3.org/2005/Atom',
        'xmlns:content' => 'http://purl.org/rss/1.0/modules/content/',
        'xmlns:dc' => 'http://purl.org/dc/elements/1.1/',
        'xmlns:media' => 'http://search.yahoo.com/mrss/',
    );

    /** An XML element. Characters that XML does not allow become "_". */
    public static function node($name, $text, array $attributes = array())
    {
        $tag = $name;
        foreach ($attributes as $key => $value) $tag .= " $key=\"" . self::escape($value) . '"';
        return "<$tag>" . self::escape($text) . "</$name>\n";
    }

    private static function escape($text)
    {
        $text = mb_scrub((string)$text, 'UTF-8');
        return htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]+/u', '_', $text));
    }

    /** The channel's own elements, as in the JSON output. */
    private function channel()
    {
        $link = self::sanitizeHttpUrl($this->link) ?: self::sanitizeHttpUrl($this->alternate['url'] ?? null) ?: 'http://localhost/';
        $title = $this->title !== '' ? $this->title : 'RSS2 Feed';
        $channel = array('title' => $title, 'link' => $link, 'description' => (string)$this->description !== '' ? $this->description : $title);
        if ($this->ttl !== null) $channel['ttl'] = $this->ttl;
        $image = self::sanitizeHttpUrl($this->image['url'] ?? null);
        if ($image !== '') {
            $channel['image'] = array(
                'title' => $this->image['title'] !== '' ? $this->image['title'] : $title,
                'link' => self::sanitizeHttpUrl($this->image['link']) ?: $link,
                'url' => $image,
            );
        }
        return $channel;
    }

    public function rssDocument()
    {
        $xml = '<?xml version="1.0" encoding="utf-8" ?>' . "\n";
        if ($this->xsl) $xml .= '<?xml-stylesheet type="text/xsl" href="' . self::escape($this->xsl) . '"?>' . "\n";
        $xml .= '<rss version="2.0"';
        foreach (self::NAMESPACES as $name => $uri) $xml .= " $name=\"$uri\"";
        $xml .= ">\n<channel>\n";
        foreach ($this->channel() as $name => $value) {
            $xml .= is_array($value) ? "<$name>" . implode('', array_map(self::node(...), array_keys($value), $value)) . "</$name>\n" : self::node($name, $value);
        }
        $links = array(
            array('href' => $this->self, 'rel' => 'self', 'type' => 'application/rss+xml'),
            array('href' => $this->alternate['url'] ?? null, 'rel' => 'alternate', 'title' => $this->alternate['title'] ?? ''),
            array('href' => $this->related['url'] ?? null, 'rel' => 'related', 'title' => $this->related['title'] ?? ''),
        );
        foreach ($links as $link) {
            $link['href'] = self::sanitizeHttpUrl($link['href']);
            if ($link['href'] !== '') $xml .= self::node('atom:link', '', array_filter($link, 'strlen'));
        }
        foreach ($this->items as $item) $xml .= $item->buildRss();
        return $xml . "</channel>\n</rss>";
    }

    /** { "rss": { "@attributes": {"version": "2.0"}, "channel": {...} } } */
    public function jsonDocument()
    {
        $channel = $this->channel();
        $items = array_map(fn($item) => $item->buildJson(), $this->items);
        if ($items) $channel['item'] = count($items) === 1 ? $items[0] : $items;
        return array('rss' => array('@attributes' => array('version' => '2.0'), 'channel' => (object)$channel));
    }

    /**
     * Reduced JSON used by the "simple" mode: fields of the first item only.
     */
    private function simpleDocument($doc)
    {
        $item = $doc['rss']['channel']->item ?? null;
        if (is_array($item)) {
            $item = $item[0] ?? null;
        }
        $get = function ($k) use ($item) {
            return ($item && isset($item->$k)) ? $item->$k : null;
        };
        $simple = new stdClass();
        $simple->title = $get('title');
        $simple->excerpt = null;
        $simple->date = null;
        $simple->author = $get('dc_creator');
        $simple->language = $get('dc_language');
        $simple->url = $get('link');
        $simple->effective_url = $get('dc_identifier');
        $simple->domain = strtolower((string)@parse_url((string)$simple->effective_url, PHP_URL_HOST));
        if (substr($simple->domain, 0, 4) === 'www.') {
            $simple->domain = substr($simple->domain, 4);
        }
        $simple->word_count = null;
        $simple->og_url = $get('og_url');
        $simple->og_title = $get('og_title');
        $simple->og_description = $get('og_description');
        $simple->og_image = $get('og_image');
        $simple->og_type = $get('og_type');
        $simple->twitter_card = $get('twitter_card');
        $simple->twitter_site = $get('twitter_site');
        $simple->twitter_creator = $get('twitter_creator');
        $simple->twitter_image = $get('twitter_image');
        $simple->twitter_title = $get('twitter_title');
        $simple->twitter_description = $get('twitter_description');
        if ($get('content_encoded') !== null) {
            $simple->content = $get('content_encoded');
            $simple->word_count = count(preg_split('!\s+!', strip_tags($simple->content), -1, PREG_SPLIT_NO_EMPTY));
            $simple->excerpt = $get('description');
        } else {
            $simple->content = $get('description');
        }
        if ($get('pubDate') !== null) {
            $simple->date = gmdate(DATE_ATOM, strtotime($get('pubDate')));
        }
        return $simple;
    }
}
