<?php
/**
 * What can be told of the paths a restore would leave missing, in words.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * The paths the files preflight counts as missing after a restore (RestoreFilesPreflightStep::judge_page()) are of
 * two sorts, and every place that speaks of them says it the same way, from here: the ones the backup names, which
 * this site had when the restore looked, or which could not be shown to be gone (a directory too large to list
 * whole, or one that could not be listed: Paths::positively_gone() is not given an answer; or a name the backup shows
 * in place of one it cannot hold, whose being gone proves nothing of the real one: as_shown()); and the ones the
 * backup counts without a name they can be found by on this site, of which whether this site had them cannot be told.
 * The ones of the first sort are missing after the restore whether or not they were there; the second may be. The
 * question (QuestionText), the restore's summary (RestoreSummary), the refusal of a restore nobody attends
 * (RestoreAsk), the stop and the job log (RestoreFilesPreflightStep) take the words from here. Written twice, the
 * translatable literals and the English ones (the job log and the texts that are not translated); MissingPathsTest
 * holds them equal.
 */
final class MissingPaths {

	/**
	 * Of one the backup names, in English.
	 */
	const ENGLISH_ONE = 'this site had it when the restore looked, or it could not be shown to be gone';

	/**
	 * Of more than one the backup names, in English.
	 */
	const ENGLISH_MANY = 'this site had them when the restore looked, or they could not be shown to be gone';

	/**
	 * The two sorts together, in English, for the texts that speak of all of them.
	 */
	const ENGLISH_BOTH = 'the ones the backup names (' . self::ENGLISH_MANY . ') and any it counts without a name they can be found by on this site (whether this site had those cannot be told)';

	/**
	 * What can be told of the ones the backup names, translated: to go in parentheses after the count.
	 *
	 * @param int $count How many.
	 * @return string
	 */
	public static function named( int $count ): string {
		return _n( 'this site had it when the restore looked, or it could not be shown to be gone', 'this site had them when the restore looked, or they could not be shown to be gone', $count, 'wp-checkpoint' );
	}

	/**
	 * The same, in English.
	 *
	 * @param int $count How many.
	 * @return string
	 */
	public static function english( int $count ): string {
		return 1 === $count ? self::ENGLISH_ONE : self::ENGLISH_MANY;
	}
}
