<?php
/**
 * Plugin Name: CB Fixture: Vary User-Agent
 * Description: Test fixture. Adds Vary: User-Agent through the wp_headers filter for /vary/.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

add_filter(
	'wp_headers',
	static function ( $headers, $wp ) {
		if ( isset( $wp->query_vars['pagename'] ) && 'vary' === $wp->query_vars['pagename'] ) {
			$headers['Vary'] = 'User-Agent';
		}
		return $headers;
	},
	10,
	2
);
