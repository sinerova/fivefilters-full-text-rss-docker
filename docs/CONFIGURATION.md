# Configuration

Every option, with its default and what it does, is in [`app/config.php`](../app/config.php). The defaults are what the image runs with. Change an option in one of two ways:

- **Environment:** `ftr_<option>` in `compose.yml`, such as `ftr_default_entries: 20`. For an option that is on or off, use `true` or `false`. Of the lists, only the three below can be set this way, separated by commas.
- **File:** mount a `custom_config.php` at `/var/www/html/custom_config.php`, readable by any user. It needs only the options you change. The environment wins over it.

```php
<?php
$options->max_entries = 50;
$options->api_keys = [1 => 'a long random key'];
```

In both, a value that an option cannot have is ignored, and a message goes to the container log. A `custom_config.php` of an earlier version works as it is. Options that no longer exist have no effect.

The start page can be replaced, too: put your own at `/var/www/html/custom_index.php`. It can be a changed copy of `index.php`, and has `$options`.

For your own code there is `custom_init.php`, also in that folder. It runs before the request is read and can change `$options`. The variables that it could use in earlier versions, such as `$url`, are gone: use `$_GET`.

## Hosts

| Option | Meaning |
| --- | --- |
| `allowed_hosts` | Only these hosts (and their subdomains) are accepted, for feed URLs, for item URLs inside feeds, and for what they redirect to. Example: `example.com,example.org`. Empty means any public host. |
| `blocked_urls` | URLs containing any of these strings are refused (ignored when `allowed_hosts` is set). |
| `allowed_urls` | Deprecated substring version of `allowed_hosts`. `http://evil.net/?example.com` passes an `example.com` entry here, so prefer `allowed_hosts`. |

These restrictions are about which sites the service will fetch for people who can already reach it. They do not replace the reverse proxy and authentication recommended in [Security](HARDENING.md).

## Security settings

| Option | Default | Meaning |
| --- | --- | --- |
| `debug` | `false` | No debug output. With `true` (`ftr_debug=true`), anyone who can reach the service can add `&debug` to a request and see each step, including the headers sent to other sites (site rules can hold cookies). Turn it on only while you need it. |
| `xss_filter` | `true` | Scripts and event-handler attributes are removed from every response. See [Limitations](HARDENING.md#limitations) before changing it. |

## Site rules

To change how a site is extracted, put a file in `./custom` named after its host, without `www.`: `example.org.txt`, or `.example.org.txt` for the hosts directly below it (`a.example.org`, not `a.b.example.org`). It is combined with the bundled rule for the same host (in `/var/www/html/site_config/standard`), and comes first. The format is described by [FiveFilters](https://help.fivefilters.org/full-text-rss/site-patterns.html). `parser:` and `tidy:` lines are ignored.

```text
title: //h1
body: //div[@id='article']
strip: //div[@class='newsletter']
```

- The service only reads the folder. The files must be readable by any user (`chmod 644`): PHP runs as UID 33.
- A change applies to the next request, without a restart. A cached result stays for up to `cache_time` (120 minutes): use another value of `&max=` to see the new one sooner.
- To see which rules match, set `ftr_debug=true` for a while and add `&debug` to the request.

## Request parameters

`makefulltextfeed.php` returns a feed, and `extract.php` one article as JSON. Only `url` is required. `extract.php` also takes them in a POST request.

| Parameter | Values | Effect |
| --- | --- | --- |
| `url` | address | A feed or a web page. `http://` can be left out, and `sec://` is short for `https://`. |
| `content` | HTML unless given | `0`: leave the content out. (`extract.php` still gives the excerpt.) `text`: plain text, wrapped at 70 characters, or at any width from 20 to 500 (`text100`). In RSS the text is HTML-escaped (`&` becomes `&amp;`, `<` becomes `&lt;`), because an RSS description is HTML and readers render it; line breaks show only in readers that keep them. In JSON it is raw. `1` and `html5` are accepted and ignored. |
| `links` | `preserve` (default), `footnotes`, `remove` | Keep links, list them at the end of the article, or keep only their text. |
| `images` | `1` (default), `0` | `0`: remove images (`img`, `picture`, `figure`, `figcaption`). |
| `lang` | `0`, `1` (default), `2`, `3` | Language of each article: none, the one the page or feed declares, a guess if they declare none, or always a guess. It is given as `dc:language`, and as `language` by `extract.php`, where the default is `2`. |
| `xss` | `1`, `0` | Only if the `xss_filter` option is `'user'`: turn the filter on or off. |
| `proxy` | `1`, `0`, a name | Only if `proxy_servers` are set: a random one, none, or the one with this name. |
| `key` | access key | For the limits of `max_entries_with_key`, or if `key_required` is set. `makefulltextfeed.php` redirects to an address with the key's number and a `hash` in its place, so that the key is not in the address you subscribe to. To make that address yourself: `&key=<number>&hash=<SHA-1 of the key followed by the URL>`. `key_redirect=0` turns the redirect off. |
| `debug` | no value, `rawhtml`, `parsedhtml` | Only if the `debug` option is on: show each step, and the page as it was received, or as the site's rules find it: parsed, after their string replacements. |

Only for `makefulltextfeed.php`:

| Parameter | Values | Effect |
| --- | --- | --- |
| `max` | number | Items in the feed. |
| `format` | `rss` (default), `json` | The form of the feed. |
| `accept` | `auto` (default), `feed`, `html` | What `url` is. With `html` a page is extracted without first trying to read it as a feed. With `feed` anything but a feed is an error, which helps if a feed address begins to show a web page. |
| `summary` | `0` (default), `1` | `1`: put an excerpt in the description, and the content in `content:encoded`. |
| `exc` | `0` (default), `1` | `1`: leave out items whose content could not be extracted. Otherwise they have a message and the feed's own description. |
| `use_extracted_title` | `0` (default), `1` | `1`: use the titles of the pages, not of the feed. |
| `use_effective_url` | `0` (default), `1` | `1`: link to the address after redirects. |

Only for `extract.php`:

| Parameter | Values | Effect |
| --- | --- | --- |
| `inputhtml` | HTML, in UTF-8 | The page, if you have it already. Nothing is fetched. `url` is still needed: site rules are looked up by its host. |

Site rule files also accept `skip_json_ld: yes`. By default the title, author and date are read from JSON-LD Article data when the rules and page markup do not provide them. How this fork's behaviour compares with upstream 3.9 to 3.9.13 is listed line by line in [PARITY.md](PARITY.md).

Example requests: [calls.http](calls.http).

## Limits and timeouts

- `max=` limits the number of items in a feed. It is capped by `max_entries` (25). Without it, a feed has `default_entries` (10) items. Raise these if you need more, knowing that each item costs one or more outbound fetches.
- Of an article with several pages, at most `max_multipage` (10) are read after the first.
- Each download, of a feed or an article, has a 15-second timeout (`http_timeout`).
- All the fetches for one request share a wall-clock budget, `max_wall_time` (50 seconds): once it is spent, fetches in progress are aborted and no new ones start.
- A transfer slower than `http_low_speed_limit` (1024 bytes per second) for `http_low_speed_time` (10 seconds) is aborted.
- Responses larger than 10 MiB are aborted.

## Cache

Results are cached on disk, in the `cache` volume. The cache is disposable: delete the volume to clear it.

- An entry is the response as it was sent, kept for `cache_time` (120 minutes). Under PHP-FPM it is written after the response has been sent, so writing it does not delay the reader.
- If not one article page could be fetched, the entry is kept for 5 minutes only, as the site may be back soon. `Cache-Control` and `Expires` tell clients how long an entry is still kept.
- Entries are spread over 16 subdirectories per level, `cache_directory_level` levels deep (1; 0 to 8).
- About one write in `cache_cleanup` (100) also deletes expired entries, interrupted writes and entries in the format of earlier images. With `cache_cleanup` set to 0 nothing deletes them.
- A cached result is served without looking up the host of its URL, so also while DNS fails.

## Volumes and paths

| Container path | Writable | Purpose |
| --- | --- | --- |
| `/var/www/html/cache` | yes (volume `rss-cache`) | RSS and content cache |
| `/var/www/html/site_config/custom` | no (bind mount `./custom`, read-only) | Your own site rules |
| everything else | no (`read_only: true`, root-owned) | Application code and bundled rules |
| `/tmp` | tmpfs | Runtime state (nginx and PHP-FPM pid file, socket, temporary files) |
