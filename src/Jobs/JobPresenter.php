<?php
/**
 * Shapes a job for the REST API, WP-CLI and the admin page.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Support\Directories;
use WPCheckpoint\Support\Environment;
use WPCheckpoint\Support\Paths;
use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Support\Report;
use WPCheckpoint\Support\TextMask;
use WPCheckpoint\Support\Utf8;

defined( 'ABSPATH' ) || exit;

/**
 * Every text that leaves the job engine (progress message, last error, step
 * label, log tail) goes through one pipeline: UTF-8 scrub (a cut multibyte
 * character would make json_encode fail), Redactor (credentials, e-mail
 * addresses, database names in remote errors), then path and host
 * placeholders (site identity). A masking failure yields a fixed text.
 * storage_path and the cursor are never exposed.
 */
final class JobPresenter {

	/**
	 * A job that stood still this long, with nothing waiting and nothing holding it, is reported as stalled.
	 */
	const STALL_SECONDS = 600;

	/**
	 * The pipeline every text goes through (TextMask::clean()).
	 *
	 * @var TextMask
	 */
	private $mask;

	/**
	 * Job types (labels).
	 *
	 * @var JobTypes
	 */
	private $types;

	/**
	 * Storage directories: logs are read from the current directory only.
	 *
	 * @var Directories
	 */
	private $directories;

	/**
	 * Lookup of a job that holds the site and is managed elsewhere: function( int $id ): array|null
	 * (JobActions::held_elsewhere()), or null for none (with_held()).
	 *
	 * @var callable|null
	 */
	private $held = null;

	/**
	 * The lookup present() uses for a job that holds the site and is managed elsewhere (the plugin wires
	 * JobActions::held_elsewhere(); it is not a constructor argument because JobActions is built after the presenter).
	 *
	 * @param callable $lookup function( int $id ): array{job: Job, assessment: array<string, mixed>}|null.
	 * @return void
	 */
	public function with_held( callable $lookup ): void {
		$this->held = $lookup;
	}

	/**
	 * Constructor.
	 *
	 * @param Redactor                                                        $redactor    Redactor.
	 * @param JobTypes                                                        $types       Job types.
	 * @param Directories                                                     $directories Storage directories.
	 * @param array<string, string>|null                                      $paths       Placeholder => path; null uses the installation's.
	 * @param string[]|null                                                   $hosts       Site hosts; null uses the installation's.
	 * @param array{paths: string[], coarse: bool, network_root: string}|null $site_paths  Site paths; null uses the installation's.
	 */
	public function __construct( Redactor $redactor, JobTypes $types, Directories $directories, $paths = null, $hosts = null, $site_paths = null ) {
		$this->types       = $types;
		$this->directories = $directories;
		$this->mask        = new TextMask(
			$redactor,
			is_array( $paths ) ? $paths : self::installation_paths(),
			is_array( $hosts ) ? $hosts : Environment::report_hosts(),
			is_array( $site_paths ) ? $site_paths : Environment::report_site_paths()
		);
	}

	/**
	 * Paths masked in every text.
	 *
	 * @return array<string, string>
	 */
	public static function installation_paths(): array {
		return TextMask::installation_paths();
	}

	/**
	 * The pipeline (TextMask::clean()): scrub, neutralize terminal controls,
	 * redact, mask paths, mask hosts. Fails closed. Every text that leaves the engine
	 * (progress messages, errors, log tails, verification findings) goes
	 * through here, and untrusted input reaches it (archive entry names,
	 * manifest strings), so the pipeline must cover what a terminal, a
	 * log viewer or a ticket would interpret: escape sequences and
	 * bidirectional overrides are replaced, not passed on.
	 *
	 * @param string                $text  Text.
	 * @param array<string, string> $extra Extra placeholder => path (the job's storage directory).
	 * @return string
	 */
	public function clean( string $text, array $extra = array() ): string {
		return $this->mask->clean( $text, $extra );
	}

	/**
	 * What can be done, from here, with a job that holds the site changed and is managed elsewhere: why it is not run
	 * here, and the commands that apply (HeldSite), each with its confirmation code. Not masked: callers send the
	 * lines through clean().
	 *
	 * @param Job                  $job Job.
	 * @param array<string, mixed> $see HeldSite::assess().
	 * @return string[]
	 */
	public static function held_lines( Job $job, array $see ): array {
		$id        = $job->id;
		$abandoned = Job::REASON_ABANDONED === $job->failure_reason;
		if ( $abandoned && HeldSite::SITE !== $see['branch'] ) {
			return array( JobActions::abandoned_elsewhere( $job, $see ) );
		}
		if ( HeldSite::SITE === $see['branch'] ) {
			$code  = HeldSite::code( HeldSite::REBIND, $job, '' );
			$lines = array(
				$abandoned
					/* translators: %d: job id */
					? sprintf( __( 'Restore job %d holds the site changed and was abandoned from another installation of WP Checkpoint, which said its database is not shared with this site: this site may be the one it left half swapped. As far as can be told, it is this site\'s own (the directories it swaps are this site\'s, and so is the table prefix). Take it over here with one of:', 'wp-checkpoint' ), $id )
					/* translators: %d: job id */
					: sprintf( __( 'Restore job %d holds the site changed and is managed by another installation of WP Checkpoint: the site\'s identity changed since it started, so it is not run here. As far as can be told, it is this site\'s own (the directories it swaps are this site\'s, and so is the table prefix). Take it over here with one of:', 'wp-checkpoint' ), $id ),
			);
			if ( '' === $see['direction'] && true === $see['finishes'] ) {
				// Every rename was made before it was interrupted: the next run finishes the swap, whichever is chosen.
				$finished = __( 'The swap made every rename before it was interrupted: the restore finishes, and the restored site stays. It is not put back.', 'wp-checkpoint' );
				$lines[]  = '  wp wpcheckpoint job rebind ' . $id . ' --confirm=' . $code . ' --then=continue  ' . $finished;
				$lines[]  = '  wp wpcheckpoint job rebind ' . $id . ' --confirm=' . $code . ' --then=rollback  ' . $finished;
			} elseif ( '' === $see['direction'] && SwapStep::put_back_cancels( $job->cursor ) ) {
				// Being put back: it goes that way to its end (JobActions::rebind() refuses --then=continue).
				$lines[] = '  wp wpcheckpoint job rebind ' . $id . ' --confirm=' . $code . ' --then=rollback  ' . __( 'The restore is being put back (wp wpcheckpoint job put-back): the put-back goes on and ends as it would have; it is not taken over to continue otherwise.', 'wp-checkpoint' );
			} elseif ( '' === $see['direction'] && SwapStep::putting_back( $job->cursor ) ) {
				// Being put back to end undone (an undo's, a redo's): either goes on to that end. A rollback is taken over
				// only while the site is changing (JobRepository::take_over()), so it is not offered at the question.
				$undone  = __( 'The restore is being put back (wp wpcheckpoint job put-back): the put-back goes on and the restore ends undone, as it would have.', 'wp-checkpoint' );
				$lines[] = '  wp wpcheckpoint job rebind ' . $id . ' --confirm=' . $code . ' --then=continue  ' . $undone;
				if ( Job::SITE_CHANGING === $job->site_state ) {
					$lines[] = '  wp wpcheckpoint job rebind ' . $id . ' --confirm=' . $code . ' --then=rollback  ' . $undone;
				}
			} elseif ( '' === $see['direction'] ) {
				$unknown = null === $see['finishes']
					? ' ' . __( 'Whether the swap made every rename before it was interrupted cannot be read now; if it did, the restore finishes instead, and the restored site stays.', 'wp-checkpoint' )
					: '';
				$lines[] = '  wp wpcheckpoint job rebind ' . $id . ' --confirm=' . $code . ' --then=continue  ' . __( 'The restore goes on as after any interruption (a swap cut off half way is put back first; then it can be retried).', 'wp-checkpoint' ) . $unknown;
				if ( Job::SITE_CHANGING === $job->site_state ) {
					// A rollback is taken over only while the site is changing (JobRepository::take_over(), JobActions::rebind()).
					$lines[] = '  wp wpcheckpoint job rebind ' . $id . ' --confirm=' . $code . ' --then=rollback  ' . __( 'The restore puts the site back as it was and is cancelled.', 'wp-checkpoint' ) . $unknown;
				}
			} else {
				$lines[] = '  wp wpcheckpoint job rebind ' . $id . ' --confirm=' . $code . '  ' . __( 'The restore recorded its direction; it only finishes.', 'wp-checkpoint' );
			}
			return $lines;
		}
		/* translators: 1: job id, 2: why it is not taken to be this site's, 3: the WordPress directory its plan records */
		$lines   = array( sprintf( __( 'Restore job %1$d changed a site and still holds it. Another installation of WP Checkpoint manages it, so it is never run here: as far as can be told, that site is not this one (%2$s). Its plan was written for the WordPress directory %3$s.', 'wp-checkpoint' ), $id, $see['why'], '' === $see['recorded'] ? __( '(not recorded)', 'wp-checkpoint' ) : $see['recorded'] ) );
		$lines[] = self::file_line( $see );
		$lines[] = JobActions::holding_paths( $job, $see );
		return $lines;
	}

	/**
	 * What is said of a job's maintenance files in this WordPress directory, one of three: files of it are here
	 * (its maintenance file, or its data file alone, which holds only with a maintenance file or the restore's
	 * must-use plugin beside it: so "while they hold"), none is, or that cannot be told (a file there cannot be read,
	 * or is a link), which is not said as "none".
	 *
	 * @param array<string, mixed> $see HeldSite::assess().
	 * @return string
	 */
	public static function file_line( array $see ): string {
		if ( ! empty( $see['file_here'] ) ) {
			return __( 'Maintenance files of it are in this WordPress directory too: while they hold, this site answers only with a maintenance page.', 'wp-checkpoint' );
		}
		if ( empty( $see['file_told'] ) ) {
			return __( 'Whether a maintenance file of it is in this WordPress directory cannot be told (a file in the place of one there cannot be read, or is a link).', 'wp-checkpoint' );
		}
		return __( 'This WordPress directory holds no maintenance file of it.', 'wp-checkpoint' );
	}

	/**
	 * Why an abandoned job is not retried: from the installation that gave it up, never; from another, only once the
	 * site it was started on took it over (JobRepository::take_over() lifts the abandon).
	 *
	 * @param bool $here Whether it was abandoned from this installation (JobRepository::abandoned_here()).
	 * @return string
	 */
	public static function abandoned_note( bool $here ): string {
		return $here
			? __( 'The job was abandoned; it is not run again.', 'wp-checkpoint' )
			: __( 'The job was abandoned from another installation; it runs again only once the site it was started on takes it over (wp wpcheckpoint job status says whether this is that site).', 'wp-checkpoint' );
	}

	/**
	 * Why a failed job can no longer be retried.
	 *
	 * @return string
	 */
	public static function retry_note(): string {
		return __( 'The intermediate files of this job passed their retention period and were cleaned up. Start a new job instead.', 'wp-checkpoint' );
	}

	/**
	 * Why an undone restore is not retried: a retry would start over at the final check, which the restored copy no
	 * longer passes (it is no longer what the import left). Swapping it back in is its own command, which says what it
	 * drops and asks for a confirmation code (Redo).
	 *
	 * @param int $id Job id.
	 * @return string
	 */
	public static function undone_note( int $id ): string {
		/* translators: 1: job id, 2: days */
		return sprintf( __( 'Restore job %1$d was undone; it is not retried. The restored copy is kept until %2$d days after the undo, and until then it can be swapped back in with wp wpcheckpoint job redo %1$d.', 'wp-checkpoint' ), $id, (int) ( JobRepository::WORK_RETENTION_SECONDS / 86400 ) );
	}

	/**
	 * The job's state in words: a job that waits for an answer is not
	 * "paused" to the person who has to give it.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	public static function status_text( Job $job ): string {
		switch ( $job->status ) {
			case Job::QUEUED:
				return __( 'Queued', 'wp-checkpoint' );
			case Job::RUNNING:
				return __( 'Running', 'wp-checkpoint' );
			case Job::PAUSED:
				return $job->awaiting_answer() ? __( 'Needs your decision', 'wp-checkpoint' ) : __( 'Continuing', 'wp-checkpoint' );
			case Job::COMPLETED:
				return __( 'Completed', 'wp-checkpoint' );
			case Job::FAILED:
				return __( 'Failed', 'wp-checkpoint' );
			case Job::CANCELLED:
				return __( 'Cancelled', 'wp-checkpoint' );
			case Job::UNDONE:
				return __( 'Undone', 'wp-checkpoint' );
		}
		return $job->status;
	}

	/**
	 * What a failure means for the person looking at it, and what to do:
	 * retry when the cause may pass, start over when retrying cannot succeed
	 * (Job::FAILURE_FINAL), and otherwise retry once and start over if it
	 * fails the same way. The technical detail (step, exception) stays in
	 * the log.
	 *
	 * @param Job $job Failed job.
	 * @return string
	 */
	public static function failure_text( Job $job ): string {
		if ( RestoreJob::ID === $job->type ) {
			return self::restore_failure_text( $job );
		}
		$verify = 'verify' === $job->type;
		if ( ! $job->can_retry() ) {
			return $verify
				? __( 'The check could not be finished, and its work files have been removed, so it cannot go on. Start a new check.', 'wp-checkpoint' )
				: __( 'The backup could not be finished, and its work files have been removed, so it cannot go on. Create a new backup.', 'wp-checkpoint' );
		}
		if ( Job::FAILURE_TEMPORARY === $job->failure_kind ) {
			return $verify
				? __( 'The check stopped because of a problem on the server that may pass, such as a full disk or the database being unavailable. Retry when it is solved: the check goes on where it stopped.', 'wp-checkpoint' )
				: __( 'The backup stopped because of a problem on the server that may pass, such as a full disk or the database being unavailable. Retry when it is solved: the backup goes on where it stopped.', 'wp-checkpoint' );
		}
		if ( Job::FAILURE_FINAL === $job->failure_kind && Job::REASON_TABLE_CHANGED === $job->failure_reason ) {
			return __( 'The backup was stopped because the structure of a table changed while it was being exported. Going on would give a backup whose table data does not match its table definition. Create a new backup.', 'wp-checkpoint' );
		}
		if ( Job::FAILURE_FINAL === $job->failure_kind ) {
			return $verify
				? __( 'The check could not be finished, and retrying would fail the same way. Start a new check.', 'wp-checkpoint' )
				: __( 'The backup could not be finished, and retrying would fail the same way. Create a new backup.', 'wp-checkpoint' );
		}
		return $verify
			? __( 'The check could not be finished. Retry goes on where it stopped; if it fails the same way again, start a new check.', 'wp-checkpoint' )
			: __( 'The backup could not be finished. Retry goes on where it stopped; if it fails the same way again, create a new backup.', 'wp-checkpoint' );
	}

	/**
	 * What a failed restore means for the user, by failure_text()'s rules: what to do next is the restore's own
	 * (retry it, or start it again from the backup), never the backup's ("create a new backup").
	 *
	 * @param Job $job Failed restore.
	 * @return string
	 */
	private static function restore_failure_text( Job $job ): string {
		if ( ! $job->can_retry() ) {
			return __( 'The restore could not be finished, and its work files have been removed, so it cannot go on. Start the restore again from the backup.', 'wp-checkpoint' );
		}
		if ( Job::FAILURE_TEMPORARY === $job->failure_kind ) {
			return __( 'The restore stopped because of a problem on the server that may pass, such as a full disk or the database being unavailable. Retry when it is solved: the restore goes on where it stopped.', 'wp-checkpoint' );
		}
		if ( Job::FAILURE_FINAL === $job->failure_kind ) {
			return __( 'The restore could not be finished, and retrying would fail the same way.', 'wp-checkpoint' );
		}
		return __( 'The restore could not be finished. Retry goes on where it stopped; if it fails the same way again, start the restore again from the backup.', 'wp-checkpoint' );
	}

	/**
	 * A step in words (the id when the step is not one of the plugin's own).
	 *
	 * @param string $step Step id.
	 * @return string
	 */
	public static function step_label( string $step ): string {
		switch ( $step ) {
			case 'preflight':
				return __( 'Checking the site', 'wp-checkpoint' );
			case 'scan':
				return __( 'Listing the files', 'wp-checkpoint' );
			case 'review':
				return __( 'Reviewing what to back up', 'wp-checkpoint' );
			case 'database':
				return __( 'Exporting the database', 'wp-checkpoint' );
			case 'pack':
				return __( 'Packing the archive', 'wp-checkpoint' );
			case 'manifest':
				return __( 'Writing and checking the archive', 'wp-checkpoint' );
			case 'store':
				return __( 'Storing the backup', 'wp-checkpoint' );
			case 'verify':
				return __( 'Checking the backup', 'wp-checkpoint' );
			case EstimateRecordStep::ID:
				return __( 'Recording the estimate', 'wp-checkpoint' );
			case RestorePlatformStep::ID:
				return __( 'Checking that this server can restore', 'wp-checkpoint' );
			case RestoreVerifyStep::ID:
				return __( 'Checking the backup', 'wp-checkpoint' );
			case RestorePreflightStep::ID:
				return __( 'Checking the backup\'s database against this site', 'wp-checkpoint' );
			case RestoreFilesPreflightStep::ID:
				return __( 'Checking the backup\'s files against this site', 'wp-checkpoint' );
			case DatabaseImportStep::ID:
				return __( 'Importing the database', 'wp-checkpoint' );
			case PrefixRewriteStep::ID:
				return __( 'Renaming for this site\'s table prefix', 'wp-checkpoint' );
			case FileStagingStep::ID:
				return __( 'Staging the restored files', 'wp-checkpoint' );
			case SwapCheckStep::ID:
				return __( 'Checking before the swap', 'wp-checkpoint' );
			case SwapStep::ID:
				return __( 'Swapping in the restored site', 'wp-checkpoint' );
		}
		return $step;
	}

	/**
	 * The failure without the runner's frame: the step id and the exception
	 * class (Runner's "Step "x": Class: …", "Step "x" failed N times:
	 * Class: …" and "Step "x" could not make progress …") belong in the
	 * log, not on the screen. Nothing when the pattern fails (fail-closed).
	 *
	 * @param string $error last_error.
	 * @return string
	 */
	public static function error_detail( string $error ): string {
		return self::strip_frame( Utf8::scrub( $error ) );
	}

	/**
	 * The frame taken off text already scrubbed; '' when the pattern fails.
	 *
	 * @param string $text Valid UTF-8.
	 * @return string
	 */
	public static function strip_frame( string $text ): string {
		$detail = preg_replace( '/\AStep "[^"]*"(?:(?: failed \d+ times)?: (?:[A-Za-z0-9_\\\\]+: )?| (?=could not ))/u', '', $text );
		return is_string( $detail ) ? ucfirst( $detail ) : '';
	}

	/**
	 * What to say about a job that stood still, or '' for 0 minutes.
	 *
	 * @param int $minutes stalled_minutes().
	 * @return string
	 */
	public static function stalled_text( int $minutes ): string {
		if ( $minutes <= 0 ) {
			return '';
		}
		/* translators: %d: minutes */
		return sprintf( _n( 'This job has not moved for %d minute. It goes on while this page is open, and otherwise when someone visits the site. For jobs that run with nobody on the site, set up a system cron job for WordPress, or use WP-CLI.', 'This job has not moved for %d minutes. It goes on while this page is open, and otherwise when someone visits the site. For jobs that run with nobody on the site, set up a system cron job for WordPress, or use WP-CLI.', $minutes, 'wp-checkpoint' ), $minutes );
	}

	/**
	 * Minutes a job has gone without moving although nothing waits for a
	 * person and nothing holds it, or 0. Evidence, not a prediction: a
	 * screen says the job needs a visit, a real cron or WP-CLI only once it
	 * has actually stood still, never from a probe result that may be stale.
	 * The threshold is above the longest wait (a step's wait or a backoff,
	 * up to 300 s) plus the fallback cron interval and a lease.
	 *
	 * @param Job $job Job.
	 * @param int $now Unix time.
	 * @return int
	 */
	public static function stalled_minutes( Job $job, int $now ): int {
		if ( ! in_array( $job->status, array( Job::QUEUED, Job::RUNNING ), true ) || $job->locked_until > $now ) {
			return 0;
		}
		$since = max( $job->progress_at, $job->created_at, $job->updated_at > 0 && Job::QUEUED === $job->status ? $job->updated_at : 0 );
		$idle  = $now - $since;
		return $idle >= self::STALL_SECONDS ? intdiv( $idle, 60 ) : 0;
	}

	/**
	 * A job as an array safe to send to the client. No storage_path, no
	 * cursor, no options; the questions of a job that waits for an answer
	 * are included (cleaned) so the client can ask them.
	 *
	 * @param Job  $job      Job.
	 * @param bool $with_log Include the log tail.
	 * @param bool $listed   For a list of jobs (wp wpcheckpoint job list): a restore's summary as its first line and
	 *                       where to see the rest (RestoreSummary::listed()), not whole.
	 * @return array<string, mixed>
	 */
	public function present( Job $job, bool $with_log = true, bool $listed = false ): array {
		$extra                = '' !== $job->storage_path ? array( '{storage}' => $job->storage_path ) : array();
		$type                 = $this->types->get( $job->type );
		$data                 = array(
			'id'           => $job->id,
			'type'         => $job->type,
			'type_label'   => $this->clean( null !== $type ? $type->label() : $job->type, $extra ),
			'status'       => $job->status,
			'step'         => $job->step,
			'step_label'   => $this->clean( self::step_label( $job->step ), $extra ),
			'progress'     => $job->progress,
			'message'      => $this->clean( self::message( $job, $listed ), $extra ),
			'status_text'  => self::status_text( $job ),
			'awaiting'     => $job->awaiting_answer(),
			'attempts'     => $job->attempts,
			'created_at'   => $job->created_at,
			'started_at'   => $job->started_at,
			'updated_at'   => $job->updated_at,
			'finished_at'  => $job->finished_at,
			'last_error'   => $this->clean( $job->last_error, $extra ),
			'retryable'    => $job->can_retry() && array() === $job->unreadable_columns && ! isset( $job->options[ JobRepository::OPTIONS_RESET ] ), // check_retry() refuses these.
			'retry_useful' => $job->retry_useful(),
			'failure_kind' => $job->failure_kind,
			'error_detail' => $this->clean( self::error_detail( $job->last_error ), $extra ),
			'failure_text' => Job::FAILED === $job->status ? self::failure_text( $job ) : '',
			'retry_note'   => Job::FAILED === $job->status && ! $job->can_retry() ? self::retry_note() : '',
			'questions'    => $job->awaiting_answer() ? $this->clean_deep( $job->questions, $extra ) : null,
			'progress_at'  => $job->progress_at,
			'stalled'      => self::stalled_minutes( $job, time() ),
		);
		$data['stalled_text'] = self::stalled_text( $data['stalled'] );
		// A job that holds the site and is managed elsewhere: why it is not run here, and the WP-CLI commands.
		$held                   = Job::SITE_UNTOUCHED !== $job->site_state && is_callable( $this->held ) ? call_user_func( $this->held, $job->id ) : null;
		$data['held_elsewhere'] = is_array( $held ) ? $this->clean( implode( "\n", self::held_lines( $held['job'], $held['assessment'] ) ), $extra ) : '';
		$data['web_fallback']   = $this->clean( implode( "\n", self::fallback_lines( $job ) ), $extra );
		if ( $with_log ) {
			$data['log_tail'] = $this->log_tail( $job );
		}
		return $data;
	}

	/**
	 * A job's message, before clean(): "Starting…" for a queued job that has none yet; a restore's summary, said from
	 * what it recorded (RestoreSummary::for_job(); as a list shows it when $listed); otherwise the message as stored.
	 *
	 * @param Job  $job    Job.
	 * @param bool $listed For a list of jobs.
	 * @return string
	 */
	public static function message( Job $job, bool $listed = false ): string {
		if ( '' === $job->progress_message && Job::QUEUED === $job->status ) {
			return __( 'Starting…', 'wp-checkpoint' );
		}
		$summary = RestoreSummary::for_job( $job );
		if ( null === $summary ) {
			return $job->progress_message;
		}
		return $listed ? RestoreSummary::listed( $job->id, $summary ) : $summary;
	}

	/**
	 * What the swap recorded of the fallback for visitors' requests on a job that has not ended (SwapStep's
	 * FALLBACK_RECORD and OWNER_RECORD): that the restore's must-use plugin could not be put up, that WP-CLI's user is
	 * not the owner of the site's files. No user's name (the terminal alone was told those).
	 *
	 * @param Job $job Job.
	 * @return string[]
	 */
	public static function fallback_lines( Job $job ): array {
		$recorded = $job->options['recorded'] ?? null;
		if ( ! is_array( $recorded ) || in_array( $job->status, array( Job::COMPLETED, Job::CANCELLED ), true ) ) {
			return array();
		}
		$lines = array();
		$why   = $recorded[ SwapStep::FALLBACK_RECORD ] ?? '';
		if ( is_string( $why ) && '' !== $why ) {
			$reasons = array(
				\WPCheckpoint\Restore\Loader::MISSING    => __( 'the must-use plugins directory is no longer there', 'wp-checkpoint' ),
				\WPCheckpoint\Restore\Loader::UNWRITABLE => __( 'a file can no longer be written into the must-use plugins directory', 'wp-checkpoint' ),
				\WPCheckpoint\Restore\Loader::TAKEN      => __( 'another file has the name of the restore\'s must-use plugin', 'wp-checkpoint' ),
			);
			$lines[] = sprintf(
				/* translators: %s: why */
				__( 'The fallback for visitors\' requests is not available for this restore: %s. Should the restore stop half way, only WP-CLI flushes the object cache after the site is put back, and nothing stands in for the maintenance file if it is deleted meanwhile.', 'wp-checkpoint' ),
				$reasons[ $why ] ?? __( 'what is in the must-use plugins directory cannot be told', 'wp-checkpoint' )
			);
		}
		if ( true === ( $recorded[ SwapStep::OWNER_RECORD ] ?? false ) ) {
			$lines[] = __( 'The user running WP-CLI is not the owner of the site\'s files: on this site a visitor\'s request cannot put a half-made restore back. Should the restore stop half way, WP-CLI puts the site back.', 'wp-checkpoint' );
		}
		return $lines;
	}

	/**
	 * Apply clean() to every string in a structure (the questions a step
	 * asked); keys are kept, other scalars pass through.
	 *
	 * @param mixed                 $value Structure.
	 * @param array<string, string> $extra Extra path placeholders.
	 * @return mixed
	 */
	private function clean_deep( $value, array $extra ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $key => $item ) {
				$out[ is_string( $key ) ? $this->clean( $key, $extra ) : $key ] = $this->clean_deep( $item, $extra );
			}
			return $out;
		}
		return is_string( $value ) ? $this->clean( $value, $extra ) : $value;
	}

	/**
	 * The job's log file, or '' when it must not be read from here: the
	 * same gate for the tail on screen and the download.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	public function log_file( Job $job ): string {
		if ( '' === $job->storage_path || '' === $job->log_path || 0 !== strpos( $job->log_path, 'logs/' ) ) {
			return '';
		}
		// Files in another directory belong to another installation (a copied database on a shared file
		// system) or to an abandoned directory: the same rule as the lock file writer and the purge.
		$base = $this->directories->base();
		if ( '' === $base || ! Paths::same_location( $job->storage_path, $base ) ) {
			return '';
		}
		// Only a file inside the job's logs/ directory is ever read, reached under the current directory (the
		// row's spelling of it was only resolved for the check).
		$logs = $base . DIRECTORY_SEPARATOR . 'logs';
		$path = $base . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $job->log_path );
		return Paths::is_inside( $logs, $path ) ? $path : '';
	}

	/**
	 * The cleaned tail of the job log: empty when there is no file yet (or
	 * the job's files live in another storage directory), a fixed text when
	 * the file could not be read.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	public function log_tail( Job $job ): string {
		$path = $this->log_file( $job );
		if ( '' === $path ) {
			return '';
		}
		$tail = LogTail::read( $path );
		if ( ! $tail['exists'] ) {
			return '';
		}
		if ( ! $tail['ok'] ) {
			return __( 'The log could not be read.', 'wp-checkpoint' );
		}
		return $this->clean( $tail['text'], array( '{storage}' => $job->storage_path ) );
	}
}
