<?php
/**
 * Maps a PHP file path to the WordPress component that owns it.
 *
 * @package CacheBlockers
 */

namespace CacheBlockers;

defined( 'ABSPATH' ) || exit;

/**
 * Path to component resolver. Pure apart from from_wordpress(), so it is unit tested with fake roots.
 */
final class Components {

	/**
	 * Ordered list of [ prefix, type ] pairs, longest prefix first.
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private $roots = array();

	/**
	 * Site root used to make paths relative.
	 *
	 * @var string
	 */
	private $abspath;

	/**
	 * Constructor.
	 *
	 * @param string                       $abspath WordPress root.
	 * @param array<string, array<string>> $roots   Map of component type to directories.
	 */
	public function __construct( string $abspath, array $roots ) {
		$this->abspath = self::normalize( $abspath );
		foreach ( $roots as $type => $dirs ) {
			foreach ( $dirs as $dir ) {
				foreach ( array_unique( array( self::normalize( $dir ), self::normalize( (string) realpath( $dir ) ) ) ) as $prefix ) {
					if ( '/' !== $prefix ) {
						$this->roots[] = array( $prefix, $type );
					}
				}
			}
		}
		usort(
			$this->roots,
			static function ( $a, $b ) {
				return strlen( $b[0] ) - strlen( $a[0] );
			}
		);
	}

	/**
	 * Build a resolver from the running WordPress install.
	 *
	 * @return self
	 */
	public static function from_wordpress(): self {
		$themes = array();
		foreach ( (array) $GLOBALS['wp_theme_directories'] as $dir ) {
			$themes[] = (string) $dir;
		}
		return new self(
			ABSPATH,
			array(
				'self'      => array( CACHE_BLOCKERS_DIR ),
				'plugin'    => array( WP_PLUGIN_DIR ),
				'mu-plugin' => array( WPMU_PLUGIN_DIR ),
				'theme'     => $themes,
				'core'      => array( ABSPATH . WPINC, ABSPATH . 'wp-admin' ),
				'content'   => array( WP_CONTENT_DIR ),
			)
		);
	}

	/**
	 * Normalize a directory path: forward slashes, trailing slash.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function normalize( string $path ): string {
		return rtrim( str_replace( '\\', '/', $path ), '/' ) . '/';
	}

	/**
	 * Resolve a file to its component.
	 *
	 * @param string $file Absolute file path.
	 * @return array{type: string, slug: string, file: string}
	 */
	public function resolve( string $file ): array {
		$file = str_replace( '\\', '/', $file );
		foreach ( $this->roots as $root ) {
			list( $prefix, $type ) = $root;
			if ( 0 !== strpos( $file, $prefix ) ) {
				continue;
			}
			$rest  = substr( $file, strlen( $prefix ) );
			$first = explode( '/', $rest )[0];
			switch ( $type ) {
				case 'plugin':
				case 'mu-plugin':
				case 'theme':
					return array(
						'type' => $type,
						'slug' => basename( $first, '.php' ),
						'file' => $this->relative( $file ),
					);
				case 'content':
					// Files directly in wp-content are drop-ins (advanced-cache.php, object-cache.php, db.php).
					return array(
						'type' => false === strpos( $rest, '/' ) ? 'dropin' : 'other',
						'slug' => false === strpos( $rest, '/' ) ? $rest : $first,
						'file' => $this->relative( $file ),
					);
				default:
					return array(
						'type' => $type,
						'slug' => 'self' === $type ? 'cache-blockers' : 'wordpress',
						'file' => $this->relative( $file ),
					);
			}
		}
		$is_under_root = 0 === strpos( $file, $this->abspath );
		$is_config     = 'wp-config.php' === basename( $file );
		if ( $is_under_root ) {
			// wp-settings.php, wp-blog-header.php, index.php and friends; wp-config.php is the site's own config.
			return array(
				'type' => $is_config ? 'config' : 'core',
				'slug' => $is_config ? 'wp-config' : 'wordpress',
				'file' => $this->relative( $file ),
			);
		}
		return array(
			'type' => $is_config ? 'config' : 'unknown',
			'slug' => $is_config ? 'wp-config' : '',
			'file' => basename( $file ),
		);
	}

	/**
	 * Path relative to the site root; never exposes the absolute server path.
	 *
	 * @param string $file Absolute path.
	 * @return string
	 */
	public function relative( string $file ): string {
		$file = str_replace( '\\', '/', $file );
		if ( 0 === strpos( $file, $this->abspath ) ) {
			return substr( $file, strlen( $this->abspath ) );
		}
		$base = array(
			'plugin'    => 'plugins/',
			'mu-plugin' => 'mu-plugins/',
			'theme'     => 'themes/',
			'self'      => 'plugins/cache-blockers/',
			'content'   => 'wp-content/',
		);
		foreach ( $this->roots as $root ) {
			if ( 0 === strpos( $file, $root[0] ) && isset( $base[ $root[1] ] ) ) {
				return $base[ $root[1] ] . substr( $file, strlen( $root[0] ) );
			}
		}
		return basename( $file );
	}

	/**
	 * Describe a PHP callable: readable name plus defining file and line.
	 *
	 * @param mixed $callback Callable as stored in WP_Hook.
	 * @return array{name: string, file: string, line: int}
	 */
	public static function describe_callable( $callback ): array {
		$name = 'unknown';
		$ref  = null;
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_string( $callback ) ) {
				$name = $callback . '()';
				$ref  = function_exists( $callback ) ? new \ReflectionFunction( $callback ) : null;
			} elseif ( $callback instanceof \Closure ) {
				$name = '{closure}';
				$ref  = new \ReflectionFunction( $callback );
			} elseif ( is_array( $callback ) && 2 === count( $callback ) ) {
				$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
				$name  = $class . '::' . $callback[1] . '()';
				$ref   = method_exists( $callback[0], $callback[1] ) ? new \ReflectionMethod( $callback[0], $callback[1] ) : null;
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$name = get_class( $callback ) . '::__invoke()';
				$ref  = new \ReflectionMethod( $callback, '__invoke' );
			}
		} catch ( \ReflectionException $e ) {
			$ref = null;
		}
		$file = $ref ? (string) $ref->getFileName() : '';
		return array(
			'name' => $name,
			'file' => $file,
			'line' => $ref ? (int) $ref->getStartLine() : 0,
		);
	}
}
