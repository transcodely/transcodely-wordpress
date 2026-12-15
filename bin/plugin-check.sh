#!/usr/bin/env bash
# Run the wordpress.org Plugin Check (plugin-check) against the built zip in a
# throwaway WordPress (MariaDB + WP-CLI in Docker). Exits non-zero on any ERROR.
# Usage: bin/plugin-check.sh   (builds the zip first)
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
"$ROOT/bin/build-zip.sh" >/dev/null

SUFFIX="$(printf '%s' "$ROOT" | cksum | cut -d' ' -f1)-$$"
NET="transcodely-pc-$SUFFIX"
DB="transcodely-pc-db-$SUFFIX"
WORK="$(mktemp -d)"
cleanup() {
	docker rm -f "$DB" >/dev/null 2>&1 || true
	docker network rm "$NET" >/dev/null 2>&1 || true
	rm -rf "$WORK"
}
trap cleanup EXIT

cp "$ROOT"/build/transcodely-video-*.zip "$WORK/transcodely-video.zip"
chmod -R a+rwX "$WORK"

docker network create "$NET" >/dev/null
docker run -d --rm --name "$DB" --network "$NET" \
	-e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=wp mariadb:11.4 >/dev/null
for _ in $(seq 1 60); do
	docker exec "$DB" mariadb -uroot -proot -e 'select 1' >/dev/null 2>&1 && break
	sleep 2
done

docker run --rm --network "$NET" -v "$WORK":/pc --user 33:33 -e HOME=/tmp \
	-e DB_HOST="$DB" wordpress:cli-php8.3 sh -c '
set -e
WP="php -d memory_limit=1G /usr/local/bin/wp"
mkdir /tmp/wp && cd /tmp/wp
$WP core download --quiet
$WP config create --dbname=wp --dbuser=root --dbpass=root --dbhost="$DB_HOST" --skip-check --quiet
$WP core install --url=http://localhost --title=PluginCheck --admin_user=admin --admin_password=admin \
	--admin_email=admin@example.com --skip-email --quiet
echo "WordPress $($WP core version)"
$WP plugin install plugin-check --activate --quiet
echo "Plugin Check $($WP plugin get plugin-check --field=version)"
$WP plugin install /pc/transcodely-video.zip --activate --quiet
$WP plugin check transcodely-video --format=csv > /pc/result.csv 2>&1 || true
'

cat "$WORK/result.csv"
if grep -q ',ERROR,' "$WORK/result.csv"; then
	echo "Plugin Check: errors found" >&2
	exit 1
fi
echo "Plugin Check: no errors"
