<?php
/**
 * Removes everything the plugin stored: two options and any short-lived transients.
 *
 * @package CacheBlockers
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'cache_blockers_secret' );
delete_option( 'cache_blockers_debug_header' );

global $wpdb;
// Pending tokens and stored traces live for at most ten minutes, but remove leftovers now.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup on uninstall.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( 'cache_blockers_pending_' ) . '%',
		$wpdb->esc_like( '_transient_cache_blockers_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_cache_blockers_' ) . '%'
	)
);
