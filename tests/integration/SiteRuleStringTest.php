<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Site rules whose XPath gives a string, which is '' if substring-before() and the like do not match, and titles
 * and excerpts with a <.
 */
#[Group('integration')]
final class SiteRuleStringTest extends TestCase
{
    use EndpointHarness {
        tearDown as private assertNoDiagnostics;
    }

    protected function tearDown(): void
    {
        self::siteConfig(null);
        $this->assertNoDiagnostics();
    }

    private static function item(array $params, string $title = 'Page title', string $text = 'Start'): SimpleXMLElement
    {
        static $n = 0; // a new URL each time, so that nothing comes from the cache
        $url = self::fixtureUrl('/titled/page?') . http_build_query(['title' => $title, 'text' => $text, 'n' => ++$n]);
        $rss = simplexml_load_string(self::render($url, $params + ['accept' => 'html']));
        self::assertNotFalse($rss);
        return $rss->channel->item;
    }

    public function testTitleRuleWithoutAMatchIsSkipped(): void
    {
        self::siteConfig("title: substring-before(//title, ' | Site')\n");
        $this->assertSame('Page title', (string)self::item([])->title, 'detected');
        self::siteConfig("title: substring-before(//title, ' | Site')\ntitle: //h2\n");
        $this->assertSame('Second heading', (string)self::item([])->title, 'the next rule');
        self::siteConfig("title: substring-before(//title, ' title')\ntitle: //h2\n");
        $this->assertSame('Page', (string)self::item([])->title, 'a match');
    }

    public function testSinglePageLinkRuleWithoutAMatchIsSkipped(): void
    {
        self::siteConfig("single_page_link: substring-after(//link[@rel='none']/@href, 'x')\n");
        $this->assertStringContainsString('Start of the article', (string)self::item([])->description);
        self::siteConfig("single_page_link: substring-after(//link[@rel='none']/@href, 'x')\nsingle_page_link: //a[@id='full']\n");
        $this->assertStringContainsString('The full article', (string)self::item([])->description, 'the next rule');
    }

    public function testNextPageLinkRuleWithoutAMatchIsSkipped(): void
    {
        self::siteConfig("next_page_link: substring-after(//link[@rel='none']/@href, 'x')\nnext_page_link: //a[@id='full']\n");
        $description = (string)self::item([])->description;
        $this->assertStringContainsString('Start of the article', $description);
        $this->assertStringContainsString('The full article', $description, 'the next rule');
    }

    public function testLessThanDoesNotCutTitleOrExcerpt(): void
    {
        $item = self::item(['summary' => '1'], 'Why I <3 writing PHP', 'If x <y then the loop, where n <10, ends at the start');
        $this->assertSame('Why I <3 writing PHP', (string)$item->title);
        $this->assertStringStartsWith('If x < y then the loop, where n <10, ends at the start of the article', (string)$item->description);
    }
}
