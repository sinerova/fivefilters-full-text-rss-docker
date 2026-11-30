# Full-Text RSS (FiveFilters) - hardened Docker image

A containerized [Full-Text RSS](https://www.fivefilters.org/full-text-rss/) service. It extracts full article text for single pages and turns feeds into full-text feeds that FreshRSS and other readers can subscribe to.

> [!IMPORTANT]
> This is a maintained fork of the discontinued `heussd/fivefilters-full-text-rss-docker` image. The old PHP 5 image is no longer supported and should not be used. See [Migration](#migration).
>
> **Internet exposure:** this service fetches arbitrary URLs on behalf of its users. It has SSRF protections, but it has not been independently audited. Do not expose it to the internet without a reverse proxy that adds authentication or rate limits. See [Security](#security).

## What it includes

- Article extraction: `/extract.php?url=...` (JSON)
- Feed conversion: `/makefulltextfeed.php?url=...` (RSS 2.0)
- Web UI at `/` and an optional admin area at `/admin/`
- Site-specific extraction rules from [fivefilters/ftr-site-config](https://github.com/fivefilters/ftr-site-config) (CC0), pinned to a commit
- Custom site rules in `./custom` (mounted at `site_config/custom`)
- On-disk RSS cache in a Docker volume
- PHP 8.4 on Apache, with the `tidy` extension

## Licence

This repository has several parts, and each has its own licence. The image carries no OCI `licenses` label, because it mixes several licences.

| Part | Licence | Where |
| --- | --- | --- |
| Full-Text RSS application (fork of FiveFilters v3.8) | **GNU AGPL v3 or later** | `app/` (see [`app/license.txt`](app/license.txt); the same text is in the root [`LICENSE`](LICENSE)) |
| Shipped settings, `docker/custom_config.php` | **GNU AGPL v3 or later** (it is a modified copy of `app/config.php`) | `docker/` |
| Documentation and tests (`docs/`, `tests/`, `Readme.md`, `AGENTS.md`), except the two files in the next row | **GNU AGPL v3 or later** (root [`LICENSE`](LICENSE)) | `docs/`, `tests/`, repository root |
| Docker wrapper files (`Dockerfile`, `compose.yml`, `docker-bake.hcl`, the rest of `docker/`), and `docs/calls.http` and `docs/webui.png` from the original repository | **MIT** ([`LICENSE-MIT`](LICENSE-MIT)) | repository root, `docker/`, `docs/` |
| Site rules (`fivefilters/ftr-site-config`, pinned commit) | CC0 1.0, per upstream | fetched at build time |
| Bundled libraries | Each keeps its own licence | `app/libraries/*/`, `app/css/`, `app/js/`, `app/admin/codemirror/` |

Notes:

- The root [`LICENSE`](LICENSE) is the GNU AGPL v3. It covers the application, the shipped settings, and the documentation and tests. The MIT licence (Fraunhofer FKIE 2017) in [`LICENSE-MIT`](LICENSE-MIT) covers the Docker wrapper files and the two files from the original repository only. Neither file changes the licence of a bundled component.
- If you run a modified version of the AGPL application for other users over a network, AGPL section 13 requires you to offer them the source of your modified version. The web UI links to this repository; if you modify the code, change those links in `app/index.php` to point to your own source.
- Bundled components:
  - FeedWriter (`app/libraries/feedwriter/upstream/`): GPL-3.0-or-later, mibe/FeedWriter v1.1.2 (`COPYING`, `NOTICE.md`).
  - Zend Framework 1, Cache only (`app/libraries/Zend/`): New BSD (`LICENSE.txt`).
  - SimplePie 1.9.0 (`app/libraries/simplepie/`): BSD-3-Clause, and MIT for `src/HTTP/Response.php` (PHP-FIG). Texts in `LICENSES/`, as shipped upstream.
  - htmLawed 1.2.15.1 (`app/libraries/htmLawed/`): LGPL-3 / GPL-2+ dual licence (`LICENSE-LGPL3`, `LICENSE-GPL2`).
  - html5php (`app/libraries/html5php/`): MIT, with html5lib portions (`LICENSE.txt`).
  - Apache-2.0 components: Readability (`app/libraries/readability/Readability.php`), Rolling Curl (`app/libraries/humble-http-agent/RollingCurl.php`) and Bootstrap 2.0.3 (`app/css/`, `app/js/`). Licence text: [`app/LICENSE-Apache-2.0.txt`](app/LICENSE-Apache-2.0.txt). Files changed in this fork say so in their header.
  - CodeMirror 2.31/2.32 (`app/admin/codemirror/`): MIT (`LICENSE`).
  - Text_LanguageDetect (`app/libraries/language-detect/`), code and data (`lang.dat`, `unicode_blocks.dat`): BSD (`LICENSE-BSD-3-Clause.txt`). Upstream's references point to both the 2-clause and the 3-clause wording, and the bundled 3-clause text meets either. The training text behind `lang.dat` is of unknown origin; the file holds only 3-character frequency statistics. See `NOTICE.md` there.
  - jQuery 1.7.2 (`app/js/jquery.min.js`): MIT. The file keeps its copyright header, which is what jQuery's licence asks for.
  - See `docs/LIBRARIES.md` for versions and sources.
- The image also contains PHP and Debian packages from the `php:8.4-apache` base image. PHP is built from source there and is under the PHP License 3.01; the Zend Engine, TSRM and the libraries PHP bundles have their own licences. Their texts are kept in `/usr/local/share/doc/php/` in the image. Each Debian package's licence is in `/usr/share/doc/<package>/copyright`.

This project is not affiliated with fivefilters.org.
## Quick start

```sh
docker compose up -d --build
```

The service definition is in [compose.yml](compose.yml).

### Default compose config

This is the default `compose.yml` shipped in this repository. To pull the published image instead of building it, delete the `build: .` line and keep `image:`.

```yaml
services:
  fullfeedrss:
    build: .
    # Override IMAGE to publish under a different registry path.
    image: "${IMAGE:-ghcr.io/sinerova/fivefilters-full-text-rss}:latest"
    cpus: 1.0
    mem_limit: 1G
    pids_limit: 128
    restart: unless-stopped
    read_only: true
    tmpfs:
      - /tmp:size=64m,mode=1777,noexec,nosuid,nodev
      - /run/apache2:size=16m,mode=1777,noexec,nosuid,nodev
      - /var/lock/apache2:size=16m,mode=1777,noexec,nosuid,nodev
    security_opt:
      - no-new-privileges:true
    cap_drop:
      - ALL
    environment:
      # Leave empty to disable the admin section (default).
      # Set to a long random value to enable it.
      - FTR_ADMIN_PASSWORD=${FTR_ADMIN_PASSWORD:-}
    volumes:
      - "rss-cache:/var/www/html/cache"
      - "./custom:/var/www/html/site_config/custom"
    # Bound to loopback by default; place behind an authenticating/rate-limiting reverse proxy for network exposure.
    ports:
      - "127.0.0.1:8080:8080"
    networks:
      - ftr
volumes:
  rss-cache:
networks:
  ftr:
    name: ftrnet
```

The web UI is then at <http://localhost:8080>.

Example calls:

```text
http://localhost:8080/extract.php?url=https://example.org/article.html
http://localhost:8080/makefulltextfeed.php?url=https://example.org/feed.xml&max=10
```

See [docs/calls.http](docs/calls.http) for more examples.

## Building

Build locally:

```sh
docker build -t ftr:local .
```

Build the multi-arch release with buildx (linux/amd64 and linux/arm64):

```sh
docker buildx bake
```

Platform status:

- `linux/amd64` and `linux/arm64`: built, published, and working.
- `linux/arm/v7`: not built or published.

The base image and the site-rules commit are pinned in the `Dockerfile` (`PHP_IMAGE`, `SITE_CONFIG_COMMIT`). Override them with `--build-arg` if needed.

## Configuration

Settings live in `docker/custom_config.php` (copied into the image as `custom_config.php`). Set environment variables in `compose.yml`.

| Variable | Default | Purpose |
| --- | --- | --- |
| `FTR_ADMIN_PASSWORD` | empty | Admin password. **Empty disables the admin area.** Use a long random value. |

Config values in `custom_config.php` that matter for security:

| Option | Shipped value | Meaning |
| --- | --- | --- |
| `debug` | `'admin'` | Debug output is only shown to a logged-in admin. |
| `user_submitted_config` | `false` | Users cannot supply their own site rules via the URL. |
| `xss_filter` | `true` | Scripts and event-handler attributes are removed from every response. See [Limitations](#limitations) before changing it. |

Behaviour from the upstream `config.php` (caching, rate limits, allowed/blocked hosts) can be changed in `custom_config.php`.

Any scalar option can also be set from the environment as `ftr_<option>` (for example `ftr_max_entries: 5`). The host and URL lists accept comma-separated values:

| Environment variable | Meaning |
| --- | --- |
| `ftr_allowed_hosts` | Only these hosts (and their subdomains) are accepted, for feed URLs and for item URLs inside feeds. Example: `example.com,example.org`. Empty means any public host. |
| `ftr_blocked_urls` | URLs containing any of these strings are refused (ignored when `allowed_hosts` is set). |
| `ftr_allowed_urls` | Deprecated substring version of `allowed_hosts`. `http://evil.net/?example.com` passes an `example.com` entry here, so prefer `allowed_hosts`. |
| `ftr_default_parser` | `html5php` (default) or `libxml`. |

These restrictions are about which sites the service will fetch for people who can already reach it. They do not replace the reverse proxy and authentication recommended in [Security](#security).

### Request parameters added in upstream 3.9

| Parameter | Effect |
| --- | --- |
| `content=text` | Extracted content as plain text, wrapped at 70 characters. `content=text80` wraps at 80. Any width from 20 to 500 works (`content=text100`). In RSS the text is HTML-escaped (`&` becomes `&amp;`, `<` becomes `&lt;`) because an RSS description is HTML and readers render it; line breaks show only in readers that keep them. With `format=json` the text is raw. |
| `content=0` | Leave the content out. |
| `images=0` | Remove images (`img`, `picture`, `figure`, `figcaption`). |
| `content=1`, `content=html5` | Accepted and ignored. HTML output is always HTML5. |

Site rule files also accept `skip_json_ld: yes`. By default the title, author and date are read from JSON-LD Article data when the rules and page markup do not provide them. How this fork's behaviour compares with upstream 3.9 to 3.9.13 is listed line by line in [docs/PARITY.md](docs/PARITY.md).

`apc` and `smart_cache` are on in the shipped config, but APCu is not installed in the image, so both switch themselves off at runtime. Results are cached on disk (`cache` volume).

## Volumes and paths

| Container path | Writable | Purpose |
| --- | --- | --- |
| `/var/www/html/cache` | yes (volume `rss-cache`) | RSS and content cache |
| `/var/www/html/site_config/custom` | yes (bind mount `./custom`) | Your own site rules |
| everything else | no (`read_only: true`, root-owned) | Application code and bundled rules |
| `/tmp`, `/run/apache2`, `/var/lock/apache2` | tmpfs | Runtime state |

## FreshRSS setup

The steps below work with `freshrss/freshrss:edge`.

1. Put both containers on one user-defined Docker network, so FreshRSS can resolve the feed service by name:
   ```sh
   docker network create <network>
   docker network connect <network> <feed-container>
   docker network connect <network> <freshrss-container>
   ```
2. On the FreshRSS container, allow it to reach the feed service. FreshRSS blocks private addresses (including Docker network addresses) by default. Add only this service and port:
   ```sh
   -e INTERNAL_HOST_ALLOWLIST=<feed-container>:8080
   ```
   Use your feed container's name and port. Do not use `*` or a whole subnet; both disable FreshRSS's SSRF checks.
3. In FreshRSS, add a new feed using `http://<feed-container>:8080/makefulltextfeed.php?url=<feed-url>`. Use the container name, not `127.0.0.1` (that is the FreshRSS container itself).
4. `max=` limits the number of items. It is capped by `max_entries` (25) in `custom_config.php` (`default_entries` is 10). Raise these there if you need more, knowing that each item costs one or more outbound fetches.

Blocked targets return HTTP 400 with the message `This URL cannot be fetched`. FreshRSS shows that as a feed error. This is expected for private or metadata addresses.

Feed downloads have a 20-second timeout, and each article fetch has a 15-second timeout.

## Security

Outbound requests (the target URL, feed item links and redirects) go through `app/libraries/SafeHttpUrl.php`:

- Only `http` and `https` are allowed. No credentials in URLs. Ports limited to 80, 443, 8080 and 8443.
- Host names are resolved once, and every resolved address must be public. Loopback, private (RFC 1918), link-local (including `169.254.169.254` cloud metadata), CGNAT, multicast, reserved, IPv6 ULA and link-local, and IPv4-mapped/NAT64/6to4 forms of these are refused.
- The connection is pinned to the checked address (`CURLOPT_RESOLVE`), which blocks DNS rebinding.
- Every redirect hop is checked again before it is followed.
- TLS certificates are verified.
- A response larger than 10 MiB is aborted.
- Timeouts: 15 s per request by default.

Other hardening:

- Apache runs as `www-data` on port 8080 inside the container (no root process). Web access to `/cache` and `/site_config` is denied, and helper files (`cleancache.php`, `libraries/`, changelogs, `*.pp`, config files) are not served.
- Admin login and logout are POST-only with a CSRF token. Login compares credentials with `hash_equals` and regenerates the session. Sessions use `HttpOnly`, `SameSite=Lax`, strict mode, and the `Secure` flag only when HTTPS is genuinely in use.
- Forwarded headers (`X-Forwarded-Proto` and similar) are trusted only when `trust_forwarded_headers` is set. `public_url` is the canonical base URL when set.
- JSONP output is disabled by default (`allow_jsonp = false`).
- Debug output is limited to admins.
- PHP `display_errors` is off. Errors go to the container log.
- Response size, redirect, multipage, and entry limits apply (see Configuration). Fetch concurrency is capped by `max_parallel_requests`.
- The container runs with a read-only root filesystem, `cap_drop: ALL`, `no-new-privileges`, and CPU, memory, and PID limits in `compose.yml`.
- The compose file binds the port to `127.0.0.1` by default. Rate limiting is not built in; add it at your reverse proxy.
- A health check probes `/robots.txt` on port 8080.

### Limitations

- **The guard checks addresses at request time.** A malicious site that changes DNS between our check and our connection is blocked by pinning, but if the resolver returns no public address the request is refused. Targets that fail the guard return `400 This URL cannot be fetched`. The message is generic and does not say which check failed or what the host resolves to. URLs blocked by `blocked_urls` return `403`.
- **XSS filtering is on by default** (`xss_filter = true`), using htmLawed 1.2.15.1 in safe mode. Scripts, event handlers and `javascript:` links are removed. Setting it to `'user'` or `false` returns the upstream markup, and feed readers that render descriptions as HTML can then run inline handlers. Only do that for a consumer that filters HTML itself.
- **Feed encoding:** titles are encoded once and UTF-8 is preserved (verified by tests).
- **Bundled libraries:** SimplePie 1.9.0, htmLawed 1.2.15 and html5php 2.12.0 (fixes GHSA-6c7p-58mg-f5jv and GHSA-pj59-fvjc-74pp). SimplePie is affected by CVE-2026-111234 (`file://` read via redirects or autodiscovery links, reported for versions up to 1.9.0). Whether this deployment is exploitable has not been verified, and the fixed version has not been verified. See `docs/LIBRARIES.md`. Readability, Zend Cache and LanguageDetect are old upstream code with no advisories found, but unverified. See `docs/LIBRARIES.md` for versions, sources, licences and what could not be verified.
- **Not audited.** Treat this as a hardened hobby-grade service, not a hardened production one.

### Scanning

The image's Debian OS packages were scanned with Trivy 0.76 (`--severity HIGH,CRITICAL --ignore-unfixed`): 0 findings on the `amd64` image. Without `--ignore-unfixed`, an earlier scan of the same base found many HIGH findings with no fixed version available (for example in util-linux, openssl and sqlite) and one CRITICAL libxml2 finding (CVE-2026-6653) that the scan did not show as fixed. Those are residual risks that rebuilding does not remove. Trivy does not check the bundled PHP libraries. Scan again before each release.

## Updating

1. Base image: pick a new `php:8.4-apache` build, look up its digest (`docker buildx imagetools inspect php:8.4-apache`), and update `PHP_IMAGE` in the `Dockerfile`.
2. Site rules: pick a commit of `fivefilters/ftr-site-config`, verify it, and update `SITE_CONFIG_COMMIT`.
3. Run the test suite (see [Tests](#tests)) on the new image's PHP version.
4. Rebuild and scan.

## Tests

```sh
cd tests
composer install
# start the fixture server (serves on 127.0.0.1:8082):
php -S 127.0.0.1:8082 -t fixtures fixtures/router.php &
vendor/bin/phpunit
```

The tests run offline. They use `SafeHttpUrl::$testAllowedHosts` to allow the local fixture server; production code leaves this unset. The integration tests that need the fixture server skip if it is not running.

## Migration

- The old image ran on PHP 5 with `chmod 777` on the cache and rule directories and as root. The new one runs PHP 8.4 with read-only code and a non-writable web root.
- The `rss-cache` volume is now mounted at `/var/www/html/cache` (it was `/var/www/html/cache/rss`). The app writes to `cache/rss/` under that path, so existing cache data stays in use. The cache is disposable, so you can also delete the volume.
- The `./custom` bind mount is unchanged.
- The container now listens on 8080 internally. `compose.yml` publishes it as `127.0.0.1:8080` on the host (previously port 80 on all interfaces). Change the `ports:` entry if you need another binding, and put a reverse proxy with authentication in front of it before exposing it.
- Behaviour changes that FreshRSS and other readers may see:
  - JSONP is off by default. Use plain JSON or RSS.
  - `max_entries` is 25 and `default_entries` is 10 (previously 1000 and 200).
  - Multipage traversal stops after `max_multipage` (10) pages and on pagination cycles.
  - Legacy HTTP transports (pecl_http request pool, `file_get_contents`) are removed. Only cURL multi is used, with address pinning.
  - The cache key format changed, so old cache entries are not reused. The cache is disposable.
  - Admin logout is now a POST form, and login requires a CSRF token.
  - The default HTML parser is now `html5php` (upstream did the same in 3.9.5). Output can differ slightly from the libxml parser on malformed pages. To go back, set `default_parser` to `libxml` (or `ftr_default_parser: libxml`); a site rule's `parser:` line and `&parser=` still take precedence.
  - `srcset` is kept and rewritten to absolute URLs (it used to be removed when it held only relative URLs), so items carry slightly more markup.
  - `&images=0` now removes images. Before, it did nothing.
  - Cache entries from earlier builds are not reused (the cache key version changed again).
- `FTR_ADMIN_PASSWORD` is unchanged. Empty disables admin.
- Existing site rules in `custom/` are read as before.

## Changes from upstream

- Ported to PHP 8.3+ (`__autoload`, `each()`, curly-brace string offsets, `utf8_encode` deprecations addressed where they affect output).
- Replaced SimplePie 1.4.3 with 1.9.0 (BSD-3).
- Added `app/libraries/SafeHttpUrl.php` and wired it into `HumbleHttpAgent` and the feed/article entry points.
- Enabled TLS verification in `RollingCurl` (was disabled).
- Added the response size limit and the 10-MiB abort.
- Fixed PHP 8 `CurlHandle` string conversion in `RollingCurl`.
- Fixed feed title double-encoding (`&amp;amp;`) and Latin-1 output.
- Rejected explicit non-HTTP schemes (`file://`, `gopher://`) before the `http://` prefix is added.
- Admin login: `hash_equals`, session regeneration, escaped username, escaped redirect field.
- `debug` restricted to admin.
- Dockerfile rewritten: pinned base image and site-rules commit, Apache runs as `www-data`, read-only code.
- Blocked targets return 400 with a generic message instead of an empty 200.
- XSS filter on by default. htmLawed updated to 1.2.15.1, with a class wrapper for the existing call site.
- Brought in line with upstream 3.9 to 3.9.13 (plain text output, JSON-LD, `allowed_hosts`, default HTML5 parser, srcset, Substack fingerprint, and others). These are clean-room reimplementations from the public changelog; see [docs/PARITY.md](docs/PARITY.md) for each line, including what was skipped and why.
- Fixed PHP 8.2 to 8.4 deprecations, `&images=0` (it removed nothing), and missing headers on JSONP responses.
- Replaced the bundled 2008-era FeedWriter with upstream mibe/FeedWriter v1.1.2 (GPL-3.0) for RSS 2.0 output. JSON, JSONP and `simplejson` output is generated by code in this repository.
- Removed the compatibility-check page and the APC admin page. Removed an empty stray file in `custom/`.
- Hardening pass (see `docs/INVESTIGATION.md` for the pre-change threat model): feed titles and links escaped, `javascript:` links rejected, multi-IP DNS results all checked and pinned, capped gzip decompression, response, redirect, entry and multipage limits, `@set_time_limit` increases removed, FeedWriter output valid for empty title, description or link, and cache keys include output-affecting options.
- Image size: about 741 MB (uncompressed) before, about 304 MB now (`ftr:test`, amd64). Build toolchain and dev headers are purged from the runtime stage.
- Image name defaults to `ghcr.io/sinerova/fivefilters-full-text-rss` (`IMAGE`). The OCI `source` label defaults to this repository's URL and can be overridden with `--build-arg IMAGE_SOURCE=<url>`.

The full investigation and threat model are in [docs/INVESTIGATION.md](docs/INVESTIGATION.md).
