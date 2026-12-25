# Updating and releasing

For maintainers. Read this when you change the base image, the site rules or the Dockerfile, or publish a tag. `tests/unit/RepoConventionsTest.php` checks the structural rules below; the rest needs judgment.

## Version numbers

A release is named `YYYY.M.N`: the year, the month without a leading zero, and the number of the release in that month, starting at 1. For example, `2026.12.1` is followed by `2026.12.2`, and the first release of January 2027 is `2027.1.1`. The tag, the image tag and the changelog entry all use this name. `RepoConventionsTest` checks the format.

Releases before `2026.12.1` were named after the upstream version (`3.8.7.1-hardened`). Keep those tags: people pull images by them, and each needs its `-source` image (see "Source code" below).

## Update

1. Base image: pick a new `php:8.6-fpm` build, look up its digest (`docker buildx imagetools inspect php:8.6-fpm`), and update `PHP_IMAGE` in the `Dockerfile`. The `php-build` stage compiles PHP from that image's source archive with that image's configure command, less a few options (see below). It stops if the base image no longer passes one of them, or if Debian's cross compiler is no longer the GCC version of the base image; review the stage then.
2. Site rules: pick a commit of `fivefilters/ftr-site-config`, verify it, and update `SITE_CONFIG_COMMIT`.
3. Run the test suite on the new image's PHP version (`tests/README.md`).
4. Rebuild and scan (see `HARDENING.md`, "Scanning"), and check the source image against the image (`tests/container/sources-check.sh`). CI (`.github/workflows/ci.yml`) does this for every push to `master` and every pull request, on `linux/amd64`.
5. Set `VERSION` in `docker-bake.hcl` to the new tag, and record the release, dated, at the top of `app/changelog.txt` (the modification notice that ships in the image, AGPL section 5(a)). `RepoConventionsTest` fails if `VERSION` has no entry.
6. Push that commit to `master`, then push the tag. `.github/workflows/release.yml` publishes it:
   - builds the image and the source image for `linux/amd64` and `linux/arm64` in one bake run, and pushes them to staging tags (`sha-<commit>` and `sha-<commit>-source`);
   - runs `smoke.sh` and `sources-check.sh` on both platforms, against those digests;
   - attests their build provenance;
   - tags the same digests `<tag>-source` and `latest-source`, then `<tag>` and `latest`.

   The compiled PHP (the `php-build` stage only) is kept between releases in the registry cache `<image>:buildcache`, which only this workflow writes. To compile it again, delete that tag before pushing the release tag. Everything after it, including Debian's security updates in `runtime-os`, is built for each release.

   Nothing is built again after the checks, and if a step fails, no release tag is set. The workflow stops if the tag is not `VERSION`. The staging tags name the same digests as the release tags, so keep them.

To publish by hand instead, run the same checks, then push both images in one run (`VERSION=<tag> docker buildx bake --push`) from a clone of the GitHub repository (see "Source code" below). `docker buildx bake` (without `--push`) builds the release targets locally: `all` is the image for `linux/amd64` and `linux/arm64`, and `sources` is its `<tag>-source` image, built from the same stages. `linux/arm/v7` is not built. `PHP_IMAGE` and `SITE_CONFIG_COMMIT` can be overridden with `--build-arg`, and `IMAGE_SOURCE` sets the OCI source label.

## Source code (GPL and LGPL)

- Every published tag needs a `<tag>-source` image in the same repository, built in the same bake run as the image (`docker-bake.hcl` does this) and checked with `tests/container/sources-check.sh` on both platforms. Never publish an image without its source image, and do not delete a source image while its image is published.
- Every compiled binary in the image must come from a Debian package or from PHP's build. `sources-check.sh` fails on any other, so a binary added another way needs its source added to the `sources` target first.
- Build from a clone whose `origin` is the GitHub URL, at a pushed commit (the release workflow does): buildx records the remote and commit in the published attestation, and a local path there is published too. After a push, check it: `docker buildx imagetools inspect <image>:<tag> --format '{{json .Provenance}}'` must show no local path.
- The web UI links to this repository as the source of this version (AGPL section 13). If the repository moves, update the links in `app/index.php`; `RepoConventionsTest` checks that they match `IMAGE_SOURCE`.
- The Dockerfile copies PHP's licence texts out of the source archive before deleting it; `tests/container/smoke.sh` checks they are in `/usr/local/share/doc/php/`.

## How PHP is built

- PHP is compiled in the `php-build` stage, not taken from the base image. The stage reuses the base image's source archive and configure command, less `--enable-zts` and `--disable-zend-signals` (PHP-FPM runs one request per process, so thread safety only costs speed and memory), `--with-readline` (the base image links PHP against GNU Readline, GPL-3, which was incompatible with the PHP License of PHP up to 8.5; nothing in the image uses the interactive shell, so no readline library at all), and mysqlnd, PDO, SQLite, fileinfo and phar, which the application does not use. It also leaves out OPcache's JIT (`--disable-opcache-jit`), which `docker/php.ini` turns off and which is slow to compile. Keep GNU Readline out of the image; `smoke.sh` checks that it is neither installed nor linked.
- The 8.6 base image is built without mbstring, which the application needs, so `php-build` adds `--enable-mbstring` and `runtime-os` installs `libonig5`. OPcache is part of the PHP binary, not a shared extension, and sodium is the only shared one. The application does not use tidy (it parses HTML with `Dom\HTMLDocument`), and `php-build` stops if the base image starts building it.
- `php-build` runs on the build platform and cross-compiles for the other one, with Debian's cross compiler and the target's multiarch `-dev` packages. The configure command comes from the target platform's base image (`php-target` stage). Configure's test programs run under emulation, so arm64 needs QEMU registered in binfmt_misc with the `F` flag, as `tonistiigi/binfmt` does. Do not move the compile back under emulation: for arm64 it took 878 s, against 71 s cross-compiled. On 2026-12-02, an emulated and a cross-compiled arm64 build of PHP 8.4.28 produced the same `php_config.h` and identical object files, except for the build date and the configure path that `php -i` shows.

## Layer caching

The slow stages (`php-build`, `runtime-os` and the download step of `sources-fetch`) take no file from this repository, by `COPY`, `ADD` or a `RUN --mount` of the build context, so an edit to `app/` or `docker/` rebuilds only small layers. Add repository files in the final stage, after `COPY --from=runtime-os / /`: that copy flattens the runtime into one layer, so a file added in `runtime-os` would rebuild and re-ship the whole layer whenever it changed. In `sources-fetch`, add files that do not change what is downloaded (the `Dockerfile`, `sources-README.txt`) after the download. `RepoConventionsTest` enforces this.

On a machine that builds more than once, add `--build-arg PHP_CCACHE=1`. When `php-build` does run again, because the base image's digest changed, it then takes the compiled objects from a compiler cache (ccache) in a cache mount. With the same PHP version and compiler, that is nearly all of them. The cache is limited to 500 MB and never reaches the image. CI and releases do not use it. To delete it: `docker builder prune --filter type=exec.cachemount`, or the directory `/var/tmp/buildah-cache-<uid>` with Podman.
