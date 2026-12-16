#!/usr/bin/env bash
# Runs `wp cache-blockers check` for every scenario, stores JSON reports and exit codes, then asserts them.
set -euo pipefail

repo="$(cd "$(dirname "$0")/../.." && pwd)"
reports="$OUT/reports"
mkdir -p "$reports"

php -r '$s = json_decode(file_get_contents($argv[1]), true); foreach ($s["scenarios"] as $x) echo $x["id"], " ", $x["path"], "\n";' \
  "$repo/tests/e2e/scenarios.json" > "$OUT/scenario-list.txt"

while read -r id path; do
  set +e
  wp --path="$WP_PATH" cache-blockers check "$path" --format=json > "$reports/$id.json" 2> "$reports/$id.stderr"
  echo $? > "$reports/$id.exit"
  set -e
  echo "$id $(cat "$reports/$id.exit")"
done < "$OUT/scenario-list.txt"

# Human-readable output for the README and release notes.
wp --path="$WP_PATH" cache-blockers check /contact/ > "$OUT/cli-contact.txt" || true
wp --path="$WP_PATH" cache-blockers check /clean/ > "$OUT/cli-clean.txt" || true
wp --path="$WP_PATH" cache-blockers explain PHPSESSID > "$OUT/cli-explain.txt" || true

php "$repo/tests/e2e/assert.php" "$repo/tests/e2e/scenarios.json" "$reports" | tee "$OUT/assertions.txt"
