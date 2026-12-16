#!/usr/bin/env bash
# Builds build/cache-blockers.zip from the committed tree (git archive honours .gitattributes export-ignore).
# When WP-CLI is available it also generates languages/cache-blockers.pot inside the zip.
set -euo pipefail
cd "$(dirname "$0")/.."
rm -rf build
mkdir -p build/stage
git archive --format=tar --prefix=cache-blockers/ HEAD | tar -x -C build/stage
mkdir -p build/stage/cache-blockers/languages
if command -v wp > /dev/null; then
  wp i18n make-pot build/stage/cache-blockers build/stage/cache-blockers/languages/cache-blockers.pot \
    --slug=cache-blockers --domain=cache-blockers --skip-audit
fi
(cd build/stage && zip -qr ../cache-blockers.zip cache-blockers)
unzip -l build/cache-blockers.zip
