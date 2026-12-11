<?php
/**
 * Extraction benchmark: makefulltextfeed.php on a feed of 25 synthetic, deterministic article pages.
 *
 *   php tests/bench.php [--runs=10] [--articles=25] [--port=8083] [--json]
 *
 * Run it on the PHP of the image (see tests/README.md). It serves the pages from a local PHP server and runs the
 * endpoint in child processes against a staged copy of app/ with the shipped custom_config.php, with caching
 * off and the default request parameters (no language detection, the default parser, the XSS filter on).
 * OPcache's file cache is on, so that compiling the scripts is not counted, as under PHP-FPM.
 *
 * Two kinds of run, each repeated --runs times after one warm-up run:
 * - plain runs give the time of the whole request and the peak memory;
 * - traced runs pass &debug and time the debug messages the endpoint prints at each step, which split the
 *   request into stages. A stage starts at the first message that matches its pattern in STAGES, and the
 *   benchmark stops if a traced run prints none. The traced runs print more and send no feed, so their stage
 *   times add up to a little more than a plain run.
 * Only the endpoint and its debug messages are used, so the benchmark runs on any version of the application.
 */

const STAGES = [
    'bootstrap' => null,                                     // process start: config, autoloading, parameters
    'feed' => '/^Attempting to process URL as feed/',        // fetch and parse the feed
    'fetch' => '/^Fetching feed items/',                     // fetch the article pages (in parallel)
    'item' => '/^Processing feed item/',                     // per item: URL checks, single-page view, site config
    'extract' => '/^Attempting to extract content/',         // parse, extract, multipage, serialize
    'sanitize' => '/^Filtering HTML to remove XSS/',         // XSS filter and adding the item to the feed
    'finish' => '/^Done!/',                                  // until exit (the feed itself is not sent)
];

$opt = getopt('', ['runs:', 'articles:', 'port:', 'json']);
$runs = max(1, (int)($opt['runs'] ?? 10));
$articles = max(1, min(25, (int)($opt['articles'] ?? 25)));
$port = (int)($opt['port'] ?? 8083);
$root = dirname(__DIR__);

$work = sys_get_temp_dir() . '/ftr-bench-' . getmypid();
mkdir("$work/site", 0777, true);
mkdir("$work/opcache");
$bytes = 0;
$items = '';
for ($i = 1; $i <= $articles; $i++) {
    $html = article($i);
    $bytes += strlen($html);
    file_put_contents("$work/site/a$i.html", $html);
    $items .= "<item><title>Article $i</title><link>http://127.0.0.1:$port/a$i.html</link><guid>a$i</guid><description>Summary $i</description></item>";
}
file_put_contents("$work/site/feed.xml", '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Bench</title>'
    . "<link>http://127.0.0.1:$port/</link><description>Bench</description>$items</channel></rss>");

copyTree("$root/app", "$work/app");
copy("$root/docker/custom_config.php", "$work/app/custom_config.php");
file_put_contents("$work/app/custom_config.php", "\n\$options->caching = false;\n\$options->debug = true;\n", FILE_APPEND);

$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$work/site"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
register_shutdown_function(static function () use ($server, $work) {
    proc_terminate($server);
    proc_close($server);
    removeTree($work);
});

$feed = "http://127.0.0.1:$port/feed.xml";
run($work, $port, $feed, false); // warm-up: fills the OPcache file cache
$plain = $traced = [];
for ($r = 0; $r < $runs; $r++) {
    $plain[] = run($work, $port, $feed, false);
    $traced[] = run($work, $port, $feed, true);
}

$wall = array_column($plain, 'ms');
$stages = [];
foreach (STAGES as $name => $pattern) {
    $times = array_column(array_column($traced, 'stages'), $name);
    if (count($times) < count($traced)) {
        fwrite(STDERR, "No debug message matched $pattern, which starts the $name stage: update STAGES for this version of the application.\n");
        exit(1);
    }
    $stages[$name] = median($times);
}
$result = [
    'php' => PHP_VERSION,
    'articles' => $articles,
    'html_kib' => round($bytes / 1024),
    'runs' => $runs,
    'request_ms' => ['median' => median($wall), 'min' => min($wall), 'max' => max($wall)],
    'per_article_ms' => round(median($wall) / $articles, 2),
    'peak_memory_mib' => round(max(array_column($plain, 'peak')) / 1048576, 1),
    'items_in_feed' => min(array_column($plain, 'items')),
    'stages_ms' => $stages,
];

if (isset($opt['json'])) {
    echo json_encode($result, JSON_PRETTY_PRINT), "\n";
    exit;
}
printf("PHP %s, %d articles (%d KiB of HTML), %d runs\n", $result['php'], $articles, $result['html_kib'], $runs);
printf("request: median %.1f ms (min %.1f, max %.1f), %.2f ms per article, peak memory %.1f MiB, %d items in the feed\n",
    $result['request_ms']['median'], $result['request_ms']['min'], $result['request_ms']['max'], $result['per_article_ms'],
    $result['peak_memory_mib'], $result['items_in_feed']);
echo "stages (median of traced runs):\n";
foreach ($stages as $name => $ms) {
    printf("  %-10s %8.1f ms  %6.2f ms per article\n", $name, $ms, $ms / $articles);
}

/** One request in a child process. @return array{ms: float, peak: int, items: int, stages: array<string, float>} */
function run(string $work, int $port, string $feed, bool $traced): array
{
    $query = var_export(['url' => $feed, 'max' => '25'] + ($traced ? ['debug' => '1'] : []), true);
    $allowed = var_export(["127.0.0.1:$port"], true);
    $app = var_export("$work/app", true);
    $report = "$work/report.json";
    $reportPhp = var_export($report, true);
    $script = "$work/run.php";
    // The prelude records when each debug line is printed (ob_start with a chunk size of 1 calls the callback on
    // every write) and, at shutdown, the time, peak memory and output.
    file_put_contents($script, <<<PHP
<?php
\$t0 = hrtime(true);
\$lines = [];
\$partial = '';
\$out = '';
ob_start(static function (string \$buf) use (&\$lines, &\$partial, &\$out) {
    \$out .= \$buf;
    \$partial .= \$buf;
    while ((\$nl = strpos(\$partial, "\\n")) !== false) {
        \$lines[] = [hrtime(true), ltrim(substr(\$partial, 0, \$nl), '* ')];
        \$partial = substr(\$partial, \$nl + 1);
    }
    return '';
}, 1);
register_shutdown_function(static function () use (\$t0, &\$lines, &\$out) {
    \$end = hrtime(true);
    while (ob_get_level()) ob_end_flush();
    file_put_contents({$reportPhp}, json_encode(['t0' => \$t0, 'end' => \$end, 'peak' => memory_get_peak_usage(true),
        'lines' => \$lines, 'items' => substr_count(\$out, '<item>')]));
});
require {$app} . '/libraries/SafeHttpUrl.php';
SafeHttpUrl::\$testAllowedHosts = {$allowed};
\$_GET = \$_REQUEST = {$query};
\$_SERVER['HTTP_HOST'] = \$_SERVER['SERVER_NAME'] = 'localhost';
\$_SERVER['SCRIPT_NAME'] = \$_SERVER['REQUEST_URI'] = '/makefulltextfeed.php';
chdir({$app});
include {$app} . '/makefulltextfeed.php';
PHP);
    @unlink($report);
    $cmd = [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'opcache.enable_cli=1',
        '-d', "opcache.file_cache=$work/opcache", '-d', 'opcache.file_cache_only=1', '-d', 'opcache.validate_timestamps=0', $script];
    $proc = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    proc_close($proc);
    $r = json_decode((string)@file_get_contents($report), true);
    if (!$r) {
        fwrite(STDERR, "The endpoint did not finish (run $script by hand to see why).\n");
        exit(1);
    }
    $stages = [];
    $stage = 'bootstrap';
    $since = $r['t0'];
    foreach ($r['lines'] as [$t, $line]) {
        foreach (STAGES as $name => $pattern) {
            if ($pattern !== null && preg_match($pattern, $line)) {
                $stages[$stage] = ($stages[$stage] ?? 0) + ($t - $since) / 1e6;
                [$stage, $since] = [$name, $t];
                break;
            }
        }
    }
    $stages[$stage] = ($stages[$stage] ?? 0) + ($r['end'] - $since) / 1e6;
    return ['ms' => ($r['end'] - $r['t0']) / 1e6, 'peak' => $r['peak'], 'items' => $r['items'], 'stages' => $stages];
}

/** A news article page, the same for the same $n: header and navigation, the article, comments, a sidebar. */
function article(int $n): string
{
    mt_srand(1000 + $n, MT_RAND_MT19937);
    $words = explode(' ', 'the of and to in is that for it as with was on be by this are from at an have which or one had not but what all were when we there can more if out so said do will about up time them some her would make like him into has two look more write go see number no way could people my than first water been call who oil its now find long down day did get come made may part over new sound take only little work know place year live me back give most very after thing our just name good sentence man think say great where help through much before line right too mean old any same tell boy follow came want show also around form three small set put end does another well large must big even such because turn here why ask went men read need land different home us move try kind hand picture again change off play spell air away animal house point page letter mother answer found study still learn should world high every near add food between own below country plant last school father keep tree never start city earth eye light thought head under story saw left few while along might close something seem next hard open example begin life always those both paper together got group often run important until children side feet car mile night walk white sea began grow took river four carry state once book hear stop without second later miss idea enough eat face watch far really almost let above girl sometimes mountain cut young talk soon list song being leave family');
    $sentence = static function (int $min, int $max) use ($words): string {
        $s = [];
        for ($i = 0, $len = mt_rand($min, $max); $i < $len; $i++) {
            $s[] = $words[mt_rand(0, count($words) - 1)] . (mt_rand(0, 9) === 0 ? ',' : '');
        }
        return ucfirst(rtrim(implode(' ', $s), ',')) . '.';
    };
    $para = static function () use ($sentence): string {
        $p = '';
        for ($i = 0, $len = mt_rand(3, 7); $i < $len; $i++) {
            $p .= $sentence(8, 24) . ' ';
            if (mt_rand(0, 5) === 0) {
                $p .= '<a href="/story/' . mt_rand(1, 999) . '">' . $sentence(2, 5) . '</a> ';
            }
        }
        return '<p>' . trim($p) . '</p>';
    };
    $links = static function (int $count, string $class) use ($sentence): string {
        $out = "<ul class=\"$class\">";
        for ($i = 0; $i < $count; $i++) {
            $out .= '<li><a href="/section/' . mt_rand(1, 500) . '">' . rtrim($sentence(1, 3), '.') . '</a></li>';
        }
        return $out . '</ul>';
    };
    $title = rtrim($sentence(5, 10), '.');
    $css = str_repeat('.c' . mt_rand(1, 99) . '{margin:0 auto;padding:4px 8px;color:#333;font:16px/1.5 Georgia,serif}', 100);
    $js = str_repeat('window.dataLayer=window.dataLayer||[];dataLayer.push({event:"view",id:' . $n . '});', 120);

    $body = "<h1>$title</h1><p class=\"byline\">By <a rel=\"author\" href=\"/author/$n\">Author $n</a> "
        . '<time datetime="2026-11-' . sprintf('%02d', $n) . 'T08:00:00Z">November ' . $n . ', 2026</time></p>'
        . "<figure><img src=\"/img/$n-hero.jpg\" srcset=\"/img/$n-hero.jpg 1x, /img/$n-hero@2x.jpg 2x\" alt=\"Hero\" width=\"1200\" height=\"675\">"
        . '<figcaption>' . $sentence(6, 12) . '</figcaption></figure>';
    for ($i = 0, $count = mt_rand(20, 60); $i < $count; $i++) {
        $body .= $para();
        $roll = mt_rand(0, 19);
        if ($i % 6 === 5) {
            $body .= '<h2>' . rtrim($sentence(3, 7), '.') . '</h2>';
        } elseif ($roll === 0) {
            $body .= '<blockquote><p>' . $sentence(10, 25) . '</p></blockquote>';
        } elseif ($roll === 1) {
            $body .= $links(mt_rand(3, 7), 'inline-list');
        } elseif ($roll === 2) {
            $rows = '';
            for ($r = 0, $rowCount = mt_rand(3, 8); $r < $rowCount; $r++) {
                $rows .= '<tr><td>' . rtrim($sentence(1, 3), '.') . '</td><td>' . mt_rand(1, 9999) . '</td><td>' . mt_rand(0, 100) . '%</td></tr>';
            }
            $body .= "<table><thead><tr><th>Item</th><th>Count</th><th>Share</th></tr></thead><tbody>$rows</tbody></table>";
        } elseif ($roll === 3) {
            $body .= '<p><img class="lazyload" src="data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==" data-src="/img/'
                . $n . '-' . $i . '.jpg" alt="Inline"></p>';
        } elseif ($roll === 4) {
            $body .= '<pre><code>' . htmlspecialchars("function f$i(x) {\n  return x * $i; // " . $sentence(3, 6) . "\n}") . '</code></pre>';
        }
    }
    $comments = '';
    for ($i = 0, $count = mt_rand(15, 60); $i < $count; $i++) {
        $comments .= '<div class="comment"><p class="comment-author">Reader ' . mt_rand(1, 9999) . '</p><p>' . $sentence(5, 30) . '</p>'
            . '<a class="reply" href="#reply">Reply</a></div>';
    }
    $ads = str_repeat('<div class="ad-slot" data-slot="' . $n . '"><script>loadAd(' . $n . ')</script></div>', 3);

    return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title>'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="description" content="' . $sentence(10, 20) . '">'
        . '<meta property="og:title" content="' . $title . '"><meta property="og:image" content="/img/' . $n . '-hero.jpg">'
        . '<link rel="stylesheet" href="/css/site.css"><style>' . $css . '</style>'
        . '<script type="application/ld+json">{"@context":"https://schema.org","@type":"NewsArticle","headline":"' . $title
        . '","author":{"@type":"Person","name":"Author ' . $n . '"},"datePublished":"2026-11-' . sprintf('%02d', $n) . 'T08:00:00Z"}</script>'
        . "<script>$js</script></head><body>"
        . '<header class="site-header"><a class="logo" href="/">Site</a><nav class="menu">' . $links(30, 'nav') . '</nav></header>'
        . "<div class=\"layout\"><main><article class=\"post\">$body"
        . '<div class="share"><a href="/share/fb">Share</a> <a href="/share/tw">Post</a> <a href="/share/mail">Email</a></div></article>'
        . "<section class=\"comments\" id=\"comments\"><h2>Comments</h2>$comments</section></main>"
        . '<aside class="sidebar"><h3>Related</h3>' . $links(20, 'related') . "$ads</aside></div>"
        . '<footer class="site-footer">' . $links(15, 'footer-links') . '<p>Copyright 2026</p></footer>'
        . "<script>$js</script></body></html>";
}

function median(array $values): float
{
    sort($values);
    $n = count($values);
    return round($n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2, 1);
}

function copyTree(string $from, string $to): void
{
    mkdir($to, 0777, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $e) {
        $target = $to . substr($e->getPathname(), strlen($from));
        $e->isDir() ? mkdir($target) : copy($e->getPathname(), $target);
    }
}

function removeTree(string $dir): void
{
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $e) {
        $e->isDir() ? rmdir($e->getPathname()) : unlink($e->getPathname());
    }
    rmdir($dir);
}
