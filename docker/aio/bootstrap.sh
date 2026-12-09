#!/bin/bash
# Creates the database file on the first start (the migrations do), brings it up to date and marks
# the installation ready. The web server and the background processes wait for that mark.
set -euo pipefail

rm -f /run/pms/ready
# shellcheck disable=SC1091
. /run/pms/env
cd /var/www/pms

runuser -u www-data -- php spark migrate --all
touch /run/pms/ready
echo "PMS is ready."
# The code for the first administrator is never written to this log.
echo "First start? Open the site and get the setup code with: docker exec <container> runuser -u www-data -- php spark pms:setup:code"
