<?php
/**
 * Plugin Name: CB Fixture: Raw Cache-Control
 * Description: Test fixture. Sends Cache-Control: private, no-store with header() from a send_headers callback.
 * Version: 1.0.0
 * License: GPL-2.0-or-later
 *
 * @package CacheBlockers\Fixtures
 */

/**
 * Raw header, invisible to WordPress APIs.
 */
final class CB_Fixture_Raw_Header {
	/**
	 * Send the header.
	 *
	 * @param WP $wp Main WordPress object.
	 */
	public static function send( $wp ) {
		if ( isset( $wp->query_vars['pagename'] ) && 'raw-header' === $wp->query_vars['pagename'] ) {
			header( 'Cache-Control: private, no-store' );
		}
	}
}
add_action( 'send_headers', array( 'CB_Fixture_Raw_Header', 'send' ) );
