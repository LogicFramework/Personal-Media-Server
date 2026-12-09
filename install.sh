#!/usr/bin/env bash
# Installs or updates Personal Media Server with Docker: asks for the media folder, picks free
# ports, writes them to .env, starts the all-in-one image and prints how to sign in the first time.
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

media=$(setting PMS_MEDIA_PATH)
if [ -z "$media" ]; then
    media=${1:-}
    [ -n "$media" ] || read -r -p "Folder with your movies and shows: " media
    [ -d "$media" ] || fail "There is no folder at: $media"
    case "$media" in *'"'* | *'$'*) fail 'The folder name must not contain " or $.' ;; esac
    media=$(cd "$media" && pwd)
    save PMS_MEDIA_PATH "$media"
fi

port=$(setting PMS_HTTP_PORT)
if [ -z "$port" ]; then
    port=$(free_port 8080)
    save PMS_HTTP_PORT "$port"
fi
[ -n "$(setting PMS_HTTPS_PORT)" ] || save PMS_HTTPS_PORT "$(free_port 8443)"

echo "Media folder: $media (mounted read-only)"
echo "Building and starting. The first time this takes several minutes."
"${compose[@]}" up -d --build --wait

address=$(setting PMS_BASE_URL)
domain=$(setting PMS_TLS_DOMAIN)
[ -n "$address" ] || { [ -n "$domain" ] && address="https://$domain/"; } || address="http://localhost:$port/"

echo
echo "Personal Media Server is running: $address"
"${compose[@]}" exec -T -u www-data pms pms-spark pms:setup:code
