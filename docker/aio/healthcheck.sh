#!/bin/sh
# Healthy: the migrations have run, every long-running process is up and Nginx answers.
run=${PMS_RUN_DIR:-/run/pms}

[ -e "$run/ready" ] || exit 1
state=$(supervisorctl -c /etc/supervisor/supervisord.conf status \
    php-fpm nginx caddy worker worker-interactive streamer scheduler 2>&1) || { printf '%s\n' "$state"; exit 1; }

exec curl -fsS -o /dev/null --max-time 4 "http://127.0.0.1:$(cat "$run/nginx.port")/"
