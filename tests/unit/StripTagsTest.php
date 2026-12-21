<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once FTR_APP_DIR . '/libraries/HtmlSanitizer.php';
require_once FTR_APP_DIR . '/libraries/JsonLd.php';

/** HtmlSanitizer::stripTags(): tags go, other uses of < stay, and nothing left can be read as a tag. */
final class StripTagsTest extends TestCase
{
    public static function texts(): array
    {
        return [
            'heart' => ['Why I <3 writing PHP', 'Why I <3 writing PHP'],
            'version' => ['Kernel <5.10 needs a patch', 'Kernel <5.10 needs a patch'],
            'comparison' => ['a < b <= c << d', 'a < b <= c << d'],
            'comparison without a space' => ['If x <y then stop', 'If x < y then stop'],
            'tags' => ['<b>Bold</b> and <a href="/x?a>b" title=\'>\'>a link</a><br/>', 'Bold and a link'],
            'script' => ['<script>alert(1)</script>Title', 'alert(1)Title'],
            'comment' => ['One<!-- two --> three', 'One three'],
            'tag that does not end' => ['Title <img src=x onerror=alert(1) ', 'Title < img src=x onerror=alert(1) '],
            'tag put together from two' => ['<<b>script>alert(1)<</b>/script>', '< script>alert(1)< /script>'],
            'control character in a tag name' => ["<\x0Bscript><\0b>", "< \x0Bscript>< \0b>"],
            'quote that does not end' => ['<a title="x>text', '< a title="x>text'],
            'nothing to do' => ['5 > 3 & "quotes"', '5 > 3 & "quotes"'],
        ];
    }

    #[DataProvider('texts')]
    public function testStripTags(string $text, string $expected): void
    {
        $out = HtmlSanitizer::stripTags($text);
        $this->assertSame($expected, $out);
        $this->assertSame($expected, HtmlSanitizer::stripTags($out), 'stripping again changes nothing');
        // as a reader that removes control characters and shows the text as HTML would see it, before more markup
        $html = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $out) . '"\'>';
        $doc = Dom\HTMLDocument::createFromString("<!DOCTYPE html><body>$html", LIBXML_NOERROR);
        $this->assertSame(0, $doc->body->childElementCount, $html);
    }

    public function testLongHostileTextTakesLinearTime(): void
    {
        $start = hrtime(true);
        foreach (['<a', '<a"', '<a\'"', '<!--', '<a "x" '] as $s) {
            HtmlSanitizer::stripTags(str_repeat($s, 200000));
        }
        $this->assertLessThan(2, (hrtime(true) - $start) / 1e9);
    }

    public function testJsonLdHeadlineIsNotCut(): void
    {
        $data = JsonLd::extract(['{"@context":"https://schema.org","@type":"NewsArticle","headline":"Why I <3 &lt;b&gt;PHP&lt;/b&gt;"}']);
        $this->assertSame('Why I <3 PHP', $data['title']);
    }
}
