<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** SafeHttpUrl::normalise(): international URLs become the ASCII URL a browser requests; others are left alone. */
final class InternationalUrlTest extends TestCase
{
    public static function urls(): array
    {
        return [
            'host' => ['http://bücher.example/', 'http://xn--bcher-kva.example/'],
            'host in Cyrillic, with a port' => ['http://пример.рф:8080/x', 'http://xn--e1afmkfd.xn--p1ai:8080/x'],
            'path' => ['https://example.com/café/überblick', 'https://example.com/caf%C3%A9/%C3%BCberblick'],
            'path in Japanese' => ['https://ja.wikipedia.org/wiki/日本', 'https://ja.wikipedia.org/wiki/%E6%97%A5%E6%9C%AC'],
            'query' => ['https://example.com/?q=naïve&n=1', 'https://example.com/?q=na%C3%AFve&n=1'],
            'bytes that are not UTF-8' => ["http://example.com/caf\xE9", 'http://example.com/caf%E9'],
            'space' => ['http://example.com/a b?c=d e', 'http://example.com/a%20b?c=d%20e'],
            'full-width digits are an address' => ['http://１２７.0.0.1/', 'http://127.0.0.1/'],
            'encoded path stays encoded' => ['http://example.com/caf%C3%A9', 'http://example.com/caf%C3%A9'],
            'ASCII URL is left alone' => ['HTTP://Example.com', 'HTTP://Example.com'],
            'ASCII URL with unusual characters is left alone' => ["http://example.com/a|b{c}^'\"<d>?x=[1]#f", "http://example.com/a|b{c}^'\"<d>?x=[1]#f"],
            'other scheme' => ['ftp://bücher.example/', false],
            'other scheme, ASCII' => ['file:///etc/passwd', false],
            'no host' => ['http://', false],
            'host that is not valid' => ["http://b\xFCcher.example/", false],
            'space in the host' => ['http://exa mple.com/', false],
        ];
    }

    #[DataProvider('urls')]
    public function testNormalise(string $url, string|false $expected): void
    {
        $this->assertSame($expected, SafeHttpUrl::normalise($url));
        if ($expected !== false) {
            $this->assertSame($expected, SafeHttpUrl::normalise($expected), 'normalising again changes nothing');
        }
    }

    public function testNormalisedAddressIsRefusedByTheGuard(): void
    {
        $this->assertFalse(SafeHttpUrl::resolve(SafeHttpUrl::normalise('http://１２７.0.0.1/')));
        $this->assertFalse(SafeHttpUrl::resolve(SafeHttpUrl::normalise('http://ⓛocalhost/')));
    }
}
