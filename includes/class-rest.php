<?php
/**
 * REST routes for the admin panel and Site Health.
 *
 * @package CacheBlockers
 */

namespace CacheBlockers;

defined( 'ABSPATH' ) || exit;

/**
 * REST controller.
 */
final class Rest {

	const NS = 'cache-blockers/v1';

	/**
	 * Capability required to run checks. Filterable for hosts that use a custom role.
	 *
	 * @return string
	 */
	public static function capability(): string {
		/**
		 * Filters the capability needed to run cache checks.
		 *
		 * @param string $capability Default manage_options.
		 */
		return (string) apply_filters( 'cache_blockers_capability', 'manage_options' );
	}

	/**
	 * Register routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::NS,
			'/check',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'check' ),
				'permission_callback' => static function () {
					return current_user_can( self::capability() );
				},
				'args'                => array(
					'url'  => array(
						'type'     => 'string',
						'required' => false,
						'default'  => '',
					),
					'bust' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/site-health',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'site_health' ),
				'permission_callback' => static function () {
					return current_user_can( 'view_site_health_checks' );
				},
			)
		);
	}

	/**
	 * Run a check.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function check( \WP_REST_Request $request ) {
		$report = Checker::run(
			(string) $request->get_param( 'url' ),
			array( 'bust' => (bool) $request->get_param( 'bust' ) )
		);
		if ( is_wp_error( $report ) ) {
			return $report;
		}
		return rest_ensure_response( $report );
	}

	/**
	 * Site Health async test.
	 *
	 * @return \WP_REST_Response
	 */
	public static function site_health(): \WP_REST_Response {
		return rest_ensure_response( Site_Health::run() );
	}
}
