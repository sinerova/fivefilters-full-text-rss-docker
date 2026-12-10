# Licensing

This repository has several parts, and each has its own licence. The image carries no OCI `licenses` label, because it mixes several licences.

| Part | Licence | Where |
| --- | --- | --- |
| Full-Text RSS application (fork of FiveFilters v3.8) | **GNU AGPL v3 or later** | `app/` (see [`app/license.txt`](../app/license.txt); the same text is in the root [`LICENSE`](../LICENSE)) |
| Shipped settings, `docker/custom_config.php` | **GNU AGPL v3 or later** (it is a modified copy of `app/config.php`) | `docker/` |
| Documentation and tests (`docs/`, `tests/`, `Readme.md`, `AGENTS.md`), except `docs/calls.http` | **GNU AGPL v3 or later** (root [`LICENSE`](../LICENSE)) | `docs/`, `tests/`, repository root |
| Docker wrapper files (`Dockerfile`, `compose.yml`, `docker-bake.hcl`, the rest of `docker/`), and `docs/calls.http` from the original repository | **MIT** ([`LICENSE-MIT`](../LICENSE-MIT)) | repository root, `docker/`, `docs/` |
| Site rules (`fivefilters/ftr-site-config`, pinned commit) | CC0 1.0, per upstream | fetched at build time |
| Bundled libraries | Each keeps its own licence | `app/libraries/*/`, `app/css/`, `app/js/`, `app/admin/codemirror/` |

## Notes

- The root [`LICENSE`](../LICENSE) is the GNU AGPL v3. It covers the application, the shipped settings, and the documentation and tests. The MIT licence (Fraunhofer FKIE 2017) in [`LICENSE-MIT`](../LICENSE-MIT) covers the Docker wrapper files and `docs/calls.http` from the original repository only. Neither file changes the licence of a bundled component.
- If you run a modified version of the AGPL application for other users over a network, AGPL section 13 requires you to offer them the source of your modified version. The web UI links to this repository; if you modify the code, change those links in `app/index.php` to point to your own source.
- This project is not affiliated with fivefilters.org.

## Bundled components

- FeedWriter (`app/libraries/feedwriter/upstream/`): GPL-3.0-or-later, mibe/FeedWriter v1.1.2 (`COPYING`, `NOTICE.md`).
- Zend Framework 1, Cache only (`app/libraries/Zend/`): New BSD (`LICENSE.txt`).
- SimplePie 1.9.0 (`app/libraries/simplepie/`): BSD-3-Clause, and MIT for `src/HTTP/Response.php` (PHP-FIG). Texts in `LICENSES/`, as shipped upstream.
- htmLawed 1.2.15.1 (`app/libraries/htmLawed/`): LGPL-3 / GPL-2+ dual licence (`LICENSE-LGPL3`, `LICENSE-GPL2`).
- html5php (`app/libraries/html5php/`): MIT, with html5lib portions (`LICENSE.txt`).
- Apache-2.0 components: Readability (`app/libraries/readability/Readability.php`), Rolling Curl (`app/libraries/humble-http-agent/RollingCurl.php`) and Bootstrap 2.0.3 (`app/css/`, `app/js/`). Licence text: [`app/LICENSE-Apache-2.0.txt`](../app/LICENSE-Apache-2.0.txt). Files changed in this fork say so in their header.
- CodeMirror 2.31/2.32 (`app/admin/codemirror/`): MIT (`LICENSE`).
- Text_LanguageDetect (`app/libraries/language-detect/`), code and data (`lang.dat`, `unicode_blocks.dat`): BSD (`LICENSE-BSD-3-Clause.txt`). Upstream's references point to both the 2-clause and the 3-clause wording, and the bundled 3-clause text meets either. The training text behind `lang.dat` is of unknown origin; the file holds only 3-character frequency statistics. See `NOTICE.md` there.
- jQuery 1.7.2 (`app/js/jquery.min.js`): MIT. The file keeps its copyright header, which is what jQuery's licence asks for.

Versions and sources: [LIBRARIES.md](LIBRARIES.md).

## PHP and Debian packages

The image also contains Debian packages from the `php:8.6-fpm` base image, nginx, and PHP. PHP 8.6 is under the BSD 3-Clause licence (earlier versions used the PHP License 3.01), which covers the Zend Engine too; TSRM and the libraries PHP bundles have their own licences. Their texts are kept in `/usr/local/share/doc/php/` in the image. Each Debian package's licence is in `/usr/share/doc/<package>/copyright`. Their source code is published with the image (see [Source code](#source-code)).

The base image links PHP against GNU Readline, which is GPL-3. For PHP up to 8.5 that was a licence conflict (the FSF lists the PHP License as incompatible with the GPL); PHP 8.6's BSD 3-Clause licence is compatible with it. The image still avoids GNU Readline, and the PHP 8.6 base image has no mbstring, which the application needs. So the `Dockerfile` compiles PHP again (`php-build` stage) from the base image's PHP source archive, with the base image's configure options less `--with-readline` (and others; see [RELEASING.md](RELEASING.md#how-php-is-built)) and with `--enable-mbstring` added. Up to `3.8.6.1-hardened` the image used libedit (BSD) in place of GNU Readline; now it has no readline library. GNU Readline is not installed in the image. Images up to `3.8.3-hardened` contain the base image's PHP, linked against GNU Readline.

## Source code

Many of the image's Debian packages are under the GPL or LGPL, and so is part of PHP: mbstring's `libmbfl`, which is compiled into PHP, is LGPL-2.1. Publishing the image distributes those binaries, so their complete source code is published from the same place: a second image in the same registry repository, with `-source` appended to the tag.

| Image | Source code |
| --- | --- |
| `ghcr.io/sinerova/fivefilters-full-text-rss:latest` | `ghcr.io/sinerova/fivefilters-full-text-rss:latest-source` |
| `ghcr.io/sinerova/fivefilters-full-text-rss:<tag>` | `ghcr.io/sinerova/fivefilters-full-text-rss:<tag>-source` |

Each source image has the same platforms as its image (`linux/amd64` and `linux/arm64`), and each platform's copy matches that platform's image. It contains:

- `debian/`: the Debian source package (the `.dsc` and the files it lists) of every Debian package installed in the image, at the installed version. `PACKAGES.tsv` maps each binary package to its source package.
- `php/`: the PHP source archive the image's PHP was compiled from (the base image's), its php.net signature, the configure command (`BUILD-INFO.txt`) and the `Dockerfile` that compiled it. The `sodium` and `tidy` extensions are built from the same archive, and OPcache is part of the PHP binary.
- `README.txt`, and `SHA256SUMS` for every file.

To copy it out:

```sh
docker create --name ftr-source ghcr.io/sinerova/fivefilters-full-text-rss:latest-source none
docker cp ftr-source:/sources ./sources
docker rm ftr-source
```

The image says the same in `/usr/local/share/doc/SOURCE-CODE.txt`. The application is PHP source and is in the image as it is.

The tags published before 2026-11-30 (`3.8.1-hardened`, `3.8.2-hardened` and `3.8.3-hardened`) got their source images on that date. Each was built from the published image itself and checked against it with `tests/container/sources-check.sh`. The test tag `3.8.1-hardened-test` was removed that day. It held the same two platform images as `3.8.1-hardened`, so `3.8.1-hardened-source` is its source code too.

If you build the image and distribute it yourself, you must publish its source code too. `docker buildx bake` builds the image (target `all`) and its source image (target `sources`) in one run, from the same stages, so they match. Push both, from the same place, and keep the source image available for as long as you distribute the image. `tests/container/sources-check.sh <image> <source image> [platform]` checks a pair. It fails if any installed package lacks a source package with valid checksums, if the PHP archive is not the version the image runs, or if the image contains a compiled binary from anywhere else.
