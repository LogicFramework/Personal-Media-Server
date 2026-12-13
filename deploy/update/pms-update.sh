#!/usr/bin/env bash
# Runs on the host (cron, every minute) so that the web interface can offer "Update now" without
# the container ever getting control of Docker. It does only this: when the administration left a
# request, pull the checked-out branch (fast-forward only) and rebuild the image. It never resets,
# cleans or deletes anything: with local changes or a diverged branch it stops and says so.
#   * * * * * /path/to/Personal-Media-Server/deploy/update/pms-update.sh
set -uo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
cd "$root" || exit 1
dir="$root/update"
mkdir -p "$dir"
chmod 1777 "$dir" 2>/dev/null || true

# One run at a time; the next minute tries again.
exec 9>"$dir/.lock"
command -v flock >/dev/null 2>&1 && ! flock -n 9 && exit 0

date -u +%s > "$dir/alive"
chmod 644 "$dir/alive" 2>/dev/null || true

[ -f "$dir/request" ] || exit 0
rm -f "$dir/request"

status() { # state message [from] [to]
    printf '{"state":"%s","message":"%s","at":%s,"from":"%s","to":"%s"}\n' "$1" "$2" "$(date -u +%s)" "${3:-}" "${4:-}" > "$dir/status.json.tmp"
    mv "$dir/status.json.tmp" "$dir/status.json"
    chmod 644 "$dir/status.json" 2>/dev/null || true
}

before=$(git rev-parse HEAD 2>/dev/null || echo "")
status running "Updating." "$before"

if [ -n "$(git status --porcelain --untracked-files=no 2>/dev/null)" ]; then
    status failed "This folder has local changes to tracked files, so nothing was updated. Commit or undo them, then try again." "$before"
    exit 1
fi

if ! git pull --ff-only >"$dir/last.log" 2>&1; then
    status failed "git pull could not fast-forward (see update/last.log). Nothing was changed." "$before"
    exit 1
fi

after=$(git rev-parse HEAD)
export PMS_COMMIT="$after"

if ! docker compose -f compose.prod.yaml up -d --build --wait >>"$dir/last.log" 2>&1; then
    status failed "The new version did not start (see update/last.log). To go back: git checkout $before, then run ./install.sh." "$before" "$after"
    exit 1
fi

status done "Updated." "$before" "$after"
