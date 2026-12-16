<?php
/**
 * Plugin Name: CB Fixture: DONOTCACHEPAGE
 * Description: Test fixture. Defines DONOTCACHEPAGE on the wp action for /donotcache/.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

add_action(
	'wp',
	static function () {
		if ( is_page( 'donotcache' ) && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
	}
);
