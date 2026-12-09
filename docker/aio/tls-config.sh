#!/bin/bash
# Writes what depends on whether HTTPS is switched on, into $PMS_RUN_DIR (default /run/pms):
#   nginx-listen.conf  where Nginx listens (included by nginx.conf)
#   nginx.port         the port Nginx answers on, for the health check
#   Caddyfile          only with PMS_TLS_DOMAIN: Caddy gets the certificate and fronts Nginx
# Settings: PMS_TLS_DOMAIN (host name), PMS_TLS_EMAIL (optional, for Let's Encrypt notices),
# PMS_TLS_CERT and PMS_TLS_KEY (optional: your own certificate files inside the container instead of
# Let's Encrypt). Nothing from the environment reaches the files unchecked.
set -euo pipefail

DIR="${PMS_RUN_DIR:-/run/pms}"
DOMAIN="${PMS_TLS_DOMAIN:-}"
EMAIL="${PMS_TLS_EMAIL:-}"
CERT="${PMS_TLS_CERT:-}"
KEY="${PMS_TLS_KEY:-}"
INNER=8081

fail() { echo "pms-tls-config: $*" >&2; exit 1; }

mkdir -p "$DIR"
rm -f "$DIR/Caddyfile"

if [ -z "$DOMAIN" ]; then
    printf 'listen 80 default_server;\n' > "$DIR/nginx-listen.conf"
    printf '80\n' > "$DIR/nginx.port"
    exit 0
fi

# A real host name: letters, digits, dots and hyphens, at least one dot, a last label with a letter.
[[ "$DOMAIN" =~ ^[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+$ ]] \
    && [[ "${DOMAIN##*.}" =~ [A-Za-z] ]] \
    || fail "PMS_TLS_DOMAIN must be a host name such as pms.example.com"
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
    [ -z "$EMAIL" ] || printf '	email %s
' "$EMAIL"
    echo '}'
    echo
    echo ':80 {'
    printf '	reverse_proxy 127.0.0.1:%s
' "$INNER"
    echo '}'
    echo
    echo "$DOMAIN {"
    [ -z "$CERT" ] || printf '	tls %s %s
' "$CERT" "$KEY"
    printf '	header Strict-Transport-Security "max-age=31536000"
'
    printf '	reverse_proxy 127.0.0.1:%s
' "$INNER"
    echo '}'
} > "$DIR/Caddyfile"
