#!/bin/sh
# Start of every app container (php-fpm, scheduler). The php-fpm one migrates (RUN_MIGRATIONS=true).
set -e
cd /var/www/html

if [ -z "$APP_KEY" ]; then
  echo "APP_KEY is missing in .env" >&2
  exit 1
fi

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
  tries=0
  until php artisan migrate --force --no-interaction; do
    tries=$((tries + 1))
    [ "$tries" -ge 20 ] && { echo "Database not reachable." >&2; exit 1; }
    echo "Waiting for the database..."
    sleep 3
  done
fi

php artisan config:cache --no-interaction
php artisan route:cache --no-interaction || true
php artisan view:cache --no-interaction

exec "$@"
