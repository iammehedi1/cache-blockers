<?php
/**
 * Site Health test: is the home page cacheable for anonymous visitors?
 *
 * @package CacheBlockers
 */

namespace CacheBlockers;

defined( 'ABSPATH' ) || exit;

/**
 * Site Health integration.
 */
final class Site_Health {

	/**
	 * Register the async test. It runs a loopback request, so it is not a direct test.
	 *
	 * @param array<string, mixed> $tests Tests.
	 * @return array<string, mixed>
	 */
	public static function register( $tests ) {
		$tests['async']['cache_blockers_home'] = array(
			'label'             => __( 'Home page cacheability', 'cache-blockers' ),
			'test'              => rest_url( Rest::NS . '/site-health' ),
			'has_rest'          => true,
			'async_direct_test' => array( __CLASS__, 'run' ),
		);
		return $tests;
	}

	/**
	 * Run the test.
	 *
	 * @return array<string, mixed>
	 */
	public static function run(): array {
		$result = array(
			'label'       => __( 'The home page is cacheable for anonymous visitors', 'cache-blockers' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Performance', 'cache-blockers' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'An anonymous request to the home page carried no cookies, no-cache headers, sessions or DONOTCACHEPAGE.', 'cache-blockers' ) . '</p>',
			'actions'     => sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'tools.php?page=cache-blockers' ) ),
				esc_html__( 'Open Cache Blockers', 'cache-blockers' )
			),
			'test'        => 'cache_blockers_home',
		);

		$report = Checker::run( home_url( '/' ) );
		if ( is_wp_error( $report ) || 'error' === $report['verdict'] ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Cache Blockers could not check the home page', 'cache-blockers' );
			$message               = is_wp_error( $report ) ? $report->get_error_message() : (string) $report['findings'][0]['detail'];
			$result['description'] = '<p>' . esc_html( $message ) . '</p>';
			return $result;
		}
		if ( 'blocked' !== $report['verdict'] ) {
			return $result;
		}

		$items = '';
		foreach ( $report['findings'] as $finding ) {
			if ( 'blocker' !== $finding['severity'] ) {
				continue;
			}
			$source = '';
			if ( ! empty( $finding['attribution']['component'] ) ) {
				$source = ' (' . $finding['attribution']['component']['name'] . ', ' . $finding['attribution']['confidence'] . ')';
			}
			$items .= '<li>' . esc_html( $finding['title'] . $source ) . '</li>';
		}
		$result['status']      = 'recommended';
		$result['label']       = __( 'The home page cannot be stored by page caches', 'cache-blockers' );
		$result['description'] = '<p>' . esc_html__( 'An anonymous request to the home page returned these cache blockers:', 'cache-blockers' ) . '</p><ul>' . $items . '</ul>';
		return $result;
	}
}
