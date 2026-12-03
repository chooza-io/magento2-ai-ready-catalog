<?php
/**
 * Runs the shared catalog-quality fixtures through the PHP evaluator.
 *
 *   php run-fixtures.php          checks every expected status, score and count; exit 1 on a mismatch
 *   php run-fixtures.php --json   prints the PHP results per fixture (the TypeScript test compares them)
 *
 * Plain PHP 7.4+ so it runs inside each extension copy.
 *
 * @package ChoozaCatalogQuality
 */

namespace Chooza\AiReadyCatalog\Model\CatalogQuality;

// GENERATED from Chooza's shared catalog-quality rules. Do not edit.

// phpcs:disable -- CLI test runner, not shipped in a plugin build.

// Command line only: never from a web request, even where an extension's files are reachable.
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

// Paths (the sync script rewrites this line for each extension's layout).
$paths = array( 'evaluator' => __DIR__ . '/../../Model/CatalogQuality/Evaluator.php', 'rules' => __DIR__ . '/../../Model/CatalogQuality/rules.json', 'fixtures' => __DIR__ . '/fixtures' );

require_once $paths['evaluator'];

$evaluator = Evaluator::from_file( $paths['rules'] );
$files     = glob( $paths['fixtures'] . '/*.json' );
sort( $files );

$json_mode = in_array( '--json', $argv, true );
$results   = array();
$failures  = array();
$checks    = 0;

foreach ( $files as $file ) {
	$fixture = json_decode( (string) file_get_contents( $file ), true );
	$name    = $fixture['name'];
	$catalog = $evaluator->evaluate_catalog( $fixture['products'] );
	$results[ $name ] = $catalog;

	$by_id = array();
	foreach ( $catalog['results'] as $result ) {
		$by_id[ $result['id'] ] = $result;
	}
	foreach ( $fixture['expected']['products'] as $id => $expected ) {
		foreach ( $expected['statuses'] as $rule => $status ) {
			++$checks;
			$actual = $by_id[ $id ]['statuses'][ $rule ] ?? '(none)';
			if ( $actual !== $status ) {
				$failures[] = "$name / $id / $rule: expected $status, got $actual";
			}
		}
		if ( array_key_exists( 'score', $expected ) ) {
			++$checks;
			if ( $by_id[ $id ]['score'] !== $expected['score'] ) {
				$failures[] = "$name / $id: expected score " . var_export( $expected['score'], true ) . ', got ' . var_export( $by_id[ $id ]['score'], true );
			}
		}
	}
	foreach ( $fixture['expected']['catalog'] ?? array() as $key => $value ) {
		if ( 'issues' === $key ) {
			foreach ( $value as $rule => $count ) {
				++$checks;
				if ( $catalog['issues'][ $rule ] !== $count ) {
					$failures[] = "$name / catalog / $rule: expected " . json_encode( $count ) . ', got ' . json_encode( $catalog['issues'][ $rule ] );
				}
			}
			continue;
		}
		++$checks;
		if ( $catalog[ $key ] !== $value ) {
			$failures[] = "$name / catalog / $key: expected " . var_export( $value, true ) . ', got ' . var_export( $catalog[ $key ], true );
		}
	}
}

if ( $json_mode ) {
	echo json_encode( $results, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
	exit( 0 );
}
if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	fwrite( STDERR, count( $failures ) . " of $checks checks failed\n" );
	exit( 1 );
}
echo "All $checks checks passed across " . count( $files ) . " fixtures\n";
