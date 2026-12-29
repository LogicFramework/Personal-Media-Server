#!/bin/bash
# Creates the database file on the first start (the migrations do), brings it up to date and marks
# the installation ready. The web server and the background processes wait for that mark. Before
# an upgrade changes an existing database, a backup is made.
set -euo pipefail

RUN=${PMS_RUN_DIR:-/run/pms}

rm -f "$RUN/ready"
# shellcheck disable=SC1091
. "$RUN/env"
cd "${PMS_APP_ROOT:-/var/www/pms}"

# True when migrations have run before and others are waiting. Nothing else has to be saved: a
# new database has no data, an up-to-date one does not change.
upgrade_pending() {
    local status
    # Unknown counts as pending.
    status=$(runuser -u www-data -- php spark migrate:status) || return 0
    # The last column of the table is the batch: --- for a migration that has not run.
    grep -qE '\| *[0-9]+ *\|[[:space:]]*$' <<< "$status" && grep -qE '\| *--- *\|[[:space:]]*$' <<< "$status"
}

if [ -s "$database_default_database" ] && [ "${PMS_SKIP_UPGRADE_BACKUP:-}" != true ] && upgrade_pending; then
    echo "Upgrade: backing up the database before the migrations run."
    # Nothing is pruned now: repeated starts of a failing upgrade must not push out older backups.
    if ! PMS_BACKUP_KEEP=0 pms-backup; then
        echo "The backup failed, so the database was not changed. Free space or fix /backup and restart," >&2
        echo "or set PMS_SKIP_UPGRADE_BACKUP=true to upgrade without a backup." >&2
        exit 1
    fi
fi

runuser -u www-data -- php spark migrate --all
touch "$RUN/ready"
echo "PMS is ready."
# Only while no account exists: the link that creates the first administrator. The code in it stops
# working the moment that account exists (docs/SECURITY.md).
base=${PMS_BASE_URL:-}
if [ -z "$base" ] && [ -n "${PMS_TLS_DOMAIN:-}" ]; then
    base="https://$PMS_TLS_DOMAIN"
    case "${PMS_TLS_INTERNAL:-}" in
        true | 1 | yes) [ "${PMS_HTTPS_PORT:-443}" = 443 ] || base="$base:$PMS_HTTPS_PORT" ;;
    esac
fi
if [ -n "$base" ]; then
    link=$(runuser -u www-data -- php spark pms:setup:code --link --base "$base" 2>/dev/null | grep -E '/setup#code=[0-9a-f-]+$' || true)
    [ -z "$link" ] || echo "First start: open $link"
else
    link=$(runuser -u www-data -- php spark pms:setup:code --link 2>/dev/null | grep -E '^/setup#code=[0-9a-f-]+$' || true)
    [ -z "$link" ] || echo "First start: open this server's address followed by $link"
fi
