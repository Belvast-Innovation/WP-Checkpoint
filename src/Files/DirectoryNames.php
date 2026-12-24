<?php
/**
 * The names in one directory, read for the file scan within the memory this process has.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Files;

use WPCheckpoint\Jobs\Budget;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- a directory that cannot be opened is an answer here, not an error to print.

/**
 * The scan lists a directory whole: it sorts the names, and on its first visit looks for names that differ only in
 * case or Unicode form (PathKey::collisions()), which takes about five times the memory of the names themselves
 * (measured: 81 bytes a name read, 406 at the peak, for names of 30 bytes). A directory with more entries than that
 * leaves room for ended the request with PHP's memory error, in the middle of a tick that then said nothing.
 *
 * So the names are read one by one, and every CHECK_EVERY names the memory they took so far is held against what
 * the limit leaves: when less is free than NEEDED_TIMES what the names took plus HEADROOM, the reading stops and
 * says which directory it was (TooManyEntries). No fixed number of entries: a process with more memory lists more.
 * Without a limit (memory_limit -1, or one that cannot be read) nothing is checked.
 *
 * Not bounded here: the time a directory takes, and the listing again each time the scan comes back to a directory
 * from one inside it.
 */
final class DirectoryNames {

	/**
	 * How often the memory is looked at, in names read.
	 */
	const CHECK_EVERY = 1024;

	/**
	 * What must be free, in times of what the names read so far took: the sort and the map of the names' keys.
	 */
	const NEEDED_TIMES = 4;

	/**
	 * What must be free beyond that, in bytes.
	 */
	const HEADROOM = 8388608;

	/**
	 * The names in a directory, without "." and "..", in the order the file system gives them.
	 *
	 * @param string   $dir   Directory.
	 * @param int|null $limit The memory limit in bytes (-1 or 0: none); null: this process's memory_limit.
	 * @return string[]|null Null when the directory cannot be opened.
	 * @throws TooManyEntries When the directory has more entries than the memory left can list and compare.
	 */
	public static function of( string $dir, ?int $limit = null ) {
		$handle = '' === $dir ? false : @opendir( $dir );
		if ( false === $handle ) {
			return null;
		}
		$limit = null === $limit ? Budget::ini_bytes( (string) ini_get( 'memory_limit' ) ) : $limit;
		$start = memory_get_usage();
		$names = array();
		$count = 0;
		while ( false !== ( $entry = readdir( $handle ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- readdir()'s own idiom.
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$names[] = (string) $entry;
			++$count;
			if ( $limit > 0 && 0 === $count % self::CHECK_EVERY ) {
				// What is free is told by what PHP has taken from the system (the limit is held against that).
				if ( $limit - memory_get_usage( true ) < self::NEEDED_TIMES * max( 0, memory_get_usage() - $start ) + self::HEADROOM ) {
					closedir( $handle );
					throw new TooManyEntries( $dir, $count, $limit ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a job error with a path; the presenter cleans it.
				}
			}
		}
		closedir( $handle );
		return $names;
	}
}
