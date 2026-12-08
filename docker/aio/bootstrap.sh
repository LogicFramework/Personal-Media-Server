#!/bin/bash
# Waits for the database, creates it on the first start, runs the migrations and marks the
# installation ready. The web server and the background processes wait for that mark.
set -euo pipefail

PG_BIN=/usr/lib/postgresql/18/bin
rm -f /run/pms/ready
# shellcheck disable=SC1091
. /run/pms/env
cd /var/www/pms

echo "Waiting for the database..."
ok=false
for _ in $(seq 1 120); do
    if "$PG_BIN/pg_isready" -q -h "$database_default_hostname" -p "$database_default_port"; then
        ok=true
        break
    fi
    sleep 1
done
$ok || { echo "The database does not answer." >&2; exit 1; }

if [ -z "${PMS_DB_HOST:-}" ]; then
    psql_as_postgres() { runuser -u postgres -- "$PG_BIN/psql" -h /run/postgresql -v ON_ERROR_STOP=1 -qtA "$@"; }
    if ! psql_as_postgres -d postgres -c "SELECT 1 FROM pg_roles WHERE rolname = 'pms'" | grep -q 1; then
        psql_as_postgres -d postgres -v "pw=$database_default_password" <<< "CREATE ROLE pms LOGIN PASSWORD :'pw'"
    fi
    if ! psql_as_postgres -d postgres -c "SELECT 1 FROM pg_database WHERE datname = 'pms'" | grep -q 1; then
        psql_as_postgres -d postgres <<< "CREATE DATABASE pms OWNER pms"
    fi
    # Search needs both; the application's own user cannot create them.
    psql_as_postgres -d pms -c "CREATE EXTENSION IF NOT EXISTS pg_trgm"
    psql_as_postgres -d pms -c "CREATE EXTENSION IF NOT EXISTS unaccent"
fi

runuser -u www-data -- php spark migrate --all
touch /run/pms/ready
echo "PMS is ready."
