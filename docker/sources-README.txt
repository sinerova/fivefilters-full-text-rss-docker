Source code for a Full-Text RSS image
=====================================

This image contains no program. It is the complete corresponding source code of the binaries
in the Full-Text RSS image with the same tag minus "-source", for the same platform:
ghcr.io/sinerova/fivefilters-full-text-rss:<tag> (built from
https://github.com/sinerova/fivefilters-full-text-rss-docker). The GPL and LGPL require that
source code to be available wherever the binaries are distributed.

debian/
    The Debian source package of every Debian package installed in the image, at the version
    installed: each .dsc and the files it lists. Unpack one with "dpkg-source -x <file>.dsc".
    PACKAGES.tsv lists each installed binary package, its version, its source package and the
    source version. SOURCES.tsv lists each source package and where it was fetched from
    (deb.debian.org, or snapshot.debian.org for versions the archive no longer carries).

php/
    The PHP source archive that the image's PHP was compiled from (the one in the php:8.6-apache
    base image, https://github.com/docker-library/php), its signature from php.net, and
    BUILD-INFO.txt with the configure command and who compiled PHP ("Build Provider"). When the
    Dockerfile of https://github.com/sinerova/fivefilters-full-text-rss-docker compiled it (with
    libedit instead of GNU Readline), that Dockerfile is here too: its php-build stage is the
    build script. The sodium and tidy extensions were compiled from the same archive; OPcache is part of the PHP binary.

SHA256SUMS
    The SHA-256 checksum of every other file here. Check them with "sha256sum -c SHA256SUMS".

The application (Full-Text RSS, GNU AGPL v3 or later) is PHP source code. It is in the image
itself, under /var/www/html. The image's licence texts are listed in
/usr/local/share/doc/SOURCE-CODE.txt in the image.
