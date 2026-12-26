#!/bin/bash
# Starts PHP-FPM and nginx and stays in the foreground as PID 1. If either one exits, stops the other and exits
# with a failure, so that the container stops (and restarts, under a restart policy). On SIGTERM or SIGINT,
# asks both to finish their requests and stop (SIGQUIT), and exits with 0.
set -u

# The image takes no command. Without this, "docker run IMAGE php -v" would start the servers and never return.
if [ "$#" -gt 0 ]; then
    echo "entrypoint: this image takes no command (got: $*). To run a program in it: docker run --rm --entrypoint PROGRAM IMAGE [ARGUMENTS]" >&2
    exit 64
fi

stopping=0
trap 'stopping=1' TERM INT

php-fpm --nodaemonize &
fpm=$!
nginx -e stderr -g 'daemon off;' &
web=$!

# Returns when either child exits, or early when a trapped signal arrives.
[ "$stopping" = 1 ] || wait -n "$fpm" "$web"
status=$?

kill -QUIT "$fpm" "$web" 2>/dev/null
for pid in "$fpm" "$web"; do
    while kill -0 "$pid" 2>/dev/null; do
        wait "$pid"
    done
done

if [ "$stopping" = 1 ]; then
    exit 0
fi
echo "entrypoint: php-fpm or nginx exited with status $status, stopping the container" >&2
exit $(( status == 0 ? 1 : status ))
