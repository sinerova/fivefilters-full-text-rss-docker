<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
     * transports SafeHttpUrl pins (RollingCurl, HumbleHttpAgent) and vendored library code the application
     * does not reach. A new entry here needs the same review as a new transport.
     */
    private const NETWORK_ALLOWLIST = [
        'libraries/humble-http-agent/RollingCurl.php' => ['curl_init', 'curl_multi_init', 'curl_exec', 'curl_multi_exec'],
        // Not reachable: makefulltextfeed.php registers SimplePie_HumbleHttpAgent in place of \SimplePie\File.
        'libraries/simplepie/src/File.php' => ['curl_init', 'curl_exec', 'fsockopen', 'file_get_contents'],
        'libraries/humble-http-agent/HumbleHttpAgent.php' => ['curl_multi_init'],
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

    /** @return string[] */
    public static function optionNames(string $config): array
    {
        preg_match_all('~^\s*\$options->(\w+)\s*(?:\[[^\]]*\]\s*)?=~m', $config, $m);
        return array_values(array_unique($m[1]));
    }

    public function testEveryShippedOptionHasADefaultInAppConfig(): void
    {
        $missing = array_diff(self::optionNames(self::read('docker/custom_config.php')), self::optionNames(self::read('app/config.php')));
        $this->assertSame([], array_values($missing), 'A new option needs its default in app/config.php as well as the shipped value in docker/custom_config.php (an older custom_config.php must keep working).');
    }

    public function testOptionLintReportsSeededViolation(): void
    {
        $shipped = "\$options->a = 1;\n\$options->brand_new = 2;\n";
        $default = "\$options->a = 1;\n";
        $this->assertSame(['brand_new'], array_values(array_diff(self::optionNames($shipped), self::optionNames($default))));
    }

    /** Options that app/config.php defines and docker/custom_config.php deliberately leaves at the default. */
    private const NOT_SHIPPED = ['blocked_message', 'favour_effective_url'];

    public function testEveryOptionInAppConfigHasAShippedValue(): void
    {
        $missing = array_diff(
            self::optionNames(self::read('app/config.php')),
            self::optionNames(self::read('docker/custom_config.php')),
            self::NOT_SHIPPED
        );
        $this->assertSame([], array_values($missing), 'A new option needs its shipped value in docker/custom_config.php (the image copies it over config.php), or an entry in NOT_SHIPPED here if the default is the shipped value.');
    }

    public function testShippedValueLintReportsSeededViolation(): void
    {
        $this->assertSame(['brand_new'], array_values(array_diff(self::optionNames("\$options->a = 1;\n\$options->brand_new = 2;\n"), self::optionNames("\$options->a = 1;\n"))));
    }

    // ---------------------------------------------------------------- 3. files that must not be served

    /** Files meant to be fetched over HTTP. Everything else under app/ must be denied by docker/ftr-site.conf. */
    private const SERVED = [
        'index.php', 'makefulltextfeed.php', 'extract.php', 'robots.txt', 'license.txt', 'LICENSE-Apache-2.0.txt',
        'admin/index.php', 'admin/login.php', 'admin/edit-pattern.php',
    ];
    private const SERVED_PREFIXES = ['css/', 'js/', 'images/', 'admin/codemirror/'];

    /** @return string[] request paths ("/x") of the conf's LocationMatch patterns, as PCRE */
    public static function deniedPatterns(string $conf): array
    {
        preg_match_all('~<LocationMatch\s+"([^"]+)">~', $conf, $m);
        return array_map(static fn($p) => '~' . str_replace('~', '\~', $p) . '~', $m[1]);
    }

    /** @return string[] files under app/ that are neither served on purpose nor denied */
    public static function exposedFiles(array $files, array $patterns): array
    {
        $exposed = [];
        foreach ($files as $rel) {
            $served = in_array($rel, self::SERVED, true);
            foreach (self::SERVED_PREFIXES as $p) {
                $served = $served || str_starts_with($rel, $p);
            }
            $denied = false;
            foreach ($patterns as $re) {
                $denied = $denied || preg_match($re, '/' . $rel) === 1;
            }
            if ($served === $denied) {
                $exposed[] = ($served ? 'served but denied: ' : 'neither served nor denied: ') . $rel;
            }
        }
        return $exposed;
    }

    public function testEveryAppFileIsEitherServedOnPurposeOrDenied(): void
    {
        $patterns = self::deniedPatterns(self::read('docker/ftr-site.conf'));
        $this->assertNotEmpty($patterns);
        $this->assertSame([], self::exposedFiles(self::files(FTR_APP_DIR), $patterns), 'A file in app/ that must not be served needs a rule in the LocationMatch of docker/ftr-site.conf (and a check in tests/container/smoke.sh). One that must be served goes in SERVED here.');
        // Internal PHP files must also match when PATH_INFO is appended (e.g. /config.php/x).
        foreach (['/config.php/x', '/cleancache.php/x', '/custom_config.php/x', '/admin/require_login.php/x', '/admin/session_csrf.php/x', '/admin/template.php/x', '/admin/update.php/x'] as $pathInfo) {
            $denied = false;
            foreach ($patterns as $re) {
                $denied = $denied || preg_match($re, $pathInfo) === 1;
            }
            $this->assertTrue($denied, "PATH_INFO variant must be denied by docker/ftr-site.conf: $pathInfo");
        }
    }

    public function testServedFileLintReportsSeededViolations(): void
    {
        $conf = '<LocationMatch "^/(cache|libraries)(/|$)"> <LocationMatch "^/(config)\.php$">';
        $out = self::exposedFiles(['index.php', 'config.php', 'helper.php', 'libraries/x.php', 'index.php.bak'], self::deniedPatterns($conf));
        $this->assertSame(['neither served nor denied: helper.php', 'neither served nor denied: index.php.bak'], $out);
        $this->assertSame(['served but denied: index.php'], self::exposedFiles(['index.php'], self::deniedPatterns('<LocationMatch "^/index\.php$">')));
    }

    // ---------------------------------------------------------------- 4. vendored libraries are documented

    /** Directory names in app/libraries that LIBRARIES.md names differently. */
    private const LIBRARY_ALIASES = ['html5php' => 'masterminds/html5'];

    /** @return string[] entries of app/libraries (file names without .php) that the doc does not mention */
    public static function undocumentedLibraries(array $entries, string $doc): array
    {
        $missing = [];
        foreach ($entries as $entry) {
            $name = self::LIBRARY_ALIASES[$entry] ?? preg_replace('~\.php$~', '', $entry);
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
     * The slow stages must not read repository files (one edit would rebuild them), and repository files in
     * the final stage must come after the runtime is copied in as one layer.
     *
     * @return string[]
     */
    public static function dockerfileCachingViolations(string $dockerfile): array
    {
        $stages = [];
        $current = null;
        foreach (explode("\n", $dockerfile) as $line) {
            if (preg_match('~^FROM\s+(--platform=(\S+)\s+)?\S+(\s+AS\s+(\S+))?~i', $line, $m)) {
                $current = $m[4] ?? '(final)';
                $stages[$current] = ['platform' => $m[2] ?? '', 'steps' => []];
            } elseif ($current !== null && preg_match('~^(COPY|ADD|RUN)\b(.*)~i', $line, $m)) {
                $stages[$current]['steps'][] = [strtoupper($m[1]), $m[2]];
            }
        }
        $bad = [];
        $hostCopy = static fn($s) => in_array($s[0], ['COPY', 'ADD'], true) && !preg_match('~--from=~', $s[1]);
        foreach (['php-target', 'php-build', 'runtime-os'] as $slow) {
            foreach ($stages[$slow]['steps'] ?? [] as $s) {
                if ($hostCopy($s)) {
                    $bad[] = "stage $slow copies a repository file:" . $s[1];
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
    }

    // ---------------------------------------------------------------- 7. facts that must agree

    public function testSourceLinksAndReleaseNotesAgreeWithTheBuild(): void
    {
        $label = self::read('Dockerfile');
        $this->assertSame(1, preg_match('~ARG IMAGE_SOURCE="(https://github\.com/[^"]+)"~', $label, $m), 'IMAGE_SOURCE in the Dockerfile');
        $this->assertStringContainsString($m[1], self::read('app/index.php'), 'The web UI must link to the repository named in IMAGE_SOURCE (AGPL section 13).');
        $this->assertSame(1, preg_match('~variable "VERSION" \{\s*default = "([^"]+)"~', self::read('docker-bake.hcl'), $v), 'VERSION in docker-bake.hcl');
        $this->assertMatchesRegularExpression('~^' . preg_quote($v[1], '~') . ' \(\d{4}-\d{2}-\d{2}\)$~m', self::read('app/changelog.txt'), 'app/changelog.txt (the AGPL 5(a) modification notice) needs a dated entry for ' . $v[1]);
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
