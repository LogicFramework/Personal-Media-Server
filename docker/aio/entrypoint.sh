#!/bin/bash
# Prepares the /data volume and the environment of every process, then starts the command.
set -euo pipefail

DATA=/data
PG_BIN=/usr/lib/postgresql/18/bin

mkdir -p "$DATA/db" "$DATA/config" "$DATA/cache" /run/pms /run/postgresql
mkdir -p "$DATA"/writable/{cache,logs,session,uploads,subtitles,debugbar}
chown postgres:postgres "$DATA/db" /run/postgresql
chmod 700 "$DATA/db"
chown -R www-data:www-data "$DATA/writable" "$DATA/cache"

# Secrets are created once, on the first start, and stay in the volume (never in the image,
# the repository or the logs). They are part of what a backup must hold.
EXTERNAL_PASSWORD="${PMS_DB_PASSWORD:-}"
SECRETS="$DATA/config/secrets.env"
if [ ! -s "$SECRETS" ]; then
    {
        printf 'PMS_DB_PASSWORD=%s\n' "$(php -r 'echo bin2hex(random_bytes(24));')"
        printf 'PMS_ENCRYPTION_KEY=hex2bin:%s\n' "$(php -r 'echo bin2hex(random_bytes(32));')"
    } > "$SECRETS"
fi
chmod 600 "$SECRETS"
# shellcheck disable=SC1090
. "$SECRETS"

if [ -n "${PMS_DB_HOST:-}" ]; then
    # An external database: its password comes from the environment.
    PMS_DB_PASSWORD="$EXTERNAL_PASSWORD"
elif [ ! -e "$DATA/db/PG_VERSION" ]; then
    runuser -u postgres -- "$PG_BIN/initdb" -D "$DATA/db" -E UTF8 --locale=C.UTF-8 \
        --auth-local=trust --auth-host=scram-sha-256 > /dev/null
fi

BASE_URL="${PMS_BASE_URL:-http://localhost:8080/}"
case "$BASE_URL" in */) ;; *) BASE_URL="$BASE_URL/" ;; esac

# The environment of the PHP processes, in one file the wrappers read (see pms-run). Variables with
# the prefixes of the application's own settings pass through; empty values are left out.
ENVFILE=/run/pms/env
{
    env | grep -E '^(pms_|metadata_|activity_|app_|cookie_|session_|database_|encryption_|CI_ENVIRONMENT=)' | while IFS='=' read -r k v; do
        [ -n "$v" ] && printf 'export %s=%q\n' "$k" "$v"
    done
    printf 'export CI_ENVIRONMENT=%q\n' "${CI_ENVIRONMENT:-production}"
    printf 'export app_baseURL=%q\n' "$BASE_URL"
    printf 'export database_default_DBDriver=Postgre\n'
    printf 'export database_default_hostname=%q\n' "${PMS_DB_HOST:-127.0.0.1}"
    printf 'export database_default_port=%q\n' "${PMS_DB_PORT:-5432}"
    printf 'export database_default_database=%q\n' "${PMS_DB_NAME:-pms}"
    printf 'export database_default_username=%q\n' "${PMS_DB_USER:-pms}"
    printf 'export database_default_password=%q\n' "$PMS_DB_PASSWORD"
    printf 'export encryption_key=%q\n' "${encryption_key:-$PMS_ENCRYPTION_KEY}"
    [ -n "${PMS_TMDB_TOKEN:-}" ] && printf 'export pms_tmdbToken=%q\n' "$PMS_TMDB_TOKEN"
    true
} > "$ENVFILE"
chown root:www-data "$ENVFILE"
chmod 640 "$ENVFILE"
rm -f /run/pms/ready

exec "$@"
