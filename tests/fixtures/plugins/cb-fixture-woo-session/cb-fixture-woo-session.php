<?php
/**
 * Plugin Name: CB Fixture: WooCommerce-style session
 * Description: Test fixture. Simulates a plugin that starts a WooCommerce-style cart session cookie for every visitor on /woo-session/. WooCommerce itself is not installed.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

add_action(
	'wp_loaded',
	static function () {
		if ( false !== strpos( (string) $_SERVER['REQUEST_URI'], '/woo-session/' ) ) {
			setcookie( 'wp_woocommerce_session_' . md5( 'fixture' ), 'guest||0||0||hash', time() + 3600, '/' );
			setcookie( 'woocommerce_items_in_cart', '1', 0, '/' );
		}
	},
	20
);
