# Full-Text RSS (FiveFilters) - maintained fork on PHP 8.6
# Application: app/ in this repository (AGPL-3.0, forked from FiveFilters v3.8).
# Site rules: fivefilters/ftr-site-config (CC0), pinned to the commit below.
# Update process: see docs/RELEASING.md.
#
# Layer caching: the slow stages (php-build, runtime-os, sources-fetch's download) use no file
# from this repository, so an edit to app/ or docker/ rebuilds only the small layers at the end of the final
# stage. Add repository files there, and declare each ARG just before the step that uses it.

ARG PHP_IMAGE=php:8.6-fpm@sha256:cc26e15a96c62e9851b836c8f4ebf275092f6c0ae7205b0b768dbb281396b7e7
ARG ALPINE_IMAGE=alpine:3.25@sha256:deacde40308b959536d03736c06b3d40e090189155a25fe244ec5c606cf9dc2e
ARG SITE_CONFIG_REPO=https://github.com/fivefilters/ftr-site-config.git
ARG SITE_CONFIG_COMMIT=16bbc0c57f6faeccc04d7f61f39f860ea759a5b7
# The image whose source code the "sources" target collects. The default is the image this Dockerfile
# builds, up to the files the final stage adds from this repository, which are not compiled binaries.
# Set it to a published image (by digest) to make the source image for that image.
ARG SOURCES_FOR=runtime-os


FROM ${ALPINE_IMAGE} AS siteconfig
RUN apk add --no-cache git
WORKDIR /ftr-site-config
# Declared after "apk add": a RUN after an ARG reruns when its value changes.
ARG SITE_CONFIG_REPO
ARG SITE_CONFIG_COMMIT
RUN git init -q . && \
    git remote add origin "${SITE_CONFIG_REPO}" && \
    git fetch -q --depth 1 origin "${SITE_CONFIG_COMMIT}" && \
    git checkout -q FETCH_HEAD && \
    test "$(git rev-parse HEAD)" = "${SITE_CONFIG_COMMIT}" && \
    rm -rf .git


# What the base image is on the target platform: its architecture, the configure command it compiled PHP
# with, and its extension directory. php-build compiles for this. Under emulation, this takes seconds.
FROM ${PHP_IMAGE} AS php-target
RUN set -eux; \
    mkdir /out; \
    dpkg --print-architecture > /out/arch; \
    php -i | sed -n 's/^Configure Command => *//p' > /out/configure-command; \
    php -r 'echo ini_get("extension_dir"), "\n";' > /out/extension-dir; \
    gcc -dumpfullversion > /out/gcc-version; \
    printf '%s\n' "$PHP_VERSION" "$PHP_CFLAGS" "$PHP_CPPFLAGS" "$PHP_LDFLAGS" > /out/env


# PHP-FPM (NTS) without GNU Readline, with mbstring, and without the extensions the application does not use.
# The base image builds PHP thread-safe (ZTS), which PHP-FPM does not need and which is slower, links PHP against
# GNU Readline (GPL-3; up to PHP 8.5 a licence conflict, as the PHP License is not compatible with the GPL), and
# has no mbstring, which the application needs. So compile PHP again from the base image's own source archive
# with the base image's own configure command, less ZTS, readline (no line editing at all: nothing in the image
# uses the interactive shell), mysqlnd, PDO, SQLite, fileinfo, phar and OPcache's JIT, plus mbstring. Only the compiled
# files are taken from this stage.
#
# Compiled on the build platform, never under emulation, which is more than ten times slower. For another
# target platform, the stage uses Debian's cross compiler and the target's -dev packages (multiarch), and
# puts the cross tools in PATH under their usual names (cc, strip, pkg-config, ...). So configure runs as it
# would on the target: the same command, the same tool names, and no cross-compiling mode. Its test
# programs run on the target architecture, under emulation as the target-platform stages do, and give the
# target's answers (configure stops if it cannot run them). The compiler must be the GCC version that the
# target's base image has.
FROM --platform=$BUILDPLATFORM ${PHP_IMAGE} AS php-build
COPY --from=php-target /out/ /target/
# PHP_CCACHE=1 compiles with ccache, for a machine that builds more than once. Its cache is a cache mount: it stays on
# that machine and is in no layer. When the base image's digest changes but not its PHP version, the same source files
# compile again with the same compiler, and ccache returns the same objects. Off by default, and so in CI and releases:
# they start without a cache, and filling one makes the compile slower.
ARG PHP_CCACHE=0
RUN --mount=type=cache,id=ftr-php-ccache,target=/ccache set -eux; \
    # One image digest for every platform: the build platform's base image has the same PHP and flags.\
    test "$(cat /target/env)" = "$(printf '%s\n' "$PHP_VERSION" "$PHP_CFLAGS" "$PHP_CPPFLAGS" "$PHP_LDFLAGS")"; \
    arch="$(cat /target/arch)"; \
    triplet="$(dpkg-architecture -A "$arch" -q DEB_TARGET_GNU_TYPE)"; \
    multiarch="$(dpkg-architecture -A "$arch" -q DEB_TARGET_MULTIARCH)"; \
    pkgs="libargon2-dev libcurl4-openssl-dev libonig-dev libsodium-dev libssl-dev libxml2-dev zlib1g-dev"; \
    cross=; \
    if [ "$arch" != "$(dpkg --print-architecture)" ]; then \
        cross=/usr/local/cross/bin; \
        dpkg --add-architecture "$arch"; \
        # Debian names the cross compiler package after the triplet, with "-" for "_" (gcc-x86-64-linux-gnu).\
        pkgs="gcc-$(printf '%s' "$triplet" | tr _ -) libc6-dev:$arch pkgconf:$arch $(printf "%s:$arch " $pkgs)"; \
    fi; \
    apt-get update; \
    apt-get install -y --no-install-recommends $pkgs; \
    if [ -n "$cross" ]; then \
        mkdir -p "$cross"; \
        for tool in gcc cpp ar nm ranlib strip objdump objcopy readelf; do \
            test -x "/usr/bin/$triplet-$tool"; \
            ln -s "/usr/bin/$triplet-$tool" "$cross/$tool"; \
        done; \
        ln -s gcc "$cross/cc"; \
        # A script, not a link: pkgconf takes the target from the name it is called by.\
        printf '#!/bin/sh\nexec /usr/bin/%s-pkg-config "$@"\n' "$triplet" > "$cross/pkg-config"; \
        chmod 0755 "$cross/pkg-config"; \
        export PATH="$cross:$PATH"; \
        test "$(cc -dumpmachine)" = "$triplet"; \
        test "$(pkg-config --variable=libdir libxml-2.0)" = "/usr/lib/$multiarch"; \
    fi; \
    test "$(cc -dumpfullversion)" = "$(cat /target/gcc-version)"; \
    # The configure command the base image used, less the options below and with this repository as the build\
    # provider. Stop if the base image changes how it builds any of them.\
    cmd="$(cat /target/configure-command)"; \
    for opt in "'--enable-zts'" "'--disable-zend-signals'" "'--with-readline'" "'--enable-mysqlnd'" "'--with-pdo-sqlite=/usr'" "'--with-sqlite3=/usr'"; do \
        case "$cmd" in *" $opt"*) ;; *) echo "The base image no longer passes $opt: review this stage." >&2; exit 1 ;; esac; \
        cmd="$(printf '%s' "$cmd" | sed "s# $opt##")"; \
    done; \
    case "$cmd" in *"'--enable-mbstring'"*|*"'--with-tidy"*|*"'--with-libedit'"*) echo "The base image now builds mbstring, tidy or libedit: review this stage." >&2; exit 1 ;; esac; \
    cmd="$(printf '%s' "$cmd" | sed "s#'PHP_BUILD_PROVIDER=[^']*'#'PHP_BUILD_PROVIDER=https://github.com/sinerova/fivefilters-full-text-rss-docker'#")"; \
    cmd="$cmd '--without-readline' '--enable-mbstring' '--disable-mysqlnd' '--disable-pdo' '--without-pdo-sqlite' '--without-sqlite3' '--disable-fileinfo' '--disable-phar' '--disable-opcache-jit'"; \
    # NTS: the extension directory of the base image (ZTS) with "-non-zts-" for "-zts-".\
    ext_dir="$(sed 's#/no-debug-zts-#/no-debug-non-zts-#' /target/extension-dir)"; \
    test "$ext_dir" != "$(cat /target/extension-dir)"; \
    export CFLAGS="$PHP_CFLAGS" CPPFLAGS="$PHP_CPPFLAGS" LDFLAGS="$PHP_LDFLAGS"; \
    docker-php-source extract; \
    cd /usr/src/php; \
    # https://bugs.php.net/bug.php?id=74125 (the base image keeps the link it made for this, to its own\
    # architecture's headers: point it at the target's)\
    if [ ! -d /usr/include/curl ]; then ln -sfnT "/usr/include/$multiarch/curl" /usr/local/include/curl; fi; \
    eval "$cmd"; \
    # The same build as "make": the Zend VM, the largest file, first, so that the build does not wait for it at\
    # the end.\
    # Only make uses ccache, by its links in PATH, so configure and what PHP records about its build stay the same.\
    # It identifies the compiler by content, not by date, and runs the real one (or the cross compiler) after it in PATH.\
    make_path="$PATH"; \
    if [ "$PHP_CCACHE" = 1 ]; then \
        apt-get install -y --no-install-recommends ccache; \
        export CCACHE_DIR=/ccache CCACHE_COMPILERCHECK=content CCACHE_MAXSIZE=500M; \
        make_path="/usr/lib/ccache:$PATH"; \
        ccache --zero-stats; \
    fi; \
    PATH="$make_path" make -j "$(nproc)" Zend/zend_execute.lo all; \
    if [ "$PHP_CCACHE" = 1 ]; then ccache --show-stats; fi; \
    mkdir -p /out/usr/local/bin /out/usr/local/sbin "/out$ext_dir" /meta; \
    install -m 0755 sapi/cli/php scripts/php-config /out/usr/local/bin/; \
    install -m 0755 sapi/fpm/php-fpm /out/usr/local/sbin/; \
    # OPcache is built into PHP since 8.5: sodium is the shared extension.\
    install -m 0755 modules/sodium.so "/out$ext_dir/"; \
    strip --strip-all /out/usr/local/bin/php /out/usr/local/sbin/php-fpm "/out$ext_dir/sodium.so"; \
    # Direct dependencies; readelf reads any architecture. runtime-os checks the indirect ones with ldd.\
    if readelf -d /out/usr/local/bin/php /out/usr/local/sbin/php-fpm "/out$ext_dir/"*.so | grep -E 'NEEDED.*(libreadline|libhistory|libedit)'; then \
        echo "PHP is still linked against a readline library" >&2; exit 1; \
    fi; \
    test "$(/out/usr/local/bin/php -n -r 'echo PHP_ZTS ? "ZTS" : "NTS";')" = NTS; \
    test "$(/out/usr/local/bin/php -n -r 'echo ini_get("extension_dir");')" = "$ext_dir"; \
    /out/usr/local/sbin/php-fpm -n -v | grep -q '^PHP .*(fpm-fcgi).*(NTS)'; \
    # What the application needs from the compiled PHP, and what is left out.\
    modules="$(/out/usr/local/bin/php -n -d "extension_dir=/out$ext_dir" -d extension=sodium -m)"; \
    for m in mbstring "Zend OPcache" sodium tokenizer dom curl; do \
        printf '%s\n' "$modules" | grep -qix "$m" || { echo "The compiled PHP lacks $m" >&2; exit 1; }; \
    done; \
    for m in readline mysqlnd PDO pdo_sqlite sqlite3 fileinfo Phar tidy; do \
        if printf '%s\n' "$modules" | grep -qix "$m"; then echo "The compiled PHP still has $m" >&2; exit 1; fi; \
    done


# Prepare the Debian + nginx + PHP-FPM runtime rootfs: install nginx, and purge the inherited C/C++ build
# toolchain, headers, PHP source archive, the base image's own PHP build (ZTS) and FPM configuration, apt, and
# documentation other than the copyright files, before assembling the final image. PHP's licence texts are copied
# out of the source archive first (see below).
# No file from this repository is added here: the final stage copies this rootfs as one layer, so anything
# added here would rebuild and re-ship that whole layer each time it changed.
FROM ${PHP_IMAGE} AS runtime-os
# PHP-FPM compiled without ZTS and readline, with mbstring (php-build stage), replaces the base image's build.
COPY --from=php-build /out/ /
RUN set -eux; \
    apt-get update; \
    # libonig5: mbstring's regex library (the PHP 8.6 base image has no mbstring, so no longer installs it).\
    # nginx: Debian's package, the core modules only. It depends on iproute2.\
    apt-get install -y --no-install-recommends libonig5 nginx; \
    # The base image's PHP build (ZTS): its extensions, FPM configuration and phar tool.\
    ext_dir="$(php -r 'echo ini_get("extension_dir");')"; \
    test -f "$ext_dir/sodium.so"; \
    for d in /usr/local/lib/php/extensions/*; do [ "$d" = "$ext_dir" ] || rm -rf "$d"; done; \
    rm -rf /usr/local/etc/php-fpm.d /usr/local/etc/php-fpm.conf /usr/local/etc/php-fpm.conf.default /usr/local/bin/phar /usr/local/bin/phar.phar; \
    # Nothing uses GNU Readline any more. dpkg refuses to remove it if another package depends on it.\
    readline="$(dpkg-query -W -f='${db:Status-Status} ${Package}\n' 'libreadline*' 'readline-common' 2>/dev/null | awk '$1 == "installed" { print $2 }')"; \
    [ -z "$readline" ] || dpkg --purge $readline; \
    php -i | grep -qx 'Build Provider => https://github.com/sinerova/fivefilters-full-text-rss-docker'; \
    if dpkg-query -W -f='${db:Status-Status}\n' 'libreadline*' 'libedit*' 2>/dev/null | grep -qx installed \
        || ldd /usr/local/bin/php /usr/local/sbin/php-fpm | grep -qE 'libreadline|libedit'; then \
        echo "A readline library is still installed or linked" >&2; exit 1; \
    fi; \
    # Pick up Debian security fixes that the pinned base image does not have yet. Only packages that are already\
    # installed are upgraded. Remove a package from this list once the base image carries the fix.\
    apt-get install -y --no-install-recommends --only-upgrade libzstd1 libssl3t64 openssl openssl-provider-legacy libc6 libc-bin login.defs passwd; \
    # The base image compiles PHP from source. Its licence texts (PHP with the Zend Engine, TSRM and the libraries\
    # PHP bundles) exist only in /usr/src/php.tar.xz, which is deleted below. Keep them in /usr/local/share/doc/php.\
    mkdir -p /usr/local/share/doc/php; \
    tar -tJf /usr/src/php.tar.xz | grep -E '/(LICENSE|LICENCE|COPYING)[^/]*$' > /tmp/php-licence-files; \
    tar -xJf /usr/src/php.tar.xz -C /usr/local/share/doc/php --strip-components=1 -T /tmp/php-licence-files; \
    grep -q 'Redistribution and use in source and binary forms' /usr/local/share/doc/php/LICENSE; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false $PHPIZE_DEPS $(dpkg-query -W -f='${Package}\n' '*-dev' 'linux-libc-dev' 2>/dev/null || true); \
    docker-php-source delete; \
    # apt itself, last: nothing installs packages in the running container. dpkg and its database stay, for\
    # scanners and for tests/container/sources-check.sh. With apt go the packages only it needed (its keyring,\
    # signature verifier and libraries; xz-utils extracted the PHP source archive). dpkg refuses if anything\
    # still depends on one.\
    dpkg --purge apt libapt-pkg7.0 sqv debian-archive-keyring libstdc++6 libseccomp2 liblz4-1 libxxhash0 xz-utils; \
    rm -rf /etc/apt /var/lib/apt /var/cache/apt /var/log/apt; \
    # nginx's default site and configuration fragments: docker/nginx.conf replaces nginx.conf and includes none.\
    rm -rf /etc/nginx/sites-available /etc/nginx/sites-enabled /etc/nginx/conf.d /etc/nginx/snippets /etc/nginx/modules-available /etc/nginx/modules-enabled /var/www/html/index.nginx-debian.html; \
    # Documentation, except the copyright and licence files (/usr/share/doc/*/copyright, /usr/local/share/doc).\
    find /usr/share/doc -type f ! -name copyright -delete; \
    find /usr/share/doc -mindepth 1 -type d -empty -delete; \
    rm -rf /usr/share/man/* /usr/share/info/* /usr/share/locale/* /usr/share/lintian; \
    rm -rf /usr/src/* /usr/include/* /usr/local/include/* /var/log/*.log /tmp/*; \
    chown root:root /var/www/html; \
    chmod 0755 /var/www/html; \
    chmod 1777 /tmp /var/tmp; \
    php -m | grep -qix sodium; \
    ! ldd /usr/local/bin/php /usr/local/sbin/php-fpm /usr/sbin/nginx "$ext_dir"/*.so | grep -q 'not found'


# Source code of the binaries in the image: the Debian source package of every installed package and
# the PHP source archive (GPL and LGPL; see docs/LICENSING.md, "Source code"). Published next to the image as
# "<tag>-source" (docker-bake.hcl). The default build does not include these stages.
FROM ${SOURCES_FOR} AS sources-target

# On the target platform: which PHP the image runs, and how it was configured.
FROM sources-target AS sources-php-info
USER root
RUN set -eux; \
    mkdir -p /out; \
    php -r 'echo PHP_VERSION, "\n";' > /out/php-version; \
    { echo "PHP $(php -r 'echo PHP_VERSION;'). \"Build Provider\" says who compiled it: https://github.com/docker-library/php is the"; \
      echo "php:8.6-fpm base image; https://github.com/sinerova/fivefilters-full-text-rss-docker is the php-build stage of"; \
      echo "this image's Dockerfile (included here as Dockerfile), from the same source archive."; \
      echo; php -i | grep -E '^(Build System|Build Provider|Compiler|Configure Command|Readline library) =>'; \
      for v in PHP_CFLAGS PHP_CPPFLAGS PHP_LDFLAGS; do eval "f=\${$v:-}"; [ -z "$f" ] || echo "$v=$f"; done; \
      echo; echo "Shared extensions:"; ls "$(php -r 'echo ini_get("extension_dir");')"; \
    } > /out/BUILD-INFO.txt

# On the build platform: fetch and check the sources. Fails rather than produce an incomplete set.
FROM --platform=$BUILDPLATFORM ${PHP_IMAGE} AS sources-fetch
COPY --from=sources-target /var/lib/dpkg/status /target/dpkg/status
COPY --from=sources-php-info /out/ /target/php/
COPY --chmod=0755 docker/collect-sources.sh /usr/local/bin/collect-sources
RUN set -eux; \
    sed -i 's/^Types: deb$/Types: deb deb-src/' /etc/apt/sources.list.d/debian.sources; \
    test "$(grep -c '^Types: deb deb-src$' /etc/apt/sources.list.d/debian.sources)" -ge 2; \
    apt-get update; \
    apt-get install -y --no-install-recommends jq; \
    # PHP: the base image's source archive, which the image's PHP was compiled from. It must be the version the image runs.\
    test "$(cat /target/php/php-version)" = "$PHP_VERSION"; \
    echo "$PHP_SHA256 */usr/src/php.tar.xz" | sha256sum -c -; \
    mkdir -p /out/src/php /out/meta/php; \
    cp /usr/src/php.tar.xz "/out/src/php/php-$PHP_VERSION.tar.xz"; \
    cp /usr/src/php.tar.xz.asc "/out/src/php/php-$PHP_VERSION.tar.xz.asc"; \
    cp /target/php/BUILD-INFO.txt /out/meta/php/BUILD-INFO.txt; \
    collect-sources /target/dpkg /out/src/debian /out/meta/debian; \
    # /out/src is complete. Checksum it and reset its times here, so that the step below neither reads nor\
    # rewrites hundreds of MB when only the Dockerfile or the README changes.\
    (cd /out/src && find . -type f -printf '%P\n' | LC_ALL=C sort | xargs sha256sum) > /target/src.sha256; \
    find /out/src -exec touch -h -d @0 {} +
# Added after the download, which they do not affect: editing them must not fetch every source package again.
COPY --chmod=0644 docker/sources-README.txt /out/meta/README.txt
COPY --chmod=0644 Dockerfile /target/Dockerfile
RUN set -eux; \
    # When this Dockerfile compiled the image's PHP, it is the build script that goes with the archive.\
    if grep -qx 'Build Provider => https://github.com/sinerova/fivefilters-full-text-rss-docker' /target/php/BUILD-INFO.txt; then \
        cp /target/Dockerfile /out/meta/php/Dockerfile; \
    fi; \
    { cat /target/src.sha256; \
      cd /out/meta && find . -type f -printf '%P\n' | LC_ALL=C sort | xargs sha256sum; } > /tmp/SHA256SUMS; \
    mv /tmp/SHA256SUMS /out/meta/SHA256SUMS; \
    find /out/meta -exec touch -h -d @0 {} +

FROM scratch AS sources
ARG IMAGE_SOURCE="https://github.com/sinerova/fivefilters-full-text-rss-docker"
LABEL org.opencontainers.image.title="Full-Text RSS (FiveFilters) - hardened fork: source code" \
      org.opencontainers.image.description="Source code of the Debian packages and the PHP build in the image with the same tag without -source" \
      org.opencontainers.image.source="${IMAGE_SOURCE}"
# Two layers: the source archives (the same for both platforms when the versions match) and the lists.
COPY --from=sources-fetch /out/src/ /sources/
COPY --from=sources-fetch /out/meta/ /sources/


FROM scratch

ENV PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
    PHP_INI_DIR=/usr/local/etc/php

# The runtime as one layer, so the toolchain purged in runtime-os is not in a lower layer either. It changes
# only when the base image, PHP or the packages change.
COPY --from=runtime-os / /

# This repository's files, each in a small layer, least often changed first where the order allows: a change
# rebuilds its own layer and those after it, never the runtime layer. (COPY --link would not decouple them
# further: with --chmod, BuildKit makes a plain copy.)
COPY --chown=root:root --chmod=0644 docker/php.ini /usr/local/etc/php/conf.d/zz-ftr.ini
COPY --chown=root:root --chmod=0644 docker/php-fpm.conf /usr/local/etc/php-fpm.conf
COPY --chown=root:root --chmod=0644 docker/nginx.conf /etc/nginx/nginx.conf
COPY --chown=root:root --chmod=0755 docker/entrypoint.sh /usr/local/bin/ftr-entrypoint
COPY --chown=root:root --chmod=0644 docker/SOURCE-CODE.txt /usr/local/share/doc/SOURCE-CODE.txt
COPY --chown=root:root --chmod=u=rwX,go=rX app/ /var/www/html/
# After app/: the site rules replace the placeholder files in app/site_config/standard/.
COPY --from=siteconfig --chown=root:root --chmod=u=rwX,go=rX /ftr-site-config/ /var/www/html/site_config/standard/
COPY --chown=root:root --chmod=0644 docker/custom_config.php /var/www/html/custom_config.php

WORKDIR /var/www/html
# Only cache/ and site_config/custom/ are writable by www-data; code and standard rules stay root-owned go-w.
RUN mkdir -p /var/www/html/cache/rss /var/www/html/cache/rss-with-key /var/www/html/site_config/custom && \
    chown -R www-data:www-data /var/www/html/cache /var/www/html/site_config/custom && \
    chmod 0750 /var/www/html/cache /var/www/html/cache/rss /var/www/html/cache/rss-with-key && \
    chmod 0755 /var/www/html/site_config/custom

USER www-data
# The configurations, checked as the user that runs them. nginx -t leaves its pid file and temporary
# directories in /tmp.
RUN php-fpm --test && nginx -e stderr -t && rm -rf /tmp/*

# No licenses label: the image mixes several licences.
# See docs/LICENSING.md. Pass --build-arg IMAGE_SOURCE=<public repository URL> to set the source label.
# Declared after the RUN, which would otherwise rerun when IMAGE_SOURCE changes.
ARG IMAGE_SOURCE="https://github.com/sinerova/fivefilters-full-text-rss-docker"
LABEL org.opencontainers.image.title="Full-Text RSS (FiveFilters) - hardened fork" \
      org.opencontainers.image.description="Maintained PHP 8.6 fork of FiveFilters Full-Text RSS 3.8; bundled components carry their own licences; source code of the binaries: the same tag with -source appended" \
      org.opencontainers.image.source="${IMAGE_SOURCE}"

STOPSIGNAL SIGTERM
EXPOSE 8080
VOLUME ["/var/www/html/cache"]

# A request through nginx to a PHP-FPM worker (FPM's ping, on nginx's loopback-only port 8081).
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD ["curl", "-fsS", "-o", "/dev/null", "--max-time", "3", "http://127.0.0.1:8081/fpm-ping"]

ENTRYPOINT ["ftr-entrypoint"]
