<?php

/**
 * Runs an endpoint of the application in a child PHP process, against a staged copy of app/ with the shipped
 * custom_config.php, the way FeedOutputTest does. A child process keeps the endpoint's globals and exit()
 * away from the suite. Fails the test on any PHP diagnostic the endpoint logs, and skips it when the fixture
 * server is not running.
 */
trait EndpointHarness
{
    private static ?string $staged = null;
    private static string $errorLog = '';

    public static function setUpBeforeClass(): void
    {
        $dir = sys_get_temp_dir() . '/ftr-' . bin2hex(random_bytes(4));
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(FTR_APP_DIR, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        mkdir($dir);
        foreach ($it as $e) {
            $target = $dir . substr($e->getPathname(), strlen(FTR_APP_DIR));
            $e->isDir() ? mkdir($target) : copy($e->getPathname(), $target);
        }
        copy(dirname(FTR_APP_DIR) . '/docker/custom_config.php', $dir . '/custom_config.php');
        self::$staged = $dir;
        self::$errorLog = $dir . '.log';
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$staged !== null) {
            self::removeTree(self::$staged);
            @unlink(self::$errorLog);
            self::$staged = null;
        }
    }

    protected function setUp(): void
    {
        foreach (glob(self::$staged . '/cache/*/*') ?: [] as $file) {
            if (basename($file) !== 'index.php') {
                is_dir($file) ? self::removeTree($file) : unlink($file);
            }
        }
        @unlink(self::$errorLog);
        $fp = @fsockopen(FTR_FIXTURE_HOST, FTR_FIXTURE_PORT, $errno, $errstr, 1);
        if (!$fp) {
            $this->markTestSkipped('Fixture server not running (see tests/README.md).');
        }
        fclose($fp);
    }

    protected function tearDown(): void
    {
        $log = is_file(self::$errorLog) ? (string)file_get_contents(self::$errorLog) : '';
        $this->assertDoesNotMatchRegularExpression('/PHP (Deprecated|Warning|Notice|Fatal error|Parse error)/', $log, 'The endpoint must not raise PHP diagnostics');
    }

    private static function removeTree(string $dir): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $e) {
            $e->isDir() ? rmdir($e->getPathname()) : unlink($e->getPathname());
        }
        rmdir($dir);
    }

    private static function fixtureUrl(string $path): string
    {
        return 'http://' . FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT . $path;
    }

    /** Site rules for the fixture host, as in site_config/custom (null removes them). */
    private static function siteConfig(?string $rules): void
    {
        $file = self::$staged . '/site_config/custom/' . FTR_FIXTURE_HOST . '.txt';
        $rules === null ? @unlink($file) : file_put_contents($file, $rules);
    }

    /** Output of makefulltextfeed.php for ?url=$url plus $params. */
    private static function render(string $url, array $params = []): string
    {
        $script = tempnam(sys_get_temp_dir(), 'ftr');
        $app = var_export(self::$staged, true);
        $allowed = var_export([FTR_FIXTURE_HOST . ':' . FTR_FIXTURE_PORT], true);
        $query = var_export(['url' => $url] + $params, true);
        file_put_contents($script, <<<PHP
<?php
require {$app} . '/libraries/SafeHttpUrl.php';
SafeHttpUrl::\$testAllowedHosts = {$allowed};
\$_GET = \$_REQUEST = {$query};
\$_SERVER['HTTP_HOST'] = \$_SERVER['SERVER_NAME'] = 'localhost';
\$_SERVER['SCRIPT_NAME'] = \$_SERVER['REQUEST_URI'] = '/makefulltextfeed.php';
chdir({$app});
include {$app} . '/makefulltextfeed.php';
PHP);
        $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d error_reporting=E_ALL -d log_errors=1 -d error_log='
            . escapeshellarg(self::$errorLog) . ' ' . escapeshellarg($script) . ' 2>/dev/null';
        $out = (string)shell_exec($cmd);
        unlink($script);
        return $out;
    }

    /** @return array<string, string> the HTML of each RSS item's description, by guid (or link) */
    private static function descriptions(string $xml): array
    {
        $rss = simplexml_load_string($xml);
        self::assertNotFalse($rss, 'the endpoint returns RSS');
        $out = [];
        foreach ($rss->channel->item as $item) {
            $out[(string)($item->guid ?? '') ?: (string)$item->link] = (string)$item->description;
        }
        return $out;
    }
}
