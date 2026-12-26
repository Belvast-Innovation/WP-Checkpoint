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
 * case or Unicode form (PathKey::collisions()). What that takes beyond the names themselves is mostly a cost of each
 * entry, whatever the length of its name (the map's bucket and its one-element list), and more on PHP before 8.2:
 * measured between 334 and 510 bytes an entry, for names of 8 to 30 bytes on PHP 7.4, 8.1 and 8.3, and more where a
 * count has just passed a power of two (512 an entry was not enough there before PHP 8.2). A directory with
 * more entries than the memory left has room for ended the request with PHP's memory error, in the middle of a tick
 * that then said nothing.
 *
 * So the names are read one by one, and every CHECK_EVERY names what the rest will take (needed()) is held against
 * what the limit leaves: when less is free, the reading stops and says which directory it was (TooManyEntries). No
 * fixed number of entries: a process with more memory lists more. Without a limit (memory_limit -1, or one that
 * cannot be read) nothing is checked. The same is asked on every listing of a directory, also the later ones that
 * only sort: a directory listed once may be refused in a later tick that began with less memory free.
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
	 * What one entry takes after a look, in bytes, beside its name: the list of names growing, and the map of the
	 * names' keys.
	 */
	const ENTRY_BYTES = 640;

	/**
	 * What must be free beyond that, in bytes: the names read before the next look, and the unit's own work.
	 */
	const HEADROOM = 4194304;

	/**
	 * What must be free once names are read, for them to be sorted and compared: ENTRY_BYTES an entry, twice the
	 * bytes of the names (their keys, and a margin), and HEADROOM. Held by a test that runs the sort and the
	 * comparison under exactly this without the headroom, for counts one past a power of two as well (there the
	 * list of names and the map both double, the old and the new held at once), on each PHP the tests run on (to
	 * within the 2 MiB pieces PHP takes memory in). Not covered: names whose key (PathKey::of()) is more than
	 * about twice as long as the name, as some non-ASCII names' are; a directory of almost only those may still
	 * need more than this.
	 *
	 * @param int $count Names read.
	 * @param int $bytes The bytes of the names.
	 * @return int Bytes.
	 */
	public static function needed( int $count, int $bytes ): int {
		return $count * self::ENTRY_BYTES + 2 * $bytes + self::HEADROOM;
	}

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
		$names = array();
		$count = 0;
		$bytes = 0;
		while ( false !== ( $entry = readdir( $handle ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- readdir()'s own idiom.
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$names[] = (string) $entry;
			++$count;
			$bytes += strlen( $entry );
			if ( $limit > 0 && 0 === $count % self::CHECK_EVERY ) {
				// What is free is told by what PHP has taken from the system (the limit is held against that), once it
				// has given back what it only keeps for later: memory an earlier listing of this directory freed
				// would count as taken otherwise, and a directory listed once would be refused on its next listing.
				if ( function_exists( 'gc_mem_caches' ) ) {
					gc_mem_caches();
				}
				if ( $limit - memory_get_usage( true ) < self::needed( $count, $bytes ) ) {
					closedir( $handle );
					throw new TooManyEntries( $dir, $count, $limit ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a job error with a path; the presenter cleans it.
				}
			}
		}
		closedir( $handle );
		return $names;
	}
}
