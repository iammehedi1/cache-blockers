<?php
/**
 * Signed, short-lived, one-time diagnostic tokens.
 *
 * Format: v1.<expiry unix time>.<32 hex request id>.<64 hex HMAC-SHA256>
 * The HMAC key is a random per-site secret stored in a non-autoloaded option.
 * A token is accepted once: the checker stores a pending marker for the request id
 * and the tracer deletes it before tracing.
 *
 * @package CacheBlockers
 */

namespace CacheBlockers;

defined( 'ABSPATH' ) || exit;

/**
 * Issues and verifies diagnostic tokens.
 */
final class Token {

	const OPTION_SECRET  = 'cache_blockers_secret';
	const PENDING_PREFIX = 'cache_blockers_pending_';
	const TTL            = 120;

	/**
	 * Sign the token payload.
	 *
	 * @param int    $expiry Unix time after which the token is rejected.
	 * @param string $rid    Request id.
	 * @param string $secret HMAC key.
	 * @return string Token.
	 */
	public static function sign( int $expiry, string $rid, string $secret ): string {
		$payload = 'v1.' . $expiry . '.' . $rid;
		return $payload . '.' . hash_hmac( 'sha256', $payload, $secret );
	}

	/**
	 * Verify a token. Pure: no WordPress calls, so it is unit tested directly.
	 *
	 * @param string $token  Raw header value.
	 * @param string $secret HMAC key.
	 * @param int    $now    Current unix time.
	 * @return string|null Request id when valid.
	 */
	public static function verify( string $token, string $secret, int $now ): ?string {
		if ( '' === $secret || strlen( $token ) > 200 ) {
			return null;
		}
		if ( ! preg_match( '/^v1\.(\d{10})\.([a-f0-9]{32})\.([a-f0-9]{64})$/D', $token, $m ) ) {
			return null;
		}
		$expiry = (int) $m[1];
		if ( $expiry < $now || $expiry > $now + self::TTL ) {
			return null;
		}
		$expected = hash_hmac( 'sha256', 'v1.' . $m[1] . '.' . $m[2], $secret );
		if ( ! hash_equals( $expected, $m[3] ) ) {
			return null;
		}
		return $m[2];
	}

	/**
	 * Read the site secret, creating it on first use (checker side only).
	 *
	 * @param bool $create Create the secret when missing.
	 * @return string Secret or empty string.
	 */
	public static function secret( bool $create = false ): string {
		$secret = get_option( self::OPTION_SECRET, '' );
		if ( is_string( $secret ) && 64 === strlen( $secret ) ) {
			return $secret;
		}
		if ( ! $create ) {
			return '';
		}
		$secret = bin2hex( random_bytes( 32 ) );
		update_option( self::OPTION_SECRET, $secret, false );
		return $secret;
	}

	/**
	 * Issue a token for one diagnostic request and register its request id as pending.
	 *
	 * @return array{token: string, rid: string}
	 */
	public static function issue(): array {
		$rid = bin2hex( random_bytes( 16 ) );
		set_transient( self::PENDING_PREFIX . $rid, 1, self::TTL );
		return array(
			'token' => self::sign( time() + self::TTL, $rid, self::secret( true ) ),
			'rid'   => $rid,
		);
	}

	/**
	 * Accept a token once. Returns the request id or null.
	 *
	 * @param string $token Raw header value.
	 * @return string|null
	 */
	public static function consume( string $token ): ?string {
		$rid = self::verify( $token, self::secret(), time() );
		if ( null === $rid || ! get_transient( self::PENDING_PREFIX . $rid ) ) {
			return null;
		}
		delete_transient( self::PENDING_PREFIX . $rid );
		return $rid;
	}
}
