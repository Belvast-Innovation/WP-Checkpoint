<?php
/**
 * Whether a backup is complete, as its manifest says.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Archive;

/**
 * A backup's completeness is not a field of its own: it follows from what the manifest records of what is not in
 * the archive. Incomplete when any holds: entries could not be read (files.unread), entries could be read and were
 * left out for another reason (files.left_out), or a content group was not read for a reason that counts
 * (files.groups.<group>.reason). Entries of a kind the format does not hold (files.not_held) do not count. A
 * manifest without files.unread (written before it was) does not say: not known.
 *
 * The reason codes are here and nowhere else, each with whether it counts: the writer (Files\ScanRoots,
 * Files\FileScanner) names them by these constants, and a test lists every one (a code added without being placed
 * in INCOMPLETE fails it).
 */
final class Completeness {

	/** The group's directory (or where it leads, as a link) cannot be listed, entered or looked at. */
	const REASON_CANNOT_BE_READ = 'cannot-be-read';
	/** Something else than a directory is at the group's path (a file, a special file, a link to one). */
	const REASON_NOT_A_DIRECTORY = 'not-a-directory';
	/** It is, or leads to, the WordPress directory or a directory that holds it. */
	const REASON_REFUSED_SITE = 'refused-site';
	/** It is, or leads to, the root of a file system. */
	const REASON_REFUSED_ROOT = 'refused-root';
	/** It lies in, or leads into, the plugin's storage directory. */
	const REASON_REFUSED_STORAGE = 'refused-storage';
	/** It is, or leads to, the content directory or a directory that holds it. */
	const REASON_REFUSED_CONTENT = 'refused-content';
	/** The WordPress directory could not be located to check where it leads. */
	const REASON_REFUSED_SITE_UNKNOWN = 'refused-site-unknown';
	/** It is the same directory as another group's, whose files hold it. */
	const REASON_MERGED = 'merged';
	/** Where it is, or where it leads, kept changing while the backup listed the files: none of it was listed. */
	const REASON_KEPT_CHANGING = 'kept-changing';

	/**
	 * Each reason code, and whether a group not read for it makes the backup incomplete: something the site has is
	 * not in the backup, and a restore cannot bring it back. Only a group backed up as part of another does not.
	 */
	const INCOMPLETE = array(
		self::REASON_CANNOT_BE_READ       => true,
		self::REASON_NOT_A_DIRECTORY      => true,
		self::REASON_REFUSED_SITE         => true,
		self::REASON_REFUSED_ROOT         => true,
		self::REASON_REFUSED_STORAGE      => true,
		self::REASON_REFUSED_CONTENT      => true,
		self::REASON_REFUSED_SITE_UNKNOWN => true,
		self::REASON_MERGED               => false,
		self::REASON_KEPT_CHANGING        => true,
	);

	/**
	 * Whether a group not read for this reason makes a backup incomplete. A code this version does not know (a later
	 * version's), or none at all for a group not read, counts: the direction that says more.
	 *
	 * @param string $reason Reason code ('' when the manifest gives none).
	 * @return bool
	 */
	public static function counts( string $reason ): bool {
		return self::INCOMPLETE[ $reason ] ?? true;
	}

	/**
	 * What a manifest says of its backup's completeness, or null when it does not say (no files.unread).
	 *
	 * @param Manifest $manifest Manifest.
	 * @return array{complete: bool, unread: int, left_out: int, not_held: int, groups: array<string, string>}|null
	 *         groups: each group not read for a reason that counts, with its code ('' when the manifest gives none).
	 */
	public static function of( Manifest $manifest ) {
		$unread = $manifest->unread();
		if ( null === $unread ) {
			return null;
		}
		$left_out = $manifest->left_out();
		$not_held = $manifest->not_held();
		$reasons  = $manifest->group_reasons_declared();
		$groups   = array();
		foreach ( (array) $manifest->group_states_declared() as $group => $state ) {
			$reason = $reasons[ $group ] ?? '';
			// A group not read, one with a reason, or one in a state this version does not know (a later version's):
			// counted unless its reason is one that does not count (the direction that says more).
			$unknown = ! in_array( $state, Manifest::GROUP_STATES, true );
			if ( ( Manifest::GROUP_UNREAD === $state || '' !== $reason || $unknown ) && self::counts( $reason ) ) {
				$groups[ (string) $group ] = $reason;
			}
		}
		$left = null === $left_out ? 0 : (int) $left_out['count'];
		return array(
			'complete' => 0 === (int) $unread['count'] && 0 === $left && array() === $groups,
			'unread'   => (int) $unread['count'],
			'left_out' => $left,
			'not_held' => null === $not_held ? 0 : (int) $not_held['count'],
			'groups'   => $groups,
		);
	}
}
