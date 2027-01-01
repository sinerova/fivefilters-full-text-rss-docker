<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The character set of a page that names none, or one we cannot convert from. Pages that name one we can are in
 * ParityFixturesTest.php.
 */
#[Group('integration')]
final class CharsetTest extends TestCase
{
    use EndpointHarness;

    private const TEXT = 'Quotes “curly” ‘single’, dash – and café Ünal';

    /** @return array<string, array{string, string, string, string}> Content-Type, <head> content, <p> content, expected text */
    public static function pages(): array
    {
        $cp1252 = mb_convert_encoding(self::TEXT, 'Windows-1252', 'UTF-8');
        return [
            'UTF-8, not named' => ['text/html', '', self::TEXT, self::TEXT],
            'UTF-8 in other scripts, not named' => ['text/html', '', 'Привет, 日本語', 'Привет, 日本語'],
            'UTF-8 with a stray byte, not named' => ['text/html', '', self::TEXT . ' cut' . "\xE2\x80 off", self::TEXT],
            'windows-1252, not named' => ['text/html', '', $cp1252, self::TEXT],
            'unknown name in the header' => ['text/html; charset=utf8mb4', '', self::TEXT, self::TEXT],
            'unknown name in the header, known in <meta>' => ['text/html; charset=none', '<meta charset="windows-1252">', $cp1252, self::TEXT],
            'unknown name in <meta>' => ['text/html', '<meta charset="utf8mb4">', self::TEXT, self::TEXT],
            'unquoted <meta charset> before another attribute' => ['text/html', '<meta charset=utf-8 data-x=1>', self::TEXT, self::TEXT],
            'unquoted <meta charset>, self-closing' => ['text/html', '<meta charset=windows-1252/>', $cp1252, self::TEXT],
            'us-ascii with other bytes' => ['text/html; charset=us-ascii', '', $cp1252, self::TEXT],
            'iso-8859-1 with windows-1252 bytes' => ['text/html; charset=iso-8859-1', '', $cp1252, self::TEXT],
            'charset is not the first parameter' => ['text/html; profile=x; charset=windows-1252', '', $cp1252, self::TEXT],
        ];
    }

    #[DataProvider('pages')]
    public function testPageIsReadInItsCharacterSet(string $type, string $head, string $content, string $expected): void
    {
        $url = self::fixtureUrl('/charset.html?') . http_build_query(['type' => $type, 'head' => $head, 'content' => $content]);
        $items = self::descriptions(self::render($url, ['accept' => 'html']));
        $this->assertCount(1, $items);
        $this->assertStringContainsString($expected, html_entity_decode((string)reset($items), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** @return array<string, array{string, string, string}> Content-Type, rest of the XML declaration, title in the feed's character set */
    public static function feeds(): array
    {
        $latin1 = "Caf\xE9";
        return [
            'UTF-8, not named' => ['text/xml', '', 'Café'],
            'UTF-8, declared' => ['application/rss+xml', ' encoding="utf-8"', 'Café'],
            'latin1 in the header' => ['application/rss+xml; charset=iso-8859-1', '', $latin1],
            'latin1 in the header, quoted' => ['application/xml; charset="ISO-8859-1"', '', $latin1],
            'latin1 in the header of a feed sent as HTML' => ['text/html; charset=iso-8859-1', '', $latin1],
            'latin1, declared' => ['application/rss+xml', ' encoding="iso-8859-1"', $latin1],
            'unknown name in the header' => ['application/rss+xml; charset=none', ' encoding="utf-8"', 'Café'],
            'wrong name in the header of another type' => ['application/octet-stream; charset=iso-8859-1', ' encoding="utf-8"', 'Café'],
            'wrong name in the header of plain text' => ['text/plain; charset=iso-8859-1', '', 'Café'],
        ];
    }

    #[DataProvider('feeds')]
    public function testFeedIsReadInItsCharacterSet(string $type, string $declaration, string $title): void
    {
        $url = self::fixtureUrl('/charset-feed.xml?') . http_build_query(['type' => $type, 'declaration' => $declaration, 'title' => $title]);
        $rss = simplexml_load_string(self::render($url, ['accept' => 'feed']));
        $this->assertNotFalse($rss);
        $this->assertSame('Café', (string)$rss->channel->title);
    }

    /** The fixture server cannot send two Content-Type headers, or one without a space. */
    public function testFeedCharacterSetIsThatOfTheLastContentTypeHeader(): void
    {
        $this->assertSame(1, preg_match('/^function header_charset\(.*?^\}/ms', (string)file_get_contents(FTR_APP_DIR . '/makefulltextfeed.php'), $m));
        $charset = eval('namespace FeedCharsetTest; ' . $m[0] . ' return header_charset(...);');
        $xml = '(?:application|text)/(?:xml|html|[^;\s]*\+xml)';
        $this->assertSame('windows-1251', $charset("Content-Type: text/plain; charset=iso-8859-1\r\nContent-Type: application/rss+xml; charset=windows-1251\r\n", $xml));
        $this->assertSame('windows-1251', $charset("X: y\r\ncontent-type:application/rss+xml;x=1; charset=\" windows-1251 \"\r\n", $xml));
        $this->assertNull($charset("Content-Type: text/xml; charset=utf-8\r\nContent-Type: text/plain; charset=iso-8859-1\r\n", $xml));
        $this->assertNull($charset("Content-Type: text/xml\r\n", $xml));
    }

    /** PHP's header() adds the space, so the fixture server cannot send such a header. */
    public function testContentTypeHeaderWithoutASpaceIsRead(): void
    {
        $code = '';
        $source = file_get_contents(FTR_APP_DIR . '/makefulltextfeed.php');
        foreach (['header_charset', 'convert_to_utf8', 'convert_charset_to_utf8', 'guess_charset'] as $function) {
            $this->assertSame(1, preg_match('/^function ' . $function . '\(.*?^\}/ms', $source, $m));
            $code .= $m[0] . "\n";
        }
        $convert = eval('namespace CharsetTest; function debug($m) {} ' . $code . 'return convert_to_utf8(...);');
        $this->assertSame('При', $convert("\xCF\xF0\xE8", "HTTP/1.1 200 OK\r\nContent-Type:text/html;charset=windows-1251\r\nServer: x"));
        $this->assertSame('При', $convert("\xCF\xF0\xE8", "HTTP/1.1 302 Found\r\nContent-Type: text/html; charset=utf-8\r\n\r\nHTTP/1.1 200 OK\r\nContent-Type: text/html; charset=windows-1251\r\n"));
    }
}
