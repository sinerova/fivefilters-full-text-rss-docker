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
        @unlink(self::$staged . '/custom_index.php');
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
            'variables with any names' => ['$defaults = $loaded = $name = $options->max_entries; $text = [$defaults => 1]; $default = $value = null;'],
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
        $this->assertStringContainsString('<link>' . self::fixtureUrl('/echo-accept-encoding.html?a%3Ab&amp;amp;c') . '</link>', self::render(self::fixtureUrl('/echo-accept-encoding.html?a%3Ab&amp;c')));
    }

    /** 0 and 1 mean none and a random one in a request, and numbers of proxies in the settings. */
    #[DataProvider('proxies')]
    public function testProxyByNumber(string $chosen, array $params, string $expected): void
    {
        file_put_contents(self::$staged . '/custom_config.php', "<?php\n\$options->debug = true; \$options->proxy_servers = [['host' => '127.0.0.1:1'], ['host' => '127.0.0.1:2']]; \$options->proxy = $chosen;\n");
        $this->assertMatchesRegularExpression("/^\* Proxy $expected be used/m", self::render(self::fixtureUrl('/article.html'), ['debug' => '1'] + $params));
    }

    public static function proxies(): array
    {
        return [
            'the first' => ['0', [], '0 will'],
            'the second' => ['1', [], '1 will'],
            'as text' => ['"1"', [], '1 will'],
            'none' => ['false', [], 'will not'],
            'none, as text' => ['"FALSE"', [], 'will not'],
            'none, by request' => ['1', ['proxy' => '0'], 'will not'],
            'random, by request' => ['false', ['proxy' => '1'], '[01] will'],
        ];
    }

    public function testStartPageOfOnesOwn(): void
    {
        file_put_contents(self::$staged . '/custom_config.php', "<?php\nfunction feedLimit() { return 30; }\n\$options->max_entries = feedLimit();\n");
        copy(self::$staged . '/index.php', self::$staged . '/custom_index.php');
        $this->assertStringContainsString('Items (up to 30)', self::render('', endpoint: 'index.php'), 'a copy of index.php');
        file_put_contents(self::$staged . '/custom_index.php', '<?php echo "$options->max_entries " . _FF_FTR_VERSION;');
        $this->assertSame('30 3.8', self::render('', endpoint: 'index.php'));
    }

    public function testStartPageHasTheNumberOfItemsForAKeyIfOneIsNeeded(): void
    {
        file_put_contents(self::$staged . '/custom_config.php', "<?php\n\$options->api_keys = [1 => 'k']; \$options->key_required = true; \$options->default_entries_with_key = 17;\n");
        $this->assertStringContainsString('min="1" value="17"', self::render('', endpoint: 'index.php'));
    }

    /** A relative link is resolved against xml:base, the channel's link or the feed's address. A guid is not an address. */
    public function testRelativeLinksOfItems(): void
    {
        $atom = static fn(string $base) => self::fixtureUrl('/given-feed.xml?xml=' . rawurlencode("<feed xmlns=\"http://www.w3.org/2005/Atom\"$base><title>T</title><id>f</id><entry><title>E</title><id>e</id><link href=\"article.html\"/></entry></feed>"));
        $link = '<link>' . self::fixtureUrl('/article.html') . '</link>';
        foreach (['', ' xml:base="' . self::fixtureUrl('/') . '"'] as $base) {
            $feed = self::render($atom($base));
            $this->assertStringContainsString($link, $feed);
            $this->assertStringContainsString('First paragraph', $feed);
        }
        $this->assertStringContainsString('<link>' . self::fixtureUrl('/sub/article.html') . '</link>', self::render($atom(' xml:base="/sub/"')));
        foreach (['<feed version="0.3" xmlns="http://purl.org/atom/ns#"><title>T</title><entry><title>E</title><link rel="alternate" href="article.html"/></entry></feed>',
            '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns="http://purl.org/rss/1.0/"><channel><title>T</title></channel><item><title>E</title><link>article.html</link></item></rdf:RDF>'] as $xml) {
            $this->assertStringContainsString($link, self::render(self::fixtureUrl('/given-feed.xml?xml=' . rawurlencode($xml))));
        }
        $this->assertStringContainsString('<link>http://example.org/a</link>', self::render(self::givenFeed('<item><title>E</title><link>/a</link></item>')));
        $item = self::render(self::givenFeed('<item><title>E</title><guid>17</guid></item><item><title>F</title><link></link><guid>18</guid></item>'));
        $this->assertSame(1, substr_count($item, '<link>'), "the channel's only");
    }

    /** A link to something else, such as a related page, does not say how the address of the item is resolved. */
    public function testOnlyTheLinkToTheItemItselfIsResolved(): void
    {
        $base = self::fixtureUrl('/');
        $feed = static fn(string $xml) => self::render(self::fixtureUrl('/given-feed.xml?xml=' . rawurlencode($xml)));
        foreach (['http://www.w3.org/2005/Atom', 'http://purl.org/atom/ns#'] as $atom) {
            $rss = $feed("<rss version=\"2.0\" xmlns:a=\"$atom\"><channel><title>T</title><item><title>E</title><guid>article.html</guid><a:link rel=\"related\" href=\"article.html\"/></item></channel></rss>");
            $this->assertStringNotContainsString('article.html</link>', $rss, 'a guid is not an address');
        }
        $entry = $feed("<feed xmlns=\"http://www.w3.org/2005/Atom\"><title>T</title><id>f</id><entry><title>E</title><id>e</id><link rel=\"related\" href=\"article.html\" xml:base=\"{$base}other/\"/><link href=\"article.html\" xml:base=\"$base\"/></entry></feed>");
        $this->assertStringContainsString("<link>{$base}article.html</link>", $entry);
    }

    /** %3A in a path is read as a colon, which some sites need, but a query stays as it is. */
    public function testAddressInTheQueryOfAnItemStaysEncoded(): void
    {
        $link = self::fixtureUrl('/article.html?a=https%3A%2F%2Fexample.org');
        $this->assertStringContainsString("<link>$link</link>", self::render(self::givenFeed("<item><title>E</title><link>$link</link></item>")));
    }

    public function testNoImagesAlsoIfThereIsNoArticle(): void
    {
        $gone = self::fixtureUrl('/gone');
        $feed = self::render(self::givenFeed("<item><title>E</title><link>$gone</link><description>&lt;p&gt;Short&lt;/p&gt;&lt;img src='http://example.org/i.jpg'&gt;</description></item>"), ['images' => '0']);
        $this->assertStringContainsString('Short', $feed);
        $this->assertStringNotContainsString('&lt;img', $feed);
        $this->assertTrue(class_exists(Pages::class), 'MediaFile is in the same file');
        $image = new MediaFile('http://example.org/i.jpg', 'image/jpeg', 'Image');
        $this->assertStringContainsString('<img', $image->html(true));
        $this->assertStringNotContainsString('<img', $image->html(false));
    }

    /** rewrite_url can lead to another host, which the options must allow. */
    public function testRewrittenAddressMustBeAllowed(): void
    {
        $from = self::fixtureUrl('/article.html');
        $settings = "<?php\n\$options->rewrite_url = ['/article.html' => ['/article.html' => '/media/link.html']];\n";
        file_put_contents(self::$staged . '/custom_config.php', $settings);
        $this->assertStringContainsString('Photo', self::render($from, ['accept' => 'html']));
        file_put_contents(self::$staged . '/custom_config.php', "$settings\$options->blocked_urls = ['/media/'];\n");
        $blocked = self::render($from, ['accept' => 'html']);
        $this->assertStringNotContainsString('Photo', $blocked);
        $this->assertStringContainsString('unable to retrieve', $blocked);
    }

    public function testDebugForTheAdminAreaIsOffWithoutAMessage(): void
    {
        file_put_contents(self::$staged . '/custom_config.php', "<?php\n\$options->debug = 'admin';\n");
        $this->assertSame('Debugging is disabled.', self::render(self::fixtureUrl('/article.html'), ['debug' => '1']));
        $this->assertStringNotContainsString('cannot have the value', (string)@file_get_contents(self::$errorLog));
    }

    public function testExtractPhpTakesTheShortNameOfTheLanguageParameter(): void
    {
        $page = ['inputhtml' => '<html lang="de"><body><article itemprop="articleBody"><p>Ein Absatz mit etwas Text.</p></article></body></html>'];
        $this->assertSame('de', self::extract($page)['language']);
        $this->assertNull(self::extract($page + ['l' => '0'])['language']);
    }

    public function testExcerptOfTextIsEscapedOnce(): void
    {
        $feed = self::render(self::givenFeed('<item><title>E</title><link>' . self::fixtureUrl('/gone') . '</link><description>&lt;p&gt;Cats &amp;amp; Dogs&lt;/p&gt;</description></item>'), ['content' => 'text', 'summary' => '1']);
        $this->assertStringContainsString('Cats &amp; Dogs</description>', $feed);
        $this->assertStringContainsString('Cats &amp;amp; Dogs</content:encoded>', $feed);
    }

    /** Tags in the text of an article, such as one about HTML, are text. A reader must not take them for tags. */
    public function testExcerptKeepsTagsThatAreText(): void
    {
        $page = ['inputhtml' => '<article itemprop="articleBody"><p>The &lt;div&gt; element, and &lt;img src=x onerror=alert(1)&gt; too.</p><p>More.</p></article>'];
        foreach ([[], ['content' => 'text']] as $form) {
            $this->assertStringStartsWith('The < div> element, and < img src=x onerror=alert(1)> too.', self::extract($page + $form)['excerpt']);
        }
        $feed = self::givenFeed('<item><title>E</title><link>' . self::fixtureUrl('/gone') . '</link><description>&lt;p&gt;The &amp;lt;div&amp;gt; element&lt;/p&gt;</description></item>');
        $this->assertStringContainsString('The &lt; div&gt; element</description>', self::render($feed, ['content' => 'text', 'summary' => '1']));
    }

    /** About 38,000 levels ended the process, in PHP's own code. */
    public function testPageWithElementsNestedVeryDeeply(): void
    {
        foreach (['span', 'q'] as $tag) {
            $deep = str_repeat("<$tag>", 60000) . 'Deep down.' . str_repeat("</$tag>", 60000);
            $page = ['inputhtml' => "<html><body><div>" . str_repeat('<p>A paragraph, with commas, and enough words for an article.</p>', 6) . "$deep</div></body></html>"];
            foreach ([[], ['content' => 'text'], ['links' => 'footnotes', 'images' => '0']] as $form) {
                $this->assertStringContainsString('Deep down.', self::extract($page + $form)['content']);
            }
        }
    }

    public function testHostWithADotAtTheEndIsPinnedAndHasItsRules(): void
    {
        $target = ['url' => 'http://example.org./a', 'host' => 'example.org', 'port' => 80, 'ip' => '192.0.2.1', 'ips' => ['192.0.2.1']];
        $this->assertSame('example.org.:80:192.0.2.1', SafeHttpUrl::formatResolveEntry($target));
        $this->assertSame('example.org:80:192.0.2.1', SafeHttpUrl::formatResolveEntry(['url' => 'http://example.org/a'] + $target));
        $folder = sys_get_temp_dir() . '/' . uniqid('rules');
        mkdir($folder);
        file_put_contents("$folder/example.org.txt", "title: //h1\n");
        $this->assertSame(['//h1'], new SiteConfigs($folder, '')->forPage('http://www.example.org./a')->all('title'));
        unlink("$folder/example.org.txt");
        rmdir($folder);
    }
}
