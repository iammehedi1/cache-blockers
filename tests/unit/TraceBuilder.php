<?php
/**
 * Builds traces in the shape Tracer::finish() stores, for analyzer tests.
 *
 * @package CacheBlockers
 */

namespace CacheBlockers\Tests;

/**
 * Fluent trace builder.
 */
final class TraceBuilder {

	/**
	 * Trace.
	 *
	 * @var array<string, mixed>
	 */
	private $trace;

	/**
	 * Sequence counter.
	 *
	 * @var int
	 */
	private $seq = 1;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->trace = array(
			'schema'      => 1,
			'rid'         => str_repeat( 'a', 32 ),
			'duration_ms' => 40,
			'stats'       => array(
				'hooks'     => 1200,
				'sentinels' => 900,
				'callbacks' => 950,
			),
			'final'       => array(
				'headers'   => array( 'Content-Type: text/html; charset=UTF-8' ),
				'status'    => 200,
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
				'php_version' => '8.3.0',
			),
			'events'      => array(),
			'exact'       => array(),
			'wp_headers'  => array(),
		);
	}

	/**
	 * Component array.
	 *
	 * @param string $type Type.
	 * @param string $slug Slug.
	 * @param string $file File.
	 * @return array<string, string>
	 */
	public static function component( string $type, string $slug, string $file = '' ): array {
		return array(
			'type' => $type,
			'slug' => $slug,
			'file' => $file,
		);
	}

	/**
	 * Callback candidate.
	 *
	 * @param string $name Callback name.
	 * @param string $type Component type.
	 * @param string $slug Component slug.
	 * @return array<string, mixed>
	 */
	public static function candidate( string $name, string $type, string $slug ): array {
		return array(
			'name'      => $name,
			'component' => self::component( $type, $slug, $type . 's/' . $slug . '/' . $slug . '.php' ),
			'line'      => 12,
			'priority'  => 10,
		);
	}

	/**
	 * Add a change event; headers also go into the final list.
	 *
	 * @param array<int, array<string, mixed>> $changes     Changes.
	 * @param string                           $basis       Window basis.
	 * @param array<int, array<string, mixed>> $candidates  Candidates.
	 * @param string|null                      $hook        Hook.
	 * @return self
	 */
	public function event( array $changes, string $basis, array $candidates, ?string $hook = 'init' ): self {
		foreach ( $changes as $change ) {
			if ( 'header' === $change['kind'] ) {
				$name                              = strtolower( strtok( $change['line'], ':' ) );
				$this->trace['final']['headers'] = array_values(
					array_filter(
						$this->trace['final']['headers'],
						static function ( $line ) use ( $name ) {
							return 'set-cookie' === $name || strtolower( strtok( $line, ':' ) ) !== $name;
						}
					)
				);
				$this->trace['final']['headers'][] = $change['line'];
			}
			if ( 'session' === $change['kind'] ) {
				$this->trace['final']['session'] = true;
			}
			if ( 'constant' === $change['kind'] ) {
				$this->trace['final']['constants'][] = $change['name'];
			}
			if ( 'status' === $change['kind'] ) {
				$this->trace['final']['status'] = $change['status'];
			}
		}
		$attribution = array(
			'basis'      => $basis,
			'candidates' => $candidates,
		);
		if ( null !== $hook ) {
			$attribution['hook'] = $hook;
		}
		$this->seq                += 3;
		$this->trace['events'][] = array(
			'seq'         => $this->seq,
			'changes'     => $changes,
			'attribution' => $attribution,
		);
		return $this;
	}

	/**
	 * Add an exact nocache_headers() call that happens just before the next event.
	 *
	 * @param array<string, mixed> $caller_component Component of the caller.
	 * @param string               $inside           Enclosing function.
	 * @return self
	 */
	public function nocache_call( array $caller_component, string $inside = 'Fixture_Nocache::send()' ): self {
		$this->trace['exact'][] = array(
			'kind'    => 'nocache_headers',
			'seq'     => $this->seq + 1,
			'headers' => array(
				'Expires'       => 'Wed, 11 Jan 1984 05:00:00 GMT',
				'Cache-Control' => 'no-cache, must-revalidate, max-age=0, no-store, private',
			),
			'frames'  => array(
				array(
					'file' => $caller_component['file'],
					'line' => 21,
					'call' => 'nocache_headers()',
				),
			),
			'caller'  => array(
				'component' => $caller_component,
				'line'      => 21,
				'calls'     => 'nocache_headers()',
				'inside'    => $inside,
			),
		);
		return $this;
	}

	/**
	 * Add a wp_headers filter change just before the next event.
	 *
	 * @param array<string, string> $changed  Changed headers.
	 * @param array<string, mixed>  $callback Callback candidate.
	 * @return self
	 */
	public function wp_headers( array $changed, array $callback ): self {
		$this->trace['wp_headers'][] = array(
			'seq'      => $this->seq + 1,
			'changed'  => $changed,
			'callback' => $callback,
		);
		return $this;
	}

	/**
	 * Set a context value.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return self
	 */
	public function context( string $key, $value ): self {
		$this->trace['context'][ $key ] = $value;
		return $this;
	}

	/**
	 * Final trace.
	 *
	 * @return array<string, mixed>
	 */
	public function build(): array {
		return $this->trace;
	}

	/**
	 * Response headers derived from the final PHP headers.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public function response_headers(): array {
		$out = array();
		foreach ( $this->trace['final']['headers'] as $line ) {
			$parts = explode( ':', $line, 2 );
			$out[] = array( trim( $parts[0] ), trim( $parts[1] ) );
		}
		return $out;
	}
}
