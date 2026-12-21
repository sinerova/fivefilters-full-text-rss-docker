# Configuration

Settings live in `docker/custom_config.php`, which the image copies to `custom_config.php` and which overrides the defaults in `app/config.php`. Environment variables are set in `compose.yml`.

## Environment variables

| Variable | Default | Purpose |
| --- | --- | --- |
| `FTR_ADMIN_PASSWORD` | empty | Admin password. **Empty disables the admin area.** Use a long random value. |

Any scalar option can also be set from the environment as `ftr_<option>` (for example `ftr_max_entries: 5`). The host and URL lists accept comma-separated values:

| Environment variable | Meaning |
| --- | --- |
| `ftr_allowed_hosts` | Only these hosts (and their subdomains) are accepted, for feed URLs and for item URLs inside feeds. Example: `example.com,example.org`. Empty means any public host. |
| `ftr_blocked_urls` | URLs containing any of these strings are refused (ignored when `allowed_hosts` is set). |
| `ftr_allowed_urls` | Deprecated substring version of `allowed_hosts`. `http://evil.net/?example.com` passes an `example.com` entry here, so prefer `allowed_hosts`. |
| `ftr_default_parser` | `html5php` (default) or `libxml`. |

These restrictions are about which sites the service will fetch for people who can already reach it. They do not replace the reverse proxy and authentication recommended in [Security](HARDENING.md).

## Shipped security settings

| Option | Shipped value | Meaning |
| --- | --- | --- |
| `debug` | `'admin'` | Debug output is only shown to a logged-in admin. |
| `user_submitted_config` | `false` | Users cannot supply their own site rules via the URL. |
| `xss_filter` | `true` | Scripts and event-handler attributes are removed from every response. See [Limitations](HARDENING.md#limitations) before changing it. |

Behaviour from the upstream `config.php` (caching, rate limits, allowed/blocked hosts) can be changed in `custom_config.php`.

## Request parameters

The web UI's *Request and Response* tab describes the standard parameters (`url`, `max`, `links`, `format` and others). These were added in upstream 3.9:

| Parameter | Effect |
| --- | --- |
| `content=text` | Extracted content as plain text, wrapped at 70 characters. `content=text80` wraps at 80. Any width from 20 to 500 works (`content=text100`). In RSS the text is HTML-escaped (`&` becomes `&amp;`, `<` becomes `&lt;`) because an RSS description is HTML and readers render it; line breaks show only in readers that keep them. With `format=json` the text is raw. |
| `content=0` | Leave the content out. |
| `images=0` | Remove images (`img`, `picture`, `figure`, `figcaption`). |
| `content=1`, `content=html5` | Accepted and ignored. HTML output is always HTML5. |

Site rule files also accept `skip_json_ld: yes`. By default the title, author and date are read from JSON-LD Article data when the rules and page markup do not provide them. How this fork's behaviour compares with upstream 3.9 to 3.9.13 is listed line by line in [PARITY.md](PARITY.md).

Example requests: [calls.http](calls.http).

## Limits and timeouts

- `max=` limits the number of items in a feed. It is capped by `max_entries` (25) in `custom_config.php`, and `default_entries` is 10. Raise these there if you need more, knowing that each item costs one or more outbound fetches.
- Multipage articles stop after `max_multipage` (10) pages.
- Each download, of a feed or an article, has a 15-second timeout (`http_timeout`).
- All the fetches for one request share a wall-clock budget, `max_wall_time` (50 seconds): once it is spent, fetches in progress are aborted and no new ones start.
- A transfer slower than `http_low_speed_limit` (1024 bytes per second) for `http_low_speed_time` (10 seconds) is aborted.
- Responses larger than 10 MiB are aborted.

## Cache

Results are cached on disk, in the `cache` volume. The cache is disposable: delete the volume to clear it. `apc` and `smart_cache` are on in the shipped config, but APCu is not installed in the image, so both switch themselves off at runtime.

- An entry is the response as it was sent, kept for `cache_time` (120 minutes). Under PHP-FPM it is written after the response has been sent, so writing it does not delay the reader.
- If not one article page could be fetched, the entry is kept for 5 minutes only, as the site may be back soon. `Cache-Control` and `Expires` tell clients how long an entry is still kept.
- Entries are spread over 16 subdirectories per level, `cache_directory_level` levels deep (1; 0 to 8).
- About one write in `cache_cleanup` (100) also deletes expired entries, interrupted writes and entries in the format of earlier images. With `cache_cleanup` set to 0 nothing deletes them: `cleancache.php` is not served, and it refuses to run under that name.
- A cached result is served without looking up the host of its URL, so also while DNS fails.

## Volumes and paths

| Container path | Writable | Purpose |
| --- | --- | --- |
| `/var/www/html/cache` | yes (volume `rss-cache`) | RSS and content cache |
| `/var/www/html/site_config/custom` | yes (bind mount `./custom`) | Your own site rules |
| everything else | no (`read_only: true`, root-owned) | Application code and bundled rules |
| `/tmp` | tmpfs | Runtime state (nginx and PHP-FPM pid file, socket, temporary files) |
