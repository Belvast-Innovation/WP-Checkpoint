<?php
/**
 * The restore's own connection does not read what WordPress writes.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * The job row WordPress wrote was not read over the restore's own connection (wp-config.php's settings) in the time
 * SameData::prove() gives it. Not a final failure (Runner::failure_of() does not know it): not read in a given time
 * is no proof that it never will be, and a retry proves it again where it stopped.
 */
final class NotSameData extends \RuntimeException {
}
