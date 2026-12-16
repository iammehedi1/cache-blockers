<?php
/**
 * Fetches a URL of this site as an anonymous visitor with a one-time diagnostic token,
 * collects the trace and builds the report.
 *
 * @package CacheBlockers
 */

namespace CacheBlockers;

defined( 'ABSPATH' ) || exit;

/**
 * Loopback checker.
 */
final class Checker {

	const MAX_HOPS = 3;

	/**
	 * Check a URL.
	 *
	 * @param string               $url  URL on this site.
	 * @param array<string, mixed> $args bust (bool), timeout (int), user_agent (string).
	 * @return array<string, mixed>|\WP_Error Report, or WP_Error for invalid input.
	 */
	public static function run( string $url, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'bust'       => false,
				'timeout'    => 15,
				'user_agent' => 'Mozilla/5.0 (compatible; CacheBlockers/' . CACHE_BLOCKERS_VERSION . '; +https://github.com/iammehedi1/cache-blockers)',
			)
		);

		$url = self::validate_url( $url );
		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$hops = array();
		for ( $hop = 0; $hop <= self::MAX_HOPS; $hop++ ) {
			$target = $url;
			if ( $args['bust'] ) {
				$target = add_query_arg( 'cache-blockers-bust', bin2hex( random_bytes( 6 ) ), $url );
			}
			$issued   = Token::issue();
			$start    = microtime( true );
			$response = wp_remote_get(
				$target,
				array(
					'timeout'     => (int) $args['timeout'],
					'redirection' => 0,
					'user-agent'  => (string) $args['user_agent'],
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core loopback filter.
					'headers'     => array( 'X-Cache-Blockers-Token' => $issued['token'] ),
					'cookies'     => array(),
				)
			);
			$ms       = (int) round( ( microtime( true ) - $start ) * 1000 );

			if ( is_wp_error( $response ) ) {
				Token::release( $issued['rid'] );
				return self::analyze(
					$url,
					array(
						'status'  => 0,
						'headers' => array(),
						'ms'      => $ms,
						'error'   => $response->get_error_message(),
					),
					null,
					$hops,
					$args
				);
			}

			$status  = (int) wp_remote_retrieve_response_code( $response );
			$headers = self::headers( $response );
			$trace   = self::wait_for_trace( $issued['rid'] );
			Token::release( $issued['rid'] );

			$location = Analyzer::values( $headers, 'location' )[0] ?? '';
			if ( $status >= 300 && $status < 400 && '' !== $location ) {
				if ( $hop >= self::MAX_HOPS ) {
					return new \WP_Error( 'cache_blockers_redirects', __( 'Too many redirects.', 'cache-blockers' ), array( 'status' => 400 ) );
				}
				$next = self::validate_url( \WP_Http::make_absolute_url( $location, $url ) );
				if ( is_wp_error( $next ) ) {
					return $next;
				}
				if ( $next === $url ) {
					return new \WP_Error( 'cache_blockers_redirects', __( 'Too many redirects.', 'cache-blockers' ), array( 'status' => 400 ) );
				}
				$hops[] = array(
					'url'    => $url,
					'status' => $status,
					'to'     => $next,
				);
				$url    = $next;
				continue;
			}

			return self::analyze(
				$url,
				array(
					'status'  => $status,
					'headers' => $headers,
					'ms'      => $ms,
				),
				$trace,
				$hops,
				$args
			);
		}
		return new \WP_Error( 'cache_blockers_redirects', __( 'Too many redirects.', 'cache-blockers' ), array( 'status' => 400 ) );
	}

	/**
	 * Only URLs on this site's own host are allowed; the checker is not a general fetcher.
	 *
	 * @param string $url URL or path.
	 * @return string|\WP_Error
	 */
	public static function validate_url( string $url ) {
		$url = trim( $url );
		if ( '' === $url ) {
			$url = home_url( '/' );
		} elseif ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
			$url = home_url( $url );
		}
		$url   = esc_url_raw( $url, array( 'http', 'https' ) );
		$host  = wp_parse_url( $url, PHP_URL_HOST );
		$allow = array_filter(
			array(
				wp_parse_url( home_url(), PHP_URL_HOST ),
				wp_parse_url( site_url(), PHP_URL_HOST ),
			)
		);
		if ( '' === $url || ! is_string( $host ) || ! in_array( strtolower( $host ), array_map( 'strtolower', $allow ), true ) ) {
			return new \WP_Error(
				'cache_blockers_invalid_url',
				/* translators: %s: site host name. */
				sprintf( __( 'Only URLs on this site (%s) can be checked.', 'cache-blockers' ), implode( ', ', array_unique( $allow ) ) ),
				array( 'status' => 400 )
			);
		}
		return $url;
	}

	/**
	 * Response headers as a list of [name, value]; repeated headers stay separate.
	 *
	 * @param array<string, mixed> $response wp_remote_get() response.
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function headers( $response ): array {
		$out = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $values ) {
			foreach ( (array) $values as $value ) {
				$out[] = array( (string) $name, (string) $value );
			}
		}
		return $out;
	}

	/**
	 * The trace is written at shutdown, which can finish after the response reached us.
	 *
	 * @param string $rid Request id.
	 * @return array<string, mixed>|null
	 */
	private static function wait_for_trace( string $rid ): ?array {
		$key = Tracer::TRACE_PREFIX . $rid;
		for ( $i = 0; $i < 30; $i++ ) {
			if ( ! wp_using_ext_object_cache() ) {
				// get_option() caches misses in memory; clear them so each poll reads the database.
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( '_transient_' . $key, 'options' );
				wp_cache_delete( '_transient_timeout_' . $key, 'options' );
			}
			$trace = get_transient( $key );
			if ( is_array( $trace ) ) {
				delete_transient( $key );
				return $trace;
			}
			usleep( 100000 );
		}
		return null;
	}

	/**
	 * Build the report with display names and meta.
	 *
	 * @param string                    $url      Final URL.
	 * @param array<string, mixed>      $response Response.
	 * @param array<string, mixed>|null $trace    Trace.
	 * @param array<int, mixed>         $hops     Redirects followed.
	 * @param array<string, mixed>      $args     Check arguments.
	 * @return array<string, mixed>
	 */
	private static function analyze( string $url, array $response, ?array $trace, array $hops, array $args ): array {
		$analyzer = new Analyzer( Analyzer::load_kb(), self::names() );
		return $analyzer->analyze(
			$url,
			$response,
			$trace,
			array(
				'redirects'  => $hops,
				'bust'       => (bool) $args['bust'],
				'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'versions'   => array(
					'plugin'    => CACHE_BLOCKERS_VERSION,
					'wordpress' => get_bloginfo( 'version' ),
					'php'       => PHP_VERSION,
				),
			)
		);
	}

	/**
	 * Display names for plugins, mu-plugins and themes, keyed by "type:slug".
	 *
	 * @return array<string, string>
	 */
	private static function names(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$names = array( 'self:cache-blockers' => 'Cache Blockers' );
		foreach ( get_plugins() as $file => $data ) {
			$slug                       = false === strpos( $file, '/' ) ? preg_replace( '/\.php$/', '', $file ) : dirname( $file );
			$names[ 'plugin:' . $slug ] = (string) $data['Name'];
		}
		foreach ( get_mu_plugins() as $file => $data ) {
			$names[ 'mu-plugin:' . preg_replace( '/\.php$/', '', $file ) ] = (string) $data['Name'];
		}
		foreach ( wp_get_themes() as $slug => $theme ) {
			$names[ 'theme:' . $slug ] = (string) $theme->get( 'Name' );
		}
		return $names;
	}
}
