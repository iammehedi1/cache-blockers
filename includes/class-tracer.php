<?php
/**
 * Diagnostic tracer. Runs only on a request that carries a valid one-time token.
 *
 * Two attribution methods:
 *
 * 1. Exact. nocache_headers() and wp_get_nocache_headers() pass through the `nocache_headers`
 *    filter, and LiteSpeed Cache exposes the `litespeed_control_set_nocache` action. A callback
 *    on each captures debug_backtrace(), and the first frame outside WordPress core is the caller.
 *
 * 2. Inferred. header(), setcookie(), session_start() and define() have no hook. The tracer
 *    snapshots headers_list(), session_status(), DONOTCACHEPAGE and the status code at checkpoints
 *    and reports the window in which a change appeared:
 *    - at the start of every hook (the `all` hook),
 *    - after every callback: a sentinel callback is inserted after each original callback, so a
 *      change seen by a sentinel happened inside exactly one callback,
 *    - plugin load windows (`plugin_loaded`), theme functions.php, the template file,
 *      shortcode callbacks (`do_shortcode_tag`) and dynamic blocks (`render_block`).
 *
 * @package CacheBlockers
 */

namespace CacheBlockers;

defined( 'ABSPATH' ) || exit;

/**
 * Request tracer.
 */
final class Tracer {

	const TRACE_PREFIX    = 'cache_blockers_trace_';
	const SENTINEL_PREFIX = 'cache_blockers_sentinel:';
	const TRACE_TTL       = 600;

	/**
	 * Constants that tell page caches not to store the page.
	 *
	 * @var string[]
	 */
	const CONSTANTS = array( 'DONOTCACHEPAGE' );

	/**
	 * Running instance, if any.
	 *
	 * @var Tracer|null
	 */
	private static $instance = null;

	/**
	 * Request id.
	 *
	 * @var string
	 */
	private $rid;

	/**
	 * Start time.
	 *
	 * @var float
	 */
	private $t0;

	/**
	 * Path resolver.
	 *
	 * @var Components
	 */
	private $components;

	/**
	 * Last observed state.
	 *
	 * @var array{sig: string, headers: string[], session: bool, consts: string[], status: int}
	 */
	private $last;

	/**
	 * Checkpoint counter.
	 *
	 * @var int
	 */
	private $seq = 0;

	/**
	 * Last checkpoint per hook depth: depth => [hook, last callback key or null at hook start].
	 *
	 * @var array<int, array{0: string, 1: string|null}>
	 */
	private $depth_cp = array();

	/**
	 * Callback order per instrumented hook.
	 *
	 * @var array<string, array{first: string|null, next: array<string, string>, all: string[]}>
	 */
	private $order = array();

	/**
	 * Instrumented callback count per hook, used to detect added or removed callbacks.
	 *
	 * @var array<string, int>
	 */
	private $instrumented = array();

	/**
	 * Original callables by "hook\0key", resolved to names and files at the end.
	 *
	 * @var array<string, array{0: mixed, 1: int}>
	 */
	private $callables = array();

	/**
	 * Detected state changes.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $events = array();

	/**
	 * Exact calls captured with a backtrace.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $exact = array();

	/**
	 * Changes made to the wp_headers filter value, by callback.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $wp_headers_changes = array();

	/**
	 * Last seen wp_headers value.
	 *
	 * @var array<string, string>
	 */
	private $wp_headers_last = array();

	/**
	 * Plugin files that load after this plugin, in load order.
	 *
	 * @var string[]
	 */
	private $load_queue = array();

	/**
	 * Plugin file being included right now, during the plugin load phase.
	 *
	 * @var string|null
	 */
	private $loading = null;

	/**
	 * Plugin files that loaded before tracing started.
	 *
	 * @var string[]
	 */
	private $loaded_before = array();

	/**
	 * Top-level phase: plugins, core, theme, template, shutdown.
	 *
	 * @var string
	 */
	private $phase = 'plugins';

	/**
	 * Template file chosen by template_include.
	 *
	 * @var string
	 */
	private $template = '';

	/**
	 * Name of the last hook that started.
	 *
	 * @var string
	 */
	private $last_hook = '';

	/**
	 * Set once the trace is stored; later hooks are ignored.
	 *
	 * @var bool
	 */
	private $done = false;

	/**
	 * Counters for the report.
	 *
	 * @var array<string, int>
	 */
	private $stats = array(
		'hooks'     => 0,
		'sentinels' => 0,
		'callbacks' => 0,
	);

	/**
	 * Start tracing for a request id that Token::consume() accepted.
	 *
	 * @param string $rid Request id.
	 */
	public static function start( string $rid ): void {
		if ( null !== self::$instance ) {
			return;
		}
		self::$instance = new self( $rid );
		self::$instance->begin();
	}

	/**
	 * Whether this request is being traced.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return null !== self::$instance;
	}

	/**
	 * Constructor.
	 *
	 * @param string $rid Request id.
	 */
	private function __construct( string $rid ) {
		$this->rid        = $rid;
		$this->t0         = microtime( true );
		$this->components = Components::from_wordpress();
		$this->last       = array(
			'sig'     => '',
			'headers' => array(),
			'session' => false,
			'consts'  => array(),
			'status'  => 200,
		);
	}

	/**
	 * Register the trace hooks and take the first snapshot.
	 */
	private function begin(): void {
		$plugins = wp_get_active_and_valid_plugins();
		if ( is_multisite() ) {
			$plugins = array_merge( wp_get_active_network_plugins(), $plugins );
		}
		$plugins = array_values( $plugins );
		$self    = self::canonical_path( CACHE_BLOCKERS_FILE );
		$pos     = false;
		foreach ( $plugins as $i => $file ) {
			if ( self::canonical_path( (string) $file ) === $self ) {
				$pos = $i;
			}
		}
		if ( false !== $pos ) {
			$this->loaded_before = array_slice( $plugins, 0, $pos );
			$this->load_queue    = array_slice( $plugins, $pos + 1 );
		}
		$this->loading = $this->load_queue[0] ?? null;

		// Anything already set came from code that ran before this plugin loaded.
		$this->check( array( 'kind' => 'start' ) );

		add_action( 'all', array( $this, 'on_all' ), 10, 99 );
		add_filter( 'nocache_headers', array( $this, 'on_nocache' ), PHP_INT_MAX );
		add_action( 'litespeed_control_set_nocache', array( $this, 'on_litespeed_nocache' ), PHP_INT_MAX );
		add_filter( 'template_include', array( $this, 'on_template' ), PHP_INT_MAX );
		add_action( 'shutdown', array( $this, 'finish' ), PHP_INT_MAX );

		if ( get_option( 'cache_blockers_debug_header' ) ) {
			header_register_callback( array( $this, 'send_debug_header' ) );
		}
	}

	/**
	 * Current hook depth.
	 *
	 * @return int
	 */
	private static function depth(): int {
		return isset( $GLOBALS['wp_current_filter'] ) ? count( (array) $GLOBALS['wp_current_filter'] ) : 0;
	}

	/**
	 * The `all` hook: a checkpoint at the start of every hook, then instrument the hook's callbacks.
	 *
	 * @param string $hook    Hook name.
	 * @param mixed  ...$args Hook arguments.
	 */
	public function on_all( $hook, ...$args ): void {
		if ( $this->done ) {
			return;
		}
		$hook = (string) $hook;
		++$this->stats['hooks'];
		$depth = self::depth();

		$this->check(
			array(
				'kind'  => 'hook',
				'hook'  => $hook,
				'depth' => $depth,
				'args'  => $args,
			)
		);

		foreach ( array_keys( $this->depth_cp ) as $d ) {
			if ( $d > $depth ) {
				unset( $this->depth_cp[ $d ] );
			}
		}
		$this->depth_cp[ $depth ] = array( $hook, null );
		$this->last_hook          = $hook;

		switch ( $hook ) {
			case 'plugin_loaded':
			case 'network_plugin_loaded':
				$this->loading = $this->next_plugin( (string) ( $args[0] ?? '' ) );
				break;
			case 'plugins_loaded':
				$this->phase   = 'core';
				$this->loading = null;
				break;
			case 'setup_theme':
				$this->phase = 'theme';
				break;
			case 'after_setup_theme':
				$this->phase = 'core';
				break;
			case 'shutdown':
				$this->phase = 'shutdown';
				break;
			case 'wp_headers':
				$this->wp_headers_last = is_array( $args[0] ?? null ) ? $args[0] : array();
				break;
		}

		$this->instrument( $hook );
	}

	/**
	 * Plugin file that loads after the given one.
	 *
	 * @param string $file Plugin file that just loaded.
	 * @return string|null
	 */
	private function next_plugin( string $file ): ?string {
		$file = self::canonical_path( $file );
		if ( self::canonical_path( CACHE_BLOCKERS_FILE ) === $file ) {
			return $this->load_queue[0] ?? null;
		}
		foreach ( $this->load_queue as $i => $queued ) {
			if ( self::canonical_path( (string) $queued ) === $file ) {
				return $this->load_queue[ $i + 1 ] ?? null;
			}
		}
		return null;
	}

	/**
	 * Normalise a path and resolve symlinks when the path exists.
	 *
	 * @param string $path File path.
	 * @return string
	 */
	private static function canonical_path( string $path ): string {
		$real = realpath( $path );
		return wp_normalize_path( false !== $real ? $real : $path );
	}

	/**
	 * Insert a sentinel after every callback of a hook. Re-runs when callbacks were added or removed.
	 *
	 * @param string $hook Hook name.
	 */
	private function instrument( string $hook ): void {
		global $wp_filter;
		if ( 'all' === $hook || ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
			return;
		}
		$wp_hook = $wp_filter[ $hook ];
		$count   = 0;
		foreach ( $wp_hook->callbacks as $callbacks ) {
			$count += count( $callbacks );
		}
		if ( isset( $this->instrumented[ $hook ] ) && $this->instrumented[ $hook ] === $count ) {
			return;
		}

		$order = array(
			'first' => null,
			'next'  => array(),
			'all'   => array(),
		);
		$prev  = null;
		$total = 0;
		foreach ( $wp_hook->callbacks as $priority => $callbacks ) {
			$rebuilt = array();
			foreach ( $callbacks as $key => $callback ) {
				$key = (string) $key;
				if ( 0 === strpos( $key, self::SENTINEL_PREFIX ) ) {
					continue;
				}
				$rebuilt[ $key ] = $callback;
				if ( is_array( $callback['function'] ) && $callback['function'][0] === $this ) {
					continue;
				}
				if ( null === $prev ) {
					$order['first'] = $key;
				} else {
					$order['next'][ $prev ] = $key;
				}
				$order['all'][]                          = $key;
				$this->callables[ $hook . "\0" . $key ]  = array( $callback['function'], (int) $priority );
				$rebuilt[ self::SENTINEL_PREFIX . $key ] = array(
					'function'      => $this->sentinel( $hook, $key, $prev ),
					'accepted_args' => 1,
				);
				$prev                                    = $key;
				++$this->stats['callbacks'];
			}
			$wp_hook->callbacks[ $priority ] = $rebuilt;
			$total                          += count( $rebuilt );
		}
		$this->order[ $hook ]        = $order;
		$this->instrumented[ $hook ] = $total;
	}

	/**
	 * Build a sentinel callback. It returns its first argument unchanged, so it is safe on filters.
	 *
	 * @param string      $hook Hook name.
	 * @param string      $key  Key of the callback it follows.
	 * @param string|null $prev Key of the callback before that one.
	 * @return \Closure
	 */
	private function sentinel( string $hook, string $key, ?string $prev ): \Closure {
		return function ( $value = null ) use ( $hook, $key, $prev ) {
			$this->on_sentinel( $hook, $key, $prev, $value );
			return $value;
		};
	}

	/**
	 * Checkpoint after a callback.
	 *
	 * @param string      $hook  Hook name.
	 * @param string      $key   Callback key.
	 * @param string|null $prev  Previous callback key.
	 * @param mixed       $value Current filter value.
	 */
	private function on_sentinel( string $hook, string $key, ?string $prev, $value ): void {
		if ( $this->done ) {
			return;
		}
		++$this->stats['sentinels'];
		$depth = self::depth();
		$this->check(
			array(
				'kind'  => 'sentinel',
				'hook'  => $hook,
				'key'   => $key,
				'prev'  => $prev,
				'depth' => $depth,
			)
		);
		if ( 'wp_headers' === $hook && is_array( $value ) && $value !== $this->wp_headers_last ) {
			$changed = array();
			foreach ( $value as $name => $header_value ) {
				if ( ! isset( $this->wp_headers_last[ $name ] ) || $this->wp_headers_last[ $name ] !== $header_value ) {
					$changed[ (string) $name ] = is_scalar( $header_value ) ? self::redact_header_value( (string) $name, (string) $header_value ) : '';
				}
			}
			$this->wp_headers_changes[] = array(
				'seq'     => $this->seq,
				'ref'     => $hook . "\0" . $key,
				'changed' => $changed,
			);
			$this->wp_headers_last      = $value;
		}
		$this->depth_cp[ $depth ] = array( $hook, $key );
	}

	/**
	 * Compare current state with the last checkpoint and record what changed in between.
	 *
	 * @param array<string, mixed> $cp Checkpoint that ends the window.
	 */
	private function check( array $cp ): void {
		++$this->seq;
		$headers = headers_list();
		$sig     = implode( "\n", $headers );
		$session = PHP_SESSION_ACTIVE === session_status();
		$status  = (int) http_response_code();
		$consts  = array();
		foreach ( self::CONSTANTS as $constant ) {
			if ( defined( $constant ) && constant( $constant ) ) {
				$consts[] = $constant;
			}
		}
		if ( $sig === $this->last['sig'] && $session === $this->last['session'] && $consts === $this->last['consts'] && $status === $this->last['status'] ) {
			return;
		}

		$added_removed = self::header_diff( $this->last['headers'], $headers );
		$added         = $added_removed[0];
		$removed       = $added_removed[1];
		$changes       = array();
		foreach ( $added as $line ) {
			$changes[] = array(
				'kind' => 'header',
				'line' => self::redact( $line ),
			);
		}
		foreach ( $removed as $line ) {
			$changes[] = array(
				'kind' => 'header-removed',
				'line' => self::redact( $line ),
			);
		}
		if ( $session && ! $this->last['session'] ) {
			$changes[] = array(
				'kind' => 'session',
				'name' => session_name(),
			);
		}
		foreach ( array_diff( $consts, $this->last['consts'] ) as $constant ) {
			$changes[] = array(
				'kind' => 'constant',
				'name' => $constant,
			);
		}
		if ( $status !== $this->last['status'] ) {
			$changes[] = array(
				'kind'   => 'status',
				'status' => $status,
			);
		}
		if ( ! $changes ) {
			$this->last = array(
				'sig'     => $sig,
				'headers' => $headers,
				'session' => $session,
				'consts'  => $consts,
				'status'  => $status,
			);
			return;
		}

		$this->events[] = array(
			'seq'     => $this->seq,
			'changes' => $changes,
			'window'  => $this->window( $cp ),
		);
		$this->last     = array(
			'sig'     => $sig,
			'headers' => $headers,
			'session' => $session,
			'consts'  => $consts,
			'status'  => $status,
		);
	}

	/**
	 * Added and removed header lines, counting duplicate lines individually.
	 *
	 * @param string[] $before Previous header lines.
	 * @param string[] $after  Current header lines.
	 * @return array{0: string[], 1: string[]}
	 */
	private static function header_diff( array $before, array $after ): array {
		$added     = array();
		$remaining = array_count_values( $before );
		foreach ( $after as $line ) {
			$line = (string) $line;
			if ( ! empty( $remaining[ $line ] ) ) {
				--$remaining[ $line ];
			} else {
				$added[] = $line;
			}
		}
		$removed   = array();
		$remaining = array_count_values( $after );
		foreach ( $before as $line ) {
			$line = (string) $line;
			if ( ! empty( $remaining[ $line ] ) ) {
				--$remaining[ $line ];
			} else {
				$removed[] = $line;
			}
		}
		return array( $added, $removed );
	}

	/**
	 * Describe the code that ran between the previous checkpoint and this one.
	 *
	 * @param array<string, mixed> $cp Checkpoint that ends the window.
	 * @return array<string, mixed>
	 */
	private function window( array $cp ): array {
		if ( 'start' === $cp['kind'] ) {
			return array( 'basis' => 'pre-trace' );
		}
		if ( 'end' === $cp['kind'] ) {
			return array(
				'basis' => 'end',
				'after' => $this->last_hook,
			);
		}

		if ( 'sentinel' === $cp['kind'] ) {
			$last = $this->depth_cp[ $cp['depth'] ] ?? null;
			if ( null !== $last && $last[0] === $cp['hook'] && $last[1] === $cp['prev'] ) {
				return array(
					'basis' => 'callback',
					'hook'  => $cp['hook'],
					'refs'  => array( $cp['hook'] . "\0" . $cp['key'] ),
				);
			}
			return $this->hook_window( $cp['hook'] );
		}

		// Start of a hook: the code ran in the parent context.
		$hook = $cp['hook'];
		$args = $cp['args'];
		if ( 'do_shortcode_tag' === $hook && isset( $args[1] ) && is_string( $args[1] ) ) {
			return array(
				'basis'     => 'shortcode',
				'shortcode' => $args[1],
			);
		}
		if ( 'render_block' === $hook && isset( $args[1]['blockName'] ) && is_string( $args[1]['blockName'] ) ) {
			return array(
				'basis' => 'block',
				'block' => $args[1]['blockName'],
			);
		}
		$parent = $cp['depth'] - 1;
		if ( $parent >= 1 ) {
			$last = $this->depth_cp[ $parent ] ?? null;
			if ( null === $last ) {
				return array(
					'basis' => 'unknown',
					'after' => $this->last_hook,
				);
			}
			$order   = $this->order[ $last[0] ] ?? null;
			$running = null;
			if ( null !== $order ) {
				$running = null === $last[1] ? $order['first'] : ( $order['next'][ $last[1] ] ?? null );
			}
			if ( null !== $running ) {
				return array(
					'basis' => 'callback',
					'hook'  => $last[0],
					'refs'  => array( $last[0] . "\0" . $running ),
				);
			}
			return $this->hook_window( $last[0] );
		}

		// Top level: no hook is running. Use the load phase.
		if ( 'plugins' === $this->phase && null !== $this->loading ) {
			return array(
				'basis' => 'load',
				'file'  => $this->loading,
			);
		}
		if ( 'theme' === $this->phase ) {
			return array( 'basis' => 'theme-setup' );
		}
		if ( 'template' === $this->phase && '' !== $this->template ) {
			return array(
				'basis' => 'template',
				'file'  => $this->template,
			);
		}
		return array(
			'basis' => 'core',
			'after' => $this->last_hook,
		);
	}

	/**
	 * Fallback window: any callback of the hook could be responsible.
	 *
	 * @param string $hook Hook name.
	 * @return array<string, mixed>
	 */
	private function hook_window( string $hook ): array {
		$refs = array();
		foreach ( $this->order[ $hook ]['all'] ?? array() as $key ) {
			$refs[] = $hook . "\0" . $key;
		}
		return array(
			'basis' => 'hook',
			'hook'  => $hook,
			'refs'  => $refs,
		);
	}

	/**
	 * Exact capture: nocache_headers() and wp_get_nocache_headers().
	 *
	 * @param mixed $headers Filtered no-cache headers.
	 * @return mixed Unchanged.
	 */
	public function on_nocache( $headers ) {
		$this->exact[] = array(
			'kind'    => 'nocache_headers',
			'seq'     => $this->seq,
			'headers' => is_array( $headers ) ? array_map( 'strval', array_filter( $headers, 'is_scalar' ) ) : array(),
			'frames'  => $this->frames(),
		);
		return $headers;
	}

	/**
	 * Exact capture: LiteSpeed Cache's no-cache API.
	 *
	 * @param mixed $reason Reason passed by the caller.
	 */
	public function on_litespeed_nocache( $reason = '' ): void {
		$this->exact[] = array(
			'kind'   => 'litespeed_nocache',
			'seq'    => $this->seq,
			'reason' => is_scalar( $reason ) ? substr( (string) $reason, 0, 200 ) : '',
			'frames' => $this->frames(),
		);
	}

	/**
	 * Record the template and switch to the template phase.
	 *
	 * @param mixed $template Template path.
	 * @return mixed Unchanged.
	 */
	public function on_template( $template ) {
		$this->template = is_string( $template ) ? $template : '';
		$this->phase    = 'template';
		return $template;
	}

	/**
	 * Compact backtrace without arguments.
	 *
	 * @return array<int, array{file: string, line: int, call: string}>
	 */
	private function frames(): array {
		$frames = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the backtrace is the product of this diagnostic.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ) as $frame ) {
			if ( ! isset( $frame['file'] ) ) {
				continue;
			}
			$frames[] = array(
				'file' => (string) $frame['file'],
				'line' => (int) ( $frame['line'] ?? 0 ),
				'call' => ( isset( $frame['class'] ) ? $frame['class'] . ( $frame['type'] ?? '::' ) : '' ) . $frame['function'] . '()',
			);
		}
		return $frames;
	}

	/**
	 * Hide cookie values; keep the cookie name and attributes.
	 *
	 * @param string $line Header line.
	 * @return string
	 */
	public static function redact( string $line ): string {
		if ( 0 === stripos( $line, 'set-cookie:' ) ) {
			$colon = strpos( $line, ':' );
			$rest  = false === $colon ? '' : substr( $line, $colon + 1 );
			$semi  = strpos( $rest, ';' );
			$head  = false === $semi ? $rest : substr( $rest, 0, $semi );
			if ( false !== strpos( $head, '=' ) ) {
				return (string) preg_replace( '/^(set-cookie:\s*[^=;]*=)[^;]*/i', '$1<redacted>', $line );
			}
			return (string) preg_replace( '/^(set-cookie:\s*)[\s\S]*/i', '$1<redacted>', $line );
		}
		return $line;
	}

	/**
	 * Hide a Set-Cookie header value when it is handled as a name/value pair.
	 *
	 * @param string $name  Header name.
	 * @param string $value Header value.
	 * @return string
	 */
	private static function redact_header_value( string $name, string $value ): string {
		if ( 0 !== strcasecmp( $name, 'set-cookie' ) ) {
			return $value;
		}
		$line  = self::redact( $name . ': ' . $value );
		$colon = strpos( $line, ':' );
		return false === $colon ? $value : trim( substr( $line, $colon + 1 ) );
	}

	/**
	 * Cookie name from a Set-Cookie header line.
	 *
	 * @param string $line Header line.
	 * @return string
	 */
	private static function cookie_name_from_header( string $line ): string {
		$colon = strpos( $line, ':' );
		$rest  = trim( false === $colon ? $line : substr( $line, $colon + 1 ) );
		$semi  = strpos( $rest, ';' );
		$head  = false === $semi ? $rest : substr( $rest, 0, $semi );
		$equal = strpos( $head, '=' );
		return false === $equal ? '' : trim( substr( $head, 0, $equal ) );
	}

	/**
	 * Optional debug header, sent just before the headers go out. Only on traced requests.
	 */
	public function send_debug_header(): void {
		$parts = array();
		foreach ( headers_list() as $line ) {
			if ( 0 === stripos( $line, 'set-cookie:' ) ) {
				$name = self::cookie_name_from_header( $line );
				if ( '' !== $name ) {
					$parts[] = 'cookie:' . $name;
				}
			} elseif ( 0 === stripos( $line, 'cache-control:' ) && preg_match( '/no-store|no-cache|private|max-age=0/i', $line, $m ) ) {
				$parts[] = 'cache-control:' . strtolower( $m[0] );
			}
		}
		if ( PHP_SESSION_ACTIVE === session_status() ) {
			$parts[] = 'session';
		}
		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
			$parts[] = 'donotcachepage';
		}
		$value = 'v1; rid=' . $this->rid . '; blockers=' . ( $parts ? implode( ',', array_unique( $parts ) ) : 'none' );
		header( 'X-Cache-Blockers: ' . $value . '; sig=' . substr( hash_hmac( 'sha256', $value, Token::secret() ), 0, 16 ) );
	}

	/**
	 * Final checkpoint, resolution of callbacks to components, and storage of the trace.
	 */
	public function finish(): void {
		$this->check( array( 'kind' => 'end' ) );
		$this->done = true;
		remove_action( 'all', array( $this, 'on_all' ), 10 );

		$events = array();
		foreach ( $this->events as $event ) {
			$event['attribution'] = $this->resolve_window( $event['window'] );
			unset( $event['window'] );
			$events[] = $event;
		}

		$exact = array();
		foreach ( $this->exact as $call ) {
			$call['caller'] = $this->caller( $call['frames'] );
			$call['frames'] = $this->relative_frames( $call['frames'] );
			$exact[]        = $call;
		}

		$wp_headers = array();
		foreach ( $this->wp_headers_changes as $change ) {
			$change['callback'] = $this->describe_ref( $change['ref'] );
			unset( $change['ref'] );
			$wp_headers[] = $change;
		}

		$final = array();
		foreach ( headers_list() as $line ) {
			$final[] = self::redact( $line );
		}

		$trace = array(
			'schema'      => 1,
			'rid'         => $this->rid,
			'duration_ms' => (int) round( ( microtime( true ) - $this->t0 ) * 1000 ),
			'stats'       => $this->stats,
			'final'       => array(
				'headers'   => $final,
				'status'    => (int) http_response_code(),
				'session'   => PHP_SESSION_ACTIVE === session_status(),
				'constants' => $this->last['consts'],
			),
			'context'     => array(
				'logged_in'   => is_user_logged_in(),
				'admin_bar'   => is_admin_bar_showing(),
				'is_404'      => function_exists( 'is_404' ) && is_404(),
				'template'    => '' !== $this->template ? $this->components->resolve( $this->template ) : null,
				'theme'       => get_stylesheet(),
				'wp_version'  => get_bloginfo( 'version' ),
				'php_version' => PHP_VERSION,
			),
			'events'      => $events,
			'exact'       => $exact,
			'wp_headers'  => $wp_headers,
		);

		set_transient( self::TRACE_PREFIX . $this->rid, $trace, self::TRACE_TTL );
	}

	/**
	 * Turn a window into candidates with names, files and components.
	 *
	 * @param array<string, mixed> $window Window.
	 * @return array<string, mixed>
	 */
	private function resolve_window( array $window ): array {
		$out = array(
			'basis'      => $window['basis'],
			'candidates' => array(),
		);
		if ( isset( $window['hook'] ) ) {
			$out['hook'] = $window['hook'];
		}
		if ( isset( $window['after'] ) ) {
			$out['after'] = $window['after'];
		}
		switch ( $window['basis'] ) {
			case 'callback':
			case 'hook':
				foreach ( $window['refs'] as $ref ) {
					$out['candidates'][] = $this->describe_ref( $ref );
				}
				break;
			case 'load':
			case 'template':
				$out['candidates'][] = array(
					'name'      => 'load' === $window['basis'] ? 'main plugin file' : 'template file',
					'component' => $this->components->resolve( $window['file'] ),
				);
				break;
			case 'theme-setup':
				foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $dir ) {
					$out['candidates'][] = array(
						'name'      => 'functions.php',
						'component' => $this->components->resolve( $dir . '/functions.php' ),
					);
				}
				break;
			case 'shortcode':
				$out['shortcode'] = $window['shortcode'];
				$tags             = $GLOBALS['shortcode_tags'] ?? array();
				if ( isset( $tags[ $window['shortcode'] ] ) ) {
					$out['candidates'][] = $this->describe_callable( $tags[ $window['shortcode'] ] );
				}
				break;
			case 'block':
				$out['block'] = $window['block'];
				$type         = \WP_Block_Type_Registry::get_instance()->get_registered( $window['block'] );
				if ( $type && null !== $type->render_callback ) {
					$out['candidates'][] = $this->describe_callable( $type->render_callback );
				}
				break;
			case 'pre-trace':
				foreach ( wp_get_mu_plugins() as $file ) {
					$out['candidates'][] = array(
						'name'      => 'mu-plugin',
						'component' => $this->components->resolve( $file ),
					);
				}
				foreach ( $this->loaded_before as $file ) {
					$out['candidates'][] = array(
						'name'      => 'main plugin file',
						'component' => $this->components->resolve( $file ),
					);
				}
				foreach ( array( 'advanced-cache.php', 'object-cache.php', 'db.php' ) as $dropin ) {
					if ( file_exists( WP_CONTENT_DIR . '/' . $dropin ) ) {
						$out['candidates'][] = array(
							'name'      => 'drop-in',
							'component' => $this->components->resolve( WP_CONTENT_DIR . '/' . $dropin ),
						);
					}
				}
				$out['candidates'][] = array(
					'name'      => 'wp-config.php or PHP/server configuration',
					'component' => array(
						'type' => 'config',
						'slug' => 'wp-config',
						'file' => 'wp-config.php',
					),
				);
				break;
			default:
				$out['candidates'][] = array(
					'name'      => 'WordPress core',
					'component' => array(
						'type' => 'core',
						'slug' => 'wordpress',
						'file' => '',
					),
				);
		}
		return $out;
	}

	/**
	 * Describe a stored callback reference.
	 *
	 * @param string $ref "hook\0key".
	 * @return array<string, mixed>
	 */
	private function describe_ref( string $ref ): array {
		if ( ! isset( $this->callables[ $ref ] ) ) {
			return array(
				'name'      => 'unknown callback',
				'component' => array(
					'type' => 'unknown',
					'slug' => '',
					'file' => '',
				),
			);
		}
		$desc             = $this->describe_callable( $this->callables[ $ref ][0] );
		$desc['priority'] = $this->callables[ $ref ][1];
		return $desc;
	}

	/**
	 * Describe a callable with its component.
	 *
	 * @param mixed $callback Callable.
	 * @return array<string, mixed>
	 */
	private function describe_callable( $callback ): array {
		$info = Components::describe_callable( $callback );
		return array(
			'name'      => $info['name'],
			'component' => '' !== $info['file'] ? $this->components->resolve( $info['file'] ) : array(
				'type' => 'core',
				'slug' => 'php',
				'file' => '',
			),
			'line'      => $info['line'],
		);
	}

	/**
	 * First frame outside core and this plugin: the code that asked for no-cache headers.
	 *
	 * @param array<int, array{file: string, line: int, call: string}> $frames Frames, innermost first.
	 * @return array<string, mixed>
	 */
	private function caller( array $frames ): array {
		foreach ( $frames as $i => $frame ) {
			$component = $this->components->resolve( $frame['file'] );
			// Files outside the WordPress tree (server routers, auto_prepend files) own nothing here.
			if ( in_array( $component['type'], array( 'core', 'self', 'unknown' ), true ) ) {
				continue;
			}
			return array(
				'component' => $component,
				'line'      => $frame['line'],
				'calls'     => $frame['call'],
				'inside'    => isset( $frames[ $i + 1 ] ) ? $frames[ $i + 1 ]['call'] : '',
			);
		}
		// Only core frames: WordPress itself asked (404 pages, logged-in users, feeds of private content).
		$core_calls = array();
		foreach ( $frames as $frame ) {
			if ( 'self' !== $this->components->resolve( $frame['file'] )['type'] ) {
				$core_calls[] = $frame['call'];
			}
		}
		return array(
			'component' => array(
				'type' => 'core',
				'slug' => 'wordpress',
				'file' => '',
			),
			'line'      => 0,
			'calls'     => $core_calls[0] ?? '',
			'inside'    => $core_calls[1] ?? '',
		);
	}

	/**
	 * Frames with paths relative to the site root.
	 *
	 * @param array<int, array{file: string, line: int, call: string}> $frames Frames.
	 * @return array<int, array{file: string, line: int, call: string}>
	 */
	private function relative_frames( array $frames ): array {
		$out = array();
		foreach ( array_slice( $frames, 0, 16 ) as $frame ) {
			$frame['file'] = $this->components->relative( $frame['file'] );
			$out[]         = $frame;
		}
		return $out;
	}
}
