<?php

use PHPUnit\Framework\TestCase;


/**
 * The parser and serializer of HtmlSanitizer (PHP's Dom\HTMLDocument), as Readability, the extractor and the
 * output use them: elements in no namespace, so that site rules' XPath matches, and HTML5 output.
 * Includes the cases fixed in masterminds/html5 2.12.0 (GHSA-6c7p-58mg-f5jv, GHSA-pj59-fvjc-74pp), which
 * this fork used before.
 */
final class Html5ParserTest extends TestCase
{
    /** Parse, then serialize the body without the XSS filter (the xss=0 output). */
    private static function roundTrip(string $html): string
    {
        return HtmlSanitizer::toHtml(HtmlSanitizer::body(HtmlSanitizer::parse($html)), false, true);
    }

    public function testFormFeedInAttributeValueDoesNotCreateNewAttribute(): void
    {
        $out = self::roundTrip("<img src=x alt='\x0c" . "onerror=alert()\x0c'>");
        $img = HtmlSanitizer::parse($out)->getElementsByTagName('img')->item(0);
        $this->assertNotNull($img);
        $this->assertFalse($img->hasAttribute('onerror'), 'form feed must not split an attribute: ' . $out);
    }

    public function testNamespaceDeclarationValueIsEscapedOnSerialisation(): void
    {
        $out = self::roundTrip("<p xmlns:x='a\"><img src=x onerror=alert(1)>'>x</p>");
        $this->assertSame(0, HtmlSanitizer::parse($out)->getElementsByTagName('img')->length, 'no injected element: ' . $out);
    }

    public function testInvalidUtf8IsReplacedNotDeleted(): void
    {
        $dom = HtmlSanitizer::parse("<html><body><scr\xFFipt>alert(1)</scr\xFFipt><p>ok</p></body></html>");
        $this->assertSame(0, $dom->getElementsByTagName('script')->length, 'token must not be rejoined into <script>');
    }

    public function testManyParseErrorsDoNotCostQuadraticTime(): void
    {
        $input = '<p>' . str_repeat('&;', 80000) . '</p>';
        $start = microtime(true);
        HtmlSanitizer::parse($input);
        $this->assertLessThan(1.0, microtime(true) - $start, '156 KB of error-heavy input must parse quickly');
    }

    public function testEntitiesAndUtf8RoundTrip(): void
    {
        $out = self::roundTrip('<!DOCTYPE html><html><body><article><p>caf&eacute; na&iuml;ve &amp; ü</p></article></body></html>');
        $this->assertSame('<article><p>café naïve &amp; ü</p></article>', $out);
    }

    public function testMetaCharsetDoesNotOverrideUtf8(): void
    {
        // pages are converted to UTF-8 before parsing, so a declared charset must not be applied again
        $dom = HtmlSanitizer::parse('<html><head><meta charset="windows-1252"></head><body><p>ü</p></body></html>');
        $this->assertSame('ü', $dom->getElementsByTagName('p')->item(0)->textContent);
    }

    public function testElementsAreInNoNamespaceSoXpathMatchesWithoutPrefix(): void
    {
        $dom = HtmlSanitizer::parse('<html><body><div id="a"><p class="x">hi</p><svg><title>t</title></svg></div></body></html>');
        $xp = new Dom\XPath($dom);
        $this->assertSame(1, $xp->query('//p[@class="x"]')->length);
        $this->assertNull($dom->getElementsByTagName('p')->item(0)->namespaceURI);
    }

    public function testSerializationIsHtml5(): void
    {
        $out = self::roundTrip('<p>a<br>b<img src="x.png"></p><pre>
x</pre><script>if (a < b && c) {}</script><textarea>&lt;/textarea&gt;</textarea>');
        $this->assertSame('<p>a<br>b<img src="x.png"></p><pre>x</pre><script>if (a < b && c) {}</script><textarea>&lt;/textarea&gt;</textarea>', $out);
    }

    /** The parser keeps a control character from a character reference; the XSS filter drops a URL that has one. */
    public function testXssFilterDropsUrlsWithEmbeddedControlCharacters(): void
    {
        $out = HtmlSanitizer::clean('<a href="java&#1;script:alert(1)">a</a><img src="http://a.example/&#127;x"><a href="https://ok.example/p">ok</a>');
        $this->assertSame('<a>a</a><img><a href="https://ok.example/p">ok</a>', $out);
    }

    public function testDeepNestingIsSerializedWithoutRecursion(): void
    {
        $html = str_repeat('<div>', 5000) . 'deep' . str_repeat('</div>', 5000);
        $this->assertStringContainsString('deep', self::roundTrip($html));
        $this->assertStringContainsString('deep', HtmlSanitizer::clean($html));
    }

    /** PHP copies and removes nodes recursively, which ends the process if they are nested too deeply. */
    public function testDepthIsLimitedAndTheTextStaysInOrder(): void
    {
        $levels = range(1, 40000);
        $html = '<body>' . implode('', array_map(static fn(int $i) => "<span>$i ", $levels)) . implode('', array_map(static fn(int $i) => "</span>-$i ", $levels));
        $doc = HtmlSanitizer::parse($html);
        $body = HtmlSanitizer::body($doc);
        $this->assertSame(implode('', array_map(static fn(int $i) => "$i ", $levels)) . implode('', array_map(static fn(int $i) => "-$i ", $levels)), $body->textContent);
        $this->assertSame(40000, $body->getElementsByTagName('span')->length);
        $this->assertSame([512, 0], [(int)new Dom\XPath($doc)->evaluate('count((//span)[last()]/ancestor-or-self::*)'), (int)new Dom\XPath($doc)->evaluate('count(//span[count(ancestor::*) > 511])')]);
        $this->assertSame($body->textContent, $body->cloneNode(true)->textContent);
        $body->remove();
    }

    public function testDepthOfOrdinaryPagesStaysAsItIs(): void
    {
        $html = '<html><head></head><body>' . str_repeat('<div>', 510) . 'deep' . str_repeat('</div>', 510) . '</body></html>';
        $this->assertSame($html, HtmlSanitizer::toHtml(HtmlSanitizer::parse($html), false, true));
    }
}
