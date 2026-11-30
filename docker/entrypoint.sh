#!/bin/sh
# Container start: refuse to run without an application key, apply migrations, cache the configuration.
set -e
if [ -z "$APP_KEY" ]; then
  echo "APP_KEY is empty: run 'make bootstrap' (or 'php artisan key:generate --show') and set it in .env." >&2
  exit 1
fi
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
chown -R www-data:www-data storage bootstrap/cache
exec docker-php-entrypoint "$@"
