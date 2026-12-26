<?php

use PHPUnit\Framework\TestCase;

/**
 * Every PHP file of the application compiles on the running PHP without a diagnostic. PHP reports some
 * deprecations while compiling (for example the $http_response_header variable, deprecated in 8.6), which
 * only a request that loads the file would show, and which the shipped php.ini hides. Run this suite on the
 * PHP version of the image (see docs/RELEASING.md).
 */
final class PhpLintTest extends TestCase
{
    public function testEveryApplicationFileCompilesWithoutDiagnostics(): void
    {
        $files = new RegexIterator(
            new RecursiveIteratorIterator(new RecursiveDirectoryIterator(FTR_APP_DIR, FilesystemIterator::SKIP_DOTS)),
            '/\.php$/'
        );
        $paths = [];
        foreach ($files as $file) {
            $paths[] = $file->getPathname();
        }
        // All files in one process, which takes a fraction of the time. Only if it reports anything, each file on its
        // own, to say which file has which problem.
        $problems = [];
        [$status, $output] = self::lint($paths);
        if ($status !== 0 || preg_split('/\n+/', $output) !== array_map(self::clean(...), $paths)) {
            foreach ($paths as $path) {
                [$status, $output] = self::lint([$path]);
                if ($status !== 0 || $output !== self::clean($path)) {
                    $problems[] = substr($path, strlen(FTR_APP_DIR) + 1) . ': ' . $output;
                }
            }
        }
        $this->assertGreaterThan(80, count($paths), 'the application files were found');
        $this->assertSame([], $problems, 'files that raise a diagnostic when PHP ' . PHP_VERSION . ' compiles them');
    }

    /** What "php -l" prints for a file without a diagnostic. */
    private static function clean(string $path): string
    {
        return 'No syntax errors detected in ' . $path;
    }

    /**
     * @param string[] $paths
     * @return array{int, string} exit status and output of "php -l"
     */
    private static function lint(array $paths): array
    {
        $process = proc_open(
            [PHP_BINARY, '-n', '-d', 'error_reporting=-1', '-d', 'display_errors=1', '-d', 'html_errors=0', '-l', ...$paths],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes
        );
        self::assertIsResource($process);
        $output = trim(stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        return [proc_close($process), $output];
    }
}
