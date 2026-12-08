#!/bin/bash
# php spark with the environment of the installation:
#   docker compose -f compose.prod.yaml exec -u www-data pms pms-spark pms:doctor
set -euo pipefail
# shellcheck disable=SC1091
. /run/pms/env
cd /var/www/pms
exec php spark "$@"
