<?php
/**
 * Compares captured reports with the expectations in scenarios.json.
 *
 * Usage: php tests/e2e/assert.php <scenarios.json> <reports-dir>
 * Reads <reports-dir>/<id>.json and <reports-dir>/<id>.exit, writes <reports-dir>/../assertions.json,
 * prints one line per check, exits 1 when any check fails.
 *
 * Precision is checked too: every blocker or warning in a report must be listed in the expectation,
 * so a fixture that gets blamed for something it did not do fails the run.
 *
 * @package CacheBlockers
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride

if ( 3 !== $argc ) {
	fwrite( STDERR, "usage: php assert.php <scenarios.json> <reports-dir>\n" );
	exit( 64 );
}

$spec    = json_decode( (string) file_get_contents( $argv[1] ), true );
$dir     = rtrim( $argv[2], '/' );
$results = array();
$failed  = 0;

foreach ( $spec['scenarios'] as $scenario ) {
	$id     = $scenario['id'];
	$expect = $scenario['expect'];
	$errors = array();
	$report = json_decode( (string) @file_get_contents( "$dir/$id.json" ), true );
	$exit   = (int) trim( (string) @file_get_contents( "$dir/$id.exit" ) );

	if ( ! is_array( $report ) ) {
		$errors[] = 'no report';
	} else {
		if ( $report['verdict'] !== $expect['verdict'] ) {
			$errors[] = "verdict {$report['verdict']} != {$expect['verdict']}";
		}
		if ( $exit !== $expect['exit'] ) {
			$errors[] = "exit $exit != {$expect['exit']}";
		}
		if ( empty( $report['trace']['captured'] ) ) {
			$errors[] = 'trace not captured';
		}
		$by_id = array();
		foreach ( $report['findings'] as $finding ) {
			$by_id[ $finding['id'] ] = $finding;
			if ( 'info' !== $finding['severity'] && ! isset( $expect['findings'][ $finding['id'] ] ) ) {
				$errors[] = "unexpected {$finding['severity']} {$finding['id']}";
			}
		}
		foreach ( $expect['findings'] as $fid => $want ) {
			if ( ! isset( $by_id[ $fid ] ) ) {
				$errors[] = "missing $fid";
				continue;
			}
			$f = $by_id[ $fid ];
			$a = $f['attribution'] ?? array();
			$c = $a['component'] ?? null;
			$checks = array(
				'severity'   => $f['severity'],
				'confidence' => $a['confidence'] ?? null,
				'basis'      => $a['basis'] ?? null,
				'hook'       => $a['hook'] ?? null,
				'kb'         => $f['kb']['id'] ?? null,
				'component'  => $c ? $c['type'] . ':' . $c['slug'] : null,
			);
			foreach ( $checks as $key => $got ) {
				if ( isset( $want[ $key ] ) && $want[ $key ] !== $got ) {
					$errors[] = "$fid.$key " . var_export( $got, true ) . " != {$want[$key]}";
				}
			}
			if ( isset( $want['candidate'] ) ) {
				$found = false;
				foreach ( $a['candidates'] ?? array() as $candidate ) {
					$found = $found || ( $candidate['component']['type'] . ':' . $candidate['component']['slug'] ) === $want['candidate'];
				}
				if ( ! $found ) {
					$errors[] = "$fid has no candidate {$want['candidate']}";
				}
			}
		}
	}

	$ok        = ! $errors;
	$failed   += $ok ? 0 : 1;
	$results[] = array(
		'id'       => $id,
		'pass'     => $ok,
		'errors'   => $errors,
		'verdict'  => $report['verdict'] ?? null,
		'exit'     => $exit,
		'trace_ms' => $report['trace']['duration_ms'] ?? null,
		'hooks'    => $report['trace']['stats']['hooks'] ?? null,
	);
	printf( "%s %-20s %s\n", $ok ? 'PASS' : 'FAIL', $id, $ok ? '' : implode( '; ', $errors ) );
}

file_put_contents( dirname( $dir ) . '/assertions.json', json_encode( $results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
printf( "%d/%d scenarios passed\n", count( $results ) - $failed, count( $results ) );
exit( $failed ? 1 : 0 );
