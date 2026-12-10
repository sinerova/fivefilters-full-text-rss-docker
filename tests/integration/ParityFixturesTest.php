<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * What makefulltextfeed.php extracts from the /parity/ pages in fixtures/router.php: character sets declared
 * only in a <meta>, tables, lazy-loaded images, <picture> and srcset, footnotes, multipage articles and deep
 * nesting. The assertions are on the parsed output (text, structure, attribute values), not on how it is
 * serialized, so that they hold when the parser, extractor or sanitizer is replaced.
 */
#[Group('integration')]
final class ParityFixturesTest extends TestCase
{
    use EndpointHarness;

    /** The body of the first item's description, parsed as a feed reader parses it. */
    private static function extract(string $path, array $params = []): Dom\HTMLElement
    {
        $items = self::descriptions(self::render(self::fixtureUrl($path), $params));
        self::assertCount(1, $items);
        $doc = Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><head></head><body></body></html>', LIBXML_NOERROR);
        $doc->body->innerHTML = reset($items);
        return $doc->body;
    }

    private static function text(Dom\Element $el): string
    {
        return trim(preg_replace('/\s+/u', ' ', $el->textContent));
    }

    /** @return string[] the values of $attr on the elements $selector matches */
    private static function attrs(Dom\Element $body, string $selector, string $attr): array
    {
        return array_map(static fn($e) => (string)$e->getAttribute($attr), iterator_to_array($body->querySelectorAll($selector)));
    }

    public static function charsets(): array
    {
        return [
            '<meta charset> ISO-8859-1' => ['/parity/latin1.html', 'Latin-1: café, naïve, £30, ½.'],
            '<meta http-equiv> windows-1252' => ['/parity/cp1252.html', 'Windows-1252: “quoted” € 5 – dash…'],
            '<meta charset> Shift_JIS' => ['/parity/sjis.html', 'Shift_JIS: 日本語.'],
            'the header charset wins over <meta>' => ['/parity/header-charset.html', 'Header wins: café.'],
        ];
    }

    #[DataProvider('charsets')]
    public function testDeclaredCharacterSetIsConvertedToUtf8(string $path, string $expected): void
    {
        $text = self::text(self::extract($path));
        $this->assertStringContainsString($expected, $text);
        $this->assertStringNotContainsString("\u{FFFD}", $text);
    }

    public function testTableKeepsItsStructure(): void
    {
        $body = self::extract('/parity/table.html');
        $this->assertCount(1, $body->querySelectorAll('table'));
        $this->assertSame('Results', self::text($body->querySelector('table > caption')));
        $this->assertSame(['Name', 'Score'], array_map(self::text(...), iterator_to_array($body->querySelectorAll('thead th'))));
        $rows = [];
        foreach ($body->querySelectorAll('tbody tr') as $tr) {
            $rows[] = array_map(self::text(...), iterator_to_array($tr->querySelectorAll('td')));
        }
        $this->assertSame([['Alpha', '1'], ['Beta', '2'], ['Total, 3']], $rows);
        $this->assertSame(['2'], self::attrs($body, 'td[colspan]', 'colspan'));
    }

    /** data-src (with a placeholder src) and data-lazy-src (with a <noscript> copy) become src. */
    public function testLazyLoadedImagesGetTheirRealSource(): void
    {
        $body = self::extract('/parity/lazy.html');
        $base = self::fixtureUrl('/img/');
        $srcs = self::attrs($body, 'img', 'src');
        $this->assertContains($base . 'lazy1.jpg', $srcs);
        $this->assertContains($base . 'lazy2.jpg', $srcs);
        $this->assertSame([], array_values(array_diff($srcs, [$base . 'lazy1.jpg', $base . 'lazy2.jpg'])), 'no placeholder is left');
        $this->assertCount(0, $body->querySelectorAll('img[data-src], img[data-lazy-src], noscript'));
    }

    public function testPictureSourcesAndSrcsetAreAbsolute(): void
    {
        $body = self::extract('/parity/picture.html');
        $base = self::fixtureUrl('/img/');
        $this->assertSame(["{$base}p.webp 1x, {$base}p@2x.webp 2x"], self::attrs($body, 'picture > source', 'srcset'));
        $this->assertSame(['image/webp'], self::attrs($body, 'picture > source', 'type'));
        $this->assertSame([$base . 'p.jpg'], self::attrs($body, 'picture > img', 'src'));
        $this->assertSame(["{$base}p.jpg 1x, {$base}p@2x.jpg 2x"], self::attrs($body, 'picture > img', 'srcset'));
        $this->assertSame('Caption text', self::text($body->querySelector('figure > figcaption')));
    }

    /** Footnote links point at the article's own URL, and the ids they point to are kept. */
    public function testFootnotesKeepTheirLinksAndTargets(): void
    {
        $body = self::extract('/parity/footnotes.html');
        $page = self::fixtureUrl('/parity/footnotes.html');
        $this->assertSame([$page . '#fn1'], self::attrs($body, 'sup#ref1 > a', 'href'));
        $note = $body->querySelector('li#fn1');
        $this->assertNotNull($note);
        $this->assertStringContainsString('The note text, citing a source', self::text($note));
        $this->assertSame([$page . '#ref1'], self::attrs($note, 'a', 'href'));
    }

    public function testMultipageArticleIsJoinedInOrder(): void
    {
        self::siteConfig("body: //article\nnext_page_link: //a[@rel='next']/@href\n");
        try {
            $text = self::text(self::extract('/parity/multipage.html?p=1'));
        } finally {
            self::siteConfig(null);
        }
        $positions = array_map(static fn($n) => strpos($text, "PartMarker-$n begins"), [1, 2, 3]);
        $this->assertNotContains(false, $positions, $text);
        $this->assertSame($positions, array_values(array_unique($positions)));
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'pages are joined in order');
    }

    public function testDeeplyNestedContentIsExtracted(): void
    {
        $text = self::text(self::extract('/parity/deep.html'));
        $this->assertStringStartsWith('DeepMarker sits under three hundred nested elements.', $text);
        $this->assertStringContainsString('The third paragraph is long enough', $text);
    }
}
