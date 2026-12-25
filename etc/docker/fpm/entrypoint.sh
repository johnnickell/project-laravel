#!/usr/bin/env sh
set -eu

if [ -n "${PROJECT_LARAVEL_PREVIEW_HOST:-}" ]; then
    export APP_URL="https://$PROJECT_LARAVEL_PREVIEW_HOST" SESSION_SECURE_COOKIE=true
fi

# Explicit application commands must return their status, not start FPM.
if [ "$#" -gt 0 ]; then
    exec "$@"
fi

# Work around PHP bug 71880 by streaming FPM logs through a clean FIFO.
rm -f /tmp/stdout
mkfifo /tmp/stdout
chmod 777 /tmp/stdout

tail -f /tmp/stdout &
exec php-fpm --nodaemonize --pid /tmp/php-fpm.pid -d error_log=/tmp/stdout
