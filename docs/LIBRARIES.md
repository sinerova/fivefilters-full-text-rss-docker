# Bundled library review

Reviewed 2026-11-19. Sources are web advisories and the library repositories; no
automated dependency scanner covers these (they are vendored, not installed by Composer).

| Library | Bundled version | Source | Licence | Advisories found | Status |
|---|---|---|---|---|---|
| SimplePie | 1.9.0 (without `library/`, the deprecated underscore class names and `SIMPLEPIE_*` constants, removed 2026-12-02; `autoloader.php` carries a dated note; `src/IRI.php` no longer uses null as an array offset, a PHP 8.5 deprecation, 2026-12-02, also with a dated note) | github.com/simplepie/simplepie | BSD-3-Clause; `src/HTTP/Response.php` is MIT (PHP-FIG). Texts in `LICENSES/`, copied from upstream tag 1.9.0 (the file headers carry SPDX tags only) | CVE-2026-111234 (file:// read via redirects or autodiscovery, reported for versions <= 1.9.0). Advisories: NVD, VulnCheck, GHSA-9fwh-fc64-58p8. | Not reachable here: the application fetches the feed and gives SimplePie its text (`set_raw_data()`), so SimplePie never fetches. `FeedOutputTest::testFeedParserNeverFetches` checks that `src/File.php`, which opens connections and files, is not loaded. Fixed version: **not verified**. |
| Text_LanguageDetect | SVN 2012 | pear.php.net (github.com/pear/Text_LanguageDetect) | BSD, code and data (`lang.dat`, `unicode_blocks.dat`); bundled text is the 3-clause wording (see below) | None found | Unverified. `unserialize()` on the read-only `lang.dat` model is restricted with `allowed_classes => false` (2026-12-08). |
| Readability (PHP port) | 1.7.1 port | FiveFilters | Apache-2.0 (`Readability.php` header; text in `app/LICENSE-Apache-2.0.txt`). Changes made in this fork are listed with dates in the header of `Readability.php` | None found | Unverified. The algorithm of the old upstream code, rewritten with types for PHP's `Dom\` classes (2027-01-01). Output passes through the XSS filter (`HtmlSanitizer.php`). |

## Code written for this fork (not vendored)

These files in `app/libraries/` are original code (AGPL-3.0, like the rest of the application). They have no third-party dependencies beyond the libraries above. All are covered by unit tests in `tests/unit/`.

Each class is in the file of its name in `app/libraries/`.

| File | Purpose |
|---|---|
| `Service.php` | Answers a request: cached result, or a new one |
| `Request.php` | What a request asks for, as types. `Refused.php` ends it with a message |
| `Channel.php` | The feed, or the page, that the request names. SimplePie parses it, and never fetches |
| `FeedBuilder.php` | Makes the full-text feed of a channel |
| `Pages.php` | Fetches the page of an item, with its single-page view and its next pages |
| `ContentExtractor.php`, `Article.php` | Extracts the article from a page (from FiveFilters' ContentExtractor 1.4, rewritten 2027-01-01) |
| `SiteConfigs.php`, `SiteConfig.php`, `XPaths.php` | Site rules: looked up and merged, parsed, evaluated (from FiveFilters' SiteConfig 1.1, rewritten 2027-01-01) |
| `ArticleContent.php` | The article's HTML, made ready for the feed |
| `ItemWriter.php`, `FeedItem.php`, `FeedWriter.php` | RSS 2.0 and JSON output. Every value is escaped, and characters that XML does not allow are replaced |
| `SelfLink.php` | The address of the feed, with an access key as its number and a hash |
| `HttpClient.php`, `Transfer.php`, `Response.php` | Fetches in parallel and follows redirects (from FiveFilters' Humble HTTP Agent 1.8, rewritten 2027-01-01) |
| `SafeHttpUrl.php` | SSRF guard and address pinning. See [HARDENING.md](HARDENING.md#outbound-requests) |
| `UrlPolicy.php`, `HostList.php` | `allowed_hosts`, `allowed_urls` and `blocked_urls`. Hosts match exactly or as a subdomain, never as a substring |
| `HtmlSanitizer.php` | HTML parsing and serialization with PHP's HTML5 parser (`Dom\HTMLDocument`), and the XSS filter: an allowlist of elements, attributes and URL schemes |
| `HtmlToText.php` | `&content=text`: only text, alt text and link targets |
| `Urls.php`, `Srcset.php` | Addresses in pages, made absolute |
| `JsonLd.php` | Title, author and date from JSON-LD. Script count, bytes, depth and entity count are capped |
| `LanguageGuess.php` | `&lang=2` and `3`, with Text_LanguageDetect |
| `Charset.php` | The character set of pages and feeds |
| `FileCache.php` | Disk cache. An entry is a header line and the output. Nothing read from the writable cache volume is unserialized |
| `Debug.php` | `&debug` |

## Removed libraries

On 2027-01-01 mibe/FeedWriter v1.1.2 (RSS output, GPL-3.0), Rolling Curl (Apache-2.0), jQuery 1.7.2 (MIT), Bootstrap 2.0.3
(Apache-2.0) and CodeMirror 2.x (MIT) were removed. `FeedWriter.php` writes RSS itself, `HttpClient.php` uses curl_multi
directly, and the web page is plain HTML.

On 2026-12-10 masterminds/html5 2.12.0 (HTML5 parser and serializer) and htmLawed 1.2.15 (XSS filter)
were removed, with `readability/JSLikeHTMLElement.php`. PHP's own `Dom\HTMLDocument` (since PHP 8.4)
parses and serializes HTML5, and `HtmlSanitizer.php` filters it.

The same day Zend_Cache from Zend Framework 1 (2012–2015 code, end of life, BSD-3) was removed.
`FileCache.php` replaces it. Zend_Cache kept its metadata as `unserialize()`d files on the writable cache
volume; FileCache reads nothing that way.

## Change made during this review

The HTTP client previously included legacy `pecl_http` (`METHOD_REQUEST_POOL`) and
`file_get_contents` (`METHOD_FILE_GET_CONTENTS`) transports that could not pin resolved
IP addresses against DNS rebinding. Both are removed: only curl_multi is used, with
`SafeHttpUrl::resolve()` and `CURLOPT_RESOLVE` dual-stack pinning on every hop.

## Not verified

- No machine-readable scan (OSV, Composer audit) of the vendored code was run.
- Advisory pages were read through search and fetch results. I could not confirm the fix
  version for CVE-2026-111234.

## Text_LanguageDetect licence

Checked against upstream on 2026-11-29. Details and sources are in `app/libraries/language-detect/NOTICE.md`.

- Licence: BSD. Upstream's references disagree on the wording:
  - `LanguageDetect.php` links `debian.org/misc/bsd.license`, which now redirects to OSI's 3-Clause BSD page.
  - The other files and PEAR's `package.xml` link `opensource.org/licenses/bsd-license.php`, which now shows the 2-Clause text.
  - Upstream `composer.json` declares `BSD-2-Clause`.
  - The upstream repository has no LICENSE file.
- The bundled `LICENSE-BSD-3-Clause.txt` is the 3-clause text with the copyright lines from the file headers (Nicholas Pisarro 2005-2006, Christian Weiske 2011). Its conditions include all of the 2-clause ones, so keeping it meets either reading.
- Data: `package.xml` lists `lang.dat` and `unicode_blocks.dat` in the BSD-licensed package. Both are byte-identical to upstream and to Full-Text RSS 3.8. `lang.dat` holds only 3-character frequency rankings (300 for each of 52 languages) and Unicode block counts. The upstream README says the author does not recall where the training text came from.
