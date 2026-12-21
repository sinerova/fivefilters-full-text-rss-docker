<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * How often a request looks up the host of its URL. The staged application gets its answers from a file and logs
 * each lookup. It uses the fixture server as its proxy, so nothing connects to the (public) address in the answer.
 */
#[Group('integration')]
final class DnsLookupTest extends TestCase
{
    use EndpointHarness {
        setUpBeforeClass as private stageApplication;
    }

    private const URL = 'http://dns-lookup.example/article.html';

    public static function setUpBeforeClass(): void
    {
        self::stageApplication();
        $proxy = var_export(FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT, true);
        file_put_contents(self::$staged . '/custom_config.php', "\n\$options->proxy_servers = array('fixture' => array('host' => $proxy)); \$options->proxy = 'fixture';\n", FILE_APPEND);
        file_put_contents(self::$staged . '/custom_init.php', <<<'PHP'
<?php
SafeHttpUrl::$testAllowedHosts = null;
SafeHttpUrl::$dnsResolver = function ($host) {
    file_put_contents(__DIR__ . '/lookups', "$host\n", FILE_APPEND);
    return file(__DIR__ . '/answer', FILE_IGNORE_NEW_LINES);
};
PHP);
    }

    /** @return array{string, string[]} the output and the hosts looked up, when DNS answers with $ips */
    private static function request(array $ips, array $params = []): array
    {
        file_put_contents(self::$staged . '/answer', implode("\n", $ips));
        file_put_contents(self::$staged . '/lookups', '');
        $out = self::render(self::URL, $params);
        return [$out, file(self::$staged . '/lookups', FILE_IGNORE_NEW_LINES)];
    }

    public function testHostIsLookedUpOncePerRequestAndNotForACachedResult(): void
    {
        [$miss, $lookups] = self::request(['93.184.216.34']);
        $this->assertStringContainsString('First paragraph of a long enough article', $miss);
        $this->assertSame(['dns-lookup.example'], $lookups, 'the guard and the fetch use one answer');

        [$hit, $lookups] = self::request([]);
        $this->assertSame($miss, $hit, 'a cached result needs no DNS');
        $this->assertSame([], $lookups);
    }

    public function testUrlsThatCannotBeFetchedAreStillRefused(): void
    {
        foreach (['no answer' => [], 'private' => ['10.0.0.1'], 'mixed' => ['93.184.216.34', '127.0.0.1']] as $case => $ips) {
            [$out, $lookups] = self::request($ips);
            $this->assertSame('This URL cannot be fetched', $out, $case);
            $this->assertSame(['dns-lookup.example'], $lookups, $case);
        }
    }
}
