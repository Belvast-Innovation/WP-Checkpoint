<?php
/**
 * The restore's own connection does not read what WordPress writes.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * The job row WordPress wrote is not in the database the restore's own connection (wp-config.php's settings) reads
 * (SameData::prove()). A final failure: retrying cannot change where the site's database drop-in sends queries.
 */
final class NotSameData extends \RuntimeException {
}
