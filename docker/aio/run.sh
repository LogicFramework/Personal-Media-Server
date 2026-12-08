#!/bin/bash
# Runs one command of the installation with the environment the entrypoint prepared.
#   --db     the embedded PostgreSQL (idle when an external database is configured)
#   --ready  wait until the migrations have run
#   --loop   repeat every full minute (the scheduler)
set -euo pipefail

READY=false
LOOP=false
DB=false
while [ $# -gt 0 ]; do
    case "$1" in
        --db) DB=true; shift ;;
        --ready) READY=true; shift ;;
        --loop) LOOP=true; shift ;;
        *) break ;;
    esac
done

if $DB; then
    if [ -n "${PMS_DB_HOST:-}" ]; then
        exec sleep infinity
    fi
    exec /usr/lib/postgresql/18/bin/postgres -D /data/db -c listen_addresses=127.0.0.1 -c unix_socket_directories=/run/postgresql
fi

if $READY; then
    until [ -e /run/pms/ready ]; do sleep 1; done
fi

# shellcheck disable=SC1091
. /run/pms/env
cd /var/www/pms

if $LOOP; then
    trap 'exit 0' TERM INT
    while true; do
        "$@" || true
        sleep $((60 - $(date +%s) % 60)) &
        wait $!
    done
fi

exec "$@"
