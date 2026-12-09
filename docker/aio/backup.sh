#!/bin/bash
# Backups of the all-in-one installation, with the same script and format as the other stack.
#   pms-backup                      one backup now
#   pms-backup daily                one a day, forever (the supervisor runs this)
#   pms-backup restore <name> --yes [--replace]
set -euo pipefail

# shellcheck disable=SC1091
. /run/pms/env

export PMS_APP_ROOT=/var/www/pms
export PMS_BACKUP_PATH=/backup
export PMS_BACKUP_KEEP="${PMS_BACKUP_KEEP:-14}"
export PMS_SQLITE_PATH="$database_default_database"
export PMS_BACKUP_EXTRA_FILES=/data/config/secrets.env
export pms_mediaRoots="${pms_mediaRoots:-main:/media/main}"
script=/usr/local/lib/pms/pms-backup.sh

case "${1:-backup}" in
    backup)
        chmod 700 "$PMS_BACKUP_PATH"
        sh "$script" backup
        ;;
    daily)
        while true; do
            # Nothing newer than 23 hours: also right after a restart that missed a day.
            if [ -z "$(find "$PMS_BACKUP_PATH" -maxdepth 1 -type d -name 'pms-*' -mmin -1380 -print -quit)" ]; then
                "$0" backup || echo "Backup failed; trying again in an hour." >&2
            fi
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
        echo "Now start the server: docker compose -f compose.prod.yaml up -d"
        ;;
    *)
        echo "usage: pms-backup [backup | daily | restore <name> --yes [--replace]]" >&2
        exit 1
        ;;
esac
