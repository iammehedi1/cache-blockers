=== Cache Blockers ===
Contributors: iammehedi1
Tags: cache, performance, page cache, cdn, diagnostics
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Explains why a page is not cached and which plugin, theme or mu-plugin caused it, with exact or inferred attribution.

== Description ==

Page caches and CDNs skip a response when it sets a cookie, sends Cache-Control: no-store or private, starts a PHP session, defines DONOTCACHEPAGE, or sends a fragmenting Vary header. Finding out which of forty active plugins did it usually means disabling them one by one. Cache Blockers answers it in one request.

An administrator runs a check from Tools > Cache Blockers, from the "Cache check" toolbar node on any front-end page, from Site Health, or with `wp cache-blockers check <url>`. The plugin fetches the page as an anonymous visitor with a one-time signed token. Only that request is traced:

* **Exact attribution.** nocache_headers(), wp_get_nocache_headers() and the LiteSpeed Cache no-cache action are captured with a backtrace that names the calling plugin, file and line.
* **Inferred attribution.** header(), setcookie(), session_start() and define() have no hook, so the tracer compares headers_list(), the session status and DONOTCACHEPAGE before and after every hook callback, every plugin file include, the theme's functions.php, the template file, every shortcode and every dynamic block. A change seen inside one callback is reported with that callback; a wider window lists every candidate.
* **Remedies per layer.** A knowledge base covers WooCommerce cart cookies, PHPSESSID, login and comment cookies, Polylang, WPML, TranslatePress, Easy Digital Downloads, Mailchimp for WooCommerce, LiteSpeed's vary cookie, DONOTCACHEPAGE, Vary, Expires and surrogate headers, with notes for Cloudflare, nginx fastcgi_cache, LiteSpeed and Varnish.

= Production safety =

* Visitors pay nothing: without the diagnostic header the plugin loads one file, registers two hooks (`admin_bar_init` and `rest_api_init`) that do not fire for anonymous page requests, reads no option and sends no header.
* A diagnostic request needs an HMAC-signed token that expires in two minutes and is accepted once.
* Checks require the manage_options capability (filter: `cache_blockers_capability`) and only fetch URLs on the site's own host.
* Cookie values are redacted from every report. Paths are shown relative to the WordPress root.
* Traces are stored as transients for at most ten minutes. Uninstall removes all options and transients.

== Installation ==

1. Upload the `cache-blockers` folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload.
2. Activate the plugin.
3. Open Tools > Cache Blockers and check a page, or click "Cache check" in the toolbar on any front-end page.

The check makes a loopback HTTP request to your own site. If loopback requests fail (Site Health reports this), the check reports the error instead.

== Frequently Asked Questions ==

= Why does a finding say "Inferred"? =

PHP gives no hook for header() or setcookie(), so no plugin can see who called them. Cache Blockers reports the narrowest window in which the header appeared: one callback, one plugin file include, one shortcode or block render. It says which window it used and lists every candidate when more than one is possible.

= The report says "Served from a cache". =

The response came from a cache layer (Cloudflare, nginx, Varnish, LiteSpeed) before WordPress ran, so the page is cacheable. Tick "Bypass cache layers" to trace what WordPress sends on a miss.

= Does it change anything on my site? =

No. It does not change persistent settings other than its own two (a secret and the debug-header setting), and does not modify the page output. Each check briefly adds a single-use pending marker and a trace transient (10 minutes at most) and removes them; uninstall deletes any leftovers. Tracing adds work only to the single request it signs.

== Changelog ==

= Unreleased =
* Audit fixes: redirect chains past three hops and redirect loops return an error instead of a 3xx report labeled cacheable; the first plugin after Cache Blockers in load order is attributed correctly (including symlinked plugin directories); reports never expose absolute server paths; cookie redaction covers `wp_headers`, malformed and already-redacted headers; repeated `Surrogate-Control`, `X-LiteSpeed-Cache-Control` and `Expires` headers are all inspected; `Cache-Control` parsing honours quoted values and invalid numeric directives; the debug-header settings checkbox can be unchecked; malformed `url` query input is ignored instead of crashing; forbidden Tools requests use HTTP 403.

= 1.0.1 =
* Security: Single-use tokens are now consumed atomically: two concurrent requests with the same token can no longer both be traced. Found by an independent security review (CommandCode).

= 1.0.0 =
* First release: tracer with exact and inferred attribution, knowledge base with cache-layer remedies, Tools page, toolbar dialog, Site Health test, WP-CLI `check` and `explain` commands, optional signed debug header.
