#!/usr/bin/env bash
# PHP_CodeSniffer with WordPress Coding Standards + PHPCompatibilityWP, in Docker.
# Usage: bin/phpcs.sh [phpcs args...]   (bin/phpcs.sh --fix runs phpcbf instead)
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
. "$ROOT/bin/lib.sh"

ensure_vendor
mkdir -p "$ROOT/.cache"

tool=phpcs
if [ "${1:-}" = "--fix" ]; then
	tool=phpcbf
	shift
fi
exec docker run --rm --user "$(id -u):$(id -g)" -v "$ROOT":/app -w /app php:8.3-cli \
	php -d memory_limit=1G "vendor/bin/$tool" "$@"
