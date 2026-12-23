#!/bin/bash
# Prepares the /data volume and the environment of every process, then starts the command.
set -euo pipefail

DATA=/data

mkdir -p "$DATA/db" "$DATA/config" "$DATA/cache" "$DATA/caddy" "$DATA/status" /run/pms
mkdir -p "$DATA"/writable/{cache,logs,session,uploads,subtitles,debugbar}
chown -R www-data:www-data "$DATA/db" "$DATA/writable" "$DATA/cache" "$DATA/caddy"
chmod 700 "$DATA/db"

# The hand-over folder of the update button (compose.prod.yaml). The account of the host keeps
# owning it; besides that only the group of www-data may write, so that other users of the host
# cannot ask for an update.
if [ -d /update ]; then
    { chgrp www-data /update && chmod 1770 /update; } \
        || echo "Cannot set the permissions of the update folder; \"Update now\" may not work." >&2
fi

# A graphics card given to the container (hardware video conversion): its device belongs to a group
# of the host, which www-data must be a member of. `group_add` would not do: supervisor takes the
# groups of www-data from this container's own list.
for node in /dev/dri/renderD*; do
    [ -c "$node" ] || continue
    gid=$(stat -c %g "$node")
    [ "$gid" != 0 ] || continue
    getent group "$gid" > /dev/null || groupadd -g "$gid" "pms-render-$gid"
    usermod -aG "$(getent group "$gid" | cut -d: -f1)" www-data
done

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
    # On the home network the published port is part of the address. With Let's Encrypt a
    # router usually forwards 443 to it.
    case "${PMS_TLS_INTERNAL:-}" in
        true | 1 | yes)
            [ "${PMS_HTTPS_PORT:-443}" = 443 ] || BASE_URL="https://$PMS_TLS_DOMAIN:$PMS_HTTPS_PORT/"
            ;;
    esac
else
    BASE_URL="http://localhost:${PMS_HTTP_PORT:-7890}/"
fi
case "$BASE_URL" in */) ;; *) BASE_URL="$BASE_URL/" ;; esac

# .env reaches the container as it is (env_file in compose.prod.yaml), also the names with dots,
# which a shell cannot hold. Those of the settings documented for .env are passed on with
# underscores. Every dotted name is then removed from the environment of the processes, so that a
# development .env cannot replace the database, the address or the key of this installation.
DOTTED=()
DOTTED_SETTINGS=()
while IFS= read -r -d '' pair; do
    name=${pair%%=*}
    case "$name" in
        *.*)
            DOTTED+=("$name")
            if [[ "$name" =~ ^(pms|metadata|activity)\.[A-Za-z0-9_.]+$ ]] && [ -n "${pair#*=}" ]; then
                DOTTED_SETTINGS+=("$pair")
            fi
            ;;
    esac
done < <(env -0)

# The media folders: pms_mediaRoots (or pms.mediaRoots) when set; otherwise the mounted ones.
ROOTS="${pms_mediaRoots:-}"
for pair in "${DOTTED_SETTINGS[@]}"; do
    [ "${pair%%=*}" != pms.mediaRoots ] || ROOTS=${pair#*=}
done
if [ -z "$ROOTS" ]; then
    ROOTS=main:/media/main
    for n in 2 3 4; do
        slot="PMS_MEDIA_PATH_$n"
        [ -z "${!slot:-}" ] || ROOTS="$ROOTS,media$n:/media/media$n"
    done
fi
# Where Nginx finds the files of each of them.
pms-media-config "$ROOTS"

# The environment of the PHP processes, in one file the wrappers read (see pms-run). Variables with
# the prefixes of the application's own settings pass through; empty values are left out.
ENVFILE=/run/pms/env
{
    # Whole values, whatever they end with; an `if`, so that an empty last one is not a failure.
    while IFS= read -r -d '' pair; do
        k=${pair%%=*}
        v=${pair#*=}
        if [[ "$k" =~ ^(pms|metadata|activity|app|cookie|session|database|encryption)_[A-Za-z0-9_]*$|^CI_ENVIRONMENT$ ]] && [ -n "$v" ]; then
            printf 'export %s=%q\n' "$k" "$v"
        fi
    done < <(env -0)
    # After the underscore names: with both, the dotted one wins, as in CodeIgniter.
    for pair in "${DOTTED_SETTINGS[@]}"; do
        name=${pair%%=*}
        printf 'export %s=%q\n' "${name//./_}" "${pair#*=}"
    done
    printf 'export CI_ENVIRONMENT=%q\n' "${CI_ENVIRONMENT:-production}"
    printf 'export app_baseURL=%q\n' "$BASE_URL"
    # A private authority: Cast devices do not trust it, and the player says so.
    case "${PMS_TLS_INTERNAL:-}" in
        true | 1 | yes) printf 'export pms_castPrivateCertificate=true\n' ;;
    esac
    printf 'export database_default_database=%q\n' "$DATA/db/pms.db"
    printf 'export encryption_key=%q\n' "${encryption_key:-$PMS_ENCRYPTION_KEY}"
    printf 'export pms_mediaRoots=%q\n' "$ROOTS"
    # Nginx serves the cache from here (pms-paths.conf).
    printf 'export pms_cachePath=%q\n' "$DATA/cache"
    # Where the backup loop leaves word of its last run, for the health check.
    printf 'export pms_backupStatusPath=%q\n' "$DATA/status/backup"
    [ -n "${PMS_TMDB_TOKEN:-}" ] && printf 'export pms_tmdbToken=%q\n' "$PMS_TMDB_TOKEN"
    # The public read-only demo; the web interface cannot switch it.
    case "${PMS_DEMO:-}" in
        true | 1 | yes) printf 'export pms_demo=true\n' ;;
    esac
    [ -n "${PMS_DEMO_PASSWORD:-}" ] && printf 'export pms_demoPassword=%q\n' "$PMS_DEMO_PASSWORD"
    true
} > "$ENVFILE"
chown root:www-data "$ENVFILE"
chmod 640 "$ENVFILE"
rm -f /run/pms/ready

UNSET=()
: > /run/pms/dotted
for name in "${DOTTED[@]}"; do
    UNSET+=(-u "$name")
    printf '%s\n' "$name" >> /run/pms/dotted
done

exec env "${UNSET[@]}" "$@"
