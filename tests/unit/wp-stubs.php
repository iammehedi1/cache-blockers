<?php
/**
 * Minimal WordPress stand-ins for unit tests. Only the pieces the tested classes call.
 *
 * @package CacheBlockers
 */

// phpcs:ignoreFile -- test harness stubs, not plugin runtime.

if ( ! defined( 'CACHE_BLOCKERS_VERSION' ) ) {
	define( 'CACHE_BLOCKERS_VERSION', '1.0.2' );
}
if ( ! defined( 'CACHE_BLOCKERS_FILE' ) ) {
	define( 'CACHE_BLOCKERS_FILE', dirname( __DIR__, 2 ) . '/cache-blockers.php' );
}
if ( ! defined( 'CACHE_BLOCKERS_DIR' ) ) {
	define( 'CACHE_BLOCKERS_DIR', dirname( __DIR__, 2 ) );
}

if ( ! function_exists( 'get_option' ) ) {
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

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) {
		if ( is_object( $args ) ) {
			$args = get_object_vars( $args );
		}
		if ( is_array( $args ) ) {
			return array_merge( $defaults, $args );
		}
		parse_str( (string) $args, $parsed );
		return array_merge( $defaults, $parsed );
	}
}
if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		public $errors = array();
		public $error_data = array();
		public function __construct( $code = '', $message = '', $data = '' ) {
			if ( '' !== $code ) {
				$this->errors[ $code ][] = $message;
				$this->error_data[ $code ] = $data;
			}
		}
		public function get_error_code() {
			$codes = array_keys( $this->errors );
			return $codes[0] ?? '';
		}
		public function get_error_message() {
			$code = $this->get_error_code();
			return $this->errors[ $code ][0] ?? '';
		}
		public function get_error_messages() {
			$out = array();
			foreach ( $this->errors as $messages ) {
				$out = array_merge( $out, $messages );
			}
			return $out;
		}
		public function get_error_data( $code = '' ) {
			if ( '' === $code ) {
				$code = $this->get_error_code();
			}
			return $this->error_data[ $code ] ?? null;
		}
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		$base = isset( $GLOBALS['cb_home_url'] ) ? (string) $GLOBALS['cb_home_url'] : 'https://example.test';
		$base = rtrim( $base, '/' );
		if ( '' !== $path ) {
			$base .= '/' . ltrim( (string) $path, '/' );
		}
		return $base;
	}
}
if ( ! function_exists( 'site_url' ) ) {
	function site_url( $path = '' ) {
		$base = isset( $GLOBALS['cb_site_url'] ) ? (string) $GLOBALS['cb_site_url'] : ( isset( $GLOBALS['cb_home_url'] ) ? (string) $GLOBALS['cb_home_url'] : 'https://example.test' );
		$base = rtrim( $base, '/' );
		if ( '' !== $path ) {
			$base .= '/' . ltrim( (string) $path, '/' );
		}
		return $base;
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url, $protocols = null ) {
		$url = trim( str_replace( ' ', '%20', ltrim( $url ) ) );
		if ( '' === $url ) {
			return '';
		}
		if ( preg_match( '/^[a-z][a-z0-9+.-]*:/i', $url ) && ! preg_match( '/^https?:\/\//i', $url ) ) {
			return '';
		}
		return $url;
	}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		if ( is_array( $value ) ) {
			return array_map( 'wp_unslash', $value );
		}
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}
if ( ! function_exists( 'wp_normalize_path' ) ) {
	function wp_normalize_path( $path ) {
		return str_replace( '\\', '/', (string) $path );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = null ) {
		return $text;
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = null ) {
		return esc_html( $text );
	}
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = null ) {
		echo esc_html( $text );
	}
}
if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '' ) {
		return '6.9';
	}
}
if ( ! function_exists( 'get_plugins' ) ) {
	function get_plugins() {
		return isset( $GLOBALS['cb_plugins'] ) ? $GLOBALS['cb_plugins'] : array();
	}
}
if ( ! function_exists( 'get_mu_plugins' ) ) {
	function get_mu_plugins() {
		return isset( $GLOBALS['cb_mu_plugins'] ) ? $GLOBALS['cb_mu_plugins'] : array();
	}
}
if ( ! function_exists( 'wp_get_themes' ) ) {
	function wp_get_themes() {
		return isset( $GLOBALS['cb_themes'] ) ? $GLOBALS['cb_themes'] : array();
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value, ...$args ) {
		if ( isset( $GLOBALS['cb_filters'][ $tag ] ) && is_callable( $GLOBALS['cb_filters'][ $tag ] ) ) {
			return call_user_func_array( $GLOBALS['cb_filters'][ $tag ], array_merge( array( $value ), $args ) );
		}
		return $value;
	}
}
if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
	function wp_using_ext_object_cache() {
		return false;
	}
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		if ( isset( $GLOBALS['cb_transient_handler'] ) && is_callable( $GLOBALS['cb_transient_handler'] ) ) {
			return call_user_func( $GLOBALS['cb_transient_handler'], $key );
		}
		return $GLOBALS['cb_transients'][ $key ] ?? false;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		unset( $GLOBALS['cb_transients'][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		if ( isset( $GLOBALS['cb_http_get'] ) && is_callable( $GLOBALS['cb_http_get'] ) ) {
			return call_user_func( $GLOBALS['cb_http_get'], $url, $args );
		}
		return new WP_Error( 'http_request_failed', 'No HTTP stub configured.' );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
	}
}
if ( ! function_exists( 'wp_remote_retrieve_headers' ) ) {
	function wp_remote_retrieve_headers( $response ) {
		return isset( $response['headers'] ) && is_array( $response['headers'] ) ? $response['headers'] : array();
	}
}
if ( ! class_exists( 'WP_Http' ) ) {
	final class WP_Http {
		public static function make_absolute_url( $maybe_relative_path, $url ) {
			if ( preg_match( '/^https?:\/\//i', $maybe_relative_path ) ) {
				return $maybe_relative_path;
			}
			$parts     = parse_url( $url );
			$scheme    = $parts['scheme'] ?? 'http';
			$host      = $parts['host'] ?? '';
			$port      = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
			$authority = $scheme . '://' . $host . $port;
			if ( 0 === strpos( $maybe_relative_path, '//' ) ) {
				return $scheme . ':' . $maybe_relative_path;
			}
			if ( 0 === strpos( $maybe_relative_path, '/' ) ) {
				return $authority . $maybe_relative_path;
			}
			$path = $parts['path'] ?? '/';
			$dir  = preg_replace( '~/[^/]*$~', '/', $path );
			if ( '' === $dir ) {
				$dir = '/';
			}
			return $authority . $dir . $maybe_relative_path;
		}
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ) {
		return ! empty( $GLOBALS['cb_caps'][ $capability ] );
	}
}
if ( ! function_exists( 'checked' ) ) {
	function checked( $checked, $current = true, $display = true ) {
		$result = ( (string) $checked === (string) $current ) ? " checked='checked'" : '';
		if ( $display ) {
			echo $result;
		}
		return $result;
	}
}
if ( ! function_exists( 'settings_fields' ) ) {
	function settings_fields( $option_group ) {
		echo '<input type="hidden" name="option_page" value="' . esc_attr( $option_group ) . '">';
	}
}
if ( ! function_exists( 'submit_button' ) ) {
	function submit_button( $text = '', $type = 'primary' ) {
		echo '<button type="submit" class="button">' . esc_html( $text ) . '</button>';
	}
}
if ( ! class_exists( 'CB_Test_Die' ) ) {
	final class CB_Test_Die extends Exception {
		public $message;
		public $title;
		public $args;
		public function __construct( $message, $title, $args ) {
			parent::__construct( (string) $message );
			$this->message = $message;
			$this->title   = $title;
			$this->args    = $args;
		}
	}
}
if ( ! function_exists( 'wp_die' ) ) {
	function wp_die( $message = '', $title = '', $args = array() ) {
		throw new CB_Test_Die( $message, $title, $args );
	}
}
