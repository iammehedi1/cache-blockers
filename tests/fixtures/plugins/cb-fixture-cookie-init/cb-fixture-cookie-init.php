<?php
/**
 * Plugin Name: CB Fixture: Cookie on init
 * Description: Test fixture. Sets a visitor cookie with setcookie() on init for /cookie-init/, alongside many other init callbacks.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

add_action(
	'init',
	static function () {
		if ( false !== strpos( (string) $_SERVER['REQUEST_URI'], '/cookie-init/' ) ) {
			setcookie( 'cb_fixture_visitor', 'v-1234', 0, '/' );
		}
	}
);
