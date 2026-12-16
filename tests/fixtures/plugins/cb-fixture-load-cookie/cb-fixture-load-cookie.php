<?php
/**
 * Plugin Name: CB Fixture: Cookie at load
 * Description: Test fixture. Sets a cookie in the main plugin file body, before any hook, for /load-cookie/.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

if ( false !== strpos( (string) $_SERVER['REQUEST_URI'], '/load-cookie/' ) ) {
	setcookie( 'cb_fixture_ref', 'campaign-7', 0, '/' );
}
