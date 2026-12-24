<?php
/**
 * Run as a process of its own (see ManifestTest): one text at the most values a manifest's text may hold, of a shape
 * that takes much memory for its values, read by Manifest::from_json() with 32 MiB more than the process holds
 * when the text is built. In a process of its own because the memory a long test run has already taken from the
 * system and freed again is room the read would use without it counting. Prints JSON: the count of commas and what
 * from_json() said; a read that needs more ends the process with a fatal error.
 *
 * Usage: php manifest-parts-child.php ordered|mixed|list
 *
 * @package WPCheckpoint
 */

require dirname( __DIR__, 2 ) . '/bootstrap.php';

use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Archive\ManifestError;

$shape = (string) ( $argv[1] ?? '' );
$json  = 'list' === $shape ? '{"a":[' : '{';
for ( $i = 0; $i <= Manifest::MAX_JSON_VALUES; $i++ ) {
	$json .= 0 === $i ? '' : ',';
	if ( 'ordered' === $shape ) {
		// Members whose names are numbers: reading the object as an array builds a second table for them.
		$json .= '"' . ( 100000 + $i ) . '":"zz"';
	} elseif ( 'mixed' === $shape ) {
		$json .= '"' . ( ( 100003 * $i ) % 1000003 ) . '":"zzzzzzzz"';
	} else {
		$json .= '"zz"';
	}
}
$json .= 'list' === $shape ? ']}' : '}';

gc_collect_cycles();
gc_mem_caches();
ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 32 * 1048576 ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- the bound this fixture is for.
$said = '';
try {
	Manifest::from_json( $json );
} catch ( ManifestError $e ) {
	$said = $e->getMessage();
}
echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- no WordPress here.
	array(
		'bytes'  => strlen( $json ),
		'commas' => substr_count( $json, ',' ),
		'said'   => $said,
	)
);
