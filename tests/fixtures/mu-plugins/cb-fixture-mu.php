<?php
/**
 * Plugin Name: CB Fixture: Host mu-plugin
 * Description: Test fixture. Calls nocache_headers() for /mu-nocache/ and sends X-Accel-Expires: 0 at load time for /mu-early/.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

if ( false !== strpos( (string) $_SERVER['REQUEST_URI'], '/mu-early/' ) ) {
	header( 'X-Accel-Expires: 0' );
}

add_action(
	'template_redirect',
	static function () {
		if ( is_page( 'mu-nocache' ) ) {
			nocache_headers();
		}
	},
	5
);
