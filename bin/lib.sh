#!/usr/bin/env bash
# Shared helpers for the bin/ scripts. Sourced, not executed.

# Install Composer dev dependencies (Docker composer:2) if vendor/ is missing or stale.
ensure_vendor() {
	if [ -f "$ROOT/vendor/autoload.php" ] && [ "$ROOT/vendor/autoload.php" -nt "$ROOT/composer.json" ]; then
		return 0
	fi
	echo "== composer install (dev dependencies, Docker)"
	local cmd=install
	[ -f "$ROOT/composer.lock" ] || cmd=update
	docker run --rm --user "$(id -u):$(id -g)" \
		-e COMPOSER_CACHE_DIR=/app/.cache/composer -e COMPOSER_HOME=/app/.cache/composer-home \
		-v "$ROOT":/app -w /app composer:2 composer "$cmd" --no-interaction --no-progress
}
