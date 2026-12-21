<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Lazy images without a src, relative audio and video URLs, links=remove for a lone link, and many line breaks. */
#[Group('integration')]
final class MediaAndMarkupTest extends TestCase
{
    use EndpointHarness {
        tearDown as private assertNoDiagnostics;
    }

    protected function tearDown(): void
    {
        self::siteConfig(null);
        $this->assertNoDiagnostics();
    }

    private static function body(string $page, array $params = []): Dom\HTMLElement
    {
        $items = self::descriptions(self::render(self::fixtureUrl("/media/$page.html"), $params + ['accept' => 'html']));
        self::assertCount(1, $items);
        $doc = Dom\HTMLDocument::createFromString('<!DOCTYPE html><body></body>', LIBXML_NOERROR);
        $doc->body->innerHTML = reset($items);
        return $doc->body;
    }

    public function testLazyImagesWithoutASourceGetTheirRealSource(): void
    {
        $body = self::body('lazy');
        $src = [];
        foreach ($body->querySelectorAll('img') as $img) {
            $src[$img->getAttribute('alt')] = $img->getAttribute('src');
        }
        $this->assertSame([
            'no src' => self::fixtureUrl('/media/1.jpg'),
            'empty src' => self::fixtureUrl('/media/2.jpg'),
            'real src' => self::fixtureUrl('/media/3.jpg'),
            'empty data-src' => self::fixtureUrl('/media/4.gif'),
            'empty src only' => '',
        ], $src);
    }

    public function testAudioAndVideoUrlsAreAbsolute(): void
    {
        $body = self::body('video');
        $urls = [];
        foreach (['src', 'poster'] as $attr) {
            foreach ($body->querySelectorAll("[$attr]") as $e) {
                $urls[] = $e->localName . ' ' . $attr . ' ' . $e->getAttribute($attr);
            }
        }
        $base = self::fixtureUrl('/media/');
        $this->assertSame([
            "video src {$base}a.mp4", "track src {$base}a.vtt", "audio src {$base}b.mp3", "source src {$base}c.ogg",
            'source src https://cdn.example/c.mp3', "video poster {$base}a.jpg",
        ], $urls);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function loneLink(): array
    {
        return [
            'kept' => [[], '<a href="%s"><img src="%s" alt="Photo"></a>'],
            'removed' => [['links' => 'remove'], '<img src="%2$s" alt="Photo">'],
        ];
    }

    #[DataProvider('loneLink')]
    public function testLinkThatIsTheWholeArticleIsRemovedToo(array $params, string $expected): void
    {
        self::siteConfig("body: //div[@id='photo']\nprune: no\n");
        $items = self::descriptions(self::render(self::fixtureUrl('/media/link.html'), $params + ['accept' => 'html']));
        $this->assertSame(sprintf($expected, self::fixtureUrl('/media/big.html'), self::fixtureUrl('/media/5.jpg')), reset($items));
    }

    public function testPageWithThousandsOfLineBreaksIsExtracted(): void
    {
        $this->assertStringContainsString('After the line breaks', self::body('breaks')->textContent);
    }
}
