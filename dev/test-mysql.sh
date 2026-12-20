#!/bin/sh
# Run the tests on a real MySQL, whose named locks SQLite does not have. Needs Docker.
set -eu

cd "$(dirname "$0")/.."
name="ohnpay-whmcs-test-$$"
trap 'docker rm -f "$name" >/dev/null 2>&1' EXIT

docker run -d --name "$name" -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -e MYSQL_DATABASE=whmcs -p 127.0.0.1::3306 mysql:8.0 >/dev/null
port="$(docker port "$name" 3306/tcp | head -1 | sed 's/.*://')"

# The image starts MySQL once without a network first, so ask over TCP.
tries=0
until docker exec "$name" mysql -h127.0.0.1 -uroot -e 'SELECT 1' whmcs >/dev/null 2>&1; do
  tries=$((tries + 1))
  [ "$tries" -lt 90 ] || { echo "MySQL did not start" >&2; exit 1; }
  sleep 1
done

TEST_MYSQL="127.0.0.1:$port" vendor/bin/phpunit "$@"
