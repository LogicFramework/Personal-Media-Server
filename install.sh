#!/usr/bin/env bash
# Installs or updates Personal Media Server with Docker: asks for the media folder and whether
# other devices on the network should reach it, picks free ports, writes them to .env, starts the
# all-in-one image and prints how to sign in the first time.
#   ./install.sh [media folder]
# Safe to run again: what .env already says is kept.
set -euo pipefail

cd "$(dirname "$0")"
compose=(docker compose -f compose.prod.yaml)

fail() { echo "ERROR: $*" >&2; exit 1; }

command -v docker >/dev/null 2>&1 || fail "Docker is not installed: https://docs.docker.com/engine/install/"
docker compose version >/dev/null 2>&1 || fail "The Docker Compose plugin is missing."
docker info >/dev/null 2>&1 || fail "Docker is not running, or this user may not use it."

[ -f .env ] || : > .env
chmod 600 .env

setting() { sed -n "s/^$1=//p" .env | tail -n 1 | sed 's/^"\(.*\)"$/\1/'; }
save() { printf '%s="%s"\n' "$1" "$2" >> .env; }
busy() { (exec 3<>"/dev/tcp/127.0.0.1/$1") >/dev/null 2>&1; }
free_port() {
    local port=$1
    while busy "$port"; do port=$((port + 1)); done
    echo "$port"
}
# This computer's address on the home network, as far as it can be told. Nothing is sent.
lan_address() {
    if command -v ip >/dev/null 2>&1; then
        ip -4 route get 192.0.2.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p' | head -n 1
    elif command -v ipconfig >/dev/null 2>&1; then
        ipconfig getifaddr "$(route -n get default 2>/dev/null | awk '/interface:/ { print $2 }')" 2>/dev/null || true
    fi
}

media=$(setting PMS_MEDIA_PATH)
if [ -z "$media" ]; then
    media=${1:-}
    [ -n "$media" ] || read -r -p "Folder with your movies and shows: " media
    [ -d "$media" ] || fail "There is no folder at: $media"
    case "$media" in *'"'* | *'$'*) fail 'The folder name must not contain " or $.' ;; esac
    media=$(cd "$media" && pwd)
    save PMS_MEDIA_PATH "$media"
fi

# Asked once: not when .env already says where the server listens or what its address is.
if [ -z "$(setting PMS_BIND)$(setting PMS_TLS_DOMAIN)$(setting PMS_BASE_URL)" ] && [ -t 0 ]; then
    read -r -p "Should phones, TVs and other computers on your network reach the server? [y/N] " answer
    case "$answer" in
        [Yy]*)
            guess=$(lan_address || true)
            read -r -p "Address of this computer on the network${guess:+ [$guess]}: " lan
            lan=${lan:-$guess}
            [[ "$lan" =~ ^[A-Za-z0-9.-]+$ ]] || fail "That is not an IPv4 address or a host name: $lan"
            [ -n "$(setting PMS_HTTPS_PORT)" ] || { if busy 443; then save PMS_HTTPS_PORT "$(free_port 8443)"; else save PMS_HTTPS_PORT 443; fi; }
            save PMS_TLS_INTERNAL true
            save PMS_TLS_DOMAIN "$lan"
            save PMS_BIND 0.0.0.0
            ;;
        *) save PMS_BIND 127.0.0.1 ;;
    esac
fi

port=$(setting PMS_HTTP_PORT)
if [ -z "$port" ]; then
    port=$(free_port 7890)
    save PMS_HTTP_PORT "$port"
fi
[ -n "$(setting PMS_HTTPS_PORT)" ] || save PMS_HTTPS_PORT "$(free_port 8443)"

# The revision being installed, so that the server can compare it with the latest on GitHub.
PMS_COMMIT=$(git rev-parse HEAD 2>/dev/null || true)
export PMS_COMMIT
# Where the web interface leaves an update request (see deploy/update/pms-update.sh).
# Who else may write there is set when the container starts: never everybody.
mkdir -p update
[ -z "${SUDO_UID:-}" ] || chown "$SUDO_UID" update 2>/dev/null || true
chmod o-w update 2>/dev/null || true

# A revision whose checks failed on GitHub is not installed by accident. Only a clear "failure" stops
# this; no answer (offline, no curl, a fork without runs) never does. PMS_SKIP_CI_CHECK=true skips it.
if [ -n "$PMS_COMMIT" ] && [ "${PMS_SKIP_CI_CHECK:-$(setting PMS_SKIP_CI_CHECK)}" != true ] && command -v curl >/dev/null 2>&1; then
    repo=${PMS_UPDATE_REPO:-$(setting PMS_UPDATE_REPO)}
    runs=$(curl -fsS --max-time 5 "https://api.github.com/repos/${repo:-LogicFramework/Personal-Media-Server}/actions/runs?head_sha=$PMS_COMMIT&per_page=1" 2>/dev/null || true)
    if grep -q '"conclusion": *"failure"' <<< "$runs"; then
        fail "The checks of revision ${PMS_COMMIT:0:9} failed on GitHub, so it is not installed. Pull again once it is fixed, or set PMS_SKIP_CI_CHECK=true in .env to install it anyway."
    fi
fi

echo "Media folder: $media (mounted read-only)"
echo "Building and starting. The first time this takes several minutes."

# Keep the image that runs now, so that a start that fails before it touched the database can go back.
image=pms-server
previous_commit=''
if docker image inspect "$image" >/dev/null 2>&1; then
    previous_commit=$(docker image inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$image" 2>/dev/null | sed -n 's/^PMS_COMMIT=//p' | head -n 1 || true)
    docker tag "$image" "$image:previous"
fi

if ! "${compose[@]}" up -d --build --wait; then
    log=$("${compose[@]}" logs --no-color --tail 40 pms 2>&1 || true)
    echo >&2
    echo "ERROR: the new version did not start. The end of its log:" >&2
    printf '%s\n' "$log" >&2
    # Only when the upgrade stopped at its own backup is the database still as it was; after the
    # migrations began, the old code might not fit it, so nothing is replaced then.
    if grep -q 'so the database was not changed' <<< "$log" && docker image inspect "$image:previous" >/dev/null 2>&1; then
        echo >&2
        echo "The database was not changed. Starting the previous version again." >&2
        docker tag "$image:previous" "$image"
        if "${compose[@]}" up -d --no-build --force-recreate --wait; then
            echo "The previous version is running. Fix the cause above, then run this script again." >&2
        else
            echo "The previous version did not start either: docker compose -f compose.prod.yaml logs pms" >&2
        fi
    else
        echo >&2
        echo "To go back: git checkout <old revision>, then run this script; the backup made before the upgrade is in the backup folder (docs/DEPLOYMENT.md)." >&2
    fi
    exit 1
fi

address=$(setting PMS_BASE_URL)
domain=$(setting PMS_TLS_DOMAIN)
internal=$(setting PMS_TLS_INTERNAL)
if [ -z "$address" ] && [ -n "$domain" ]; then
    address="https://$domain/"
    https=$(setting PMS_HTTPS_PORT)
    [ "$internal" != true ] || [ "${https:-443}" = 443 ] || address="https://$domain:$https/"
fi
[ -n "$address" ] || address="http://localhost:$port/"

echo
if [ "$internal" = true ]; then
    echo "Browsers warn until a device trusts this server's certificate authority. Copy its certificate with"
    echo "  docker compose -f compose.prod.yaml cp pms:/data/caddy/data/caddy/pki/authorities/local/root.crt pms-root-ca.crt"
    echo "and install it on each device: docs/DEPLOYMENT.md, \"HTTPS on the home network\"."
fi
echo
echo "After setup, open Administration > Mail and security to add this server's own outgoing mail (SMTP)"
echo "and, optionally, Google reCAPTCHA keys. Members sign in with a code sent by email, so without mail"
echo "only administrators with a password can sign in. Nothing about mail or CAPTCHA is stored in .env."
case "$address" in
    http://localhost*|http://127.*) ;;
    http://[0-9]*|https://[0-9]*) echo "reCAPTCHA does not accept a bare IP address: use a host name for this server if you turn it on." ;;
esac
# "Update now" in the administration needs deploy/update/pms-update.sh to run from cron every minute,
# as the owner of ./update who may also use Docker. Asked once; PMS_UPDATER=on or off in .env decides.
updater="$PWD/deploy/update/pms-update.sh"
owner=${SUDO_USER:-$(id -un)}
as_owner() { if [ -n "${SUDO_USER:-}" ]; then sudo -u "$SUDO_USER" "$@"; else "$@"; fi; }
cron_of() { if [ -n "${SUDO_USER:-}" ]; then crontab -u "$SUDO_USER" "$@"; else crontab "$@"; fi; }
button="off: update with the command below"
choice=${PMS_UPDATER:-$(setting PMS_UPDATER)}
if ! command -v crontab >/dev/null 2>&1; then
    button="off: this computer has no crontab"
elif cron_of -l 2>/dev/null | grep -qF "$updater"; then
    button=on
elif [ "$choice" != off ]; then
    if [ -z "$choice" ] && [ -t 0 ]; then
        read -r -p "Let administrators update this server with one button (adds a cron line for $owner)? [Y/n] " answer
        case "$answer" in [Nn]*) choice=off ;; *) choice=on ;; esac
        save PMS_UPDATER "$choice"
    fi
    if [ "$choice" != on ]; then
        echo "One-button updates from the administration need a small script on this computer: run this script in a terminal, or see docs/DEPLOYMENT.md, \"Updates\"."
    elif [[ "$updater" == *"'"* || "$updater" == *"%"* ]]; then
        echo "The one-button update was not set up: the folder name must not contain ' or %." >&2
    elif ! as_owner docker info >/dev/null 2>&1; then
        echo "The one-button update was not set up: $owner may not use Docker." >&2
    else
        current=$(cron_of -l 2>/dev/null || true)
        { [ -z "$current" ] || printf '%s\n' "$current"; echo "* * * * * PATH=/usr/local/bin:/usr/bin:/bin:/snap/bin bash '$updater'"; } | cron_of -
        button=on
        echo "One-button updates are on: cron runs deploy/update/pms-update.sh every minute as $owner."
    fi
fi
echo "Locked out of the administration? On this computer run: docker compose -f compose.prod.yaml exec -u www-data pms pms-spark pms:admin:recovery <username>"
"${compose[@]}" exec -T -u www-data pms pms-spark pms:setup:code

# Last, so that the address is the first thing seen when the script ends.
version=${PMS_COMMIT:0:9}
if [ -n "$previous_commit" ] && [ "$previous_commit" != "$PMS_COMMIT" ]; then
    version="${previous_commit:0:9} -> ${version:-unknown}"
elif [ -n "$previous_commit" ]; then
    version="$version (unchanged)"
fi
network="this computer only"
if [ "$(setting PMS_BIND)" = 0.0.0.0 ]; then
    lan=$(lan_address || true)
    network="the network${lan:+ (this computer is $lan)}"
fi
# Warnings and failures only, each on its own line under the first.
status=$("${compose[@]}" exec -T -u www-data pms pms-spark pms:doctor --brief --no-header 2>/dev/null | sed '/^[[:space:]]*$/d' | sed '2,$s/^/                   /' || true)

echo
echo "=================================================================="
echo "  Personal Media Server is running"
echo
echo "  Open:            $address"
echo "  Administration:  ${address%/}/admin"
echo "  Version:         ${version:-unknown}"
echo "  Reachable from:  $network"
echo "  Next update:     cd \"$PWD\" && git pull && bash install.sh"
echo "  Update button:   $button"
echo "  Checks:          ${status:-could not be run; see: docker compose -f compose.prod.yaml exec -u www-data pms pms-spark pms:doctor}"
echo "=================================================================="

