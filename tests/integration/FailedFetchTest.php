<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Sites that refuse the user agent feeds are requested with, and pages that cannot be fetched for a moment. */
#[Group('integration')]
final class FailedFetchTest extends TestCase
{
    use EndpointHarness;

    public function testPageThatRefusesOtherUserAgentsIsRequestedAsABrowser(): void
    {
        $items = self::descriptions(self::render(self::fixtureUrl('/browser-only.html')));
        $this->assertStringContainsString('Browsers may read this article', (string)reset($items));
    }

    /** @return array<string, array{array<string, string>}> */
    public static function feedParameters(): array
    {
        return ['accept=auto' => [[]], 'accept=feed' => [['accept' => 'feed']]];
    }

    #[DataProvider('feedParameters')]
    public function testFeedThatRefusesOtherUserAgentsIsRequestedAsABrowser(array $params): void
    {
        $items = self::descriptions(self::render(self::fixtureUrl('/browser-only-feed.xml'), $params));
        $this->assertSame(['browser-only-item'], array_keys($items));
        $this->assertStringContainsString('Browsers may read this article', $items['browser-only-item']);
    }

    /** @return int seconds until the only entry in the cache expires */
    private static function cachedFor(): int
    {
        $entries = glob(self::$staged . '/cache/rss/ftr-*/ftr-*');
        self::assertCount(1, $entries);
        return (int)explode(' ', file_get_contents($entries[0]))[1] - time();
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function flakyRequests(): array
    {
        return [
            'page, accept=auto' => ['/flaky.html?', []],
            'page, accept=html' => ['/flaky.html?', ['accept' => 'html']],
            'every item of a feed' => ['/flaky-feed.xml?', []],
        ];
    }

    #[DataProvider('flakyRequests')]
    public function testResultWithoutAnyPageIsKeptForMinutes(string $path, array $params): void
    {
        $url = self::fixtureUrl($path . 'id=' . bin2hex(random_bytes(6)));
        // accept=auto requests a page that fails twice: as PHP, then as a browser
        $failed = self::render($url . '&failures=2', $params);
        $this->assertStringContainsString('unable to retrieve full-text content', $failed);
        $this->assertEqualsWithDelta(300, self::cachedFor(), 30);
        $this->assertSame($failed, self::render($url . '&failures=2', $params), 'the site is not requested again at once');
    }

    public function testResultWithSomePagesIsKeptForCacheTime(): void
    {
        self::render(self::fixtureUrl('/flaky-feed.xml?ok=1&failures=9&id=' . bin2hex(random_bytes(6))));
        $this->assertEqualsWithDelta(7200, self::cachedFor(), 30);
    }

    public function testExpiredFailureIsRequestedAgain(): void
    {
        $url = self::fixtureUrl('/flaky.html?failures=2&id=' . bin2hex(random_bytes(6)));
        self::render($url);
        foreach (glob(self::$staged . '/cache/rss/ftr-*/ftr-*') as $file) {
            file_put_contents($file, preg_replace('/^ftr1 \d+/', 'ftr1 ' . (time() - 1), file_get_contents($file)));
        }
        $items = self::descriptions(self::render($url));
        $this->assertStringContainsString('The site is up again', (string)reset($items));
        $this->assertEqualsWithDelta(7200, self::cachedFor(), 30);
    }

    /** The CLI has no response headers, so this runs the application in PHP's built-in web server. */
    public function testClientsMayKeepAResultForAsLongAsTheCacheDoes(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $prelude = self::$staged . '/prelude.php';
        file_put_contents($prelude, '<?php require_once ' . var_export(self::$staged . '/libraries/SafeHttpUrl.php', true)
            . '; SafeHttpUrl::$testAllowedHosts = ' . var_export([FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT], true) . ';');
        $log = ['file', '/dev/null', 'w'];
        $server = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$prelude", '-S', $address, '-t', self::$staged], [1 => $log, 2 => $log], $pipes);
        try {
            for ($i = 0; $i < 100 && !@fsockopen('tcp://' . $address); $i++) {
                usleep(20000);
            }
            foreach (['/article.html' => 7200, '/flaky.html?failures=9&id=' . bin2hex(random_bytes(6)) => 300] as $path => $seconds) {
                foreach (['miss', 'hit'] as $case) {
                    $ch = curl_init("http://$address/makefulltextfeed.php?url=" . urlencode(self::fixtureUrl($path)));
                    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10]);
                    $response = (string)curl_exec($ch);
                    $this->assertSame(1, preg_match('/^Cache-Control: public, max-age=(\d+)\r$/m', $response, $m), "$path $case: $response");
                    $this->assertEqualsWithDelta($seconds, (int)$m[1], 30, "$path $case");
                    $this->assertSame(1, preg_match('/^Expires: (.+)\r$/m', $response, $m), "$path $case");
                    $this->assertEqualsWithDelta(time() + $seconds, strtotime($m[1]), 30, "$path $case");
                }
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }
}
