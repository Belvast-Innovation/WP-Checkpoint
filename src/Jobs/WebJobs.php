<?php
/**
 * The jobs' storage for a run made without WordPress.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Database\SqlWriter;
use WPCheckpoint\Restore\ImportSession;
use WPCheckpoint\Restore\Maintenance;
use WPCheckpoint\Restore\SwapPlan;
use WPCheckpoint\Support\Paths;
use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Support\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * What the Runner asks of the jobs' storage (RunnerRepository) where WordPress is not loaded: the same statements as
 * in WordPress (JobStore, through SessionExecutor), for a job that holds the site only, taken only on positive
 * evidence that it is this site's (here()), and only with what such a run can do; anything else throws NotHere
 * before it writes (the Runner then leaves the job as it is, for WP-CLI). The claim is the same statement as
 * WordPress's but for who manages the job: here, the managing token as read, and the maintenance file's mark as the
 * data file says it (WordPress asks for a token this installation holds, which only WordPress can tell).
 */
final class WebJobs implements RunnerRepository {

	/**
	 * What this storage does.
	 */
	const CAN = array( 'files_base', 'owns_files_of', 'log_event' );

	/**
	 * Seconds after the last write of a run in WordPress (Job::$wp_run_at) before such a run takes the job: an admin
	 * who stepped away from a WP-CLI swap finds it as they left it, not put back. In the claim's statement itself.
	 */
	const GRACE_SECONDS = 600;

	/**
	 * The claim's condition on who manages the job (JobStore::claim_template()): it holds the site, the managing token
	 * and the maintenance file's mark are the ones read, and no run in WordPress wrote it since the given time.
	 */
	const MANAGING = 'site_state <> 0 AND ' . Job::MANAGING_SQL . ' = %s AND site_mark = %s AND wp_run_at <= %d';

	/**
	 * Connection.
	 *
	 * @var ImportSession
	 */
	private $session;

	/**
	 * The statements.
	 *
	 * @var JobStore
	 */
	private $store;

	/**
	 * The table prefix (wp-config.php's $table_prefix).
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * The WordPress directory (ABSPATH).
	 *
	 * @var string
	 */
	private $abspath;

	/**
	 * Told what this run did not take on, or could not tell: function( string $line ): void.
	 *
	 * @var callable
	 */
	private $note;

	/**
	 * Database clock minus local clock, read once.
	 *
	 * @var int|null
	 */
	private $offset = null;

	/**
	 * Constructor.
	 *
	 * @param ImportSession $session Connection, made without WordPress.
	 * @param string        $prefix  The table prefix (wp-config.php's $table_prefix).
	 * @param string        $abspath The WordPress directory.
	 * @param callable      $note    function( string $line ): void, for what this run did not take on or could not tell.
	 * @param callable      $run_at  function(): int, what this run's writes stamp as wp_run_at: 0 (WebRun gives it), so
	 *                               they leave it as it is (JobStore).
	 */
	public function __construct( ImportSession $session, string $prefix, string $abspath, callable $note, callable $run_at ) {
		$this->session = $session;
		$this->prefix  = $prefix;
		$this->abspath = $abspath;
		$this->note    = $note;
		$redactor      = new Redactor( Redactor::installation_secrets() );
		$this->store   = new JobStore(
			new SessionExecutor( $session ),
			Schema::jobs_table_for( $prefix ),
			$prefix . UninstallFence::TABLE,
			array( $this, 'now' ),
			array( PlainJson::class, 'encode' ),
			array( $redactor, 'redact' ),
			array( JobStore::class, 'cut_message' ),
			static function ( array $value ): void {
				CursorSecrets::assert_none( PlainJson::encode( $value ) );
			},
			static function (): bool {
				return false; // Such a run never enters the site: it is never asked.
			},
			$run_at
		);
	}

	/**
	 * Whether this storage can do a method here: the basic ones, and its own few (CAN).
	 *
	 * @param string $method A method of RunnerRepository.
	 * @return bool
	 */
	public function can( string $method ): bool {
		return in_array( $method, self::BASIC, true ) || in_array( $method, self::CAN, true );
	}

	/**
	 * Current time on the database's clock (as JobRepository::now()).
	 *
	 * @return int
	 */
	public function now(): int {
		if ( null === $this->offset ) {
			$rows = $this->session->rows( 'SELECT UNIX_TIMESTAMP()' );
			if ( ! isset( $rows[0][0] ) || ! is_numeric( $rows[0][0] ) ) {
				return time(); // Not kept: the next call asks again.
			}
			$this->offset = (int) $rows[0][0] - time();
		}
		return time() + $this->offset;
	}

	/**
	 * The jobs table, for the table prefix (Schema::jobs_table_for()).
	 *
	 * @return string
	 */
	public function jobs_table(): string {
		return Schema::jobs_table_for( $this->prefix );
	}

	/**
	 * Load a job.
	 *
	 * @param int $id Job id.
	 * @return Job|null
	 */
	public function find( int $id ) {
		return $this->store->find( $id );
	}

	/**
	 * The job that holds the site with a maintenance file of this mark: its id, 0 when none does, -1 when more than one
	 * row says so (not this run's to choose).
	 *
	 * @param string $mark The mark the data file names.
	 * @return int
	 * @throws \RuntimeException When the jobs cannot be read.
	 */
	public function held_by_mark( string $mark ): int {
		$rows = $this->session->rows( 'SELECT id FROM ' . SqlWriter::identifier( $this->jobs_table() ) . ' WHERE site_mark = ? AND site_state <> 0 AND status IN (?, ?, ?) ORDER BY id LIMIT 2', array( $mark, Job::QUEUED, Job::RUNNING, Job::PAUSED ) );
		if ( array() === $rows ) {
			return 0;
		}
		return 1 === count( $rows ) ? (int) $rows[0][0] : -1;
	}

	/**
	 * Whether a job may be ticked here: one that holds the site, on positive evidence that it is this site's (here()).
	 *
	 * @param Job $job Job.
	 * @return array{allowed: bool, reason: string, message: string, retry_after: int}
	 */
	public function gate( Job $job ): array {
		$why = Job::SITE_UNTOUCHED === $job->site_state ? 'The job does not hold the site.' : $this->here( $job );
		if ( '' !== $why ) {
			$this->note( sprintf( 'Job %d is not taken on here: %s', $job->id, $why ) );
		}
		return array(
			'allowed'     => '' === $why,
			'reason'      => '' === $why ? '' : 'not_here',
			'message'     => $why,
			'retry_after' => -1,
		);
	}

	/**
	 * Why this site cannot be told to be the job's ('' when it can): five pieces of positive evidence, all of them.
	 * What cannot be read is not evidence: the job is not taken on.
	 *
	 * 1. The WordPress directory, resolved, is the one the swap's plan was written for (its site entry).
	 * 2. The table prefix is the one the plan records.
	 * 3. The maintenance file here is this job's: its data file carries the job's mark. With .maintenance positively
	 *    not there (deleted: WordPress's upgrader deletes it at the end of an update, whoever put it up), the held data
	 *    file with the job's mark alone (Maintenance::claimable()); anything else in .maintenance's place, or what
	 *    cannot be told, is not this job's. The rollback puts .maintenance up again before its first rename
	 *    (SwapStep::hold_for_renames()).
	 * 4. The job's storage directory is here, with the job's own files in it (its log, its lock or its work directory).
	 * 5. Of each directory the plan swaps that the site had, the staged copy or the moved-aside one is here (their names
	 *    are the job's own). Of each the site did not have (no moved-aside copy, and once swapped in no staged one
	 *    either), the staged copy or the live one: weaker (its live name is not the job's), but neither there is
	 *    evidence that this is not the site. With no directory the site had, the evidence is 3 and 4 only, as for a
	 *    plan without directories.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	public function here( Job $job ): string {
		$site = $this->site_entry( $job );
		if ( null === $site ) {
			return 'The swap\'s plan cannot be read.';
		}
		$real = Paths::real( $this->abspath );
		if ( false === $real ) {
			return 'The WordPress directory cannot be resolved.';
		}
		if ( rtrim( Paths::normalize( $real ), '/' ) !== $site['live'] ) {
			return 'The WordPress directory is not the one the swap was planned for.';
		}
		if ( $this->prefix !== $site['stage'] ) {
			return 'The table prefix is not the one the swap was planned for.';
		}
		if ( '' === $job->site_mark ) {
			return 'The maintenance file here is not this job\'s.';
		}
		$file = new Maintenance( $this->abspath, $job->site_mark );
		if ( ! $file->claimable() ) {
			return 'The maintenance file here is not this job\'s.';
		}
		if ( '' === $this->files_base( $job ) ) {
			return 'The job\'s storage directory, with its files, is not here.';
		}
		foreach ( $this->plan( $job, (int) $site['attempt'] ) as $entry ) {
			if ( SwapPlan::DIR !== $entry['kind'] ) {
				continue;
			}
			if ( ! self::exists( $entry['stage'] ) && ! self::exists( $entry['had_live'] ? $entry['old'] : $entry['live'] ) ) {
				return 'A directory the swap moved is not here.';
			}
		}
		return '';
	}

	/**
	 * The plan's site entry of the job's attempt (the cursor's, or the latest the plan has), with the attempt.
	 *
	 * @param Job $job Job.
	 * @return array{live: string, stage: string, attempt: int}|null
	 * @throws NotHere When a run without WordPress cannot go on here (rethrown unchanged).
	 */
	private function site_entry( Job $job ) {
		try {
			$plan    = new SwapPlan( $this->session, $this->prefix . SwapPlan::TABLE );
			$attempt = (int) ( $job->cursor['attempt'] ?? 0 );
			if ( $attempt <= 0 ) {
				$attempts = $plan->attempts( $job->id );
				$attempt  = isset( $attempts[0]['attempt'] ) ? (int) $attempts[0]['attempt'] : 0;
			}
			$first = $attempt > 0 ? $plan->read( $job->id, $attempt, -1, 1 ) : array();
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \RuntimeException $e ) {
			return null;
		}
		if ( ! isset( $first[0] ) || SwapPlan::SITE !== $first[0]['kind'] || 0 !== $first[0]['seq'] ) {
			return null;
		}
		return array(
			'live'    => $first[0]['live'],
			'stage'   => $first[0]['stage'],
			'attempt' => $attempt,
		);
	}

	/**
	 * The plan's entries of an attempt.
	 *
	 * @param Job $job     Job.
	 * @param int $attempt Attempt.
	 * @return array<int, array{seq: int, kind: string, live: string, stage: string, old: string, had_live: bool}>
	 */
	private function plan( Job $job, int $attempt ): array {
		$plan  = new SwapPlan( $this->session, $this->prefix . SwapPlan::TABLE );
		$out   = array();
		$after = -1;
		do {
			$page = $plan->read( $job->id, $attempt, $after, 500 );
			$read = count( $page );
			foreach ( $page as $entry ) {
				$out[] = $entry;
				$after = $entry['seq'];
			}
		} while ( 500 === $read );
		return $out;
	}

	/**
	 * Most rows of a network's sites (and networks) read for the masks; past it, every unknown first path segment is
	 * masked too (Report::mask_hosts()'s coarse mode), as for a large network in WordPress.
	 */
	const SITE_NAMES_LIMIT = 50;

	/**
	 * The site's names as its tables hold them, for the masks of what such a run says (no WordPress to ask): siteurl
	 * and home of the main site's options table, and on a network its sites and networks (at most SITE_NAMES_LIMIT rows
	 * of each: past it, coarse), each table at its live name and at every other name the swap's plan gives it (staged,
	 * moved aside: a restore that moved the site from another domain holds both). Bounded: one read of the plan's rows
	 * for those three tables, then at most three reads of each (a single site has no sites table: its reads fail and
	 * are passed over). A table that cannot be read at a name is passed over:
	 * what is not read is not masked by name (the masks still hide every other URL's host).
	 *
	 * @param Job $job Job.
	 * @return array{hosts: string[], paths: string[], coarse: bool}
	 * @throws NotHere When a run without WordPress cannot go on here (rethrown unchanged).
	 */
	public function site_names( Job $job ): array {
		$hosts  = array();
		$paths  = array();
		$coarse = false;
		$site   = $this->site_entry( $job );
		$tables = array(
			$this->prefix . 'options' => 'SELECT option_value FROM %s WHERE option_name IN (\'siteurl\', \'home\')',
			$this->prefix . 'blogs'   => 'SELECT domain, path FROM %s ORDER BY domain, path LIMIT ' . ( self::SITE_NAMES_LIMIT + 1 ),
			$this->prefix . 'site'    => 'SELECT domain, path FROM %s ORDER BY domain, path LIMIT ' . ( self::SITE_NAMES_LIMIT + 1 ),
		);
		$rows   = array();
		if ( null !== $site ) {
			try {
				$rows = $this->session->rows( 'SELECT live, stage, old FROM ' . SqlWriter::identifier( $this->prefix . SwapPlan::TABLE ) . ' WHERE job_id = ? AND attempt = ? AND kind = ? AND live IN (?, ?, ?)', array_merge( array( (string) $job->id, (string) $site['attempt'], SwapPlan::TABLE_OF ), array_keys( $tables ) ) );
			} catch ( NotHere $e ) {
				throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged.
			} catch ( \RuntimeException $e ) {
				$rows = array();
			}
		}
		// Each table at its live name (whether or not the plan swaps it: a network's global tables may not be in the
		// backup), and at the staged and moved-aside names the plan gives it.
		$names = array();
		foreach ( array_keys( $tables ) as $live ) {
			$names[ $live ] = array( $live );
		}
		foreach ( $rows as $entry ) {
			if ( isset( $names[ (string) $entry[0] ] ) ) {
				$names[ (string) $entry[0] ] = array_merge( $names[ (string) $entry[0] ], array( (string) $entry[1], (string) $entry[2] ) );
			}
		}
		foreach ( $names as $live => $each ) {
			$sql = $tables[ $live ];
			foreach ( array_unique( array_filter( $each ) ) as $name ) {
				try {
					$read = $this->session->rows( sprintf( $sql, SqlWriter::identifier( $name ) ) );
				} catch ( NotHere $e ) {
					throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged.
				} catch ( \RuntimeException $e ) {
					continue; // Not at this name now (renamed, not made yet).
				}
				if ( count( $read ) > self::SITE_NAMES_LIMIT ) {
					$coarse = true;
					$read   = array_slice( $read, 0, self::SITE_NAMES_LIMIT );
				}
				foreach ( $read as $row ) {
					if ( 2 === count( $row ) ) {
						$hosts[] = strtolower( (string) $row[0] );
						$paths[] = (string) $row[1];
						continue;
					}
					$parts = parse_url( (string) $row[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- without WordPress.
					if ( is_array( $parts ) && isset( $parts['host'] ) ) {
						$hosts[] = strtolower( (string) $parts['host'] );
						$paths[] = isset( $parts['path'] ) ? (string) $parts['path'] : '';
					}
				}
			}
		}
		$paths = array_values(
			array_filter(
				array_unique( $paths ),
				static function ( string $path ): bool {
					return '' !== trim( $path, '/' );
				}
			)
		);
		return array(
			'hosts'  => array_values( array_unique( array_filter( $hosts ) ) ),
			'paths'  => $paths,
			'coarse' => $coarse,
		);
	}

	/**
	 * Whether something is at a path (positive evidence: lstat() answered).
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function exists( string $path ): bool {
		return '' !== $path && false !== @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would put the path into the error log.
	}

	/**
	 * Whether a run made without WordPress takes on a job, by its row alone: it holds the site, it is queued, running
	 * or paused, and it waits for no answer. What acquire() asks of the row before the evidence of the files (here())
	 * and the claim; a refusal of an older WP-CLI reads it to say what comes next (Cli\WpCliVersion).
	 *
	 * @param Job $job Job.
	 * @return bool
	 */
	public static function takes_on( Job $job ): bool {
		return in_array( $job->status, array( Job::QUEUED, Job::RUNNING, Job::PAUSED ), true ) && ! $job->awaiting_answer() && Job::SITE_UNTOUCHED !== $job->site_state;
	}

	/**
	 * Take a job that holds the site, on the evidence (here()): the claim's statement, with who manages it as read,
	 * the mark the maintenance file carries, and no write of a run in WordPress in the last GRACE_SECONDS: the cut-off is
	 * read from the database's clock before (now(): local time when it cannot be read), and compared in the statement
	 * itself, so that a WP-CLI run that writes between the two is never taken over.
	 *
	 * @param int $id    Job id.
	 * @param int $lease Lock duration in seconds.
	 * @return array{job: Job, token: string, healed: bool, taken_over: bool, at_limit: bool}|null
	 */
	public function acquire( int $id, int $lease = JobRepository::LOCK_SECONDS ) {
		$job = $this->find( $id );
		if ( null === $job || ! self::takes_on( $job ) || '' !== $this->here( $job ) ) {
			return null;
		}
		// Read before the claim, so that a failure to read it leaves no lease behind: a claim that counts no takeover
		// changes neither the count, the mark, the step nor the cursor (and one that counts one is taken_over, which the
		// Runner asks first). Another run in between (claiming the free lease, moving on, letting it go) can only leave it
		// true when it no longer is: this run is left once more, and the next reads the position moved.
		$at_limit = $job->takeovers >= Runner::MAX_TAKEOVERS && $this->at_takeover_mark( $id );
		$token    = bin2hex( random_bytes( 16 ) );
		if ( ! $this->store->claim( $id, $token, $lease, self::MANAGING, array( $job->managing_token(), $job->site_mark, $this->now() - self::GRACE_SECONDS ) ) ) {
			return null;
		}
		$held = $this->find( $id );
		if ( null === $held ) {
			return null;
		}
		$this->lock_file( $held, $token, $held->locked_until );
		return array(
			'job'        => $held,
			'token'      => $token,
			'healed'     => array() !== $job->questions,
			'taken_over' => $held->takeovers !== $job->takeovers || $held->takeover_mark !== $job->takeover_mark,
			'at_limit'   => $at_limit,
		);
	}

	/**
	 * Whether the job stands where its takeovers were counted: its mark is its position now (the claim's own MD5 of
	 * step and cursor, JobStore::claim_template()). Read only when the count is at the limit, before the claim.
	 *
	 * @param int $id Job id.
	 * @return bool
	 */
	private function at_takeover_mark( int $id ): bool {
		$rows = $this->session->rows( 'SELECT takeover_mark = MD5(CONCAT(step, \'|\', COALESCE(cursor_json, \'\'))) FROM ' . SqlWriter::identifier( $this->jobs_table() ) . ' WHERE id = ?', array( (string) $id ) );
		return '1' === (string) ( $rows[0][0] ?? '' );
	}

	/**
	 * Extend the lease.
	 *
	 * @param Job    $job   Job.
	 * @param string $token Lock token.
	 * @param int    $lease Lock duration in seconds.
	 * @return bool
	 */
	public function heartbeat( Job $job, string $token, int $lease = JobRepository::LOCK_SECONDS ): bool {
		$until = $this->store->heartbeat( $job, $token, $lease );
		if ( null === $until ) {
			return false;
		}
		$this->lock_file( $job, $token, $until );
		return true;
	}

	/**
	 * Let the job go.
	 *
	 * @param Job    $job   Job.
	 * @param string $token Lock token.
	 * @return bool
	 */
	public function release( Job $job, string $token ): bool {
		return $this->store->release( $job, $token );
	}

	/**
	 * Persist a step's position.
	 *
	 * @param Job                  $job        Job.
	 * @param string               $token      Lock token.
	 * @param string               $step       Step id.
	 * @param array<string, mixed> $cursor     Cursor.
	 * @param int                  $progress   0-100.
	 * @param string               $message    Progress text.
	 * @param bool                 $advanced   Whether the position moved.
	 * @param int|null             $site_state Job::SITE_*, or null.
	 * @param string|null          $site_mark  The maintenance file's mark, or null.
	 * @return int
	 */
	public function save_progress( Job $job, string $token, string $step, array $cursor, int $progress, string $message = '', bool $advanced = true, $site_state = null, $site_mark = null ): int {
		return $this->store->save_progress( $job, $token, $step, $cursor, $progress, $message, $advanced, $site_state, $site_mark );
	}

	/**
	 * Move a job to another status (a run without WordPress ends one; it never retries one).
	 *
	 * @param Job      $job        Job.
	 * @param string   $to         Target status.
	 * @param string   $error      Error message for failed.
	 * @param string   $token      Lock token.
	 * @param string   $failure    Job::FAILURE_* for failed.
	 * @param string   $retry_from The step a retry starts at.
	 * @param string[] $forget     Answers a retry asks again.
	 * @param int      $at         For undone: the time it was undone at.
	 * @return Job
	 * @throws NotHere For a retry (to queued), which a run without WordPress never makes.
	 */
	public function transition( Job $job, string $to, string $error = '', string $token = '', string $failure = '', string $retry_from = '', array $forget = array(), int $at = 0 ): Job {
		if ( Job::QUEUED === $to ) {
			throw new NotHere( 'This run does not retry a job.' );
		}
		$job = $this->store->transition( $job, $to, $error, $token, $failure, $retry_from, $forget, $at, JobRepository::RETRY_FROM_KEY );
		if ( in_array( $to, array( Job::COMPLETED, Job::FAILED, Job::CANCELLED, Job::UNDONE ), true ) ) {
			$base = $this->files_base( $job );
			if ( '' !== $base ) {
				LockFile::remove( $base, $job->id );
			}
		}
		return $job;
	}

	/**
	 * The job's storage directory, when it is here with the job's own files in it (its log, its lock or its work
	 * directory); '' otherwise.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	public function files_base( Job $job ): string {
		$base = rtrim( $job->storage_path, '/\\' );
		if ( '' === $base || ! @is_dir( $base ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would put the path into the error log.
			return '';
		}
		$own = array( LockFile::path( $base, $job->id ), Residue::work_dir( $base, $job->id ) );
		if ( '' !== $job->log_path ) {
			$own[] = $base . '/' . ltrim( $job->log_path, '/' );
		}
		foreach ( $own as $path ) {
			if ( self::exists( $path ) ) {
				return $base;
			}
		}
		return '';
	}

	/**
	 * Whether the job's files are here.
	 *
	 * @param Job $job Job.
	 * @return bool
	 */
	public function owns_files_of( Job $job ): bool {
		return '' !== $this->files_base( $job );
	}

	/**
	 * One line of this run's own log (the caller's: a run without WordPress has no storage log of its own).
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public function log_event( string $message ): void {
		$this->note( $message );
	}

	/**
	 * The lock file of a run that holds the job, in its storage directory when that is here.
	 *
	 * @param Job    $job   Job.
	 * @param string $token Lock token.
	 * @param int    $until End of the lease.
	 * @return void
	 */
	private function lock_file( Job $job, string $token, int $until ): void {
		$base = $this->files_base( $job );
		if ( '' === $base || ! LockFile::write( $base, $job->id, $token, $until ) ) {
			$this->note( sprintf( 'The lock file of job %d could not be written.', $job->id ) );
		}
	}

	/**
	 * A line for the caller.
	 *
	 * @param string $line Line.
	 * @return void
	 */
	private function note( string $line ): void {
		call_user_func( $this->note, $line );
	}

	// phpcs:disable Squiz.Commenting.FunctionComment.InvalidNoReturn -- they only throw.

	/**
	 * Not here: counted only in WordPress.
	 *
	 * @param Job $job Job.
	 * @return int
	 * @throws NotHere Always.
	 */
	public function record_blocked( Job $job ): int {
		throw new NotHere( 'This run does not count a refused tick.' );
	}

	/**
	 * Not here.
	 *
	 * @param int $id Job id.
	 * @return void
	 * @throws NotHere Always.
	 */
	public function reset_cron_deferrals( int $id ): void {
		throw new NotHere( 'This run does not clear the late cron count.' );
	}

	/**
	 * Not here.
	 *
	 * @param Job    $job   Job.
	 * @param string $token Lock token.
	 * @param string $key   Name.
	 * @param mixed  $value Value.
	 * @return void
	 * @throws NotHere Always.
	 */
	public function save_record( Job $job, string $token, string $key, $value ): void {
		throw new NotHere( 'This run does not record facts on a job.' );
	}

	/**
	 * Not here: a run without WordPress never asks.
	 *
	 * @param Job                              $job       Job.
	 * @param string                           $token     Lock token.
	 * @param array<int, array<string, mixed>> $questions Questions.
	 * @return Job
	 * @throws NotHere Always.
	 */
	public function pause_for_answer( Job $job, string $token, array $questions ): Job {
		throw new NotHere( 'This run does not ask.' );
	}

	/**
	 * Not here.
	 *
	 * @param Job    $job     Job.
	 * @param string $message Why.
	 * @return string
	 * @throws NotHere Always.
	 */
	public function fail_unreadable( Job $job, string $message ): string {
		throw new NotHere( 'This run does not fail a job whose row cannot be read.' );
	}

	/**
	 * Not here.
	 *
	 * @param Job      $job      Job.
	 * @param string   $message  Why.
	 * @param string[] $unusable Columns.
	 * @return string
	 * @throws NotHere Always.
	 */
	public function fail_for_missing_columns( Job $job, string $message, array $unusable ): string {
		throw new NotHere( 'This run does not fail a job whose table lacks columns.' );
	}

	/**
	 * Not here.
	 *
	 * @param Job    $job     Job.
	 * @param string $message Why.
	 * @return bool
	 * @throws NotHere Always.
	 */
	public function note_held_back( Job $job, string $message ): bool {
		throw new NotHere( 'This run does not note why a job is held back.' );
	}

	/**
	 * Not here.
	 *
	 * @param Job $job    Job.
	 * @param int $budget Entries at most.
	 * @return bool
	 * @throws NotHere Always.
	 */
	public function reclaim_work( Job $job, int $budget = JobRepository::RECLAIM_MAX_ENTRIES ): bool {
		throw new NotHere( 'This run does not reclaim a job\'s work.' );
	}

	// phpcs:enable Squiz.Commenting.FunctionComment.InvalidNoReturn
}
