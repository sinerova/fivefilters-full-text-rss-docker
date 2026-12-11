#!/usr/bin/env bash
# Collects the Debian source packages of every package installed in an image, at the exact
# versions installed. Used by the "sources" target in the Dockerfile (see docs/LICENSING.md, "Source code").
#
# Usage: collect-sources <dpkg admin dir of the image> <dir for source files> <dir for the lists>
#
# Each source package (its .dsc and every file the .dsc lists) comes from the Debian archive in
# /etc/apt, where apt checks it against the signed Sources index: all of them in one apt-get call, so
# that apt downloads them in parallel, then one by one any that call did not fetch completely. A
# version the archive no longer carries comes from snapshot.debian.org instead, each file fetched by
# its SHA-1 and checked against it. Every file a .dsc lists is then checked against the SHA-256 in
# that .dsc. The script fails if any source package cannot be fetched completely, so a source image
# is never published incomplete.
set -euo pipefail

admin=$1 src_out=$2 meta_out=$3
mkdir -p "$src_out" "$meta_out"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# Installed binary packages with their source package. A source version can differ from the binary
# version (binNMUs), so the source fields are what matters.
dpkg-query --admindir="$admin" -W \
  -f='${db:Status-Status}\t${binary:Package}\t${Version}\t${source:Package}\t${source:Version}\n' |
  awk -F'\t' '$1 == "installed" { print $2 "\t" $3 "\t" $4 "\t" $5 }' | sort > "$meta_out/PACKAGES.tsv"
cut -f3,4 "$meta_out/PACKAGES.tsv" | sort -u > "$work/sources"
test -s "$work/sources"

# <source>_<version without the epoch>.dsc
dsc_path() { printf '%s/%s_%s.dsc' "$src_out" "$1" "${2#[0-9]*:}"; }

# The files a .dsc lists, as "sha256 name" lines.
dsc_files() { awk '/^Checksums-Sha256:/ { f = 1; next } f && /^ / { print $1, $3; next } { f = 0 }' "$1"; }

verify_dsc() {
  local dsc=$1 n=0 sum name
  while read -r sum name; do
    [ -f "$src_out/$name" ] || { echo "missing $name, listed in $dsc" >&2; return 1; }
    echo "$sum  $src_out/$name" | sha256sum -c --quiet - || return 1
    n=$((n + 1))
  done < <(dsc_files "$dsc")
  [ "$n" -gt 0 ] || { echo "no Checksums-Sha256 field in $dsc" >&2; return 1; }
}

# apt-get source <package>=<version>..., in $src_out
from_archive() {
  (cd "$src_out" && apt-get source --download-only -qq -o Acquire::Retries=5 "$@") </dev/null >"$work/apt.log" 2>&1
}

uri() { jq -rn --arg s "$1" '$s | @uri'; }

from_snapshot() {
  local json hash name
  json=$(curl -fsSL --retry 5 --retry-all-errors \
    "https://snapshot.debian.org/mr/package/$(uri "$1")/$(uri "$2")/srcfiles?fileinfo=1" </dev/null) || return 1
  while read -r hash name; do
    curl -fsSL --retry 5 --retry-all-errors -o "$src_out/$name" "https://snapshot.debian.org/file/$hash" </dev/null || return 1
    echo "$hash  $src_out/$name" | sha1sum -c --quiet - || return 1
  done < <(jq -r '.fileinfo | to_entries[] | "\(.key) \(.value[0].name)"' <<<"$json")
}

# All at once first. apt stops before downloading anything if one of them is not in the archive; the
# loop below then fetches each package on its own.
mapfile -t wanted < <(awk -F'\t' '{ print $1 "=" $2 }' "$work/sources")
from_archive "${wanted[@]}" || echo "apt-get source did not fetch every package at once; fetching them one by one" >&2

: > "$meta_out/SOURCES.tsv"
while IFS=$'\t' read -r src ver; do
  dsc=$(dsc_path "$src" "$ver")
  how=deb.debian.org
  if ! { [ -f "$dsc" ] && verify_dsc "$dsc" 2>/dev/null; }; then
    if from_archive "$src=$ver" && [ -f "$dsc" ]; then
      :
    elif from_snapshot "$src" "$ver" && [ -f "$dsc" ]; then
      how=snapshot.debian.org
    else
      echo "cannot fetch the source package $src $ver" >&2
      cat "$work/apt.log" >&2
      exit 1
    fi
    verify_dsc "$dsc" || { echo "source package $src $ver is incomplete or corrupt" >&2; exit 1; }
  fi
  printf '%s\t%s\t%s\n' "$src" "$ver" "$how" >> "$meta_out/SOURCES.tsv"
done < "$work/sources"

# Nothing else may be in the directory: every file is a .dsc or listed by one.
for dsc in "$src_out"/*.dsc; do basename "$dsc"; dsc_files "$dsc" | cut -d' ' -f2; done | sort -u > "$work/expected"
(cd "$src_out" && ls -A) | sort > "$work/present"
if ! diff -u "$work/expected" "$work/present" >&2; then
  echo "unexpected or missing files in $src_out" >&2
  exit 1
fi

echo "collected $(wc -l < "$meta_out/SOURCES.tsv") source packages for $(wc -l < "$meta_out/PACKAGES.tsv") installed packages:" \
  "$(grep -c deb.debian.org "$meta_out/SOURCES.tsv" || true) from deb.debian.org," \
  "$(grep -c snapshot.debian.org "$meta_out/SOURCES.tsv" || true) from snapshot.debian.org"
