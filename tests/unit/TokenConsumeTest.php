<?php
/**
 * Single use of tokens, against a tiny in-memory options table.
 *
 * @package CacheBlockers
 */

namespace {
	// Minimal WordPress stand-ins: only what Token::issue()/consume()/release() call.
	if ( ! function_exists( 'get_option' ) ) {
		/** @var array<string, string> $cb_options */
		$GLOBALS['cb_options'] = array();

		function get_option( $name, $default_value = false ) {
			return $GLOBALS['cb_options'][ $name ] ?? $default_value;
		}
		function update_option( $name, $value, $autoload = null ) {
			$GLOBALS['cb_options'][ $name ] = $value;
			return true;
		}
		function add_option( $name, $value = '', $deprecated = '', $autoload = null ) {
			if ( isset( $GLOBALS['cb_options'][ $name ] ) ) {
				return false;
			}
			$GLOBALS['cb_options'][ $name ] = $value;
			return true;
		}
		function delete_option( $name ) {
			unset( $GLOBALS['cb_options'][ $name ] );
			return true;
		}
		function wp_cache_delete( $key, $group = '' ) {
			return true;
		}

		/** Options-table double whose delete() returns affected rows like wpdb. */
		final class CB_Test_Wpdb {
			public $options = 'wp_options';
			public function esc_like( $text ) {
				return $text;
			}
			public function prepare( $query, ...$args ) {
				return $query;
			}
			public function query( $query ) {
				return 0;
			}
			public function delete( $table, $where ) {
				$name = $where['option_name'];
				if ( ! isset( $GLOBALS['cb_options'][ $name ] ) ) {
					return 0;
				}
				unset( $GLOBALS['cb_options'][ $name ] );
				return 1;
			}
		}
		$GLOBALS['wpdb'] = new CB_Test_Wpdb();
	}
}

namespace CacheBlockers\Tests {

	use CacheBlockers\Token;
	use PHPUnit\Framework\TestCase;

	final class TokenConsumeTest extends TestCase {

		public function test_token_is_accepted_once(): void {
			$issued = Token::issue();
			$this->assertSame( $issued['rid'], Token::consume( $issued['token'] ) );
			$this->assertNull( Token::consume( $issued['token'] ) );
		}

		public function test_released_token_is_rejected(): void {
			$issued = Token::issue();
			Token::release( $issued['rid'] );
			$this->assertNull( Token::consume( $issued['token'] ) );
		}

		public function test_forged_token_does_not_touch_markers(): void {
			$issued = Token::issue();
			$this->assertNull( Token::consume( 'v1.' . ( time() + 60 ) . '.' . $issued['rid'] . '.' . str_repeat( '0', 64 ) ) );
			$this->assertSame( $issued['rid'], Token::consume( $issued['token'] ) );
		}
	}
}
