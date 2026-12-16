<?php
/**
 * Analyzer: findings, attribution and remedies from synthetic traces.
 *
 * @package CacheBlockers
 */

use CacheBlockers\Analyzer;
use CacheBlockers\Tests\TraceBuilder as T;
use PHPUnit\Framework\TestCase;

/**
 * Analyzer tests.
 */
final class AnalyzerTest extends TestCase {

	/**
	 * Analyzer with the bundled knowledge base.
	 *
	 * @return Analyzer
	 */
	private function analyzer(): Analyzer {
		return new Analyzer(
			Analyzer::load_kb(),
			array(
				'plugin:forms-pro'   => 'Forms Pro',
				'plugin:shop-extras' => 'Shop Extras',
			)
		);
	}

	/**
	 * Analyze a trace with matching response headers.
	 *
	 * @param T                                         $t     Builder.
	 * @param array<int, array{0: string, 1: string}>|null $resp Response headers (default: same as PHP).
	 * @param int                                       $status Status.
	 * @return array<string, mixed>
	 */
	private function run_trace( T $t, ?array $resp = null, int $status = 200 ): array {
		return $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => $status,
				'headers' => null === $resp ? $t->response_headers() : $resp,
				'ms'      => 80,
			),
			$t->build()
		);
	}

	/**
	 * Finding by id.
	 *
	 * @param array<string, mixed> $report Report.
	 * @param string               $id     Finding id.
	 * @return array<string, mixed>
	 */
	private function finding( array $report, string $id ): array {
		foreach ( $report['findings'] as $finding ) {
			if ( $id === $finding['id'] ) {
				return $finding;
			}
		}
		$this->fail( 'No finding ' . $id . ' in ' . implode( ', ', array_column( $report['findings'], 'id' ) ) );
	}

	public function test_clean_page_is_cacheable(): void {
		$report = $this->run_trace( new T() );
		$this->assertSame( 'cacheable', $report['verdict'] );
		$this->assertSame( array(), $report['findings'] );
	}

	public function test_cookie_set_inside_one_callback_is_attributed_to_that_plugin(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Set-Cookie: forms_pro_visitor=<redacted>; path=/',
				),
			),
			'callback',
			array( T::candidate( 'Forms_Pro::track()', 'plugin', 'forms-pro' ) )
		);
		$report  = $this->run_trace( $t );
		$finding = $this->finding( $report, 'cookie:forms_pro_visitor' );
		$this->assertSame( 'blocked', $report['verdict'] );
		$this->assertSame( 'blocker', $finding['severity'] );
		$this->assertSame( 'inferred', $finding['attribution']['confidence'] );
		$this->assertSame( 'callback', $finding['attribution']['basis'] );
		$this->assertSame( 'Forms Pro', $finding['attribution']['component']['name'] );
		$this->assertTrue( $finding['attribution']['single'] );
		$this->assertSame( 'unknown-cookie', $finding['kb']['id'] );
	}

	public function test_hook_window_with_two_plugins_names_no_single_component(): void {
		$t       = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Set-Cookie: x=<redacted>',
				),
			),
			'hook',
			array(
				T::candidate( 'wp_cron()', 'core', 'wordpress' ),
				T::candidate( 'Forms_Pro::init()', 'plugin', 'forms-pro' ),
				T::candidate( 'Shop_Extras::init()', 'plugin', 'shop-extras' ),
			)
		);
		$a       = $this->finding( $this->run_trace( $t ), 'cookie:x' )['attribution'];
		$this->assertNull( $a['component'] );
		$this->assertFalse( $a['single'] );
		$this->assertSame( 'plugin', $a['candidates'][0]['component']['type'], 'plugins rank before core' );
		$this->assertSame( 'core', $a['candidates'][2]['component']['type'] );
	}

	public function test_hook_window_with_one_plugin_and_core_names_the_plugin(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Set-Cookie: x=<redacted>',
				),
			),
			'hook',
			array(
				T::candidate( 'wp_cron()', 'core', 'wordpress' ),
				T::candidate( 'Forms_Pro::init()', 'plugin', 'forms-pro' ),
			)
		);
		$a = $this->finding( $this->run_trace( $t ), 'cookie:x' )['attribution'];
		$this->assertSame( 'forms-pro', $a['component']['slug'] );
		$this->assertFalse( $a['single'] );
	}

	public function test_nocache_headers_call_is_exact(): void {
		$plugin = T::component( 'plugin', 'shop-extras', 'wp-content/plugins/shop-extras/shop-extras.php' );
		$t      = ( new T() )->nocache_call( $plugin )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Expires: Wed, 11 Jan 1984 05:00:00 GMT',
				),
				array(
					'kind' => 'header',
					'line' => 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private',
				),
			),
			'callback',
			array( T::candidate( 'Shop_Extras::boot()', 'plugin', 'shop-extras' ) ),
			'template_redirect'
		);
		$finding = $this->finding( $this->run_trace( $t ), 'cache-control' );
		$this->assertSame( 'exact', $finding['attribution']['confidence'] );
		$this->assertSame( 'backtrace', $finding['attribution']['basis'] );
		$this->assertSame( 'Shop Extras', $finding['attribution']['component']['name'] );
		$this->assertSame( 21, $finding['attribution']['call_site']['line'] );
		$this->assertSame( 'private, no-store, no-cache, max-age=0', $finding['subject'] );
		$this->assertContains( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT', $finding['evidence'] );
		$this->assertSame( 'cache-control-nocache', $finding['kb']['id'] );
	}

	public function test_nocache_call_whose_headers_were_replaced_is_reported_as_info(): void {
		$plugin = T::component( 'plugin', 'shop-extras', 'wp-content/plugins/shop-extras/a.php' );
		$t      = ( new T() )->nocache_call( $plugin )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Cache-Control: public, s-maxage=600',
				),
			),
			'callback',
			array( T::candidate( 'X::y()', 'plugin', 'forms-pro' ) )
		);
		$report = $this->run_trace( $t );
		$this->assertSame( 'cacheable', $report['verdict'] );
		$this->assertSame( 'info', $this->finding( $report, 'nocache-unused:0' )['severity'] );
	}

	public function test_core_404_no_cache_is_exact_core(): void {
		$t      = ( new T() )->nocache_call( T::component( 'core', 'wordpress' ), 'WP->send_headers()' )->event(
			array(
				array(
					'kind'   => 'status',
					'status' => 404,
				),
				array(
					'kind' => 'header',
					'line' => 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private',
				),
			),
			'core',
			array( T::candidate( 'WordPress core', 'core', 'wordpress' ) ),
			null
		);
		$report = $this->run_trace( $t, null, 404 );
		$a      = $this->finding( $report, 'cache-control' )['attribution'];
		$this->assertSame( 'exact', $a['confidence'] );
		$this->assertSame( 'core', $a['component']['type'] );
		$this->assertSame( 'warning', $this->finding( $report, 'status' )['severity'] );
	}

	public function test_session_start_links_cookie_and_cache_control(): void {
		$t      = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Set-Cookie: PHPSESSID=<redacted>; path=/',
				),
				array(
					'kind' => 'header',
					'line' => 'Cache-Control: no-store, no-cache, must-revalidate',
				),
				array(
					'kind' => 'session',
					'name' => 'PHPSESSID',
				),
			),
			'shortcode',
			array( T::candidate( 'Forms_Pro::shortcode()', 'plugin', 'forms-pro' ) ),
			null
		);
		$report = $this->run_trace( $t );
		$cookie = $this->finding( $report, 'cookie:PHPSESSID' );
		$this->assertSame( 'php-session', $cookie['kb']['id'] );
		$this->assertSame( 'PHP session cookie PHPSESSID', $cookie['title'] );
		$this->assertSame( 'shortcode', $cookie['attribution']['basis'] );
		$cc = $this->finding( $report, 'cache-control' );
		$this->assertSame( 'session_start() with session.cache_limiter', $cc['attribution']['via'] );
		$session = $this->finding( $report, 'session' );
		$this->assertSame( 'forms-pro', $session['attribution']['component']['slug'] );
	}

	public function test_custom_session_name_still_uses_session_kb(): void {
		$t      = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Set-Cookie: FORMSESS=<redacted>; path=/',
				),
				array(
					'kind' => 'session',
					'name' => 'FORMSESS',
				),
			),
			'callback',
			array( T::candidate( 'F::s()', 'plugin', 'forms-pro' ) )
		);
		$this->assertSame( 'php-session', $this->finding( $this->run_trace( $t ), 'cookie:FORMSESS' )['kb']['id'] );
	}

	public function test_wp_headers_filter_attribution(): void {
		$cb = T::candidate( 'Shop_Extras::headers()', 'plugin', 'shop-extras' );
		$t  = ( new T() )->wp_headers( array( 'Cache-Control' => 'private, max-age=0' ), $cb )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Cache-Control: private, max-age=0',
				),
			),
			'core',
			array( T::candidate( 'WordPress core', 'core', 'wordpress' ) ),
			null
		);
		$a  = $this->finding( $this->run_trace( $t ), 'cache-control' )['attribution'];
		$this->assertSame( 'wp_headers', $a['basis'] );
		$this->assertSame( 'shop-extras', $a['component']['slug'] );
	}

	public function test_woocommerce_cookie_matches_prefix_entry(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Set-Cookie: wp_woocommerce_session_0123abcd=<redacted>; expires=Thu, 01 Jan 2099 00:00:00 GMT; path=/',
				),
			),
			'callback',
			array( T::candidate( 'Shop_Extras::cart()', 'plugin', 'shop-extras' ) )
		);
		$f = $this->finding( $this->run_trace( $t ), 'cookie:wp_woocommerce_session_0123abcd' );
		$this->assertSame( 'woocommerce-session', $f['kb']['id'] );
		$this->assertArrayHasKey( 'cloudflare', $f['kb']['cdn'] );
		$this->assertArrayNotHasKey( 'match', $f['kb'] );
	}

	public function test_cookie_added_after_php_is_attributed_to_the_server(): void {
		$t      = new T();
		$resp   = array_merge( $t->response_headers(), array( array( 'Set-Cookie', 'AWSALB=secretvalue; Path=/' ) ) );
		$report = $this->run_trace( $t, $resp );
		$f      = $this->finding( $report, 'cookie:AWSALB' );
		$this->assertSame( 'server', $f['attribution']['basis'] );
		$this->assertSame( array( 'response' ), $f['seen_in'] );
		$this->assertStringNotContainsString( 'secretvalue', (string) json_encode( $report ) );
	}

	public function test_cookie_removed_before_the_client_is_a_warning(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Set-Cookie: stripped=<redacted>',
				),
			),
			'callback',
			array( T::candidate( 'A::b()', 'plugin', 'forms-pro' ) )
		);
		$f = $this->finding( $this->run_trace( $t, array() ), 'cookie:stripped' );
		$this->assertSame( 'warning', $f['severity'] );
		$this->assertSame( array( 'php' ), $f['seen_in'] );
	}

	public function test_cache_control_rewritten_by_server(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Cache-Control: public, max-age=300',
				),
			),
			'callback',
			array( T::candidate( 'A::b()', 'plugin', 'forms-pro' ) )
		);
		$f = $this->finding( $this->run_trace( $t, array( array( 'Cache-Control', 'no-store' ) ) ), 'cache-control' );
		$this->assertStringContainsString( 'a layer after PHP changed it', $f['detail'] );
	}

	public function test_donotcachepage_constant(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'constant',
					'name' => 'DONOTCACHEPAGE',
				),
			),
			'load',
			array(
				array(
					'name'      => 'main plugin file',
					'component' => T::component( 'plugin', 'forms-pro', 'wp-content/plugins/forms-pro/forms-pro.php' ),
				),
			),
			null
		);
		$f = $this->finding( $this->run_trace( $t ), 'constant:DONOTCACHEPAGE' );
		$this->assertSame( 'load', $f['attribution']['basis'] );
		$this->assertSame( 'donotcachepage', $f['kb']['id'] );
	}

	public function test_vary(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Vary: Accept-Encoding, User-Agent',
				),
			),
			'template',
			array(
				array(
					'name'      => 'template file',
					'component' => T::component( 'theme', 'fixture-theme', 'wp-content/themes/fixture-theme/index.php' ),
				),
			),
			null
		);
		$f = $this->finding( $this->run_trace( $t ), 'vary' );
		$this->assertSame( 'warning', $f['severity'] );
		$this->assertSame( 'user-agent', $f['subject'] );
		$this->assertSame( 'theme', $f['attribution']['component']['type'] );
	}

	public function test_vary_star_is_a_blocker(): void {
		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => 200,
				'headers' => array( array( 'Vary', '*' ) ),
			),
			( new T() )->build()
		);
		$this->assertSame( 'blocker', $this->finding( $report, 'vary' )['severity'] );
	}

	public function test_accept_encoding_vary_is_fine(): void {
		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => 200,
				'headers' => array( array( 'Vary', 'Accept-Encoding' ) ),
			),
			( new T() )->build()
		);
		$this->assertSame( 'cacheable', $report['verdict'] );
	}

	public function test_expires_in_the_past_without_lifetime(): void {
		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => 200,
				'headers' => array( array( 'Expires', 'Thu, 19 Nov 1981 08:52:00 GMT' ) ),
			),
			null
		);
		$this->assertSame( 'blocker', $this->finding( $report, 'expires' )['severity'] );
	}

	public function test_expires_in_the_past_with_s_maxage_is_fine(): void {
		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => 200,
				'headers' => array(
					array( 'Expires', 'Thu, 19 Nov 1981 08:52:00 GMT' ),
					array( 'Cache-Control', 'public, s-maxage=600' ),
				),
			),
			( new T() )->build()
		);
		$this->assertSame( 'cacheable', $report['verdict'] );
	}

	public function test_x_accel_expires_only_in_php(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'X-Accel-Expires: 0',
				),
			),
			'callback',
			array( T::candidate( 'A::b()', 'plugin', 'shop-extras' ) )
		);
		$f = $this->finding( $this->run_trace( $t, array() ), 'header:x-accel-expires' );
		$this->assertSame( array( 'php' ), $f['seen_in'] );
		$this->assertSame( 'shop-extras', $f['attribution']['component']['slug'] );
	}

	public function test_served_from_cache_without_trace(): void {
		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => 200,
				'headers' => array( array( 'cf-cache-status', 'HIT' ) ),
			),
			null
		);
		$this->assertSame( 'cached', $report['verdict'] );
		$this->assertSame( 'CF-Cache-Status: HIT', $this->finding( $report, 'served-from-cache' )['evidence'][0] );
		$this->assertFalse( $report['trace']['captured'] );
	}

	public function test_miss_without_trace_warns(): void {
		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => 200,
				'headers' => array( array( 'X-Cache', 'MISS' ) ),
			),
			null
		);
		$this->assertSame( 'warnings', $report['verdict'] );
		$this->assertSame( 'no-trace', $report['findings'][0]['id'] );
	}

	public function test_fetch_error(): void {
		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status' => 0,
				'error'  => 'cURL error 28: Operation timed out',
			),
			null
		);
		$this->assertSame( 'error', $report['verdict'] );
	}

	public function test_logged_in_trace_is_flagged(): void {
		$report = $this->run_trace( ( new T() )->context( 'logged_in', true ) );
		$this->assertSame( 'logged-in-trace', $this->finding( $report, 'logged-in' )['kb']['id'] );
	}

	public function test_litespeed_api_is_exact(): void {
		$t     = new T();
		$trace = $t->build();
		$trace['exact'][] = array(
			'kind'   => 'litespeed_nocache',
			'seq'    => 5,
			'reason' => 'form page',
			'frames' => array(),
			'caller' => array(
				'component' => T::component( 'plugin', 'forms-pro', 'wp-content/plugins/forms-pro/forms-pro.php' ),
				'line'      => 9,
				'calls'     => 'do_action()',
				'inside'    => 'Forms_Pro::ls()',
			),
		);
		$report = $this->analyzer()->analyze( 'https://example.test/', array( 'status' => 200, 'headers' => array() ), $trace );
		$f      = $this->finding( $report, 'litespeed-nocache:0' );
		$this->assertSame( 'exact', $f['attribution']['confidence'] );
		$this->assertStringContainsString( 'form page', $f['detail'] );
	}

	public function test_findings_are_ordered_by_severity(): void {
		$t      = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Vary: Cookie',
				),
				array(
					'kind' => 'header',
					'line' => 'Set-Cookie: a=<redacted>',
				),
			),
			'callback',
			array( T::candidate( 'A::b()', 'plugin', 'forms-pro' ) )
		);
		$report = $this->run_trace( $t );
		$this->assertSame( array( 'blocker', 'warning' ), array_column( $report['findings'], 'severity' ) );
		$this->assertSame(
			array(
				'blocker' => 1,
				'warning' => 1,
				'info'    => 0,
			),
			$report['counts']
		);
	}

	/**
	 * @dataProvider directives
	 *
	 * @param string   $value    Cache-Control.
	 * @param string[] $expected Blocking directives.
	 */
	public function test_blocking_directives( string $value, array $expected ): void {
		$this->assertSame( $expected, Analyzer::blocking_directives( $value ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string[]}>
	 */
	public function directives(): array {
		return array(
			'wordpress nocache'   => array( 'no-cache, must-revalidate, max-age=0, no-store, private', array( 'private', 'no-store', 'no-cache', 'max-age=0' ) ),
			'php session'         => array( 'no-store, no-cache, must-revalidate', array( 'no-store', 'no-cache' ) ),
			'public lifetime'     => array( 'public, max-age=600', array() ),
			'browser 0, cdn 600'  => array( 'max-age=0, s-maxage=600', array() ),
			's-maxage zero'       => array( 'public, s-maxage=0', array( 's-maxage=0' ) ),
			'upper case'          => array( 'PRIVATE, Max-Age=0', array( 'private', 'max-age=0' ) ),
			'quoted value'        => array( 'max-age="0"', array( 'max-age=0' ) ),
			'empty'               => array( '', array() ),
			'stray commas'        => array( ',,public,,', array() ),
			'no-cache with field' => array( 'no-cache="Set-Cookie"', array( 'no-cache' ) ),
		);
	}

	public function test_cookie_name_and_redaction(): void {
		$this->assertSame( 'PHPSESSID', Analyzer::cookie_name( 'PHPSESSID=abc; path=/' ) );
		$this->assertSame( '', Analyzer::cookie_name( 'garbage' ) );
		$this->assertSame( 'a=<redacted>; Path=/; HttpOnly', Analyzer::redact_value( 'Set-Cookie', 'a=b=c; Path=/; HttpOnly' ) );
		$this->assertSame( 'Set-Cookie: sid=<redacted>; path=/', \CacheBlockers\Tracer::redact( 'Set-Cookie: sid=12345; path=/' ) );
		$this->assertSame( 'Cache-Control: private', \CacheBlockers\Tracer::redact( 'Cache-Control: private' ) );
	}

	public function test_kb_matching_is_case_insensitive_for_names(): void {
		$a = $this->analyzer();
		$this->assertSame( 'php-session', $a->match_kb( 'cookie', 'phpsessid' ) );
		$this->assertSame( 'wp-login-cookies', $a->match_kb( 'cookie', 'wordpress_logged_in_abc' ) );
		$this->assertSame( 'unknown-cookie', $a->match_kb( 'cookie', 'something_else' ) );
		$this->assertSame( 'donotcachepage', $a->match_kb( 'constant', 'DONOTCACHEPAGE' ) );
		$this->assertSame( '', $a->match_kb( 'constant', 'DONOTMINIFY' ) );
	}

	public function test_php_headers_in_the_report_are_redacted(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Set-Cookie: sid=secret-value; Path=/',
				),
			),
			'callback',
			array( T::candidate( 'F::s()', 'plugin', 'forms-pro' ) )
		);
		$report = $this->run_trace( $t, array( array( 'Set-Cookie', 'sid=secret-value; Path=/' ) ) );
		$this->assertStringNotContainsString( 'secret-value', (string) json_encode( $report ) );
		$this->assertContains( 'Set-Cookie: sid=<redacted>; Path=/', $report['trace']['php_headers'] );
	}

	public function test_cookie_attribution_without_space_after_colon(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Set-Cookie:PHPSESSID=<redacted>; path=/',
				),
			),
			'callback',
			array( T::candidate( 'F::session()', 'plugin', 'forms-pro' ) )
		);
		$f = $this->finding( $this->run_trace( $t, array( array( 'Set-Cookie', 'PHPSESSID=<redacted>; path=/' ) ) ), 'cookie:PHPSESSID' );
		$this->assertSame( 'inferred', $f['attribution']['confidence'] );
		$this->assertSame( 'forms-pro', $f['attribution']['component']['slug'] );
		$this->assertNotSame( 'server', $f['attribution']['basis'] );
	}

	public function test_surrogate_control_scans_every_repeated_header(): void {
		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => 200,
				'headers' => array(
					array( 'Surrogate-Control', 'max-age=60' ),
					array( 'Surrogate-Control', 'no-store' ),
				),
			),
			( new T() )->build()
		);
		$this->assertSame( 'blocker', $this->finding( $report, 'header:surrogate-control' )['severity'] );

		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => 200,
				'headers' => array(
					array( 'X-LiteSpeed-Cache-Control', 'public, max-age=300' ),
					array( 'X-LiteSpeed-Cache-Control', 'no-cache' ),
				),
			),
			( new T() )->build()
		);
		$this->assertSame( 'blocker', $this->finding( $report, 'header:x-litespeed-cache-control' )['severity'] );
	}

	public function test_surrogate_control_max_age_with_leading_digit_is_not_zero(): void {
		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => 200,
				'headers' => array( array( 'Surrogate-Control', 'max-age=05' ) ),
			),
			( new T() )->build()
		);
		$this->assertSame( 'cacheable', $report['verdict'] );
		$this->assertSame( array(), $report['findings'] );
	}

	public function test_surrogate_control_max_age_zero_and_quoted_zero_still_block(): void {
		foreach ( array( 'max-age=0', 'max-age="0"', 'public, max-age=00', 'max-age=60, no-store' ) as $value ) {
			$report = $this->analyzer()->analyze(
				'https://example.test/',
				array(
					'status'  => 200,
					'headers' => array( array( 'Surrogate-Control', $value ) ),
				),
				( new T() )->build()
			);
			$this->assertSame( 'blocker', $this->finding( $report, 'header:surrogate-control' )['severity'], $value );
		}
	}

	public function test_surrogate_control_semicolon_separated_values(): void {
		foreach ( array( 'no-store; max-age=60', 'max-age=60; max-age=0', 'max-age=60; no-store' ) as $value ) {
			$report = $this->analyzer()->analyze(
				'https://example.test/',
				array(
					'status'  => 200,
					'headers' => array( array( 'Surrogate-Control', $value ) ),
				),
				( new T() )->build()
			);
			$this->assertSame( 'blocker', $this->finding( $report, 'header:surrogate-control' )['severity'], $value );
		}
		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => 200,
				'headers' => array( array( 'X-LiteSpeed-Cache-Control', 'public; no-cache' ) ),
			),
			( new T() )->build()
		);
		$this->assertSame( 'blocker', $this->finding( $report, 'header:x-litespeed-cache-control' )['severity'] );
	}

	public function test_expires_php_only_is_a_warning(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'Expires: Thu, 19 Nov 1981 08:52:00 GMT',
				),
			),
			'callback',
			array( T::candidate( 'F::past()', 'plugin', 'forms-pro' ) )
		);
		$f = $this->finding( $this->run_trace( $t, array() ), 'expires' );
		$this->assertSame( 'warning', $f['severity'] );
		$this->assertSame( array( 'php' ), $f['seen_in'] );
	}

	public function test_expires_scans_every_repeated_header(): void {
		$report = $this->analyzer()->analyze(
			'https://example.test/',
			array(
				'status'  => 200,
				'headers' => array(
					array( 'Expires', 'Thu, 01 Jan 2099 00:00:00 GMT' ),
					array( 'Expires', 'Thu, 19 Nov 1981 08:52:00 GMT' ),
				),
			),
			null
		);
		$f = $this->finding( $report, 'expires' );
		$this->assertSame( 'blocker', $f['severity'] );
		$this->assertSame( 'Thu, 19 Nov 1981 08:52:00 GMT', $f['subject'] );
	}

	public function test_redaction_handles_empty_names_whitespace_and_missing_equals(): void {
		$this->assertSame( ' a=<redacted>; Path=/', Analyzer::redact_value( 'Set-Cookie', ' a=secret; Path=/' ) );
		$this->assertSame( ' a b=<redacted>; Path=/', Analyzer::redact_value( 'Set-Cookie', ' a b=secret; Path=/' ) );
		$this->assertSame( '=<redacted>; Path=/', Analyzer::redact_value( 'Set-Cookie', '=secret; Path=/' ) );
		$this->assertSame( '<redacted>', Analyzer::redact_value( 'Set-Cookie', 'garbage-secret' ) );
		$this->assertSame( '<redacted>', Analyzer::redact_value( 'Set-Cookie', 'garbage; secret=x' ) );
		$this->assertSame( '  <redacted>', Analyzer::redact_value( 'Set-Cookie', '  garbage; secret=x' ) );
		$this->assertSame( 'Set-Cookie:   a=<redacted>; Path=/', \CacheBlockers\Tracer::redact( 'Set-Cookie:   a=secret; Path=/' ) );
		$this->assertSame( 'Set-Cookie: a b=<redacted>; Path=/', \CacheBlockers\Tracer::redact( 'Set-Cookie: a b=secret; Path=/' ) );
		$this->assertSame( 'Set-Cookie: =<redacted>; Path=/', \CacheBlockers\Tracer::redact( 'Set-Cookie: =secret; Path=/' ) );
		$this->assertSame( 'Set-Cookie: <redacted>', \CacheBlockers\Tracer::redact( 'Set-Cookie: garbage-secret' ) );
		$this->assertSame( 'Set-Cookie: <redacted>', \CacheBlockers\Tracer::redact( 'Set-Cookie: garbage; secret=x' ) );
		$this->assertSame( 'a=<redacted>; Path=/', Analyzer::redact_value( 'Set-Cookie', 'a=<redacted>; Path=/' ) );
		$this->assertSame( 'Set-Cookie: a=<redacted>; Path=/', \CacheBlockers\Tracer::redact( 'Set-Cookie: a=<redacted>; Path=/' ) );
	}

	public function test_quoted_commas_in_cache_control_do_not_split_directives(): void {
		$this->assertSame( array(), Analyzer::blocking_directives( 'public, max-age=300, ext="a, max-age=0"' ) );
		$this->assertSame( array( 'no-cache' ), Analyzer::blocking_directives( 'no-cache="Set-Cookie, X-Foo"' ) );
		$this->assertSame(
			array(
				'public'  => null,
				'ext'     => 'a, b',
				'max-age' => '300',
			),
			Analyzer::parse_cache_control( 'public, ext="a, b", max-age=300' )
		);
		$this->assertSame( array(), Analyzer::blocking_directives( 'public, max-age=abc' ) );
		$this->assertSame( array(), Analyzer::blocking_directives( 'public, s-maxage=abc' ) );
		$this->assertSame( array( 'max-age=0' ), Analyzer::blocking_directives( 'public, s-maxage=abc, max-age=0' ) );
	}

	public function test_surrogate_attribution_tolerates_whitespace_normalisation(): void {
		$t = ( new T() )->event(
			array(
				array(
					'kind' => 'header',
					'line' => 'X-LiteSpeed-Cache-Control: public;  no-cache',
				),
			),
			'callback',
			array( T::candidate( 'Forms_Pro::ls()', 'plugin', 'forms-pro' ) )
		);
		$f = $this->finding(
			$this->run_trace( $t, array( array( 'X-LiteSpeed-Cache-Control', ' public ; no-cache' ) ) ),
			'header:x-litespeed-cache-control'
		);
		$this->assertSame( 'inferred', $f['attribution']['confidence'] );
		$this->assertSame( 'forms-pro', $f['attribution']['component']['slug'] );
		$this->assertSame( 'callback', $f['attribution']['basis'] );
	}
}
