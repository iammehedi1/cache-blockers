<?php
/**
 * Builds the GitHub Pages demo from this commit's CI captures.
 * Usage: php site/build.php <capture-dir> <out-dir>
 *
 * @package CacheBlockers
 */

// phpcs:ignoreFile -- build script, not plugin runtime.

$root    = dirname( __DIR__ );
$capture = rtrim( $argv[1], '/' );
$out     = rtrim( $argv[2], '/' );
@mkdir( "$out/assets/fonts", 0777, true );
@mkdir( "$out/data", 0777, true );

foreach ( array( 'index.html', 'demo.js', 'site.css' ) as $f ) {
	copy( "$root/site/$f", "$out/$f" );
}
foreach ( array( 'panel.js', 'panel.css', 'fonts/archivo-latin.woff2', 'fonts/archivo-latin-ext.woff2', 'fonts/OFL.txt' ) as $f ) {
	copy( "$root/assets/$f", "$out/assets/$f" );
}

$spec  = json_decode( file_get_contents( "$root/tests/e2e/scenarios.json" ), true );
$cells = array();
foreach ( glob( "$capture/e2e-*", GLOB_ONLYDIR ) ?: array() as $dir ) {
	$cell = array(
		'name'      => substr( basename( $dir ), 4 ),
		'wordpress' => trim( (string) @file_get_contents( "$dir/wordpress-version.txt" ) ),
		'php'       => trim( (string) @file_get_contents( "$dir/php-version.txt" ) ),
		'results'   => json_decode( (string) @file_get_contents( "$dir/assertions.json" ), true ) ?: array(),
		'security'  => array_values( array_filter( array_map( 'trim', file_exists( "$dir/security.txt" ) ? file( "$dir/security.txt" ) : array() ) ) ),
		'overhead'  => json_decode( (string) @file_get_contents( "$dir/overhead.json" ), true ),
		'dir'       => $dir,
	);
	$cells[] = $cell;
}
// Reports shown in the demo come from the primary cell (PHP 8.3, latest WordPress), else the first cell.
$primary = null;
foreach ( $cells as $cell ) {
	if ( false !== strpos( $cell['name'], 'php8.3' ) ) {
		$primary = $cell;
	}
}
$primary = $primary ?: ( $cells[0] ?? null );

$scenarios = array();
foreach ( $spec['scenarios'] as $s ) {
	$report = $primary ? json_decode( (string) @file_get_contents( $primary['dir'] . '/reports/' . $s['id'] . '.json' ), true ) : null;
	if ( ! $report ) {
		continue;
	}
	$scenarios[] = array(
		'id'     => $s['id'],
		'title'  => $s['title'],
		'story'  => $s['story'],
		'path'   => $s['path'],
		'report' => $report,
	);
}
foreach ( $cells as &$cell ) {
	unset( $cell['dir'] );
}
file_put_contents(
	"$out/data/reports.json",
	json_encode(
		array(
			'commit'    => getenv( 'COMMIT_SHA' ) ?: 'local',
			'run_url'   => getenv( 'RUN_URL' ) ?: '',
			'built_at'  => gmdate( 'Y-m-d H:i' ) . ' UTC',
			'primary'   => $primary['name'] ?? null,
			'cells'     => $cells,
			'scenarios' => $scenarios,
		),
		JSON_UNESCAPED_SLASHES
	)
);
printf( "site built: %d scenarios, %d matrix cells\n", count( $scenarios ), count( $cells ) );
