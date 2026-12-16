<?php
/**
 * Plugin Name: CB Fixture: nocache_headers caller
 * Description: Test fixture. Calls nocache_headers() on template_redirect for /nocache/.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

/**
 * Ask WordPress for no-cache headers.
 */
function cb_fixture_nocache_send() {
	if ( is_page( 'nocache' ) ) {
		nocache_headers();
	}
}
add_action( 'template_redirect', 'cb_fixture_nocache_send' );
