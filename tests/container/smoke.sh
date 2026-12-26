#!/usr/bin/env bash
# Container smoke test. Usage: tests/container/smoke.sh [image]   (default: ftr:test)
# Works with Docker or Podman. Set CONTAINER_CLI=podman (or docker) to choose one.
# Starts the image with the same restrictions as compose.yml and checks that it runs
# unprivileged, writes only to the intended paths, and serves its endpoints and nothing else.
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

cleanup() {
  "$CTR" rm -f "$NAME" "$NAME-admin" "$NAME-kill" "$NAME-command" >/dev/null 2>&1
  "$CTR" volume rm "$NAME-cache" "$NAME-custom" >/dev/null 2>&1
}
trap cleanup EXIT

# start NAME [run options]: the restrictions of compose.yml.
start() {
  local name=$1; shift
  "$CTR" run -d --name "$name" --read-only --tmpfs /tmp --cap-drop ALL --security-opt no-new-privileges "$@" "$IMG" >/dev/null
}
start "$NAME" -v "$NAME-cache:/var/www/html/cache" -v "$NAME-custom:/var/www/html/site_config/custom"
# The containers of the last sections start now too, so that the test waits once for the health checks, not three times.
start "$NAME-admin" -e FTR_ADMIN_PASSWORD=smoke-test-password -e ftr_allowed_hosts=example.org
start "$NAME-kill"

# Podman ignores HEALTHCHECK in OCI-format images, so fall back to the same probe the image uses.
health() {
  s=$("$CTR" inspect -f '{{.State.Health.Status}}' "$1" 2>/dev/null)
  if [ -n "$s" ] && [ "$s" != "<nil>" ]; then echo "$s"; return; fi
  if "$CTR" exec "$1" curl -fsS -o /dev/null --max-time 3 http://127.0.0.1:8081/fpm-ping >/dev/null 2>&1; then
    echo healthy
  else
    echo unhealthy
  fi
}
healthy() {
  for _ in $(seq 1 240); do
    [ "$(health "$1")" = healthy ] && return 0
    sleep 0.25
  done
  return 1
}
check "container is healthy" 'healthy "$NAME"'

# ex COMMAND: runs it with sh -c in the container, with its output and exit status. All commands go through one
# "exec" that stays open, because starting an exec takes much longer than most of the commands. Each command is sent
# as a line of base64; its output ends with a line of the marker and the status.
MARK="ftr-smoke-end-$$-$RANDOM"
coproc SESSION { "$CTR" exec -i "$NAME" sh -c 'while read -r c; do sh -c "$(echo "$c" | base64 -d)" </dev/null; printf "\n%s %s\n" "$0" "$?"; done' "$MARK"; }
exec 7<&"${SESSION[0]}" 8>&"${SESSION[1]}" # unlike SESSION, open in subshells too
trap 'echo "FAIL: the session in the container closed" >&2; exit 1' PIPE
ex() {
  local line out=
  printf '%s\n' "$(printf '%s' "$1" | base64 | tr -d '\n')" >&8
  # Read all of it before printing: a reader that stops early (grep -q) must not leave output for the next command.
  while IFS= read -r line <&7; do
    if [ "${line% *}" = "$MARK" ]; then printf '%s' "$out"; return "${line##* }"; fi
    out+=$line$'\n'
  done
  return 125
}
# Status code of a GET request; the body is left in /tmp/body.
http() { ex "curl -s -o /tmp/body -w '%{http_code}' \"$1\""; }
# Response header lines of a GET request (extra curl options after the URL).
headers() { local u=$1; shift; ex "curl -s -D - -o /dev/null $* \"$u\"" | tr -d '\r'; }
# A path that matches no location: 404 from nginx, and never PHP source.
unserved() { [ "$(http "$BASE$1")" = 404 ] && ! ex "grep -q '<?php' /tmp/body"; }
# The user ids of all processes, and their names.
uids() { ex 'grep -h "^Uid:" /proc/[0-9]*/status' | awk '{ print $2 }'; }
procs() { ex 'cat /proc/[0-9]*/comm'; }

check "php-fpm and nginx are running" 'p=$(procs); echo "$p" | grep -q "^php-fpm" && echo "$p" | grep -qx nginx'
check "no process runs as root" 'u=$(uids); [ -n "$u" ] && ! echo "$u" | grep -qx 0'
check "app code is not writable" '! ex "touch /var/www/html/index.php 2>/dev/null"'
check "bundled site rules are not writable" '! ex "touch /var/www/html/site_config/standard/x 2>/dev/null"'
check "cache is writable" 'ex "touch /var/www/html/cache/rss/w"'
check "custom rules dir is writable" 'ex "touch /var/www/html/site_config/custom/w"'
check "root fs is read-only elsewhere" '! ex "touch /etc/x 2>/dev/null"'
check "PHP-FPM listens on a socket only its user can use" '[ "$(ex "stat -c %a:%U /tmp/php-fpm.sock")" = 600:www-data ]'

BASE=http://127.0.0.1:8080
check "index returns 200" '[ "$(http $BASE/index.php)" = 200 ]'
check "/ is index.php" '[ "$(http $BASE/)" = 200 ] && ex "grep -q \"modified version\" /tmp/body"'
check "extract.php answers (no url -> 4xx/200 not 5xx)" 'c=$(http "$BASE/extract.php"); [ "$c" -lt 500 ]'
check "feed rejects loopback with 400" '[ "$(http "$BASE/makefulltextfeed.php?url=http://127.0.0.1/")" = 400 ]'
check "feed rejects metadata IP with 400" '[ "$(http "$BASE/makefulltextfeed.php?url=http://169.254.169.254/")" = 400 ]'
check "feed rejects file:// with 400" '[ "$(http "$BASE/makefulltextfeed.php?url=file:///etc/passwd")" = 400 ]'
http "$BASE/makefulltextfeed.php?url=http://10.0.0.5/" >/dev/null
check "blocked body is generic" '[ "$(ex "cat /tmp/body")" = "This URL cannot be fetched" ]'
check "extract.php rejects loopback with 400" '[ "$(http "$BASE/extract.php?url=http://127.0.0.1/")" = 400 ]'
check "array url query parameter returns 400 not 500" '[ "$(http "$BASE/makefulltextfeed.php?url[]=http://example.com")" = 400 ]'
check "/admin redirects to /admin/ (relative Location)" 'headers $BASE/admin | grep -qx "Location: /admin/"'
check "/admin/ is admin/index.php (403: no admin password)" '[ "$(http $BASE/admin/)" = 403 ] && [ "$(ex "cat /tmp/body")" = "Admin area is disabled." ]'
check "static files are served" '[ "$(http $BASE/css/bootstrap.min.css)" = 200 ] && [ "$(http $BASE/js/index.js)" = 200 ] && [ "$(http $BASE/images/agplv3.png)" = 200 ] && [ "$(http $BASE/admin/codemirror/LICENSE)" = 200 ]'
check "licence texts and robots.txt are served" '[ "$(http $BASE/robots.txt)" = 200 ] && [ "$(http $BASE/license.txt)" = 200 ] && [ "$(http $BASE/LICENSE-Apache-2.0.txt)" = 200 ]'
check "feed.xsl is served as XSLT" 'headers $BASE/css/feed.xsl | grep -qix "Content-Type: application/xslt+xml"'

# Internal state, bundled libraries, internal scripts, version-disclosing files, and PATH_INFO variants of
# every PHP file: none reaches PHP or is served as a file.
for p in /cache/ /cache/rss/ /site_config/ /site_config/standard/ /libraries/ /libraries/simplepie/autoloader.php \
  /cleancache.php /config.php /custom_config.php /custom_index.php /custom_init.php /ubuntu-16.04.pp /changelog.txt \
  /UPDATING.txt /README.txt /README.md /admin/require_login.php /admin/session_csrf.php \
  /admin/template.php /admin/x.txt /index.php/x /config.php/x /cleancache.php/x /custom_config.php/x \
  /makefulltextfeed.php/x /extract.php/x /admin/login.php/x /admin/require_login.php/x /admin/session_csrf.php/x \
  /admin/template.php/x /INDEX.PHP /Config.php /css/../config.php /css/%2e%2e/config.php \
  /.git/config; do
  check "$p is not served (404, no PHP source)" "unserved '$p'"
done
check "the FPM ping is not on the public port" '[ "$(http $BASE/fpm-ping)" = 404 ]'

check "index.php sends the security headers once, and a CSP" 'h=$(headers $BASE/index.php); [ "$(echo "$h" | grep -ci "^X-Frame-Options: DENY$")" = 1 ] && [ "$(echo "$h" | grep -ci "^X-Content-Type-Options: nosniff$")" = 1 ] && echo "$h" | grep -qix "Referrer-Policy: no-referrer" && echo "$h" | grep -qi "^Content-Security-Policy:"'
check "static files and 404s send the security headers" 'headers $BASE/css/feed.css | grep -qix "X-Frame-Options: DENY" && headers $BASE/config.php | grep -qix "X-Content-Type-Options: nosniff"'
check "admin/login.php sends a CSP" 'headers $BASE/admin/login.php | grep -qi "^Content-Security-Policy:"'
check "no version in the Server header, no X-Powered-By" 'h=$(headers $BASE/index.php); echo "$h" | grep -qx "Server: nginx" && ! echo "$h" | grep -qi "^X-Powered-By"'
check "HTML, CSS and XSLT are compressed" 'for u in /index.php /css/bootstrap.min.css /css/feed.xsl; do headers "$BASE$u" --compressed | grep -qix "Content-Encoding: gzip" || exit 1; done'
check "XML and JSON responses are compressed (configuration)" 't=$(ex "nginx -e stderr -T 2>/dev/null" | tr -s " \n" "  " | grep -o "gzip_types [^;]*"); for type in application/rss+xml application/xml text/xml application/json; do echo "$t " | grep -q " $type " || exit 1; done'
check "admin pages are not compressed (BREACH)" '! headers $BASE/admin/login.php --compressed | grep -qi "^Content-Encoding:"'
check "a request body over 1 MiB is refused" '[ "$(ex "head -c 1100000 /dev/zero | curl -s -o /dev/null -w %{http_code} --data-binary @- $BASE/index.php")" = 413 ]'

check "allow_url_fopen is off and OPcache timestamps are disabled" 'i=$(ex "php -i"); echo "$i" | grep -qx "allow_url_fopen => Off => Off" && echo "$i" | grep -qx "opcache.validate_timestamps => Off => Off"'
check "the image ships nothing in /tmp (the tmpfs hides it)" '[ -z "$("$CTR" run --rm --entrypoint ls "$IMG" -A /tmp)" ]'
check "build toolchain and apt are purged from runtime image" '! ex "command -v gcc || command -v g++ || command -v make || command -v apt-get || test -e /usr/src/php.tar.xz"'
check "PHP licence texts are kept (PHP with the Zend Engine, TSRM)" 'ex "grep -q \"Redistribution and use in source and binary forms\" /usr/local/share/doc/php/LICENSE && test -s /usr/local/share/doc/php/TSRM/LICENSE && test -s /usr/local/share/doc/php/ext/mbstring/libmbfl/LICENSE"'
check "Debian copyright files are kept" 'ex "test -s /usr/share/doc/nginx/copyright && test -s /usr/share/doc/libc6/copyright"'
check "PHP has no readline (neither GNU Readline nor libedit)" '! ex "php -m | grep -qix readline" && ! ex "ldd /usr/local/bin/php /usr/local/sbin/php-fpm | grep -qE \"libreadline|libedit\"" && ! ex "dpkg-query -W -f=\"\\\${db:Status-Status}\\n\" \"libreadline*\" \"libedit*\" 2>/dev/null | grep -qx installed"'
check "the image says where its source code is" 'ex "grep -q -- \"-source\" /usr/local/share/doc/SOURCE-CODE.txt"'
check "PHP is 8.6 (NTS) and has mbstring, OPcache and sodium (the 8.6 base image has no mbstring)" 'ex "php -v | grep -q \"^PHP 8\\.6\\..*(NTS)\"" && ex "php-fpm -v | grep -q \"(fpm-fcgi).*(NTS)\"" && ex "php -m | grep -qix mbstring" && ex "php -m | grep -qix \"Zend OPcache\"" && ex "php -m | grep -qix sodium"'
check "the command line can still start processes" 'ex "php -r \"exec(\\\"true\\\", \\\$o, \\\$r); exit(\\\$r);\""'
check "admin is disabled without a password" 'ex "php -r \"require \\\"/var/www/html/config.php\\\"; exit(\\\$options->admin_credentials[\\\"password\\\"]===\\\"\\\" ? 0 : 1);\"" && [ "$(http $BASE/admin/login.php)" = 403 ]'

# What a PHP-FPM worker sees, from a FastCGI request on its socket for a script in /tmp.
fpm_probe() {
  "$CTR" exec -i "$1" sh -c 'cat > /tmp/fcgi.php' <<'PHP'
<?php
file_put_contents('/tmp/probe.php', '<?php echo json_encode(["disabled" => ini_get("disable_functions"), "exec" => function_exists("exec"), "password" => getenv("FTR_ADMIN_PASSWORD"), "hosts" => getenv("ftr_allowed_hosts")]);');
$s = stream_socket_client('unix:///tmp/php-fpm.sock', $errno, $error, 3) or exit(1);
$record = static fn(int $type, string $body) => pack('CCnnCx', 1, $type, 1, strlen($body), 0) . $body;
$params = '';
foreach (['SCRIPT_FILENAME' => '/tmp/probe.php', 'SCRIPT_NAME' => '/probe.php', 'REQUEST_METHOD' => 'GET', 'SERVER_PROTOCOL' => 'HTTP/1.1'] as $k => $v) {
    $params .= chr(strlen($k)) . chr(strlen($v)) . $k . $v;
}
fwrite($s, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, '') . $record(5, ''));
$out = '';
while (strlen($header = (string)stream_get_contents($s, 8)) === 8) {
    $r = unpack('Cversion/Ctype/nid/nlength/Cpadding', $header);
    $body = $r['length'] ? (string)stream_get_contents($s, $r['length']) : '';
    stream_get_contents($s, $r['padding']);
    if ($r['type'] === 6) $out .= $body;
    if ($r['type'] === 3) break;
}
echo substr($out, strpos($out, "\r\n\r\n") + 4);
PHP
  "$CTR" exec "$1" php /tmp/fcgi.php
}
probe=$(fpm_probe "$NAME")
check "PHP-FPM workers cannot start processes (disable_functions)" 'echo "$probe" | grep -q "\"disabled\":\"exec,shell_exec,system,passthru,proc_open,popen,pcntl_exec\"" && echo "$probe" | grep -q "\"exec\":false"'
# A closed session never opens again, so this also covers the checks above that expect a command to fail.
check "the session for the commands above stayed open" 'ex true'
check "still healthy after requests" '[ "$(health "$NAME")" = healthy ]'

# Write footprint: after serving requests, nothing outside the allowed paths changed.
# Podman reports the /etc directory itself as changed at startup (before any request); entries under /etc still count.
changed=$("$CTR" diff "$NAME" | grep -vxE 'C /etc' | grep -vE ' /(tmp|run|var/tmp|var/www/html/cache|var/www/html/site_config/custom)(/|$)' || true)
check "no filesystem changes outside intended paths" '[ -z "$changed" ]'
[ -n "$changed" ] && echo "$changed"

# Environment: FTR_ADMIN_PASSWORD and ftr_* options reach PHP-FPM (clear_env = no), and the admin login works.
healthy "$NAME-admin"
probe=$(fpm_probe "$NAME-admin")
check "PHP-FPM workers get FTR_ADMIN_PASSWORD and ftr_* variables" 'echo "$probe" | grep -q "\"password\":\"smoke-test-password\"" && echo "$probe" | grep -q "\"hosts\":\"example.org\""'
# admin_login PASSWORD: logs in with the form's CSRF token; prints the login's status and redirect, then the
# status of admin/index.php with the session.
admin_login() {
  "$CTR" exec "$NAME-admin" sh -c '
    j=/tmp/jar-$$; b=http://127.0.0.1:8080/admin
    token=$(curl -s -c $j $b/login.php | sed -n "s/.*name=\"csrf_token\" value=\"\([0-9a-f]*\)\".*/\1/p")
    curl -s -b $j -c $j -o /dev/null -w "%{http_code} %{redirect_url} " --data "csrf_token=$token&username=admin&pass=$1" $b/login.php
    curl -s -b $j -o /dev/null -w "%{http_code}" $b/index.php' sh "$1"
}
check "admin login works with FTR_ADMIN_PASSWORD" '[ "$(admin_login smoke-test-password)" = "302 http://127.0.0.1:8080/admin/index.php 200" ]'
check "a wrong admin password is refused" '[ "$(admin_login wrong-password)" = "200  302" ]'
# Without ftr_allowed_hosts this address gets the SSRF guard's 400 (above); with it, the allowed_hosts check's 403.
check "ftr_allowed_hosts reaches PHP-FPM (other hosts are refused)" '[ "$("$CTR" exec "$NAME-admin" curl -s -o /dev/null -w %{http_code} "http://127.0.0.1:8080/makefulltextfeed.php?url=http://10.0.0.5/")" = 403 ]'

# A command is refused at once; the servers would otherwise start and "run IMAGE php -v" would never return.
timeout 20 "$CTR" run --rm --name "$NAME-command" "$IMG" php -v >/dev/null 2>&1
refused=$?
check "a command is refused (exit 64), not ignored" '[ "$refused" = 64 ]'

# Process supervision: the container stops when PHP-FPM dies, and stops cleanly and quickly on SIGTERM.
healthy "$NAME-kill"
# The master is the php-fpm process started by the entrypoint (PID 1); its title is not visible under emulation.
"$CTR" exec "$NAME-kill" sh -c 'for p in /proc/[0-9]*; do grep -q php-fpm $p/cmdline 2>/dev/null && grep -q "^PPid:[[:space:]]*1$" $p/status && kill -KILL ${p#/proc/}; done' >/dev/null 2>&1
for _ in $(seq 1 20); do [ "$("$CTR" inspect -f '{{.State.Running}}' "$NAME-kill")" = false ] && break; sleep 0.5; done
check "the container exits with a failure when PHP-FPM dies" '[ "$("$CTR" inspect -f "{{.State.Running}}" "$NAME-kill")" = false ] && [ "$("$CTR" inspect -f "{{.State.ExitCode}}" "$NAME-kill")" != 0 ]'
t0=$(date +%s)
"$CTR" stop -t 20 "$NAME" >/dev/null
elapsed=$(( $(date +%s) - t0 ))
check "SIGTERM stops the container cleanly (exit 0) within 10 s" '[ "$elapsed" -lt 10 ] && [ "$("$CTR" inspect -f "{{.State.ExitCode}}" "$NAME")" = 0 ]'

exit $fail
