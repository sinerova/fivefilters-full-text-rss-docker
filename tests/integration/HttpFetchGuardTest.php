<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the real HttpClient against a local fixture server.
 *
 * Requires the fixture server (see tests/README.md). The test allow-list
 * permits only 127.0.0.1:FTR_FIXTURE_PORT; everything else is blocked by policy.
 */
#[Group('integration')]
final class HttpFetchGuardTest extends TestCase
{
    private static function base(): string
    {
        return 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT;
    }

    protected function setUp(): void
    {
        SafeHttpUrl::$testAllowedHosts = array(FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT);
        if (!self::fixtureReachable()) {
            $this->markTestSkipped('Fixture server not running on ' . self::base() . ' (see tests/README.md).');
        }
    }

    protected function tearDown(): void
    {
        SafeHttpUrl::$testAllowedHosts = null;
        if (property_exists(SafeHttpUrl::class, 'testHostIpMap')) {
            SafeHttpUrl::$testHostIpMap = null;
        }
    }

    private static function fixtureReachable(): bool
    {
        $fp = @fsockopen(FTR_FIXTURE_HOST, FTR_FIXTURE_PORT, $errno, $errstr, 1);
        if ($fp) {
            fclose($fp);
            return true;
        }
        return false;
    }

    /**
     * @param array<string, int> $options
     * @param array<string, string> $rules site rules by host
     */
    private static function agent(int $timeout = 5, array $options = [], array $rules = [], float $deadline = INF, ?array $proxy = null): HttpClient
    {
        $all = new Options();
        foreach (['http_timeout' => $timeout] + $options as $name => $value) {
            $all->$name = $value;
        }
        $folder = sys_get_temp_dir() . '/ftr-rules-' . bin2hex(random_bytes(4));
        mkdir($folder);
        foreach ($rules as $host => $text) {
            file_put_contents("$folder/$host.txt", $text);
        }
        return new HttpClient($all, new SiteConfigs($folder, ''), $proxy, $deadline);
    }

    public function testFetchesArticleFromAllowedFixture(): void
    {
        $r = self::agent()->get(self::base() . '/article.html');
        $this->assertNotNull($r);
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('Fixture Article', $r->body);
    }

    public function testOversizedResponseIsAbortedNotBuffered(): void
    {
        // 20 MiB body against a 10 MiB cap must fail, not return a truncated or empty "success".
        $r = self::agent()->get(self::base() . '/big.bin');
        $this->assertNull($r, 'oversized body must be treated as a failed fetch');
    }

    public function testRedirectToNonAllowedInternalTargetIsNotFollowed(): void
    {
        $agent = self::agent();
        $agent->fetchAll(array(self::base() . '/redirect-internal'));
        $this->assertNotContains(
            'http://127.0.0.1:9/secret',
            array_map(static fn(?Response $r) => $r?->url, self::requestsOf($agent)),
            'redirect to internal target must not be requested'
        );
    }

    public function testRedirectToFileSchemeIsRejected(): void
    {
        // file:// must never be fetched, even as a redirect target.
        $agent = self::agent();
        $agent->fetchAll(array(self::base() . '/redirect-file'));
        $requests = self::requestsOf($agent);
        foreach ($requests as $req) {
            $this->assertStringStartsNotWith('file:', (string)$req?->url);
        }
        $this->assertFalse(self::agent()->mayFetch('file:///etc/passwd'));
    }

    public function testFollowsSafeRedirect(): void
    {
        $r = self::agent()->get(self::base() . '/redirect-ok');
        $this->assertNotNull($r);
        $this->assertStringContainsString('Fixture Article', $r->body);
    }

    public function testRedirectIsResolvedAsABrowserResolvesIt(): void
    {
        // \\host\path is //host/path to a browser: another host, which the SSRF guard then checks.
        $r = self::agent()->get(self::base() . '/redirect-backslash');
        $this->assertNotNull($r);
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('Fixture Article', $r->body);

        $agent = self::agent();
        $r = $agent->get(self::base() . '/redirect-backslash-host');
        $this->assertNotNull($r);
        $this->assertSame(302, $r->status, 'a redirect to a host that is not allowed is not followed');
        foreach (self::requestsOf($agent) as $req) {
            $this->assertStringNotContainsString('evil.example', (string)$req?->url);
        }
    }

    public function testRequestIsSentOnlyOnAConnectionToAPinnedAddress(): void
    {
        $fetch = static function (array $ips): array {
            $ch = curl_init(self::base() . '/article.html');
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_PREREQFUNCTION => HttpClient::pinnedAddressCheck($ips),
            ));
            return array(curl_exec($ch), curl_errno($ch));
        };
        [$body, $errno] = $fetch(array('2001:db8::1', '127.0.0.1'));
        $this->assertSame(0, $errno);
        $this->assertStringContainsString('Fixture Article', (string)$body);

        // The fixture server is at 127.0.0.1, which is not one of these: the transfer stops before the request.
        [$body, $errno] = $fetch(array('192.0.2.1', '::ffff:127.0.0.2'));
        $this->assertSame(CURLE_ABORTED_BY_CALLBACK, $errno);
        $this->assertFalse($body);

        // Addresses compare in any notation.
        $check = HttpClient::pinnedAddressCheck(array('2001:0DB8:0:0:0:0:0:1'));
        $handle = curl_init();
        $this->assertSame(CURL_PREREQFUNC_OK, $check($handle, '2001:db8::1'));
        $this->assertSame(CURL_PREREQFUNC_ABORT, $check($handle, '2001:db8::2'));
        $this->assertSame(CURL_PREREQFUNC_ABORT, $check($handle, ''));
    }

    public function testTimeoutFailsFastInsteadOfHanging(): void
    {
        $start = microtime(true);
        $r = self::agent(1)->get(self::base() . '/slow');
        $elapsed = microtime(true) - $start;
        $this->assertNull($r, 'slow response must time out');
        $this->assertLessThan(4.0, $elapsed, 'timeout must cut the 5s response short');
    }

    public function testNonAllowedHostIsNeverRequested(): void
    {
        // Real public-looking name is not on the test allow-list and must be refused before any connection.
        $this->assertFalse(self::agent()->mayFetch('http://169.254.169.254/latest/meta-data/'));
        $this->assertFalse(self::agent()->mayFetch('http://localhost:' . FTR_FIXTURE_PORT . '/article.html'));
    }

    public function testInvalidFeedContentIsReturnedVerbatimForCallerToHandle(): void
    {
        // The fetcher is not responsible for parsing; it must deliver the body unchanged.
        $r = self::agent()->get(self::base() . '/broken-feed.xml');
        $this->assertNotNull($r);
        $this->assertStringContainsString('<rss><channel><title>Unclosed', $r->body);
    }

    public function testValidGzipResponseDecompressesCleanly(): void
    {
        $r = self::agent()->get(self::base() . '/gzip-ok.html');
        $this->assertNotNull($r);
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('Fixture Article', $r->body);
    }

    public function testGzipBombExceedingDecompressedLimitFailsClosed(): void
    {
        // ~15 KiB over the wire expands to 15 MiB (> 10 MiB cap): must fail closed without OOM.
        $r = self::agent()->get(self::base() . '/gzip-bomb.html');
        $this->assertNull($r, 'decompression bomb exceeding cap must fail closed');
    }

    public function testCorruptGzipResponseFailsClosedInsteadOfReturningBinaryGarbage(): void
    {
        $r = self::agent()->get(self::base() . '/gzip-corrupt.html');
        $this->assertNull($r, 'corrupt gzip body must not be returned as valid HTML');
    }

    public function testMetaRefreshToBlockedTargetsIsNeverQueued(): void
    {
        $agent = self::agent();
        $agent->fetchAll(array(
            self::base() . '/meta-refresh-internal.html',
            self::base() . '/meta-refresh-file.html',
        ));
        $requests = self::requestsOf($agent);
        foreach ($requests as $url => $req) {
            $eff = (string)$req?->url;
            $this->assertStringNotContainsString(':9/pwn', $eff);
            $this->assertStringStartsNotWith('file:', $eff);
        }
    }

    public function testDualStackFallsBackToSecondPinnedAddressWhenFirstIsUnreachable(): void
    {
        $this->assertTrue(property_exists(SafeHttpUrl::class, 'testHostIpMap'), 'SafeHttpUrl::$testHostIpMap seam required');
        SafeHttpUrl::$testHostIpMap = array(
            'dualstack.test:' . FTR_FIXTURE_PORT => array('2606:4700:4700::1111', '127.0.0.1'),
        );
        $r = self::agent(3)->get('http://dualstack.test:' . FTR_FIXTURE_PORT . '/article.html');
        $this->assertNotNull($r, 'dual-stack host must fall back to reachable pinned IPv4');
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('Fixture Article', $r->body);
    }

    public function testRedirectLoopStopsAtConfiguredMaxRedirects(): void
    {
        $agent = self::agent(3, ['max_redirects' => 3]);
        $r = $agent->get(self::base() . '/redirect-loop');
        $this->assertNotNull($r);
        $this->assertSame(302, $r->status);
        $this->assertStringContainsString('h=3', $r->url);
        $this->assertStringNotContainsString('h=5', $r->url);
    }

    public function testProxyConfigurationNeverBypassesSsrfChecks(): void
    {
        SafeHttpUrl::$testAllowedHosts = null;
        $proxied = self::agent(2, proxy: ['host' => '127.0.0.1:1']);
        $this->assertFalse($proxied->mayFetch('http://127.0.0.1/admin'));
        $this->assertFalse($proxied->mayFetch('http://169.254.169.254/latest/meta-data/'));
        $this->assertFalse($proxied->mayFetch('file:///etc/passwd'));
    }

    public function testUppercaseSchemeIsAccepted(): void
    {
        $this->assertTrue(self::agent()->mayFetch('HTTP://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/article.html'));
    }

    public function testRequestsAdvertiseGzip(): void
    {
        $r = self::agent()->get(self::base() . '/echo-accept-encoding.html');
        $this->assertNotNull($r);
        $this->assertStringContainsString('AE=gzip', $r->body);
        $r = self::agent(rules: [FTR_FIXTURE_HOST => "http_header(Accept-Encoding): identity\n"])->get(self::base() . '/echo-accept-encoding.html');
        $this->assertStringContainsString('AE=identity', (string)$r?->body, "the site's rules come first");
    }

    public function testMetaRefreshInGzippedBodyIsFollowed(): void
    {
        $r = self::agent()->get(self::base() . '/gzip-meta-refresh.html');
        $this->assertNotNull($r);
        $this->assertStringContainsString('Fixture Article', $r->body);
    }

    /** Of a file that is only linked to, the headers are enough: the transfer ends before the body. */
    public function testBodyOfAFileThatIsOnlyLinkedToIsNotDownloaded(): void
    {
        $agent = self::agent();
        foreach (array('/gzip-empty.pdf', '/big.pdf') as $path) {
            $r = $agent->get(self::base() . $path);
            $this->assertNotNull($r, $path);
            $this->assertSame(200, $r->status);
            $this->assertSame('application/pdf', $r->mime());
            $this->assertSame('', $r->body);
        }
    }

    public function testWindowOfOneFetchesEveryUrl(): void
    {
        $agent = self::agent(5, ['max_parallel_requests' => 1]);
        $urls = array(self::base() . '/article.html', self::base() . '/nasty.html');
        $agent->fetchAll($urls);
        // Read the fetched responses directly: get() would fetch a missing URL again on its own.
        $requests = self::requestsOf($agent);
        foreach ($urls as $url) {
            $this->assertSame(200, $requests[$url]?->status, $url);
        }
    }

    /** A handle keeps its response until it is freed, so handles kept for a batch would double the memory it takes. */
    public function testResponsesAreKeptInMemoryOnce(): void
    {
        $agent = self::agent(5, ['max_parallel_requests' => 1]);
        $urls = array_map(static fn(int $i) => self::base() . "/two-mebibytes.html?$i", range(1, 8));
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $agent->fetchAll($urls);
        $this->assertSame(array_fill(0, 8, 2097152), array_map(static fn(Response $r) => strlen($r->body), array_values(self::requestsOf($agent))));
        $this->assertLessThan(24 * 1048576, memory_get_peak_usage() - $before, '16 MiB of responses, and a copy of the one being read');
    }

    /** A proxy's answer to CONNECT and 1xx responses come before the response we want. */
    public function testOnlyTheHeadersOfTheFinalResponseAreKept(): void
    {
        $transfer = new Transfer(array('image'), 100);
        $handle = curl_init();
        foreach (array("HTTP/1.1 200 Connection established\r\n", "Content-Type: image/png\r\n") as $line) {
            $this->assertSame(strlen($line), $transfer->header($handle, $line));
        }
        $expected = "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\n\r\n";
        foreach (explode("\n", $expected, -1) as $line) {
            $this->assertSame(strlen("$line\n"), $transfer->header($handle, "$line\n"));
        }
        $this->assertSame($expected, $transfer->headers);
        $this->assertFalse($transfer->headersOnly);
    }

    public function testWallClockDeadlineAbortsImmediateAndInFlightFetches(): void
    {
        // Already-expired deadline must short-circuit without dispatching any network transfer.
        $expired = self::agent(5, deadline: microtime(true) - 1.0);
        $start = microtime(true);
        $this->assertNull($expired->get(self::base() . '/slow'));
        $this->assertLessThan(1.0, microtime(true) - $start, 'expired deadline must return immediately');

        // Tight deadline must cut a 5s transfer short even when per-request timeout is 15s.
        $tight = self::agent(15, deadline: microtime(true) + 1.0);
        $start = microtime(true);
        $this->assertNull($tight->get(self::base() . '/slow'));
        $this->assertLessThan(3.5, microtime(true) - $start, 'in-flight deadline must abort before per-request timeout');
    }

    public function testLowSpeedGuardAbortsSlowDripResponse(): void
    {
        $agent = self::agent(15, ['http_low_speed_limit' => 1024, 'http_low_speed_time' => 1]);
        $start = microtime(true);
        $r = $agent->get(self::base() . '/drip');
        $elapsed = microtime(true) - $start;
        $this->assertNull($r, 'slow-drip response below low-speed threshold must be aborted');
        $this->assertLessThan(4.5, $elapsed, 'low-speed guard must abort well before the 15s timeout');
    }

    public function testOutboundHeaderValuesStripCrLfAndNul(): void
    {
        $agent = self::agent();
        $agent->userAgent = "TestAgent/1.0\r\nX-Injected: pwned\0tail";
        $r = $agent->get(self::base() . '/echo-headers.html', referer: "http://ref.example/\r\nX-Injected: fromref");
        $this->assertNotNull($r);
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('XINJ=</p>', $r->body, 'CR/LF must not inject extra HTTP headers');
        $this->assertStringContainsString('UA=TestAgent/1.0X-Injected: pwnedtail', $r->body);
    }

    /** The cookies that $to gets when sub.example.com sets $cookies and redirects to it. */
    private static function cookiesAfterRedirect(array $cookies, string $to, ?HttpClient $agent = null): string
    {
        $port = ':' . FTR_FIXTURE_PORT;
        SafeHttpUrl::$testHostIpMap = array_fill_keys(
            array('sub.example.com' . $port, 'a.example.com' . $port, 'other.com' . $port),
            array('127.0.0.1')
        );
        $url = "http://sub.example.com$port/set-cookies?" . http_build_query(array('c' => $cookies, 'to' => "http://$to$port/show-cookies"));
        $r = ($agent ?? self::agent())->get($url);
        self::assertNotNull($r);
        self::assertSame(200, $r->status);
        self::assertSame(1, preg_match('/\[(.*)\]/', $r->body, $m));
        return $m[1];
    }

    public function testCookiesFollowARedirectToTheSameSiteOnly(): void
    {
        $cookies = array('host=1', 'domain=2; Domain=.example.com', 'path=3; Path=/elsewhere', 'tls=4; Secure', 'old=5; Max-Age=0');
        $this->assertSame('host=1; domain=2', self::cookiesAfterRedirect($cookies, 'sub.example.com'));
        $this->assertSame('domain=2', self::cookiesAfterRedirect($cookies, 'a.example.com'));
        $this->assertSame('', self::cookiesAfterRedirect($cookies, 'other.com'));
    }

    public function testCookiesSurviveTwoRedirectsAndADeletedOneDoesNotComeBack(): void
    {
        $port = ':' . FTR_FIXTURE_PORT;
        SafeHttpUrl::$testHostIpMap = array('sub.example.com' . $port => array('127.0.0.1'));
        $base = "http://sub.example.com$port";
        $second = "$base/set-cookies?" . http_build_query(array('c' => array('b=2', 'gone=; Max-Age=0'), 'to' => "$base/show-cookies"));
        $r = self::agent()->get("$base/set-cookies?" . http_build_query(array('c' => array('a=1; HttpOnly', 'gone=1'), 'to' => $second)));
        $this->assertSame(1, preg_match('/\[(.*)\]/', $r->body, $m));
        $this->assertEqualsCanonicalizing(array('a=1', 'b=2'), explode('; ', $m[1]));
    }

    public function testCookiesForATopLevelDomainAreRejected(): void
    {
        $cookies = array('bad1=1; Domain=.com', 'bad2=2; Domain=.com.', 'bad3=3; Domain=com', 'bad4=4; Domain=local');
        $this->assertSame('', self::cookiesAfterRedirect($cookies, 'other.com'));
        $this->assertSame('', self::cookiesAfterRedirect($cookies, 'sub.example.com'));
    }

    public function testCookiesOfOneFetchAreNotSentWithTheNext(): void
    {
        $agent = self::agent();
        $this->assertSame('a=1', self::cookiesAfterRedirect(array('a=1'), 'sub.example.com', $agent));
        $r = $agent->get('http://sub.example.com:' . FTR_FIXTURE_PORT . '/show-cookies?next');
        $this->assertStringContainsString('[]', $r->body);
    }

    public function testSiteConfigCookiesReplaceThoseOfTheSite(): void
    {
        $agent = self::agent(rules: ['sub.example.com' => 'http_header(Cookie): own=1']);
        $this->assertSame('own=1', self::cookiesAfterRedirect(array('site=2'), 'sub.example.com', $agent));
    }

    public function testCookiesSurviveARequestWithCookiesOfTheSiteConfig(): void
    {
        $port = ':' . FTR_FIXTURE_PORT;
        SafeHttpUrl::$testHostIpMap = array_fill_keys(array('sub.example.com' . $port, 'a.example.com' . $port), array('127.0.0.1'));
        $agent = self::agent(rules: ['a.example.com' => 'http_header(Cookie): own=1']);
        $second = "http://a.example.com$port/set-cookies?" . http_build_query(array('c' => array('changed=2; Domain=.example.com', 'new=2; Domain=.example.com'), 'to' => "http://sub.example.com$port/show-cookies"));
        $r = $agent->get("http://sub.example.com$port/set-cookies?" . http_build_query(array('c' => array('kept=1', 'changed=1; Domain=.example.com'), 'to' => $second)));
        $this->assertSame(1, preg_match('/\[(.*)\]/', $r->body, $m));
        $this->assertEqualsCanonicalizing(array('kept=1', 'changed=2', 'new=2'), explode('; ', $m[1]));
    }

    /** @return array<string, ?Response> what was fetched, by the address asked for */
    private static function requestsOf(HttpClient $agent): array
    {
        return (array)new ReflectionProperty(HttpClient::class, 'responses')->getValue($agent);
    }

    /** The size limit is also one for what comes over the network. */
    public function testGzipThatIsLargerThanItsContentIsAborted(): void
    {
        $this->assertNotNull(self::agent()->get(self::base() . '/slow-gzip.html'));
        $this->assertNull(self::agent(options: ['max_response_bytes' => 16384])->get(self::base() . '/slow-gzip.html'));
    }

    /** @return array<int, mixed> */
    private static function curlOptions(?array $proxy): array
    {
        $target = ['url' => 'https://example.org/', 'host' => 'example.org', 'port' => 443, 'ip' => '93.184.216.34', 'ips' => ['93.184.216.34']];
        return new ReflectionMethod(HttpClient::class, 'request')->invoke(self::agent(proxy: $proxy), 'https://example.org/', $target, '')[1];
    }

    public function testCertificatesAndAddressesAreChecked(): void
    {
        foreach ([null, [], ['host' => '']] as $direct) {
            $options = self::curlOptions($direct);
            $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
            $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
            $this->assertSame(CURL_PREREQFUNC_ABORT, $options[CURLOPT_PREREQFUNCTION](curl_init(), '10.0.0.1'));
            $this->assertArrayNotHasKey(CURLOPT_PROXY, $options);
        }
        $options = self::curlOptions(['host' => '127.0.0.1:8888']);
        $this->assertSame(['127.0.0.1:8888', true, 2], [$options[CURLOPT_PROXY], $options[CURLOPT_SSL_VERIFYPEER], $options[CURLOPT_SSL_VERIFYHOST]]);
        $this->assertArrayNotHasKey(CURLOPT_PREREQFUNCTION, $options, 'the proxy has another address');
    }
}
