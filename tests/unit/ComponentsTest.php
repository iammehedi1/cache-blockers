<?php
/**
 * Path to component resolution.
 *
 * @package CacheBlockers
 */

use CacheBlockers\Components;
use PHPUnit\Framework\TestCase;

/**
 * Components tests.
 */
final class ComponentsTest extends TestCase {

	/**
	 * Resolver with a fake install layout.
	 *
	 * @return Components
	 */
	private function resolver(): Components {
		return new Components(
			'/srv/www/',
			array(
				'self'      => array( '/srv/www/wp-content/plugins/cache-blockers' ),
				'plugin'    => array( '/srv/www/wp-content/plugins' ),
				'mu-plugin' => array( '/srv/www/wp-content/mu-plugins' ),
				'theme'     => array( '/srv/www/wp-content/themes' ),
				'core'      => array( '/srv/www/wp-includes', '/srv/www/wp-admin' ),
				'content'   => array( '/srv/www/wp-content' ),
			)
		);
	}

	/**
	 * @dataProvider paths
	 */
	public function test_resolve( string $file, string $type, string $slug, string $relative ): void {
		$c = $this->resolver()->resolve( $file );
		$this->assertSame( array( $type, $slug, $relative ), array( $c['type'], $c['slug'], $c['file'] ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public function paths(): array {
		return array(
			'plugin in a folder'  => array( '/srv/www/wp-content/plugins/forms-pro/inc/session.php', 'plugin', 'forms-pro', 'wp-content/plugins/forms-pro/inc/session.php' ),
			'single-file plugin'  => array( '/srv/www/wp-content/plugins/hello.php', 'plugin', 'hello', 'wp-content/plugins/hello.php' ),
			'mu-plugin file'      => array( '/srv/www/wp-content/mu-plugins/host-tweaks.php', 'mu-plugin', 'host-tweaks', 'wp-content/mu-plugins/host-tweaks.php' ),
			'mu-plugin folder'    => array( '/srv/www/wp-content/mu-plugins/platform/loader.php', 'mu-plugin', 'platform', 'wp-content/mu-plugins/platform/loader.php' ),
			'theme'               => array( '/srv/www/wp-content/themes/storefront-child/functions.php', 'theme', 'storefront-child', 'wp-content/themes/storefront-child/functions.php' ),
			'core include'        => array( '/srv/www/wp-includes/class-wp.php', 'core', 'wordpress', 'wp-includes/class-wp.php' ),
			'core admin'          => array( '/srv/www/wp-admin/admin-ajax.php', 'core', 'wordpress', 'wp-admin/admin-ajax.php' ),
			'root core file'      => array( '/srv/www/wp-settings.php', 'core', 'wordpress', 'wp-settings.php' ),
			'wp-config'           => array( '/srv/www/wp-config.php', 'config', 'wp-config', 'wp-config.php' ),
			'wp-config one up'    => array( '/srv/wp-config.php', 'config', 'wp-config', 'wp-config.php' ),
			'drop-in'             => array( '/srv/www/wp-content/advanced-cache.php', 'dropin', 'advanced-cache.php', 'wp-content/advanced-cache.php' ),
			'other content'       => array( '/srv/www/wp-content/uploads/evil.php', 'other', 'uploads', 'wp-content/uploads/evil.php' ),
			'this plugin'         => array( '/srv/www/wp-content/plugins/cache-blockers/includes/class-tracer.php', 'self', 'cache-blockers', 'wp-content/plugins/cache-blockers/includes/class-tracer.php' ),
			'outside the install' => array( '/usr/share/php/Vendor/Thing.php', 'unknown', '', 'Thing.php' ),
			'prefix is not a dir' => array( '/srv/www/wp-content/plugins-old/x.php', 'other', 'plugins-old', 'wp-content/plugins-old/x.php' ),
		);
	}

	public function test_windows_separators(): void {
		$c = new Components( 'C:\\www\\', array( 'plugin' => array( 'C:\\www\\wp-content\\plugins' ) ) );
		$this->assertSame( 'shop-tools', $c->resolve( 'C:\\www\\wp-content\\plugins\\shop-tools\\x.php' )['slug'] );
		$this->assertSame( 'wp-content/plugins/shop-tools/x.php', $c->relative( 'C:\\www\\wp-content\\plugins\\shop-tools\\x.php' ) );
	}

	public function test_relative_never_returns_an_absolute_path(): void {
		$c = $this->resolver();
		$this->assertSame( 'Thing.php', $c->relative( '/usr/share/php/Vendor/Thing.php' ) );
		$this->assertSame( 'Thing.php', $c->relative( 'vendor/thing/Thing.php' ) );
		$this->assertSame( 'wp-config.php', $c->relative( '/srv/wp-config.php' ) );
		$this->assertSame( 'tools/router.php', $c->relative( '/srv/www/tools/router.php' ) );
	}

	public function test_content_directory_outside_site_root_is_made_relative(): void {
		$c = new Components(
			'/srv/www/',
			array(
				'content' => array( '/data/content' ),
			)
		);
		$r = $c->resolve( '/data/content/advanced-cache.php' );
		$this->assertSame( 'dropin', $r['type'] );
		$this->assertSame( 'wp-content/advanced-cache.php', $r['file'] );
		$this->assertSame( 'wp-content/plugins/x.php', $c->relative( '/data/content/plugins/x.php' ) );
	}

	public function test_symlinked_plugin_directory_resolves_through_realpath(): void {
		$base = sys_get_temp_dir() . '/cb-components-' . getmypid();
		@mkdir( $base . '/real-plugins/linked-plugin', 0777, true );
		@mkdir( $base . '/site/wp-content', 0777, true );
		@symlink( $base . '/real-plugins', $base . '/site/wp-content/plugins' );
		$c    = new Components( $base . '/site/', array( 'plugin' => array( $base . '/site/wp-content/plugins' ) ) );
		$real = realpath( $base . '/real-plugins/linked-plugin' ) . '/main.php';
		$this->assertSame( 'linked-plugin', $c->resolve( $real )['slug'] );
		$this->assertSame( 'plugins/linked-plugin/main.php', $c->resolve( $real )['file'] );
	}

	public function test_describe_callable(): void {
		$closure = static function () {};
		$this->assertSame( '{closure}', Components::describe_callable( $closure )['name'] );
		$this->assertSame( __FILE__, Components::describe_callable( $closure )['file'] );
		$this->assertSame( 'strlen()', Components::describe_callable( 'strlen' )['name'] );
		$this->assertSame( '', Components::describe_callable( 'strlen' )['file'] );
		$this->assertSame( 'ComponentsTest::paths()', Components::describe_callable( array( $this, 'paths' ) )['name'] );
		$this->assertSame( 'CacheBlockers\Components::describe_callable()', Components::describe_callable( 'CacheBlockers\Components::describe_callable' )['name'] );
		$this->assertSame( 'missing_function()', Components::describe_callable( 'missing_function' )['name'] );
		$this->assertSame( 0, Components::describe_callable( array( $this, 'nope' ) )['line'] );
	}
}
