<?php
/**
 * What a restore says at its end, from the facts it recorded.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Files\NotHeldKinds;
use WPCheckpoint\Restore\StagingLayout;

defined( 'ABSPATH' ) || exit;

/**
 * The summary of a restore that ended with the restored site in place, said from the facts its steps recorded on the
 * job (JobContext::record(): options()['recorded']) each time it is shown, in the words of whoever looks: the job's
 * progress message holds 191 characters, and the summary can run to many times that. The swap stores only the
 * headline as the message, and records that it did (RECORD, the headline as stored); every view of the job
 * (JobPresenter::present(): the admin page, the REST API, wp wpcheckpoint job status and job run) shows the whole
 * summary when the message is still that headline, and a list (job list) the headline with where to see the rest.
 * A job without the record (one that ended before this was written) is shown as stored.
 */
final class RestoreSummary {

	/**
	 * The record that says the summary was said: the headline, as the swap stored it as the job's message.
	 */
	const RECORD = 'summary';

	/**
	 * The first line, which the job's message holds.
	 *
	 * @return string
	 */
	public static function headline(): string {
		return __( 'The restored site is in place.', 'wp-checkpoint' );
	}

	/**
	 * The summary of a restore, from what its steps recorded: the headline, then one line for each thing it says,
	 * only when read back as recorded (the groups are named by their fixed names, StagingLayout::GROUPS).
	 *
	 * @param array<string, mixed> $recorded The job's options()['recorded'].
	 * @return string
	 */
	public static function text( array $recorded ): string {
		$lines  = array( self::headline() );
		$mapped = $recorded['collations_mapped'] ?? null;
		if ( is_int( $mapped ) && $mapped > 0 ) {
			$lines[] = sprintf(
				/* translators: %d: how many collations */
				_n( '%d collation the backup uses was written under a name this server knows; the job log says which.', '%d collations the backup uses were written under names this server knows; the job log says which.', $mapped, 'wp-checkpoint' ),
				$mapped
			);
		}
		$kept = $recorded[ RestoreFilesPreflightStep::RECORD_KEPT ] ?? null;
		$kept = is_string( $kept ) && '' !== $kept ? array_values( array_intersect( StagingLayout::GROUPS, explode( ',', $kept ) ) ) : array();
		if ( array() !== $kept ) {
			$lines[] = sprintf(
				/* translators: %s: names of content directories, comma-separated */
				__( 'Not restored, and left as they were, as you chose: %s (the backup lists no file for them).', 'wp-checkpoint' ),
				implode( ', ', $kept )
			);
		}
		$emptied = $recorded[ RestoreFilesPreflightStep::RECORD_EMPTIED ] ?? null;
		$emptied = is_string( $emptied ) && '' !== $emptied ? array_values( array_intersect( StagingLayout::GROUPS, explode( ',', $emptied ) ) ) : array();
		// The plugins directory is never empty after a restore: this plugin's own copy is staged into it.
		$others = array_values( array_diff( $emptied, array( 'plugins' ) ) );
		if ( array() !== $others ) {
			$lines[] = sprintf(
				/* translators: %s: names of content directories, comma-separated */
				__( 'Restored empty, as in the backup, whose site had them empty: %s (what they held before was replaced).', 'wp-checkpoint' ),
				implode( ', ', $others )
			);
		}
		if ( in_array( 'plugins', $emptied, true ) ) {
			$lines[] = __( 'The plugins directory holds WP Checkpoint only: the backup, whose site had no plugin in it, has no file for it (what it held before was replaced).', 'wp-checkpoint' );
		}
		$skipped = $recorded[ RestoreFilesPreflightStep::RECORD_SKIPPED ] ?? null;
		if ( is_int( $skipped ) && $skipped > 0 ) {
			$lines[] = sprintf(
				/* translators: %d: number of paths */
				_n( '%d path of the backup was not restored: it belongs to none of this site\'s content directories; the job log says which.', '%d paths of the backup were not restored: they belong to none of this site\'s content directories; the job log names the first.', $skipped, 'wp-checkpoint' ),
				$skipped
			);
		}
		if ( 1 === ( $recorded[ RestoreFilesPreflightStep::RECORD_OTHER ] ?? null ) ) {
			$lines[] = __( 'In the content directory itself, only what the backup holds was replaced: files and directories there that the backup does not have are as they were.', 'wp-checkpoint' );
		}
		return implode( "\n", array_merge( $lines, self::let_go( $recorded ) ) );
	}

	/**
	 * What the restore option accept_not_held let go (RestoreFilesPreflightStep's RECORD_NOT_HELD, of which
	 * RECORD_NOT_HELD_UNNAMED are counted without a name that can be found on this site): the ones the backup names
	 * (this site had them when the restore looked, or they could not be shown to be gone: MissingPaths), which the
	 * job log lists, and the ones of which whether this site had them cannot be told, each said by its own count.
	 *
	 * @param array<string, mixed> $recorded The job's options()['recorded'].
	 * @return string[]
	 */
	private static function let_go( array $recorded ): array {
		$let_go = $recorded[ RestoreFilesPreflightStep::RECORD_NOT_HELD ] ?? null;
		if ( ! is_int( $let_go ) || $let_go <= 0 ) {
			return array();
		}
		$unnamed = $recorded[ RestoreFilesPreflightStep::RECORD_NOT_HELD_UNNAMED ] ?? null;
		$unnamed = is_int( $unnamed ) ? max( 0, min( $unnamed, $let_go ) ) : 0;
		$named   = $let_go - $unnamed;
		$kinds   = NotHeldKinds::text();
		$lines   = array();
		if ( $named > 0 ) {
			$lines[] = sprintf(
				/* translators: 1: number of files and directories, 2: what can be told of them (MissingPaths), 3: the kinds of entry a backup does not hold */
				_n(
					'%1$d file or directory is missing after the restore (%2$s): it is of a kind a backup does not hold (%3$s), and the restore option accept_not_held let this restore go on without it. It was moved aside with the directory the restore replaced; the job log lists it.',
					'%1$d files and directories are missing after the restore (%2$s): they are of a kind a backup does not hold (%3$s), and the restore option accept_not_held let this restore go on without them. They were moved aside with the directories the restore replaced; the job log lists them one by one.',
					$named,
					'wp-checkpoint'
				),
				$named,
				MissingPaths::named( $named ),
				$kinds
			);
		}
		if ( $unnamed > 0 ) {
			$lines[] = $named > 0
				? sprintf(
					/* translators: 1: number of files and directories, 2: the kinds of entry a backup does not hold */
					_n(
						'%1$d more of a kind a backup does not hold (%2$s) may be missing too: the backup counts it without a name it can be found by on this site, so whether this site had it cannot be told, and the job log cannot list it.',
						'%1$d more of a kind a backup does not hold (%2$s) may be missing too: the backup counts them without names they can be found by on this site, so whether this site had them cannot be told, and the job log cannot list them.',
						$unnamed,
						'wp-checkpoint'
					),
					$unnamed,
					$kinds
				)
				: sprintf(
					/* translators: 1: number of files and directories, 2: the kinds of entry a backup does not hold */
					_n(
						'%1$d file or directory of a kind a backup does not hold (%2$s) may be missing after the restore: the backup counts it without a name it can be found by on this site, so whether this site had it cannot be told, and the job log cannot list it. The restore option accept_not_held let this restore go on without it.',
						'%1$d files and directories of a kind a backup does not hold (%2$s) may be missing after the restore: the backup counts them without names they can be found by on this site, so whether this site had them cannot be told, and the job log cannot list them. The restore option accept_not_held let this restore go on without them.',
						$unnamed,
						'wp-checkpoint'
					),
					$unnamed,
					$kinds
				);
		}
		return $lines;
	}

	/**
	 * The summary of a job, when it completed and its message is still the headline its swap recorded (RECORD); null
	 * otherwise, and the job is shown as stored: one that ended before the record was written, one whose message
	 * changed since (an undo given up after it, say), one whose options cannot be read. The record is what says it is a
	 * restore's: only SwapStep::completed() writes it (a type's id would not: a restore's steps can run under another
	 * type's, as the tests' do).
	 *
	 * @param Job $job Job.
	 * @return string|null
	 */
	public static function for_job( Job $job ): ?string {
		if ( Job::COMPLETED !== $job->status ) {
			return null;
		}
		$recorded = $job->options['recorded'] ?? null;
		if ( ! is_array( $recorded ) || ! is_string( $recorded[ self::RECORD ] ?? null ) || $recorded[ self::RECORD ] !== $job->progress_message ) {
			return null;
		}
		return self::text( $recorded );
	}

	/**
	 * A summary as a list shows it: its first line, and when there is more, where to see it.
	 *
	 * @param int    $id      Job id.
	 * @param string $summary for_job().
	 * @return string
	 */
	public static function listed( int $id, string $summary ): string {
		$lines = explode( "\n", $summary );
		if ( count( $lines ) < 2 ) {
			return $summary;
		}
		/* translators: 1: the summary's first line, 2: job id */
		return sprintf( __( '%1$s (wp wpcheckpoint job status %2$d shows the full summary)', 'wp-checkpoint' ), $lines[0], $id );
	}
}
