# Changelog

## 1.0.1 - 2026-12-16

- Security: Single-use tokens are now consumed atomically: two concurrent requests with the same token can no longer both be traced. Found by an independent security review (CommandCode).

## 1.0.0 - 2026-12-16

- Tracer with exact (backtrace) and inferred (callback, plugin load, theme setup, template, shortcode, block, wp_headers) attribution.
- Analyzer comparing PHP headers with the HTTP response; knowledge base with Cloudflare, nginx, LiteSpeed and Varnish notes.
- Tools page, toolbar dialog, Site Health test, `wp cache-blockers check` and `explain`, optional signed debug header.
- CI: PHPCS, PHPStan level 8, PHPUnit, 16 fixture scenarios and production-safety checks on WordPress 6.2 / latest, PHP 7.4 / 8.3 / 8.5.
