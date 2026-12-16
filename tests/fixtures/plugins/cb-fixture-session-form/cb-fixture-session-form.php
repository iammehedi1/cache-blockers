<?php
/**
 * Plugin Name: CB Fixture: Session Form
 * Description: Test fixture. A shortcode that calls session_start() when it renders, like older form and captcha plugins.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

add_shortcode(
	'cb_fixture_form',
	static function () {
		if ( PHP_SESSION_NONE === session_status() ) {
			session_start();
		}
		return '<form class="cb-fixture-form"><input name="email" type="email"></form>';
	}
);
