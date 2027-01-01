<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs makefulltextfeed.php against the local fixture feed and checks the RSS output.
 * Runs in a child PHP process so the endpoint's globals and exit() cannot affect the suite.
 */
#[Group('integration')]
final class FeedOutputTest extends TestCase
{
    private static function fixtureReachable(): bool
    {
        $fp = @fsockopen(FTR_FIXTURE_HOST, FTR_FIXTURE_PORT, $errno, $errstr, 1);
        if ($fp) {
            fclose($fp);
            return true;
        }
        return false;
    }

    private static ?string $staged = null;
    private static ?string $errorLog = null;

    private static function errorLogPath(): string
    {
        if (self::$errorLog === null) {
            self::$errorLog = sys_get_temp_dir() . '/ftrfeed-errors-' . bin2hex(random_bytes(4)) . '.log';
        }
        return self::$errorLog;
    }

    /** App copy plus the shipped custom_config.php, laid out as in the image. */
    public static function setUpBeforeClass(): void
    {
        $dir = sys_get_temp_dir() . '/ftrfeed-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(FTR_APP_DIR, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $e) {
            $t = $dir . substr($e->getPathname(), strlen(FTR_APP_DIR));
            $e->isDir() ? mkdir($t, 0777, true) : copy($e->getPathname(), $t);
        }
        copy(dirname(FTR_APP_DIR) . '/docker/custom_config.php', $dir . '/custom_config.php');
        self::$staged = $dir;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$staged === null) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$staged, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $e) {
            $e->isDir() ? rmdir($e->getPathname()) : unlink($e->getPathname());
        }
        rmdir(self::$staged);
        self::$staged = null;
    }

    private static function render(
        string $feedUrl,
        array $params = array(),
        array $serverOverrides = array(),
        array $envOverrides = array(),
        string $entryScript = 'makefulltextfeed.php',
        string $prelude = ''
    ): string {
        $script = tempnam(sys_get_temp_dir(), 'ftr');
        $allowed = var_export(array(FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT), true);
        $app = var_export(self::$staged, true);
        $query = var_export(array_merge(array('url' => $feedUrl), $params), true);
        $server = var_export($serverOverrides, true);
        $envSetup = '';
        foreach ($envOverrides as $k => $v) {
            $envSetup .= 'putenv(' . var_export($k . '=' . $v, true) . ");\n";
        }
        $target = var_export('/' . ltrim($entryScript, '/'), true);
        file_put_contents($script, <<<PHP
<?php
{$envSetup}require {$app} . '/libraries/SafeHttpUrl.php';
SafeHttpUrl::\$testAllowedHosts = {$allowed};
\$_GET = \$_REQUEST = {$query};
\$_SERVER['HTTP_HOST'] = 'localhost';
\$_SERVER['SERVER_NAME'] = 'localhost';
\$_SERVER['SCRIPT_NAME'] = {$target};
\$_SERVER['REQUEST_URI'] = {$target};
foreach ({$server} as \$_k => \$_v) {
    \$_SERVER[\$_k] = \$_v;
}
chdir({$app});
{$prelude}
include {$app} . {$target};
PHP);
        $devnull = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        // Log every PHP diagnostic (including deprecations) so tearDown() can fail the test on any.
        $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d error_reporting=E_ALL -d log_errors=1 -d error_log='
            . escapeshellarg(self::errorLogPath()) . ' ' . escapeshellarg($script) . ' 2>' . $devnull;
        $out = (string)shell_exec($cmd);
        unlink($script);
        return $out;
    }

    protected function tearDown(): void
    {
        $log = is_file(self::errorLogPath()) ? (string)file_get_contents(self::errorLogPath()) : '';
        @unlink(self::errorLogPath());
        $this->assertDoesNotMatchRegularExpression(
            '/PHP (Deprecated|Warning|Notice|Fatal error|Parse error)/',
            $log,
            'The endpoint must not raise PHP diagnostics'
        );
    }

    /** The shipped config caches results on disk; start every test with an empty cache so tests stay independent. */
    private static function clearStagedCache(): void
    {
        $dir = self::$staged . '/cache';
        if (!is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $e) {
            if ($e->isDir()) {
                @rmdir($e->getPathname());
            } elseif ($e->getFilename() !== 'index.php') {
                @unlink($e->getPathname());
            }
        }
    }

    protected function setUp(): void
    {
        self::clearStagedCache();
        @unlink(self::errorLogPath());
        if (!self::fixtureReachable()) {
            $this->markTestSkipped('Fixture server not running (see tests/README.md).');
        }
    }

    public function testFeedTitleIsEncodedOnceAndKeepsUtf8(): void
    {
        $xml = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml');
        $this->assertStringContainsString('<title>Fix &amp; Feed ü</title>', $xml);
        $this->assertStringNotContainsString('&amp;amp;', $xml, 'title must not be double-encoded');
    }

    public function testItemTitleIsEncodedOnce(): void
    {
        $xml = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml');
        $this->assertStringContainsString('<title>Item ü &amp; one</title>', $xml);
    }

    public function testOutputIsWellFormedXml(): void
    {
        $xml = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml');
        $dom = new DOMDocument();
        $ok = $dom->loadXML($xml);
        $this->assertTrue($ok, 'feed output must parse as XML');
    }

    /** The XSS filter is on by default (custom_config.php), with no xss parameter needed. */
    public function testScriptsAndEventHandlersAreStrippedByDefault(): void
    {
        $xml = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml');
        $this->assertStringNotContainsString('onclick', $xml);
        $this->assertStringNotContainsString('steal()', $xml);
        $this->assertStringNotContainsString('&lt;script', $xml);
        $this->assertStringNotContainsString('alert(', $xml);
    }

    public function testNormalContentSurvivesFiltering(): void
    {
        $xml = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml');
        $this->assertStringContainsString('First paragraph of a long enough article body', $xml);
        $this->assertStringContainsString('Third paragraph with an event handler', $xml);
        $this->assertStringContainsString('&lt;p&gt;', $xml, 'paragraph markup is kept');
    }

    /** HTML of the first RSS item's description, or '' if there is none. */
    private static function firstItemHtml(string $xml): string
    {
        $rss = @simplexml_load_string($xml);
        return ($rss && isset($rss->channel->item[0]->description)) ? (string)$rss->channel->item[0]->description : '';
    }

    private static function featuresUrl(): string
    {
        return 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/features.html';
    }

    /** 3.9.5: relative srcset URLs are rewritten to absolute form (3.8 removed the attribute). */
    public function testRelativeSrcsetIsRewrittenToAbsoluteUrls(): void
    {
        $html = self::firstItemHtml(self::render(self::featuresUrl()));
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;
        $this->assertStringContainsString('src="' . $base . '/img/a.jpg"', $html);
        $this->assertStringContainsString('srcset="' . $base . '/img/a-1x.jpg 1x, ' . $base . '/img/a-2x.jpg 2x"', $html);
    }

    public function testSrcsetWithDangerousSchemeIsNeverEmitted(): void
    {
        $html = self::firstItemHtml(self::render(self::featuresUrl()));
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('alert(7)', $html);
    }

    /** @return array<int, array{title:string, creator:string, pubDate:string}> */
    private static function items(string $xml): array
    {
        $rss = @simplexml_load_string($xml);
        $out = array();
        if (!$rss) return $out;
        foreach ($rss->channel->item as $item) {
            $dc = $item->children('http://purl.org/dc/elements/1.1/');
            $out[] = array('title' => (string)$item->title, 'creator' => (string)$dc->creator, 'pubDate' => (string)$item->pubDate);
        }
        return $out;
    }

    private static function jsonLdFeedUrl(): string
    {
        return 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/jsonld-feed.xml';
    }

    /** 3.9.7: title, author and date are read from JSON-LD. */
    public function testJsonLdSuppliesTitleAuthorAndDate(): void
    {
        $items = self::items(self::render(self::jsonLdFeedUrl(), array('use_extracted_title' => '1')));
        $this->assertCount(2, $items);
        $this->assertSame('JSON-LD Headline & More', $items[0]['title'], 'headline beats <title>/<h1>, entities decoded once');
        $this->assertSame('Ada Lovelace', $items[0]['creator'], '@id author reference resolved');
        $this->assertSame('Thu, 11 Feb 2021 10:30:00 +0000', $items[0]['pubDate']);
    }

    /** 3.9.9: JSON-LD data must not carry over from one item to the next. */
    public function testJsonLdDataDoesNotLeakIntoTheNextItem(): void
    {
        $items = self::items(self::render(self::jsonLdFeedUrl(), array('use_extracted_title' => '1')));
        $this->assertCount(2, $items);
        $this->assertNotSame('JSON-LD Headline & More', $items[1]['title']);
        $this->assertSame('', $items[1]['creator'], 'second item has no JSON-LD author');
        $this->assertNotSame($items[0]['pubDate'], $items[1]['pubDate'], 'second item has no JSON-LD date');
    }

    public function testSkipJsonLdSiteConfigDirectiveDisablesIt(): void
    {
        $file = self::$staged . '/site_config/custom/' . FTR_FIXTURE_HOST . '.txt';
        file_put_contents($file, "skip_json_ld: yes\n");
        try {
            $items = self::items(self::render(self::jsonLdFeedUrl(), array('use_extracted_title' => '1')));
        } finally {
            unlink($file);
        }
        $this->assertCount(2, $items);
        $this->assertNotSame('JSON-LD Headline & More', $items[0]['title']);
        $this->assertSame('', $items[0]['creator']);
    }

    /** Parser the extractor ended up using by default, read from inside the child process. */
    private static function defaultParserSeenBy(array $env = array(), array $params = array()): string
    {
        $probe = 'register_shutdown_function(function () { echo "\nPROBE:" . SiteConfig::$global_default_parser . "/" . '
            . '(isset($GLOBALS["extractor"]) ? $GLOBALS["extractor"]->defaultParser : "none"); });';
        $out = self::render(self::featuresUrl(), $params, array(), $env, 'makefulltextfeed.php', $probe);
        return preg_match('/PROBE:(\S+)/', $out, $m) ? $m[1] : '';
    }

    /** 3.9.5: HTML5-PHP is the default parser. */
    public function testHtml5ParserIsTheDefault(): void
    {
        $this->assertSame('html5php/html5php', self::defaultParserSeenBy());
    }

    public function testDefaultParserCanBeSetBackToLibxml(): void
    {
        $this->assertSame('libxml/libxml', self::defaultParserSeenBy(array('ftr_default_parser' => 'libxml')));
    }

    public function testDefaultParserFallsBackToLibxmlWhenNotAllowed(): void
    {
        $this->assertSame('libxml/libxml', self::defaultParserSeenBy(array('ftr_default_parser' => 'bogus')));
    }

    /** 3.9: &content=text converts the extracted content to plain text (wrapped at 70). */
    public function testContentTextReturnsPlainTextWrappedAt70(): void
    {
        $text = self::firstItemHtml(self::render(self::featuresUrl(), array('content' => 'text')));
        $this->assertStringContainsString('First paragraph of a long enough article body', $text);
        $this->assertStringContainsString('[Responsive A]', $text, 'image alt text kept');
        $this->assertDoesNotMatchRegularExpression('/<\/?[a-z]/i', $text, 'no markup in text output');
        $this->assertStringNotContainsString('srcset', $text);
        $this->assertStringNotContainsString('fixture-css-marker', $text, 'style element content must not leak into text');
        $lines = explode("\n", $text);
        $this->assertGreaterThan(1, count($lines));
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(70, mb_strlen($line, 'UTF-8'), $line);
        }
    }

    private static function escapedUrl(): string
    {
        return 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/escaped.html';
    }

    /**
     * An RSS description is HTML, so markup that the page showed as text (&lt;img onerror&gt;) must not become
     * live markup when the text is decoded. Escaped for RSS, raw for JSON.
     */
    public function testTextOutputInRssCannotBecomeLiveMarkupInAReader(): void
    {
        $xml = self::render(self::escapedUrl(), array('content' => 'text'));
        $desc = self::firstItemHtml($xml);
        $flat = preg_replace('/\s+/', ' ', $desc); // the converter wraps long lines
        $this->assertStringContainsString('Tom &amp; Jerry', $flat, 'text is HTML-escaped once for the feed');
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $flat, 'the markup shown on the page is still visible as text');
        $this->assertDoesNotMatchRegularExpression('/<\/?[a-z]/i', $desc, 'no live tags once the XML is decoded');
        // simulate a reader: render the decoded description as HTML and look for elements
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?><div>' . $desc . '</div>');
        $this->assertSame(0, $dom->getElementsByTagName('img')->length);
        $this->assertSame(0, $dom->getElementsByTagName('script')->length);
    }

    public function testTextOutputInJsonKeepsTheRawText(): void
    {
        $json = json_decode(self::render(self::escapedUrl(), array('content' => 'text', 'format' => 'json')), true);
        $item = $json['rss']['channel']['item'] ?? array();
        $item = isset($item[0]) ? $item[0] : $item;
        $flat = preg_replace('/\s+/', ' ', (string)($item['description'] ?? ''));
        $this->assertStringContainsString('Tom & Jerry', $flat);
        $this->assertStringContainsString('<img src=x onerror=alert(1)>', $flat, 'JSON carries the text as is');
    }

    public function testJsonLdTitleAndAuthorWithEncodedMarkupStayPlainText(): void
    {
        $xml = self::render(self::escapedUrl(), array('use_extracted_title' => '1'));
        $this->assertStringNotContainsString('<img', $xml);
        $this->assertStringNotContainsString('onerror=alert(11)', $xml);
        $this->assertStringNotContainsString('onerror=alert(12)', $xml);
        $items = self::items($xml);
        $this->assertSame('Mal Lory', $items[0]['creator']);
        $this->assertSame('Head line', $items[0]['title']);
    }

    /** 3.9.1: &content=text80 wraps at 80 characters. */
    public function testContentText80WrapsAt80(): void
    {
        $text = self::firstItemHtml(self::render(self::featuresUrl(), array('content' => 'text80')));
        $max = 0;
        foreach (explode("\n", $text) as $line) {
            $max = max($max, mb_strlen($line, 'UTF-8'));
        }
        $this->assertLessThanOrEqual(80, $max);
        $this->assertGreaterThan(70, $max, 'wider than the default width');
    }

    public function testTextAndHtmlOutputAreCachedSeparately(): void
    {
        $html1 = self::firstItemHtml(self::render(self::featuresUrl()));
        $text = self::firstItemHtml(self::render(self::featuresUrl(), array('content' => 'text')));
        $html2 = self::firstItemHtml(self::render(self::featuresUrl()));
        $this->assertStringContainsString('<p>', $html1);
        $this->assertStringNotContainsString('<p>', $text);
        $this->assertSame($html1, $html2, 'HTML request still gets HTML after a text request');
    }

    public function testTextOutputInJsonFormatAndSelfLinkKeepsTheParameter(): void
    {
        $json = json_decode(self::render(self::featuresUrl(), array('content' => 'text80', 'format' => 'json')), true);
        $this->assertIsArray($json);
        $desc = $json['rss']['channel']['item']['description'] ?? ($json['rss']['channel']['item'][0]['description'] ?? '');
        $this->assertStringNotContainsString('<p>', (string)$desc);
        $this->assertStringContainsString('content=text80', self::render(self::featuresUrl(), array('content' => 'text80')));
    }

    /** 3.9 removed html5_output: &content=html5 and &content=1 are accepted and change nothing. */
    public function testLegacyHtml5ContentValuesAreAcceptedAndChangeNothing(): void
    {
        $default = self::firstItemHtml(self::render(self::featuresUrl()));
        $this->assertStringContainsString('<p>', $default);
        foreach (array('html5', '1') as $value) {
            $this->assertSame($default, self::firstItemHtml(self::render(self::featuresUrl(), array('content' => $value))), "content=$value");
        }
    }

    /** 3.9.7: &images=0 removes images from the output. */
    public function testImagesZeroRemovesImages(): void
    {
        $with = self::firstItemHtml(self::render(self::featuresUrl()));
        $this->assertStringContainsString('<img', $with, 'control: images are kept by default');
        foreach (array('0', 'remove') as $value) {
            $without = self::firstItemHtml(self::render(self::featuresUrl(), array('images' => $value)));
            $this->assertStringContainsString('Second paragraph, also long enough', $without, 'article text is kept');
            $this->assertStringNotContainsString('<img', $without, "images=$value");
            $this->assertStringNotContainsString('srcset', $without, "images=$value");
        }
    }

    public function testExplicitXssZeroDoesNotDisableTheFilter(): void
    {
        $xml = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml', array('xss' => '0'));
        $this->assertStringNotContainsString('onclick', $xml);
    }
    public function testRejectsUnsupportedSchemeWithoutFetching(): void
    {
        $out = self::render('file:///etc/passwd');
        $this->assertSame('Invalid URL supplied', trim($out));
    }

    public function testBlockedTargetsGetGenericErrorNotEmptyFeed(): void
    {
        foreach (array('http://127.0.0.1:9/x', 'http://169.254.169.254/latest/meta-data/', 'http://10.0.0.5/feed', 'http://[::1]/feed') as $target) {
            $out = trim(self::render($target));
            $this->assertSame('This URL cannot be fetched', $out, $target);
        }
    }

    public function testAllowedHostsEnvAllowsListedHostAndBlocksOthers(): void
    {
        $feed = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml';
        $this->assertStringContainsString('<rss', self::render($feed, array(), array(), array('ftr_allowed_hosts' => FTR_FIXTURE_HOST)));
        $this->assertSame('<strong>URL blocked</strong>', trim(self::render($feed, array(), array(), array('ftr_allowed_hosts' => 'example.com,example.org'))));
    }

    /** Subscriber URLs without a scheme (or with feed://) are normalised before the host is checked. */
    public function testAllowedHostsAcceptsSchemelessAndFeedSchemeUrls(): void
    {
        $env = array('ftr_allowed_hosts' => FTR_FIXTURE_HOST);
        $hostPort = FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;
        foreach (array($hostPort . '/feed.xml', 'feed://' . $hostPort . '/feed.xml', 'FEED://' . $hostPort . '/feed.xml') as $url) {
            $out = self::render($url, array(), array(), $env);
            $this->assertStringContainsString('<rss', $out, $url);
            $this->assertStringNotContainsString('URL blocked', $out, $url);
        }
        // sec:// becomes https:// (the fixture only speaks http, so nothing is fetched): it must pass the host check, not be reported as blocked
        $this->assertStringNotContainsString('URL blocked', self::render('sec://' . $hostPort . '/feed.xml', array(), array(), $env));
        // and a scheme-less URL for another host is still refused
        $this->assertSame('<strong>URL blocked</strong>', trim(self::render('example.net/feed.xml', array(), array(), $env)));
    }

    public function testAllowedHostsIsNotBypassedByTheHostAppearingElsewhereInTheUrl(): void
    {
        $feed = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml?u=example.com';
        $out = self::render($feed, array(), array(), array('ftr_allowed_hosts' => 'example.com'));
        $this->assertSame('<strong>URL blocked</strong>', trim($out));
    }

    /** Deprecated substring option keeps working for existing configs when allowed_hosts is empty. */
    public function testLegacyAllowedUrlsStillWorks(): void
    {
        $feed = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml';
        $this->assertStringContainsString('<rss', self::render($feed, array(), array(), array('ftr_allowed_urls' => '127.0.0.1')));
        $this->assertSame('<strong>URL blocked</strong>', trim(self::render($feed, array(), array(), array('ftr_allowed_urls' => 'example.com'))));
    }

    public function testBlockedMessageDoesNotDiscloseNetworkDetails(): void
    {
        $out = self::render('http://10.0.0.5/feed');
        $this->assertStringNotContainsString('10.0.0.5', $out);
        $this->assertStringNotContainsString('private', strtolower($out));
        $this->assertStringNotContainsString('resolve', strtolower($out));
    }
    private static function nastyFeed(): string
    {
        return 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/nasty-feed.xml';
    }

    public function testHtml5ParserOptionExtractsContent(): void
    {
        $xml = self::render(self::nastyFeed(), array('parser' => 'html5php'));
        $this->assertStringContainsString('First paragraph of a long enough article body', $xml);
        $this->assertStringContainsString('Second paragraph, also long enough', $xml);
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml), 'output must be well-formed XML');
    }

    public function testHtml5ParserKeepsEntitiesAndUtf8(): void
    {
        $xml = self::render(self::nastyFeed(), array('parser' => 'html5php'));
        $this->assertStringContainsString('café', $xml);
        $this->assertStringContainsString('naïve', $xml);
        // The description is HTML inside XML, so a literal ampersand is escaped twice on the wire
        // and must decode to a single &amp; entity in the HTML.
        $this->assertStringContainsString('an ampersand &amp;amp; entity', $xml);
        $this->assertStringNotContainsString('&amp;amp;amp;', $xml);
    }

    public function testHtml5ParserNamespaceAndFormFeedPayloadsAreInert(): void
    {
        $xml = self::render(self::nastyFeed(), array('parser' => 'html5php'));
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml));
        $desc = $dom->getElementsByTagName('description');
        $body = '';
        foreach ($desc as $d) {
            $body .= $d->textContent;
        }
        $inner = new DOMDocument();
        @$inner->loadHTML('<?xml encoding="utf-8"?>' . $body);
        $this->assertSame(0, $inner->getElementsByTagName('script')->length);
        foreach ($inner->getElementsByTagName('*') as $el) {
            foreach ($el->attributes as $attr) {
                $this->assertStringStartsNotWith('on', $attr->name, 'no event handler survives: ' . $attr->name);
            }
        }
    }

    public function testHtml5ParserAndLibxmlBothExtractTheSameArticleText(): void
    {
        $a = self::render(self::nastyFeed(), array('parser' => 'html5php'));
        $b = self::render(self::nastyFeed(), array('parser' => 'libxml'));
        foreach (array($a, $b) as $xml) {
            $this->assertStringContainsString('First paragraph of a long enough article body', $xml);
            $this->assertStringContainsString('Final paragraph with ordinary content', $xml);
        }
    }

    public function testHtml5ParserIsRejectedWhenNotAllowedByConfig(): void
    {
        // allowed_parsers is a server setting; an unlisted value falls back to the default parser.
        $xml = self::render(self::nastyFeed(), array('parser' => 'nonexistent'));
        $this->assertStringContainsString('First paragraph of a long enough article body', $xml);
    }
    public function testDcIdentifierIsPerItemNotStaleFromPreviousItem(): void
    {
        $feed = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/identifier-feed.xml';
        $xml = self::render($feed);
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml), 'output must be well-formed XML');
        $items = $dom->getElementsByTagName('item');
        $this->assertSame(3, $items->length);
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;
        $expected = array(
            $base . '/article.html',
            $base . '/gone.html',
            $base . '/nasty.html',
        );
        foreach ($items as $n => $item) {
            $ids = array();
            foreach ($item->getElementsByTagName('identifier') as $id) {
                $ids[] = $id->textContent;
            }
            $this->assertSame(array($expected[$n]), $ids, 'item ' . ($n + 1) . ' must have exactly its own dc:identifier');
        }
    }

    public function testRss2StructureMatchesFreshRssReaderExpectations(): void
    {
        $xml = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml');
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml), 'output must be well-formed XML');
        $root = $dom->documentElement;
        $this->assertSame('rss', $root->nodeName);
        $this->assertSame('2.0', $root->getAttribute('version'));
        $channel = $root->getElementsByTagName('channel');
        $this->assertSame(1, $channel->length);
        $items = $channel->item(0)->getElementsByTagName('item');
        $this->assertGreaterThan(0, $items->length);
        foreach ($items as $item) {
            foreach (array('title', 'link', 'guid', 'description') as $tag) {
                $this->assertGreaterThan(0, $item->getElementsByTagName($tag)->length, "item lacks <$tag>");
            }
        }
    }

    public function testRss2CarriesOnlyOneAtomSelfLinkAndTheXslReference(): void
    {
        $xml = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml');
        $this->assertStringContainsString('<?xml-stylesheet type="text/xsl" href="css/feed.xsl"?>', $xml);
        $this->assertSame(1, substr_count($xml, 'rel="self"'));
    }

    public function testJsonOutputHasRssChannelAndItemShape(): void
    {
        $json = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml', array('format' => 'json'));
        $doc = json_decode($json, true);
        $this->assertIsArray($doc, 'JSON output must decode');
        $this->assertSame('2.0', $doc['rss']['@attributes']['version']);
        $this->assertArrayHasKey('channel', $doc['rss']);
        $this->assertArrayHasKey('title', $doc['rss']['channel']);
        $this->assertArrayHasKey('item', $doc['rss']['channel']);
    }

    public function testJsonOutputUsesIdentifierKeysWithoutColons(): void
    {
        $json = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/identifier-feed.xml', array('format' => 'json'));
        $this->assertStringContainsString('"dc_identifier"', $json);
        $this->assertStringNotContainsString('"dc:identifier"', $json);
    }

    public function testRssOutputOmitsOpenGraphAndTwitterTags(): void
    {
        $xml = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml');
        $this->assertDoesNotMatchRegularExpression('/<(og|twitter):/', $xml);
    }

    public function testJsonpIsDisabledByDefault(): void
    {
        $out = self::render(
            'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml',
            array('format' => 'json', 'callback' => 'ftrCb')
        );
        $this->assertStringStartsNotWith('ftrCb(', $out, 'JSONP must be disabled by default');
        $this->assertStringContainsString('JSONP', $out);
    }

    public function testJsonpWhenExplicitlyEnabledValidatesCallbackStrictly(): void
    {
        $feedUrl = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml';
        $env = array('ftr_allow_jsonp' => 'true');

        $out = self::render($feedUrl, array('format' => 'json', 'callback' => 'ns.ftrCb_1'), array(), $env);
        $this->assertStringStartsWith('ns.ftrCb_1(', $out);
        $this->assertStringEndsWith(');', rtrim($out));
        $inner = substr(trim($out), strlen('ns.ftrCb_1('), -2);
        $doc = json_decode($inner, true);
        $this->assertIsArray($doc, 'JSONP payload must be valid JSON');
        $this->assertSame('Item ü & one', $doc['rss']['channel']['item']['title']);

        // Old regex allowed arbitrary JS expressions inside quoted bracket notation: foo["x"+alert(1)+""]
        $bypass = 'foo["x"+alert(1)+""]';
        $bad = self::render($feedUrl, array('format' => 'json', 'callback' => $bypass), array(), $env);
        $this->assertStringNotContainsString('alert(1)', $bad);
        $this->assertStringContainsString('Invalid JSONP callback', $bad);

        $bad2 = self::render($feedUrl, array('format' => 'json', 'callback' => 'alert(1)//'), array(), $env);
        $this->assertStringContainsString('Invalid JSONP callback', $bad2);
    }

    /** The cache holds the JSON without its callback, so each request gets its own. */
    public function testCachedJsonpIsSentWithTheCallbackOfTheRequest(): void
    {
        $feedUrl = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml';
        foreach (array('cbOne', 'cbTwo') as $callback) {
            $out = self::render($feedUrl, array('format' => 'json', 'callback' => $callback), array(), array('ftr_allow_jsonp' => 'true'));
            $this->assertStringStartsWith("$callback(", $out);
        }
    }

    public function testDebugOutputIsOffUnlessTheConfigTurnsItOn(): void
    {
        $feedUrl = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml';
        $this->assertSame('Debugging is disabled.', self::render($feedUrl, array('debug' => '1')));
        // Older configs have 'admin', which needed the login of the removed admin area.
        $this->assertSame('Debugging is disabled.', self::render($feedUrl, array('debug' => '1'), array(), array('ftr_debug' => 'admin')));
        $out = self::render($feedUrl, array('debug' => '1'), array(), array('ftr_debug' => 'true'));
        $this->assertStringContainsString("* Supplied URL: $feedUrl", $out);
        $this->assertStringContainsString('* Done!', $out);
    }

    /** CVE-2026-111234: SimplePie <= 1.9.0 reads file:// links. It gets the text of the feed, and never fetches. */
    public function testFeedParserNeverFetches(): void
    {
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;
        $list = (string)tempnam(sys_get_temp_dir(), 'ftrinc');
        $prelude = 'register_shutdown_function(static fn() => file_put_contents(' . var_export($list, true) . ', implode("\n", get_included_files())));';
        foreach (array('/feed.xml' => '<title>Item ü &amp; one</title>', '/autodiscovery.html' => "Sorry, couldn't parse as feed", '/gone.html' => "Sorry, couldn't parse as feed") as $path => $expected) {
            $this->assertStringContainsString($expected, self::render($base . $path, array('accept' => 'feed'), array(), array(), 'makefulltextfeed.php', $prelude));
            $included = (string)file_get_contents($list);
            $this->assertStringContainsString('makefulltextfeed.php', $included);
            $this->assertStringNotContainsString('/simplepie/src/File.php', $included, $path);
            $this->assertStringNotContainsString('/simplepie/src/Locator.php', $included, $path);
        }
        unlink($list);
    }

    public function testHostileFeedExtractedTitlesAndJavascriptLinksAreSanitized(): void
    {
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;

        // Feed mode with use_extracted_title=1 exercises $extracted_title and javascript: links.
        $xml = self::render($base . '/hostile-feed.xml', array('use_extracted_title' => '1'));
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml), 'hostile feed output must be valid XML');
        $this->assertDoesNotMatchRegularExpression('/(?<!denied:)javascript:/i', $xml);
        $xp = new DOMXPath($dom);
        foreach ($xp->query('//link | //guid | //*[local-name()="identifier"] | //*[local-name()="link"]/@href') as $node) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(javascript|data|vbscript):/i', $node->nodeValue);
        }
        foreach ($xp->query('//title') as $t) {
            $this->assertStringNotContainsString('<img', $t->textContent);
            $this->assertStringNotContainsString('<script', $t->textContent);
            $this->assertStringNotContainsString('onerror', $t->textContent);
        }

        // Single-page dummy feed mode exercises lines 888-889 ($output->setTitle / $newitem->setTitle).
        $singleXml = self::render($base . '/hostile-article.html');
        $singleDom = new DOMDocument();
        $this->assertTrue($singleDom->loadXML($singleXml));
        $this->assertDoesNotMatchRegularExpression('/(?<!denied:)javascript:/i', $singleXml);
        $xp2 = new DOMXPath($singleDom);
        foreach ($xp2->query('//title') as $t) {
            $this->assertSame('Hostile Extracted Title', trim($t->textContent));
        }
    }

    public function testUntitledAndFailedExtractionFeedStillRendersValidRssAndJson(): void
    {
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;

        $xml = self::render($base . '/untitled-fail-feed.xml');
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml), 'untitled + failed extraction must still produce valid XML');
        $sp = new \SimplePie\SimplePie();
        $sp->set_raw_data($xml);
        $sp->enable_cache(false);
        $this->assertTrue($sp->init(), (string)$sp->error());

        $json = self::render($base . '/untitled-fail-feed.xml', array('format' => 'json'));
        $doc = json_decode($json, true);
        $this->assertIsArray($doc, 'untitled + failed extraction JSON must decode');

        $simple = self::render($base . '/gone.html', array(), array(), array(), 'extract.php');
        $simpleDoc = json_decode($simple, true);
        $this->assertIsArray($simpleDoc, 'extract.php on 404 target must still return valid JSON');
    }

    public function testMultipagePaginationLoopIsBounded(): void
    {
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;
        $ruleFile = self::$staged . '/site_config/custom/' . FTR_FIXTURE_HOST . '.txt';
        @mkdir(dirname($ruleFile), 0777, true);
        file_put_contents($ruleFile, "body: //article\nnext_page_link: //a[@rel='next']/@href\n");
        try {
            $xml = self::render($base . '/page-loop?p=1');
        } finally {
            @unlink($ruleFile);
        }
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml), 'bounded multipage output must be valid XML');
        $this->assertStringContainsString('PageMarker-1', $xml);
        $this->assertStringContainsString('PageMarker-2', $xml);
        $this->assertStringNotContainsString('PageMarker-25', $xml, 'multipage traversal must stop at the configured page cap');
    }

    public function testExcessiveFeedEntriesAreCappedByDefaultAndMaxEntries(): void
    {
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;

        $defaultXml = self::render($base . '/many-feed.xml');
        $dom1 = new DOMDocument();
        $this->assertTrue($dom1->loadXML($defaultXml));
        $defaultCount = $dom1->getElementsByTagName('item')->length;
        $this->assertGreaterThan(0, $defaultCount);
        $this->assertLessThanOrEqual(10, $defaultCount, 'default_entries should cap unparameterized feed fetches conservatively');

        $maxXml = self::render($base . '/many-feed.xml', array('max' => '999'));
        $dom2 = new DOMDocument();
        $this->assertTrue($dom2->loadXML($maxXml));
        $maxCount = $dom2->getElementsByTagName('item')->length;
        $this->assertGreaterThan($defaultCount, $maxCount);
        $this->assertLessThanOrEqual(25, $maxCount, 'max_entries should cap &max=999 below the 40-item fixture');

        // &max=0 must NOT trigger SimplePie::get_items(0, 0) unbounded slice.
        $zeroXml = self::render($base . '/many-feed.xml', array('max' => '0'));
        $dom3 = new DOMDocument();
        $this->assertTrue($dom3->loadXML($zeroXml));
        $this->assertSame(1, $dom3->getElementsByTagName('item')->length, '&max=0 must clamp to 1, not return all items');
    }

    public function testUntrustedForwardedAndHostHeadersAreNotTrustedByDefault(): void
    {
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;
        $xml = self::render(
            $base . '/feed.xml',
            array(),
            array(
                'HTTP_HOST' => "evil.example.org\"><script>alert(1)</script>",
                'SERVER_NAME' => 'localhost',
                'SERVER_PORT' => '8080',
                'HTTP_X_FORWARDED_PROTO' => 'https',
                'REMOTE_ADDR' => '203.0.113.9',
            )
        );
        $this->assertStringNotContainsString('evil.example.org', $xml, 'untrusted Host header must not poison self links');
        $this->assertStringNotContainsString('https://localhost', $xml, 'untrusted X-Forwarded-Proto must not flip scheme to https');
    }

    /** Request parameters that change the output. Add the parameter here when you add one (and to the cache id in makefulltextfeed.php). */
    public static function outputChangingParameters(): array
    {
        return [
            'content=text' => [['content' => 'text']],
            'content=text80' => [['content' => 'text80']],
            'images=0' => [['images' => '0']],
            'summary=1' => [['summary' => '1']],
            'xss=0' => [['xss' => '0']],
            'format=json' => [['format' => 'json']],
            'format=simplejson' => [['format' => 'simplejson']],
            'use_extracted_title=1' => [['use_extracted_title' => '1']],
            'parser=libxml' => [['parser' => 'libxml']],
            'lang=0' => [['lang' => '0']],
            'exc=1' => [['exc' => '1']],
            'max=1' => [['max' => '1']],
        ];
    }

    /**
     * Request parameters that makefulltextfeed.php reads and that the cache test below does not exercise.
     * A parameter listed in neither place fails testEveryRequestParameterIsClassified: decide whether it
     * changes the output, and if it does, add it to outputChangingParameters() and to the cache id.
     */
    private const OTHER_PARAMETERS = [
        'url' => 'in the cache id', 'key' => 'key_index is in the cache id', 'hash' => 'key_index', 'key_redirect' => 'key_index',
        'siteconfig' => 'user_submitted_config is in the cache id', 'accept' => 'in the cache id', 'html' => 'sets accept',
        'use_effective_url' => 'in the cache id', 'links' => 'in the cache id; no fixture has anchors, so the cache test cannot see it',
        'l' => 'alias of lang', 'inputhtml' => 'disables the cache', 'debug' => 'debug output',
        'proxy' => 'changes the fetch route only', 'callback' => 'JSONP wrapper, applied outside the cache',
    ];

    public function testEveryRequestParameterIsClassified(): void
    {
        preg_match_all('~\$_(?:REQUEST|GET|POST)\[\s*[\'"](\w+)[\'"]\s*\]~', (string)file_get_contents(FTR_APP_DIR . '/makefulltextfeed.php'), $m);
        $exercised = array_map(static fn($k) => explode('=', $k)[0], array_keys(self::outputChangingParameters()));
        $unclassified = array_diff(array_unique($m[1]), $exercised, array_keys(self::OTHER_PARAMETERS));
        $this->assertSame([], array_values($unclassified), 'New request parameter: add it to outputChangingParameters() if it changes the output (and to the cache id in makefulltextfeed.php), else to OTHER_PARAMETERS with the reason.');
    }

    /** A response cached for one set of parameters must never be served for another (stale or wrong output). */
    #[\PHPUnit\Framework\Attributes\DataProvider('outputChangingParameters')]
    public function testCachedResponseIsNeverServedForDifferentParameters(array $params): void
    {
        self::render(self::featuresUrl());                      // warms the cache with the default variant
        $afterWarmCache = self::render(self::featuresUrl(), $params);
        self::clearStagedCache();
        $fresh = self::render(self::featuresUrl(), $params);
        // The self and subscribe links echo the request URL, so parameters the config ignores (xss=0 with a fixed xss_filter) differ there only.
        $withoutSelfLinks = static fn(string $out): string => preg_replace('~<atom:link [^>]*rel="(self|related)"[^>]*></atom:link>\R?~', '', $out);
        $this->assertSame($withoutSelfLinks($fresh), $withoutSelfLinks($afterWarmCache), 'The cache id in makefulltextfeed.php must include every parameter that changes the output.');
    }

    public function testEndpointRssIsReadableBySimplePie(): void
    {
        $xml = self::render('http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml');
        $sp = new \SimplePie\SimplePie();
        $sp->set_raw_data($xml);
        $sp->enable_cache(false);
        $this->assertTrue($sp->init(), (string)$sp->error());
        $this->assertSame('Fix & Feed ü', html_entity_decode($sp->get_title(), ENT_QUOTES, 'UTF-8'));
        $items = $sp->get_items();
        $this->assertCount(1, $items);
        $this->assertSame('Item ü & one', html_entity_decode($items[0]->get_title(), ENT_QUOTES, 'UTF-8'));
        $this->assertSame('g1', $items[0]->get_id());
    }

    public function testFailedItemDoesNotInheritPreviousItemMetadata(): void
    {
        $feed = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/identifier-feed.xml';
        $json = json_decode(self::render($feed, array('format' => 'json')), true);
        $this->assertIsArray($json);
        $items = $json['rss']['channel']['item'];
        $this->assertCount(3, $items);
        $this->assertSame('text/html', $items[0]['dc_format'] ?? null);
        $this->assertSame('en', $items[0]['dc_language'] ?? null);
        // Item 1 is a 404 (/gone.html) and must not inherit item 0's dc_format or dc_language.
        $this->assertArrayNotHasKey('dc_format', $items[1]);
        $this->assertArrayNotHasKey('dc_language', $items[1]);
    }

    /** lang=1 takes the language the page declares; lang=3 guesses it from the article's text. */
    public function testLanguageIsGuessedFromTheTextOnlyWhenAsked(): void
    {
        $page = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/mislabelled-french.html';
        foreach (array('1' => 'en', '2' => 'en', '3' => 'fr') as $lang => $expected) {
            $json = json_decode(self::render($page, array('format' => 'json', 'lang' => (string)$lang)), true);
            $this->assertSame($expected, $json['rss']['channel']['item']['dc_language'] ?? null, "lang=$lang");
        }
    }

    public function testArrayQueryParametersDoNotCrashWithTypeError(): void
    {
        $out = trim(self::render('', array('url' => array('http://example.com'))));
        $this->assertSame('Invalid URL supplied', $out);

        $feed = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml';
        $xml = self::render($feed, array('links' => array('remove'), 'accept' => array('feed')));
        $this->assertStringContainsString('<rss', $xml);
    }

    public function testRemoveUrlCruftPreservesQueryDelimiterWhenFirstParamIsUtm(): void
    {
        $url = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/redirect-utm';
        $json = json_decode(self::render($url, array('format' => 'json')), true);
        $this->assertIsArray($json);
        $item = $json['rss']['channel']['item'];
        $this->assertStringEndsWith('/article.html?id=42', (string)($item['dc_identifier'] ?? ''));
    }

    public function testSinglePageLinkRespectsAllowedHosts(): void
    {
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;
        $ruleFile = self::$staged . '/site_config/custom/' . FTR_FIXTURE_HOST . '.txt';
        @mkdir(dirname($ruleFile), 0777, true);
        file_put_contents($ruleFile, "single_page_link: //a[@class='print']/@href\n");
        try {
            // single_page_link pointing to a disallowed host must be ignored, keeping original page content.
            $xml = self::render(
                $base . '/single-page-host.html?to=' . urlencode('http://disallowed.example/print'),
                array(),
                array(),
                array('ftr_allowed_hosts' => FTR_FIXTURE_HOST)
            );
        } finally {
            @unlink($ruleFile);
        }
        $this->assertStringContainsString('Original page body paragraph', $xml);
    }

    /**
     * A browser reads \\host\path as //host/path: another host. Links resolve as in a browser (WHATWG URL),
     * so the host checks see that host, not the page's.
     */
    public function testBackslashLinkResolvesToItsOwnHostAndIsChecked(): void
    {
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;
        $ruleFile = self::$staged . '/site_config/custom/' . FTR_FIXTURE_HOST . '.txt';
        @mkdir(dirname($ruleFile), 0777, true);
        file_put_contents($ruleFile, "single_page_link: //a[@class='print']/@href\n");
        try {
            $page = fn(string $to) => $base . '/single-page-host.html?to=' . urlencode($to);
            $allowed = self::render($page('\\\\' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '\\article.html'));
            // not in allowed_hosts, and a loopback address that SafeHttpUrl refuses
            $blocked = self::render($page('\\\\localhost:' . FTR_FIXTURE_PORT . '\\article.html'), array(), array(), array('ftr_allowed_hosts' => FTR_FIXTURE_HOST));
        } finally {
            @unlink($ruleFile);
        }
        $this->assertStringContainsString('First paragraph of a long enough article', $allowed, 'resolved to the fixture host and fetched');
        $this->assertStringNotContainsString('Original page body paragraph', $allowed);
        $this->assertStringContainsString('Original page body paragraph', $blocked);
        $this->assertStringNotContainsString('First paragraph of a long enough article', $blocked);
    }

    public function testRelativeUrlContainingHttpInQueryStringIsAbsolutized(): void
    {
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;
        $html = self::firstItemHtml(self::render($base . '/relative-http-query.html'));
        $this->assertStringContainsString('href="' . $base . '/go?next=http://other.example/x"', $html);
    }

    /** @return array<string, array{string, array<string, string>, string, string}> option value, parameters, expected link and title */
    public static function favourOptions(): array
    {
        $ask = ['use_effective_url' => '1', 'use_extracted_title' => '1'];
        return [
            'true, whatever the request asks' => ['true', $ask, '/article.html', 'Feed title'],
            'true' => ['true', [], '/article.html', 'Feed title'],
            'false, whatever the request asks' => ['false', ['use_extracted_title' => '0'] + $ask, '/redirect-ok', 'Fixture Article ü'],
            'user, asked' => ['user', $ask, '/article.html', 'Fixture Article ü'],
            'user, not asked' => ['user', [], '/redirect-ok', 'Feed title'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('favourOptions')]
    public function testFavourOptionsFollowTheConfig(string $value, array $params, string $link, string $title): void
    {
        $base = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;
        $env = array('ftr_favour_effective_url' => $value, 'ftr_favour_feed_titles' => $value);
        $item = simplexml_load_string(self::render($base . '/redirect-feed.xml', $params, array(), $env))->channel->item;
        $this->assertSame($base . $link, (string)$item->link);
        $this->assertSame($title, (string)$item->title);
    }

    public function testExtractPhpWorksWithTheXssFilterOff(): void
    {
        $url = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/article.html';
        $off = array('ftr_xss_filter' => 'false');
        $this->assertStringContainsString('onclick', self::render($url, array(), array(), $off, 'extract.php'));
        // a client that asks for the filter must not get unfiltered HTML
        $this->assertSame('XSS filtering is disabled in config', self::render($url, array('xss' => '1'), array(), $off, 'extract.php'));
        // xss_filter=user: both endpoints, without the parameter, with a value and with a value that is not a string
        $user = array('ftr_xss_filter' => 'user');
        foreach (array('1', '', array('0')) as $xss) {
            $this->assertStringNotContainsString('onclick', self::render($url, array('xss' => $xss), array(), $user, 'extract.php'));
            $this->assertStringNotContainsString('onclick', self::render($url, array('xss' => $xss), array(), $user));
        }
        $this->assertStringContainsString('onclick', self::render($url, array(), array(), $user));
    }

    /** config.php documents 'direct'=>array(); the string 'direct' works too. */
    public function testDirectConnectionInTheListOfProxies(): void
    {
        $url = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/article.html';
        $config = self::$staged . '/custom_config.php';
        $shipped = (string)file_get_contents($config);
        try {
            foreach (array('array()', "'direct'") as $i => $direct) {
                file_put_contents($config, $shipped . "\n\$options->proxy_servers = array('direct' => $direct); \$options->proxy = 'direct';\n");
                $this->assertStringContainsString('First paragraph', self::render("$url?proxy=$i"), $direct);
            }
        } finally {
            file_put_contents($config, $shipped);
        }
    }

    public function testExtractPhpHonorsExplicitXssZeroWhenConfiguredAsUser(): void
    {
        $url = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/article.html';
        // With xss_filter=user, extract.php still filters by default, but honors explicit xss=0.
        $filtered = self::render($url, array(), array(), array('ftr_xss_filter' => 'user'), 'extract.php');
        $this->assertStringNotContainsString('onclick', $filtered);

        $unfiltered = self::render($url, array('xss' => '0'), array(), array('ftr_xss_filter' => 'user'), 'extract.php');
        $this->assertStringContainsString('onclick', $unfiltered);
    }

    /** Their headers are in FailedFetchTest::testClientsMayKeepAResultForAsLongAsTheCacheDoes(). */
    public function testCacheHitReturnsTheSameBody(): void
    {
        $feed = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/feed.xml';
        $miss = self::render($feed);
        $hit = self::render($feed);
        $this->assertSame($miss, $hit);
    }

    public function testHtmlSanitizerStripsStylesLinksFormsMetaTemplatesFileSchemesAndBadSrcset(): void
    {
        $feed = 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/fallback-nasty-feed.xml';
        $html = self::firstItemHtml(self::render($feed));
        $this->assertStringContainsString('Safe fallback text', $html);
        $this->assertStringContainsString('href="mailto:hi@example.com"', $html);
        $this->assertStringContainsString('srcset="https://ok.example/a-2x.jpg 2x"', $html);

        $this->assertStringNotContainsString('<style', $html);
        $this->assertStringNotContainsString('display:none', $html);
        $this->assertStringNotContainsString('<link', $html);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('<input', $html);
        $this->assertStringNotContainsString('<meta', $html);
        $this->assertStringNotContainsString('<template', $html);
        $this->assertStringNotContainsString('evil.example/t.png', $html);
        $this->assertStringNotContainsString('href="file://', $html);
        $this->assertStringNotContainsString('src="file://', $html);
        $this->assertStringNotContainsString('javascript:', $html);
    }
}
