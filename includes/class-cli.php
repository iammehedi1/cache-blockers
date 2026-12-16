<?php
/**
 * WP-CLI commands.
 *
 * @package CacheBlockers
 */

namespace CacheBlockers;

defined( 'ABSPATH' ) || exit;

/**
 * Find out why a page is not cached and which plugin, theme or mu-plugin caused it.
 */
final class CLI {

	/**
	 * Check a URL of this site as an anonymous visitor.
	 *
	 * Fetches the URL over HTTP without cookies, with a one-time signed token that turns on
	 * tracing for that single request. Reports every cache blocker with its source and
	 * says whether the attribution is exact (backtrace) or inferred (change window).
	 *
	 * ## OPTIONS
	 *
	 * [<url>]
	 * : URL or path on this site. Defaults to the home page.
	 *
	 * [--bust]
	 * : Add a unique query argument so cache layers miss and WordPress runs.
	 *
	 * [--timeout=<seconds>]
	 * : HTTP timeout.
	 * ---
	 * default: 15
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXIT STATUS
	 *
	 * 0 when no blocker was found, 1 on errors, 2 when at least one blocker was found.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cache-blockers check
	 *     wp cache-blockers check /shop/ --format=json
	 *     wp cache-blockers check https://example.com/sample-page/ --bust
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function check( array $args, array $assoc_args ): void {
		$report = Checker::run(
			$args[0] ?? '',
			array(
				'bust'    => (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'bust', false ),
				'timeout' => (int) ( $assoc_args['timeout'] ?? 15 ),
			)
		);
		if ( is_wp_error( $report ) ) {
			\WP_CLI::error( $report->get_error_message() );
			return;
		}

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		} else {
			$this->print_table( $report );
		}

		if ( 'error' === $report['verdict'] ) {
			\WP_CLI::halt( 1 );
		}
		\WP_CLI::halt( $report['counts']['blocker'] > 0 ? 2 : 0 );
	}

	/**
	 * Show the knowledge base entry for a cookie, header or constant.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Cookie name (PHPSESSID, wp_woocommerce_session_abc), header name (Vary) or constant (DONOTCACHEPAGE).
	 *
	 * ## EXAMPLES
	 *
	 *     wp cache-blockers explain PHPSESSID
	 *     wp cache-blockers explain DONOTCACHEPAGE
	 *
	 * @param array<int, string> $args Positional arguments.
	 */
	public function explain( array $args ): void {
		$kb       = Analyzer::load_kb();
		$analyzer = new Analyzer( $kb );
		$name     = (string) $args[0];
		$id       = '';
		foreach ( array( 'constant', 'header', 'api', 'cookie' ) as $kind ) {
			$id = $analyzer->match_kb( $kind, $name );
			if ( '' !== $id && 'unknown-cookie' !== $id ) {
				break;
			}
		}
		foreach ( $kb['entries'] as $entry ) {
			if ( $entry['id'] !== $id ) {
				continue;
			}
			\WP_CLI::line( \WP_CLI::colorize( '%B' . $entry['title'] . '%n' ) . ( '' !== $entry['owner'] ? ' (' . $entry['owner'] . ')' : '' ) );
			\WP_CLI::line( '' );
			\WP_CLI::line( 'Why: ' . $entry['why'] );
			\WP_CLI::line( 'Fix: ' . $entry['fix'] );
			foreach ( (array) $entry['cdn'] as $layer => $hint ) {
				\WP_CLI::line( str_pad( ucfirst( $layer ) . ':', 12 ) . $hint );
			}
			if ( 'unknown-cookie' === $id ) {
				\WP_CLI::warning( 'No specific entry for "' . $name . '"; showing the generic cookie entry.' );
			}
			return;
		}
		\WP_CLI::error( 'No knowledge base entry for "' . $name . '".' );
	}

	/**
	 * Human-readable report.
	 *
	 * @param array<string, mixed> $report Report.
	 */
	private function print_table( array $report ): void {
		$verdicts = array(
			'blocked'   => '%RBLOCKED%n',
			'warnings'  => '%YWARNINGS%n',
			'cacheable' => '%GCACHEABLE%n',
			'cached'    => '%GSERVED FROM CACHE%n',
			'error'     => '%RERROR%n',
		);
		\WP_CLI::line(
			\WP_CLI::colorize( $verdicts[ $report['verdict'] ] ) . sprintf(
				'  %s  HTTP %d  %d ms  %d blocker(s), %d warning(s)',
				$report['url'],
				$report['response']['status'],
				$report['response']['ms'],
				$report['counts']['blocker'],
				$report['counts']['warning']
			)
		);
		foreach ( $report['redirects'] as $hop ) {
			\WP_CLI::line( sprintf( '  followed %d redirect %s -> %s', $hop['status'], $hop['url'], $hop['to'] ) );
		}
		if ( ! $report['findings'] ) {
			return;
		}
		$rows = array();
		foreach ( $report['findings'] as $finding ) {
			$a      = $finding['attribution'] ?? null;
			$source = '-';
			$where  = '';
			if ( $a ) {
				if ( $a['component'] ) {
					$source = $a['component']['name'] . ' (' . $a['component']['type'] . ')';
				} elseif ( $a['candidates'] ) {
					$source = count( $a['candidates'] ) . ' candidates';
				}
				if ( isset( $a['call_site'] ) ) {
					$where = $a['call_site']['file'] . ':' . $a['call_site']['line'];
				} elseif ( ! empty( $a['candidates'][0]['name'] ) ) {
					$where = $a['candidates'][0]['name'] . ( isset( $a['hook'] ) ? ' on ' . $a['hook'] : '' );
				}
			}
			$rows[] = array(
				'severity'   => $finding['severity'],
				'finding'    => $finding['title'],
				'source'     => $source,
				'confidence' => $a ? $a['confidence'] . ' (' . $a['basis'] . ')' : '-',
				'where'      => $where,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'severity', 'finding', 'source', 'confidence', 'where' ) );
	}
}
