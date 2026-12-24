<?php
/**
 * A directory has more entries than the file scan can list within this process's memory.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by DirectoryNames::of(). Not a failure that passes by itself (the directory and the limit stay), so the job
 * fails with this text (the path is masked where the text leaves the engine); a run that begins with more memory
 * free may list the same directory.
 */
final class TooManyEntries extends \RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param string $dir   The directory.
	 * @param int    $count The entries read when the reading stopped.
	 * @param int    $limit The memory limit, in bytes.
	 */
	public function __construct( string $dir, int $count, int $limit ) {
		parent::__construct(
			sprintf(
				'The directory %1$s holds more entries (%2$d read so far) than can be listed for a backup within the memory limit of this PHP process (%3$d MB). Raise memory_limit, or exclude that directory from the backup (or leave its group out), then start again.',
				$dir,
				$count,
				(int) round( $limit / 1048576 )
			)
		);
	}
}
