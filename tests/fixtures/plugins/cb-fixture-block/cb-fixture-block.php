<?php
/**
 * Plugin Name: CB Fixture: Dynamic block
 * Description: Test fixture. A dynamic block whose render callback sets a cookie, like personalised counters and recently viewed lists.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

/**
 * Render the block and set a cookie as a side effect.
 *
 * @return string
 */
function cb_fixture_block_render() {
	setcookie( 'cb_fixture_recent', '42', 0, '/' );
	return '<p class="cb-fixture-block">Recently viewed: 42</p>';
}

add_action(
	'init',
	static function () {
		register_block_type( 'cb-fixture/recent', array( 'render_callback' => 'cb_fixture_block_render' ) );
	}
);
