#!/bin/bash
# Writes the Nginx locations of the media folders into $PMS_RUN_DIR (default /run/pms):
# one internal location /_media/<key>/ for every "key:/absolute/path" of the list.
#   pms-media-config main:/media/main,media2:/media/media2
set -euo pipefail

DIR="${PMS_RUN_DIR:-/run/pms}"
OUT="$DIR/nginx-media.conf"

fail() { echo "pms-media-config: $*" >&2; rm -f "$OUT"; exit 1; }

mkdir -p "$DIR"
: > "$OUT"

IFS=',' read -r -a entries <<< "${1:-}"
keys=' '
for entry in "${entries[@]}"; do
    # Trim the spaces around an entry.
    entry="${entry#"${entry%%[![:space:]]*}"}"
    entry="${entry%"${entry##*[![:space:]]}"}"
    [ -n "$entry" ] || continue
    [[ "$entry" == *:* ]] || fail "not key:/absolute/path: $entry"
    key=${entry%%:*}
    path=${entry#*:}
    [[ "$key" =~ ^[a-z0-9_-]+$ ]] || fail "a media root key has lower case letters, digits, _ and - only: $key"
    [[ "$keys" != *" $key "* ]] || fail "the media root key is used twice: $key"
    keys="$keys$key "
    while [[ "$path" == */ ]]; do path=${path%/}; done
    [[ "$path" == /* ]] || fail "not an absolute folder below /: $entry"
    # Nothing that would end the quoted value or mean something to Nginx.
    case "$path" in
        *'"'* | *'$'* | *';'* | *'{'* | *'}'* | *'\'* | *$'\n'* | *$'\r'*) fail "unsupported character in the path of $key" ;;
    esac
    case "$path/" in
        */../* | */./*) fail "the path of $key must not contain . or .." ;;
        /data/* | /var/* | /run/* | /etc/* | /proc/*) fail "$path is not a place for media" ;;
    esac
    printf 'location ^~ /_media/%s/ {\n    include /etc/nginx/pms/pms-internal.conf;\n    alias "%s/";\n}\n' "$key" "$path" >> "$OUT"
done

[ "$keys" != ' ' ] || fail "no media folder is configured"
