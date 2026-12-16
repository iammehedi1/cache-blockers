<?php
/**
 * Checker: redirect handling and URL validation against WordPress stubs.
 *
 * @package CacheBlockers
 */

use CacheBlockers\Checker;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-checker.php';

/**
 * Checker tests.
 */
final class CheckerTest extends TestCase {

	/**
	 * Reset global stubs.
	 */
	protected function setUp(): void {
		$GLOBALS['cb_options']    = array();
		$GLOBALS['cb_home_url']   = 'http://127.0.0.1:11280';
		$GLOBALS['cb_site_url']   = 'http://127.0.0.1:11280';
		$GLOBALS['cb_transients'] = array();

		$trace = array(
			'schema'      => 1,
			'rid'         => str_repeat( 'a', 32 ),
			'duration_ms' => 1,
			'stats'       => array(
				'hooks'     => 0,
				'sentinels' => 0,
				'callbacks' => 0,
			),
			'final'       => array(
				'headers'   => array(),
				'status'    => 302,
				'session'   => false,
				'constants' => array(),
			),
			'context'     => array(
				'logged_in'   => false,
				'admin_bar'   => false,
				'is_404'      => false,
				'template'    => null,
				'theme'       => 'fixture-theme',
				'wp_version'  => '6.9',
				'php_version' => PHP_VERSION,
			),
			'events'      => array(),
			'exact'       => array(),
			'wp_headers'  => array(),
		);

		$GLOBALS['cb_transient_handler'] = static function () use ( $trace ) {
			return $trace;
		};
	}

	/**
	 * Clear the temporary HTTP and transient stubs.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['cb_http_get'], $GLOBALS['cb_transient_handler'] );
	}

	public function test_too_many_redirects_returns_wp_error(): void {
		$count                         = 0;
		$GLOBALS['cb_http_get']        = static function () use ( &$count ) {
			++$count;
			return array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'Location' => '/step-' . $count ),
			);
		};

		$result = Checker::run( '/start/' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'cache_blockers_redirects', $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
		$this->assertSame( Checker::MAX_HOPS + 1, $count );
	}

	public function test_redirect_to_the_same_url_returns_wp_error(): void {
		$GLOBALS['cb_http_get'] = static function () {
			return array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'Location' => 'http://127.0.0.1:11280/loop/' ),
			);
		};

		$result = Checker::run( '/loop/' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'cache_blockers_redirects', $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
	}

	public function test_off_site_redirect_returns_error(): void {
		$GLOBALS['cb_http_get'] = static function () {
			return array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'Location' => 'https://example.com/elsewhere/' ),
			);
		};

		$result = Checker::run( '/start/' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'cache_blockers_invalid_url', $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
	}

	public function test_validate_url_rejects_other_hosts(): void {
		$this->assertTrue( is_wp_error( Checker::validate_url( 'https://example.com/' ) ) );
		$this->assertSame( 'http://127.0.0.1:11280/contact/', Checker::validate_url( '/contact/' ) );
	}
}
