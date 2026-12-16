#!/usr/bin/env bash
# Installs a disposable WordPress with the plugin zip, the fixture plugins/theme and the scenario pages,
# then starts PHP's built-in server. CI only (needs a MariaDB service and WP-CLI).
#
# Env: WP_PATH, WP_VERSION (latest or x.y), BASE_URL, ZIP, ADMIN_PASS, DB_* (see ci.yml)
set -euo pipefail

repo="$(cd "$(dirname "$0")/../.." && pwd)"
port="${BASE_URL##*:}"
wp() { command wp --path="$WP_PATH" "$@"; }

mkdir -p "$WP_PATH" "$OUT"
wp core download --version="$WP_VERSION" --skip-content --quiet
wp config create --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --skip-check --quiet
wp config set WP_ENVIRONMENT_TYPE local --quiet
wp config set DISABLE_WP_CRON true --raw --quiet
wp config set WP_DEBUG true --raw --quiet
wp config set WP_DEBUG_LOG "$OUT/debug.log" --quiet
wp config set WP_DEBUG_DISPLAY false --raw --quiet
wp core install --url="$BASE_URL" --title="Cache Blockers fixture site" --admin_user=cb-admin \
  --admin_password="$ADMIN_PASS" --admin_email=admin@example.test --skip-email --quiet
wp rewrite structure '/%postname%/' --quiet
wp user create cb-subscriber subscriber@example.test --role=subscriber --user_pass="$ADMIN_PASS-sub" --quiet

mkdir -p "$WP_PATH/wp-content/plugins" "$WP_PATH/wp-content/themes" "$WP_PATH/wp-content/mu-plugins"
wp plugin install "$ZIP" --activate
cp -R "$repo"/tests/fixtures/plugins/* "$WP_PATH/wp-content/plugins/"
cp "$repo"/tests/fixtures/mu-plugins/*.php "$repo"/tests/e2e/cb-probe.php "$WP_PATH/wp-content/mu-plugins/"
cp -R "$repo"/tests/fixtures/themes/* "$WP_PATH/wp-content/themes/"
# shellcheck disable=SC2046
wp plugin activate $(cd "$repo/tests/fixtures/plugins" && ls -d cb-fixture-*)
wp theme activate cb-fixture-theme
wp eval-file "$repo/tests/e2e/create-pages.php"
wp plugin list --fields=name,status,version
wp core version --extra | tee "$OUT/wordpress-version.txt"
php -v | head -1 | tee "$OUT/php-version.txt"

# Several workers so the REST check and Site Health can make loopback requests to the same server.
PHP_CLI_SERVER_WORKERS=4 nohup php -S "127.0.0.1:$port" -t "$WP_PATH" "$repo/tests/e2e/router.php" > "$OUT/server.log" 2>&1 &
for _ in $(seq 1 50); do
  if curl -fsS -o /dev/null "$BASE_URL/clean/"; then
    echo "server up on $BASE_URL"
    exit 0
  fi
  sleep 0.2
done
echo "server did not start" >&2
cat "$OUT/server.log" >&2
exit 1
