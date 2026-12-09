#!/bin/sh
set -e

mkdir -p writable/cache writable/logs writable/session writable/uploads writable/debugbar /var/cache/pms /media/import
composer install --no-interaction --no-progress
chown -R www-data:www-data writable /var/cache/pms
chown www-data:www-data /media/import

exec docker-php-entrypoint "$@"
