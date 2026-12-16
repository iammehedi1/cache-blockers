<?php
/**
 * Admin Tools page rendering against WordPress stubs.
 *
 * @package CacheBlockers
 */

use CacheBlockers\Admin;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-rest.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-admin.php';

/**
 * Admin screen tests.
 */
final class AdminTest extends TestCase {

	/**
	 * Saved $_GET.
	 *
	 * @var array<string, mixed>
	 */
	private $get = array();

	/**
	 * Save globals.
	 */
	protected function setUp(): void {
		$this->get             = $_GET;
		$_GET                  = array();
		$GLOBALS['cb_options'] = array();
		$GLOBALS['cb_caps']    = array( 'manage_options' => true );
		$GLOBALS['cb_home_url'] = 'https://example.test';
	}

	/**
	 * Restore globals.
	 */
	protected function tearDown(): void {
		$_GET                   = $this->get;
		$GLOBALS['cb_caps']     = array();
		$GLOBALS['cb_home_url'] = 'https://example.test';
	}

	public function test_settings_checkbox_has_a_hidden_zero_input(): void {
		ob_start();
		Admin::render();
		$html = (string) ob_get_clean();
		$hidden = strpos( $html, '<input type="hidden" name="cache_blockers_debug_header" value="0">' );
		$checkbox = strpos( $html, 'name="cache_blockers_debug_header" value="1"' );
		$this->assertNotFalse( $hidden );
		$this->assertNotFalse( $checkbox );
		$this->assertTrue( $hidden < $checkbox, 'the hidden 0 must precede the checkbox' );
	}

	public function test_malformed_url_parameter_does_not_crash(): void {
		$GLOBALS['cb_home_url'] = 'https://site.example/';
		$_GET['url']            = array( 'https://evil.test/' );
		ob_start();
		Admin::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'value="https://site.example/"', $html );
		$this->assertStringNotContainsString( 'evil.test', $html );
	}

	public function test_forbidden_request_uses_http_403(): void {
		$GLOBALS['cb_caps'] = array();
		$die                = null;
		ob_start();
		try {
			Admin::render();
		} catch ( CB_Test_Die $caught ) {
			$die = $caught;
		}
		ob_end_clean();
		$this->assertNotNull( $die );
		$this->assertSame( array( 'response' => 403 ), $die->args );
	}
}
