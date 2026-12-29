#!/usr/bin/env bash
# Installs or updates Personal Media Server from its published Docker image:
#   curl -fsSL https://personal-media.com/install.sh | bash
# It asks for the folder with your movies and shows and whether other devices on your network should
# reach the server, writes compose.yaml and .env into ~/pms, starts the server and prints the address.
# Run it again to update: nothing is asked twice. It writes only inside its folder.
#
# Answers can be given in front instead of typed:
#   curl -fsSL https://personal-media.com/install.sh | PMS_MEDIA_PATH=/srv/media PMS_LAN=yes bash
#   PMS_DIR       another folder than ~/pms
#   PMS_LAN       yes or no: phones, TVs and other computers on the network may reach the server
#   PMS_TLS_DOMAIN  with PMS_LAN=yes: this computer's address or name on the network
#   PMS_VERSION   a release instead of the newest, for example 0.6.0
#   PMS_DRY_RUN=1 show what would be written and run, and do nothing
set -euo pipefail

REPO=LogicFramework/Personal-Media-Server
# The first release whose image has the setup link and the assistant this script relies on.
MIN_VERSION=0.5.9
COMMAND='curl -fsSL https://personal-media.com/install.sh | bash'

fail() { echo "ERROR: $*" >&2; exit 1; }

# One value of .env, without its quotes; empty when the file or the line is missing.
unquoted() { sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\\(.*\\)'\$/\\1/"; }
setting() { [ ! -f "$env_file" ] || sed -n "s/^$1=//p" "$env_file" | tail -n 1 | unquoted; }
# What will be in .env is kept in memory until everything is known, then written at once.
put() { drop "$1"; env_lines="$env_lines$1=\"$2\""$'\n'; }
drop() { env_lines=$(printf '%s' "$env_lines" | grep -v "^$1=" || true); [ -z "$env_lines" ] || env_lines="$env_lines"$'\n'; }
planned() { printf '%s' "$env_lines" | sed -n "s/^$1=//p" | tail -n 1 | unquoted; }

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
# The script arrives through a pipe, so questions are read from the terminal itself.
has_terminal() { [ -r /dev/tty ] && { : < /dev/tty; } 2>/dev/null; }
ask() {
    reply=''
    has_terminal || return 1
    printf '%s' "$1" > /dev/tty
    IFS= read -r reply < /dev/tty || return 1
}
# True when version $1 is lower than $2 (three numbers; anything after them is ignored).
older_than() {
    local a b i
    IFS=. read -r -a a <<< "${1%%-*}"
    IFS=. read -r -a b <<< "${2%%-*}"
    for i in 0 1 2; do
        [ "$((10#${a[$i]:-0}))" -ge "$((10#${b[$i]:-0}))" ] || return 0
        [ "$((10#${a[$i]:-0}))" -le "$((10#${b[$i]:-0}))" ] || return 1
    done
    return 1
}

main() {
    command -v docker >/dev/null 2>&1 || fail "Docker is not installed: https://docs.docker.com/get-docker/"
    docker compose version >/dev/null 2>&1 || fail "The Docker Compose plugin is missing: https://docs.docker.com/compose/install/"
    docker info >/dev/null 2>&1 || fail "Docker is not running, or this user may not use it."
    command -v curl >/dev/null 2>&1 || fail "curl is not installed."

    local dir=${PMS_DIR:-$HOME/pms}
    # Absolute, so that it means the same folder after the script moves into it.
    case "$dir" in /*) ;; *) dir="$PWD/$dir" ;; esac
    env_file="$dir/.env"
    # Every line of .env is kept as it is, comments too; only the installer's own keys are rewritten.
    env_lines=''
    [ ! -f "$env_file" ] || env_lines=$(cat "$env_file")
    [ -z "$env_lines" ] || env_lines="$env_lines"$'\n'

    # Another installation (from source, or made by hand elsewhere) has the same project and volume
    # names: starting here would take over its container and its database.
    local other
    other=$(docker compose ls --all --format json 2>/dev/null | tr '{' '\n' | grep '"Name":"pms-server"' | sed -n 's/.*"ConfigFiles":"\([^",]*\).*/\1/p' | head -n 1 || true)
    # The same folder under two spellings (a link, a trailing slash) is still this installation.
    resolved() { (cd "$1" 2>/dev/null && pwd -P) || echo "$1"; }
    if [ -n "$other" ] && [ "$(resolved "$(dirname "$other")")" != "$(resolved "$dir")" ]; then
        fail "Personal Media Server is already installed on this computer, in $(dirname "$other"). Nothing was changed. Update it there (docs/DEPLOYMENT.md, \"Updates\"), or set PMS_DIR to that folder if this installer made it."
    fi

    # --- The media folder: the environment, then .env, then a question.
    local media=${PMS_MEDIA_PATH:-$(setting PMS_MEDIA_PATH)}
    if [ -z "$media" ]; then
        ask "Folder with your movies and shows (you can drag it here): " || fail "No terminal to ask on. Say where your media is: curl -fsSL https://personal-media.com/install.sh | PMS_MEDIA_PATH=/path/to/media bash"
        # As typed or dragged into the terminal: quotes around it, a ~ in front, escaped spaces.
        media=$(printf '%s' "$reply" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^'\\(.*\\)'\$/\\1/" -e 's/^"\(.*\)"$/\1/' -e 's/\\\([ ()&]\)/\1/g')
        case "$media" in '~') media=$HOME ;; '~/'*) media="$HOME/${media#'~/'}" ;; esac
    fi
    [ -d "$media" ] || fail "There is no folder at: $media"
    case "$media" in *'"'* | *'$'*) fail 'The folder name must not contain " or $.' ;; esac
    media=$(cd "$media" && pwd)
    put PMS_MEDIA_PATH "$media"

    # --- Other devices: an answer in the environment always wins; otherwise asked once.
    local lan=${PMS_LAN:-}
    case "$lan" in '' | yes | no) ;; *) fail "PMS_LAN must be yes or no." ;; esac
    if [ -z "$lan" ] && [ -z "$(setting PMS_BIND)$(setting PMS_TLS_DOMAIN)$(setting PMS_BASE_URL)" ]; then
        # Nobody to ask: this computer only. The network is never let in without an answer.
        lan=no
        # Over SSH the browser is on another computer, so yes is what Enter means.
        local proposed=no
        [ -z "${SSH_CONNECTION:-}" ] || proposed=yes
        if ask "Should phones, TVs and other computers on your network reach the server? [$([ "$proposed" = yes ] && echo Y/n || echo y/N)] "; then
            case "$reply" in [Yy]*) lan=yes ;; [Nn]*) lan=no ;; *) lan=$proposed ;; esac
        fi
    fi
    if [ "$lan" = yes ]; then
        local domain=${PMS_TLS_DOMAIN:-}
        if [ -z "$domain" ]; then
            domain=$(setting PMS_TLS_DOMAIN)
            local guess
            guess=$(lan_address || true)
            if [ -z "$domain" ] && ask "Address of this computer on the network${guess:+ [$guess]}: "; then domain=$reply; fi
            domain=${domain:-$guess}
        fi
        [[ "$domain" =~ ^[A-Za-z0-9.-]+$ ]] || fail "That is not an IPv4 address or a host name: ${domain:-(empty)}. Give it as PMS_TLS_DOMAIN."
        put PMS_BIND 0.0.0.0
        put PMS_TLS_INTERNAL true
        put PMS_TLS_DOMAIN "$domain"
        [ -n "$(planned PMS_HTTPS_PORT)" ] || { if busy 443; then put PMS_HTTPS_PORT "$(free_port 8443)"; else put PMS_HTTPS_PORT 443; fi; }
    elif [ "$lan" = no ]; then
        put PMS_BIND 127.0.0.1
        drop PMS_TLS_INTERNAL
        drop PMS_TLS_DOMAIN
    fi

    [ -n "$(planned PMS_HTTP_PORT)" ] || put PMS_HTTP_PORT "$(free_port 7890)"
    [ -n "$(planned PMS_HTTPS_PORT)" ] || put PMS_HTTPS_PORT "$(free_port 8443)"

    # --- The release: the newest one, pre-releases included, unless one was named.
    local version=${PMS_VERSION:-}
    if [ -z "$version" ]; then
        version=$(curl -fsSL --max-time 20 "https://api.github.com/repos/$REPO/releases?per_page=1" 2>/dev/null | sed -n 's/.*"tag_name": *"\([^"]*\)".*/\1/p' | head -n 1 || true)
        [ -n "$version" ] || fail "The newest release could not be read from GitHub. Try again, or name one: PMS_VERSION=0.6.0"
    fi
    version=${version#v}
    [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[A-Za-z0-9.]+)?$ ]] || fail "Not a release number: $version"
    ! older_than "$version" "$MIN_VERSION" || fail "This installer needs release $MIN_VERSION or newer; $version is older."
    put PMS_VERSION "$version"

    local compose_url="https://raw.githubusercontent.com/$REPO/v$version/compose.image.yaml"

    # The answers above must reach Compose from .env alone, not from this shell.
    unset PMS_MEDIA_PATH PMS_BIND PMS_TLS_DOMAIN PMS_TLS_INTERNAL PMS_HTTP_PORT PMS_HTTPS_PORT PMS_BASE_URL PMS_VERSION

    if [ "${PMS_DRY_RUN:-}" = 1 ]; then
        echo "Dry run: nothing is written or started."
        echo "Folder: $dir"
        echo "--- .env"
        printf '%s' "$env_lines"
        echo "--- compose.yaml from $compose_url"
        echo "would run: docker compose pull"
        echo "would run: docker compose up -d --wait"
        return 0
    fi

    mkdir -p "$dir"
    cd "$dir"

    # Checked before it replaces the file in use.
    rm -f compose.yaml.new
    curl -fsSL --max-time 60 "$compose_url" -o compose.yaml.new || { rm -f compose.yaml.new; fail "compose.image.yaml of release $version could not be downloaded from GitHub."; }
    if ! grep -q '^name: pms-server$' compose.yaml.new || ! grep -q '^services:' compose.yaml.new; then
        rm -f compose.yaml.new
        fail "What GitHub answered for release $version is not the Compose file. Nothing was changed."
    fi

    (umask 077 && printf '%s' "$env_lines" > .env.new)
    chmod 600 .env.new

    echo "Media folder: $media (mounted read-only)"
    echo "Downloading release $version. The first time this takes a minute or two."
    # The image first: until it is here, the installation that runs now stays exactly as it is.
    if ! docker compose -f compose.yaml.new --env-file .env.new pull; then
        rm -f compose.yaml.new .env.new
        fail "The image of release $version could not be downloaded, so nothing was changed. Try again in a few minutes: a new release takes a while to publish its image."
    fi
    mv .env.new .env
    mv compose.yaml.new compose.yaml

    echo "Starting."
    if ! docker compose up -d --wait; then
        echo >&2
        echo "ERROR: the server did not start. The end of its log:" >&2
        docker compose logs --no-color --tail 40 pms >&2 2>&1 || true
        echo >&2
        echo "Fix the cause above, then run the installer again: $COMMAND" >&2
        exit 1
    fi

    local port address domain internal https
    port=$(setting PMS_HTTP_PORT)
    address=$(setting PMS_BASE_URL)
    domain=$(setting PMS_TLS_DOMAIN)
    internal=$(setting PMS_TLS_INTERNAL)
    if [ -z "$address" ] && [ -n "$domain" ]; then
        address="https://$domain/"
        https=$(setting PMS_HTTPS_PORT)
        [ "$internal" != true ] || [ "${https:-443}" = 443 ] || address="https://$domain:$https/"
    fi
    [ -n "$address" ] || address="http://localhost:$port/"

    # While no account exists: the link that creates the first administrator, with its code after the #.
    local open
    open=$(docker compose exec -T -u www-data pms pms-spark pms:setup:code --link --base "$address" 2>/dev/null | grep -E '/setup#code=[0-9a-f-]+$' | head -n 1 || true)

    local network="this computer only"
    [ "$(setting PMS_BIND)" != 0.0.0.0 ] || network="your network"
    local checks
    checks=$(docker compose exec -T -u www-data pms pms-spark pms:doctor --brief --no-header 2>/dev/null | sed '/^[[:space:]]*$/d' | sed '2,$s/^/                   /' || true)

    echo
    echo "=================================================================="
    echo "  Personal Media Server is running"
    echo
    echo "  Open:            ${open:-$address}"
    echo "  Version:         $version"
    echo "  Reachable from:  $network"
    echo "  Folder:          $dir"
    echo "  Next update:     $COMMAND"
    [ -z "$checks" ] || echo "  Checks:          $checks"
    echo "=================================================================="
    [ -z "$open" ] || echo "The link creates the first administrator; the pages after it finish the setup."
    if [ "$internal" = true ]; then
        echo "The browser warns once about the server's own certificate: continue past it. The setup"
        echo "pages then give you the certificate to install on each device, which ends the warning."
    fi
    if [ "$(setting PMS_BIND)" != 0.0.0.0 ] && [ -n "${SSH_CONNECTION:-}" ]; then
        local host
        host=$(echo "$SSH_CONNECTION" | awk '{ print $3 }')
        echo "You are connected over SSH. To open the link from your own computer, run there:"
        echo "  ssh -L $port:localhost:$port $(id -un)@$host"
        echo "Or let the network in: curl -fsSL https://personal-media.com/install.sh | PMS_LAN=yes bash"
    fi
    echo "Your own changes (a graphics device, another mount) go in $dir/compose.override.yaml; the installer never touches that file."
}

main "$@"
