<?php
/**
 * Tools > Cache Blockers screen and settings.
 *
 * @package CacheBlockers
 */

namespace CacheBlockers;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen.
 */
final class Admin {

	const SLUG = 'cache-blockers';

	/**
	 * Register the Tools page.
	 */
	public static function register_menu(): void {
		$hook = add_management_page(
			__( 'Cache Blockers', 'cache-blockers' ),
			__( 'Cache Blockers', 'cache-blockers' ),
			Rest::capability(),
			self::SLUG,
			array( __CLASS__, 'render' )
		);
		if ( $hook ) {
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		}
	}

	/**
	 * Settings: the optional debug response header.
	 */
	public static function register_settings(): void {
		register_setting(
			self::SLUG,
			'cache_blockers_debug_header',
			array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ), esc_html__( 'Check a page', 'cache-blockers' ) )
		);
		return $links;
	}

	/**
	 * Enqueue the panel only on this screen.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( 'tools_page_' . self::SLUG !== $hook_suffix ) {
			return;
		}
		self::enqueue_panel();
	}

	/**
	 * Register and enqueue the shared panel script and styles.
	 */
	public static function enqueue_panel(): void {
		$base = plugins_url( 'assets/', CACHE_BLOCKERS_FILE );
		wp_enqueue_style( 'cache-blockers-panel', $base . 'panel.css', array(), CACHE_BLOCKERS_VERSION );
		wp_enqueue_script( 'cache-blockers-panel', $base . 'panel.js', array( 'wp-i18n' ), CACHE_BLOCKERS_VERSION, true );
		wp_set_script_translations( 'cache-blockers-panel', 'cache-blockers' );
		wp_add_inline_script(
			'cache-blockers-panel',
			'window.cacheBlockers = ' . wp_json_encode(
				array(
					'endpoint' => esc_url_raw( rest_url( Rest::NS . '/check' ) ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Render the Tools page.
	 */
	public static function render(): void {
		if ( ! current_user_can( Rest::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to run cache checks.', 'cache-blockers' ), '', array( 'response' => 403 ) );
		}
		// The admin bar link passes the page to check; it is only used to prefill the field.
		$url = isset( $_GET['url'] ) && is_string( $_GET['url'] ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : home_url( '/' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only prefill, validated again by the REST endpoint.
		?>
		<div class="wrap cb-wrap">
			<h1><?php esc_html_e( 'Cache Blockers', 'cache-blockers' ); ?></h1>
			<p class="cb-lede"><?php esc_html_e( 'Fetches a page of this site as an anonymous visitor, traces that one request, and reports what stops caches from storing it and which plugin, theme or mu-plugin caused it.', 'cache-blockers' ); ?></p>

			<form class="cb-form" data-cb-form>
				<label class="cb-label" for="cb-url"><?php esc_html_e( 'Page URL or path', 'cache-blockers' ); ?></label>
				<div class="cb-form-row">
					<input type="url" id="cb-url" name="url" class="cb-input" value="<?php echo esc_attr( $url ); ?>" required spellcheck="false" autocomplete="off">
					<button type="submit" class="button button-primary cb-submit"><?php esc_html_e( 'Check page', 'cache-blockers' ); ?></button>
				</div>
				<label class="cb-check">
					<input type="checkbox" name="bust" value="1">
					<?php esc_html_e( 'Bypass cache layers with a unique query argument', 'cache-blockers' ); ?>
				</label>
			</form>

			<div class="cb-panel-host" data-cb-panel aria-live="polite"></div>

			<h2 class="cb-h2"><?php esc_html_e( 'Settings', 'cache-blockers' ); ?></h2>
			<form method="post" action="options.php" class="cb-settings">
				<?php settings_fields( self::SLUG ); ?>
				<input type="hidden" name="cache_blockers_debug_header" value="0">
				<label class="cb-check">
					<input type="checkbox" name="cache_blockers_debug_header" value="1" <?php checked( (bool) get_option( 'cache_blockers_debug_header' ) ); ?>>
					<?php esc_html_e( 'Add a signed X-Cache-Blockers response header to diagnostic requests', 'cache-blockers' ); ?>
				</label>
				<p class="description"><?php esc_html_e( 'Only requests that carry a valid one-time token get the header. Visitors never see it. Useful when you read responses through a CDN or proxy log.', 'cache-blockers' ); ?></p>
				<?php submit_button( __( 'Save settings', 'cache-blockers' ), 'secondary' ); ?>
			</form>
		</div>
		<?php
	}
}
