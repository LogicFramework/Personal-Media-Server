#!/bin/bash
# Writes what depends on whether HTTPS is switched on, into $PMS_RUN_DIR (default /run/pms):
#   nginx-listen.conf  where Nginx listens (included by nginx.conf)
#   nginx.port         the port Nginx answers on, for the health check
#   Caddyfile          only with PMS_TLS_DOMAIN: Caddy gets the certificate and fronts Nginx
# Settings: PMS_TLS_DOMAIN (host name), PMS_TLS_EMAIL (optional, for Let's Encrypt notices),
# PMS_TLS_CERT and PMS_TLS_KEY (optional: your own certificate files inside the container instead of
# Let's Encrypt), PMS_TLS_INTERNAL=true (a certificate from Caddy's own authority, for an address
# or name on the home network). Nothing from the environment reaches the files unchecked.
set -euo pipefail

DIR="${PMS_RUN_DIR:-/run/pms}"
DOMAIN="${PMS_TLS_DOMAIN:-}"
EMAIL="${PMS_TLS_EMAIL:-}"
CERT="${PMS_TLS_CERT:-}"
KEY="${PMS_TLS_KEY:-}"
INTERNAL="${PMS_TLS_INTERNAL:-}"
INNER=8081

fail() { echo "pms-tls-config: $*" >&2; exit 1; }

mkdir -p "$DIR"
rm -f "$DIR/Caddyfile"

case "$INTERNAL" in
    '' | false | 0 | no) INTERNAL='' ;;
    true | 1 | yes) INTERNAL=true ;;
    *) fail "PMS_TLS_INTERNAL must be true or false" ;;
esac

if [ -z "$DOMAIN" ]; then
    [ -z "$INTERNAL" ] || fail "PMS_TLS_INTERNAL needs PMS_TLS_DOMAIN: this computer's address or name on the network"
    printf 'listen 80 default_server;\n' > "$DIR/nginx-listen.conf"
    printf '80\n' > "$DIR/nginx.port"
    exit 0
fi

LABEL='[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?'
OCTET='(25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])'
if [ -n "$INTERNAL" ]; then
    # An IPv4 address, or a host name which may be a single word (nas, nas.local).
    if [[ ! "$DOMAIN" =~ ^$OCTET\.$OCTET\.$OCTET\.$OCTET$ ]]; then
        [[ "$DOMAIN" =~ ^$LABEL(\.$LABEL)*$ ]] && [[ "${DOMAIN##*.}" =~ [A-Za-z] ]] \
            || fail "PMS_TLS_DOMAIN must be an IPv4 address or a host name such as 192.168.1.10 or nas.local"
    fi
    [ -z "$CERT$KEY" ] || fail "use either PMS_TLS_INTERNAL or your own certificate files"
else
    # A real host name: letters, digits, dots and hyphens, at least one dot, a last label with a letter.
    [[ "$DOMAIN" =~ ^$LABEL(\.$LABEL)+$ ]] && [[ "${DOMAIN##*.}" =~ [A-Za-z] ]] \
        || fail "PMS_TLS_DOMAIN must be a host name such as pms.example.com (an address needs PMS_TLS_INTERNAL=true)"
fi
[ "${#DOMAIN}" -le 253 ] || fail "PMS_TLS_DOMAIN is too long"
if [ -n "$EMAIL" ]; then
    [[ "$EMAIL" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || fail "PMS_TLS_EMAIL is not an e-mail address"
fi
if [ -n "$CERT$KEY" ]; then
    [ -n "$CERT" ] && [ -n "$KEY" ] || fail "set both PMS_TLS_CERT and PMS_TLS_KEY, or neither"
    [[ "$CERT" =~ ^/[A-Za-z0-9._/-]+$ && "$KEY" =~ ^/[A-Za-z0-9._/-]+$ ]] || fail "PMS_TLS_CERT and PMS_TLS_KEY must be plain absolute paths"
    [ -r "$CERT" ] && [ -r "$KEY" ] || fail "the certificate or key file cannot be read"
fi

# Behind Caddy, Nginx listens on the loopback only and trusts the client address Caddy reports.
cat > "$DIR/nginx-listen.conf" <<NGINX
listen 127.0.0.1:$INNER default_server;
set_real_ip_from 127.0.0.1;
real_ip_header X-Forwarded-For;
NGINX
printf '%s\n' "$INNER" > "$DIR/nginx.port"

{
    # Tabs, as `caddy fmt` writes them.
    echo '{'
    printf '	admin off
'
    # Plain HTTP stays available on every address; Caddy only answers the certificate challenge there.
    printf '	auto_https disable_redirects
'
    [ -z "$EMAIL" ] || printf '\temail %s\n' "$EMAIL"
    if [ -n "$INTERNAL" ]; then
        # Caddy runs without root, and nothing in the container uses the system's trust store.
        printf '\tskip_install_trust\n'
        # A client that connects to an address sends no name; this is the certificate it gets.
        printf '\tdefault_sni %s\n' "$DOMAIN"
    fi
    echo '}'
    echo
    echo ':80 {'
    printf '	reverse_proxy 127.0.0.1:%s
' "$INNER"
    echo '}'
    echo
    echo "$DOMAIN {"
    if [ -n "$INTERNAL" ]; then
        # No Strict-Transport-Security: a home server may go back to plain HTTP.
        printf '\ttls internal\n'
    else
        [ -z "$CERT" ] || printf '\ttls %s %s\n' "$CERT" "$KEY"
        printf '\theader Strict-Transport-Security "max-age=31536000"\n'
    fi
    printf '	reverse_proxy 127.0.0.1:%s
' "$INNER"
    echo '}'
} > "$DIR/Caddyfile"
