#!/usr/bin/env bash
# Production-safety checks against the running fixture site. Writes $OUT/security.txt; exits 1 on any failure.
set -uo pipefail

wp() { command wp --path="$WP_PATH" "$@"; }
probe="$WP_PATH/wp-content/uploads/cb-probe.json"
log="$OUT/security.txt"
: > "$log"
failures=0

check() { # name, then a command that must succeed
  local name="$1"
  shift
  if "$@" >> "$OUT/security-detail.txt" 2>&1; then
    echo "PASS $name" | tee -a "$log"
  else
    echo "FAIL $name" | tee -a "$log"
    failures=$((failures + 1))
  fi
}

jq_probe() { php -r '$p = json_decode(file_get_contents($argv[1]), true); exit(eval("return " . $argv[2] . ";") ? 0 : 1);' "$probe" "$1"; }

issue_token() { wp eval 'echo wp_json_encode( CacheBlockers\Token::issue() );'; }

# 1. A visitor request loads one plugin file, no class, no `all` hook, and runs none of the plugin's callbacks.
rm -f "$probe"
curl -fsS -D "$OUT/visitor-headers.txt" -o "$OUT/visitor-body.html" -H 'X-CB-Probe: 1' "$BASE_URL/clean/"
cp "$probe" "$OUT/probe-visitor.json"
check "visitor: only cache-blockers.php is included" jq_probe '$p["files"] === ["cache-blockers.php"]'
check "visitor: no plugin class is loaded" jq_probe '$p["classes"] === []'
check "visitor: no all-hook" jq_probe '$p["all"] === false'
check "visitor: no plugin callback ran" jq_probe 'array_sum($p["hooks"]) === 0 && count($p["hooks"]) <= 3'
check "visitor: no diagnostic header" bash -c "! grep -qi '^x-cache-blockers' '$OUT/visitor-headers.txt'"

# 2. A forged token loads the token class only and starts no trace.
rm -f "$probe"
forged="v1.$(( $(date +%s) + 60 )).0123456789abcdef0123456789abcdef.$(printf '0%.0s' $(seq 1 64))"
curl -fsS -o /dev/null -H 'X-CB-Probe: 1' -H "X-Cache-Blockers-Token: $forged" "$BASE_URL/clean/"
cp "$probe" "$OUT/probe-forged.json"
check "forged token: tracer not loaded" jq_probe '$p["classes"] === ["CacheBlockers\\Token"]'
check "forged token: no all-hook" jq_probe '$p["all"] === false'

# 3. A valid token works once; a replay starts no trace.
token_json="$(issue_token)"
token="$(php -r 'echo json_decode($argv[1], true)["token"];' "$token_json")"
rid="$(php -r 'echo json_decode($argv[1], true)["rid"];' "$token_json")"
curl -fsS -o "$OUT/traced-body.html" -H "X-Cache-Blockers-Token: $token" "$BASE_URL/clean/"
sleep 0.5
check "valid token: trace stored" bash -c "wp() { command wp --path='$WP_PATH' \"\$@\"; }; wp transient get cache_blockers_trace_$rid --format=json | grep -q '\"rid\"'"
rm -f "$probe"
curl -fsS -o /dev/null -H 'X-CB-Probe: 1' -H "X-Cache-Blockers-Token: $token" "$BASE_URL/clean/"
cp "$probe" "$OUT/probe-replay.json"
check "replayed token: tracer not loaded" jq_probe '!in_array("CacheBlockers\\Tracer", $p["classes"], true)'

# 4. Tracing does not change the page a visitor gets.
check "traced body is byte-identical to the visitor body" cmp "$OUT/visitor-body.html" "$OUT/traced-body.html"

# 5. Optional debug header: only on traced requests.
wp option update cache_blockers_debug_header 1 > /dev/null
token="$(php -r 'echo json_decode($argv[1], true)["token"];' "$(issue_token)")"
curl -fsS -o /dev/null -D "$OUT/debug-headers.txt" -H "X-Cache-Blockers-Token: $token" "$BASE_URL/contact/"
curl -fsS -o /dev/null -D "$OUT/debug-visitor-headers.txt" "$BASE_URL/contact/"
check "debug header on traced request" grep -Eqi '^x-cache-blockers: v1; rid=[a-f0-9]{32}; blockers=[^;]*session[^;]*; sig=[a-f0-9]{16}' "$OUT/debug-headers.txt"
check "no debug header for visitors" bash -c "! grep -qi '^x-cache-blockers' '$OUT/debug-visitor-headers.txt'"
wp option delete cache_blockers_debug_header > /dev/null

# 6. REST endpoint: capability and host checks.
admin_app="$(wp user application-password create cb-admin e2e --porcelain)"
sub_app="$(wp user application-password create cb-subscriber e2e --porcelain)"
rest="$BASE_URL/wp-json/cache-blockers/v1/check"
code() { curl -s -o "$OUT/rest-$1.json" -w '%{http_code}' -X POST -H 'Content-Type: application/json' "${@:2}"; }
check "REST: anonymous gets 401" test "$(code anon --data '{"url":"/clean/"}' "$rest")" = 401
check "REST: subscriber gets 403" test "$(code subscriber -u "cb-subscriber:$sub_app" --data '{"url":"/clean/"}' "$rest")" = 403
check "REST: admin gets a report" test "$(code admin -u "cb-admin:$admin_app" --data '{"url":"/contact/"}' "$rest")" = 200
check "REST: admin report is blocked" grep -q '"verdict":"blocked"' "$OUT/rest-admin.json"
check "REST: other hosts are refused" test "$(code other -u "cb-admin:$admin_app" --data '{"url":"https://example.com/"}' "$rest")" = 400
check "REST: cookie values are redacted" bash -c "! grep -q 'v-1234\|campaign-7' '$OUT/rest-admin.json'"

# 7. Site Health test runs a real loopback check of the home page.
wp eval 'echo wp_json_encode( CacheBlockers\Site_Health::run() );' > "$OUT/site-health.json"
check "Site Health: home page is good" grep -q '"status":"good"' "$OUT/site-health.json"

# 8. Diagnostic overhead on /clean/ (recorded, not asserted).
php -r '
$base = $argv[1]; $wp = $argv[2]; $out = [];
foreach (["visitor", "traced"] as $mode) {
  $t = [];
  for ($i = 0; $i < 15; $i++) {
    $h = ["X-Probe-Run: $i"];
    if ("traced" === $mode) {
      $tok = json_decode(shell_exec("wp --path=" . escapeshellarg($wp) . " eval " . escapeshellarg("echo wp_json_encode( CacheBlockers\\Token::issue() );")), true)["token"];
      $h[] = "X-Cache-Blockers-Token: $tok";
    }
    $c = curl_init("$base/clean/");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h]);
    curl_exec($c);
    $t[] = curl_getinfo($c, CURLINFO_TOTAL_TIME) * 1000;
  }
  sort($t);
  $out[$mode] = ["median_ms" => round($t[7], 1), "samples_ms" => array_map(fn($x) => round($x, 1), $t)];
}
echo json_encode($out, JSON_PRETTY_PRINT), "\n";
' "$BASE_URL" "$WP_PATH" > "$OUT/overhead.json"
cat "$OUT/overhead.json"

echo "$failures failure(s)" | tee -a "$log"
exit $(( failures > 0 ))
