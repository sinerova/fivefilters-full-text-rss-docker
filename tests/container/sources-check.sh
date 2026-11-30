#!/usr/bin/env bash
# Checks that a source image holds the complete source code of the binaries in an image.
# Usage: tests/container/sources-check.sh <image> <source image> [platform]
# Example: tests/container/sources-check.sh ftr:test ftr:test-source linux/amd64
# Works with Docker or Podman (CONTAINER_CLI=podman). Both images must be local or pullable.
#
# It fails when:
# - a file in the source image does not match its SHA256SUMS entry,
# - an installed Debian package has no complete source package (every file its .dsc lists, with
#   the SHA-256 the .dsc gives) at the installed source version,
# - the PHP archive is missing, is not the version the image runs, or lacks an extension the image
#   loads,
# - the image contains a compiled binary that is neither from a Debian package nor from PHP's build.
set -euo pipefail
IMG=${1:?usage: $0 <image> <source image> [platform]}
SRC=${2:?usage: $0 <image> <source image> [platform]}
PLATFORM=${3:-}
CTR=${CONTAINER_CLI:-docker}
plat=()
[ -n "$PLATFORM" ] && plat=(--platform "$PLATFORM")

W=$(mktemp -d)
NAME="ftr-sources-check-$$"
cleanup() { "$CTR" rm -f "$NAME" >/dev/null 2>&1 || true; rm -rf "$W"; }
trap cleanup EXIT
fail=0
ok()  { echo "PASS: $1"; }
bad() { echo "FAIL: $1"; fail=1; }
run() { "$CTR" run --rm "${plat[@]}" --user 0 --entrypoint "$1" "$IMG" "${@:2}"; }

"$CTR" create "${plat[@]}" --name "$NAME" "$SRC" none >/dev/null
"$CTR" cp "$NAME:/sources" "$W/"
S="$W/sources"

# 1. Checksums of everything in the source image.
if [ -s "$S/SHA256SUMS" ] && (cd "$S" && sha256sum -c --quiet --strict SHA256SUMS); then
  listed=$(wc -l < "$S/SHA256SUMS"); present=$(cd "$S" && find . -type f ! -name SHA256SUMS | wc -l)
  if [ "$listed" -eq "$present" ]; then ok "all $present files match SHA256SUMS"; else bad "SHA256SUMS lists $listed files, $present are present"; fi
else
  bad "SHA256SUMS is missing or does not match"
fi

# 2. A complete Debian source package for every installed package, at the installed source version.
run dpkg-query -W -f='${db:Status-Status}\t${source:Package}\t${source:Version}\n' |
  awk -F'\t' '$1 == "installed" { print $2 "\t" $3 }' | sort -u > "$W/wanted"
missing=0
while IFS=$'\t' read -r src ver; do
  dsc="$S/debian/${src}_${ver#[0-9]*:}.dsc"
  if [ ! -f "$dsc" ]; then echo "  no source package for $src $ver"; missing=$((missing + 1)); continue; fi
  n=0
  while read -r sum name; do
    n=$((n + 1))
    if [ ! -f "$S/debian/$name" ] || ! echo "$sum  $S/debian/$name" | sha256sum -c --quiet - 2>/dev/null; then
      echo "  $src $ver: $name is missing or does not match its .dsc"; missing=$((missing + 1))
    fi
  done < <(awk '/^Checksums-Sha256:/ { f = 1; next } f && /^ / { print $1, $3; next } { f = 0 }' "$dsc")
  [ "$n" -gt 0 ] || { echo "  $src $ver: the .dsc lists no files"; missing=$((missing + 1)); }
done < "$W/wanted"
if [ "$missing" -eq 0 ]; then ok "a complete source package for each of the $(wc -l < "$W/wanted") installed source packages"; else bad "$missing source package problems"; fi

# 3. The PHP source archive: the version the image runs, with the extensions it loads.
v=$(run php -r 'echo PHP_VERSION;')
tarball="$S/php/php-$v.tar.xz"
if [ -f "$tarball" ] && tar -xJOf "$tarball" "php-$v/main/php_version.h" | grep -q "PHP_VERSION \"$v\""; then
  ok "PHP $v source archive"
else
  bad "no PHP $v source archive"
fi
exts=$(run sh -c 'cd "$(php -r "echo ini_get(\"extension_dir\");")" && ls *.so' | sed 's/\.so$//')
tar -tJf "$tarball" 2>/dev/null | grep -oE "^php-$v/ext/[^/]+/$" | sed 's#.*/ext/##; s#/$##' | sort -u > "$W/exts" || true
absent=""
for e in $exts; do grep -qx "$e" "$W/exts" || absent="$absent $e"; done
if [ -z "$absent" ]; then ok "the PHP archive has the source of each shared extension ($(echo $exts))"; else bad "extensions without source in the PHP archive:$absent"; fi
[ -f "$S/php/BUILD-INFO.txt" ] && grep -q 'Configure Command' "$S/php/BUILD-INFO.txt" && ok "PHP configure command recorded" || bad "php/BUILD-INFO.txt has no configure command"
# When this repository's Dockerfile compiled PHP (php-build stage), that Dockerfile is the build script.
if grep -qx 'Build Provider => https://github.com/sinerova/fivefilters-full-text-rss-docker' "$S/php/BUILD-INFO.txt" 2>/dev/null; then
  grep -q '^FROM .* AS php-build$' "$S/php/Dockerfile" 2>/dev/null && ok "the Dockerfile that compiled PHP is included" || bad "PHP was compiled by this repository's Dockerfile, but php/Dockerfile is missing"
fi

# 4. Every compiled binary in the image is from a Debian package or from PHP's build.
others=$(run sh -c '
  cat /var/lib/dpkg/info/*.list | sort -u > /tmp/owned
  ext=$(php -r "echo ini_get(\"extension_dir\");")
  find / -xdev -type f \( -perm -u+x -o -name "*.so*" \) 2>/dev/null | while read -r f; do
    [ "$(head -c 4 "$f" 2>/dev/null | tail -c 3)" = ELF ] && echo "$f"
  done | sort | comm -23 - /tmp/owned |
    grep -vxE "/usr/local/bin/php|/usr/lib/apache2/modules/libphp\.so|$ext/[a-z_]+\.so" || true')
if [ -z "$others" ]; then ok "no compiled binary outside Debian packages and PHP's build"; else bad "binaries with no source in the source image:"; echo "$others" | sed 's/^/  /'; fi

# 5. The image says where its source code is. Images published before 2026-11-30 (3.8.3-hardened and
# older) do not; docs/LICENSING.md and the release notes do. Check those with REQUIRE_DIRECTIONS=0.
if [ "${REQUIRE_DIRECTIONS:-1}" = 0 ]; then
  echo "SKIP: directions in the image (REQUIRE_DIRECTIONS=0)"
elif run grep -q -- '-source' /usr/local/share/doc/SOURCE-CODE.txt 2>/dev/null; then
  ok "the image points to its source image"
else
  bad "/usr/local/share/doc/SOURCE-CODE.txt is missing"
fi

exit $fail
