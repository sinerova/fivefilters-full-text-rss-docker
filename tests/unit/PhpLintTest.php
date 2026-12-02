<?php

use PHPUnit\Framework\TestCase;

/**
 * Every PHP file of the application compiles on the running PHP without a diagnostic. PHP reports some
 * deprecations while compiling (for example the $http_response_header variable, deprecated in 8.6), which
 * only a request that loads the file would show, and which the shipped php.ini hides. Run this suite on the
 * PHP version of the image (see AGENTS.md, "Updating and releasing").
 */
final class PhpLintTest extends TestCase
{
    public function testEveryApplicationFileCompilesWithoutDiagnostics(): void
    {
        $files = new RegexIterator(
            new RecursiveIteratorIterator(new RecursiveDirectoryIterator(FTR_APP_DIR, FilesystemIterator::SKIP_DOTS)),
            '/\.php$/'
        );
        $checked = 0;
        $problems = [];
        foreach ($files as $file) {
            $process = proc_open(
                [PHP_BINARY, '-n', '-d', 'error_reporting=-1', '-d', 'display_errors=1', '-d', 'html_errors=0', '-l', $file->getPathname()],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $this->assertIsResource($process);
            $output = trim(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
            $checked++;
            if ($status !== 0 || $output !== 'No syntax errors detected in ' . $file->getPathname()) {
                $problems[] = substr($file->getPathname(), strlen(FTR_APP_DIR) + 1) . ': ' . $output;
            }
        }
        $this->assertGreaterThan(100, $checked, 'the application files were found');
        $this->assertSame([], $problems, 'files that raise a diagnostic when PHP ' . PHP_VERSION . ' compiles them');
    }
}
