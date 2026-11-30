#!/usr/bin/env bash
# Unit tests (pure PHP, no WordPress) on PHP 7.4 and 8.3, in Docker.
# Usage: bin/test-unit.sh [phpunit args...]
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
. "$ROOT/bin/lib.sh"

ensure_vendor

status=0
for version in 7.4 8.3; do
	echo "== PHPUnit (unit) on php:${version}-cli"
	if ! docker run --rm --user "$(id -u):$(id -g)" -v "$ROOT":/app -w /app "php:${version}-cli" \
		php vendor/bin/phpunit -c phpunit-unit.xml.dist "$@"; then
		status=1
	fi
done
exit "$status"
