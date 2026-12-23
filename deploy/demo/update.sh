#!/usr/bin/env bash
# Updates the public demo to the newest release and restarts it. Run as root:
#
#   update.sh              update if there is a newer release, or start the demo if it is down
#   update.sh --restart    restart it even when it is already up to date
#
# It moves the source folder to the release's tag, sets PMS_VERSION in .env, pulls the image,
# puts the firewall of that release in place (once it was installed, README step 7) and restarts.
# If demo mode was on and the new container does not have it, the demo is stopped.
set -euo pipefail

FIREWALL=/usr/local/sbin/pms-demo-firewall
UNIT=${PMS_DEMO_UNIT:-/etc/systemd/system/pms-demo-firewall.service}

die() {
    echo "update: $*" >&2
    exit 1
}

# Everything is in functions and the last line exits: the update replaces this very file.
main() {
    local restart=0 here repo current latest tag old
    case "${1:-}" in
        "") ;;
        --restart) restart=1 ;;
        *) die "usage: $0 [--restart]" ;;
    esac
    [ "$(id -u)" = 0 ] || die "run it as root"

    here=$(cd "$(dirname "$(readlink -f "$0")")" && pwd)
    repo=$(cd "$here/../.." && pwd)
    cd "$here"
    [ -f .env ] || die "no .env in $here (README, step 2)"

    # One run at a time.
    exec 9< "$here"
    if command -v flock > /dev/null 2>&1; then flock -n 9 || die "another update is running"; fi

    current=$(sed -n 's/^PMS_VERSION=//p' .env)
    latest=$(git -C "$repo" ls-remote --tags --refs --sort=-v:refname origin 'v*' |
        sed -n 's|.*refs/tags/v\([0-9]*\.[0-9]*\.[0-9]*\)$|\1|p' | sed -n 1p)
    [ -n "$latest" ] || die "no release found"
    tag="v$latest"
    git -C "$repo" fetch -q --depth 1 origin "+refs/tags/$tag:refs/tags/$tag"
    git -C "$repo" cat-file -e "$tag:deploy/demo/update.sh" 2> /dev/null ||
        die "release $latest has no demo mode yet; nothing changed"

    if [ "$restart" = 0 ] && [ "$current" = "$latest" ] &&
        [ "$(git -C "$repo" rev-parse HEAD)" = "$(git -C "$repo" rev-parse "$tag^{commit}")" ] &&
        [ -n "$(docker compose ps -q --status running pms)" ]; then
        echo "Already up to date: $latest."
        return 0
    fi

    echo "Updating the demo: ${current:-none} -> $latest"
    # Pulled first: if this fails, the running demo is left as it is.
    PMS_VERSION=$latest docker compose pull pms

    old=$(git -C "$repo" rev-parse HEAD)
    git -C "$repo" checkout -q "$tag" || die "the source folder has local changes; nothing changed"
    sed -i "s/^PMS_VERSION=.*/PMS_VERSION=$latest/" .env

    if [ -f "$UNIT" ]; then
        install -m 755 firewall.sh "$FIREWALL"
        "$FIREWALL" unit > "$UNIT"
        systemctl daemon-reload
        "$FIREWALL" apply
    fi

    docker compose up -d --wait --force-recreate ||
        die "the new version did not start: docker compose logs pms. Before: ${current:-none}, source $old"
    if [ -f "$UNIT" ]; then systemctl restart pms-demo-firewall; fi

    if grep -qxE 'PMS_DEMO=(1|true|yes)' .env &&
        ! docker compose exec -T pms grep -qx 'export pms_demo=true' /run/pms/env; then
        docker compose stop pms
        die "demo mode is NOT on in this version, so the demo was stopped"
    fi

    if ! git -C "$repo" diff --quiet "$old" "$tag" -- deploy/demo/nginx.conf; then
        echo "Note: deploy/demo/nginx.conf changed in this release; compare it with the Nginx configuration."
    fi
    echo "Done: the demo runs $latest."
}

main "$@"
exit
