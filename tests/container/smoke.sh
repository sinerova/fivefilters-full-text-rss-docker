#!/usr/bin/env bash
# Container smoke test. Usage: tests/container/smoke.sh [image]   (default: ftr:test)
# Works with Docker or Podman. Set CONTAINER_CLI=podman (or docker) to choose one.
# Starts the image with the same restrictions as compose.yml and checks that it runs
# unprivileged, writes only to the intended paths, and serves its endpoints.
set -u
IMG="${1:-ftr:test}"
NAME="ftr-smoke-$$"
fail=0
ok()  { echo "PASS: $1"; }
bad() { echo "FAIL: $1"; fail=1; }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }

if [ -n "${CONTAINER_CLI:-}" ]; then
  CTR="$CONTAINER_CLI"
elif command -v docker >/dev/null 2>&1; then
  CTR=docker
elif command -v podman >/dev/null 2>&1; then
  CTR=podman
else
  echo "Neither docker nor podman was found in PATH." >&2
  exit 2
fi
echo "Using container CLI: $CTR"

cleanup() { "$CTR" rm -f "$NAME" >/dev/null 2>&1; "$CTR" volume rm "$NAME-cache" "$NAME-custom" >/dev/null 2>&1; }
trap cleanup EXIT

"$CTR" run -d --name "$NAME" --read-only --tmpfs /tmp --tmpfs /run/apache2 --tmpfs /var/lock/apache2 \
  --cap-drop ALL --security-opt no-new-privileges -v "$NAME-cache:/var/www/html/cache" -v "$NAME-custom:/var/www/html/site_config/custom" "$IMG" >/dev/null

# Podman ignores HEALTHCHECK in OCI-format images, so fall back to the same probe the image uses.
health() {
  s=$("$CTR" inspect -f '{{.State.Health.Status}}' "$NAME" 2>/dev/null)
  if [ -n "$s" ] && [ "$s" != "<nil>" ]; then echo "$s"; return; fi
  if "$CTR" exec "$NAME" php -d allow_url_fopen=1 -r '$c=stream_context_create(["http"=>["timeout"=>3,"ignore_errors"=>true]]); $b=@file_get_contents("http://127.0.0.1:8080/robots.txt",false,$c); exit(($b!==false && ($h=http_get_last_response_headers()) && strpos($h[0]," 200 ")!==false)?0:1);' >/dev/null 2>&1; then
    echo healthy
  else
    echo unhealthy
  fi
}

for i in $(seq 1 30); do
  [ "$(health)" = healthy ] && break
  sleep 2
done
check "container is healthy" '[ "$(health)" = healthy ]'

ex() { "$CTR" exec "$NAME" sh -c "$1"; }
http() { ex "curl -s -o /tmp/body -w '%{http_code}' \"$1\"" 2>/dev/null || ex "php -d allow_url_fopen=1 -r '
\$c = stream_context_create([\"http\" => [\"ignore_errors\" => true]]);
file_get_contents(\"$1\", false, \$c); preg_match(\"#\\s(\\d{3})\\s#\", http_get_last_response_headers()[0], \$m); echo \$m[1];'"; }

check "no process runs as root" '[ -n "$(ex "ps -eo user=")" ] && [ -z "$(ex "ps -eo user=" | grep -w root)" ]'
check "app code is not writable" '! ex "touch /var/www/html/index.php 2>/dev/null"'
check "bundled site rules are not writable" '! ex "touch /var/www/html/site_config/standard/x 2>/dev/null"'
check "cache is writable" 'ex "touch /var/www/html/cache/rss/w"'
check "custom rules dir is writable" 'ex "touch /var/www/html/site_config/custom/w"'
check "root fs is read-only elsewhere" '! ex "touch /etc/x 2>/dev/null"'

# Write footprint: after serving requests, nothing outside the allowed paths changed.
BASE=http://127.0.0.1:8080
check "index returns 200" '[ "$(http $BASE/index.php)" = 200 ]'
check "extract.php answers (no url -> 4xx/200 not 5xx)" 'c=$(http "$BASE/extract.php"); [ "$c" -lt 500 ]'
check "feed rejects loopback with 400" '[ "$(http "$BASE/makefulltextfeed.php?url=http://127.0.0.1/")" = 400 ]'
check "feed rejects metadata IP with 400" '[ "$(http "$BASE/makefulltextfeed.php?url=http://169.254.169.254/")" = 400 ]'
check "feed rejects file:// with 400" '[ "$(http "$BASE/makefulltextfeed.php?url=file:///etc/passwd")" = 400 ]'
http "$BASE/makefulltextfeed.php?url=http://10.0.0.5/" >/dev/null
check "blocked body is generic" '[ "$(ex "cat /tmp/body")" = "This URL cannot be fetched" ]'
check "extract.php rejects loopback with 400" '[ "$(http "$BASE/extract.php?url=http://127.0.0.1/")" = 400 ]'
check "/cache is not served" '[ "$(http $BASE/cache/)" = 403 ]'
check "/site_config is not served" '[ "$(http $BASE/site_config/)" = 403 ]'
check "/libraries is not served" '[ "$(http $BASE/libraries/)" = 403 ]'
check "/libraries PHP file is not served" '[ "$(http $BASE/libraries/simplepie/autoloader.php)" = 403 ]'
check "/cleancache.php is not served" '[ "$(http $BASE/cleancache.php)" = 403 ]'
check "/config.php is not served" '[ "$(http $BASE/config.php)" = 403 ]'
check "/custom_config.php is not served" '[ "$(http $BASE/custom_config.php)" = 403 ]'
check "/ubuntu-16.04.pp is not served" '[ "$(http $BASE/ubuntu-16.04.pp)" = 403 ]'
check "/changelog.txt is not served" '[ "$(http $BASE/changelog.txt)" = 403 ]'
check "/UPDATING.txt is not served" '[ "$(http $BASE/UPDATING.txt)" = 403 ]'
check "/README.txt is not served" '[ "$(http $BASE/README.txt)" = 403 ]'
check "/admin/require_login.php is not served" '[ "$(http $BASE/admin/require_login.php)" = 403 ]'
check "/admin/update.php is not served" '[ "$(http $BASE/admin/update.php)" = 403 ]'
check "PATH_INFO bypass on internal PHP files is blocked" '[ "$(http $BASE/config.php/x)" = 403 ] && [ "$(http $BASE/cleancache.php/x)" = 403 ] && [ "$(http $BASE/custom_config.php/x)" = 403 ] && [ "$(http $BASE/admin/require_login.php/x)" = 403 ] && [ "$(http $BASE/admin/session_csrf.php/x)" = 403 ] && [ "$(http $BASE/admin/template.php/x)" = 403 ] && [ "$(http $BASE/admin/update.php/x)" = 403 ]'
check "array url query parameter returns 400 not 500" '[ "$(http "$BASE/makefulltextfeed.php?url[]=http://example.com")" = 400 ]'
check "allow_url_fopen is off and OPcache timestamps are disabled" 'ex "php -r \"exit((!ini_get(\\\"allow_url_fopen\\\") && ini_get(\\\"opcache.validate_timestamps\\\") === \\\"0\\\") ? 0 : 1);\""'
check "security headers and CSP are sent on index.php and admin/login.php" 'ex "php -d allow_url_fopen=1 -r \"@file_get_contents(\\\"http://127.0.0.1:8080/index.php\\\"); \\\$h1=implode(\\\"\\n\\\", http_get_last_response_headers() ?? []); @file_get_contents(\\\"http://127.0.0.1:8080/admin/login.php\\\"); \\\$h2=implode(\\\"\\n\\\", http_get_last_response_headers() ?? []); exit((stripos(\\\$h1, \\\"X-Frame-Options: DENY\\\") !== false && stripos(\\\$h1, \\\"X-Content-Type-Options: nosniff\\\") !== false && stripos(\\\$h1, \\\"Content-Security-Policy:\\\") !== false && stripos(\\\$h2, \\\"Content-Security-Policy:\\\") !== false) ? 0 : 1);\""'
check "build toolchain is purged from runtime image" '! ex "command -v gcc || command -v g++ || command -v make || test -e /usr/src/php.tar.xz"'
check "PHP licence texts are kept (PHP with the Zend Engine, TSRM)" 'ex "grep -q \"Redistribution and use in source and binary forms\" /usr/local/share/doc/php/LICENSE && test -s /usr/local/share/doc/php/TSRM/LICENSE && test -s /usr/local/share/doc/php/ext/mbstring/libmbfl/LICENSE"'
check "PHP uses libedit, not GNU Readline (GPL-3)" 'ex "php -i | grep -qx \"Readline library => EditLine wrapper\"" && ! ex "ldd /usr/local/bin/php /usr/lib/apache2/modules/libphp.so | grep -q libreadline" && ! ex "dpkg-query -W -f=\"\\\${db:Status-Status}\\n\" \"libreadline*\" 2>/dev/null | grep -qx installed"'
check "the image says where its source code is" 'ex "grep -q -- \"-source\" /usr/local/share/doc/SOURCE-CODE.txt"'
check "PHP is 8.6 and has mbstring, OPcache and sodium (the 8.6 base image has no mbstring)" 'ex "php -v | grep -q \"^PHP 8\\.6\\.\"" && ex "php -m | grep -qix mbstring" && ex "php -m | grep -qix \"Zend OPcache\"" && ex "php -m | grep -qix sodium"'
check "admin is disabled without a password" 'ex "php -r \"require \\\"/var/www/html/config.php\\\"; exit(\\\$options->admin_credentials[\\\"password\\\"]===\\\"\\\" ? 0 : 1);\""'
check "still healthy after requests" '[ "$(health)" = healthy ]'

# Podman reports the /etc directory itself as changed at startup (before any request); entries under /etc still count.
changed=$("$CTR" diff "$NAME" | grep -vxE 'C /etc' | grep -vE ' /(tmp|run|var/lock|var/www/html/cache|var/www/html/site_config/custom)(/|$)' | grep -vE ' /(run|var/lock|var/run)' || true)
check "no filesystem changes outside intended paths" '[ -z "$changed" ]'
[ -n "$changed" ] && echo "$changed"

exit $fail
