#!/usr/bin/env bash
#
# Build a distributable plugin ZIP containing runtime files only.
#
# The plugin runs from source with no build step, so this simply stages the
# runtime files (excluding all development tooling: vendor, tests, Composer,
# PHPCS, PHPUnit, Node, this bin/ directory, linters and VCS metadata) into a
# folder named after the plugin slug and zips it. The slug — and therefore the
# installed plugin directory — stays "headless-translations"; only the public
# display name differs.
#
# Usage: bin/build-zip.sh
# Output: release/headless-translations.zip  (upload this in WP Admin →
#         Plugins → Add New → Upload Plugin)

set -euo pipefail

SLUG="headless-translations"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

VERSION="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\(.*\)/\1/p' "$SLUG.php" | head -n1 | tr -d '[:space:]')"
echo "Building ${SLUG} ${VERSION:-unknown}"

STAGE="dist/${SLUG}"
rm -rf dist
mkdir -p "$STAGE" release

# Runtime files only.
cp -a \
	"${SLUG}.php" \
	uninstall.php \
	readme.txt \
	README.md \
	LICENSE \
	includes \
	assets \
	docs \
	"$STAGE/"

rm -f "release/${SLUG}.zip"
( cd dist && zip -rq "../release/${SLUG}.zip" "$SLUG" -x '*.DS_Store' )

echo "Wrote release/${SLUG}.zip"
