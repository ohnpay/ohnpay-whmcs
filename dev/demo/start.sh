#!/bin/sh
# A shop to click through on the real OhnPay Sandbox: https://localhost:8443
# Needs PHP, Node and OpenSSL. The certificate is made here, so the browser warns once.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
tls="${TMPDIR:-/tmp}/ohnpay-whmcs-tls"
if [ ! -f "$tls/cert.pem" ]; then
  mkdir -p "$tls"
  chmod 700 "$tls"
  openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj /CN=localhost \
    -addext subjectAltName=DNS:localhost -keyout "$tls/key.pem" -out "$tls/cert.pem" 2>/dev/null
fi

php -q -S 127.0.0.1:8098 "$here/router.php" &
php_pid=$!
trap 'kill "$php_pid" 2>/dev/null' EXIT INT TERM
node "$here/https.mjs" "$tls"
