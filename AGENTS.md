# AGENTS.md

Hardened Docker image of FiveFilters Full-Text RSS 3.8, running on PHP 8.6. User docs are `Readme.md` (short overview) and `docs/CONFIGURATION.md`, `docs/HARDENING.md`, `docs/MIGRATION.md` and `docs/LICENSING.md` (details). Keep the Readme short: put detail in those files and link to it. This file is the map for maintainers and agents.

## Layout

| Path | What it is | Copied into image? |
| --- | --- | --- |
| `app/` | The PHP application (an AGPL fork of upstream), served from `/var/www/html` | yes |
| `app/libraries/` | Vendored third-party code. Versions and sources are in `docs/LIBRARIES.md`. Our own code, listed there too: `SafeHttpUrl.php`, `DisableSimplePieSanitize.php`, `HostList.php`, `Srcset.php`, `JsonLd.php`, `HtmlToText.php` | yes |
| `app/site_config/standard/` | Placeholder only. The Dockerfile replaces it with `fivefilters/ftr-site-config` at `SITE_CONFIG_COMMIT` | replaced |
| `docker/` | Everything else the image needs: `custom_config.php` (shipped settings), Apache vhost and ports, MPM settings, `php.ini`, `SOURCE-CODE.txt` (where the source image is). `collect-sources.sh` and `sources-README.txt` are for the source image only | yes, except the source-image files |
| `custom/` | Bind-mount target for user site rules (`site_config/custom`). Empty in git | no |
| `tests/` | PHPUnit (`unit/`, `integration/`), fixtures, `container/smoke.sh` for a built image, and `container/sources-check.sh` for its source image. See `tests/README.md` | no |
| `docs/` | User docs: `CONFIGURATION.md` (settings, request parameters, limits), `HARDENING.md` (security measures, limitations, scanning), `MIGRATION.md` (from the heussd image; changes from upstream), `LICENSING.md` (licences, source images). Maintainer docs: `INVESTIGATION.md` (threat model before hardening), `LIBRARIES.md` (vendored library audit), `PARITY.md` (upstream 3.9 to 3.9.13 changelog, line by line), `calls.http` (example requests), `screenshot.png` (the web UI, for the Readme) | no |
| `Dockerfile`, `docker-bake.hcl`, `compose.yml` | Build, multi-arch release (amd64 and arm64), runtime defaults | no |

## Commands

```sh
# Unit and integration tests (offline; the fixture server is on 127.0.0.1:8082)
cd tests && composer install
php -S 127.0.0.1:8082 -t fixtures fixtures/router.php &
vendor/bin/phpunit

# Image
docker build -t ftr:test . && tests/container/smoke.sh ftr:test
docker build --target sources -t ftr:test-source . && tests/container/sources-check.sh ftr:test ftr:test-source
VERSION=<tag> docker buildx bake --push   # release: image and source image, both platforms
```

`docker buildx bake` (without `--push`) builds the release targets locally: `all` is the image for `linux/amd64` and `linux/arm64`, and `sources` is its `<tag>-source` image, built from the same stages. `linux/arm/v7` is not built. `PHP_IMAGE` and `SITE_CONFIG_COMMIT` can be overridden with `--build-arg`, and `IMAGE_SOURCE` sets the OCI source label.

## Updating and releasing

1. Base image: pick a new `php:8.6-apache` build, look up its digest (`docker buildx imagetools inspect php:8.6-apache`), and update `PHP_IMAGE` in the `Dockerfile`. The `php-build` stage compiles PHP from that image's source archive with that image's configure command, switching `--with-readline` to `--with-libedit`. It stops if the base image no longer passes `--with-readline`, or if Debian's cross compiler is no longer the GCC version of the base image; review the stage then.
2. Site rules: pick a commit of `fivefilters/ftr-site-config`, verify it, and update `SITE_CONFIG_COMMIT`.
3. Run the test suite on the new image's PHP version.
4. Rebuild and scan (see `docs/HARDENING.md`, "Scanning"). Check the source image against the image on both platforms (`tests/container/sources-check.sh`), then push both in one run (`VERSION=<tag> docker buildx bake --push`) from a clone of the GitHub repository (see the source-code convention below).

## Conventions

- Settings: change `docker/custom_config.php`, not `app/config.php`. The image copies it to `/var/www/html/custom_config.php`, which overrides `config.php`. The integration tests copy it the same way.
- A new option needs its default in `app/config.php` as well as the shipped value in `docker/custom_config.php` (an older `custom_config.php` must keep working). Anything that changes the output must go into the cache key in `makefulltextfeed.php`, or users get stale or wrong cached responses.
- Tests fail on any PHP warning, notice or deprecation from the endpoint (the shipped `php.ini` hides deprecations, the tests do not). Add a test with each behaviour change. If you port something from upstream, add its line to `docs/PARITY.md`. No official open release of upstream 3.9.x was found, so work from the changelog, not from third-party copies of unclear provenance.
- All outbound HTTP must go through `app/libraries/SafeHttpUrl.php` (SSRF guard and address pinning). Do not add other transports.
- When you add a file to `app/` that must not be served, also add it to the `LocationMatch` deny rule in `docker/ftr-site.conf` and add a check to `tests/container/smoke.sh`.
- When you change a vendored library, update `docs/LIBRARIES.md`.
- Licences: keep each vendored library's licence files when you upgrade it (`tests/unit/LicenceFilesTest.php` checks them). When you change a third-party file, add a dated `Changed in this fork` note to its header. The root `LICENSE` is the AGPL text; the MIT licence for the Docker wrapper is `LICENSE-MIT`, and `docker/custom_config.php` is AGPL because it is a copy of `app/config.php`. `docs/`, `tests/`, `Readme.md` and this file are AGPL-3.0-or-later, except `docs/calls.http`, which comes from the original MIT repository. Record each fork release, dated, at the top of `app/changelog.txt`: it is the modification notice that ships inside the image (AGPL section 5(a)).
- Source code of the image (GPL and LGPL): every published tag needs a `<tag>-source` image in the same repository, built in the same bake run as the image (`docker-bake.hcl` does this) and checked with `tests/container/sources-check.sh` on both platforms. Never publish an image without its source image, and do not delete a source image while its image is published. Every compiled binary in the image must come from a Debian package or from PHP's build. `sources-check.sh` fails on any other, so a binary added another way needs its source added to the `sources` target first. Build from a clone whose `origin` is the GitHub URL, at a pushed commit: buildx records the remote and commit in the published attestation, and a local path there is published too. After a push, check it: `docker buildx imagetools inspect <image>:<tag> --format '{{json .Provenance}}'` must show no local path. The web UI links to this repository as the source of this version (AGPL section 13); update those links in `app/index.php` if the repository moves. The Dockerfile copies PHP's licence texts out of the source archive before deleting it; `tests/container/smoke.sh` checks they are in `/usr/local/share/doc/php/`.
- PHP is compiled in the Dockerfile's `php-build` stage, not taken from the base image: the base image links PHP against GNU Readline (GPL-3), which was incompatible with the PHP License of PHP up to 8.5 (8.6 is BSD-3-Clause; the image stays free of it). The stage reuses the base image's source archive and configure command, with `--with-libedit` for `--with-readline`. Keep GNU Readline out of the image; `tests/container/smoke.sh` checks that it is neither installed nor linked. The 8.6 base image is built without mbstring (the application needs it), so `php-build` adds `--enable-mbstring` and `runtime-os` installs `libonig5`; it also builds PHP thread-safe (ZTS), which `php-build` keeps because `tidy.so` is compiled with the base image's PHP and must match; and OPcache is part of the PHP binary, not a shared extension.
- `php-build` runs on the build platform and cross-compiles for the other one, with Debian's cross compiler and the target's multiarch `-dev` packages. The configure command comes from the target platform's base image (`php-target` stage). Configure's test programs run under emulation, so arm64 needs QEMU registered in binfmt_misc with the `F` flag, as `tonistiigi/binfmt` does. Do not move the compile back under emulation: for arm64 it took 878 s, against 71 s cross-compiled. On 2026-12-02, an emulated and a cross-compiled arm64 build of PHP 8.4.28 produced the same `php_config.h` and identical object files, except for the build date and the configure path that `php -i` shows.
- Layer caching: the slow stages (`php-build`, `tidy-build`, `runtime-os` and the download step of `sources-fetch`) take no file from this repository, so an edit to `app/` or `docker/` rebuilds only small layers. Keep it that way. Add repository files in the final stage, after `COPY --from=runtime-os / /`: that copy flattens the runtime into one layer, so a file added in `runtime-os` would rebuild and re-ship the whole layer whenever it changed. In `sources-fetch`, add files that do not change what is downloaded (the `Dockerfile`, `sources-README.txt`) after the download.
- To keep a new top-level file out of the image, add it to `.dockerignore`.
- `docs/INVESTIGATION.md` records the repo as it was before hardening. Do not edit it to match the current state.
