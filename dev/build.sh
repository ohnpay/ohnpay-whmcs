#!/bin/sh
# Build dist/ohnpay-whmcs.zip, to unpack in the WHMCS folder. Needs Docker and a
# `composer install`: the zip gets the copy of the SDK that is in vendor/.
set -eu

root="$(cd "$(dirname "$0")/.." && pwd)"
mkdir -p "$root/dist"

docker run --rm --user "$(id -u):$(id -g)" -v "$root":/plugin:ro -v "$root/dist":/dist \
  composer:2 php /plugin/dev/build.php /plugin /dist/ohnpay-whmcs.zip

# On the oldest PHP the plugin supports.
docker run --rm -v "$root/dist":/dist:ro -v "$root/dev":/dev-scripts:ro php:7.4-cli-alpine sh -c \
  'mkdir /tmp/whmcs && cd /tmp/whmcs && unzip -q /dist/ohnpay-whmcs.zip && php /dev-scripts/check-zip.php /tmp/whmcs'

echo "Built dist/ohnpay-whmcs.zip"
