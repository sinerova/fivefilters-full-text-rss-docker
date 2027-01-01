<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the real HumbleHttpAgent fetch path against a local fixture server.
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

    private static function agent(int $timeout = 5): HumbleHttpAgent
    {
        $agent = new HumbleHttpAgent(array('timeout' => $timeout));
        return $agent;
    }

    public function testFetchesArticleFromAllowedFixture(): void
    {
        $r = self::agent()->get(self::base() . '/article.html');
        $this->assertIsArray($r);
        $this->assertSame(200, $r['status_code']);
        $this->assertStringContainsString('Fixture Article', $r['body']);
    }

    public function testOversizedResponseIsAbortedNotBuffered(): void
    {
        // 20 MiB body against a 10 MiB cap must fail, not return a truncated or empty "success".
        $r = self::agent()->get(self::base() . '/big.bin');
        $this->assertFalse($r, 'oversized body must be treated as a failed fetch');
    }

    public function testRedirectToNonAllowedInternalTargetIsNotFollowed(): void
    {
        $agent = self::agent();
        $agent->fetchAll(array(self::base() . '/redirect-internal'));
        $this->assertNotContains(
            'http://127.0.0.1:9/secret',
            array_column(array_filter(array_values((array)self::requestsOf($agent))), 'effective_url'),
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
            $this->assertStringStartsNotWith('file:', (string)($req['effective_url'] ?? ''));
        }
        $this->assertSame(false, self::agent()->validateUrl('file:///etc/passwd'));
    }

    public function testFollowsSafeRedirect(): void
    {
        $r = self::agent()->get(self::base() . '/redirect-ok');
        $this->assertIsArray($r);
        $this->assertStringContainsString('Fixture Article', (string)$r['body']);
    }

    public function testRedirectIsResolvedAsABrowserResolvesIt(): void
    {
        // \\host\path is //host/path to a browser: another host, which the SSRF guard then checks.
        $r = self::agent()->get(self::base() . '/redirect-backslash');
        $this->assertIsArray($r);
        $this->assertSame(200, $r['status_code']);
        $this->assertStringContainsString('Fixture Article', (string)$r['body']);

        $agent = self::agent();
        $r = $agent->get(self::base() . '/redirect-backslash-host');
        $this->assertIsArray($r);
        $this->assertSame(302, $r['status_code'], 'a redirect to a host that is not allowed is not followed');
        foreach (self::requestsOf($agent) as $req) {
            $this->assertStringNotContainsString('evil.example', (string)($req['effective_url'] ?? ''));
        }
    }

    public function testRequestIsSentOnlyOnAConnectionToAPinnedAddress(): void
    {
        $fetch = static function (array $ips): array {
            $ch = curl_init(self::base() . '/article.html');
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_PREREQFUNCTION => HumbleHttpAgent::pinnedAddressCheck($ips),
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
        $check = HumbleHttpAgent::pinnedAddressCheck(array('2001:0DB8:0:0:0:0:0:1'));
        $this->assertSame(CURL_PREREQFUNC_OK, $check(null, '2001:db8::1'));
        $this->assertSame(CURL_PREREQFUNC_ABORT, $check(null, '2001:db8::2'));
        $this->assertSame(CURL_PREREQFUNC_ABORT, $check(null, ''));
    }

    public function testTimeoutFailsFastInsteadOfHanging(): void
    {
        $start = microtime(true);
        $r = self::agent(1)->get(self::base() . '/slow');
        $elapsed = microtime(true) - $start;
        $this->assertTrue($r === false || ($r['status_code'] === 0 && $r['body'] === ''), 'slow response must time out');
        $this->assertLessThan(4.0, $elapsed, 'timeout must cut the 5s response short');
    }

    public function testNonAllowedHostIsNeverRequested(): void
    {
        // Real public-looking name is not on the test allow-list and must be refused before any connection.
        $this->assertFalse(self::agent()->validateUrl('http://169.254.169.254/latest/meta-data/'));
        $this->assertFalse(self::agent()->validateUrl('http://localhost:' . FTR_FIXTURE_PORT . '/article.html'));
    }

    public function testInvalidFeedContentIsReturnedVerbatimForCallerToHandle(): void
    {
        // The fetcher is not responsible for parsing; it must deliver the body unchanged.
        $r = self::agent()->get(self::base() . '/broken-feed.xml');
        $this->assertIsArray($r);
        $this->assertStringContainsString('<rss><channel><title>Unclosed', $r['body']);
    }

    public function testValidGzipResponseDecompressesCleanly(): void
    {
        $r = self::agent()->get(self::base() . '/gzip-ok.html');
        $this->assertIsArray($r);
        $this->assertSame(200, $r['status_code']);
        $this->assertStringContainsString('Fixture Article', $r['body']);
    }

    public function testGzipBombExceedingDecompressedLimitFailsClosed(): void
    {
        // ~15 KiB over the wire expands to 15 MiB (> 10 MiB cap): must fail closed without OOM.
        $r = self::agent()->get(self::base() . '/gzip-bomb.html');
        $this->assertFalse($r, 'decompression bomb exceeding cap must fail closed');
    }

    public function testCorruptGzipResponseFailsClosedInsteadOfReturningBinaryGarbage(): void
    {
        $r = self::agent()->get(self::base() . '/gzip-corrupt.html');
        $this->assertFalse($r, 'corrupt gzip body must not be returned as valid HTML');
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
            $eff = (string)($req['effective_url'] ?? '');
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
        $this->assertIsArray($r, 'dual-stack host must fall back to reachable pinned IPv4');
        $this->assertSame(200, $r['status_code']);
        $this->assertStringContainsString('Fixture Article', $r['body']);
    }

    public function testRedirectLoopStopsAtConfiguredMaxRedirects(): void
    {
        $agent = new HumbleHttpAgent(array('timeout' => 3, 'max_redirects' => 3));
        $r = $agent->get(self::base() . '/redirect-loop');
        $this->assertIsArray($r);
        $this->assertSame(302, $r['status_code']);
        $this->assertStringContainsString('h=3', (string)$r['effective_url']);
        $this->assertStringNotContainsString('h=5', (string)$r['effective_url']);
    }

    public function testProxyConfigurationNeverBypassesSsrfChecks(): void
    {
        SafeHttpUrl::$testAllowedHosts = null;
        $proxied = new HumbleHttpAgent(
            array('timeout' => 2, 'proxyhost' => '127.0.0.1:1'));
        $this->assertFalse($proxied->validateUrl('http://127.0.0.1/admin'));
        $this->assertFalse($proxied->validateUrl('http://169.254.169.254/latest/meta-data/'));
        $this->assertFalse($proxied->validateUrl('file:///etc/passwd'));
    }

    public function testUppercaseSchemeIsAccepted(): void
    {
        $this->assertNotFalse(self::agent()->validateUrl('HTTP://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . '/article.html'));
    }

    public function testRequestsAdvertiseGzip(): void
    {
        $r = self::agent()->get(self::base() . '/echo-accept-encoding.html');
        $this->assertIsArray($r);
        $this->assertStringContainsString('AE=gzip', (string)$r['body']);
    }

    public function testMetaRefreshInGzippedBodyIsFollowed(): void
    {
        $r = self::agent()->get(self::base() . '/gzip-meta-refresh.html');
        $this->assertIsArray($r);
        $this->assertStringContainsString('Fixture Article', (string)$r['body']);
    }

    public function testEmptyGzipBodyOfHeaderOnlyTypeIsNotAFailure(): void
    {
        $agent = self::agent();
        $agent->headerOnlyTypes = array('application/pdf');
        $r = $agent->get(self::base() . '/gzip-empty.pdf');
        $this->assertIsArray($r);
        $this->assertSame(200, $r['status_code']);
    }

    public function testWindowOfOneFetchesEveryUrl(): void
    {
        $agent = new HumbleHttpAgent(array('timeout' => 5, 'max_parallel_requests' => 1));
        $urls = array(self::base() . '/article.html', self::base() . '/nasty.html');
        $agent->fetchAll($urls);
        // Read the fetched responses directly: get() would fetch a missing URL again on its own.
        $requests = self::requestsOf($agent);
        foreach ($urls as $url) {
            $this->assertSame(200, $requests[$url]['status_code'] ?? null, $url);
        }
    }

    /** A handle keeps its response until it is freed, so handles kept for a batch would double the memory it takes. */
    public function testResponsesAreKeptInMemoryOnce(): void
    {
        $agent = new HumbleHttpAgent(array('timeout' => 5, 'max_parallel_requests' => 1));
        $urls = array_map(static fn(int $i) => self::base() . "/two-mebibytes.html?$i", range(1, 8));
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $agent->fetchAll($urls);
        $this->assertSame(array_fill(0, 8, 2097152), array_map(static fn(array $r) => strlen($r['body']), array_values(self::requestsOf($agent))));
        $this->assertLessThan(24 * 1048576, memory_get_peak_usage() - $before, '16 MiB of responses, and a copy of the one being read');
    }

    public function testProxyConnectHeadersAreStrippedInHandleCurlResponse(): void
    {
        $agent = self::agent();
        $rawHeaders = "HTTP/1.1 200 Connection established\r\n\r\nHTTP/1.1 200 OK\r\nContent-Type: text/html\r\nSet-Cookie: a=1\r\n\r\n";
        $body = '<html><body>ok</body></html>';
        $agent->handleCurlResponse(
            $rawHeaders . $body,
            array('header_size' => strlen($rawHeaders), 'http_code' => 200, 'url' => 'https://example.com/p', 'curl_errno' => 0),
            'https://example.com/p',
            'GET'
        );
        $reqs = self::requestsOf($agent);
        $headers = $reqs['https://example.com/p']['headers'];
        $this->assertStringStartsWith('HTTP/1.1 200 OK', $headers);
        $this->assertStringNotContainsString('Connection established', $headers);
        $this->assertStringContainsString('Set-Cookie: a=1', $headers);
    }

    public function testTransferWithoutAResponseIsAFailedFetch(): void
    {
        $agent = self::agent();
        $url = 'https://example.com/p';
        $agent->handleCurlResponse(null, array('header_size' => 0, 'http_code' => 200, 'url' => $url, 'curl_errno' => 0), $url, 'GET');
        $this->assertSame(0, self::requestsOf($agent)[$url]['status_code']);
    }

    public function testWallClockDeadlineAbortsImmediateAndInFlightFetches(): void
    {
        // Already-expired deadline must short-circuit without dispatching any network transfer.
        $expired = new HumbleHttpAgent(
            array('timeout' => 5, 'deadline' => microtime(true) - 1.0));
        $start = microtime(true);
        $this->assertFalse($expired->get(self::base() . '/slow'));
        $this->assertLessThan(1.0, microtime(true) - $start, 'expired deadline must return immediately');

        // Tight deadline must cut a 5s transfer short even when per-request timeout is 15s.
        $tight = new HumbleHttpAgent(
            array('timeout' => 15, 'deadline' => microtime(true) + 1.0));
        $start = microtime(true);
        $this->assertFalse($tight->get(self::base() . '/slow'));
        $this->assertLessThan(3.5, microtime(true) - $start, 'in-flight deadline must abort before per-request timeout');
    }

    public function testLowSpeedGuardAbortsSlowDripResponse(): void
    {
        $agent = new HumbleHttpAgent(
            array('timeout' => 15, 'low_speed_limit' => 1024, 'low_speed_time' => 1));
        $start = microtime(true);
        $r = $agent->get(self::base() . '/drip');
        $elapsed = microtime(true) - $start;
        $this->assertFalse($r, 'slow-drip response below low-speed threshold must be aborted');
        $this->assertLessThan(4.5, $elapsed, 'low-speed guard must abort well before the 15s timeout');
    }

    public function testOutboundHeaderValuesStripCrLfAndNul(): void
    {
        $agent = self::agent();
        $agent->userAgentDefault = "TestAgent/1.0\r\nX-Injected: pwned\0tail";
        $agent->referer = "http://ref.example/\r\nX-Injected: fromref";
        $r = $agent->get(self::base() . '/echo-headers.html');
        $this->assertIsArray($r);
        $this->assertSame(200, $r['status_code']);
        $this->assertStringContainsString('XINJ=</p>', (string)$r['body'], 'CR/LF must not inject extra HTTP headers');
        $this->assertStringContainsString('UA=TestAgent/1.0X-Injected: pwnedtail', (string)$r['body']);
    }

    /** The cookies that $to gets when sub.example.com sets $cookies and redirects to it. */
    private static function cookiesAfterRedirect(array $cookies, string $to, ?HumbleHttpAgent $agent = null): string
    {
        $port = ':' . FTR_FIXTURE_PORT;
        SafeHttpUrl::$testHostIpMap = array_fill_keys(
            array('sub.example.com' . $port, 'a.example.com' . $port, 'other.com' . $port),
            array('127.0.0.1')
        );
        $url = "http://sub.example.com$port/set-cookies?" . http_build_query(array('c' => $cookies, 'to' => "http://$to$port/show-cookies"));
        $r = ($agent ?? self::agent())->get($url);
        self::assertIsArray($r);
        self::assertSame(200, $r['status_code']);
        self::assertSame(1, preg_match('/\[(.*)\]/', (string)$r['body'], $m));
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
        $this->assertSame(1, preg_match('/\[(.*)\]/', (string)$r['body'], $m));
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
        $this->assertStringContainsString('[]', (string)$r['body']);
    }

    public function testSiteConfigCookiesReplaceThoseOfTheSite(): void
    {
        $agent = self::agent();
        $agent->siteConfigBuilder = new class {
            public function buildSiteConfig(string $url): object
            {
                $own = str_contains($url, '/show-cookies');
                return (object)array('http_header' => $own ? array('cookie' => 'own=1') : array(), 'find_string' => array());
            }
        };
        $this->assertSame('own=1', self::cookiesAfterRedirect(array('site=2'), 'sub.example.com', $agent));
    }

    public function testCookiesSurviveARequestWithCookiesOfTheSiteConfig(): void
    {
        $port = ':' . FTR_FIXTURE_PORT;
        SafeHttpUrl::$testHostIpMap = array_fill_keys(array('sub.example.com' . $port, 'a.example.com' . $port), array('127.0.0.1'));
        $agent = self::agent();
        $agent->siteConfigBuilder = new class {
            public function buildSiteConfig(string $url): object
            {
                return (object)array('http_header' => str_contains($url, '//a.') ? array('cookie' => 'own=1') : array(), 'find_string' => array());
            }
        };
        $second = "http://a.example.com$port/set-cookies?" . http_build_query(array('c' => array('changed=2; Domain=.example.com', 'new=2; Domain=.example.com'), 'to' => "http://sub.example.com$port/show-cookies"));
        $r = $agent->get("http://sub.example.com$port/set-cookies?" . http_build_query(array('c' => array('kept=1', 'changed=1; Domain=.example.com'), 'to' => $second)));
        $this->assertSame(1, preg_match('/\[(.*)\]/', (string)$r['body'], $m));
        $this->assertEqualsCanonicalizing(array('kept=1', 'changed=2', 'new=2'), explode('; ', $m[1]));
    }

    /** Access the agent's per-URL request map for assertions. */
    private static function requestsOf(HumbleHttpAgent $agent): array
    {
        $prop = new ReflectionProperty(HumbleHttpAgent::class, 'requests');
        return (array)$prop->getValue($agent);
    }
}
