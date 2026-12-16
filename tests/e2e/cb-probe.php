<?php
/**
 * Plugin Name: CB e2e probe
 * Description: CI only. On requests with X-CB-Probe, records what Cache Blockers loaded and registered.
 *
 * @package CacheBlockers
 */

if ( empty( $_SERVER['HTTP_X_CB_PROBE'] ) ) {
	return;
}

add_action(
	'shutdown',
	static function () {
		global $wp_filter;
		$dir   = WP_PLUGIN_DIR . '/cache-blockers/';
		$files = array();
		foreach ( get_included_files() as $file ) {
			if ( 0 === strpos( $file, $dir ) ) {
				$files[] = substr( $file, strlen( $dir ) );
			}
		}
		$classes = array();
		foreach ( get_declared_classes() as $class ) {
			if ( 0 === strpos( $class, 'CacheBlockers\\' ) ) {
				$classes[] = $class;
			}
		}
		$hooks = array();
		foreach ( $wp_filter as $hook => $wp_hook ) {
			foreach ( $wp_hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$fn   = $callback['function'];
					$name = is_array( $fn ) ? ( is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0] ) : ( is_string( $fn ) ? $fn : '' );
					if ( 0 === strpos( ltrim( $name, '\\' ), 'CacheBlockers\\' ) ) {
						$hooks[ $hook ] = did_action( $hook );
					}
				}
			}
		}
		file_put_contents(
			wp_upload_dir()['basedir'] . '/cb-probe.json',
			wp_json_encode(
				array(
					'files'   => $files,
					'classes' => $classes,
					'hooks'   => $hooks,
					'all'     => has_filter( 'all' ),
					'headers' => headers_list(),
				)
			)
		);
	},
	PHP_INT_MAX - 1
);
