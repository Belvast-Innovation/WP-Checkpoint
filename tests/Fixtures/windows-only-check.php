<?php
/**
 * The Windows unit job's check that the tests only Windows runs did run there (Tests\Fixtures\WindowsOnly):
 *
 *   php tests/Fixtures/windows-only-check.php <junit file or directory> ...
 *
 * Every argument is a results file (--log-junit), or a directory whose *.xml files, at any depth, are read. All the
 * parts of the run are given together: a test is looked for in all of them. Exit status 0 when each listed test has
 * a result and none is a skip; 1 with one line for each that has not, also when no file was given or found.
 */

require __DIR__ . '/WindowsOnly.php';

use WPCheckpoint\Tests\Fixtures\WindowsOnly;

$files = array();
foreach ( array_slice( $argv, 1 ) as $given ) {
	if ( is_dir( $given ) ) {
		$entries = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $given, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $entries as $entry ) {
			if ( $entry->isFile() && 'xml' === strtolower( $entry->getExtension() ) ) {
				$files[] = $entry->getPathname();
			}
		}
	} else {
		$files[] = $given;
	}
}
sort( $files );
if ( array() === $files ) {
	fwrite( STDERR, "No results file was given or found: it cannot be told whether the tests only Windows runs did run.\n" );
	exit( 1 );
}
$results = array();
foreach ( $files as $file ) {
	$results[] = (string) @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unread file is reported as one.
}
$problems = WindowsOnly::problems( $results );
if ( array() !== $problems ) {
	fwrite( STDERR, "Tests only Windows runs that these results do not show as run:\n  " . implode( "\n  ", $problems ) . "\nRead: " . implode( ', ', $files ) . "\n" );
	exit( 1 );
}
echo 'Each of the ' . WindowsOnly::count() . ' tests only Windows runs has a result that is not a skip (' . count( $files ) . " results files read).\n";
foreach ( WindowsOnly::TESTS as $class => $names ) {
	foreach ( $names as $name ) {
		echo '  ' . $class . ( '*' === $name ? ' (the class)' : '::' . $name ) . "\n";
	}
}
exit( 0 );
