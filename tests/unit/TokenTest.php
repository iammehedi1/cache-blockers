<?php
/**
 * Token signing and verification.
 *
 * @package CacheBlockers
 */

use CacheBlockers\Token;
use PHPUnit\Framework\TestCase;

/**
 * Token tests.
 */
final class TokenTest extends TestCase {

	const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
	const RID    = '00112233445566778899aabbccddeeff';
	const NOW    = 1800000000;

	public function test_round_trip(): void {
		$token = Token::sign( self::NOW + 60, self::RID, self::SECRET );
		$this->assertSame( self::RID, Token::verify( $token, self::SECRET, self::NOW ) );
	}

	public function test_expired_token_is_rejected(): void {
		$token = Token::sign( self::NOW - 1, self::RID, self::SECRET );
		$this->assertNull( Token::verify( $token, self::SECRET, self::NOW ) );
	}

	public function test_expiry_beyond_ttl_is_rejected(): void {
		$token = Token::sign( self::NOW + Token::TTL + 1, self::RID, self::SECRET );
		$this->assertNull( Token::verify( $token, self::SECRET, self::NOW ) );
	}

	public function test_wrong_secret_is_rejected(): void {
		$token = Token::sign( self::NOW + 60, self::RID, self::SECRET );
		$this->assertNull( Token::verify( $token, strrev( self::SECRET ), self::NOW ) );
	}

	public function test_empty_secret_never_verifies(): void {
		$token = Token::sign( self::NOW + 60, self::RID, '' );
		$this->assertNull( Token::verify( $token, '', self::NOW ) );
	}

	/**
	 * @dataProvider tampered
	 */
	public function test_tampered_or_malformed_tokens_are_rejected( string $token ): void {
		$this->assertNull( Token::verify( $token, self::SECRET, self::NOW ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function tampered(): array {
		$good  = Token::sign( self::NOW + 60, self::RID, self::SECRET );
		$parts = explode( '.', $good );
		return array(
			'empty'            => array( '' ),
			'garbage'          => array( 'not-a-token' ),
			'changed rid'      => array( 'v1.' . $parts[1] . '.' . str_repeat( 'f', 32 ) . '.' . $parts[3] ),
			'changed expiry'   => array( 'v1.' . ( self::NOW + 61 ) . '.' . $parts[2] . '.' . $parts[3] ),
			'truncated sig'    => array( substr( $good, 0, -1 ) ),
			'upper-case hex'   => array( strtoupper( $good ) ),
			'other version'    => array( 'v2' . substr( $good, 2 ) ),
			'trailing newline' => array( $good . "\n" ),
			'oversized'        => array( $good . str_repeat( 'a', 300 ) ),
		);
	}
}
