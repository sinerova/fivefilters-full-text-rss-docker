# Full-Text RSS (FiveFilters) - maintained fork on PHP 8.6
# Application: app/ in this repository (AGPL-3.0, forked from FiveFilters v3.8).
# Site rules: fivefilters/ftr-site-config (CC0), pinned to the commit below.
# Update process: see AGENTS.md, "Updating and releasing".
#
# Layer caching: the slow stages (php-build, tidy-build, runtime-os, sources-fetch's download) use no file
# from this repository, so an edit to app/ or docker/ rebuilds only the small layers at the end of the final
# stage. Add repository files there, and declare each ARG just before the step that uses it.

ARG PHP_IMAGE=php:8.6-apache@sha256:17e914da4f48db2a395f3a9e69206cd311b2d8dfdebc802477a31a69a246ecff
ARG ALPINE_IMAGE=alpine:3.21@sha256:bc21487101ae47172509130ee1092cc273a831968d64b617776d1f69c81e42ab
ARG SITE_CONFIG_REPO=https://github.com/fivefilters/ftr-site-config.git
ARG SITE_CONFIG_COMMIT=7356cc5e57a3bcb4ed4b8a59833bc9abb22a91cb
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


# Build the tidy extension against libtidy-dev, then record which runtime package
# provides the shared libtidy so the runtime stage installs only that shared library.
FROM ${PHP_IMAGE} AS tidy-build
RUN apt-get update && \
    apt-get install -y --no-install-recommends libtidy-dev && \
    docker-php-ext-install tidy && \
    mkdir -p /out && \
    lib="$(ldd "$(php -r 'echo ini_get("extension_dir");')/tidy.so" | awk '/libtidy/ {print $3}')" && \
    test -n "$lib" && \
    dpkg -S "$(readlink -f "$lib")" | head -n1 | cut -d: -f1 > /out/runtime-pkg && \
    test -s /out/runtime-pkg && \
    cp "$(php -r 'echo ini_get("extension_dir");')/tidy.so" /out/tidy.so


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


# PHP without GNU Readline, and with mbstring. The base image links PHP (the CLI and the Apache module) against
# GNU Readline, which is GPL-3. Up to PHP 8.5 that was a licence conflict (the PHP License is not compatible
# with the GPL); PHP 8.6 is BSD-3-Clause, which is, but the image stays free of GNU Readline. The 8.6 base image
# also has no mbstring, which the application needs. So compile PHP again from the base image's own source
# archive with the base image's own configure command, using libedit (BSD) for readline and adding mbstring.
# Only the compiled files are taken from this stage.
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
RUN set -eux; \
    # One image digest for every platform: the build platform's base image has the same PHP and flags.\
    test "$(cat /target/env)" = "$(printf '%s\n' "$PHP_VERSION" "$PHP_CFLAGS" "$PHP_CPPFLAGS" "$PHP_LDFLAGS")"; \
    arch="$(cat /target/arch)"; \
    triplet="$(dpkg-architecture -A "$arch" -q DEB_TARGET_GNU_TYPE)"; \
    multiarch="$(dpkg-architecture -A "$arch" -q DEB_TARGET_MULTIARCH)"; \
    pkgs="apache2-dev libargon2-dev libcurl4-openssl-dev libedit-dev libonig-dev libsodium-dev libsqlite3-dev libssl-dev libxml2-dev zlib1g-dev"; \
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
    # The configure command the base image used, with --with-libedit for --with-readline and this repository\
    # as the build provider. Stop if the base image changes how it builds readline support.\
    cmd="$(cat /target/configure-command)"; \
    case "$cmd" in *"'--with-readline'"*) ;; *) echo "The base image no longer passes --with-readline: review this stage." >&2; exit 1 ;; esac; \
    cmd="$(printf '%s' "$cmd" | sed -e "s/'--with-readline'/'--with-libedit'/" \
        -e "s#'PHP_BUILD_PROVIDER=[^']*'#'PHP_BUILD_PROVIDER=https://github.com/sinerova/fivefilters-full-text-rss-docker'#")"; \
    # The PHP 8.6 base image no longer builds mbstring (it dropped --enable-mbstring), and this application needs it\
    # (libonig-dev, above, is its only library). Add it where PHP 8.4's configure command had it.\
    case "$cmd" in *"'--enable-mbstring'"*) ;; *"'--enable-mysqlnd'"*) cmd="$(printf '%s' "$cmd" | sed "s/'--enable-mysqlnd'/'--enable-mbstring' '--enable-mysqlnd'/")" ;; *) echo "No place to add --enable-mbstring: review this stage." >&2; exit 1 ;; esac; \
    ext_dir="$(cat /target/extension-dir)"; \
    export CFLAGS="$PHP_CFLAGS" CPPFLAGS="$PHP_CPPFLAGS" LDFLAGS="$PHP_LDFLAGS"; \
    docker-php-source extract; \
    cd /usr/src/php; \
    # https://bugs.php.net/bug.php?id=74125 (the base image keeps the link it made for this, to its own\
    # architecture's headers: point it at the target's)\
    if [ ! -d /usr/include/curl ]; then ln -sfnT "/usr/include/$multiarch/curl" /usr/local/include/curl; fi; \
    eval "$cmd"; \
    # The same build as "make": the Zend VM and the JIT, the largest files, first, so that the build does not\
    # wait for them at the end.\
    make -j "$(nproc)" Zend/zend_execute.lo ext/opcache/jit/zend_jit.lo all; \
    mkdir -p /out/usr/local/bin /out/usr/lib/apache2/modules "/out$ext_dir"; \
    install -m 0755 sapi/cli/php scripts/php-config /out/usr/local/bin/; \
    install -m 0644 libs/libphp.so /out/usr/lib/apache2/modules/libphp.so; \
    # OPcache is built into PHP since 8.5: sodium is the only shared extension.\
    install -m 0755 modules/sodium.so "/out$ext_dir/"; \
    strip --strip-all /out/usr/local/bin/php "/out$ext_dir/sodium.so"; \
    strip --strip-unneeded /out/usr/lib/apache2/modules/libphp.so; \
    # Direct dependencies; readelf reads any architecture. runtime-os checks the indirect ones with ldd.\
    if readelf -d /out/usr/local/bin/php /out/usr/lib/apache2/modules/libphp.so "/out$ext_dir/"*.so | grep -E 'NEEDED.*(libreadline|libhistory)'; then \
        echo "PHP is still linked against GNU Readline" >&2; exit 1; \
    fi; \
    /out/usr/local/bin/php -n -i | grep -E '^(Readline library|Configure Command) =>'; \
    # What the application needs from the base image's build, and the base image's thread-safety choice\
    # (tidy-build compiles tidy.so with the base image's PHP, so the two must match).\
    for m in mbstring "Zend OPcache" sodium; do \
        /out/usr/local/bin/php -n -d "extension_dir=/out$ext_dir" -d extension=sodium -m | grep -qix "$m" || { echo "The compiled PHP lacks $m" >&2; exit 1; }; \
    done; \
    test "$(/out/usr/local/bin/php -n -r 'echo PHP_ZTS;')" = "$(php -r 'echo PHP_ZTS;')"; \
    test "$(/out/usr/local/bin/php -n -r 'echo ini_get("extension_dir");')" = "$ext_dir"


# Prepare the Debian + Apache + PHP runtime rootfs and purge the inherited C/C++
# build toolchain, headers, and PHP source archive before assembling the final image.
# PHP's licence texts are copied out of the source archive first (see below).
# No file from this repository is added here: the final stage copies this rootfs as one layer, so anything
# added here would rebuild and re-ship that whole layer each time it changed.
FROM ${PHP_IMAGE} AS runtime-os
COPY --from=tidy-build /out/ /tmp/tidy/
# PHP compiled with libedit (php-build stage) replaces the base image's build.
COPY --from=php-build /out/ /
RUN set -eux; \
    apt-get update; \
    # libonig5: mbstring's regex library (the PHP 8.6 base image has no mbstring, so no longer installs it).\
    apt-get install -y --no-install-recommends "$(cat /tmp/tidy/runtime-pkg)" libedit2 libonig5; \
    # Nothing uses GNU Readline any more. dpkg refuses to remove it if another package depends on it.\
    readline="$(dpkg-query -W -f='${db:Status-Status} ${Package}\n' 'libreadline*' 'readline-common' 2>/dev/null | awk '$1 == "installed" { print $2 }')"; \
    [ -z "$readline" ] || dpkg --purge $readline; \
    php -i | grep -qx 'Build Provider => https://github.com/sinerova/fivefilters-full-text-rss-docker'; \
    if dpkg-query -W -f='${db:Status-Status}\n' 'libreadline*' 2>/dev/null | grep -qx installed \
        || ldd /usr/local/bin/php /usr/lib/apache2/modules/libphp.so | grep -q libreadline; then \
        echo "GNU Readline is still installed or linked" >&2; exit 1; \
    fi; \
    # Pick up Debian security fixes that the pinned base image does not have yet. Only packages that are already\
    # installed are upgraded. Remove a package from this list once the base image carries the fix.\
    apt-get install -y --no-install-recommends --only-upgrade libzstd1; \
    cp /tmp/tidy/tidy.so "$(php -r 'echo ini_get("extension_dir");')/tidy.so"; \
    echo "extension=tidy" > /usr/local/etc/php/conf.d/docker-php-ext-tidy.ini; \
    a2dismod -f autoindex status || true; \
    echo "ServerName localhost" > /etc/apache2/conf-available/servername.conf; \
    a2enconf servername; \
    # The base image compiles PHP from source. Its licence texts (PHP with the Zend Engine, TSRM and the libraries\
    # PHP bundles) exist only in /usr/src/php.tar.xz, which is deleted below. Keep them in /usr/local/share/doc/php.\
    mkdir -p /usr/local/share/doc/php; \
    tar -tJf /usr/src/php.tar.xz | grep -E '/(LICENSE|LICENCE|COPYING)[^/]*$' > /tmp/php-licence-files; \
    tar -xJf /usr/src/php.tar.xz -C /usr/local/share/doc/php --strip-components=1 -T /tmp/php-licence-files; \
    grep -q 'Redistribution and use in source and binary forms' /usr/local/share/doc/php/LICENSE; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false $PHPIZE_DEPS $(dpkg-query -W -f='${Package}\n' '*-dev' 'linux-libc-dev' 2>/dev/null || true); \
    docker-php-source delete; \
    rm -rf /tmp/tidy /usr/src/* /usr/include/* /usr/local/include/* /var/lib/apt/lists/* /var/cache/apt/archives/* /tmp/*; \
    mkdir -p /var/run/apache2 /var/lock/apache2; \
    chown root:root /var/www/html; \
    chmod 0755 /var/www/html; \
    chown -R www-data:www-data /var/run/apache2 /var/lock/apache2 /var/log/apache2; \
    chmod 1777 /tmp /var/tmp; \
    php -m | grep -qi '^tidy$'; \
    ! ldd /usr/local/bin/php /usr/lib/apache2/modules/libphp.so "$(php -r 'echo ini_get("extension_dir");')"/*.so | grep -q 'not found'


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
      echo "php:8.6-apache base image; https://github.com/sinerova/fivefilters-full-text-rss-docker is the php-build stage of"; \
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
    PHP_INI_DIR=/usr/local/etc/php \
    APACHE_CONFDIR=/etc/apache2 \
    APACHE_ENVVARS=/etc/apache2/envvars

# The runtime as one layer, so the toolchain purged in runtime-os is not in a lower layer either. It changes
# only when the base image, PHP or the packages change.
COPY --from=runtime-os / /

# This repository's files, each in a small layer, least often changed first where the order allows: a change
# rebuilds its own layer and those after it, never the runtime layer. (COPY --link would not decouple them
# further: with --chmod, BuildKit makes a plain copy.)
COPY --chown=root:root --chmod=0644 docker/php.ini /usr/local/etc/php/conf.d/zz-ftr.ini
COPY --chown=root:root --chmod=0644 docker/ports.conf /etc/apache2/ports.conf
COPY --chown=root:root --chmod=0644 docker/mpm_prefork.conf /etc/apache2/mods-available/mpm_prefork.conf
COPY --chown=root:root --chmod=0644 docker/ftr-site.conf /etc/apache2/sites-available/000-default.conf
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
    chmod 0755 /var/www/html/site_config/custom && \
    apache2ctl -t

# No licenses label: the image mixes several licences.
# See docs/LICENSING.md. Pass --build-arg IMAGE_SOURCE=<public repository URL> to set the source label.
# Declared after the RUN, which would otherwise rerun when IMAGE_SOURCE changes.
ARG IMAGE_SOURCE="https://github.com/sinerova/fivefilters-full-text-rss-docker"
LABEL org.opencontainers.image.title="Full-Text RSS (FiveFilters) - hardened fork" \
      org.opencontainers.image.description="Maintained PHP 8.6 fork of FiveFilters Full-Text RSS 3.8; bundled components carry their own licences; source code of the binaries: the same tag with -source appended" \
      org.opencontainers.image.source="${IMAGE_SOURCE}"

STOPSIGNAL SIGWINCH
USER www-data

EXPOSE 8080
VOLUME ["/var/www/html/cache"]

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD ["php", "-r", "$c=stream_context_create(['http'=>['timeout'=>3,'ignore_errors'=>true]]); $b=@file_get_contents('http://127.0.0.1:8080/robots.txt',false,$c); exit(($b!==false && ($h=http_get_last_response_headers()) && strpos($h[0],' 200 ')!==false)?0:1);"]

ENTRYPOINT ["docker-php-entrypoint"]
CMD ["apache2-foreground"]
