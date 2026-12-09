#!/bin/bash
# Prepares the /data volume and the environment of every process, then starts the command.
set -euo pipefail

DATA=/data

mkdir -p "$DATA/db" "$DATA/config" "$DATA/cache" "$DATA/caddy" /run/pms
mkdir -p "$DATA"/writable/{cache,logs,session,uploads,subtitles,debugbar}
chown -R www-data:www-data "$DATA/db" "$DATA/writable" "$DATA/cache" "$DATA/caddy"
chmod 700 "$DATA/db"

# Secrets are created once, on the first start, and stay in the volume (never in the image,
# the repository or the logs). They are part of what a backup must hold.
SECRETS="$DATA/config/secrets.env"
if [ ! -s "$SECRETS" ]; then
    {
        printf 'PMS_ENCRYPTION_KEY=hex2bin:%s\n' "$(php -r 'echo bin2hex(random_bytes(32));')"
    } > "$SECRETS"
fi
chmod 600 "$SECRETS"
# shellcheck disable=SC1090
. "$SECRETS"

# HTTPS (optional): where Nginx listens and, with PMS_TLS_DOMAIN, the Caddy configuration.
pms-tls-config

if [ -n "${PMS_BASE_URL:-}" ]; then
    BASE_URL="$PMS_BASE_URL"
elif [ -n "${PMS_TLS_DOMAIN:-}" ]; then
    BASE_URL="https://$PMS_TLS_DOMAIN/"
else
    BASE_URL="http://localhost:${PMS_HTTP_PORT:-8080}/"
fi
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
    printf 'export database_default_database=%q
' "$DATA/db/pms.db"
    printf 'export encryption_key=%q\n' "${encryption_key:-$PMS_ENCRYPTION_KEY}"
    [ -n "${PMS_TMDB_TOKEN:-}" ] && printf 'export pms_tmdbToken=%q\n' "$PMS_TMDB_TOKEN"
    true
} > "$ENVFILE"
chown root:www-data "$ENVFILE"
chmod 640 "$ENVFILE"
rm -f /run/pms/ready

exec "$@"
