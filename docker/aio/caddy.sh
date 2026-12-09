#!/bin/bash
# Runs Caddy when HTTPS is switched on (PMS_TLS_DOMAIN); otherwise stays idle so that the
# supervisor has nothing to restart.
set -euo pipefail

if [ ! -s /run/pms/Caddyfile ]; then
    exec sleep infinity
fi

exec caddy run --config /run/pms/Caddyfile --adapter caddyfile
