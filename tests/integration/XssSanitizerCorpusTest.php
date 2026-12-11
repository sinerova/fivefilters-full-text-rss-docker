<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Every vector in fixtures/xss-vectors.php goes through makefulltextfeed.php twice: as a feed item description
 * that the endpoint falls back to (the sanitizer alone), and inside an article page (parser, extractor,
 * serializer, then sanitizer). The output is read as a feed reader's browser would read it, with an HTML5
 * parser, and must hold only the elements in ALLOWED_ELEMENTS (so nothing that runs, loads, embeds, submits
 * or changes how the rest is parsed, and no SVG or MathML), no comment, no event handler, style or ping
 * attribute, and no URL with a scheme other than http(s) (and mailto for links). The output must also be
 * stable when serialized and parsed again (mutation XSS). The checks are on the parsed result, not on the
 * sanitizer's formatting, so that they hold for any sanitizer.
 */
#[Group('integration')]
final class XssSanitizerCorpusTest extends TestCase
{
    use EndpointHarness;

    /** Items per request: under max_entries in docker/custom_config.php. */
    private const CHUNK = 20;

    /** Elements the output may have: text-level and grouping content, tables and media without scripting. */
    private const ALLOWED_ELEMENTS = [
        'a', 'abbr', 'address', 'article', 'aside', 'audio', 'b', 'bdi', 'bdo', 'blockquote', 'br', 'caption', 'cite',
        'code', 'col', 'colgroup', 'data', 'dd', 'del', 'details', 'dfn', 'div', 'dl', 'dt', 'em', 'figcaption',
        'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hgroup', 'hr', 'i', 'img', 'ins', 'kbd',
        'li', 'main', 'mark', 'nav', 'ol', 'p', 'picture', 'pre', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'section',
        'small', 'source', 'span', 'strong', 'sub', 'summary', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead',
        'time', 'tr', 'track', 'u', 'ul', 'var', 'video', 'wbr',
    ];

    /** Attributes whose value a browser loads or navigates to. srcset is checked per candidate. */
    private const URL_ATTRIBUTES = [
        'href', 'src', 'cite', 'poster', 'background', 'longdesc', 'lowsrc', 'dynsrc', 'data', 'codebase', 'archive',
        'classid', 'action', 'formaction', 'xlink:href', 'manifest', 'profile', 'usemap', 'itemtype',
    ];

    /** ping sends a request when a link is followed, so it is a tracker whatever its URL. */
    private const FORBIDDEN_ATTRIBUTES = ['style', 'srcdoc', 'action', 'formaction', 'ping'];

    /** Schemes a URL may have (and mailto for href). */
    private const SAFE_SCHEMES = ['http', 'https'];

    /** @return string[] what makes $html unsafe to give to a feed reader, empty if nothing */
    public static function violations(string $html): array
    {
        $found = self::check($html, $once);
        foreach (self::check($once, $twice) as $v) {
            $found[] = "after parsing the serialized output again: $v";
        }
        // Newlines are normalized when a document is read (a CR in an attribute value comes back as LF).
        if (str_replace(["\r\n", "\r"], "\n", $once) !== $twice) {
            $found[] = 'the output changes when serialized and parsed again (mutation XSS)';
        }
        return array_values(array_unique($found));
    }

    /** Parses $html as a browser parses a fragment for innerHTML, in a <body>. */
    private static function check(string $html, ?string &$serialized): array
    {
        $doc = Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><head></head><body></body></html>', LIBXML_NOERROR);
        $doc->body->innerHTML = $html;
        $serialized = $doc->body->innerHTML;
        $found = [];
        foreach ((new Dom\XPath($doc))->query('.//comment()', $doc->body) as $comment) {
            $found[] = 'comment <!--' . $comment->data . '-->';
        }
        foreach ($doc->body->querySelectorAll('*') as $el) {
            $name = strtolower($el->localName);
            if ($el->namespaceURI !== 'http://www.w3.org/1999/xhtml') {
                $found[] = "element $name in namespace $el->namespaceURI";
            } elseif (!in_array($name, self::ALLOWED_ELEMENTS, true)) {
                $found[] = "element $name";
            }
            foreach ($el->attributes as $attr) {
                $attrName = strtolower($attr->name);
                if (str_starts_with($attrName, 'on') || in_array($attrName, self::FORBIDDEN_ATTRIBUTES, true)) {
                    $found[] = "attribute $attrName on $name";
                } elseif (in_array($attrName, self::URL_ATTRIBUTES, true) && !self::safeUrl($attr->value, $attrName === 'href')) {
                    $found[] = "$attrName=\"$attr->value\" on $name";
                } elseif (in_array($attrName, ['srcset', 'imagesrcset'], true)) {
                    // Candidates are separated by commas; each is a URL and an optional descriptor.
                    foreach (explode(',', $attr->value) as $candidate) {
                        $url = preg_split('/[\t\n\f\r ]+/', trim($candidate, "\t\n\f\r "))[0];
                        if ($url !== '' && !self::safeUrl($url, false)) {
                            $found[] = "$attrName candidate \"$url\" on $name";
                        }
                    }
                }
            }
        }
        return $found;
    }

    /** True if the URL is relative or has a safe scheme, as a browser's URL parser reads it. */
    private static function safeUrl(string $url, bool $isHref): bool
    {
        // The URL parser trims leading and trailing C0 controls and spaces, and removes tabs and newlines anywhere.
        $url = str_replace(["\t", "\n", "\r"], '', trim($url, "\x00..\x20"));
        if (!preg_match('/^([a-z][a-z0-9+.\-]*):/i', $url, $m)) {
            return true;
        }
        $scheme = strtolower($m[1]);
        return in_array($scheme, self::SAFE_SCHEMES, true) || ($isHref && $scheme === 'mailto');
    }

    public function testCheckerReportsSeededViolations(): void
    {
        $safe = '<p>Text <a href="https://ok.example/" title="t">link</a> <a href="mailto:a@ok.example">mail</a> '
            . '<a href="#fn1">1</a> <img src="/a.png" srcset="https://ok.example/a.jpg 1x, b.jpg 2x" alt=""></p>'
            . '<table><tbody><tr><td>cell</td></tr></tbody></table>';
        $this->assertSame([], self::violations($safe));
        $seeded = [
            '<script>alert(1)</script>' => 'element script',
            '<img src=x onerror=alert(1)>' => 'attribute onerror on img',
            '<div style="color:red">x</div>' => 'attribute style on div',
            '<a href="jav&#x09;ascript:alert(1)">x</a>' => 'href="jav	ascript:alert(1)" on a',
            '<a href=" &#1;JavaScript:alert(1)">x</a>' => 'on a',
            '<img src="mailto:a@ok.example">' => 'src="mailto:a@ok.example" on img',
            '<img srcset="https://ok.example/a.jpg 1x, data:x 2x">' => 'srcset candidate "data:x" on img',
            '<svg><a>x</a></svg>' => 'element svg in namespace http://www.w3.org/2000/svg',
            '<!-- x -->' => 'comment <!-- x -->',
            '<form><input></form>' => 'element form',
            '<math><mtext><table><mglyph><style><img src=x onerror=alert(1)>' => 'element math',
            '<custom-element>x</custom-element>' => 'element custom-element',
            '<a href="https://ok.example/" ping="https://track.example/">x</a>' => 'attribute ping on a',
            '<a href="denied:javascript:alert(1)">x</a>' => 'href="denied:javascript:alert(1)" on a',
        ];
        foreach ($seeded as $html => $expected) {
            $found = self::violations($html);
            $this->assertNotEmpty(array_filter($found, static fn($v) => str_contains($v, $expected)), "$html: " . implode('; ', $found));
        }
    }

    /** @return array<int, string> */
    private static function vectors(): array
    {
        return require dirname(__DIR__) . '/fixtures/xss-vectors.php';
    }

    /**
     * @param callable(int, string): void $each called with the vector's index and the item's HTML
     */
    private function runCorpus(string $feedPath, callable $each): void
    {
        $count = count(self::vectors());
        $seen = 0;
        for ($from = 0; $from < $count; $from += self::CHUNK) {
            $items = self::descriptions(self::render(self::fixtureUrl("$feedPath?from=$from&n=" . self::CHUNK), ['max' => (string)self::CHUNK]));
            for ($i = $from; $i < min($from + self::CHUNK, $count); $i++) {
                $this->assertArrayHasKey("xss-$i", $items, "vector $i has an item in the output");
                $each($i, $items["xss-$i"]);
                $seen++;
            }
        }
        $this->assertSame($count, $seen);
    }

    public function testFeedDescriptionFallbackIsSanitized(): void
    {
        $failures = [];
        $this->runCorpus('/xss-feed.xml', static function (int $i, string $html) use (&$failures) {
            if ($v = self::violations($html)) {
                $failures[] = "vector $i: " . self::vectors()[$i] . "\n  output: $html\n  " . implode("\n  ", $v);
            }
        });
        $this->assertSame([], $failures);
    }

    /** Site rules take the vector's container as the body and do not prune it, so the vector reaches the sanitizer. */
    public function testExtractedArticleIsSanitized(): void
    {
        self::siteConfig("body: //div[@id='xss-body']\nprune: no\n");
        try {
            $failures = [];
            $this->runCorpus('/xss-article-feed.xml', static function (int $i, string $html) use (&$failures) {
                $v = self::violations($html);
                if (!str_contains($html, "XSSMARK$i ")) {
                    $v[] = 'the article was not extracted (its marker is missing)';
                }
                if ($v) {
                    $failures[] = "vector $i: " . self::vectors()[$i] . "\n  output: $html\n  " . implode("\n  ", $v);
                }
            });
        } finally {
            self::siteConfig(null);
        }
        $this->assertSame([], $failures);
    }
}
