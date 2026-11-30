#!/usr/bin/env bash
# Integration tests on the WordPress test library, in Docker.
#
# Usage: bin/test-integration.sh [none|tutor|lifterlms|learndash-stub|woocommerce|woocommerce-legacy|memberpress-stub] [phpunit args...]
# (woocommerce = HPOS order tables; woocommerce-legacy = posts-table order storage, sync off)
#
# Brings up MariaDB (mariadb:11.4) on a private Docker network, downloads
# WordPress core and (when asked) one plugin at a pinned version into
# tests/.wp/ (cached between runs), runs PHPUnit inside wordpress:cli-php8.3
# (it has mysqli), and removes the network and containers on exit.
# Nothing is published on a host port.
#
# TRANSCODELY_IT_PHP=7.4 runs PHPUnit on PHP 7.4 instead: a local image built
# FROM php:7.4-cli with the mysqli extension compiled from the image's own PHP
# sources (no download). Downloads and unzips still use wordpress:cli-php8.3.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
. "$ROOT/bin/lib.sh"

LMS="${1:-none}"
if [ $# -gt 0 ]; then shift; fi

WP_VERSION="7.1.3"         # matches wp-phpunit/wp-phpunit in composer.json
TUTOR_VERSION="4.2.3"
LIFTERLMS_VERSION="11.1.1"
WOOCOMMERCE_VERSION="11.3.1"  # Requires PHP 7.4, WordPress 7.0 (its readme.txt)

case "$LMS" in
	none|learndash-stub|memberpress-stub) PLUGIN_SLUG="" ;;
	tutor) PLUGIN_SLUG="tutor"; PLUGIN_VERSION="$TUTOR_VERSION" ;;
	lifterlms) PLUGIN_SLUG="lifterlms"; PLUGIN_VERSION="$LIFTERLMS_VERSION" ;;
	woocommerce|woocommerce-legacy) PLUGIN_SLUG="woocommerce"; PLUGIN_VERSION="$WOOCOMMERCE_VERSION" ;;
	*) echo "unknown mode '$LMS' (none|tutor|lifterlms|learndash-stub|woocommerce|woocommerce-legacy|memberpress-stub)" >&2; exit 2 ;;
esac

ensure_vendor

WP_DIR="$ROOT/tests/.wp"
CORE_DIR="$WP_DIR/wordpress-$WP_VERSION"
# Unique per worktree and per run, so parallel runs from other worktrees never collide.
RUN_ID="transcodely-it-$(printf '%s' "$ROOT" | cksum | cut -d' ' -f1)-$$"
NET="$RUN_ID-net"
DB="$RUN_ID-db"
IMAGE="wordpress:cli-php8.3"
TEST_IMAGE="$IMAGE"
case "${TRANSCODELY_IT_PHP:-8.3}" in
	8.3) ;;
	7.4)
		TEST_IMAGE="transcodely-it-php74:local"
		if ! docker image inspect "$TEST_IMAGE" >/dev/null 2>&1; then
			echo "== building $TEST_IMAGE (php:7.4-cli + mysqli, offline)"
			printf 'FROM php:7.4-cli\nRUN docker-php-ext-install mysqli >/dev/null\n' | docker build -q -t "$TEST_IMAGE" - >/dev/null
		fi
		;;
	*) echo "TRANSCODELY_IT_PHP must be 8.3 or 7.4" >&2; exit 2 ;;
esac
UIDGID="$(id -u):$(id -g)"

cleanup() {
	docker rm -f "$DB" >/dev/null 2>&1 || true
	docker network rm "$NET" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

mkdir -p "$WP_DIR/cache"

# 1. WordPress core (cached).
if [ ! -f "$CORE_DIR/wp-includes/version.php" ]; then
	echo "== downloading WordPress $WP_VERSION"
	docker run --rm --user "$UIDGID" -v "$ROOT":/app -w /app "$IMAGE" sh -euc "
		curl -fsSL -o /app/tests/.wp/cache/wordpress-$WP_VERSION.zip https://downloads.wordpress.org/release/wordpress-$WP_VERSION.zip
		rm -rf /tmp/wp && mkdir -p /tmp/wp && unzip -q /app/tests/.wp/cache/wordpress-$WP_VERSION.zip -d /tmp/wp
		rm -rf /app/tests/.wp/wordpress-$WP_VERSION && mv /tmp/wp/wordpress /app/tests/.wp/wordpress-$WP_VERSION
	"
fi

PLUGIN_MOUNT=()

# 2. The plugin (cached), installed alone: Tutor and LifterLMS share the `lesson` post type.
rm -rf "$CORE_DIR/wp-content/plugins/tutor" "$CORE_DIR/wp-content/plugins/lifterlms" "$CORE_DIR/wp-content/plugins/woocommerce"
if [ -n "$PLUGIN_SLUG" ]; then
	ZIP="$WP_DIR/cache/$PLUGIN_SLUG.$PLUGIN_VERSION.zip"
	if [ ! -s "$ZIP" ]; then
		echo "== downloading $PLUGIN_SLUG $PLUGIN_VERSION"
		docker run --rm --user "$UIDGID" -v "$ROOT":/app -w /app "$IMAGE" \
			curl -fsSL -o "/app/tests/.wp/cache/$PLUGIN_SLUG.$PLUGIN_VERSION.zip" \
			"https://downloads.wordpress.org/plugin/$PLUGIN_SLUG.$PLUGIN_VERSION.zip"
	fi
	if [ "$PLUGIN_SLUG" = "woocommerce" ]; then
		# WooCommerce is ~10k files: unzipping it through the host bind mount takes many minutes,
		# so it is unpacked once into a Docker volume and mounted over the plugin directory.
		PLUGIN_VOLUME="transcodely-it-$PLUGIN_SLUG-$PLUGIN_VERSION"
		if ! docker run --rm -v "$PLUGIN_VOLUME":/p "$IMAGE" test -f "/p/.unpacked-$PLUGIN_VERSION"; then
			echo "== unpacking $PLUGIN_SLUG $PLUGIN_VERSION into volume $PLUGIN_VOLUME"
			docker run --rm --user 0:0 -v "$ROOT/tests/.wp/cache":/zip:ro -v "$PLUGIN_VOLUME":/p "$IMAGE" sh -euc "
				rm -rf /p/* /p/.unpacked-* /tmp/u && mkdir /tmp/u
				unzip -q /zip/$PLUGIN_SLUG.$PLUGIN_VERSION.zip -d /tmp/u
				cp -a /tmp/u/$PLUGIN_SLUG/. /p/ && chmod -R a+rX /p && touch /p/.unpacked-$PLUGIN_VERSION
			"
		fi
		PLUGIN_MOUNT=(-v "$PLUGIN_VOLUME:/app/tests/.wp/wordpress-$WP_VERSION/wp-content/plugins/$PLUGIN_SLUG:ro")
	else
		docker run --rm --user "$UIDGID" -v "$ROOT":/app -w /app "$IMAGE" \
			unzip -q "/app/tests/.wp/cache/$PLUGIN_SLUG.$PLUGIN_VERSION.zip" -d "/app/tests/.wp/wordpress-$WP_VERSION/wp-content/plugins"
	fi
fi

# 3. Database. On a busy machine MariaDB's first start can time out inside its own
# entrypoint ("Unable to start server"); start it again (up to 3 times) instead of
# letting WordPress fail later with "Error establishing a database connection".
docker network create "$NET" >/dev/null
db_ready=0
for attempt in 1 2 3; do
	docker rm -f "$DB" >/dev/null 2>&1 || true
	docker run -d --name "$DB" --network "$NET" \
		-e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=wordpress_test \
		-e MARIADB_USER=wp -e MARIADB_PASSWORD=wp \
		mariadb:11.4 >/dev/null
	echo "== waiting for MariaDB (attempt $attempt)"
	for _ in $(seq 1 180); do
		if [ "$(docker inspect -f '{{.State.Running}}' "$DB" 2>/dev/null)" != "true" ]; then
			break
		fi
		if docker exec "$DB" mariadb-admin ping -uroot -proot --silent >/dev/null 2>&1 \
			&& docker exec "$DB" mariadb -uwp -pwp -e 'SELECT 1' wordpress_test >/dev/null 2>&1; then
			db_ready=1
			break
		fi
		sleep 1
	done
	[ "$db_ready" -eq 1 ] && break
	docker logs "$DB" 2>&1 | tail -3 >&2 || true
done
if [ "$db_ready" -ne 1 ]; then
	echo "MariaDB did not start" >&2
	exit 1
fi

# 4. Test config.
cat > "$WP_DIR/wp-tests-config.php" <<PHP
<?php
define( 'ABSPATH', '/app/tests/.wp/wordpress-$WP_VERSION/' );
define( 'WP_DEFAULT_THEME', 'default' );
define( 'WP_DEBUG', true );
define( 'DB_NAME', 'wordpress_test' );
define( 'DB_USER', 'wp' );
define( 'DB_PASSWORD', 'wp' );
define( 'DB_HOST', '$DB' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
\$table_prefix = 'wptests_';
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
PHP

# 5. PHPUnit.
echo "== PHPUnit (integration, mode=$LMS, WordPress $WP_VERSION, $TEST_IMAGE)"
# A plugin that calls exit() during bootstrap would end PHPUnit with status 0 and no tests;
# the JUnit log only exists if PHPUnit really finished.
JUNIT="$WP_DIR/junit-$LMS-php${TRANSCODELY_IT_PHP:-8.3}.xml"
rm -f "$JUNIT"
set +e
docker run --rm --user "$UIDGID" --network "$NET" -v "$ROOT":/app ${PLUGIN_MOUNT[@]+"${PLUGIN_MOUNT[@]}"} -w /app \
	-e WP_PHPUNIT__TESTS_CONFIG=/app/tests/.wp/wp-tests-config.php \
	-e TRANSCODELY_TEST_LMS="$LMS" \
	"$TEST_IMAGE" php vendor/bin/phpunit -c phpunit-integration.xml.dist --log-junit "/app/tests/.wp/$(basename "$JUNIT")" "$@"
status=$?
set -e
if [ "$status" -eq 0 ] && [ ! -s "$JUNIT" ]; then
	echo "PHPUnit exited 0 but wrote no JUnit log: the run was cut short (exit during bootstrap?)" >&2
	exit 1
fi
exit "$status"
