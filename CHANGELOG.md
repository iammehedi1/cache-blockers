# Changelog

## 1.0.2 - 2026-12-17

- Correctness: redirect chains past `MAX_HOPS`, self-redirects and redirects to another host return errors (status 400 for REST) instead of reporting a 3xx response as cacheable.
- Correctness: the first plugin loaded after Cache Blockers is now attributed to its load window, and symlinked plugin directories are matched through `realpath`; duplicate identical header lines are diffed individually; repeated `Surrogate-Control`, `X-LiteSpeed-Cache-Control` and `Expires` headers are all inspected, including semicolon-separated surrogate values, with whitespace-normalised PHP/response comparison; `Surrogate-Control: max-age=05` is no longer treated as `max-age=0`.
- Correctness: `Cache-Control` parsing keeps quoted values together and ignores non-numeric `max-age`/`s-maxage` values; PHP-only `Expires` findings are warnings, matching PHP-only `Cache-Control` findings; cookie attribution matches headers without a space after the colon.
- Security/privacy: reports never expose absolute server paths (`Components::relative` now normalises separators, maps custom content directories and falls back to a basename); PHP header redaction is idempotent and applied in both the analyzer and tracer; `Set-Cookie` values from `wp_headers` are redacted in the stored trace; malformed `Set-Cookie` values (including whitespace in names, empty names and values without `=` before `;`) are redacted instead of passed through; the debug header only names a cookie segment before the first `;` that has an `=`, so it no longer leaks malformed values.
- Admin: the debug-header checkbox now posts a hidden `0` so it can be turned off; a non-string `url` query parameter is ignored instead of crashing; the Tools-page capability failure uses an HTTP 403 response with `wp_die()`.
- Docs: corrected the visitor hook count (two hooks that do not fire for anonymous page requests) and clarified the transient/pending markers in readme.txt; fixed the CLI example URL to a same-site path.

## 1.0.1 - 2026-12-16

- Security: Single-use tokens are now consumed atomically: two concurrent requests with the same token can no longer both be traced. Found by an independent security review (CommandCode).

## 1.0.0 - 2026-12-16

- Tracer with exact (backtrace) and inferred (callback, plugin load, theme setup, template, shortcode, block, wp_headers) attribution.
- Analyzer comparing PHP headers with the HTTP response; knowledge base with Cloudflare, nginx, LiteSpeed and Varnish notes.
- Tools page, toolbar dialog, Site Health test, `wp cache-blockers check` and `explain`, optional signed debug header.
- CI: PHPCS, PHPStan level 8, PHPUnit, 16 fixture scenarios and production-safety checks on WordPress 6.2 / latest, PHP 7.4 / 8.3 / 8.5.
