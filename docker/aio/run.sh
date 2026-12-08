#!/bin/bash
# Runs one command of the installation with the environment the entrypoint prepared.
#   --ready  wait until the migrations have run
#   --loop   repeat every full minute (the scheduler)
set -euo pipefail

READY=false
LOOP=false
while [ $# -gt 0 ]; do
    case "$1" in
        --ready) READY=true; shift ;;
        --loop) LOOP=true; shift ;;
        *) break ;;
    esac
done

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
