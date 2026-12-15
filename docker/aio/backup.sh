#!/bin/bash
# Backups of the all-in-one installation, with the same script and format as the other stack.
#   pms-backup                      one backup now
#   pms-backup daily                one a day, forever (the supervisor runs this)
#   pms-backup trial <name>         restores one backup into a scratch folder and opens it
#   pms-backup restore <name> --yes [--replace]
set -euo pipefail

# shellcheck disable=SC1091
. /run/pms/env

export PMS_APP_ROOT=/var/www/pms
export PMS_BACKUP_PATH=/backup
export PMS_BACKUP_KEEP="${PMS_BACKUP_KEEP:-14}"
export PMS_SQLITE_PATH="$database_default_database"
export PMS_BACKUP_EXTRA_FILES=/data/config/secrets.env
# Caddy's own certificate authority (PMS_TLS_INTERNAL): devices that trust it would have to be set
# up again if it were lost.
CA=/data/caddy/data/caddy/pki/authorities/local
if [ -f "$CA/root.crt" ] && [ -f "$CA/root.key" ]; then
    PMS_BACKUP_EXTRA_FILES="$PMS_BACKUP_EXTRA_FILES:$CA/root.crt:$CA/root.key"
fi
# Caddy's account owns that folder, and this script runs as root: whatever is read or written there
# is done as that account, so that a planted link reaches nothing it could not reach itself.
export PMS_BACKUP_UNTRUSTED_DIR=/data/caddy
export PMS_BACKUP_UNTRUSTED_USER=www-data
as_web() { runuser -u www-data -- "$@"; }
export pms_mediaRoots="${pms_mediaRoots:-main:/media/main}"
script=/usr/local/lib/pms/pms-backup.sh

status_file=${pms_backupStatusPath:-}

# One value of the word left by the last run, or nothing.
previous() {
    [ -f "$status_file" ] || return 0
    sed -n "s/^$1=//p" "$status_file" | tail -n 1
}

# Leaves word of the last run for the health check, which runs as another account: when the newest
# complete backup was made, when this was tried and how it went, and when a backup was last
# restored as a test and how that went. Never holds more than that.
record() {
    local status=$status_file newest tmp
    [ -n "$status" ] || return 0
    trial_at=${trial_at:-$(previous last_trial)}
    trial_result=${trial_result:-$(previous last_trial_result)}
    newest=$(find "$PMS_BACKUP_PATH" -maxdepth 1 -type d -name 'pms-*' ! -name '*.partial' -printf '%T@\n' | sort -n | tail -n 1 | cut -d. -f1)
    mkdir -p -- "$(dirname -- "$status")"
    tmp=$status.$$
    {
        echo "last_success=${newest:-0}"
        echo "last_attempt=$(date +%s)"
        echo "last_result=$1"
        if [ -n "$trial_at" ]; then
            echo "last_trial=$trial_at"
            echo "last_trial_result=${trial_result:-failed}"
        fi
    } > "$tmp"
    chmod 644 "$tmp"
    mv -f -- "$tmp" "$status"
}

case "${1:-backup}" in
    backup)
        chmod 700 "$PMS_BACKUP_PATH"
        sh "$script" backup
        ;;
    trial)
        [ -n "${2:-}" ] || { echo "Which backup? One of:" >&2; ls -1 "$PMS_BACKUP_PATH" >&2; exit 1; }
        sh "$script" trial "$PMS_BACKUP_PATH/$(basename -- "$2")"
        ;;
    daily)
        while true; do
            result=ok
            # Nothing newer than 23 hours: also right after a restart that missed a day.
            if [ -z "$(find "$PMS_BACKUP_PATH" -maxdepth 1 -type d -name 'pms-*' -mmin -1380 -print -quit)" ]; then
                "$0" backup || { echo "Backup failed; trying again in an hour." >&2; result=failed; }
            fi
            trial_at='' trial_result=''
            # A backup that cannot be restored is no backup: once a week the newest one is restored into
            # a scratch folder and opened.
            newest=$(find "$PMS_BACKUP_PATH" -maxdepth 1 -type d -name 'pms-????????T??????Z' | sort | tail -n 1)
            if [ -n "$newest" ] && [ $(( $(date +%s) - $(previous last_trial | grep -E '^[0-9]+$' || echo 0) )) -ge 604800 ]; then
                if sh "$script" trial "$newest" >&2; then trial_result=ok; else trial_result=failed; echo "Test restore failed." >&2; fi
                trial_at=$(date +%s)
            fi
            record "$result"
            sleep 3600 &
            wait $!
        done
        ;;
    restore)
        [ -n "${2:-}" ] || { echo "Which backup? One of:" >&2; ls -1 "$PMS_BACKUP_PATH" >&2; exit 1; }
        source="$PMS_BACKUP_PATH/$(basename -- "$2")"
        shift 2
        sh "$script" restore "$source" "$@"
        # The key that sealed the saved secrets belongs to this database.
        if tar -tzf "$source/config.tar.gz" | grep -q 'extra/data/config/secrets.env$'; then
            tar -xzOf "$source/config.tar.gz" ./extra/data/config/secrets.env > /data/config/secrets.env
            chmod 600 /data/config/secrets.env
            echo "encryption key restored"
        fi
        if tar -tzf "$source/config.tar.gz" | grep -q "extra$CA/root.key$"; then
            as_web mkdir -p -- "$CA"
            for file in root.crt root.key; do
                # shellcheck disable=SC2016
                tar -xzOf "$source/config.tar.gz" "./extra$CA/$file" \
                    | as_web sh -c 'umask 077; rm -f -- "$1" && cat > "$1"' sh "$CA/$file"
            done
            # What was issued by another authority is made again.
            as_web rm -f -- "$CA/intermediate.crt" "$CA/intermediate.key"
            as_web rm -rf -- /data/caddy/data/caddy/certificates/local
            echo "certificate authority restored"
        fi
        echo "Now start the server: docker compose -f compose.prod.yaml up -d"
        ;;
    *)
        echo "usage: pms-backup [backup | daily | trial <name> | restore <name> --yes [--replace]]" >&2
        exit 1
        ;;
esac
