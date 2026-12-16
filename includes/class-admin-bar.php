<?php
/**
 * Toolbar node on the front end: "Cache check" for the current page.
 *
 * @package CacheBlockers
 */

namespace CacheBlockers;

defined( 'ABSPATH' ) || exit;

/**
 * Admin bar integration. Loaded from admin_bar_init, which only fires when the toolbar shows.
 */
final class Admin_Bar {

	/**
	 * Hook in for users who may run checks, on front-end pages only.
	 */
	public static function init(): void {
		if ( is_admin() || ! current_user_can( Rest::capability() ) ) {
			return;
		}
		add_action( 'admin_bar_menu', array( __CLASS__, 'node' ), 100 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Add the node. Without JavaScript it links to the Tools page prefilled with this URL.
	 *
	 * @param \WP_Admin_Bar $bar Toolbar.
	 */
	public static function node( $bar ): void {
		$scheme  = is_ssl() ? 'https://' : 'http://';
		$host    = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$uri     = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$current = $scheme . $host . $uri;
		$bar->add_node(
			array(
				'id'    => 'cache-blockers',
				'title' => esc_html__( 'Cache check', 'cache-blockers' ),
				'href'  => add_query_arg(
					array(
						'page' => Admin::SLUG,
						'url'  => rawurlencode( $current ),
					),
					admin_url( 'tools.php' )
				),
				'meta'  => array(
					'title' => esc_attr__( 'Check why this page is or is not cached for anonymous visitors', 'cache-blockers' ),
				),
			)
		);
	}

	/**
	 * Enqueue the panel for the toolbar dialog.
	 */
	public static function enqueue(): void {
		Admin::enqueue_panel();
	}
}
