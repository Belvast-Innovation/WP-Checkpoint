<?php
/**
 * What a backup's completeness says, in words.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Backups;

use WPCheckpoint\Archive\Completeness;
use WPCheckpoint\Files\NotHeldKinds;

defined( 'ABSPATH' ) || exit;

/**
 * The words for what Archive\Completeness::of() finds: each reason something is not in a backup, said as what it is
 * ("3 files or directories could not be read", "the plugins group was refused: it leads to the WordPress directory"),
 * never only "incomplete". The backup list, the notice, the details and WP-CLI all say it with these.
 */
final class CompletenessText {

	/**
	 * Why a backup is incomplete, one phrase per reason (none when it is complete).
	 *
	 * @param array{complete: bool, unread: int, left_out: int, not_held: int, groups: array<string, string>} $of Completeness::of().
	 * @return string[]
	 */
	public static function reasons( array $of ): array {
		$out = array();
		if ( $of['unread'] > 0 ) {
			/* translators: %d: number of files or directories */
			$out[] = sprintf( _n( '%d file or directory could not be read', '%d files or directories could not be read', $of['unread'], 'wp-checkpoint' ), $of['unread'] );
		}
		if ( $of['left_out'] > 0 ) {
			/* translators: %d: number of files or directories */
			$out[] = sprintf( _n( '%d file or directory was left out (a name a backup cannot hold, a path that is a content group\'s, or a file that changed or moved out of its directory while it was packed)', '%d files or directories were left out (names a backup cannot hold, paths that are a content group\'s, or files that changed or moved out of their directory while they were packed)', $of['left_out'], 'wp-checkpoint' ), $of['left_out'] );
		}
		foreach ( $of['groups'] as $group => $reason ) {
			$out[] = self::group( (string) $group, (string) $reason );
		}
		return $out;
	}

	/**
	 * What became of a content group that was not read.
	 *
	 * @param string $group  Group.
	 * @param string $reason Completeness::REASON_* ('' or a code this version does not know: said so).
	 * @return string
	 */
	public static function group( string $group, string $reason ): string {
		switch ( $reason ) {
			case Completeness::REASON_CANNOT_BE_READ:
				/* translators: %s: content group */
				return sprintf( __( 'the %s group could not be read', 'wp-checkpoint' ), $group );
			case Completeness::REASON_NOT_A_DIRECTORY:
				/* translators: %s: content group */
				return sprintf( __( 'the %s group was not backed up: its path is not a directory', 'wp-checkpoint' ), $group );
			case Completeness::REASON_REFUSED_SITE:
				/* translators: %s: content group */
				return sprintf( __( 'the %s group was refused: it is, or leads to, the WordPress directory or a directory that holds it', 'wp-checkpoint' ), $group );
			case Completeness::REASON_REFUSED_ROOT:
				/* translators: %s: content group */
				return sprintf( __( 'the %s group was refused: it is, or leads to, the root of the file system', 'wp-checkpoint' ), $group );
			case Completeness::REASON_REFUSED_STORAGE:
				/* translators: %s: content group */
				return sprintf( __( 'the %s group was refused: it lies in, or leads into, the storage directory of WP Checkpoint', 'wp-checkpoint' ), $group );
			case Completeness::REASON_REFUSED_CONTENT:
				/* translators: %s: content group */
				return sprintf( __( 'the %s group was refused: it is, or leads to, the content directory or a directory that holds it', 'wp-checkpoint' ), $group );
			case Completeness::REASON_REFUSED_SITE_UNKNOWN:
				/* translators: %s: content group */
				return sprintf( __( 'the %s group was refused: the WordPress directory could not be located to check where it leads', 'wp-checkpoint' ), $group );
			case Completeness::REASON_MERGED:
				/* translators: %s: content group */
				return sprintf( __( 'the %s group is the same directory as another group and is backed up as part of it', 'wp-checkpoint' ), $group );
			case Completeness::REASON_KEPT_CHANGING:
				/* translators: %s: content group */
				return sprintf( __( 'the %s group was not backed up: its directory kept changing while the backup was made', 'wp-checkpoint' ), $group );
			case '':
				/* translators: %s: content group */
				return sprintf( __( 'the backup does not say what became of the %s group', 'wp-checkpoint' ), $group );
			default:
				/* translators: %s: content group */
				return sprintf( __( 'the %s group was not backed up, for a reason this version of WP Checkpoint does not know', 'wp-checkpoint' ), $group );
		}
	}

	/**
	 * What a backup does not hold by the format's own rule (files.not_held), or '' when nothing.
	 *
	 * @param int $count How many.
	 * @return string
	 */
	public static function not_held( int $count ): string {
		if ( $count <= 0 ) {
			return '';
		}
		/* translators: 1: number of entries, 2: the kinds of entry a backup does not hold */
		return sprintf( _n( '%1$d entry is not in the backup: it is of a kind a backup does not hold (%2$s), and the backup is complete without it.', '%1$d entries are not in the backup: they are of a kind a backup does not hold (%2$s), and the backup is complete without them.', $count, 'wp-checkpoint' ), $count, NotHeldKinds::text() );
	}
}
