<?php
/**
 * Knowledge base integrity.
 *
 * @package CacheBlockers
 */

use CacheBlockers\Analyzer;
use PHPUnit\Framework\TestCase;

/**
 * Knowledge base tests.
 */
final class KnowledgeBaseTest extends TestCase {

	public function test_entries_are_complete_and_unique(): void {
		$kb  = Analyzer::load_kb();
		$ids = array();
		$this->assertGreaterThan( 15, count( $kb['entries'] ) );
		foreach ( $kb['entries'] as $entry ) {
			foreach ( array( 'id', 'kind', 'match', 'owner', 'title', 'why', 'fix', 'cdn', 'refs' ) as $key ) {
				$this->assertArrayHasKey( $key, $entry, $entry['id'] ?? '?' );
			}
			$this->assertNotContains( $entry['id'], $ids );
			$ids[] = $entry['id'];
			foreach ( $entry['match'] as $rule ) {
				$this->assertMatchesRegularExpression( '/^(exact|prefix):\S+$/', $rule );
			}
			foreach ( $entry['refs'] as $ref ) {
				$this->assertStringStartsWith( 'https://', $ref );
			}
			if ( 'context' !== $entry['kind'] ) {
				$this->assertSame( array( 'cloudflare', 'litespeed', 'nginx', 'varnish' ), self::sorted_keys( $entry['cdn'] ), $entry['id'] );
			}
		}
	}

	public function test_every_entry_the_analyzer_names_exists(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-analyzer.php' );
		preg_match_all( "/'kb_id'\s*=>\s*'([a-z-]+)'/", $source, $m );
		preg_match_all( "/'(php-session|unknown-cookie)'/", $source, $m2 );
		$ids = array_column( Analyzer::load_kb()['entries'], 'id' );
		foreach ( array_unique( array_merge( $m[1], $m2[1] ) ) as $id ) {
			$this->assertContains( $id, $ids );
		}
	}

	/**
	 * Sorted keys.
	 *
	 * @param array<string, string> $a Array.
	 * @return string[]
	 */
	private static function sorted_keys( array $a ): array {
		$k = array_keys( $a );
		sort( $k );
		return $k;
	}
}
