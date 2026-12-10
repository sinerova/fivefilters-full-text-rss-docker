# Security and hardening

## Outbound requests

Outbound requests (the target URL, feed item links and redirects) go through [`app/libraries/SafeHttpUrl.php`](../app/libraries/SafeHttpUrl.php):

- Only `http` and `https` are allowed. No credentials in URLs. Ports limited to 80, 443, 8080 and 8443.
- Host names are resolved once, and every resolved address must be public. Loopback, private (RFC 1918), link-local (including `169.254.169.254` cloud metadata), CGNAT, multicast, reserved, IPv6 ULA and link-local, and IPv4-mapped/NAT64/6to4 forms of these are refused.
- The connection is pinned to the checked address (`CURLOPT_RESOLVE`), which blocks DNS rebinding.
- Every redirect hop is checked again before it is followed.
- TLS certificates are verified.
- A response larger than 10 MiB is aborted.
- Timeouts: 15 s per request by default.

## Other hardening

- nginx and PHP-FPM run as `www-data`, nginx on port 8080 inside the container (no root process), PHP-FPM on a Unix socket only that user can open. nginx serves an allowlist: the six PHP endpoints, the static assets and the licence texts. Everything else, including `/cache`, `/site_config`, `libraries/`, helper scripts, changelogs, config files and any PATH_INFO suffix, is a 404 that never reaches PHP. PHP-FPM workers cannot start processes (`disable_functions`).
- Admin login and logout are POST-only with a CSRF token. Login compares credentials with `hash_equals` and regenerates the session. Sessions use `HttpOnly`, `SameSite=Lax`, strict mode, and the `Secure` flag only when HTTPS is genuinely in use.
- Forwarded headers (`X-Forwarded-Proto` and similar) are trusted only when `trust_forwarded_headers` is set. `public_url` is the canonical base URL when set.
- JSONP output is disabled by default (`allow_jsonp = false`).
- Debug output is limited to admins.
- PHP `display_errors` is off. Errors go to the container log.
- Response size, redirect, multipage, and entry limits apply (see [Configuration](CONFIGURATION.md#limits-and-timeouts)). Fetch concurrency is capped by `max_parallel_requests`.
- The container runs with a read-only root filesystem, `cap_drop: ALL`, `no-new-privileges`, and CPU, memory, and PID limits in `compose.yml`.
- The compose file binds the port to `127.0.0.1` by default. Rate limiting is not built in; add it at your reverse proxy.
- A health check probes `/robots.txt` on port 8080.

## Limitations

- **The guard checks addresses at request time.** A malicious site that changes DNS between our check and our connection is blocked by pinning, but if the resolver returns no public address the request is refused. Targets that fail the guard return `400 This URL cannot be fetched`. The message is generic and does not say which check failed or what the host resolves to. URLs blocked by `blocked_urls` return `403`.
- **XSS filtering is on by default** (`xss_filter = true`), using the allowlist filter in `app/libraries/HtmlSanitizer.php`: only listed elements, attributes and URL schemes (http and https, and mailto for links) are kept, so scripts, styles, event handlers, embedded content, SVG, MathML and `javascript:` links are removed. Setting it to `'user'` or `false` returns the upstream markup, and feed readers that render descriptions as HTML can then run inline handlers. Only do that for a consumer that filters HTML itself.
- **Feed encoding:** titles are encoded once and UTF-8 is preserved (verified by tests).
- **Bundled libraries:** SimplePie 1.9.0. HTML is parsed and serialized by PHP's own `Dom\HTMLDocument`, so no third-party HTML parser or sanitizer is bundled. SimplePie is affected by CVE-2026-111234 (`file://` read via redirects or autodiscovery links, reported for versions up to 1.9.0). Whether this deployment is exploitable has not been verified, and the fixed version has not been verified. Readability, Zend Cache and LanguageDetect are old upstream code with no advisories found, but unverified. See [LIBRARIES.md](LIBRARIES.md) for versions, sources, licences and what could not be verified.
- **Not audited.** Treat this as a hardened hobby-grade service, not a hardened production one.

## Scanning

The image's Debian OS packages were scanned with Trivy 0.76 (`--severity HIGH,CRITICAL --ignore-unfixed`): 0 findings on the `amd64` image. Without `--ignore-unfixed`, an earlier scan of the same base found many HIGH findings with no fixed version available (for example in util-linux, openssl and sqlite) and one CRITICAL libxml2 finding (CVE-2026-6653) that the scan did not show as fixed. Those are residual risks that rebuilding does not remove. Trivy does not check the bundled PHP libraries. Scan again before each release.

The threat model from before the hardening work is in [INVESTIGATION.md](INVESTIGATION.md).
