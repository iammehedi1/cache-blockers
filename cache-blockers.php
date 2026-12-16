<?php
/**
 * Plugin Name:       Cache Blockers
 * Plugin URI:        https://github.com/iammehedi1/cache-blockers
 * Description:       Explains why a page is not cached (cookies, Cache-Control, sessions, DONOTCACHEPAGE, Vary) and which plugin, theme or mu-plugin caused it. Does nothing for visitors unless an administrator runs a signed check.
 * Version:           1.0.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Mehedi Hassan
 * Author URI:        https://mehediwp.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cache-blockers
 * Domain Path:       /languages
 *
 * @package CacheBlockers
 */

defined( 'ABSPATH' ) || exit;

define( 'CACHE_BLOCKERS_VERSION', '1.0.2' );
define( 'CACHE_BLOCKERS_FILE', __FILE__ );
define( 'CACHE_BLOCKERS_DIR', __DIR__ );

// CacheBlockers\Foo_Bar lives in includes/class-foo-bar.php. Classes load only when a code path needs them.
spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 === strpos( $class_name, 'CacheBlockers\\' ) ) {
			$file = __DIR__ . '/includes/class-' . strtolower( str_replace( '_', '-', substr( $class_name, 14 ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
	}
);

/*
 * Visitor requests stop here: no hook runs, no option is read, no header is sent.
 * Only a request that carries the diagnostic header (sent by the checker) pays for tracing,
 * and the tracer verifies the HMAC and a one-time request id before it does anything.
 */
if ( isset( $_SERVER['HTTP_X_CACHE_BLOCKERS_TOKEN'] ) ) {
	$cache_blockers_rid = \CacheBlockers\Token::consume( (string) wp_unslash( $_SERVER['HTTP_X_CACHE_BLOCKERS_TOKEN'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified as an HMAC token, never stored or echoed.
	if ( null !== $cache_blockers_rid ) {
		\CacheBlockers\Tracer::start( $cache_blockers_rid );
	}
	unset( $cache_blockers_rid );
}

// Fires only when the toolbar is shown, which means a logged-in user; never for anonymous visitors.
add_action( 'admin_bar_init', array( '\CacheBlockers\Admin_Bar', 'init' ) );
add_action( 'rest_api_init', array( '\CacheBlockers\Rest', 'register_routes' ) );

if ( is_admin() ) {
	add_action( 'admin_menu', array( '\CacheBlockers\Admin', 'register_menu' ) );
	add_action( 'admin_init', array( '\CacheBlockers\Admin', 'register_settings' ) );
	add_filter( 'site_status_tests', array( '\CacheBlockers\Site_Health', 'register' ) );
	add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( '\CacheBlockers\Admin', 'action_links' ) );
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'cache-blockers', '\CacheBlockers\CLI' );
}
