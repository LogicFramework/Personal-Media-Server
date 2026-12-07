#!/bin/sh
# One cron entry instead of Supervisor: every minute it runs the scheduler and starts the job
# worker and the stream supervisor if they are not running. Each long-running process holds a lock
# (flock) for as long as it lives, so a second copy never starts. Procedure: docs/DEPLOYMENT.md,
# "Worker, streamer and scheduler".
#
#   pms-run.sh            scheduler once, then start what is missing (this is the cron line)
#   pms-run.sh stop       ask the worker and the streamer to stop (cron starts them again within
#                         a minute; run it after every update, and switch the cron entry off first
#                         to keep them stopped)
#
# Environment (all optional):
#   PMS_APP_ROOT   application directory, default two levels above this script
#   PMS_PHP        PHP binary, default /www/server/php/84/bin/php (validate)
#   PMS_RUN_DIR    folder of the lock files, default /tmp/pms-run
#   PMS_USER       user that runs everything, default www; only used when started as root
#   PMS_SOURCES    1 also runs the worker of the queue "sources" (only while sources.enabled is on)
#
# Exactly one streamer is started. Logs go to writable/logs/pms-run.log; they hold no secrets.

set -eu

APP="${PMS_APP_ROOT:-$(cd "$(dirname "$0")/../.." && pwd)}"
PHP="${PMS_PHP:-/www/server/php/84/bin/php}"
RUN_AS="${PMS_USER:-www}"

# Everything runs as the same user as the web application, so that files stay writable.
if [ "$(id -u)" = 0 ] && [ "$RUN_AS" != root ]; then
    exec su -s /bin/sh "$RUN_AS" -c "PMS_APP_ROOT='$APP' PMS_PHP='$PHP' PMS_SOURCES='${PMS_SOURCES:-0}' sh '$0' $*"
fi

# Outside the application: a new release (Deployer) must find the locks of the running processes.
LOCKS="${PMS_RUN_DIR:-/tmp/pms-run}"
LOG="$APP/writable/logs/pms-run.log"
mkdir -p "$LOCKS" "$APP/writable/logs"
cd "$APP"

# start <name> <spark arguments>: runs only if no process holds the lock of <name>.
start() {
    name="$1"
    shift
    (setsid nohup flock -n "$LOCKS/$name.lock" "$PHP" spark "$@" >>"$LOG" 2>&1 </dev/null &)
}

case "${1:-run}" in
    run)
        # The scheduler is short: wait for it, but never longer than a minute.
        flock -n "$LOCKS/schedule.lock" "$PHP" spark jobs:schedule >>"$LOG" 2>&1 || true
        start worker jobs:work
        start streamer stream:supervise
        if [ "${PMS_SOURCES:-0}" = 1 ]; then
            start worker-sources jobs:work --queue sources
        fi
        ;;
    stop)
        # SIGTERM: the worker hands back the job in hand, the streamer stops every FFmpeg itself.
        pkill -TERM -f "spark (jobs:work|stream:supervise)" || true
        ;;
    *)
        echo "usage: $0 [run|stop]" >&2
        exit 2
        ;;
esac
