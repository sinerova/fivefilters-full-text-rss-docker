<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhpParser\Node\Stmt;
use SebastianBergmann\Complexity\Calculator;

/**
 * Repository conventions that used to be prose in AGENTS.md. Each rule is a pure function of file contents,
 * so every rule has two tests: one runs it on this repository, the other feeds it a seeded violation and
 * expects it to be reported (a rule that cannot fail proves nothing).
 */
final class RepoConventionsTest extends TestCase
{
    private static function root(): string
    {
        return dirname(FTR_APP_DIR);
    }

    /** File contents with LF line endings (Windows checkouts are CRLF). */
    private static function read(string $relative): string
    {
        return str_replace("\r\n", "\n", (string)file_get_contents(self::root() . '/' . $relative));
    }

    /** @return string[] paths under $dir relative to it, files only */
    private static function files(string $dir): array
    {
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
        }
        sort($out);
        return $out;
    }

    // ---------------------------------------------------------------- 1. outbound HTTP

    private const NETWORK_FUNCTIONS = [
        'curl_init', 'curl_multi_init', 'curl_exec', 'curl_multi_exec', 'fsockopen', 'pfsockopen',
        'stream_socket_client', 'stream_context_create', 'get_headers',
    ];
    private const READ_FUNCTIONS = ['file_get_contents', 'fopen', 'file', 'readfile', 'copy', 'simplexml_load_file'];

    /**
     * Existing call sites that open connections without going through SafeHttpUrl's own code. They are the
     * transport SafeHttpUrl pins (HumbleHttpAgent) and vendored library code the application
     * does not reach. A new entry here needs the same review as a new transport.
     */
    private const NETWORK_ALLOWLIST = [
        // Not reachable: makefulltextfeed.php gives SimplePie the text of the feed (FeedOutputTest::testFeedParserNeverFetches).
        'libraries/simplepie/src/File.php' => ['curl_init', 'curl_exec', 'fsockopen', 'file_get_contents'],
        'libraries/humble-http-agent/HumbleHttpAgent.php' => ['curl_init', 'curl_multi_init', 'curl_multi_exec'],
        'libraries/SafeHttpUrl.php' => ['curl_init', 'curl_exec', 'stream_context_create', 'fsockopen', 'stream_socket_client', 'get_headers'],
    ];

    /**
     * @return string[] names of functions called in $php that can reach the network (heuristic: a network
     *                  function, or a file-reading function whose first argument is a URL literal or a
     *                  variable named like a URL)
     */
    public static function networkCalls(string $php): array
    {
        $tokens = array_values(array_filter(
            token_get_all($php),
            static fn($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $found = [];
        foreach ($tokens as $i => $t) {
            if (!is_array($t) || $t[0] !== T_STRING || ($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }
            $prev = $tokens[$i - 1] ?? null;
            if (is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                continue;
            }
            $name = strtolower($t[1]);
            if (in_array($name, self::NETWORK_FUNCTIONS, true)) {
                $found[] = $name;
            } elseif (in_array($name, self::READ_FUNCTIONS, true)) {
                $arg = $tokens[$i + 2] ?? null;
                if (is_array($arg)
                    && (($arg[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('~^[\'"](https?|ftp)://~i', $arg[1]))
                        || ($arg[0] === T_VARIABLE && preg_match('~url|uri|href~i', $arg[1])))) {
                    $found[] = $name;
                }
            }
        }
        return array_values(array_unique($found));
    }

    public function testNoOutboundHttpOutsideSafeHttpUrlTransports(): void
    {
        $violations = [];
        foreach (self::files(FTR_APP_DIR) as $rel) {
            if (!str_ends_with($rel, '.php')) {
                continue;
            }
            $unexpected = array_diff(self::networkCalls(self::read('app/' . $rel)), self::NETWORK_ALLOWLIST[$rel] ?? []);
            if ($unexpected) {
                $violations[] = "$rel calls " . implode(', ', $unexpected);
            }
        }
        $this->assertSame([], $violations, 'Outbound HTTP must go through app/libraries/SafeHttpUrl.php (SSRF guard, address pinning). Do not add other transports.');
    }

    public function testNetworkCallLintReportsSeededViolations(): void
    {
        $php = '<?php // curl_init() in a comment is ignored
$x = $obj->curl_init(); $y = file_get_contents("../local.txt");
$ch = curl_init($u); $body = file_get_contents($feed_url); fopen("http://a.example/", "r");';
        $this->assertSame(['curl_init', 'file_get_contents', 'fopen'], self::networkCalls($php));
    }

    // ---------------------------------------------------------------- 2. option defaults

    /** @return string[] options that $config sets and $other does not, except those in $except */
    public static function missingOptions(string $config, string $other, array $except = []): array
    {
        $names = static function (string $php): array {
            preg_match_all('~^\s*\$options->(\w+)\s*(?:\[[^\]]*\]\s*)?=~m', $php, $m);
            return array_unique($m[1]);
        };
        return array_values(array_diff($names($config), $names($other), $except));
    }

    public function testEveryShippedOptionHasADefaultInAppConfig(): void
    {
        $missing = self::missingOptions(self::read('docker/custom_config.php'), self::read('app/config.php'));
        $this->assertSame([], $missing, 'A new option needs its default in app/config.php as well as the shipped value in docker/custom_config.php (an older custom_config.php must keep working).');
    }

    /** Options that app/config.php defines and docker/custom_config.php deliberately leaves at the default. */
    private const NOT_SHIPPED = ['blocked_message', 'favour_effective_url'];

    public function testEveryOptionInAppConfigHasAShippedValue(): void
    {
        $missing = self::missingOptions(self::read('app/config.php'), self::read('docker/custom_config.php'), self::NOT_SHIPPED);
        $this->assertSame([], $missing, 'A new option needs its shipped value in docker/custom_config.php (the image copies it over config.php), or an entry in NOT_SHIPPED here if the default is the shipped value.');
    }

    public function testOptionLintReportsSeededViolations(): void
    {
        $config = "\$options->a = 1;\n\$options->brand_new = 2;\n\$options->left_at_default = 3;\n";
        $this->assertSame(['brand_new'], self::missingOptions($config, "\$options->a = 1;\n", ['left_at_default']));
    }

    // ---------------------------------------------------------------- 3. files that must not be served

    /** Files meant to be fetched over HTTP. No other file under app/ may be reachable through docker/nginx.conf. */
    private const SERVED = [
        'index.php', 'makefulltextfeed.php', 'extract.php', 'robots.txt', 'license.txt', 'LICENSE-Apache-2.0.txt',
    ];
    private const SERVED_PREFIXES = ['css/', 'js/', 'images/'];

    /**
     * The conf's locations: "location = /path { ... }" by path, with the body, and the "location ^~ /prefix/ { }"
     * with an empty body, which serve the files under them as they are. Other prefix locations only hold nested
     * locations.
     *
     * @return array{exact: array<string, string>, static: string[]}
     */
    public static function nginxLocations(string $conf): array
    {
        $conf = self::withoutComments($conf);
        preg_match_all('~^\s*location\s+=\s+(/\S*)\s*\{([^{}]*)\}~m', $conf, $exact);
        preg_match_all('~^\s*location\s+\^\~\s+(/\S*)\s*\{\s*\}~m', $conf, $static);
        return ['exact' => array_combine($exact[1], $exact[2]), 'static' => $static[1]];
    }

    private static function reachable(string $requestPath, array $locations): bool
    {
        if (isset($locations['exact'][$requestPath])) {
            return true;
        }
        foreach ($locations['static'] as $prefix) {
            if (str_starts_with($requestPath, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function withoutComments(string $conf): string
    {
        return preg_replace('~#.*$~m', '', $conf);
    }

    /** @return string[] what is wrong with how $conf serves $files (paths relative to app/) */
    public static function nginxServingViolations(array $files, string $conf): array
    {
        $locations = self::nginxLocations($conf);
        $conf = self::withoutComments($conf);
        $bad = [];
        if (!preg_match('~^\s*location\s+/\s*\{\s*return\s+404;\s*\}~m', $conf)) {
            $bad[] = 'no default "location / { return 404; }"';
        }
        if (preg_match_all('~^\s*location\s+(\~\*?\s+\S+)~m', $conf, $m)) {
            foreach ($m[1] as $regex) {
                $bad[] = "regex location: $regex";
            }
        }
        if (preg_match('~fastcgi_split_path_info|PATH_INFO~', $conf, $m)) {
            $bad[] = "PATH_INFO: $m[0]";
        }
        foreach ($files as $rel) {
            $served = in_array($rel, self::SERVED, true);
            foreach (self::SERVED_PREFIXES as $p) {
                $served = $served || str_starts_with($rel, $p);
            }
            $reachable = self::reachable('/' . $rel, $locations);
            if ($served !== $reachable) {
                $bad[] = ($served ? 'served but unreachable: ' : 'reachable but not meant to be served: ') . $rel;
            }
            $runsPhp = str_contains($locations['exact']['/' . $rel] ?? '', 'fastcgi_pass');
            if ($reachable && str_ends_with($rel, '.php') && !$runsPhp) {
                $bad[] = "PHP source would be served: $rel";
            }
        }
        return $bad;
    }

    public function testEveryAppFileIsEitherServedOnPurposeOrUnreachable(): void
    {
        $conf = self::read('docker/nginx.conf');
        $this->assertSame([], self::nginxServingViolations(self::files(FTR_APP_DIR), $conf), 'A file in app/ that must be served needs a location in docker/nginx.conf and an entry in SERVED here; any other file must match no location (and gets a check in tests/container/smoke.sh).');
        // No PATH_INFO: an internal script with a suffix (/config.php/x) or a served one (/index.php/x) matches no location.
        $locations = self::nginxLocations($conf);
        foreach (['/config.php/x', '/cleancache.php/x', '/custom_config.php/x', '/index.php/x', '/makefulltextfeed.php/x'] as $pathInfo) {
            $this->assertFalse(self::reachable($pathInfo, $locations), "PATH_INFO variant must reach no location in docker/nginx.conf: $pathInfo");
        }
    }

    public function testServedFileLintReportsSeededViolations(): void
    {
        $conf = "location / { return 404; }\nlocation = /index.php { fastcgi_pass php; }\nlocation = /config.php {\n}\n"
            . "location ^~ /libraries/ { }\nlocation ^~ /css/ { }\nlocation ^~ /nested/ {\n    location = /nested/extract.php { fastcgi_pass php; }\n    return 404;\n}\n";
        $this->assertSame([
            'reachable but not meant to be served: config.php',
            'PHP source would be served: config.php',
            'served but unreachable: extract.php',
            'reachable but not meant to be served: libraries/x.php',
            'PHP source would be served: libraries/x.php',
        ], self::nginxServingViolations(['nested/helper.php', 'config.php', 'css/a.css', 'extract.php', 'helper.php', 'index.php', 'libraries/x.php'], $conf));
        $this->assertSame([
            'no default "location / { return 404; }"',
            'regex location: ~ \.php$',
            'PATH_INFO: fastcgi_split_path_info',
        ], self::nginxServingViolations([], "location ~ \\.php$ {\n    fastcgi_split_path_info ^(.+\\.php)(/.*)$;\n}\n"));
    }

    public function testWebUiHasAContentSecurityPolicyAndNoInlineScripts(): void
    {
        $html = self::read('app/index.php');
        $this->assertStringContainsString("Content-Security-Policy: default-src 'self'; script-src 'self';", $html);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)|\son\w+=/i', $html);
    }

    // ---------------------------------------------------------------- 4. vendored libraries are documented

    /** @return string[] entries of app/libraries (file names without .php) that the doc does not mention */
    public static function undocumentedLibraries(array $entries, string $doc): array
    {
        $missing = [];
        foreach ($entries as $entry) {
            $name = preg_replace('~\.php$~', '', $entry);
            if (stripos($doc, $name) === false) {
                $missing[] = $entry;
            }
        }
        return $missing;
    }

    public function testEveryLibraryIsListedInLibrariesDoc(): void
    {
        $entries = array_values(array_diff(scandir(FTR_APP_DIR . '/libraries'), ['.', '..']));
        $this->assertSame([], self::undocumentedLibraries($entries, self::read('docs/LIBRARIES.md')), 'When you add or change a library in app/libraries, update docs/LIBRARIES.md (version, source, licence).');
    }

    public function testLibraryLintReportsSeededViolation(): void
    {
        $this->assertSame(['newlib', 'Other.php'], self::undocumentedLibraries(['simplepie', 'newlib', 'Other.php'], 'simplepie 1.9'));
    }

    // ---------------------------------------------------------------- 5. what goes into the image

    private const IMAGE_INPUTS = ['app', 'docker', 'Dockerfile', '.dockerignore'];

    /** @return string[] top-level entries that are neither an image input nor in .dockerignore */
    public static function unlistedTopLevel(array $entries, string $dockerignore): array
    {
        $ignored = array_map(static fn($l) => trim($l, "/ \t"), preg_split('~\n~', $dockerignore));
        return array_values(array_filter($entries, static fn($e) => !in_array($e, self::IMAGE_INPUTS, true) && !in_array($e, $ignored, true)));
    }

    public function testEveryTopLevelEntryIsAnImageInputOrDockerignored(): void
    {
        $entries = array_values(array_diff(scandir(self::root()), ['.', '..']));
        $this->assertSame([], self::unlistedTopLevel($entries, self::read('.dockerignore')), 'A new top-level file that the image does not need goes in .dockerignore.');
    }

    public function testDockerignoreLintReportsSeededViolation(): void
    {
        $this->assertSame(['NOTES.md'], self::unlistedTopLevel(['app', 'NOTES.md', 'docs'], "docs\n.git\n"));
    }

    // ---------------------------------------------------------------- 6. Dockerfile layer caching

    /**
     * The slow stages must not read repository files (one edit would rebuild them), by COPY, ADD or a bind
     * mount of the build context, and repository files in the final stage must come after the runtime is
     * copied in as one layer.
     *
     * @return string[]
     */
    public static function dockerfileCachingViolations(string $dockerfile): array
    {
        $stages = [];
        $current = null;
        // One line per instruction: a RUN's flags may follow a line continuation.
        foreach (explode("\n", str_replace("\\\n", ' ', $dockerfile)) as $line) {
            if (preg_match('~^FROM\s+(--platform=(\S+)\s+)?\S+(\s+AS\s+(\S+))?~i', $line, $m)) {
                $current = $m[4] ?? '(final)';
                $stages[$current] = ['platform' => $m[2] ?? '', 'steps' => []];
            } elseif ($current !== null && preg_match('~^(COPY|ADD|RUN)\b(.*)~i', $line, $m)) {
                $stages[$current]['steps'][] = [strtoupper($m[1]), $m[2]];
            }
        }
        $bad = [];
        $hostCopy = static fn($s) => in_array($s[0], ['COPY', 'ADD'], true) && !preg_match('~--from=~', $s[1]);
        // RUN --mount of the build context: type bind (the default) without from=. Cache, tmpfs, secret and ssh
        // mounts, and bind mounts of another stage or image, are fine.
        $contextMount = static function (array $s): bool {
            preg_match_all('~--mount=(\S+)~', $s[0] === 'RUN' ? $s[1] : '', $mounts);
            foreach ($mounts[1] as $mount) {
                $opts = [];
                foreach (explode(',', $mount) as $opt) {
                    [$key, $value] = array_pad(explode('=', $opt, 2), 2, '');
                    $opts[strtolower($key)] = $value;
                }
                if (($opts['type'] ?? 'bind') === 'bind' && !isset($opts['from'])) {
                    return true;
                }
            }
            return false;
        };
        foreach (['php-target', 'php-build', 'runtime-os'] as $slow) {
            foreach ($stages[$slow]['steps'] ?? [] as $s) {
                if ($hostCopy($s)) {
                    $bad[] = "stage $slow copies a repository file:" . $s[1];
                } elseif ($contextMount($s)) {
                    $bad[] = "stage $slow mounts the build context:" . $s[1];
                }
            }
        }
        if (($stages['php-build']['platform'] ?? '') !== '$BUILDPLATFORM') {
            $bad[] = 'php-build must run on $BUILDPLATFORM (cross-compile, not emulation)';
        }
        $final = $stages['(final)']['steps'] ?? [];
        $flatten = array_search(true, array_map(static fn($s) => $s[0] === 'COPY' && preg_match('~--from=runtime-os\s+/\s+/~', $s[1]) === 1, $final), true);
        if ($flatten === false) {
            $bad[] = 'final stage does not copy runtime-os as one layer (COPY --from=runtime-os / /)';
        } else {
            foreach ($final as $i => $s) {
                if ($i < $flatten && $hostCopy($s)) {
                    $bad[] = 'final stage copies a repository file before the runtime layer:' . $s[1];
                }
            }
        }
        $fetch = $stages['sources-fetch']['steps'] ?? [];
        $firstRun = array_search('RUN', array_column($fetch, 0), true);
        foreach ($fetch as $i => $s) {
            if ($firstRun !== false && $i < $firstRun && $hostCopy($s) && preg_match('~Dockerfile|sources-README~', $s[1])) {
                $bad[] = 'sources-fetch copies a file that does not change the download before the download:' . $s[1];
            }
        }
        return $bad;
    }

    public function testDockerfileKeepsSlowStagesCacheable(): void
    {
        $this->assertSame([], self::dockerfileCachingViolations(self::read('Dockerfile')), 'See "Layer caching" in docs/RELEASING.md.');
    }

    public function testDockerfileLintReportsSeededViolations(): void
    {
        $df = "FROM php AS php-build\nCOPY app/x /x\nFROM php AS sources-fetch\nCOPY Dockerfile /d\nRUN download\nFROM scratch\nCOPY docker/php.ini /etc/php.ini\nCOPY --from=runtime-os / /\n";
        $this->assertSame([
            'stage php-build copies a repository file: app/x /x',
            'php-build must run on $BUILDPLATFORM (cross-compile, not emulation)',
            'final stage copies a repository file before the runtime layer: docker/php.ini /etc/php.ini',
            'sources-fetch copies a file that does not change the download before the download: Dockerfile /d',
        ], self::dockerfileCachingViolations($df));

        $df = "FROM --platform=\$BUILDPLATFORM php AS php-build\nRUN --mount=type=bind,source=docker,target=/d make\n"
            . "FROM php AS runtime-os\nRUN \\\n    --mount=target=/x,source=app make\n"
            . "RUN --mount=type=cache,target=/var/cache/apt --mount=from=php-build,source=/out,target=/o make\n"
            . "FROM scratch\nCOPY --from=runtime-os / /\n";
        $this->assertSame([
            'stage php-build mounts the build context: --mount=type=bind,source=docker,target=/d make',
            'stage runtime-os mounts the build context:      --mount=target=/x,source=app make',
        ], self::dockerfileCachingViolations($df));
    }

    // ---------------------------------------------------------------- 7. new code stays simple and typed

    /** The most decisions (if, loop, case, catch, ?:, &&, ||, ...) plus one that a function, or a script outside its functions, may have. */
    private const MAX_COMPLEXITY = 10;

    /** Older code over the limit, with its complexity now. Lower a number when the code gets simpler; never add or raise one. */
    private const COMPLEX = [
        'config.php (script)' => 12,
        'index.php (script)' => 15,
        'libraries/FileCache.php FileCache::sweep' => 19,
        'libraries/HtmlSanitizer.php HtmlSanitizer::safeCopy' => 14,
        'libraries/HtmlSanitizer.php HtmlSanitizer::toHtml' => 12,
        'libraries/HtmlToText.php HtmlToText::element' => 22,
        'libraries/HtmlToText.php HtmlToText::flush' => 13,
        'libraries/JsonLd.php JsonLd::extract' => 23,
        'libraries/JsonLd.php JsonLd::names' => 14,
        'libraries/SafeHttpUrl.php SafeHttpUrl::isPublicIp' => 21,
        'libraries/SafeHttpUrl.php SafeHttpUrl::resolve' => 26,
        'libraries/SafeHttpUrl.php SafeHttpUrl::resolvePublicIps' => 16,
        'libraries/Srcset.php Srcset::filter' => 13,
        'libraries/Srcset.php Srcset::parse' => 17,
        'libraries/content-extractor/ContentExtractor.php ContentExtractor::findMarkedElements' => 32,
        'libraries/content-extractor/ContentExtractor.php ContentExtractor::process' => 176,
        'libraries/content-extractor/SiteConfig.php SiteConfig::build' => 23,
        'libraries/content-extractor/SiteConfig.php SiteConfig::build_from_array' => 15,
        'libraries/humble-http-agent/HumbleHttpAgent.php HumbleHttpAgent::__construct' => 12,
        'libraries/humble-http-agent/HumbleHttpAgent.php HumbleHttpAgent::fetchAllOnce' => 36,
        'libraries/humble-http-agent/HumbleHttpAgent.php HumbleHttpAgent::get' => 18,
        'libraries/humble-http-agent/HumbleHttpAgent.php HumbleHttpAgent::parseMetaRefresh' => 12,
        'libraries/readability/Readability.php Readability::cleanConditionally' => 43,
        'libraries/readability/Readability.php Readability::grabArticle' => 57,
        'libraries/readability/Readability.php Readability::initializeNode' => 20,
        'libraries/readability/Readability.php Readability::prepArticle' => 16,
        'makefulltextfeed.php (script)' => 320,
        'makefulltextfeed.php get_self_query' => 14,
        'makefulltextfeed.php get_single_page' => 25,
        'makefulltextfeed.php get_trusted_base_url' => 18,
    ];

    /** Older files without declare(strict_types=1). Never add one. */
    private const NOT_STRICT = [
        'cleancache.php',
        'config.php',
        'extract.php',
        'index.php',
        'libraries/DisableSimplePieSanitize.php',
        'libraries/FileCache.php',
        'libraries/HostList.php',
        'libraries/HtmlSanitizer.php',
        'libraries/HtmlToText.php',
        'libraries/JsonLd.php',
        'libraries/SafeHttpUrl.php',
        'libraries/Srcset.php',
        'libraries/content-extractor/ContentExtractor.php',
        'libraries/content-extractor/SiteConfig.php',
        'libraries/humble-http-agent/HumbleHttpAgent.php',
        'libraries/humble-http-agent/HumbleHttpAgentDummy.php',
        'libraries/readability/Readability.php',
        'makefulltextfeed.php',
    ];

    /** Errors that tests/phpstan-baseline.neon ignores, by file. Lower a number when it gets smaller; never add or raise one. */
    private const PHPSTAN_BASELINE = [
        'cleancache.php' => 13,
        'config.php' => 58,
        'index.php' => 28,
        'libraries/DisableSimplePieSanitize.php' => 3,
        'libraries/FileCache.php' => 6,
        'libraries/HostList.php' => 15,
        'libraries/HtmlSanitizer.php' => 10,
        'libraries/HtmlToText.php' => 105,
        'libraries/JsonLd.php' => 39,
        'libraries/SafeHttpUrl.php' => 60,
        'libraries/Srcset.php' => 26,
        'libraries/content-extractor/ContentExtractor.php' => 434,
        'libraries/content-extractor/SiteConfig.php' => 165,
        'libraries/humble-http-agent/HumbleHttpAgent.php' => 254,
        'libraries/humble-http-agent/HumbleHttpAgentDummy.php' => 19,
        'libraries/readability/Readability.php' => 294,
        'makefulltextfeed.php' => 807,
    ];

    /** @return string[] the application's own PHP files, relative to app/ */
    private static function ownPhpFiles(): array
    {
        return array_values(array_filter(self::files(FTR_APP_DIR), static fn($f) => str_ends_with($f, '.php')
            && !preg_match('~^libraries/(simplepie|language-detect)/|^cache/|^site_config/~', $f)));
    }

    /** @return Stmt[] */
    private static function statements(string $php): array
    {
        return (new PhpParser\ParserFactory())->createForHostVersion()->parse($php) ?? [];
    }

    /** @return array<string, int> complexity of each function in $php over the limit, and of "(script)", the code outside them */
    public static function complexFunctions(string $php): array
    {
        $script = [];
        $declarations = [];
        foreach (self::statements($php) as $statement) {
            foreach ($statement instanceof Stmt\Namespace_ ? $statement->stmts : [$statement] as $inner) {
                if ($inner instanceof Stmt\ClassLike || $inner instanceof Stmt\Function_) {
                    $declarations[] = $inner;
                } else {
                    $script[] = $inner;
                }
            }
        }
        $declarations[] = new Stmt\Function_('(script)', ['stmts' => $script]);
        $complex = [];
        foreach ((new Calculator())->calculateForAbstractSyntaxTree($declarations) as $function) {
            if ($function->cyclomaticComplexity() > self::MAX_COMPLEXITY) {
                $complex[$function->name()] = $function->cyclomaticComplexity();
            }
        }
        return $complex;
    }

    public function testFunctionsStaySimple(): void
    {
        $complex = [];
        foreach (self::ownPhpFiles() as $file) {
            foreach (self::complexFunctions(self::read('app/' . $file)) as $name => $complexity) {
                $complex["$file $name"] = $complexity;
            }
        }
        ksort($complex);
        $this->assertSame(self::COMPLEX, $complex, 'Split a function over the limit, or return early. If you made older code simpler, lower its number in COMPLEX.');
    }

    public function testNoFileShowsErrorsOrLiftsTheTimeLimit(): void
    {
        foreach (self::ownPhpFiles() as $file) {
            $this->assertDoesNotMatchRegularExpression('~ini_set\s*\(\s*[\'"]display_errors[\'"]\s*,\s*[\'"]?(1|on|true)|set_time_limit\s*\(~i', self::read('app/' . $file), $file);
        }
    }

    public function testComplexityLintReportsSeededViolations(): void
    {
        $ifs = str_repeat('if ($a) { $b = 1; } ', self::MAX_COMPLEXITY);
        $this->assertSame(
            ['K::many' => 11, 'many' => 11, '(script)' => 11],
            self::complexFunctions("<?php class K { function many(\$a) { $ifs } function few(\$a) { if (\$a) {} } } function many(\$a) { $ifs } $ifs")
        );
        $this->assertSame(['(script)' => 11], self::complexFunctions("<?php namespace N; $ifs"));
    }

    /** @return bool whether $php starts with declare(strict_types=1) */
    public static function isStrict(string $php): bool
    {
        $first = self::statements($php)[0] ?? null;
        if (!$first instanceof Stmt\Declare_) {
            return false;
        }
        $value = $first->declares[0]->value;
        return $first->declares[0]->key->toLowerString() === 'strict_types' && $value instanceof PhpParser\Node\Scalar\Int_ && $value->value === 1;
    }

    public function testNewFilesDeclareStrictTypes(): void
    {
        $loose = array_values(array_filter(self::ownPhpFiles(), static fn($f) => !self::isStrict(self::read('app/' . $f))));
        $this->assertSame(self::NOT_STRICT, $loose, 'A new PHP file starts with declare(strict_types=1). If an older one now does, remove it from NOT_STRICT.');
    }

    public function testStrictTypesLintReportsSeededViolations(): void
    {
        $this->assertTrue(self::isStrict("<?php\n// note\n/* more */\ndeclare(strict_types=1);\n"));
        $this->assertFalse(self::isStrict("<?php\n\$x = 'declare(strict_types=1);';"));
        $this->assertTrue(self::isStrict("<?php\ndeclare (strict_types = 1);"));
        $this->assertFalse(self::isStrict("<?php\ndeclare(strict_types=0);"));
        $this->assertFalse(self::isStrict("<?php\n// note\n/*\ndeclare(strict_types=1);\n*/\n"));
    }

    /** @return array<string, int> how many errors a PHPStan baseline ignores in each file; an entry of another form counts as "?" */
    public static function baselineErrors(string $neon): array
    {
        $errors = [];
        foreach (array_slice(preg_split('~^\t\t-$~m', $neon), 1) as $entry) {
            $known = preg_match('~^\t\t\tcount: (\d+)\n\t\t\tpath: \.\./app/(\S+)$~m', $entry, $m) === 1;
            [$file, $count] = $known ? [$m[2], (int)$m[1]] : ['?', 1];
            $errors[$file] = ($errors[$file] ?? 0) + $count;
        }
        ksort($errors);
        return $errors;
    }

    public function testPhpstanBaselineOnlyShrinks(): void
    {
        $this->assertSame(self::PHPSTAN_BASELINE, self::baselineErrors(self::read('tests/phpstan-baseline.neon')), 'Fix new PHPStan errors instead of adding them to the baseline. If it got smaller, lower PHPSTAN_BASELINE.');
    }

    public function testBaselineLintCountsErrors(): void
    {
        $entry = static fn(string $file, string $count) => "\t\t-\n\t\t\tmessage: '#x#'\n\t\t\tidentifier: y\n$count\t\t\tpath: ../app/$file\n\n";
        $this->assertSame(['?' => 1, 'a.php' => 5, 'b.php' => 1], self::baselineErrors("parameters:\n\tignoreErrors:\n"
            . $entry('b.php', "\t\t\tcount: 1\n") . $entry('a.php', "\t\t\tcount: 2\n") . $entry('a.php', "\t\t\tcount: 3\n") . $entry('a.php', '')));
    }

    // ---------------------------------------------------------------- 8. facts that must agree

    public function testSourceLinksAndReleaseNotesAgreeWithTheBuild(): void
    {
        $label = self::read('Dockerfile');
        $this->assertSame(1, preg_match('~ARG IMAGE_SOURCE="(https://github\.com/[^"]+)"~', $label, $m), 'IMAGE_SOURCE in the Dockerfile');
        $this->assertStringContainsString($m[1], self::read('app/index.php'), 'The web UI must link to the repository named in IMAGE_SOURCE (AGPL section 13).');
        $this->assertSame(1, preg_match('~variable "VERSION" \{\s*default = "([^"]+)"~', self::read('docker-bake.hcl'), $v), 'VERSION in docker-bake.hcl');
        $this->assertMatchesRegularExpression('~^' . preg_quote($v[1], '~') . ' \(\d{4}-\d{2}-\d{2}\)$~m', self::read('app/changelog.txt'), 'app/changelog.txt (the AGPL 5(a) modification notice) needs a dated entry for ' . $v[1]);
    }

    /** A tag that the release workflow does not listen to publishes nothing, and says nothing. */
    public function testVersionIsYearMonthNumberAndItsTagStartsTheReleaseWorkflow(): void
    {
        $this->assertSame(1, preg_match('~variable "VERSION" \{\s*default = "([^"]+)"~', self::read('docker-bake.hcl'), $v), 'VERSION in docker-bake.hcl');
        $this->assertMatchesRegularExpression('~^20\d\d\.([1-9]|1[0-2])\.[1-9]\d*$~D', $v[1], 'VERSION is YYYY.M.N (docs/RELEASING.md, "Version numbers")');
        $this->assertSame(1, preg_match("~^    tags: \['([^']+)'\]~m", self::read('.github/workflows/release.yml'), $t), 'the tag filter in release.yml');
        // In a GitHub filter, "." is literal, and "[0-9]" and "+" mean what they mean in a regular expression.
        $this->assertMatchesRegularExpression('~^' . str_replace('.', '\.', $t[1]) . '$~D', $v[1], 'release.yml must start for the tag of VERSION');
    }

    /** docs/INVESTIGATION.md records the repository before hardening; its hash is pinned so that nobody edits it to match the current state. */
    public function testInvestigationRecordIsFrozen(): void
    {
        $this->assertSame(
            'cdea53c6399a9a94de03a5262cdf51380c58a3984e81e1d85271005622badbfc',
            hash('sha256', self::read('docs/INVESTIGATION.md')),
            'docs/INVESTIGATION.md is a historical record. Do not edit it to match the current state.'
        );
    }
}
