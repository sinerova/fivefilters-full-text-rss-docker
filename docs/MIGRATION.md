# Migrating from heussd/fivefilters-full-text-rss-docker

This image is a maintained fork of the discontinued `heussd/fivefilters-full-text-rss-docker` image. The old PHP 5 image is no longer supported and should not be used.

- The old image ran on PHP 5 with `chmod 777` on the cache and rule directories and as root. The new one runs PHP 8.6 with read-only code and a non-writable web root.
- The `rss-cache` volume is now mounted at `/var/www/html/cache` (it was `/var/www/html/cache/rss`). The app writes to `cache/rss/` under that path. Entries written by earlier images are not read (the format changed); the cache cleanup deletes them, or you can delete the volume, since the cache is disposable.
- The `./custom` bind mount is unchanged, and the service only reads it: add `:ro` to it in your own compose file, as in `compose.yml`.
- The container now listens on 8080 internally. `compose.yml` publishes it as `127.0.0.1:8080` on the host (previously port 80 on all interfaces). Change the `ports:` entry if you need another binding, and put a reverse proxy with authentication in front of it before exposing it.
- Behaviour changes that FreshRSS and other readers may see:
  - Removed: JSONP (`callback`), site rules in the request (`siteconfig`), the choice of the parser (`parser`), and the special treatment of `#!` addresses. The parameters are ignored. Use JSON, put site rules in `custom/`, and give the address of the page itself.
  - `max_entries` is 25 and `default_entries` is 10 (previously 1000 and 200).
  - Multipage traversal stops after `max_multipage` (10) pages and on pagination cycles.
  - Legacy HTTP transports (pecl_http request pool, `file_get_contents`) are removed. Only cURL multi is used, with address pinning.
  - The cache key format changed, so old cache entries are not reused. The cache is disposable.
  - Pages are parsed by PHP's own HTML5 parser (`Dom\HTMLDocument`) only. Output can differ slightly from the old libxml parser on malformed pages. HTML Tidy is no longer used either. `parser:` and `tidy:` lines in site rules are ignored.
  - `srcset` is kept and rewritten to absolute URLs (it used to be removed when it held only relative URLs), so items carry slightly more markup.
  - `&images=0` now removes images. Before, it did nothing.
  - Cache entries from earlier builds are not reused (the cache key version changed again, and then the cache file format).
- The admin area (`/admin/`) is removed, and `FTR_ADMIN_PASSWORD` has no effect. Edit site rules as files in `custom/` (see [Site rules](CONFIGURATION.md#site-rules)).
- Existing site rules in `custom/` are read as before.
- A `custom_config.php` of an earlier version works. Options that no longer exist (such as `user_submitted_config`, `allow_jsonp` and `default_parser`) have no effect.
- If your `custom_config.php` sets only some options, the others now have the image's defaults. Until 2026.12.1, your file replaced the image's own one, so they had the defaults of the original software: no cache, no XSS filter unless asked for, 5 items in a feed and debug output for anyone. If you want those back, set them (and `debug`, only while you need it):

  ```php
  $options->default_entries = $options->default_entries_with_key = 5;      // now 10
  $options->max_entries = $options->max_entries_with_key = 10;             // now 25
  $options->caching = false;                                               // now true
  $options->cache_time = 10;                                               // minutes; now 120
  $options->max_parallel_requests = 5;                                     // now 10
  $options->xss_filter = 'user';                                           // now true, which is safer
  ```
- A `custom_index.php` of your own still works. Of `custom_config.php` it only gets the options of this version, in `$options`: for values of your own, use a file that both include. One made from an earlier `index.php` has lost its look and its tabs, as the scripts and styles of that page are gone: make a new one from the current file.

## Changes from upstream

- Ported to PHP 8.3+ (`__autoload`, `each()`, curly-brace string offsets, `utf8_encode` deprecations addressed where they affect output).
- Replaced SimplePie 1.4.3 with 1.9.0 (BSD-3).
- Added `app/libraries/SafeHttpUrl.php` and wired it into everything that fetches.
- Enabled TLS verification (was disabled).
- Added the response size limit and the 10-MiB abort.
- Replaced Rolling Curl and CookieJar with curl_multi and libcurl's own cookies.
- Fixed feed title double-encoding (`&amp;amp;`) and Latin-1 output.
- Rejected explicit non-HTTP schemes (`file://`, `gopher://`) before the `http://` prefix is added.
- `debug` off by default.
- Dockerfile rewritten: pinned base image and site-rules commit, nginx and PHP-FPM in place of Apache, both running as `www-data`, read-only code.
- Blocked targets return 400 with a generic message instead of an empty 200.
- XSS filter on by default. htmLawed was replaced by an allowlist filter (`app/libraries/HtmlSanitizer.php`), and the bundled HTML5-PHP parser by PHP's `Dom\HTMLDocument`.
- Brought in line with upstream 3.9 to 3.9.13 (plain text output, JSON-LD, `allowed_hosts`, HTML5 parser, srcset, Substack fingerprint, and others). These are clean-room reimplementations from the public changelog; see [PARITY.md](PARITY.md) for each line, including what was skipped and why.
- Fixed PHP 8.2 to 8.4 deprecations, `&images=0` (it removed nothing).
- Replaced the bundled 2008-era FeedWriter: RSS 2.0 and JSON output is generated by code in this repository.
- Rewrote the application's own code in `app/libraries/` with types, and the web page as plain HTML without scripts. The settings of the image are the defaults in `app/config.php`.
- Removed the compatibility-check page, the APC admin page and the admin area. Removed an empty stray file in `custom/`.
- Hardening pass (see [INVESTIGATION.md](INVESTIGATION.md) for the pre-change threat model): feed titles and links escaped, `javascript:` links rejected, multi-IP DNS results all checked and pinned, capped gzip decompression, response, redirect, entry and multipage limits, `@set_time_limit` increases removed, FeedWriter output valid for empty title, description or link, and cache keys include output-affecting options.
- PHP is compiled without GNU Readline, and with no readline library at all (see [LICENSING.md](LICENSING.md#php-and-debian-packages)).
- Zend_Cache (Zend Framework 1) was replaced by a small file cache (`app/libraries/FileCache.php`) that stores the output as it was sent, so nothing read from the cache volume is unserialized. Under PHP-FPM the entry is written after the response has been sent.
- Redirects are resolved as a browser resolves them, the transfers of one request share connections and TLS sessions, and every request checks that its connection is to the checked address.
- Image size: about 741 MB (uncompressed) before, about 146 MB now (`ftr:test`, amd64). Build toolchain and dev headers are purged from the runtime stage.
- Image name defaults to `ghcr.io/sinerova/fivefilters-full-text-rss` (`IMAGE`). The OCI `source` label defaults to this repository's URL and can be overridden with `--build-arg IMAGE_SOURCE=<url>`.
