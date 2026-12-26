<?php

/**
 * Runs the PHPUnit suite in parallel processes, against its own fixture server. See tests/README.md.
 *
 * Usage: php tests/parallel.php [PHPUnit options]     (FTR_TEST_JOBS=N sets the number of processes)
 *
 * Every test runs exactly once: a class of integration tests, which wait for requests, is split into groups of its
 * tests, and a unit test class is one group. The run fails if a group fails, or if the tests that ran are not the
 * tests that PHPUnit lists.
 */

const TESTS_PER_GROUP = 6;

chdir(__DIR__);
$phpunit = [PHP_BINARY, 'vendor/bin/phpunit'];
$options = array_slice($argv, 1);
$port = (int)(getenv('FTR_FIXTURE_PORT') ?: 8082);
$jobs = (int)(getenv('FTR_TEST_JOBS') ?: preg_match_all('/^processor\s*:/m', (string)@file_get_contents('/proc/cpuinfo')) ?: 4);

function stop(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(2);
}

// The tests, by class and method. A test with data sets is listed once for each of them.
exec(implode(' ', array_map('escapeshellarg', [...$phpunit, '--list-tests'])), $list, $status);
$classes = [];
foreach ($list as $line) {
    if (preg_match('/^ - (\w+)::(\w+)/', $line, $m)) {
        $classes[$m[1]][$m[2]] = ($classes[$m[1]][$m[2]] ?? 0) + 1;
    }
}
if ($status !== 0 || $classes === []) {
    stop("PHPUnit cannot list the tests:\n" . implode("\n", $list));
}

$groups = [];
$listed = 0;
foreach ($classes as $class => $methods) {
    $listed += array_sum($methods);
    $file = is_file("integration/$class.php") ? "integration/$class.php" : "unit/$class.php";
    if (!is_file($file)) {
        stop("No file for the test class $class");
    }
    $parts = str_starts_with($file, 'integration/') ? (int)ceil(count($methods) / TESTS_PER_GROUP) : 1;
    // Deal the methods out in turn, so that slow neighbours are in different groups.
    $dealt = [];
    foreach (array_keys($methods) as $i => $method) {
        $dealt[$i % $parts][] = $method;
    }
    foreach ($dealt as $part => $names) {
        $groups[] = ['name' => $class . ($parts > 1 ? ' ' . ($part + 1) . "/$parts" : ''), 'file' => $file, 'methods' => $names];
    }
}

// The fixture server, with enough workers that a response that is slow on purpose holds up no other test.
if (@fsockopen('127.0.0.1', $port, $errno, $error, 1)) {
    stop("Port $port is in use. Stop the server on it, or set FTR_FIXTURE_PORT.");
}
$null = ['file', '/dev/null', 'w'];
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', 'fixtures', 'fixtures/router.php'], [1 => $null, 2 => $null], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => (string)max(8, 2 * $jobs)] + getenv());
// SIGINT: on SIGTERM the server leaves its workers running.
register_shutdown_function(static fn() => proc_terminate($server, 2));
for ($i = 0; !($up = @fsockopen('127.0.0.1', $port, $errno, $error, 1)) && $i < 100; $i++) {
    usleep(50000);
}
if (!$up) {
    stop("The fixture server does not start on port $port.");
}
fclose($up);

$start = microtime(true);
$running = [];
$failed = 0;
$ran = [];
while ($groups !== [] || $running !== []) {
    while ($groups !== [] && count($running) < $jobs) {
        $group = array_shift($groups);
        $group['output'] = tempnam(sys_get_temp_dir(), 'ftrout');
        $group['junit'] = tempnam(sys_get_temp_dir(), 'ftrjunit');
        $filter = '/::(' . implode('|', $group['methods']) . ')( with data set .*)?$/s';
        $out = ['file', $group['output'], 'w'];
        $group['process'] = proc_open(
            [...$phpunit, '--do-not-cache-result', '--log-junit', $group['junit'], '--filter', $filter, ...$options, $group['file']],
            [1 => $out, 2 => ['redirect', 1]],
            $pipes
        );
        $running[] = $group;
    }
    usleep(10000);
    foreach ($running as $i => $group) {
        $state = proc_get_status($group['process']);
        if ($state['running']) {
            continue;
        }
        unset($running[$i]);
        $xml = @simplexml_load_file($group['junit']);
        foreach ($xml ? $xml->xpath('//testcase') : [] as $case) {
            $key = $case['class'] . '::' . $case['name'];
            $ran[$key] = ($ran[$key] ?? 0) + 1;
        }
        if ($state['exitcode'] !== 0) {
            $failed++;
            echo "\n=== {$group['name']} (exit code {$state['exitcode']})\n", file_get_contents($group['output']);
        }
        unlink($group['output']);
        unlink($group['junit']);
    }
}

$total = array_sum($ran);
printf("%d of %d tests ran, in %d processes at a time, in %.1f s\n", $total, $listed, $jobs, microtime(true) - $start);
if ($total !== $listed || count($ran) !== $listed) {
    echo "FAILED: every listed test must run exactly once.\n";
    exit(1);
}
echo $failed === 0 ? "OK\n" : "FAILED: $failed group(s), see above.\n";
exit($failed === 0 ? 0 : 1);
