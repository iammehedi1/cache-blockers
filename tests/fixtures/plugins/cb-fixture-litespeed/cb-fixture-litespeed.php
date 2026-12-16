<?php
/**
 * Plugin Name: CB Fixture: LiteSpeed no-cache API
 * Description: Test fixture. Calls the LiteSpeed Cache no-cache action on /litespeed/. LiteSpeed Cache itself is not installed.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

add_action(
	'template_redirect',
	static function () {
		if ( is_page( 'litespeed' ) ) {
			do_action( 'litespeed_control_set_nocache', 'fixture: membership page' );
		}
	}
);
