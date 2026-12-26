<?php
/**
 * Run as a process of its own (see DirectoryNamesTest): lists one directory the way the file scan does on its first
 * visit (the names, sorted, then the names that differ only in case or Unicode form), under a memory limit of what
 * the process holds plus the megabytes given. In a process of its own because the limit must be a real one.
 *
 * Prints "listed <count>" or "too many <count>"; a listing that needs more memory than the limit ends the process
 * with PHP's fatal error instead. With "unbounded", the names are read without the check (the control: that the
 * directory and the limit are such that the check is what saves the process).
 *
 * With "scanner", the file scan itself runs over the directory (FileScanner::scan_unit() until done) and prints
 * "scanned <files>", or "too many <count>" when its listing was refused.
 *
 * With "synthetic", no directory is read (see below).
 *
 * Usage: php directory-names-child.php <directory> <megabytes> [unbounded|scanner]
 *        php directory-names-child.php - 0 synthetic <count> <length> [divisor]
 *
 * @package WPCheckpoint
 */

require dirname( __DIR__, 2 ) . '/bootstrap.php';

use WPCheckpoint\Files\DirectoryNames;
use WPCheckpoint\Files\Exclusions;
use WPCheckpoint\Files\FileScanner;
use WPCheckpoint\Files\PathKey;
use WPCheckpoint\Files\TooManyEntries;

$dir       = (string) ( $argv[1] ?? '' );
$megabytes = (int) ( $argv[2] ?? 0 );
$unbounded = 'unbounded' === ( $argv[3] ?? '' );

if ( 'synthetic' === ( $argv[3] ?? '' ) ) {
	// No directory: <count> names of <length> bytes made here as a directory's are read, then sorted and compared as
	// the scan does. The limit is set where the reading last looks at the memory (the last multiple of
	// DirectoryNames::CHECK_EVERY): what the process holds then, plus what DirectoryNames::needed() says of the names
	// read so far without its headroom (nothing else is done here that the headroom is for), divided by <divisor>.
	// The names after that look are read under the limit, as they are in the scan. Prints "fits <count>"; needs
	// more than that, and the process ends with PHP's fatal error.
	$count   = (int) ( $argv[4] ?? 0 );
	$length  = max( 5, (int) ( $argv[5] ?? 8 ) );
	$divisor = max( 1, (int) ( $argv[6] ?? 1 ) );
	$looked  = $count - ( $count % DirectoryNames::CHECK_EVERY );
	if ( $looked < 1 ) {
		echo "no look: fewer names than one look\n"; // No limit would be set: it would fit whatever the rule.
		exit( 3 );
	}
	$names   = array();
	for ( $i = $count - 1; $i >= 0; $i-- ) {
		$names[] = str_pad( dechex( $i ), $length, '0', STR_PAD_LEFT ); // Not sprintf(): its strings keep a larger allocation than a name read has.
		if ( count( $names ) === $looked ) {
			gc_collect_cycles();
			gc_mem_caches();
			ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + intdiv( DirectoryNames::needed( $looked, $looked * $length ) - DirectoryNames::HEADROOM, $divisor ) ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- the bound this fixture is for.
		}
	}
	sort( $names, SORT_STRING );
	PathKey::collisions( $names );
	echo 'fits ', count( $names ), "\n";
	exit( 0 );
}

gc_collect_cycles();
gc_mem_caches();
ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + $megabytes * 1048576 ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- the bound this fixture is for.

try {
	if ( 'scanner' === ( $argv[3] ?? '' ) ) {
		// The scan itself, over the directory as a content group's own: what it says when the listing is refused.
		$scanner = new FileScanner( array( array( 'group' => 'uploads', 'path' => $dir, 'prefix' => 'wp-content/uploads' ) ), new Exclusions( array(), array() ) );
		$state   = FileScanner::initial_state();
		$files   = 0;
		while ( empty( $state['done'] ) ) {
			$state = $scanner->scan_unit(
				$state,
				static function () use ( &$files ): void {
					++$files;
				}
			);
		}
		echo 'scanned ', $files, "\n";
		exit( 0 );
	}
	$names = DirectoryNames::of( $dir, $unbounded ? -1 : null );
} catch ( TooManyEntries $e ) {
	preg_match( '/\((\d+) read so far\)/', $e->getMessage(), $m );
	echo 'too many ', (int) ( $m[1] ?? 0 ), "\n";
	exit( 0 );
}
if ( null === $names ) {
	echo "not opened\n";
	exit( 0 );
}
sort( $names, SORT_STRING );
PathKey::collisions( $names );
echo 'listed ', count( $names ), "\n";
