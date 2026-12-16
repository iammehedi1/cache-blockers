<?php
/**
 * Fixture theme functions.
 *
 * @package CacheBlockers\Fixtures
 */

if ( false !== strpos( (string) $_SERVER['REQUEST_URI'], '/theme-cookie/' ) ) {
	setcookie( 'cb_fixture_theme_pref', 'dark', 0, '/' );
}
