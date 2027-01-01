<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The default options, and what changes them, checked by loading config.php in a child
 * process with a controlled environment. Nothing here touches the network.
 */
#[Group('integration')]
final class ConfigTest extends TestCase
{
    /** Copies app/ into a temp dir. */
    private static function stagedAppDir(): string
    {
        $dir = sys_get_temp_dir() . '/ftrcfg-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(FTR_APP_DIR, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($entries as $file) {
            $target = $dir . substr($file->getPathname(), strlen(FTR_APP_DIR));
            if ($file->isDir()) {
                mkdir($target, 0777, true);
            } else {
                copy($file->getPathname(), $target);
            }
        }
        return $dir;
    }

    /** @param array<string, string> $env environment variables for the child process */
    private static function loadOptions(array $env = array(), ?string $customConfig = null): array
    {
        $dir = self::stagedAppDir();
        if ($customConfig !== null) {
            file_put_contents($dir . '/custom_config.php', $customConfig);
        }
        $script = tempnam(sys_get_temp_dir(), 'ftrcfg');
        file_put_contents($script, '<?php '
            . 'require ' . var_export($dir . '/config.php', true) . '; '
            . 'echo json_encode(Options::load());');
        $proc = proc_open(
            escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($script),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            null,
            $env + array('PATH' => getenv('PATH'), 'SystemRoot' => getenv('SystemRoot'))
        );
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        unlink($script);
        self::removeDir($dir);
        if ($code !== 0) {
            throw new RuntimeException("Loading config.php failed (exit code $code): $err");
        }
        return json_decode($out, true) ?: array();
    }

    private static function removeDir(string $dir): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    public function testDebugIsOffByDefault(): void
    {
        $opts = self::loadOptions();
        $this->assertFalse($opts['debug']);
    }

    public function testDebugIsOffInAConfigThatDoesNotSetIt(): void
    {
        $opts = self::loadOptions(array(), '<?php $options->max_entries = 7;');
        $this->assertSame(7, $opts['max_entries']);
        $this->assertFalse($opts['debug']);
    }

    public function testEnvironmentOverridesOptions(): void
    {
        $opts = self::loadOptions(array('ftr_debug' => 'true', 'ftr_max_entries' => '7', 'ftr_error_message' => 'x', 'ftr_allowed_hosts' => 'a.example, b.example,'));
        $this->assertTrue($opts['debug']);
        $this->assertSame(7, $opts['max_entries']);
        $this->assertSame('x', $opts['error_message']);
        $this->assertSame(array('a.example', 'b.example'), $opts['allowed_hosts']);
    }

    public function testUnusableEnvironmentValueIsIgnored(): void
    {
        $env = array('ftr_max_entries' => '', 'ftr_caching' => 'maybe', 'ftr_cache_time' => 'soon', 'ftr_http_timeout' => '1.9', 'ftr_max_redirects' => 'true', 'ftr_detect_language' => 'yes');
        $this->assertSame(array_diff_key(self::loadOptions(), array('cache_dir' => '')), array_diff_key(self::loadOptions($env), array('cache_dir' => '')));
    }

    public function testValuesAreReadAsTheTypeOfTheOption(): void
    {
        $opts = self::loadOptions(array('ftr_caching' => 'no', 'ftr_key_required' => 'yes', 'ftr_cors' => '1', 'ftr_summary' => 'true', 'ftr_content' => 'user',
            'ftr_detect_language' => '3', 'ftr_proxy' => 'no', 'ftr_blocked_message' => 'true'));
        $this->assertSame(array(false, true, true, true, 'user', 3, 'no', 'true'), array_map(static fn(string $name) => $opts[$name],
            array('caching', 'key_required', 'cors', 'summary', 'content', 'detect_language', 'proxy', 'blocked_message')));
    }

    /** A custom_config.php of an earlier version: a copy of every option, some of which are gone. */
    public function testConfigOfAnEarlierVersionWorks(): void
    {
        $opts = self::loadOptions(array(), '<?php if (!isset($options)) $options = new stdClass();
            $options->debug = "admin"; $options->max_entries = 7; $options->admin_credentials = array("username" => "a", "password" => "b");
            $options->allowed_parsers = array("libxml", "html5php"); $options->apc = true; $options->cache_time = "60";
            if (!defined("_FF_FTR_VERSION")) define("_FF_FTR_VERSION", "3.8");');
        $this->assertFalse($opts['debug'], 'there is no admin any more');
        $this->assertSame(7, $opts['max_entries']);
        $this->assertSame(60, $opts['cache_time']);
    }

    /** The admin area is gone: compose files that still set its password keep working. */
    public function testAdminPasswordHasNoEffect(): void
    {
        $opts = self::loadOptions(array('FTR_ADMIN_PASSWORD' => 's3cret', 'ftr_admin_credentials' => 'admin:s3cret'));
        $this->assertSame(array_keys(self::loadOptions()), array_keys($opts));
        $this->assertStringNotContainsString('s3cret', (string)json_encode($opts));
    }
}
