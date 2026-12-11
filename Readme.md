<div align="center">

# Full-Text RSS

**Turn partial RSS feeds into full-text feeds, and get clean article text from any web page.**

A hardened, self-hosted Docker image of [FiveFilters Full-Text RSS](https://www.fivefilters.org/full-text-rss/), on PHP 8.6.

[![Release](https://img.shields.io/github/v/release/sinerova/fivefilters-full-text-rss-docker?label=release)](https://github.com/sinerova/fivefilters-full-text-rss-docker/releases/latest)
[![Container image](https://img.shields.io/badge/ghcr.io-fivefilters--full--text--rss-2496ED?logo=docker&logoColor=white)](https://github.com/users/sinerova/packages/container/package/fivefilters-full-text-rss)
![Platforms: amd64, arm64](https://img.shields.io/badge/platforms-amd64%20%7C%20arm64-555)
![PHP 8.6](https://img.shields.io/badge/PHP-8.6-777BB4?logo=php&logoColor=white)
[![License: AGPL v3](https://img.shields.io/badge/license-AGPL--3.0-blue)](LICENSE)

[Quick start](#quick-start) · [Usage](#usage) · [FreshRSS](#use-it-with-freshrss) · [Configuration](docs/CONFIGURATION.md) · [Security](docs/HARDENING.md) · [License](#license)

<img src="docs/screenshot.png" alt="The Full-Text RSS web UI: enter a feed or page URL, choose options, and create a full-text feed" width="760">

</div>

---

Many feeds carry only a headline and a teaser. Full-Text RSS fetches each article, extracts the main content, and serves the feed again with the full text, so you can read everything in your feed reader. This image packages it for self-hosting, with the safeguards a service that fetches URLs for other people needs.

## Features

- **Full-text feeds** from any RSS or Atom feed, for any feed reader (tested with FreshRSS).
- **Article extraction API**: the title, author, date and content of a single page, as JSON.
- **Site rules** from the community [ftr-site-config](https://github.com/fivefilters/ftr-site-config) project, pinned to a fixed commit, plus your own in `./custom`.
- **Safe URL fetching**: refuses private and cloud-metadata addresses, pins DNS, re-checks every redirect, and strips scripts from the output.
- **Locked-down container**: runs as `www-data` on a read-only filesystem with all capabilities dropped, bound to localhost by default.
- **Up to date**: PHP 8.6 on Debian 13, for `amd64` and `arm64`, with most of upstream 3.9's improvements reimplemented (plain-text output, JSON-LD metadata, host allow lists).

> [!WARNING]
> This service fetches whatever URLs it is given. It refuses private and internal addresses, but it has not been independently audited. Keep it on a private network, or put it behind a reverse proxy with authentication and rate limiting.

## Quick start

With Docker Compose:

```sh
git clone https://github.com/sinerova/fivefilters-full-text-rss-docker.git
cd fivefilters-full-text-rss-docker
docker compose up -d --build
```

To use the published image instead of building it, delete the `build: .` line from [`compose.yml`](compose.yml) first.

Or with `docker run`:

```sh
docker run -d --name fulltextrss --restart unless-stopped \
  --read-only --tmpfs /tmp \
  --cap-drop ALL --security-opt no-new-privileges \
  -p 127.0.0.1:8080:8080 -v ftr-cache:/var/www/html/cache \
  ghcr.io/sinerova/fivefilters-full-text-rss:latest
```

Then open <http://localhost:8080>.

## Usage

| Endpoint | Returns |
| --- | --- |
| `/makefulltextfeed.php?url=<feed or page>` | A full-text RSS 2.0 feed |
| `/extract.php?url=<page>` | The extracted article, as JSON |
| `/` | A web UI that builds feed URLs for you |
| `/admin/` | The admin area, off unless `FTR_ADMIN_PASSWORD` is set |

```text
http://localhost:8080/makefulltextfeed.php?url=https://example.org/feed.xml&max=10
http://localhost:8080/makefulltextfeed.php?url=https://example.org/feed.xml&content=text
http://localhost:8080/extract.php?url=https://example.org/article.html
```

All parameters: [Request parameters](docs/CONFIGURATION.md#request-parameters). More examples: [`docs/calls.http`](docs/calls.http).

## Use it with FreshRSS

1. Put FreshRSS and this container on the same Docker network: `docker network connect <network> <container>` for each.
2. FreshRSS blocks private addresses by default. Allow this one service on the FreshRSS container with `INTERNAL_HOST_ALLOWLIST=<feed-container>:8080`. Don't use `*` or a whole subnet: that turns off FreshRSS's own SSRF protection.
3. Subscribe to `http://<feed-container>:8080/makefulltextfeed.php?url=<feed-url>`. Use the container name, not `127.0.0.1`.

Feeds have 10 items by default and 25 at most. A blocked feed URL shows in FreshRSS as an error, `This URL cannot be fetched`. Tested with `freshrss/freshrss:edge`.

## Configuration

Most setups only need these environment variables:

| Variable | Default | Description |
| --- | --- | --- |
| `FTR_ADMIN_PASSWORD` | empty | Password for `/admin/`. Empty disables the admin area. Use a long random value. |
| `ftr_allowed_hosts` | empty | Comma-separated hosts (with their subdomains) the service may fetch. Empty allows any public host. |
| `ftr_<option>` | | Any other scalar option from [`app/config.php`](app/config.php), such as `ftr_max_entries`. |

| Path in the container | Purpose |
| --- | --- |
| `/var/www/html/cache` | Cache (volume). Safe to delete. |
| `/var/www/html/site_config/custom` | Your own site rules (`./custom`). |

Everything else, including the shipped security settings, limits and timeouts: [docs/CONFIGURATION.md](docs/CONFIGURATION.md).

## Security

Every outbound request goes through one guard, [`SafeHttpUrl.php`](app/libraries/SafeHttpUrl.php): `http` and `https` only, public addresses only, DNS pinned against rebinding and each connection checked against it, each redirect checked again, TLS verified, and responses capped at 10 MiB. nginx and PHP-FPM run unprivileged, scripts are stripped from output, and the admin area is off by default.

The details and the known limitations, including a SimplePie advisory that has not been ruled out, are in [docs/HARDENING.md](docs/HARDENING.md).

## Coming from heussd/fivefilters-full-text-rss-docker?

This is a maintained fork of that discontinued image, which ran PHP 5 as root. Stop using the old one. Switching is mostly drop-in, but note:

- The container listens on port **8080**, and `compose.yml` publishes it on `127.0.0.1` only.
- The cache volume is mounted at `/var/www/html/cache` (it was `.../cache/rss`). `./custom` is unchanged.
- Feeds have 10 items by default and 25 at most (they had 200 and 1000), and JSONP is off.

Full list, and every change from upstream: [docs/MIGRATION.md](docs/MIGRATION.md).

## Build from source

```sh
docker build -t fulltextrss:local .
```

The base image and site rules are pinned in the `Dockerfile` (`PHP_IMAGE`, `SITE_CONFIG_COMMIT`). Tests are in [`tests/README.md`](tests/README.md); the release build and update steps are in [`docs/RELEASING.md`](docs/RELEASING.md). If you publish an image you built, you must publish its source code too: see [Source code](docs/LICENSING.md#source-code).

## License

Full-Text RSS is free software under the [GNU AGPL v3 or later](LICENSE). The Docker packaging files are [MIT](LICENSE-MIT), and bundled libraries keep their own licences. The full breakdown is in [docs/LICENSING.md](docs/LICENSING.md).

Each image tag has a matching `-source` image with the source code of the Debian packages and the PHP build inside the image:

```sh
docker create --name ftr-source ghcr.io/sinerova/fivefilters-full-text-rss:latest-source none
docker cp ftr-source:/sources ./sources && docker rm ftr-source
```

## Credits

- [Full-Text RSS](https://www.fivefilters.org/full-text-rss/) by Keyvan Minoukadeh, FiveFilters.org. This project is not affiliated with FiveFilters.org.
- The original Docker image, `heussd/fivefilters-full-text-rss-docker` (2017, Fraunhofer FKIE).
- Site rules: [fivefilters/ftr-site-config](https://github.com/fivefilters/ftr-site-config) and its contributors.
