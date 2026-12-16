<?php
/**
 * Plugin Name: CB Fixture: Noise
 * Description: Test fixture. Callbacks on the same hooks as the culprits that never touch headers; attribution must not blame it.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

foreach ( array( 'init', 'wp_loaded', 'wp', 'template_redirect', 'send_headers' ) as $cb_fixture_hook ) {
	add_action(
		$cb_fixture_hook,
		static function () {
			$GLOBALS['cb_fixture_noise'] = ( $GLOBALS['cb_fixture_noise'] ?? 0 ) + 1;
		},
		10
	);
}
add_filter(
	'wp_headers',
	static function ( $headers ) {
		$headers['X-Fixture-Noise'] = '1';
		return $headers;
	}
);
