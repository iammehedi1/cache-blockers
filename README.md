# Cache Blockers

WordPress plugin for hosts and developers: explains why a page is not cached and names the plugin, theme or mu-plugin that caused it, labelling each finding **exact** or **inferred**.

[![CI](https://github.com/iammehedi1/cache-blockers/actions/workflows/ci.yml/badge.svg)](https://github.com/iammehedi1/cache-blockers/actions/workflows/ci.yml) [![Release](https://img.shields.io/github/v/release/iammehedi1/cache-blockers)](https://github.com/iammehedi1/cache-blockers/releases/latest) [![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

Demo with reports captured by CI on real WordPress: https://iammehedi1.github.io/cache-blockers/

## Why it exists

A page cache or CDN silently skips a response that sets a cookie, sends `Cache-Control: no-store`/`private`, starts a PHP session, defines `DONOTCACHEPAGE` or sends `Vary: Cookie`. The usual way to find the culprit on a site with 40 plugins is to disable them one by one on production. `header()`, `setcookie()` and `session_start()` have no WordPress hook, so no plugin can simply "see" who called them.

## Quick start

```sh
# Download cache-blockers.zip from the latest release, then:
wp plugin install cache-blockers.zip --activate
wp cache-blockers check /contact/            # exit 0 = cacheable, 2 = blockers, 1 = error
wp cache-blockers check /shop/ --format=json
wp cache-blockers explain PHPSESSID
```

Or open **Tools > Cache Blockers**, or click **Cache check** in the toolbar on any front-end page. Site Health gets a "Home page cacheability" test.

## Example output

From CI run [49846562612](https://github.com/iammehedi1/cache-blockers/actions/runs/49846562612) (WordPress 7.2, PHP 8.3), scenario `session-shortcode`: a form shortcode calls `session_start()` while the block theme renders.

```
BLOCKED  http://127.0.0.1:11280/contact/  HTTP 200  47 ms  3 blocker(s), 0 warning(s)
severity  finding                              source                             confidence            where
blocker   PHP session cookie PHPSESSID         CB Fixture: Session Form (plugin)  inferred (shortcode)  {closure}
blocker   Cache-Control: no-store, no-cache    CB Fixture: Session Form (plugin)  inferred (shortcode)  {closure}
blocker   PHP session started (session_start)  CB Fixture: Session Form (plugin)  inferred (shortcode)  {closure}
```

All 16 scenario reports are rendered on the [demo page](https://iammehedi1.github.io/cache-blockers/); raw JSON and CLI text are in each run's `e2e-*` artifacts.

## How it works

```mermaid
flowchart LR
  A[Admin: Tools page, toolbar,<br>Site Health or WP-CLI] -->|issue one-time HMAC token| C[Checker]
  C -->|GET url, no cookies,<br>X-Cache-Blockers-Token| W[WordPress request]
  W --> T{Token valid<br>and unused?}
  T -- no --> V[Normal visitor request:<br>nothing loaded]
  T -- yes --> R[Tracer]
  R -->|nocache_headers filter,<br>LiteSpeed action| E[Backtrace: exact]
  R -->|all hook + sentinel after<br>every callback| I[headers_list diff: inferred window]
  R -->|shutdown| S[(Transient, 10 min)]
  C -->|read trace + response headers| AN[Analyzer + knowledge base]
  AN --> REP[Report: findings, attribution, remedies]
```

Non-obvious decisions:

- **Sentinels between callbacks.** On a traced request the tracer inserts a callback after every original callback of each hook as it fires. A header that appears between two sentinels was sent by exactly one callback. Plugin file includes (`plugin_loaded`), theme `functions.php`, the template file, shortcodes (`do_shortcode_tag`) and dynamic blocks (`render_block`) get their own windows.
- **Exact only when proven.** `nocache_headers()`, `wp_get_nocache_headers()` and LiteSpeed's `litespeed_control_set_nocache` are caught with a backtrace; the first frame outside core names the caller and line. Everything else is labelled inferred, with the window and every candidate.
- **PHP vs response.** The report compares `headers_list()` in PHP with the HTTP response, so a cookie or header added by nginx, a load balancer or a CDN is attributed to "after PHP", not to a plugin.
- **Visitors pay nothing.** Without the header the plugin includes one file, registers two hooks (`admin_bar_init`, `rest_api_init`) that never fire for anonymous page requests, reads no option and sends no header. CI asserts this with a probe.

## What it detects

| Blocker | Why caches skip it | How it is attributed |
|---|---|---|
| `Set-Cookie` (any) | Cloudflare default behavior, nginx fastcgi_cache, Varnish built-in VCL refuse it | First window in which the cookie line appeared |
| `Cache-Control` private / no-store / no-cache / max-age=0 / s-maxage=0 | Shared caches must not store or must revalidate | Backtrace when it came from `nocache_headers()`, else `wp_headers` filter callback, else window |
| PHP session (`session_start`) | Sends a cookie and no-store; serialises the visitor's requests | Window in which `session_status()` became active |
| `DONOTCACHEPAGE` | WP Super Cache, W3 Total Cache, WP Rocket skip the page | Window in which the constant became defined |
| `Vary: Cookie`, `User-Agent`, `*` | Fragments or disables caches that honour Vary | As headers |
| `Expires` in the past without a lifetime | Stale on arrival | As headers |
| `X-Accel-Expires: 0`, `Surrogate-Control: no-store`, `X-LiteSpeed-Cache-Control: no-cache` | Layer-specific no-store | As headers |
| LiteSpeed no-cache API | LiteSpeed Cache will not store the page | Backtrace (exact) |
| Non-2xx/3xx status, served-from-cache, no trace, logged-in trace | Context for the verdict | Status change window; cache status headers |

The knowledge base (`data/knowledge-base.json`) covers WooCommerce, PHP sessions, login/comment/password cookies, Polylang, WPML, TranslatePress, Easy Digital Downloads, Mailchimp for WooCommerce and LiteSpeed, with a remedy and Cloudflare / nginx / LiteSpeed / Varnish notes per entry.

## Tests

| Check | Where | Command |
|---|---|---|
| PHPCS (WordPress, PHPCompatibilityWP 7.4+) | local + CI | `vendor/bin/phpcs` |
| PHPStan level 8 with WordPress stubs | local + CI | `vendor/bin/phpstan analyse` |
| PHPUnit: token, path resolution, components, analyzer, knowledge base, checker, admin, tracer | local + CI (PHP 7.4, 8.3, 8.5) | `vendor/bin/phpunit` |
| 16 attribution scenarios with fixture plugins, mu-plugin and block theme on real WordPress | CI only | `tests/e2e/run.sh` |
| Production-safety: visitor footprint, forged and replayed tokens, byte-identical output, REST 401/403/400, debug header, Site Health | CI only | `tests/e2e/security.sh` |
| Uninstall leaves no option or transient | CI only | see `.github/workflows/ci.yml` |

CI matrix: WordPress 6.2 on PHP 7.4, latest WordPress on PHP 8.3 and 8.5, MariaDB 11, PHP's built-in server. No local Docker was used. The scenario assertions check severity, confidence, window and component, and fail on any unexpected blocker or warning, so false blame fails the build.

## Compared with other tools

- **Query Monitor** shows the response headers and hooks of a request you are viewing as a logged-in user. It does not trace an anonymous request or attribute raw `header()`/`setcookie()` calls. Use it for everything else it does.
- **Cache plugin debug logs** (LiteSpeed Cache, WP Rocket) state that a page was not cached and often why, but not which other plugin caused it.
- **`curl -I`** shows the symptom, not the source.
- **Disabling plugins one at a time** finds the culprit with certainty but changes production; Cache Blockers changes nothing.

## Limits and safety

- Inferred findings can be wrong when one plugin's callback calls another plugin's function directly; the report then names the callback owner.
- Code that runs before this plugin loads (mu-plugins, plugins earlier in load order, drop-ins, `wp-config.php`) is reported as "before tracing" with every candidate.
- Classic themes send headers once output starts, so shortcode or block side effects there fail with PHP warnings rather than reach the response.
- Loopback requests must work (Site Health reports this). Only URLs on the site's own host are checked.
- Knowledge base text is English. Multisite is untested.
- Data: reports stay in WordPress; nothing is sent anywhere else. Cookie values are redacted.

## Related tools

- [wp-hosting-doctor](https://github.com/iammehedi1/wp-hosting-doctor): Read-only WP-CLI checks for autoload, object cache, cron and PHP limits; use it when a cache blocker or cache drop-in problem points at hosting configuration.
- [woo-cache-check](https://github.com/iammehedi1/woo-cache-check): GitHub Action and CLI that tests WooCommerce cache leaks; use it when an uncached page is part of a broader cart or session leak on a store.
- [nginx-wp-lint](https://github.com/iammehedi1/nginx-wp-lint): WordPress-aware nginx config linter; use it when the report attributes a blocker to nginx or when fastcgi cache bypass rules need checking.
- [request-path-inspector](https://github.com/iammehedi1/request-path-inspector): DevTools panel that reads response headers and cache layers; use it to confirm browser-observed headers and layer verdicts for a page the plugin flagged.

## Next

- Optional mu-plugin loader so tracing starts before other mu-plugins.
- Playwright capture of the wp-admin screen and toolbar dialog in CI.
- nginx + PHP-FPM cell next to the built-in server.

## License

GPL-2.0-or-later. Archivo font: SIL OFL 1.1 (`assets/fonts/OFL.txt`).
