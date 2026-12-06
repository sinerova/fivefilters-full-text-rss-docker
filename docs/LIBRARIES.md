# Bundled library review

Reviewed 2026-11-19. Sources are web advisories and the library repositories; no
automated dependency scanner covers these (they are vendored, not installed by Composer).

| Library | Bundled version | Source | Licence | Advisories found | Status |
|---|---|---|---|---|---|
| masterminds/html5 | 2.12.0 (commit `15e16663…`) | github.com/Masterminds/html5-php | MIT | GHSA-6c7p-58mg-f5jv, GHSA-pj59-fvjc-74pp | Fixed by upgrade from 2.3.0. Regression tests fail on 2.3.0 and pass on 2.12.0 (`tests/unit/Html5ParserTest.php`). |
| htmLawed | 1.2.15 (file header; Packagist release 1.2.15.1) | github.com/kesar/HTMLawed tag 1.2.15.1 | LGPL-3 / GPL-2+ (`LICENSE-LGPL3`, `LICENSE-GPL2`, from the same tag). The only change from upstream is the `htmLawed` class wrapper at the end of the file, noted with its date in the file header | Drupal SA-CONTRIB-2026-314/-315 and GHSA-3h6j-9x8m-rg3g concern the Drupal module or an unsafe `elements` config | Upgraded from 1.2.4.1. Our config is `safe=1` with no `elements` override and no `tidy`. I did not confirm that the Drupal module fixes are in the library release, so this is a residual risk. |
| SimplePie | 1.9.0 (without `library/`, the deprecated underscore class names and `SIMPLEPIE_*` constants, removed 2026-12-02; `autoloader.php` carries a dated note; the unused `Cache/MySQL`, `Cache/Memcache`, `Cache/Memcached`, `Cache/Redis` and `Cache/DB` classes and their entries in `src/Cache.php` removed 2026-12-06, because the app never sets a `mysql:`, `memcache:`, `memcached:` or `redis:` cache location; `src/IRI.php` no longer uses null as an array offset, a PHP 8.5 deprecation, 2026-12-02, also with a dated note) | github.com/simplepie/simplepie | BSD-3-Clause; `src/HTTP/Response.php` is MIT (PHP-FIG). Texts in `LICENSES/`, copied from upstream tag 1.9.0 (the file headers carry SPDX tags only) | CVE-2026-111234 (file:// read via redirects or autodiscovery, reported for versions <= 1.9.0). Advisories: NVD, VulnCheck, GHSA-9fwh-fc64-58p8. | Exploitability in this deployment: **not verified**. Fixed version: **not verified**. Feeds are fetched through `SimplePie_HumbleHttpAgent`, and `tests/unit/SimplePieFileSchemeTest.php` checks that it rejects non-HTTP(S) schemes; that test does not establish exploitability either way. |
| Zend Framework 1 (Cache only) | 2012–2015 code | zf1 | BSD-3 | None found for Zend_Cache. ZF1 is end of life. | Unverified. Uses `unserialize()` on cache files that the app itself writes under the writable cache volume. Risk depends on nobody else writing to that volume. |
| Text_LanguageDetect | SVN 2012 | pear.php.net (github.com/pear/Text_LanguageDetect) | BSD, code and data (`lang.dat`, `unicode_blocks.dat`); bundled text is the 3-clause wording (see below) | None found | Unverified. `unserialize()` reads the bundled `lang.dat` model, which is read-only in the image. |
| Readability (PHP port) | 1.7.1 port | FiveFilters | Apache-2.0 (`Readability.php` header; text in `app/LICENSE-Apache-2.0.txt`). Changes made in this fork are listed with dates in the headers of `Readability.php` and `JSLikeHTMLElement.php` | None found | Unverified. Old upstream code. Outputs pass through htmLawed. |
| FeedWriter (upstream) | v1.1.2, commit `b32ed2a68e612a1f6045d00d342df6928ecfecad` (signed tag, verified by GitHub) | github.com/mibe/FeedWriter | GPL-3.0-or-later (`COPYING`) | None found | Replaces the unversioned 2008 copy. Four PHP 8.4 signature fixes are listed in `app/libraries/feedwriter/upstream/NOTICE.md`. RSS 2.0 only; JSON/JSONP output is app code. Covered by `tests/unit/FeedWriterTest.php` and `tests/integration/FeedOutputTest.php`. |
| HumbleHttpAgent, content-extractor | upstream 3.8 | FiveFilters | AGPL-3, except `humble-http-agent/RollingCurl.php` (Rolling Curl by Josh Fraser): Apache-2.0, text in `app/LICENSE-Apache-2.0.txt`, changes made in this fork listed with dates in its header | n/a (application code) | Reviewed and hardened in this fork. |
| jQuery (`app/js/jquery.min.js`) | 1.7.2 | jquery.com (bundled upstream) | MIT (copyright header kept in the file, with its link to `jquery.org/license`, as jQuery's licence asks; listed in the web UI licence tab) | Legacy 1.x branch has known client-side XSS/prototype-pollution CVEs (e.g. CVE-2015-9251, CVE-2019-11358, CVE-2020-11022/-11023) | Residual risk in web UI (`index.php` and `/admin/`); not loaded by RSS/JSON feed endpoints. |
| Bootstrap (`app/css/bootstrap.min.css`, `app/js/bootstrap-*.js`) | 2.0.3 | twitter.github.com/bootstrap (bundled upstream) | Apache-2.0 (in file headers; text in `app/LICENSE-Apache-2.0.txt`). Unmodified | Legacy 2.0.x tooltip/popover XSS advisories (e.g. CVE-2018-14040, CVE-2019-8331) when untrusted HTML is passed to `title`/`data-content` | Residual risk in web UI (`index.php` and `/admin/`); static attributes used in shipped templates. |
| CodeMirror (`app/admin/codemirror/*`) | 2.31 or 2.32 (minified, no version header; its `CodeMirror.defaults` option list matches those two tags and no other 2.x tag) | codemirror.net (bundled upstream) | MIT, © 2012 Marijn Haverbeke (`app/admin/codemirror/LICENSE`, copied from tag v2.31; identical in v2.32) | Unverified (minified legacy 2.x bundle) | Used only on authenticated `/admin/edit-pattern.php`. |

## Code written for this fork (not vendored)

These files in `app/libraries/` are original code (AGPL-3.0, like the rest of the application). They have no third-party dependencies beyond the libraries above. All are covered by unit tests in `tests/unit/`.

| File | Purpose | Notes |
|---|---|---|
| `SafeHttpUrl.php` | SSRF guard and address pinning | See `docs/INVESTIGATION.md` and the Readme. |
| `DisableSimplePieSanitize.php` | Keeps SimplePie from sanitising feed text | |
| `HostList.php` | `allowed_hosts` matching | Exact host or subdomain, never a substring. |
| `Srcset.php` | Rewrites relative `srcset` URLs to absolute | Keeps only http(s) URLs and valid descriptors. Length and count capped. |
| `JsonLd.php` | Title, author and date from JSON-LD | Pure function with no state. Script count, bytes, depth and entity count capped. Values reduced to plain text. |
| `HtmlToText.php` | `&content=text` | Emits only text nodes, alt text and absolute link targets. Depth capped. Uses the bundled HTML5-PHP parser. |

## Change made during this review

`HumbleHttpAgent` previously included legacy `pecl_http` (`METHOD_REQUEST_POOL`) and
`file_get_contents` (`METHOD_FILE_GET_CONTENTS`) transports that could not pin resolved
IP addresses against DNS rebinding. Both legacy transports are now disabled and rejected
with `InvalidArgumentException`; only `METHOD_CURL_MULTI` (with `SafeHttpUrl::resolve()`
and `CURLOPT_RESOLVE` dual-stack pinning on every hop) is permitted.

## Not verified

- No machine-readable scan (OSV, Composer audit) of the vendored code was run.
- Advisory pages were read through search and fetch results. I could not confirm fix
  versions for CVE-2026-111234 or the htmLawed Drupal-module issues in the library itself.

## Text_LanguageDetect licence

Checked against upstream on 2026-11-29. Details and sources are in `app/libraries/language-detect/NOTICE.md`.

- Licence: BSD. Upstream's references disagree on the wording:
  - `LanguageDetect.php` links `debian.org/misc/bsd.license`, which now redirects to OSI's 3-Clause BSD page.
  - The other files and PEAR's `package.xml` link `opensource.org/licenses/bsd-license.php`, which now shows the 2-Clause text.
  - Upstream `composer.json` declares `BSD-2-Clause`.
  - The upstream repository has no LICENSE file.
- The bundled `LICENSE-BSD-3-Clause.txt` is the 3-clause text with the copyright lines from the file headers (Nicholas Pisarro 2005-2006, Christian Weiske 2011). Its conditions include all of the 2-clause ones, so keeping it meets either reading.
- Data: `package.xml` lists `lang.dat` and `unicode_blocks.dat` in the BSD-licensed package. Both are byte-identical to upstream and to Full-Text RSS 3.8. `lang.dat` holds only 3-character frequency rankings (300 for each of 52 languages) and Unicode block counts. The upstream README says the author does not recall where the training text came from.
