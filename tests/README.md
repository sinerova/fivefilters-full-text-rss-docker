# Tests

PHPUnit suite plus a container smoke test. Nothing connects to the internet: feeds and pages come from a local fixture server on `127.0.0.1:8082`, which `SafeHttpUrl::$testAllowedHosts` allows only during tests.

## PHPUnit

```sh
cd tests
composer install
php parallel.php
```

`parallel.php` starts the fixture server and runs the suite in as many processes as there are processors (`FTR_TEST_JOBS=N` for another number). It fails if any test that PHPUnit lists did not run exactly once. PHPUnit options after it go to every process. To run a few tests, use PHPUnit itself, with a fixture server that can answer while another request waits:

```sh
PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8082 -t fixtures fixtures/router.php &
vendor/bin/phpunit --filter HttpFetchGuardTest
```

Run it on the PHP version of the image, and with mbstring (PHPUnit and the application need it; the stock `php:8.6-cli` image has none). The built image has it, so run the suite there, from the repository root, after `composer install` (with `--ignore-platform-reqs` if composer runs on another PHP):

```sh
docker run --rm --user root --entrypoint php -v "$PWD:/repo" ftr:test /repo/tests/parallel.php
```

PHPUnit tests the `app/` of the repository, mounted at `/repo`, not the copy in the image. So a change to `app/` or `tests/` needs no build: use the published image (`ghcr.io/sinerova/fivefilters-full-text-rss:latest`) in place of `ftr:test`. Build the image when the `Dockerfile` or `docker/` changes, or for the smoke test. A build without a cache compiles PHP, which takes minutes. With `--build-arg PHP_CCACHE=1`, the next compile of the same PHP version takes seconds (`docs/RELEASING.md`, "Layer caching"), so use it for every local build.

With Podman, build once, in Docker's format: `podman build --format docker --build-arg PHP_CCACHE=1 -t ftr:test .`. Podman's default format drops the `HEALTHCHECK`, and a second build in the other format shares no layers with the first, so it compiles PHP again.

- `unit/`: no network. Covers the SSRF guard, the html5 parser, the disk cache (`FileCacheTest.php`: entry format, expiry, damaged entries, permissions, cleanup of old formats) and the feed writer (`FeedWriterTest.php`: RSS 2.0 structure, escaping, repeated elements, JSON shape), and the 3.9 parity code: `HostList`, `Srcset`, `JsonLd`, `HtmlToText`, meta refresh parsing and the shipped fingerprints.
- **Repository conventions** (`unit/RepoConventionsTest.php`) are rules that tests enforce instead of prose: outbound HTTP only through `SafeHttpUrl`, files in `app/` are served on purpose or reach no location in `docker/nginx.conf`, libraries are listed in `docs/LIBRARIES.md`, top-level files are image inputs or in `.dockerignore`, Dockerfile layer caching (the slow stages copy or mount nothing from the build context), the source links and changelog agree with the build, and `docs/INVESTIGATION.md` is unchanged. Each rule has a second test with a seeded violation, so a rule that cannot fail is caught. In `integration/FeedOutputTest.php`, `testEveryRequestParameterIsClassified` and `testCachedResponseIsNeverServedForDifferentParameters` make a new request parameter either part of the cache id or explicitly exempt.
- `integration/`: runs `makefulltextfeed.php` in a child PHP process against the fixtures. Covers RSS 2.0 and JSON output, the XSS default, the shipped configuration, fetch limits, the SSRF guard on real transfers (`HttpFetchGuardTest.php`: redirects, including ones a browser resolves to another host, and the check of the connected address), and the 3.9 parity features end to end (`content=text`, `images=0`, srcset, JSON-LD, `allowed_hosts`). Tests that need the fixture server skip if it is not running. A test class must also pass on its own and in any part, because `parallel.php` splits the classes here into groups.
- **Gates for replacing the parser, extractor or sanitizer.** `integration/XssSanitizerCorpusTest.php` sends each vector in `fixtures/xss-vectors.php` (script, event handlers, encoded `javascript:` URLs, srcset, SVG and MathML, comments, raw-text elements, forms, `<base>`, `<meta>`, embedded content, DOM clobbering, mutation XSS) through the endpoint twice: as a feed description it falls back to, and inside an extracted article. It reads the output with PHP's HTML5 parser, as a feed reader's browser would, and fails on any element outside its allowlist (so anything active, SVG or MathML), comment, event handler, `style` or `ping` attribute, URL with a scheme other than http(s) (and mailto for links), or output that changes when parsed again. `integration/ParityFixturesTest.php` checks what is extracted from the `/parity/` pages in `fixtures/router.php`: character sets declared only in a `<meta>`, tables, lazy-loaded images, `<picture>`, footnotes, multipage articles and deep nesting. Both check the parsed result, not its serialization, so they hold for any implementation. New integration tests use the `EndpointHarness` trait.
- **Diagnostics are failures.** The integration harness runs the endpoint with `error_reporting=E_ALL` and fails any test that logs a PHP warning, notice, deprecation or fatal error, and `phpunit.xml.dist` fails on deprecations. The shipped `php.ini` hides deprecations in production, so this is where they show up.
- The harness empties the staged app's `cache/` before every test (the shipped config caches results), so tests do not see each other's output.

Set `FTR_FIXTURE_PORT` to use a different port, as CI does.

## Static analysis

[PHPStan](https://phpstan.org) checks `app/`, without the third-party libraries, at its strictest level (`phpstan.neon`). The image's PHP has no phar, which PHPStan needs, so run it in the Composer image, after `composer install`, from the repository root:

```sh
docker run --rm -v "$PWD:/repo:ro" --entrypoint php composer:2.11.4 -d memory_limit=2G /repo/tests/vendor/bin/phpstan analyse -c /repo/tests/phpstan.neon
```

- It also reports loose comparisons and `empty()` (strict rules), methods and constants that nothing uses, cURL outside `HttpClient` and `Transfer`, and functions such as `eval()` and `unserialize()`.
- To ignore one error, add `@phpstan-ignore <identifier> (reason)`. PHPStan refuses it without a reason.
- `RepoConventionsTest.php` also limits the complexity of a function to 10 and makes every file declare strict types. The few functions over the limit are listed there with their number, which may only go down.

## CI

`.github/workflows/ci.yml` runs on every push to `master` and every pull request: it builds the image, runs PHPStan, the PHPUnit suite in it with `--fail-on-skipped`, the smoke test and a Trivy scan, and when the build files changed, builds the source image and checks it. Every week it scans the published `:latest` image.

## Benchmark

```sh
docker run --rm --user root --entrypoint php -v "$PWD:/repo" ftr:test /repo/tests/bench.php
```

Runs `makefulltextfeed.php` on a feed of 25 generated article pages (about 1.4 MB of HTML, the same on every run) served from a local PHP server, with caching off and the default parameters. Prints the median request time, the peak memory and the time of each stage (feed, fetch, extract, sanitize, ...), which it reads from the endpoint's `&debug` messages. `--runs=N` sets the number of runs and `--json` prints the result as JSON. It uses only the endpoint, so it compares any two versions of the application on the same PHP.

## Container smoke test

```sh
docker build -t ftr:test .
tests/container/smoke.sh ftr:test
```

Checks the built image: non-root nginx and PHP-FPM, read-only root, health check, endpoints, the nginx allowlist (every other path is a 404 that never shows PHP source), headers and compression, `disable_functions` in PHP-FPM, environment variables reaching PHP-FPM, and that the container stops cleanly on SIGTERM and exits when PHP-FPM dies.

## Source image check

```sh
IMAGE=ftr-local VERSION=test docker buildx bake --load amd64 amd64-sources
tests/container/sources-check.sh ftr-local:test ftr-local:test-source linux/amd64
```

Checks that a source image holds the complete source code of the binaries in its image:

- every file matches `SHA256SUMS`
- every installed Debian package has its source package, with each file the `.dsc` lists and its checksum
- the PHP archive is the version the image runs, and contains each shared extension it loads
- the image contains no compiled binary that is neither from a Debian package nor from PHP's build

Run it for both platforms before a release. For images published before 2026-11-30, which have no `SOURCE-CODE.txt`, set `REQUIRE_DIRECTIONS=0`.

## Not covered

A live FreshRSS instance is not part of the automated suite. FreshRSS compatibility was checked manually.

## Licence

The test suite (everything in `tests/` except `vendor/`, which Composer installs) is licensed under the GNU AGPL v3 or later, like the application. The text is in the root `LICENSE`.