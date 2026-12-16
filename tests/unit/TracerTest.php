<?php
/**
 * Tracer internals: plugin load order and redaction.
 *
 * @package CacheBlockers
 */

use CacheBlockers\Tracer;
use PHPUnit\Framework\TestCase;

/**
 * Tracer tests.
 */
final class TracerTest extends TestCase {

	/**
	 * Invoke a private method on a Tracer instance built without its constructor.
	 *
	 * @param string               $method    Method.
	 * @param array<string, mixed> $props     Property values.
	 * @param mixed                ...$args   Method arguments.
	 * @return mixed
	 */
	private function invoke( string $method, array $props, ...$args ) {
		$reflection = new ReflectionClass( Tracer::class );
		$instance   = $reflection->newInstanceWithoutConstructor();
		foreach ( $props as $name => $value ) {
			$property = new ReflectionProperty( Tracer::class, $name );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $instance, $value );
		}
		$call = new ReflectionMethod( Tracer::class, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$call->setAccessible( true );
		}
		return $call->invoke( $instance, ...$args );
	}

	/**
	 * Call a private static method.
	 *
	 * @param string $method Method.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function invoke_static( string $method, ...$args ) {
		$call = new ReflectionMethod( Tracer::class, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$call->setAccessible( true );
		}
		return $call->invoke( null, ...$args );
	}

	public function test_next_plugin_after_cache_blockers_is_the_first_queued_plugin(): void {
		$queue = array( '/tmp/cb-first.php', '/tmp/cb-second.php' );
		$this->assertSame(
			'/tmp/cb-first.php',
			$this->invoke( 'next_plugin', array( 'load_queue' => $queue ), CACHE_BLOCKERS_FILE )
		);
		$this->assertSame(
			'/tmp/cb-second.php',
			$this->invoke( 'next_plugin', array( 'load_queue' => $queue ), '/tmp/cb-first.php' )
		);
		$this->assertNull( $this->invoke( 'next_plugin', array( 'load_queue' => $queue ), '/tmp/cb-second.php' ) );
	}

	public function test_next_plugin_matches_a_symlinked_plugin_path(): void {
		$base = sys_get_temp_dir() . '/cb-tracer-' . getmypid();
		@mkdir( $base . '/real', 0777, true );
		file_put_contents( $base . '/real/plugin.php', '<?php' );
		@symlink( $base . '/real', $base . '/link' );

		$queue = array( $base . '/link/plugin.php', '/tmp/cb-second.php' );
		try {
			$this->assertSame(
				'/tmp/cb-second.php',
				$this->invoke(
					'next_plugin',
					array( 'load_queue' => $queue ),
					$base . '/real/plugin.php'
				)
			);
		} finally {
			@unlink( $base . '/link' );
			@unlink( $base . '/real/plugin.php' );
			@rmdir( $base . '/real' );
			@rmdir( $base );
		}
	}

	public function test_wp_headers_change_redacts_set_cookie_values(): void {
		$tracer = ( new ReflectionClass( Tracer::class ) )->newInstanceWithoutConstructor();
		$last   = array(
			'sig'     => '',
			'headers' => array(),
			'session' => false,
			'consts'  => array(),
			'status'  => (int) http_response_code(),
		);
		$props  = array(
			'done'               => false,
			'stats'              => array(
				'hooks'     => 0,
				'sentinels' => 0,
				'callbacks' => 0,
			),
			'seq'                => 0,
			'last'               => $last,
			'depth_cp'           => array(),
			'events'             => array(),
			'wp_headers_last'    => array( 'Content-Type' => 'text/html; charset=UTF-8' ),
			'wp_headers_changes' => array(),
		);
		foreach ( $props as $name => $value ) {
			$property = new ReflectionProperty( Tracer::class, $name );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $tracer, $value );
		}
		$call = new ReflectionMethod( Tracer::class, 'on_sentinel' );
		if ( PHP_VERSION_ID < 80100 ) {
			$call->setAccessible( true );
		}
		$call->invoke(
			$tracer,
			'wp_headers',
			'key',
			null,
			array(
				'Content-Type' => 'text/html; charset=UTF-8',
				'Set-Cookie'   => 'a b=secret-value; Path=/',
				'X-New'        => '1',
			)
		);

		$changes_property = new ReflectionProperty( Tracer::class, 'wp_headers_changes' );
		if ( PHP_VERSION_ID < 80100 ) {
			$changes_property->setAccessible( true );
		}
		$changes = $changes_property->getValue( $tracer );
		$this->assertSame( 'a b=<redacted>; Path=/', $changes[0]['changed']['Set-Cookie'] );
		$this->assertSame( '1', $changes[0]['changed']['X-New'] );
		$this->assertStringNotContainsString( 'secret-value', (string) json_encode( $changes ) );
		$this->assertSame( '<redacted>', $this->invoke_static( 'redact_header_value', 'Set-Cookie', 'garbage; secret-value=x' ) );
	}

	public function test_header_diff_counts_duplicate_lines(): void {
		$this->assertSame(
			array( array( 'Set-Cookie: a=<redacted>' ), array() ),
			$this->invoke_static( 'header_diff', array( 'Set-Cookie: a=<redacted>' ), array( 'Set-Cookie: a=<redacted>', 'Set-Cookie: a=<redacted>' ) )
		);
		$this->assertSame(
			array( array(), array( 'Set-Cookie: a=<redacted>' ) ),
			$this->invoke_static( 'header_diff', array( 'Set-Cookie: a=<redacted>', 'Set-Cookie: a=<redacted>' ), array( 'Set-Cookie: a=<redacted>' ) )
		);
	}

	public function test_debug_cookie_name_handles_malformed_headers(): void {
		$this->assertSame( 'PHPSESSID', $this->invoke_static( 'cookie_name_from_header', 'Set-Cookie: PHPSESSID=secret; path=/' ) );
		$this->assertSame( '', $this->invoke_static( 'cookie_name_from_header', 'Set-Cookie: =secret; path=/' ) );
		$this->assertSame( '', $this->invoke_static( 'cookie_name_from_header', 'Set-Cookie: garbage-secret' ) );
		$this->assertSame( '', $this->invoke_static( 'cookie_name_from_header', 'Set-Cookie: garbage; secret-value=x' ) );
		$this->assertSame( 'name', $this->invoke_static( 'cookie_name_from_header', 'set-cookie:name=secret' ) );
	}
}
