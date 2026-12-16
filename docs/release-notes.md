# Release notes

## Unreleased

Audit and hardening pass.

- Fixed redirect handling: chains past three hops, self-redirects and redirects to another host return errors (HTTP 400 for REST) instead of reporting the last 3xx as cacheable.
- Fixed plugin-load attribution for the first plugin after Cache Blockers and for symlinked plugin paths.
- Stops absolute server paths leaking into report backtrace frames; maps custom content directories and normalises Windows paths.
- Hardened cookie redaction: PHP headers and stored `wp_headers` changes are redacted, redaction is idempotent, malformed `Set-Cookie` values are handled, and the debug header only names a cookie segment before the first `;` that has an `=`.
- Improved parsers: quoted commas in `Cache-Control`, numeric directive validation, repeated surrogate/Expires headers, semicolon-separated surrogate values with whitespace-normalised PHP/response comparison, and `Surrogate-Control: max-age=0` boundaries.
- Fixed the Admin settings checkbox (hidden `0`), malformed `url` prefill input, and the HTTP status used when `wp_die()` rejects an unauthorised Tools page request.
- Corrected README/readme.txt claims (two visitor hooks that do not fire for anonymous page requests, transient/pending storage) and the CLI example URL.

**Checks (local):** PHPUnit, PHPCS, PHPStan level 8 and `node --check` on the panel and demo scripts all pass. Run the commands from the README Tests table; CI runs the WordPress attribution scenarios and production-safety scripts.

## 1.0.1 (2026-12-16)

**Security fix (medium).** `Token::consume()` checked the pending marker and deleted it in two steps, so two concurrent requests carrying the same token could both be traced. The marker is now a non-autoloaded option removed with a single `DELETE`; only the request whose delete affected the row is accepted. Expired markers are purged when a new token is issued, and the signed expiry still bounds validity. Thanks to the independent security review by CommandCode that found and confirmed this.

**Checks:** PHPUnit 76 tests / 420 assertions (new: a second `consume()` of the same token returns null), PHPStan level 8 no errors, PHPCS clean, then the full CI matrix. The first CI run of this fix (49850174740) timed out once on the PHP 7.4 admin REST loopback (cURL 28, 0 bytes); all token and scenario checks passed in that cell.

## 1.0.0 (2026-12-16)

First public release.

**Tested commit:** see the `v1.0.0` tag. The zip attached to the release is the `cache-blockers-zip` artifact built by CI from that commit.

**What it does**

- Fetches one page as an anonymous visitor with a one-time signed token (HMAC, 120 s, single use) and traces only that request.
- Lists every cache blocker: cookies, Cache-Control/Expires/Pragma, Vary, surrogate headers, PHP sessions, `DONOTCACHEPAGE`, the LiteSpeed no-cache API, non-cacheable status codes.
- Names the plugin, mu-plugin, theme or core file behind each one, labelled **exact** (backtrace named the caller) or **inferred** (header appeared inside one callback, plugin load, shortcode or block render).
- Surfaces: Tools page, toolbar check, Site Health test, REST (`manage_options` by default), WP-CLI `check` and `explain`.
- No front-end work for visitors; no data exposed to visitors; cookie values redacted.

**Checks run locally**

- PHPCS (WordPress Coding Standards 3, PHPCompatibilityWP 7.4+): clean.
- PHPStan level 8 with WordPress stubs: no errors.
- PHPUnit: 73 tests, 415 assertions, OK.
- `node --check` on panel and demo scripts.

**Checks run in CI (GitHub Actions, real WordPress + MariaDB)**

- Matrix: PHP 7.4 / WP 6.2, PHP 8.3 / latest, PHP 8.5 / latest.
- 16 fixture scenarios with expected component and confidence, all passing in every cell.
- Production safety: visitor footprint, forged and replayed tokens, byte-identical body, opt-in debug header, REST 401/403/200/400, cookie redaction, Site Health result.
- Uninstall removes every option and transient.
- Plugin Check run; the `Tested up to` warning it raised is fixed in this release.

**Not verified yet**

- wp-admin Tools page and toolbar dialog were not browser-tested (CI checks them over REST and HTML only).
- nginx + PHP-FPM and real LiteSpeed servers are not in the matrix (PHP built-in server only).
