#!/bin/bash
# The public demo container answers requests and opens no connection: not to the internet, not to
# the local network, not to this host. Needs root. Read it before you run it.
#
#   firewall.sh apply    add the rules (safe to repeat; puts them back at the top)
#   firewall.sh remove   take them away
#   firewall.sh unit     print a systemd unit that applies them at boot and after Docker restarts
#
# IPv4: traffic from the demo network (by subnet and by bridge, so a forged source address does
# not help) may only be a reply, so a connection it opened before the rules were there dies too.
# IPv6: the network has none; whatever comes over its bridge is dropped (skipped on a host without
# IPv6). The subnet, the bridge name and the container name follow compose.yaml.
set -euo pipefail

SUBNET=172.31.240.0/24
BRIDGE=pms-demo0
CHAIN=PMS-DEMO
INSTALLED=/usr/local/sbin/pms-demo-firewall
CONTAINER=pms-demo-pms-1

ipt() { iptables -w "$@"; }
ipt6() { ip6tables -w "$@"; }
has_ipv6() { [ -e /proc/net/if_inet6 ]; }
# Only answers to connections made to the container; never what the container started itself.
REPLIES=(-m conntrack --ctstate "RELATED,ESTABLISHED" --ctdir REPLY -j ACCEPT)

# Puts "-A <hook> <match...> -j <target>" first in the hook and removes older copies of it. The
# new one is added before the old ones go, so there is no moment without the rule.
# Usage: first <ipt|ipt6> <hook> <target> <match...>
first() {
    local cmd=$1 hook=$2 target=$3 line
    shift 3
    "$cmd" -I "$hook" 1 "$@" -j "$target"
    # In the output of -S the first line is the chain itself, so rule N is on line N+1.
    "$cmd" -S "$hook" | { grep -nxF -- "-A $hook $* -j $target" || true; } | cut -d: -f1 | sort -rn |
        while read -r line; do
            [ "$line" -le 2 ] || "$cmd" -D "$hook" "$((line - 1))"
        done
}

# Usage: drop_all <ipt|ipt6> <hook> <target> <match...>
drop_all() {
    local cmd=$1 hook=$2 target=$3
    shift 3
    while "$cmd" -C "$hook" "$@" -j "$target" 2> /dev/null; do
        "$cmd" -D "$hook" "$@" -j "$target"
    done
}

apply() {
    # Without this chain (Docker stopped, or set to use nftables) forwarded traffic would not be
    # filtered: stop rather than protect only half.
    ipt -S DOCKER-USER > /dev/null 2>&1 || {
        echo "No DOCKER-USER chain in iptables: is Docker running with its iptables firewall?" >&2
        exit 1
    }

    ipt -S "$CHAIN" > /dev/null 2>&1 || ipt -N "$CHAIN"
    # Refilled only when it is not already right, so that re-applying leaves no gap.
    if ! { ipt -C "$CHAIN" "${REPLIES[@]}" 2> /dev/null &&
        ipt -C "$CHAIN" -j DROP 2> /dev/null && [ "$(ipt -S "$CHAIN" | grep -c '^-A ')" = 2 ]; }; then
        ipt -F "$CHAIN"
        ipt -A "$CHAIN" "${REPLIES[@]}"
        ipt -A "$CHAIN" -j DROP
    fi

    # Forwarded traffic (internet, local network, other containers) and traffic to this host.
    for hook in DOCKER-USER INPUT; do
        first ipt "$hook" "$CHAIN" -s "$SUBNET"
        first ipt "$hook" "$CHAIN" -i "$BRIDGE"
    done
    if has_ipv6; then
        for hook in FORWARD INPUT; do
            first ipt6 "$hook" DROP -i "$BRIDGE"
        done
    fi

    echo "Demo firewall applied."
}

remove() {
    for hook in DOCKER-USER INPUT; do
        drop_all ipt "$hook" "$CHAIN" -s "$SUBNET"
        drop_all ipt "$hook" "$CHAIN" -i "$BRIDGE"
    done
    if has_ipv6; then
        for hook in FORWARD INPUT; do
            drop_all ipt6 "$hook" DROP -i "$BRIDGE"
        done
    fi
    if ipt -S "$CHAIN" > /dev/null 2>&1; then
        ipt -F "$CHAIN"
        ipt -X "$CHAIN"
    fi

    echo "Demo firewall removed."
}

# The unit also starts the container, and only after the rules are in place: compose.yaml has
# "restart: on-failure", so Docker does not start it by itself at boot. No ExecStop: the rules stay
# while Docker stops and starts.
unit() {
    local docker
    docker=$(command -v docker) || { echo "docker not found" >&2; exit 1; }
    cat << UNIT
[Unit]
Description=Firewall of the PMS public demo container
After=docker.service
Requires=docker.service
PartOf=docker.service

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=$INSTALLED apply
ExecStartPost=$docker start $CONTAINER

[Install]
WantedBy=multi-user.target docker.service
UNIT
}

case "${1:-}" in
    apply) apply ;;
    remove) remove ;;
    unit) unit ;;
    *)
        echo "Usage: $0 apply|remove|unit" >&2
        exit 2
        ;;
esac
