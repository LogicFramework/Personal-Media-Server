#!/bin/sh
set -e

mkdir -p writable/cache writable/logs writable/session writable/uploads writable/debugbar /var/cache/pms
composer install --no-interaction --no-progress
chown -R www-data:www-data writable /var/cache/pms

exec docker-php-entrypoint "$@"
