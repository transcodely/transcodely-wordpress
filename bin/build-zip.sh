#!/usr/bin/env bash
# Build build/transcodely-video-<version>.zip with runtime files only (no vendor/, tests/, tooling).
# The version is read from the plugin header in transcodely.php.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

VERSION="$(sed -n 's/^ \* Version: *//p' transcodely.php | tr -d '[:space:]')"
if [ -z "$VERSION" ]; then
	echo "could not read Version from transcodely.php" >&2
	exit 1
fi
STABLE="$(sed -n 's/^Stable tag: *//p' readme.txt | tr -d '[:space:]')"
if [ "$STABLE" != "$VERSION" ]; then
	echo "readme.txt Stable tag ($STABLE) does not match plugin Version ($VERSION)" >&2
	exit 1
fi

SLUG="transcodely-video"   # the wordpress.org slug; also the folder inside the zip
STAGE="$ROOT/build/stage/$SLUG"
OUT="$ROOT/build/$SLUG-$VERSION.zip"
rm -rf "$ROOT/build/stage" "$ROOT"/build/transcodely-*.zip
mkdir -p "$STAGE"

# Runtime files only. Anything not listed here stays out of the zip.
for path in transcodely.php uninstall.php readme.txt LICENSE includes blocks assets; do
	if [ -e "$path" ]; then
		cp -R "$path" "$STAGE/"
	fi
done
find "$STAGE" \( -name '.DS_Store' -o -name '*.map' -o -name '.gitkeep' \) -delete

(cd "$ROOT/build/stage" && zip -qr -X "$OUT" "$SLUG")
rm -rf "$ROOT/build/stage"

echo "built $OUT"
unzip -l "$OUT" | tail -n +4 | sed '$d' | sed '$d' | awk '{print $4}'
