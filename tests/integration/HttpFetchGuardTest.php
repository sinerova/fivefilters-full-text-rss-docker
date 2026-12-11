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
        $agent = new HumbleHttpAgent(array('timeout' => $timeout), HumbleHttpAgent::METHOD_CURL_MULTI);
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
        $agent = new HumbleHttpAgent(array('timeout' => 3, 'max_redirects' => 3), HumbleHttpAgent::METHOD_CURL_MULTI);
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
            array('timeout' => 2, 'proxyhost' => '127.0.0.1:1'),
            HumbleHttpAgent::METHOD_CURL_MULTI
        );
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
        $agent = new HumbleHttpAgent(array('timeout' => 5, 'max_parallel_requests' => 1), HumbleHttpAgent::METHOD_CURL_MULTI);
        $urls = array(self::base() . '/article.html', self::base() . '/nasty.html');
        $agent->fetchAll($urls);
        // Read the fetched responses directly: get() would fetch a missing URL again on its own.
        $requests = self::requestsOf($agent);
        foreach ($urls as $url) {
            $this->assertSame(200, $requests[$url]['status_code'] ?? null, $url);
        }
    }

    public function testProxyConnectHeadersAreStrippedInHandleCurlResponse(): void
    {
        $agent = self::agent();
        $rawHeaders = "HTTP/1.1 200 Connection established\r\n\r\nHTTP/1.1 200 OK\r\nContent-Type: text/html\r\nSet-Cookie: a=1\r\n\r\n";
        $body = '<html><body>ok</body></html>';
        $req = new RollingCurlRequest('https://example.com/p');
        $agent->handleCurlResponse(
            $rawHeaders . $body,
            array('header_size' => strlen($rawHeaders), 'http_code' => 200, 'url' => 'https://example.com/p', 'curl_errno' => 0),
            $req
        );
        $reqs = self::requestsOf($agent);
        $headers = $reqs['https://example.com/p']['headers'];
        $this->assertStringStartsWith('HTTP/1.1 200 OK', $headers);
        $this->assertStringNotContainsString('Connection established', $headers);
        $this->assertSame(array('a=1'), CookieJar::extractCookies($headers));
    }

    public function testWallClockDeadlineAbortsImmediateAndInFlightFetches(): void
    {
        // Already-expired deadline must short-circuit without dispatching any network transfer.
        $expired = new HumbleHttpAgent(
            array('timeout' => 5, 'deadline' => microtime(true) - 1.0),
            HumbleHttpAgent::METHOD_CURL_MULTI
        );
        $start = microtime(true);
        $this->assertFalse($expired->get(self::base() . '/slow'));
        $this->assertLessThan(1.0, microtime(true) - $start, 'expired deadline must return immediately');

        // Tight deadline must cut a 5s transfer short even when per-request timeout is 15s.
        $tight = new HumbleHttpAgent(
            array('timeout' => 15, 'deadline' => microtime(true) + 1.0),
            HumbleHttpAgent::METHOD_CURL_MULTI
        );
        $start = microtime(true);
        $this->assertFalse($tight->get(self::base() . '/slow'));
        $this->assertLessThan(3.5, microtime(true) - $start, 'in-flight deadline must abort before per-request timeout');
    }

    public function testLowSpeedGuardAbortsSlowDripResponse(): void
    {
        $agent = new HumbleHttpAgent(
            array('timeout' => 15, 'low_speed_limit' => 1024, 'low_speed_time' => 1),
            HumbleHttpAgent::METHOD_CURL_MULTI
        );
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

    public function testCookieJarRejectsBareTldDomainsAndControlChars(): void
    {
        require_once FTR_APP_DIR . '/libraries/humble-http-agent/CookieJar.php';
        $jar = new CookieJar();
        $jar->storeCookies(
            'https://sub.example.com/path',
            array(
                'bad1=1; Domain=.com',
                'bad2=2; Domain=.com.',
                'bad3=3; Domain=com',
                'bad4=4; Domain=local',
                "good=ok\r\nInjected; Domain=.example.com",
            )
        );
        $otherCom = $jar->getMatchingCookies('https://other.com/path');
        $this->assertSame('', $otherCom, 'TLD-scoped cookies must never be sent to unrelated .com domains');
        $sameSite = $jar->getMatchingCookies('https://a.example.com/path');
        $this->assertSame('good=okInjected', $sameSite, 'valid subdomain cookie is kept with control chars stripped');
    }

    /** Access the agent's per-URL request map for assertions. */
    private static function requestsOf(HumbleHttpAgent $agent): array
    {
        $prop = new ReflectionProperty(HumbleHttpAgent::class, 'requests');
        return (array)$prop->getValue($agent);
    }
}
