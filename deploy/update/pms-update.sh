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
# Who may write here is set when the container starts (docker/aio/entrypoint.sh).
[ -w "$dir" ] || { echo "pms-update: $dir is not writable; make this user its owner: sudo chown $(id -u) '$dir'" >&2; exit 1; }

# One run at a time; the next minute tries again. The lock is on the folder itself, not on a file.
exec 9<"$dir"
command -v flock >/dev/null 2>&1 && ! flock -n 9 && exit 0

# The container can create entries here, so nothing is written through an existing name: a link left
# there would be followed with the rights of this account.
put() { # name, content on standard input
    local tmp
    tmp=$(mktemp "$dir/.tmp.XXXXXX") || return 1
    cat > "$tmp"
    chmod 644 "$tmp"
    [ ! -L "$dir/$1" ] || rm -f "$dir/$1"
    mv -f "$tmp" "$dir/$1"
}

date -u +%s | put alive

[ -f "$dir/request" ] || exit 0
rm -f "$dir/request"

status() { # state message [from] [to]
    printf '{"state":"%s","message":"%s","at":%s,"from":"%s","to":"%s"}\n' "$1" "$2" "$(date -u +%s)" "${3:-}" "${4:-}" | put status.json
}

before=$(git rev-parse HEAD 2>/dev/null || echo "")
status running "Updating." "$before"

if [ -n "$(git status --porcelain --untracked-files=no 2>/dev/null)" ]; then
    status failed "This folder has local changes to tracked files, so nothing was updated. Commit or undo them, then try again." "$before"
    exit 1
fi

# A new log file; `set -C` refuses a link put there in the meantime.
rm -f "$dir/last.log"
if ! (set -C; : >"$dir/last.log") || ! git pull --ff-only >>"$dir/last.log" 2>&1; then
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
