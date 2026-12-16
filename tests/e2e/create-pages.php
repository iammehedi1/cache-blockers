<?php
/**
 * Creates the fixture pages listed in scenarios.json. Run with: wp eval-file create-pages.php
 *
 * @package CacheBlockers
 */

$cb_spec = json_decode( (string) file_get_contents( __DIR__ . '/scenarios.json' ), true );
foreach ( $cb_spec['pages'] as $cb_page ) {
	$cb_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => $cb_page['slug'],
			'post_title'   => $cb_page['title'],
			'post_content' => $cb_page['content'],
		),
		true
	);
	if ( is_wp_error( $cb_id ) ) {
		WP_CLI::error( $cb_id );
	}
	WP_CLI::log( 'page /' . $cb_page['slug'] . '/ id ' . $cb_id );
}
