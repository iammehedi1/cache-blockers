<?php
/**
 * Turns an HTTP response and a request trace into findings with attribution and remedies.
 *
 * Pure: no WordPress calls. The same input always gives the same report, so it is golden-tested.
 *
 * @package CacheBlockers
 */

namespace CacheBlockers;

defined( 'ABSPATH' ) || exit;

/**
 * Report builder.
 */
final class Analyzer {

	const SCHEMA = 1;

	/**
	 * Knowledge base entries.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $kb;

	/**
	 * Display names keyed by "type:slug".
	 *
	 * @var array<string, string>
	 */
	private $names;

	/**
	 * Trace being analysed.
	 *
	 * @var array<string, mixed>|null
	 */
	private $trace = null;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed>  $kb    Decoded knowledge-base.json.
	 * @param array<string, string> $names Display names keyed by "type:slug".
	 */
	public function __construct( array $kb, array $names = array() ) {
		$this->kb    = isset( $kb['entries'] ) && is_array( $kb['entries'] ) ? $kb['entries'] : array();
		$this->names = $names;
	}

	/**
	 * Load the bundled knowledge base.
	 *
	 * @return array<string, mixed>
	 */
	public static function load_kb(): array {
		$json = file_get_contents( dirname( __DIR__ ) . '/data/knowledge-base.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local bundled file.
		$kb   = is_string( $json ) ? json_decode( $json, true ) : null;
		return is_array( $kb ) ? $kb : array( 'entries' => array() );
	}

	/**
	 * Build the report.
	 *
	 * @param string                    $url      Checked URL.
	 * @param array<string, mixed>      $response status (int), headers (list of [name, value]), ms (int), error (string|null).
	 * @param array<string, mixed>|null $trace    Trace stored by the tracer, or null.
	 * @param array<string, mixed>      $meta     Extra fields copied to the report.
	 * @return array<string, mixed>
	 */
	public function analyze( string $url, array $response, ?array $trace, array $meta = array() ): array {
		$this->trace        = $trace;
		$this->linked_exact = array();
		$findings           = array();
		$resp               = array();
		foreach ( (array) ( $response['headers'] ?? array() ) as $pair ) {
			$resp[] = array( (string) $pair[0], self::redact_value( (string) $pair[0], (string) $pair[1] ) );
		}
		$php = array();
		if ( $trace ) {
			foreach ( (array) $trace['final']['headers'] as $line ) {
				$line  = self::redact_header_line( (string) $line );
				$parts = explode( ':', $line, 2 );
				if ( 2 === count( $parts ) ) {
					$php[] = array( trim( $parts[0] ), trim( $parts[1] ) );
				}
			}
		}

		if ( ! empty( $response['error'] ) ) {
			$findings[] = array(
				'id'       => 'fetch-error',
				'type'     => 'error',
				'severity' => 'blocker',
				'subject'  => 'request',
				'title'    => 'The check could not fetch the page',
				'detail'   => (string) $response['error'],
				'evidence' => array(),
				'seen_in'  => array(),
			);
			return $this->report( $url, $response, $resp, $findings, $meta );
		}

		if ( null === $trace ) {
			$hit = self::cache_hit( $resp );
			if ( null !== $hit ) {
				$findings[] = array(
					'id'       => 'served-from-cache',
					'type'     => 'cache-hit',
					'severity' => 'info',
					'subject'  => $hit[0],
					'title'    => 'Served from a cache: WordPress did not run',
					'detail'   => 'The response came from a cache layer, so this URL is cacheable for anonymous visitors. Re-run with cache busting to trace what WordPress itself sends.',
					'evidence' => array( $hit[0] . ': ' . $hit[1] ),
					'seen_in'  => array( 'response' ),
				);
			} else {
				$findings[] = array(
					'id'       => 'no-trace',
					'type'     => 'no-trace',
					'severity' => 'warning',
					'subject'  => 'trace',
					'title'    => 'WordPress did not record a trace for this request',
					'detail'   => 'The diagnostic request did not reach this plugin. The URL may belong to another site, a firewall may strip the X-Cache-Blockers-Token header, or a cache served the page without a cache status header. Findings below come from the response headers only.',
					'evidence' => array(),
					'seen_in'  => array(),
				);
			}
		}

		$findings = array_merge(
			$findings,
			$this->cookies( $resp, $php ),
			$this->cache_control( $resp, $php ),
			$this->vary( $resp, $php ),
			$this->surrogate( $resp, $php ),
			$this->trace_only(),
			$this->status( (int) ( $response['status'] ?? 0 ) )
		);

		return $this->report( $url, $response, $resp, $findings, $meta );
	}

	/**
	 * Assemble the report envelope.
	 *
	 * @param string                               $url      URL.
	 * @param array<string, mixed>                 $response Response.
	 * @param array<int, array{0:string,1:string}> $resp Response headers (redacted).
	 * @param array<int, array<string, mixed>>     $findings Findings.
	 * @param array<string, mixed>                 $meta     Meta.
	 * @return array<string, mixed>
	 */
	private function report( string $url, array $response, array $resp, array $findings, array $meta ): array {
		$rank = array(
			'blocker' => 0,
			'warning' => 1,
			'info'    => 2,
		);
		usort(
			$findings,
			static function ( $a, $b ) use ( $rank ) {
				return $rank[ $a['severity'] ] <=> $rank[ $b['severity'] ];
			}
		);
		$counts = array(
			'blocker' => 0,
			'warning' => 0,
			'info'    => 0,
		);
		foreach ( $findings as $i => $finding ) {
			++$counts[ $finding['severity'] ];
			if ( isset( $finding['kb_id'] ) ) {
				$findings[ $i ]['kb'] = $this->kb_entry( (string) $finding['kb_id'] );
				unset( $findings[ $i ]['kb_id'] );
			}
		}
		$ids = array_column( $findings, 'id' );
		if ( in_array( 'fetch-error', $ids, true ) ) {
			$verdict = 'error';
		} elseif ( $counts['blocker'] > 0 ) {
			$verdict = 'blocked';
		} elseif ( in_array( 'served-from-cache', $ids, true ) ) {
			$verdict = 'cached';
		} elseif ( $counts['warning'] > 0 ) {
			$verdict = 'warnings';
		} else {
			$verdict = 'cacheable';
		}
		$trace = $this->trace;
		return array_merge(
			array(
				'schema'   => self::SCHEMA,
				'url'      => $url,
				'verdict'  => $verdict,
				'counts'   => $counts,
				'response' => array(
					'status'  => (int) ( $response['status'] ?? 0 ),
					'ms'      => (int) ( $response['ms'] ?? 0 ),
					'headers' => $resp,
				),
				'trace'    => $trace ? array(
					'captured'    => true,
					'duration_ms' => $trace['duration_ms'],
					'stats'       => $trace['stats'],
					'context'     => $trace['context'],
					'php_headers' => array_map(
						static function ( $line ) {
							return self::redact_header_line( (string) $line );
						},
						(array) $trace['final']['headers']
					),
				) : array( 'captured' => false ),
				'findings' => $findings,
			),
			$meta
		);
	}

	/**
	 * Set-Cookie findings.
	 *
	 * @param array<int, array{0:string,1:string}> $resp Response headers.
	 * @param array<int, array{0:string,1:string}> $php  PHP headers.
	 * @return array<int, array<string, mixed>>
	 */
	private function cookies( array $resp, array $php ): array {
		$names = array();
		foreach ( array(
			'response' => $resp,
			'php'      => $php,
		) as $where => $list ) {
			foreach ( self::values( $list, 'set-cookie' ) as $value ) {
				$name = self::cookie_name( $value );
				if ( '' === $name ) {
					continue;
				}
				$names[ $name ]['seen'][ $where ] = true;
				$names[ $name ]['line']           = 'Set-Cookie: ' . self::redact_value( 'set-cookie', $value );
			}
		}
		$session_event = $this->first_event( 'session' );
		$out           = array();
		foreach ( $names as $name => $info ) {
			$name    = (string) $name;
			$event   = $this->first_event_with_header( 'set-cookie: ' . strtolower( $name ) . '=' );
			$seen    = array_keys( $info['seen'] );
			$kb      = $this->match_kb( 'cookie', $name );
			$session = $session_event && null !== $event && $event['seq'] === $session_event['seq'];
			if ( $event ) {
				$attribution = $this->from_event( $event );
			} elseif ( $this->trace ) {
				$attribution = self::server_attribution( 'The cookie is in the response but PHP never sent it: a web server module, load balancer or CDN added it.' );
			} else {
				$attribution = self::unknown_attribution();
			}
			$out[] = array(
				'id'          => 'cookie:' . $name,
				'type'        => 'cookie',
				'severity'    => in_array( 'response', $seen, true ) ? 'blocker' : 'warning',
				'subject'     => $name,
				'title'       => $session ? 'PHP session cookie ' . $name : 'Set-Cookie: ' . $name,
				'detail'      => in_array( 'response', $seen, true )
					? 'The response sets a cookie, so shared caches will not store it.'
					: 'PHP sent this cookie but it is missing from the response the check received; something between PHP and the client removed it.',
				'evidence'    => array( $info['line'] ),
				'seen_in'     => $seen,
				'attribution' => $attribution,
				'kb_id'       => $session && 'unknown-cookie' === $kb ? 'php-session' : $kb,
			);
		}
		return $out;
	}

	/**
	 * Cache-Control, Expires and Pragma findings.
	 *
	 * @param array<int, array{0:string,1:string}> $resp Response headers.
	 * @param array<int, array{0:string,1:string}> $php  PHP headers.
	 * @return array<int, array<string, mixed>>
	 */
	private function cache_control( array $resp, array $php ): array {
		$out      = array();
		$cc_resp  = implode( ', ', self::values( $resp, 'cache-control' ) );
		$cc_php   = implode( ', ', self::values( $php, 'cache-control' ) );
		$cc       = '' !== $cc_resp ? $cc_resp : $cc_php;
		$where    = '' !== $cc_resp ? 'response' : 'php';
		$bad      = self::blocking_directives( $cc );
		$evidence = array();
		foreach ( array( 'expires', 'pragma' ) as $extra ) {
			foreach ( self::values( '' !== $cc_resp ? $resp : $php, $extra ) as $value ) {
				$evidence[] = ucfirst( $extra ) . ': ' . $value;
			}
		}

		if ( $bad ) {
			$seen = array();
			if ( '' !== $cc_resp ) {
				$seen[] = 'response';
			}
			if ( '' !== $cc_php ) {
				$seen[] = 'php';
			}
			$out[] = array(
				'id'          => 'cache-control',
				'type'        => 'cache-control',
				'severity'    => 'response' === $where ? 'blocker' : 'warning',
				'subject'     => implode( ', ', $bad ),
				'title'       => 'Cache-Control: ' . implode( ', ', $bad ),
				'detail'      => $this->cache_control_detail( $cc_resp, $cc_php ),
				'evidence'    => array_merge( array( 'Cache-Control: ' . $cc ), $evidence ),
				'seen_in'     => $seen,
				'attribution' => $this->header_attribution( 'cache-control', $cc_php ),
				'kb_id'       => 'cache-control-nocache',
			);
		} elseif ( ! self::has_lifetime( $cc ) ) {
			// No Cache-Control lifetime: a past Expires makes the response stale on arrival.
			$from_response = '' !== $cc_resp || (bool) self::values( $resp, 'expires' );
			$source        = $from_response ? $resp : $php;
			$expires       = self::values( $source, 'expires' );
			$past          = null;
			foreach ( $expires as $expire_value ) {
				$ts = strtotime( $expire_value );
				if ( false !== $ts && $ts < time() ) {
					$past = $expire_value;
					break;
				}
			}
			if ( null !== $past ) {
				$out[] = array(
					'id'          => 'expires',
					'type'        => 'expires',
					'severity'    => $from_response ? 'blocker' : 'warning',
					'subject'     => $past,
					'title'       => 'Expires is in the past',
					'detail'      => 'No Cache-Control lifetime and an Expires date in the past: caches treat the response as already stale.',
					'evidence'    => array( 'Expires: ' . $past ),
					'seen_in'     => array( $from_response ? 'response' : 'php' ),
					'attribution' => $this->header_attribution( 'expires', implode( ', ', self::values( $php, 'expires' ) ) ),
					'kb_id'       => 'expires-past',
				);
			}
		}
		return $out;
	}

	/**
	 * Explain where the Cache-Control value came from.
	 *
	 * @param string $resp Response value.
	 * @param string $php  PHP value.
	 * @return string
	 */
	private function cache_control_detail( string $resp, string $php ): string {
		if ( null === $this->trace || '' === $resp || $resp === $php ) {
			return 'Shared caches will not store this response.';
		}
		if ( '' === $php ) {
			return 'PHP sent no Cache-Control; the web server, proxy or CDN added this value.';
		}
		return 'PHP sent "' . $php . '" and the response carries "' . $resp . '"; a layer after PHP changed it.';
	}

	/**
	 * Vary findings.
	 *
	 * @param array<int, array{0:string,1:string}> $resp Response headers.
	 * @param array<int, array{0:string,1:string}> $php  PHP headers.
	 * @return array<int, array<string, mixed>>
	 */
	private function vary( array $resp, array $php ): array {
		$values = self::values( $resp, 'vary' );
		$where  = 'response';
		if ( ! $values ) {
			$values = self::values( $php, 'vary' );
			$where  = 'php';
		}
		$tokens = array();
		foreach ( $values as $value ) {
			foreach ( explode( ',', $value ) as $token ) {
				$token = strtolower( trim( $token ) );
				if ( in_array( $token, array( 'cookie', 'user-agent', '*' ), true ) ) {
					$tokens[] = $token;
				}
			}
		}
		if ( ! $tokens ) {
			return array();
		}
		$tokens = array_values( array_unique( $tokens ) );
		return array(
			array(
				'id'          => 'vary',
				'type'        => 'vary',
				'severity'    => in_array( '*', $tokens, true ) ? 'blocker' : 'warning',
				'subject'     => implode( ', ', $tokens ),
				'title'       => 'Vary: ' . implode( ', ', $tokens ),
				'detail'      => 'Caches that honour Vary keep one copy per distinct value of these request headers, so most requests miss.',
				'evidence'    => array( 'Vary: ' . implode( ', ', $values ) ),
				'seen_in'     => array( $where ),
				'attribution' => $this->header_attribution( 'vary', implode( ', ', self::values( $php, 'vary' ) ) ),
				'kb_id'       => 'vary-fragmenting',
			),
		);
	}

	/**
	 * X-Accel-Expires, Surrogate-Control and X-LiteSpeed-Cache-Control.
	 *
	 * @param array<int, array{0:string,1:string}> $resp Response headers.
	 * @param array<int, array{0:string,1:string}> $php  PHP headers.
	 * @return array<int, array<string, mixed>>
	 */
	private function surrogate( array $resp, array $php ): array {
		$out    = array();
		$checks = array(
			'x-accel-expires'           => '/^\s*0\s*$/',
			'surrogate-control'         => '/(?:^|[,;])\s*no-store(?:\s*(?:=|,|;|$))|(?:^|[,;])\s*max-age\s*=\s*"?0+"?(?:\s*(?:,|;|$))/i',
			'x-litespeed-cache-control' => '/(?:^|[,;])\s*no-cache(?:\s*(?:=|,|;|$))/i',
		);
		foreach ( $checks as $name => $pattern ) {
			$resp_values   = self::values( $resp, $name );
			$php_values    = self::values( $php, $name );
			$source_values = $resp_values ? $resp_values : $php_values;
			$where         = $resp_values ? 'response' : 'php';
			$value         = null;
			foreach ( $source_values as $candidate ) {
				if ( preg_match( $pattern, $candidate ) ) {
					$value = $candidate;
					break;
				}
			}
			if ( null === $value ) {
				continue;
			}
			$php_value = 'php' === $where ? (string) $value : '';
			if ( 'response' === $where ) {
				foreach ( $php_values as $candidate ) {
					if ( self::normalize_header_value( $candidate ) === self::normalize_header_value( (string) $value ) ) {
						$php_value = $candidate;
						break;
					}
				}
			}
			$out[] = array(
				'id'          => 'header:' . $name,
				'type'        => 'surrogate',
				'severity'    => 'blocker',
				'subject'     => $name,
				'title'       => self::canonical( $name ) . ': ' . $value,
				'detail'      => 'A cache-specific header tells that cache layer not to store the response.',
				'evidence'    => array( self::canonical( $name ) . ': ' . $value ),
				'seen_in'     => array( $where ),
				'attribution' => $this->header_attribution( $name, $php_value ),
				'kb_id'       => 'surrogate-nocache',
			);
		}
		return $out;
	}

	/**
	 * Findings only the trace can see: sessions, constants, LiteSpeed API, logged-in state,
	 * and no-cache calls whose headers were later replaced.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function trace_only(): array {
		$trace = $this->trace;
		if ( null === $trace ) {
			return array();
		}
		$out = array();

		$session = $this->first_event( 'session' );
		if ( $session || ! empty( $trace['final']['session'] ) ) {
			$name  = '';
			$event = $session;
			if ( $session ) {
				foreach ( $session['changes'] as $change ) {
					if ( 'session' === $change['kind'] ) {
						$name = (string) $change['name'];
					}
				}
			}
			$out[] = array(
				'id'          => 'session',
				'type'        => 'session',
				'severity'    => 'blocker',
				'subject'     => '' !== $name ? $name : 'session',
				'title'       => 'PHP session started (session_start)',
				'detail'      => 'A PHP session was active when the request ended. session_start() sends a session cookie and no-cache headers, and serialises the visitor\'s requests.',
				'evidence'    => array( 'session_status() = PHP_SESSION_ACTIVE at shutdown' . ( '' !== $name ? ', session_name() = ' . $name : '' ) ),
				'seen_in'     => array( 'php' ),
				'attribution' => $event ? $this->from_event( $event ) : self::unknown_attribution(),
				'kb_id'       => 'session-started',
			);
		}

		foreach ( (array) $trace['final']['constants'] as $constant ) {
			$event = $this->first_event( 'constant', (string) $constant );
			$out[] = array(
				'id'          => 'constant:' . $constant,
				'type'        => 'constant',
				'severity'    => 'blocker',
				'subject'     => $constant,
				'title'       => $constant . ' is defined',
				'detail'      => 'WordPress page cache plugins skip this page. HTTP caches do not see the constant.',
				'evidence'    => array( 'defined( \'' . $constant . '\' ) && ' . $constant . ' === true at shutdown' ),
				'seen_in'     => array( 'php' ),
				'attribution' => $event ? $this->from_event( $event ) : self::unknown_attribution(),
				'kb_id'       => $this->match_kb( 'constant', (string) $constant ),
			);
		}

		foreach ( array_values( (array) $trace['exact'] ) as $i => $call ) {
			if ( 'litespeed_nocache' !== $call['kind'] ) {
				continue;
			}
			$out[] = array(
				'id'          => 'litespeed-nocache:' . $i,
				'type'        => 'litespeed',
				'severity'    => 'blocker',
				'subject'     => 'litespeed_control_set_nocache',
				'title'       => 'LiteSpeed no-cache API called',
				'detail'      => '' !== $call['reason'] ? 'Reason given by the caller: ' . $call['reason'] : 'The caller gave no reason.',
				'evidence'    => array( 'do_action( \'litespeed_control_set_nocache\' )' ),
				'seen_in'     => array( 'php' ),
				'attribution' => $this->from_exact( $call ),
				'kb_id'       => 'litespeed-nocache-api',
			);
		}

		// nocache_headers() calls that the final Cache-Control no longer reflects.
		$linked = $this->linked_exact;
		foreach ( array_values( (array) $trace['exact'] ) as $i => $call ) {
			if ( 'nocache_headers' !== $call['kind'] || isset( $linked[ $i ] ) ) {
				continue;
			}
			$out[] = array(
				'id'          => 'nocache-unused:' . $i,
				'type'        => 'nocache-call',
				'severity'    => 'info',
				'subject'     => 'nocache_headers',
				'title'       => 'No-cache headers requested but not in the final response',
				'detail'      => 'Code asked WordPress for no-cache headers, but the final Cache-Control does not carry them: they were replaced later or only read, not sent.',
				'evidence'    => array( 'wp_get_nocache_headers() / nocache_headers()' ),
				'seen_in'     => array( 'php' ),
				'attribution' => $this->from_exact( $call ),
			);
		}

		if ( ! empty( $trace['context']['logged_in'] ) ) {
			$out[] = array(
				'id'       => 'logged-in',
				'type'     => 'context',
				'severity' => 'warning',
				'subject'  => 'is_user_logged_in',
				'title'    => 'The check ran as a logged-in user',
				'detail'   => 'Results describe a logged-in request, not an anonymous visitor.',
				'evidence' => array( 'is_user_logged_in() = true' ),
				'seen_in'  => array( 'php' ),
				'kb_id'    => 'logged-in-trace',
			);
		}
		return $out;
	}

	/**
	 * Status code finding.
	 *
	 * @param int $status HTTP status.
	 * @return array<int, array<string, mixed>>
	 */
	private function status( int $status ): array {
		if ( $status < 400 ) {
			return array();
		}
		$event = $this->first_event( 'status' );
		return array(
			array(
				'id'          => 'status',
				'type'        => 'status',
				'severity'    => $status >= 500 ? 'blocker' : 'warning',
				'subject'     => (string) $status,
				'title'       => 'HTTP ' . $status,
				'detail'      => 'Page caches store 200 responses by default; this status is not cached or is cached briefly.',
				'evidence'    => array( 'HTTP status ' . $status ),
				'seen_in'     => array( 'response' ),
				'attribution' => $event ? $this->from_event( $event ) : self::unknown_attribution(),
				'kb_id'       => 'status-not-cacheable',
			),
		);
	}

	/**
	 * Indexes of exact calls already linked to a finding.
	 *
	 * @var array<int, bool>
	 */
	private $linked_exact = array();

	/**
	 * Attribution for a header that PHP sent: exact if a nocache_headers() call produced it,
	 * inferred from the wp_headers filter or the change window otherwise.
	 *
	 * @param string $name      Lower-case header name.
	 * @param string $php_value Value PHP sent ('' if PHP did not send it).
	 * @return array<string, mixed>
	 */
	private function header_attribution( string $name, string $php_value ): array {
		if ( null === $this->trace ) {
			return self::unknown_attribution();
		}
		if ( '' === $php_value ) {
			return self::server_attribution( 'PHP did not send this header; the web server, a proxy or the CDN added it.' );
		}
		$event = $this->last_event_with_header( $name . ': ' . strtolower( $php_value ) );
		if ( null === $event ) {
			return self::unknown_attribution();
		}
		$canonical = self::canonical( $name );
		$exact     = null;
		foreach ( array_values( (array) $this->trace['exact'] ) as $i => $call ) {
			if ( 'nocache_headers' === $call['kind'] && $call['seq'] < $event['seq'] && isset( $call['headers'][ $canonical ] ) && 0 === strcasecmp( (string) $call['headers'][ $canonical ], $php_value ) ) {
				$exact = $i;
			}
		}
		if ( null !== $exact ) {
			$this->linked_exact[ $exact ] = true;
			return $this->from_exact( array_values( (array) $this->trace['exact'] )[ $exact ] );
		}
		$filtered = null;
		foreach ( (array) $this->trace['wp_headers'] as $change ) {
			foreach ( $change['changed'] as $header => $value ) {
				if ( $change['seq'] < $event['seq'] && 0 === strcasecmp( (string) $header, $canonical ) && 0 === strcasecmp( (string) $value, $php_value ) ) {
					$filtered = $change;
				}
			}
		}
		if ( null !== $filtered ) {
			return $this->finish_attribution(
				array(
					'confidence' => 'inferred',
					'basis'      => 'wp_headers',
					'hook'       => 'wp_headers',
					'candidates' => array( $filtered['callback'] ),
				)
			);
		}
		$attribution = $this->from_event( $event );
		foreach ( $event['changes'] as $change ) {
			if ( 'session' === $change['kind'] ) {
				$attribution['via'] = 'session_start() with session.cache_limiter';
			}
		}
		return $attribution;
	}

	/**
	 * Attribution from a change window.
	 *
	 * @param array<string, mixed> $event Trace event.
	 * @return array<string, mixed>
	 */
	private function from_event( array $event ): array {
		$a = $event['attribution'];
		return $this->finish_attribution(
			array_merge(
				$a,
				array( 'confidence' => 'inferred' )
			)
		);
	}

	/**
	 * Attribution from a backtrace.
	 *
	 * @param array<string, mixed> $call Exact call.
	 * @return array<string, mixed>
	 */
	private function from_exact( array $call ): array {
		$caller = $call['caller'];
		return $this->finish_attribution(
			array(
				'confidence' => 'exact',
				'basis'      => 'backtrace',
				'candidates' => array(
					array(
						'name'      => '' !== $caller['inside'] ? $caller['inside'] : $caller['calls'],
						'component' => $caller['component'],
						'line'      => $caller['line'],
					),
				),
				'call_site'  => array(
					'file'   => $caller['component']['file'],
					'line'   => $caller['line'],
					'calls'  => $caller['calls'],
					'inside' => $caller['inside'],
				),
				'frames'     => $call['frames'],
			)
		);
	}

	/**
	 * Add display names and pick the responsible component.
	 *
	 * @param array<string, mixed> $a Attribution.
	 * @return array<string, mixed>
	 */
	private function finish_attribution( array $a ): array {
		$distinct = array();
		$core     = null;
		foreach ( $a['candidates'] as $i => $candidate ) {
			$component                          = $this->named( $candidate['component'] );
			$a['candidates'][ $i ]['component'] = $component;
			if ( in_array( $component['type'], array( 'core', 'self' ), true ) ) {
				$core = $component;
				continue;
			}
			$distinct[ $component['type'] . ':' . $component['slug'] ] = $component;
		}
		// Rank non-core candidates first; core callbacks rarely send cache headers.
		usort(
			$a['candidates'],
			static function ( $x, $y ) {
				return (int) ( 'core' === $x['component']['type'] ) - (int) ( 'core' === $y['component']['type'] );
			}
		);
		if ( 1 === count( $distinct ) ) {
			$a['component'] = array_values( $distinct )[0];
		} elseif ( 0 === count( $distinct ) && null !== $core ) {
			$a['component'] = $core;
		} else {
			$a['component'] = null;
		}
		$a['single'] = 1 === count( $a['candidates'] );
		return $a;
	}

	/**
	 * Add a display name to a component.
	 *
	 * @param array<string, mixed> $component Component.
	 * @return array<string, mixed>
	 */
	private function named( array $component ): array {
		$key               = $component['type'] . ':' . $component['slug'];
		$component['name'] = $this->names[ $key ] ?? ( 'core' === $component['type'] ? 'WordPress core' : (string) $component['slug'] );
		return $component;
	}

	/**
	 * Attribution when there is no trace.
	 *
	 * @return array<string, mixed>
	 */
	private static function unknown_attribution(): array {
		return array(
			'confidence' => 'unknown',
			'basis'      => 'response-only',
			'candidates' => array(),
			'component'  => null,
			'single'     => false,
		);
	}

	/**
	 * Attribution for something added after PHP.
	 *
	 * @param string $note Explanation.
	 * @return array<string, mixed>
	 */
	private static function server_attribution( string $note ): array {
		return array(
			'confidence' => 'inferred',
			'basis'      => 'server',
			'note'       => $note,
			'candidates' => array(),
			'component'  => array(
				'type' => 'server',
				'slug' => 'server',
				'file' => '',
				'name' => 'Web server, proxy or CDN',
			),
			'single'     => true,
		);
	}

	/**
	 * First trace event with a change of the given kind.
	 *
	 * @param string      $kind Change kind.
	 * @param string|null $name Optional name to match.
	 * @return array<string, mixed>|null
	 */
	private function first_event( string $kind, ?string $name = null ): ?array {
		foreach ( (array) ( $this->trace['events'] ?? array() ) as $event ) {
			foreach ( $event['changes'] as $change ) {
				if ( $kind === $change['kind'] && ( null === $name || ( isset( $change['name'] ) && $change['name'] === $name ) ) ) {
					return $event;
				}
			}
		}
		return null;
	}

	/**
	 * First event that added a header line starting with the prefix (case-insensitive).
	 *
	 * @param string $prefix Lower-case prefix.
	 * @return array<string, mixed>|null
	 */
	private function first_event_with_header( string $prefix ): ?array {
		$prefix = self::normalize_header_line( $prefix );
		foreach ( (array) ( $this->trace['events'] ?? array() ) as $event ) {
			foreach ( $event['changes'] as $change ) {
				if ( 'header' === $change['kind'] && 0 === strpos( self::normalize_header_line( (string) $change['line'] ), $prefix ) ) {
					return $event;
				}
			}
		}
		return null;
	}

	/**
	 * Last event that added exactly this header line (case-insensitive).
	 *
	 * @param string $line Lower-case "name: value".
	 * @return array<string, mixed>|null
	 */
	private function last_event_with_header( string $line ): ?array {
		$line  = self::normalize_header_line( $line );
		$found = null;
		foreach ( (array) ( $this->trace['events'] ?? array() ) as $event ) {
			foreach ( $event['changes'] as $change ) {
				if ( 'header' === $change['kind'] && self::normalize_header_line( (string) $change['line'] ) === $line ) {
					$found = $event;
				}
			}
		}
		return $found;
	}

	/**
	 * Lower-case a header line and normalise the whitespace after its colon.
	 *
	 * @param string $line Header line.
	 * @return string
	 */
	private static function normalize_header_line( string $line ): string {
		return strtolower( (string) preg_replace( '/^([^:]+):\s*/', '$1: ', $line, 1 ) );
	}

	/**
	 * Normalise a header value for comparison: case, surrounding whitespace and
	 * whitespace around directive separators.
	 *
	 * @param string $value Header value.
	 * @return string
	 */
	private static function normalize_header_value( string $value ): string {
		$value = strtolower( trim( $value ) );
		$value = (string) preg_replace( '/\s+/', ' ', $value );
		return (string) preg_replace( '/\s*([;,=])\s*/', '$1', $value );
	}

	/**
	 * Match a knowledge base entry.
	 *
	 * @param string $kind Entry kind.
	 * @param string $name Cookie, header or constant name.
	 * @return string Entry id.
	 */
	public function match_kb( string $kind, string $name ): string {
		foreach ( $this->kb as $entry ) {
			if ( $kind !== $entry['kind'] ) {
				continue;
			}
			foreach ( $entry['match'] as $rule ) {
				list( $type, $value ) = explode( ':', $rule, 2 );
				if ( ( 'exact' === $type && 0 === strcasecmp( $name, $value ) ) || ( 'prefix' === $type && 0 === stripos( $name, $value ) ) ) {
					return (string) $entry['id'];
				}
			}
		}
		return 'cookie' === $kind ? 'unknown-cookie' : '';
	}

	/**
	 * Knowledge base entry by id.
	 *
	 * @param string $id Entry id.
	 * @return array<string, mixed>|null
	 */
	private function kb_entry( string $id ): ?array {
		foreach ( $this->kb as $entry ) {
			if ( $id === $entry['id'] ) {
				unset( $entry['match'], $entry['kind'] );
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Values of a header (case-insensitive).
	 *
	 * @param array<int, array{0:string,1:string}> $headers Headers.
	 * @param string                               $name    Lower-case name.
	 * @return string[]
	 */
	public static function values( array $headers, string $name ): array {
		$out = array();
		foreach ( $headers as $pair ) {
			if ( 0 === strcasecmp( $pair[0], $name ) ) {
				$out[] = $pair[1];
			}
		}
		return $out;
	}

	/**
	 * Directives that stop a shared cache from storing the response.
	 *
	 * @param string $value Cache-Control value.
	 * @return string[]
	 */
	public static function blocking_directives( string $value ): array {
		$d   = self::parse_cache_control( $value );
		$bad = array();
		foreach ( array( 'private', 'no-store', 'no-cache' ) as $flag ) {
			if ( array_key_exists( $flag, $d ) ) {
				$bad[] = $flag;
			}
		}
		$s_maxage = isset( $d['s-maxage'] ) ? self::delta_seconds( $d['s-maxage'] ) : null;
		if ( null !== $s_maxage ) {
			if ( 0 === $s_maxage ) {
				$bad[] = 's-maxage=0';
			}
		} else {
			$max_age = isset( $d['max-age'] ) ? self::delta_seconds( $d['max-age'] ) : null;
			if ( 0 === $max_age ) {
				$bad[] = 'max-age=0';
			}
		}
		return $bad;
	}

	/**
	 * Parse a non-negative integer directive value.
	 *
	 * @param string|null $value Raw directive value.
	 * @return int|null Seconds, or null when missing or not a non-negative integer.
	 */
	private static function delta_seconds( ?string $value ): ?int {
		if ( null === $value || ! preg_match( '/^\d+$/', $value ) ) {
			return null;
		}
		return (int) $value;
	}

	/**
	 * Whether Cache-Control gives a positive lifetime.
	 *
	 * @param string $value Cache-Control value.
	 * @return bool
	 */
	private static function has_lifetime( string $value ): bool {
		$d        = self::parse_cache_control( $value );
		$s_maxage = isset( $d['s-maxage'] ) ? self::delta_seconds( $d['s-maxage'] ) : null;
		$max_age  = isset( $d['max-age'] ) ? self::delta_seconds( $d['max-age'] ) : null;
		return ( null !== $s_maxage && $s_maxage > 0 ) || ( null !== $max_age && $max_age > 0 );
	}

	/**
	 * Parse Cache-Control into directive => value (null for flags).
	 *
	 * Commas inside quoted directive values do not split directives.
	 *
	 * @param string $value Header value.
	 * @return array<string, string|null>
	 */
	public static function parse_cache_control( string $value ): array {
		$out     = array();
		$parts   = array();
		$current = '';
		$quoted  = false;
		$length  = strlen( $value );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $value[ $i ];
			if ( $quoted && '\\' === $char && $i + 1 < $length ) {
				$current .= $char . $value[ $i + 1 ];
				++$i;
				continue;
			}
			if ( '"' === $char ) {
				$quoted   = ! $quoted;
				$current .= $char;
				continue;
			}
			if ( ',' === $char && ! $quoted ) {
				$parts[] = $current;
				$current = '';
				continue;
			}
			$current .= $char;
		}
		$parts[] = $current;
		foreach ( $parts as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			$kv                                  = explode( '=', $part, 2 );
			$out[ strtolower( trim( $kv[0] ) ) ] = isset( $kv[1] ) ? trim( $kv[1], " \t\"" ) : null;
		}
		return $out;
	}

	/**
	 * Cookie name from a Set-Cookie value.
	 *
	 * @param string $value Set-Cookie value.
	 * @return string
	 */
	public static function cookie_name( string $value ): string {
		$pos = strpos( $value, '=' );
		return false === $pos ? '' : trim( substr( $value, 0, $pos ) );
	}

	/**
	 * Hide cookie values.
	 *
	 * @param string $name  Header name.
	 * @param string $value Header value.
	 * @return string
	 */
	public static function redact_value( string $name, string $value ): string {
		if ( 0 === strcasecmp( $name, 'set-cookie' ) ) {
			$semi = strpos( $value, ';' );
			$head = false === $semi ? $value : substr( $value, 0, $semi );
			if ( false !== strpos( $head, '=' ) ) {
				return (string) preg_replace( '/^(\s*[^=;]*=)[^;]*/', '$1<redacted>', $value );
			}
			return (string) preg_replace( '/^(\s*)[\s\S]*/', '$1<redacted>', $value );
		}
		return $value;
	}

	/**
	 * Hide cookie values in a full header line.
	 *
	 * @param string $line Header line.
	 * @return string
	 */
	private static function redact_header_line( string $line ): string {
		$parts = explode( ':', $line, 2 );
		if ( 2 !== count( $parts ) ) {
			return $line;
		}
		$name     = trim( $parts[0] );
		$raw      = trim( $parts[1] );
		$redacted = self::redact_value( $name, $raw );
		if ( $redacted === $raw ) {
			return $line;
		}
		$lead = preg_match( '/^\s*/', $parts[1], $match ) ? $match[0] : '';
		return $parts[0] . ':' . $lead . $redacted;
	}

	/**
	 * Detect a cache hit from common cache status headers.
	 *
	 * @param array<int, array{0:string,1:string}> $headers Response headers.
	 * @return array{0:string,1:string}|null
	 */
	public static function cache_hit( array $headers ): ?array {
		foreach ( array( 'cf-cache-status', 'x-cache', 'x-cache-status', 'x-litespeed-cache', 'x-proxy-cache', 'x-fastcgi-cache', 'x-nginx-cache', 'x-varnish-cache' ) as $name ) {
			foreach ( self::values( $headers, $name ) as $value ) {
				if ( preg_match( '/\bhit\b/i', $value ) ) {
					return array( self::canonical( $name ), $value );
				}
			}
		}
		return null;
	}

	/**
	 * Canonical header capitalisation.
	 *
	 * @param string $name Header name.
	 * @return string
	 */
	public static function canonical( string $name ): string {
		$special = array(
			'x-litespeed-cache-control' => 'X-LiteSpeed-Cache-Control',
			'x-litespeed-cache'         => 'X-LiteSpeed-Cache',
			'cf-cache-status'           => 'CF-Cache-Status',
		);
		if ( isset( $special[ strtolower( $name ) ] ) ) {
			return $special[ strtolower( $name ) ];
		}
		return implode( '-', array_map( 'ucfirst', explode( '-', strtolower( $name ) ) ) );
	}
}
