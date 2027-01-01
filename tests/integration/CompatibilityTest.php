<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Settings, parameters and pages that earlier versions handled, and that a rewrite once lost (or never got right). */
#[Group('integration')]
final class CompatibilityTest extends TestCase
{
    use EndpointHarness {
        tearDown as private assertNoDiagnostics;
    }

    protected function tearDown(): void
    {
        self::siteConfig(null);
        @unlink(self::$staged . '/custom_config.php');
        $this->assertNoDiagnostics();
    }

    /** @return array<string, mixed> the JSON of extract.php */
    private static function extract(array $params, string $path = '/article.html'): array
    {
        $json = json_decode(self::render(self::fixtureUrl($path), $params, 'extract.php'), true);
        self::assertIsArray($json);
        return $json;
    }

    private static function givenFeed(string $items): string
    {
        return self::fixtureUrl('/given-feed.xml?items=' . rawurlencode($items));
    }

    /** Seconds that the only entry in the cache is kept. */
    private static function keptFor(string $url, array $params = []): int
    {
        self::render($url, $params);
        $entries = glob(self::$staged . '/cache/rss/ftr-*/ftr-*');
        self::assertCount(1, $entries);
        return (int)explode(' ', file_get_contents($entries[0]))[1] - time();
    }

    /** @return array<string, array{string}> */
    public static function oldSettings(): array
    {
        return [
            'proxies without names, a random one' => ['$options->proxy_servers = ["direct"];'],
            'proxies without names, by number' => ['$options->proxy_servers = [[], "direct"]; $options->proxy = 1;'],
            'a fingerprint with only the host' => ['$options->fingerprints = ["paragraph" => "fingerprint.wordpress.com"];'],
            'the version' => ['$options->message_to_append = _FF_FTR_VERSION;'],
            'an option that is gone, with a function' => ['$options->gone = static fn() => 1;'],
            'a new object' => ['$options = new stdClass(); $options->max_entries = 3;'],
            'hosts as text' => ['$options->allowed_hosts = "127.0.0.1, example.org";'],
            'values that the option cannot have' => ['$options->max_entries = "many"; $options->caching = []; $options->content = "maybe";'],
        ];
    }

    #[DataProvider('oldSettings')]
    public function testSettingsOfAnEarlierVersionWork(string $settings): void
    {
        file_put_contents(self::$staged . '/custom_config.php', "<?php\n$settings\n");
        $this->assertStringContainsString('First paragraph', self::render(self::fixtureUrl('/feed.xml')));
    }

    public function testAccessKeyThatIsANumber(): void
    {
        file_put_contents(self::$staged . '/custom_config.php', "<?php\n\$options->api_keys = [1 => 4711]; \$options->key_required = true;\n");
        $this->assertStringContainsString('First paragraph', self::render(self::fixtureUrl('/feed.xml'), ['key' => '4711', 'key_redirect' => '0']));
    }

    /** A site that is down is asked again soon. An empty feed is not down. */
    public function testHowLongResultsWithoutItemsAreKept(): void
    {
        $this->assertEqualsWithDelta(7200, self::keptFor(self::givenFeed('')), 30);
    }

    public function testPageWithoutAnArticleIsReadAgainSoon(): void
    {
        $this->assertEqualsWithDelta(300, self::keptFor(self::fixtureUrl('/echo-accept-encoding.html'), ['exc' => '1', 'accept' => 'html']), 30);
    }

    /** The feed's own address is part of the result. */
    public function testCachedFeedNamesTheAddressThatWasAskedFor(): void
    {
        $url = self::fixtureUrl('/feed.xml');
        self::render($url);
        $this->assertStringContainsString('max=10', self::render($url, ['max' => '10']));
    }

    /** SimplePie needs more than the memory limit to find out that this page is no feed. */
    public function testLargeWebPageIsNotReadAsAFeed(): void
    {
        $this->assertStringContainsString('After the line breaks', self::render(self::fixtureUrl('/media/breaks.html')));
    }

    public function testBlankAuthorsOfAFeedAreNotAuthors(): void
    {
        $item = '<item><title>T</title><dc:creator> </dc:creator><dc:creator> Ann </dc:creator></item>';
        $this->assertSame(1, substr_count($xml = self::render(self::givenFeed($item)), '<dc:creator>'));
        $this->assertStringContainsString('<dc:creator>Ann</dc:creator>', $xml);
    }

    public function testExcerptOfAnArticleWithOneOrNoParagraph(): void
    {
        self::siteConfig("body: //article\nprune: no\n");
        foreach (['<p>Only one paragraph.</p>', 'Only one paragraph.'] as $html) {
            $json = self::extract(['inputhtml' => "<article>$html</article>"]);
            $this->assertSame('Only one paragraph.', $json['excerpt']);
            $this->assertStringContainsString('Only one paragraph.', $json['content']);
        }
    }

    public function testExtractPhpTakesTheLanguageAndContentParameters(): void
    {
        $this->assertSame('en', self::extract([])['language']);
        $this->assertNull(self::extract(['lang' => '0'])['language']);
        $json = self::extract(['content' => '0']);
        $this->assertNull($json['content']);
        $this->assertStringContainsString('First paragraph', $json['excerpt']);
    }

    public function testDebugShowsAPageAsItWasReceivedAndAsItWasParsed(): void
    {
        file_put_contents(self::$staged . '/custom_config.php', "<?php\n\$options->debug = true;\n");
        self::siteConfig("replace_string(one): two\n");
        $show = static fn(string $what, array $page) => self::render(self::fixtureUrl('/article.html'), ['debug' => $what] + $page, 'extract.php');
        $page = ['inputhtml' => '<p>one<p>last'];
        $this->assertStringContainsString("\n<p>one<p>last", $show('rawhtml', $page));
        $this->assertStringContainsString('<p>two</p><p>last</p></body>', $show('parsedhtml', $page));
        $this->assertStringContainsString('200 OK', $show('rawhtml', []));
    }

    /** An allowed site cannot send us to one that is not. localhost is the same server. */
    public function testRedirectToAHostThatIsNotAllowedIsNotFollowed(): void
    {
        file_put_contents(self::$staged . '/custom_init.php', '<?php SafeHttpUrl::$testAllowedHosts[] = "localhost:' . FTR_FIXTURE_PORT . '";');
        try {
            $feed = self::fixtureUrl('/to-other-host?path=/feed.xml');
            $page = self::givenFeed('<item><title>T</title><link>' . self::fixtureUrl('/to-other-host?path=/article.html') . '</link></item>');
            foreach ([$feed, $page] as $url) {
                $this->assertStringContainsString('First paragraph', self::render($url), 'followed if all are allowed');
            }
            foreach (['$options->allowed_hosts = ["127.0.0.1"];', '$options->blocked_urls = ["localhost"];'] as $setting) {
                file_put_contents(self::$staged . '/custom_config.php', "<?php\n$setting\n");
                foreach ([$feed, $page] as $url) {
                    $this->assertStringNotContainsString('First paragraph', self::render($url), $setting);
                }
            }
        } finally {
            unlink(self::$staged . '/custom_init.php');
        }
    }

    /** What each of these settings and rules changes, which no other test shows. @return array<string, array{string, string, string, string}> */
    public static function settingsAndWhatTheyDo(): array
    {
        $feed = '/feed.xml';
        return [
            'enabled' => ['$options->enabled = false;', '', $feed, 'currently disabled'],
            'rewrite_url' => ['$options->rewrite_url = ["127.0.0.1" => ["gone.html" => "article.html"]];', '', '/gone.html', 'First paragraph'],
            'message_to_prepend' => ['$options->message_to_prepend = "Before {url}";', '', '/article.html', 'Before http://127.0.0.1'],
            'message_to_append' => ['$options->message_to_append = "After {effective-url}";', '', '/article.html', 'After http://127.0.0.1'],
            'error_message' => ['$options->error_message = "Not today";', '', '/gone.html', 'Not today'],
            'a picture' => ['', '', '/picture.png', 'alt=&quot;Image&quot;'],
            'content_type_exc' => ['$options->content_type_exc = ["image" => ["action" => "exclude"]];', '', '/picture.png', "</atom:link>\n</channel>"],
            'single_page_link' => ['', "single_page_link: string('/article.html')", '/parameters.html', 'First paragraph'],
            'if_page_contains, and it does' => ['', "single_page_link: string('/article.html')\nif_page_contains: //article", '/parameters.html', 'First paragraph'],
            'if_page_contains, and it does not' => ['', "single_page_link: string('/article.html')\nif_page_contains: //blink", '/parameters.html', 'link to another page'],
            'native_ad_clue' => ['', 'native_ad_clue: //article', '/parameters.html', '<dc:type>Native Ad</dc:type>'],
        ];
    }

    #[DataProvider('settingsAndWhatTheyDo')]
    public function testSettingsAndRules(string $settings, string $rules, string $path, string $expected): void
    {
        file_put_contents(self::$staged . '/custom_config.php', "<?php\n$settings\n");
        self::siteConfig("$rules\n");
        $this->assertStringContainsString($expected, self::render(self::fixtureUrl($path)));
    }

    public function testItemsThatAreAdvertisingCanBeLeftOut(): void
    {
        $url = self::givenFeed('<item><title>T</title><link>' . self::fixtureUrl('/parameters.html') . '</link><enclosure url="http://example.org/a.mp3" type="audio/mpeg" length="1"/></item>');
        $this->assertStringContainsString('<media:content url="http://example.org/a.mp3"', self::render($url));
        file_put_contents(self::$staged . '/custom_config.php', "<?php\n\$options->keep_enclosures = false;\n");
        $this->assertStringNotContainsString('<media:content', self::render($url));
        file_put_contents(self::$staged . '/custom_config.php', "<?php\n\$options->remove_native_ads = true;\n");
        self::siteConfig("native_ad_clue: //article\n");
        $this->assertStringNotContainsString('<item>', self::render($url));
    }

    public function testDebugRequestsDoNotUseTheCache(): void
    {
        file_put_contents(self::$staged . '/custom_config.php', "<?php\n\$options->debug = true;\n");
        self::render(self::fixtureUrl('/feed.xml'));
        $this->assertStringContainsString('Processing feed item 1', self::render(self::fixtureUrl('/feed.xml'), ['debug' => '1']));
        $this->assertStringContainsString('<rss', self::render(self::fixtureUrl('/feed.xml')));
    }

    public function testAccessKeysCanHaveNames(): void
    {
        file_put_contents(self::$staged . '/custom_config.php', "<?php\n\$options->api_keys = ['my reader' => 'secret']; \$options->key_required = true;\n");
        $url = self::fixtureUrl('/feed.xml');
        $this->assertStringContainsString('&amp;key=my+reader&amp;hash=' . sha1("secret$url"), self::render($url, ['key' => 'secret', 'key_redirect' => '0']));
        $this->assertStringContainsString('First paragraph', self::render($url, ['key' => 'my reader', 'hash' => sha1("secret$url")]));
        $this->assertStringContainsString('valid key', self::render($url, ['key' => 'my reader', 'hash' => 'x']));
    }

    public function testStylesAreNotTextOfTheArticle(): void
    {
        self::siteConfig("body: //article\nprune: no\n");
        $deep = str_repeat('<div>', 105) . '<style>a{}</style>deep' . str_repeat('</div>', 105);
        $json = self::extract(['inputhtml' => "<article><p><style>p{}</style>Visible</p>$deep</article>", 'content' => 'text']);
        $this->assertSame('Visible', $json['excerpt']);
        $this->assertSame("Visible\n\ndeep", $json['content']);
    }

    /** SimplePie writes the colons in the address of an item as %3A, but this one is from the request. */
    public function testAddressOfThePageIsTheOneThatWasAskedFor(): void
    {
        $this->assertStringContainsString('<link>http://127.0.0.1:8082/echo-accept-encoding.html?a%3Ab&amp;amp;c</link>', self::render(self::fixtureUrl('/echo-accept-encoding.html?a%3Ab&amp;c')));
    }
}
