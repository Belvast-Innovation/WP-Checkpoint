<?php
/**
 * Runs the steps of a job within one tick's budget.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Plugin;
use WPCheckpoint\Archive\ConcurrentWriter;
use WPCheckpoint\Restore\BackupUnusable;
use WPCheckpoint\Restore\LedgerOutdated;
use WPCheckpoint\Restore\PlatformUnsupported;
use WPCheckpoint\Restore\SiteChanged;
use WPCheckpoint\Restore\TargetIncompatible;
use WPCheckpoint\Support\Environment;
use WPCheckpoint\Support\Logger;
use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Support\Thresholds;
use WPCheckpoint\Support\Report;
use WPCheckpoint\Support\Schema;
use WPCheckpoint\Support\TextMask;

defined( 'ABSPATH' ) || exit;

/**
 * One tick: gate, acquire the lock, run steps until the budget is spent or
 * the job is done, release. Every write after the acquire is fenced by the
 * lock token; when a fenced write refuses (cancelled, taken over) the runner
 * stops at once (LockLost) and writes nothing more.
 *
 * The runner keeps its own state (retry and no-progress counters) inside the
 * cursor under a reserved key that steps never see and cannot overwrite.
 */
final class Runner {

	/**
	 * How long a job waits when its write that would enter the site found the uninstall fence closed or missing
	 * (FenceClosed), in a step's checkpoint or after the step returned; not counted as a try.
	 */
	const FENCE_WAIT_SECONDS = 60;

	/**
	 * TransientFailure is retried this many times (back-off 5, 15, 60, 300 s).
	 */
	const MAX_RETRIES = 5;

	/**
	 * No-progress guard: a step that returns progress with an unchanged
	 * cursor this many times in a row fails the job. A checkpoint with an
	 * unchanged cursor does not count as progress either. It catches a unit
	 * of work that cannot fit into one budget; a step that knows it cannot
	 * proceed should throw instead of relying on it.
	 */
	const MAX_NO_PROGRESS = 3;

	/**
	 * Takeovers at the same position before the job fails (see JobRepository::acquire()).
	 */
	const MAX_TAKEOVERS = 3;

	/**
	 * StepResult::wait() is capped at this many seconds (the gate back-off maximum).
	 */
	const MAX_WAIT_SECONDS   = 300;
	const BUSY_RETRY_SECONDS = 5;
	const RESERVED_KEY       = JobContext::RESERVED_PREFIX;

	/**
	 * Repository.
	 *
	 * @var RunnerRepository
	 */
	private $repository;

	/**
	 * The Runner's own texts, translated in WordPress (RunnerTexts).
	 *
	 * @var RunnerTexts
	 */
	private $texts;

	/**
	 * Encodes a cursor to compare it: function( mixed ): string, which throws for a value JSON cannot hold as it is
	 * (PlainJson; never wp_json_encode(), which rewrites such a value: two cursors that differ would compare equal).
	 *
	 * @var callable
	 */
	private $encode;

	/**
	 * Whether this run is made without WordPress: a step may leave the job to WP-CLI (StepResult::LEAVE), and a
	 * storage method it cannot do here (NotHere) leaves it as it is too, never failed.
	 *
	 * @var bool
	 */
	private $web;

	/**
	 * Told why a run left its job to WP-CLI: function( Job|null $job, string $reason ): void, or null.
	 *
	 * @var callable|null
	 */
	private $on_left;

	/**
	 * The run that holds a job's lock in this tick ({job, token}), for a run that has to let it go (left()).
	 *
	 * @var array{job: Job, token: string}|null
	 */
	private $holding = null;

	/**
	 * Job types.
	 *
	 * @var JobTypes
	 */
	private $types;

	/**
	 * Redactor for logs and error messages.
	 *
	 * @var Redactor
	 */
	private $redactor;

	/**
	 * Returns the current time as a float.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Returns real memory usage in bytes.
	 *
	 * @var callable
	 */
	private $memory;

	/**
	 * Budget, or a callable( int $memory_at_start ): Budget.
	 *
	 * @var Budget|callable|null
	 */
	private $budget;

	/**
	 * Lock lease in seconds.
	 *
	 * @var int
	 */
	private $lease;

	/**
	 * Whether this process is WP-CLI (JobContext::is_cli()).
	 *
	 * @var bool
	 */
	private $cli;

	/**
	 * Called before every cursor write (tests only; see persist()).
	 *
	 * @var callable|null
	 */
	private $on_persist;

	/**
	 * The memory_limit of this process in bytes; <= 0 unlimited or unknown.
	 *
	 * @var int
	 */
	private $memory_limit;

	/**
	 * Placeholder => path, masked in error messages.
	 *
	 * @var array<string, string>
	 */
	private $paths;

	/**
	 * Cleans text for the log as for the screen (JobPresenter::clean()): what a step's data names (table names) can
	 * carry the site's host or paths.
	 *
	 * @var callable
	 */
	private $clean;

	/**
	 * Writes a job's log line to PHP's log when its own log cannot be written: function( string $line, array $extra ): void.
	 *
	 * @var callable
	 */
	private $php_log;

	/**
	 * Makes the mask of a job's log: function( Redactor $redactor, array $extra ): TextMask.
	 *
	 * @var callable
	 */
	private $mask;

	/**
	 * The budget when none is given: function( int $memory_at_start ): Budget.
	 *
	 * @var callable
	 */
	private $probe;

	/**
	 * The budget when none is given and this process is WP-CLI: function( int $memory_at_start ): Budget.
	 *
	 * @var callable
	 */
	private $own;

	/**
	 * The units of the tick under way (TickUnits) and the job it is for: kept with the job's cursor by persist()
	 * (UNITS_KEY), so the next tick judges by what this one measured.
	 *
	 * @var array{job: int, units: TickUnits}|null
	 */
	private $tick_units = null;

	/**
	 * Under the runner's reserved key of the cursor: the slowest time of each kind of unit (TickUnits::estimates()).
	 */
	const UNITS_KEY = 'units';

	/**
	 * Constructor.
	 *
	 * @param RunnerRepository     $repository Repository.
	 * @param JobTypes             $types      Job types.
	 * @param Redactor             $redactor   Redactor.
	 * @param array<string, mixed> $options    clock (callable: float), memory (callable: int), budget (Budget|callable), lease (int), memory_limit (int bytes), paths (placeholder => path), cli (bool: whether this process is WP-CLI; by default whether WP_CLI is defined and true), clean (callable: string => string; by default the plugin's JobPresenter::clean()), texts (RunnerTexts; by default translated), encode (callable: mixed => string, which throws for a value it cannot hold; by default PlainJson::encode()), hr_to_bytes (callable: string => int, how memory_limit is read when it is not given; by default wp_convert_hr_to_bytes()), web (bool: a run made without WordPress, see $web; by default false), probe (callable: int => Budget, the budget when none is given; by default from the probed runtime), own (callable: int => Budget, the same when this process is WP-CLI; by default Budget::of_process()), on_left (callable: Job|null, string => void).
	 */
	public function __construct( RunnerRepository $repository, JobTypes $types, Redactor $redactor, array $options = array() ) {
		$this->cli        = isset( $options['cli'] ) ? (bool) $options['cli'] : ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) );
		$this->repository = $repository;
		$this->types      = $types;
		$this->redactor   = $redactor;
		$this->clock      = isset( $options['clock'] ) && is_callable( $options['clock'] ) ? $options['clock'] : static function (): float {
			return microtime( true );
		};
		$this->memory     = isset( $options['memory'] ) && is_callable( $options['memory'] ) ? $options['memory'] : static function (): int {
			return memory_get_usage( true );
		};
		$this->budget     = isset( $options['budget'] ) && ( $options['budget'] instanceof Budget || is_callable( $options['budget'] ) ) ? $options['budget'] : null;
		$this->lease      = isset( $options['lease'] ) ? max( 10, (int) $options['lease'] ) : JobRepository::LOCK_SECONDS;
		if ( array_key_exists( 'memory_limit', $options ) ) {
			$this->memory_limit = (int) $options['memory_limit'];
		} else {
			$hr_to_bytes        = isset( $options['hr_to_bytes'] ) && is_callable( $options['hr_to_bytes'] ) ? $options['hr_to_bytes'] : 'wp_convert_hr_to_bytes';
			$this->memory_limit = (int) call_user_func( $hr_to_bytes, (string) ini_get( 'memory_limit' ) );
		}
		$this->on_persist = isset( $options['on_persist'] ) && is_callable( $options['on_persist'] ) ? $options['on_persist'] : null;
		$this->paths      = isset( $options['paths'] ) && is_array( $options['paths'] ) ? $options['paths'] : array(
			'{abspath}'    => rtrim( ABSPATH, '/\\' ),
			'{wp-content}' => WP_CONTENT_DIR,
		);
		// WordPress's defaults are callables, never called here: a run without WordPress gives its own (and is read so).
		$this->clean   = isset( $options['clean'] ) && is_callable( $options['clean'] ) ? $options['clean'] : array( self::class, 'wordpress_clean' );
		$this->php_log = isset( $options['php_log'] ) && is_callable( $options['php_log'] ) ? $options['php_log'] : array( self::class, 'to_php_log' );
		$this->mask    = isset( $options['mask'] ) && is_callable( $options['mask'] ) ? $options['mask'] : array( TextMask::class, 'for_installation' );
		$this->probe   = isset( $options['probe'] ) && is_callable( $options['probe'] ) ? $options['probe'] : array( self::class, 'probed_budget' );
		$this->own     = isset( $options['own'] ) && is_callable( $options['own'] ) ? $options['own'] : array( Budget::class, 'of_process' );
		$this->texts   = isset( $options['texts'] ) && $options['texts'] instanceof RunnerTexts ? $options['texts'] : new RunnerTexts();
		$this->encode  = isset( $options['encode'] ) && is_callable( $options['encode'] ) ? $options['encode'] : array( PlainJson::class, 'encode' );
		$this->web     = ! empty( $options['web'] );
		$this->on_left = isset( $options['on_left'] ) && is_callable( $options['on_left'] ) ? $options['on_left'] : null;
	}

	/**
	 * Advance a job as far as one budget allows.
	 *
	 * @param int        $job_id     Job id.
	 * @param float|null $started_at When the budget started: the web driver passes the request start
	 *                               (bootstrap time counts), a CLI loop passes the current time before
	 *                               each tick; null means now.
	 * @param string[]   $schema     What Schema::ensure() found the job table lacks (its problems), when the
	 *                               driver's migration failed; the job's own row may show more.
	 * @return TickResult
	 */
	public function tick( int $job_id, $started_at = null, array $schema = array() ): TickResult {
		$this->holding = null;
		try {
			return $this->tick_once( $job_id, $started_at, $schema );
		} catch ( NotHere $e ) {
			// The storage cannot do what this path needs here (RunnerRepository::can()); nothing of it was written.
			return $this->left( $job_id, $e->getMessage() );
		} finally {
			$this->holding = null;
		}
	}

	/**
	 * Let the job go and leave it as it is, for WP-CLI (TickResult::LEFT): a step that can go no further here
	 * (StepResult::LEAVE), a storage method this run cannot do (NotHere), a job taken over too often at its position,
	 * or, holding the site, a TransientFailure through every retry (the caller marks the last two held up where
	 * StepResult::held_up() or the retries say so). The lease is released (a lease that cannot
	 * be released lapses on its own); nothing is counted against the job and no failure is written. Of what the claim
	 * wrote (JobStore::claim()), the rest stays: for a job that was queued its status, attempts and start, for one
	 * taken over its takeover count and mark, and stale questions cleared.
	 *
	 * @param int    $job_id Job id.
	 * @param string $reason Why.
	 * @return TickResult
	 */
	private function left( int $job_id, string $reason ): TickResult {
		$job = null;
		if ( null !== $this->holding ) {
			$job = $this->holding['job'];
			try {
				$this->repository->release( $job, $this->holding['token'] );
			} catch ( \Throwable $e ) {
				unset( $e ); // The lease lapses on its own.
			}
			$this->holding = null;
		}
		$now = $this->repository->find( $job_id );
		if ( null !== $this->on_left ) {
			call_user_func( $this->on_left, null !== $now ? $now : $job, $reason );
		}
		return new TickResult( TickResult::LEFT, -1, null !== $now ? $now : $job, $reason );
	}

	/**
	 * Before the first write of a path that calls these storage methods after it: refuse the path here, with nothing
	 * written, when the storage cannot do one of them (RunnerRepository::can()).
	 *
	 * @param string ...$methods Methods of RunnerRepository.
	 * @return void
	 * @throws NotHere When one of them cannot be done here.
	 */
	private function needs( string ...$methods ): void {
		foreach ( $methods as $method ) {
			if ( ! $this->repository->can( $method ) ) {
				throw new NotHere( sprintf( 'This run cannot do %s here.', $method ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message: a method name.
			}
		}
	}

	/**
	 * One tick (tick()).
	 *
	 * @param int        $job_id     Job id.
	 * @param float|null $started_at When the budget started.
	 * @param string[]   $schema     What Schema::ensure() found the job table lacks.
	 * @return TickResult
	 * @throws NotHere When the storage cannot do what a path needs here.
	 */
	private function tick_once( int $job_id, $started_at, array $schema ): TickResult {
		$job = $this->repository->find( $job_id );
		if ( null === $job ) {
			return new TickResult( TickResult::MISSING, -1, null );
		}
		if ( ! in_array( $job->status, array( Job::QUEUED, Job::RUNNING, Job::PAUSED ), true ) ) {
			return new TickResult( TickResult::FINISHED, -1, $job );
		}
		$problems = array_values( array_unique( array_merge( $schema, $job->missing_columns ) ) );
		if ( array() !== $problems ) {
			// The table lacks columns this code writes and reads, or holds them narrower: a later write would
			// fail, or a default would stand in for a value. Failed with the reason, before anything else.
			return $this->fail_for_missing_columns( $job, $problems );
		}
		if ( array() !== $job->unreadable_columns ) {
			// Its cursor, options or questions cannot be read: no step runs on an empty stand-in (a step that ends on an
			// empty cursor, a restart from the first unit). Failed with the reason, before anything else.
			return $this->fail_unreadable( $job );
		}
		if ( ! $this->cli && ! $job->awaiting_answer() && $this->at_cli_only_step( $job ) ) {
			// Before anything writes the row (the gate, the lock, the cron count): nothing is counted, no driver follows up.
			// A job waiting for an answer says so first: the answer is given anywhere, the step then runs in WP-CLI.
			return new TickResult( TickResult::CLI, -1, $job, $this->cli_message( $job ) );
		}
		if ( $job->cron_deferrals > 0 ) {
			$this->needs( 'reset_cron_deferrals', 'record_blocked' ); // The gate's refusal is written after it.
			// The job has reached the Runner: whatever this tick does (runs, waits, is refused by the gate), it is
			// no longer one that late cron requests keep from running (Job::$cron_deferrals).
			$this->repository->reset_cron_deferrals( $job->id );
		}

		$gate = $this->repository->gate( $job );
		if ( ! $gate['allowed'] ) {
			if ( 'awaiting_answer' === $gate['reason'] ) {
				// Nothing to wait out: the job resumes when the answers are stored.
				return new TickResult( TickResult::PAUSED, -1, $job, $gate['message'] );
			}
			// The wait for this refusal comes from the gate (5, 15, 60, 300 s); record_blocked() prepares the next one.
			$this->repository->record_blocked( $job );
			return new TickResult( TickResult::BLOCKED, $gate['retry_after'], $job, $gate['message'] );
		}

		$held = $this->repository->acquire( $job_id, $this->lease );
		if ( null === $held ) {
			$job = $this->repository->find( $job_id );
			if ( null === $job ) {
				return new TickResult( TickResult::MISSING, -1, null );
			}
			if ( $job->awaiting_answer() ) {
				return new TickResult( TickResult::PAUSED, -1, $job, $this->texts->waiting() );
			}
			if ( ! in_array( $job->status, array( Job::QUEUED, Job::RUNNING, Job::PAUSED ), true ) ) {
				return new TickResult( TickResult::FINISHED, -1, $job );
			}
			return new TickResult( TickResult::BUSY, self::BUSY_RETRY_SECONDS, $job, $this->texts->busy() );
		}

		$this->holding = array(
			'job'   => $held['job'],
			'token' => $held['token'],
		); // From here on a run that is left lets the job go (left()).
		if ( array() !== $held['job']->unreadable_columns ) {
			// The row as the lock read it (it may have changed since the first read): the same as before the lock.
			$this->needs( 'fail_unreadable', 'note_held_back', 'owns_files_of', 'log_event' );
			try {
				$this->release( $held['job'], $held['token'] );
			} catch ( LockLost $lost ) {
				return new TickResult( TickResult::LOST, 0, $this->repository->find( $job_id ), $this->texts->lost() );
			}
			return $this->fail_unreadable( $held['job'] );
		}
		$job   = $held['job'];
		$token = $held['token'];

		$start  = is_numeric( $started_at ) ? (float) $started_at : $this->now();
		$logger = $this->logger_for( $job );
		if ( ! empty( $held['taken_over'] ) ) {
			$logger->warning(
				'The previous run ended without finishing; continuing from the last checkpoint',
				array(
					'step'      => $job->step,
					'takeovers' => $job->takeovers,
				)
			);
			if ( $job->takeovers >= self::MAX_TAKEOVERS ) {
				if ( $this->web ) {
					// A failed job cannot be taken again, and one that holds the site would leave it held for good: a run
					// without WordPress leaves it as it is, for WP-CLI, and says why.
					return $this->left( $job->id, self::takeover_message( $job ) );
				}
				try {
					return $this->fail( $job, $token, $logger, self::takeover_message( $job ) );
				} catch ( LockLost $lost ) {
					return new TickResult( TickResult::LOST, 0, $this->repository->find( $job_id ), $this->texts->lost() );
				}
			}
		} elseif ( $this->web && ! empty( $held['at_limit'] ) ) {
			// Left at the limit before (its lease let go, so this claim counted nothing): still where it was taken over
			// too often, it stays WP-CLI's until it moves on.
			return $this->left( $job->id, self::takeover_message( $job ) );
		}
		if ( ! empty( $held['healed'] ) ) {
			// Recorded, not hidden: the questions of a pause that never completed (or of a job failed while
			// waiting and retried) were cleared; the step asks again if it still needs to.
			$logger->warning( 'Stale questions cleared: the job was not paused when it carried them' );
		}
		try {
			$budget = $this->budget_for( (int) call_user_func( $this->memory ) );
		} catch ( BudgetExhausted $e ) {
			// The real cause, once, instead of three empty ticks and "could not make progress".
			try {
				return $this->fail( $job, $token, $logger, $e->getMessage() );
			} catch ( LockLost $lost ) {
				return new TickResult( TickResult::LOST, 0, $this->repository->find( $job_id ), $this->texts->lost() );
			}
		}

		try {
			return $this->run_steps( $job, $token, $logger, $budget, $start );
		} catch ( FenceClosed $e ) {
			// The write after a step returned would have entered the site with the uninstall fence closed (a step that
			// enters by a checkpoint is handled in run_steps() the same way): nothing was written; wait.
			$logger->warning( 'The site may not be changed now; waiting', array( 'error' => $this->describe( $e ) ) );
			try {
				$this->release( $job, $token );
			} catch ( LockLost $lost ) {
				unset( $lost ); // The lease lapses on its own.
			}
			return new TickResult( TickResult::WAITING, self::FENCE_WAIT_SECONDS, $job, $this->redactor->redact( $e->getMessage() ) );
		} catch ( LockLost $e ) {
			if ( $e->getPrevious() instanceof WriteRefused ) {
				$logger->warning( 'The database refused to write the progress; stopping without further writes', array( 'error' => $this->describe( $e ) ) );
				return new TickResult( TickResult::LOST, 0, $this->repository->find( $job_id ), $this->texts->refused() );
			}
			$logger->warning( 'Lock lost; stopping without further writes', array( 'error' => $this->describe( $e ) ) );
			return new TickResult( TickResult::LOST, 0, $this->repository->find( $job_id ), $this->texts->lost() );
		}
	}

	/**
	 * The step loop of one tick, under the lock.
	 *
	 * @param Job    $job    Job (updated in place).
	 * @param string $token  Lock token.
	 * @param Logger $logger Job log.
	 * @param Budget $budget Budget.
	 * @param float  $start  When the budget started.
	 * @return TickResult
	 * @throws LockLost When a fenced write refused; nothing is written afterwards.
	 * @throws FenceClosed When a write after a step returned would enter the site with the uninstall fence closed.
	 * @throws NotHere When the storage cannot do what a path needs here (tick() leaves the job as it is).
	 */
	private function run_steps( Job $job, string $token, Logger $logger, Budget $budget, float $start ): TickResult {
		$type = $this->types->get( $job->type );
		if ( null === $type ) {
			return $this->fail( $job, $token, $logger, sprintf( 'Unknown job type "%s".', $job->type ) );
		}
		$steps = array();
		foreach ( $type->steps() as $step ) {
			if ( $step instanceof Step ) {
				$steps[ $step->id() ] = $step;
			}
		}
		if ( array() === $steps ) {
			return $this->fail( $job, $token, $logger, sprintf( 'Job type "%s" has no steps.', $job->type ) );
		}
		$ids = array_keys( $steps );
		// One record of units for every run of a step in this tick, with what earlier ticks measured.
		$reserved         = $job->cursor[ self::RESERVED_KEY ] ?? null;
		$units            = new TickUnits( is_array( $reserved ) ? ( $reserved[ self::UNITS_KEY ] ?? array() ) : array() );
		$this->tick_units = array(
			'job'   => $job->id,
			'units' => $units,
		);

		$logger->info(
			'Tick started',
			array(
				'attempt'        => $job->attempts,
				'step'           => '' === $job->step ? $ids[0] : $job->step,
				'budget_seconds' => $budget->seconds,
				'budget_mb'      => (int) round( $budget->memory_bytes / 1048576 ),
				'assumed'        => $budget->assumed,
			)
		);

		while ( true ) {
			$step_id = '' === $job->step ? $ids[0] : $job->step;
			if ( ! isset( $steps[ $step_id ] ) ) {
				return $this->fail( $job, $token, $logger, sprintf( 'Unknown step "%s".', $step_id ) );
			}
			$step = $steps[ $step_id ];
			if ( ! $this->cli && $step instanceof CliOnly ) {
				// Moved on to it in this tick: the step before it is recorded as done.
				$this->release( $job, $token );
				return new TickResult( TickResult::CLI, -1, $job, $this->cli_message( $job ) );
			}
			$index  = (int) array_search( $step_id, $ids, true );
			$count  = count( $ids );
			$state  = $this->state_of( $job->cursor );
			$before = call_user_func( $this->encode, JobContext::strip_reserved( $job->cursor ) );

			$context = $this->context(
				$job,
				$job->cursor,
				$budget,
				$logger,
				$start,
				function ( array $cursor, int $percent, string $message ) use ( &$job, $token, $step_id, $step, $index, $count, &$state ) {
					// A checkpoint is progress only when the cursor moved; an identical one keeps the counters and the stall timestamp.
					$advanced = call_user_func( $this->encode, JobContext::strip_reserved( $job->cursor ) ) !== call_user_func( $this->encode, JobContext::strip_reserved( $cursor ) );
					if ( $advanced ) {
						$state = $this->reset( $state );
					}
					$this->persist( $job, $token, $step_id, $cursor, $state, self::overall( $index, $count, $percent ), $message, $advanced, self::site_state_of( $step, $cursor ), self::site_mark_of( $step, $cursor ) );
					$this->maybe_heartbeat( $job, $token );
				},
				$token
			);

			$units_before = $units->count();
			try {
				$result = $step->run( $context );
				$held   = self::site_state_of( $step, $result->cursor ); // Checked here: a value out of range fails the job.
				$mark   = self::site_mark_of( $step, $result->cursor );
				// Here too: a cursor that JSON cannot hold as it is fails the job before anything of it is written.
				$after = call_user_func( $this->encode, JobContext::strip_reserved( $result->cursor ) );
			} catch ( LockLost $e ) {
				throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged.
			} catch ( NotHere $e ) {
				throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: the job is left as it is (tick()).
			} catch ( StaleJob $e ) {
				throw new LockLost( $e->getMessage(), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message.
			} catch ( FenceClosed $e ) {
				// Not the job's failure: an uninstall holds the fence (UninstallFence). Nothing was written; the cursor
				// last written stays, the tries are not counted, and it waits.
				$logger->info( 'The site may not be changed now; waiting', array( 'reason' => $this->describe( $e ) ) );
				// What it waits for on the job too (its cursor as last written, not advanced), in a few words: it shows
				// while it waits, and the line above has the reason in full.
				$this->persist( $job, $token, $step_id, $job->cursor, $state, $job->progress, $this->texts->fence_closed(), false );
				$this->release( $job, $token );
				return new TickResult( TickResult::WAITING, self::FENCE_WAIT_SECONDS, $job, $this->redactor->redact( $e->getMessage() ) );
			} catch ( TransientFailure $e ) {
				if ( $e instanceof ConcurrentWriter ) {
					// Kept in the job log only (never in last_error): the one trace of two processes on one work
					// directory, and what to look for when a backup made around a takeover is questioned.
					$logger->warning( 'Another process wrote the same work directory; the volume is cut back to the last checkpoint and the step retried', array( 'step' => $step_id ) );
				}
				$state['retries'] = (int) $state['retries'] + 1;
				$message          = $this->describe( $e );
				if ( $state['retries'] > self::MAX_RETRIES ) {
					if ( $this->web && Job::SITE_UNTOUCHED !== $job->site_state ) {
						// Failed, a job that holds the site would hold it until WP-CLI retries it: a run without WordPress leaves
						// it as it is (the retries as last written), held up, and the next comes later (WebPace). WP-CLI goes
						// on from the retries as written: one more failure and it fails the job, for a retry with all of them.
						$logger->warning(
							'Step failed after every retry; left to WP-CLI, held up',
							array(
								'step'    => $step_id,
								'attempt' => $state['retries'],
								'error'   => $message,
							)
						);
						$left          = $this->left( $job->id, $this->redactor->redact( sprintf( 'Step "%s" failed %d times: %s', $step_id, $state['retries'], $message ) ) );
						$left->held_up = true;
						return $left;
					}
					// A problem of the moment that outlasted the back-off (a full disk, the database away): retrying may help.
					return $this->fail( $job, $token, $logger, sprintf( 'Step "%s" failed %d times: %s', $step_id, $state['retries'], $message ), Job::FAILURE_TEMPORARY );
				}
				$wait = JobRepository::BACKOFF_SECONDS[ min( $state['retries'] - 1, count( JobRepository::BACKOFF_SECONDS ) - 1 ) ];
				$logger->warning(
					'Step failed; will retry',
					array(
						'step'    => $step_id,
						'attempt' => $state['retries'],
						'wait'    => $wait,
						'error'   => $message,
					)
				);
				$this->persist( $job, $token, $step_id, $context->cursor(), $state, $job->progress, $job->progress_message, false );
				$this->release( $job, $token );
				return new TickResult( TickResult::WAITING, $wait, $job, $message );
			} catch ( Cancelled $e ) {
				$this->needs( 'reclaim_work' ); // The cleanup after the cancel reclaims the job's work.
				if ( Job::SITE_UNTOUCHED !== $job->site_state || ( 0 === $job->cancel_requested && ! $e->put_back ) ) {
					// Not a step's end of a requested cancel (or of a put-back that ends cancelled, as its cursor records,
					// whatever a retry or a take-over did to the request) with the site back as it was: failed, the lock
					// with it.
					return $this->fail( $job, $token, $logger, sprintf( 'Step "%s" ended the job as cancelled while %s.', $step_id, 0 === $job->cancel_requested ? 'no cancel was requested' : 'it still holds the site changed' ) );
				}
				// The step undid what it did to the site after a cancel was requested (or a put-back ended as its claim
				// recorded): cancelled as with the lock.
				$logger->info( $e->put_back ? 'The job is cancelled, as its put-back recorded' : 'The job is cancelled as requested', array( 'step' => $step_id ) );
				$this->transition( $job, $token, Job::CANCELLED, $e->said ? $e->getMessage() : '' );
				$this->cleanup( $job ); // Not a put-back's that keeps the restored copy (SwapStep::keeps_work(), cleanup()).
				return new TickResult( TickResult::FINISHED, -1, $job, $this->redactor->redact( $e->getMessage() ) );
			} catch ( Stopped $e ) {
				// The answers that stopped it go with the failure: a retry asks those questions again.
				return $this->fail( $job, $token, $logger, sprintf( 'Step "%s": %s', $step_id, $this->describe( $e ) ), '', '', $e->questions() );
			} catch ( Undone $e ) {
				if ( Job::SITE_UNTOUCHED !== $job->site_state ) {
					// The site is not recorded as put back: not an end, failed as any other failure (the retry goes on
					// putting it back).
					$logger->error( 'A step ended the job as undone while it holds the site changed' );
					return $this->fail( $job, $token, $logger, sprintf( 'Step "%s": %s', $step_id, $this->describe( $e ) ) );
				}
				// Not a failure: undone, as the administrator chose (or back to undone, as of its undo, after a redo that
				// did not stand: Undone::back()).
				$logger->info( 'The restore was undone' );
				$this->transition( $job, $token, Job::UNDONE, $e->getMessage(), '', '', array(), $e->at() );
				return new TickResult( TickResult::FINISHED, -1, $job, $this->redactor->redact( $e->getMessage() ) );
			} catch ( RetryFrom $e ) {
				if ( Job::SITE_UNTOUCHED !== $job->site_state ) {
					// A retry from an earlier step would drop the cursor that knows how to put the site back: failed as
					// any other failure, the retry continues this step.
					$logger->error( 'A step named a step to retry from while the job holds the site changed', array( 'retry_from' => $e->step() ) );
					return $this->fail( $job, $token, $logger, sprintf( 'Step "%s": %s', $step_id, $this->describe( $e ) ) );
				}
				if ( '' !== $job->held_by && '' === $this->repository->files_base( $job ) ) {
					// Taken over from another installation (held_by), its files in the storage directory it was started
					// with: a retry from here could not read them. Final, and said so.
					$logger->error( 'A job taken over from another installation would retry from files that are not here', array( 'retry_from' => $e->step() ) );
					return $this->fail( $job, $token, $logger, sprintf( 'Step "%1$s": %2$s %3$s', $step_id, $this->describe( $e ), $this->texts->files_elsewhere() ), Job::FAILURE_FINAL );
				}
				$from = array_search( $e->step(), $ids, true );
				if ( false === $from || $from > $index ) {
					// Not a step of this job at or before this one: failed as any other failure, the retry continues here.
					$logger->error( 'The step named a step to retry from that is not this one or one before it', array( 'retry_from' => $e->step() ) );
					return $this->fail( $job, $token, $logger, sprintf( 'Step "%s": %s', $step_id, $this->describe( $e ) ) );
				}
				$logger->info( 'A retry starts at an earlier step', array( 'retry_from' => $e->step() ) );
				return $this->fail( $job, $token, $logger, sprintf( 'Step "%s": %s', $step_id, $this->describe( $e ) ), '', $e->step() );
			} catch ( \Throwable $e ) {
				if ( $e instanceof TargetIncompatible ) {
					// The message names a few tables; the log keeps all of them. Names from the backup can carry the
					// site's host or a path: cleaned as on the screen, the message too, before anything is written.
					$clean   = $this->clean;
					$missing = array_map( $clean, $e->missing() );
					foreach ( array_chunk( array_map( $clean, $e->tables() ), 100 ) as $tables ) {
						$logger->error(
							'The database server cannot take what these tables use',
							array(
								'kind'    => $e->kind(),
								'missing' => $missing,
								'tables'  => $tables,
							)
						);
					}
					return $this->fail( $job, $token, $logger, sprintf( 'Step "%s": %s', $step_id, $clean( $this->describe( $e ) ) ), self::failure_of( $e ) );
				}
				// Lost work files, and a table changed under the export, are final; anything else may pass once its cause is fixed.
				return $this->fail( $job, $token, $logger, sprintf( 'Step "%s": %s', $step_id, $this->describe( $e ) ), self::failure_of( $e ) );
			}

			if ( StepResult::LEAVE === $result->kind ) {
				if ( ! $this->web ) {
					// Only a run made without WordPress leaves a job to WP-CLI; anywhere else it is the step's error.
					return $this->fail( $job, $token, $logger, sprintf( 'Step "%s" left the job to WP-CLI, which only a run made without WordPress does.', $step_id ) );
				}
				// Not progress and not a failure: nothing is written but the released lease (left()), so nothing counts
				// against the job however often it comes back here.
				$logger->info(
					'The job is left to WP-CLI',
					array(
						'step'    => $step_id,
						'reason'  => $result->message,
						'held_up' => $result->held_up,
					)
				);
				$left          = $this->left( $job->id, $result->message );
				$left->held_up = $result->held_up;
				return $left;
			}

			if ( StepResult::DONE === $result->kind ) {
				$units->begun(); // What the next step does in this tick is not the tick's first unit.
				$logger->info( 'Step done', array( 'step' => $step_id ) );
				$state = $this->reset( $state );
				if ( Job::SITE_CHANGING === $job->site_state ) {
					// Never past a step while the site is half changed: a completed job is not run again, and a later
					// step does not know how to put the site back.
					return $this->fail( $job, $token, $logger, sprintf( 'Step "%s" ended while the site is still being changed.', $step_id ) );
				}
				if ( $index + 1 >= $count ) {
					$this->persist( $job, $token, $step_id, array(), $state, 100, $result->message, true );
					$this->transition( $job, $token, Job::COMPLETED, '' );
					$logger->info( 'Job completed' );
					return new TickResult( TickResult::COMPLETED, -1, $job, $result->message );
				}
				$this->persist( $job, $token, $ids[ $index + 1 ], array(), $state, self::overall( $index + 1, $count, 0 ), $result->message, true );
				$this->maybe_heartbeat( $job, $token );
				if ( $context->should_stop() ) {
					return $this->pause( $job, $token, $logger, $context->stop_reason() );
				}
				continue;
			}

			if ( StepResult::WAIT === $result->kind ) {
				$seconds = $result->seconds;
				if ( $seconds > self::MAX_WAIT_SECONDS ) {
					$logger->info(
						'Wait shortened to the maximum',
						array(
							'requested' => $seconds,
							'maximum'   => self::MAX_WAIT_SECONDS,
						)
					);
					$seconds = self::MAX_WAIT_SECONDS;
				}
				$logger->info(
					'Step is waiting',
					array(
						'step'    => $step_id,
						'seconds' => $seconds,
						'reason'  => $result->message,
					)
				);
				$this->persist( $job, $token, $step_id, $result->cursor, $state, $job->progress, $result->message, false, $held, $mark );
				$this->release( $job, $token );
				return new TickResult( TickResult::WAITING, $seconds, $job, $result->message );
			}

			if ( StepResult::ASK === $result->kind ) {
				// Not progress (the counters and the stall timestamp stay), not a wait: the job pauses until a
				// person answers, and no driver follows up. The same step runs again after the answer.
				$this->needs( 'pause_for_answer' ); // Before the cursor is written.
				$logger->info(
					'Step asks for a decision',
					array(
						'step'      => $step_id,
						'questions' => count( $result->questions ),
					)
				);
				$this->persist( $job, $token, $step_id, $result->cursor, $state, $job->progress, $result->message, false, $held, $mark );
				try {
					$this->repository->pause_for_answer( $job, $token, $result->questions );
				} catch ( StaleJob $e ) {
					throw new LockLost( $e->getMessage(), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message.
				} catch ( \InvalidArgumentException $e ) {
					// Malformed questions: nothing was written (validation runs before the statement).
					return $this->fail( $job, $token, $logger, sprintf( 'Step "%s": %s', $step_id, $this->describe( $e ) ) );
				}
				return new TickResult( TickResult::PAUSED, -1, $job, $result->message );
			}

			// Progress: compared with the cursor before run(), so checkpoints made during the run count.
			$percent = self::overall( $index, $count, $result->percent );
			if ( $before === $after && $units->declined() && $units->count() === $units_before ) {
				// Told no before any unit in this run (TickUnits): the tick ends here, as when its budget is spent; not a
				// run without progress (the next tick's first unit goes). A run in which may_start_unit() let a unit go and
				// that moved nothing is one.
				return $this->pause( $job, $token, $logger, JobContext::STOP_UNIT );
			}
			if ( $before === $after ) {
				$state['no_progress'] = (int) $state['no_progress'] + 1;
				if ( $state['no_progress'] >= self::MAX_NO_PROGRESS ) {
					return $this->fail( $job, $token, $logger, sprintf( 'Step "%s" could not make progress within the budget (%d attempts).', $step_id, $state['no_progress'] ) );
				}
				$logger->warning(
					'Step made no progress',
					array(
						'step'    => $step_id,
						'attempt' => $state['no_progress'],
					)
				);
				$this->persist( $job, $token, $step_id, $result->cursor, $state, $percent, $result->message, false, $held, $mark );
				$this->release( $job, $token );
				return new TickResult( TickResult::MORE, 0, $job, $result->message );
			}
			$state = $this->reset( $state );
			$units->begun(); // The cursor moved: another run of the step in this tick does not start with the tick's first unit.
			$this->persist( $job, $token, $step_id, $result->cursor, $state, $percent, $result->message, true, $held, $mark );
			$this->maybe_heartbeat( $job, $token );
			if ( $context->should_stop() ) {
				return $this->pause( $job, $token, $logger, $context->stop_reason() );
			}
			if ( $units->declined() ) {
				// The step stopped before a unit that would not fit the time left: the tick ends, not another run of it.
				return $this->pause( $job, $token, $logger, JobContext::STOP_UNIT );
			}
		}
	}

	/**
	 * Run the cleanup of every step up to and including the current one,
	 * after a job was cancelled. Best effort: each step's failure is logged.
	 *
	 * Only for cancelled jobs. A failed job is never cleaned up here: it
	 * keeps its cursor and its work directory for a retry until the purge
	 * reclaims them after JobRepository::WORK_RETENTION_SECONDS. After the
	 * steps ran, the engine removes the whole work directory and the job's
	 * temporary tables itself (JobRepository::reclaim_work()), whatever the
	 * steps missed.
	 *
	 * For a restore cancelled by a put-back that keeps its restored copy
	 * (SwapStep::keeps_work()), whichever way it was cancelled (its own step,
	 * a cancel taken with the lock, a driver that lost the lock to it), the
	 * steps' cleanup runs (the swap's takes its maintenance file down) and the
	 * engine's reclaim does not: its work goes after
	 * JobRepository::WORK_RETENTION_SECONDS, as a failed job's
	 * (JobRepository::expire_work()).
	 *
	 * @param Job $job Cancelled job.
	 * @return int Steps cleaned.
	 */
	public function cleanup( Job $job ): int {
		$this->needs( 'reclaim_work' ); // Also before the cancel's transition (run_steps()): nothing is written then.
		$type = $this->types->get( $job->type );
		if ( null === $type ) {
			return 0;
		}
		$logger = $this->logger_for( $job );
		try {
			$budget = $this->budget_for( (int) call_user_func( $this->memory ) );
		} catch ( BudgetExhausted $e ) {
			$budget = new Budget( Thresholds::BUDGET_MIN_SECONDS, 0, true ); // Cleanup does not need a budget to run.
		}
		$context = $this->context( $job, $job->cursor, $budget, $logger, $this->now(), null );
		$cleaned = 0;
		$steps   = $type->steps();
		if ( in_array( 'cursor_json', $job->unreadable_columns, true ) ) {
			// A step's cleanup reads what it made from the cursor: on the empty stand-in it would clean up as if it had
			// made nothing, or the wrong things. The engine's reclaim below still runs.
			$logger->warning( 'The job\'s cursor cannot be read; the steps\' own cleanup was not run' );
			$steps = array();
		}
		foreach ( $steps as $step ) {
			if ( ! $step instanceof Step ) {
				continue;
			}
			try {
				$step->cleanup( $context );
				++$cleaned;
			} catch ( \Throwable $e ) {
				$logger->warning(
					'Cleanup failed',
					array(
						'step'  => $step->id(),
						'error' => $this->describe( $e ),
					)
				);
			}
			if ( $step->id() === $job->step ) {
				break;
			}
		}
		if ( SwapStep::keeps_work( $job ) ) {
			$logger->info( 'The restored copy is kept', array( 'days' => (int) ( JobRepository::WORK_RETENTION_SECONDS / 86400 ) ) );
		} else {
			$this->repository->reclaim_work( $job );
		}
		$logger->info( 'Cleanup finished', array( 'steps' => $cleaned ) );
		return $cleaned;
	}

	/**
	 * Current time.
	 *
	 * @return float
	 */
	private function now(): float {
		return (float) call_user_func( $this->clock );
	}

	/**
	 * Budget for this tick.
	 *
	 * @param int $memory_at_start Real memory usage at the start.
	 * @return Budget
	 */
	private function budget_for( int $memory_at_start ): Budget {
		// May throw BudgetExhausted: the callers decide whether that fails the job (tick) or is ignored (cleanup).
		if ( $this->budget instanceof Budget ) {
			return $this->budget;
		}
		if ( is_callable( $this->budget ) ) {
			$budget = call_user_func( $this->budget, $memory_at_start );
			if ( $budget instanceof Budget ) {
				return $budget;
			}
		}
		// The probe describes a request to the web server. A WP-CLI process has limits of its own, and its usage is
		// taken from those, not from the web server's.
		if ( $this->cli ) {
			return call_user_func( $this->own, $memory_at_start );
		}
		return call_user_func( $this->probe, $memory_at_start );
	}

	/**
	 * One line about a job from outside a tick (a driver's decision about
	 * its tick): in the job's log when the job's files are in the current
	 * storage directory, otherwise in the storage log, with the job's id
	 * and without the context.
	 *
	 * @param Job                  $job     Job.
	 * @param string               $level   Logger::INFO, Logger::WARNING or Logger::ERROR.
	 * @param string               $message Message (no paths, no site data).
	 * @param array<string, mixed> $context Context (numbers and identifiers).
	 * @return void
	 */
	public function note( Job $job, string $level, string $message, array $context = array() ): void {
		if ( $this->repository->owns_files_of( $job ) ) {
			$this->logger_for( $job )->log( $level, $message, $context );
			return;
		}
		$this->repository->log_event( sprintf( 'Job %d: %s', $job->id, $message ) );
	}

	/**
	 * Logger writing to the job's log file inside the storage directory.
	 *
	 * @param Job $job Job.
	 * @return Logger
	 */
	private function logger_for( Job $job ): Logger {
		$relative = '' !== $job->log_path ? $job->log_path : 'logs/job-' . $job->id . '.log';
		// A job that holds the site changed may run with its storage directory gone: its log then goes to PHP's, through
		// the same pipeline as any text that leaves the engine (PHP's log may be readable from the web).
		$storage  = $job->storage_path;
		$php_log  = $this->php_log;
		$fallback = static function ( string $line ) use ( $storage, $php_log ): void {
			call_user_func( $php_log, $line, '' !== $storage ? array( '{storage}' => $storage ) : array() );
		};
		$mask     = call_user_func( $this->mask, $this->redactor, '' !== $storage ? array( '{storage}' => $storage ) : array() );
		return new Logger( $job->storage_path . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative ), $mask, Logger::DEFAULT_MAX_BYTES, Job::SITE_UNTOUCHED !== $job->site_state ? $fallback : null );
	}

	/**
	 * Text cleaned as for the screen, in WordPress (Runner's "clean" by default).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function wordpress_clean( string $text ): string {
		return Plugin::instance()->job_presenter()->clean( $text );
	}

	/**
	 * The budget from the probed runtime, in WordPress (Runner's "probe" by default).
	 *
	 * @param int $memory_at_start Memory used when the tick started.
	 * @return Budget
	 * @throws BudgetExhausted When the limits leave too little.
	 */
	public static function probed_budget( int $memory_at_start ): Budget {
		return Budget::from_probe( Environment::cached_runtime(), $memory_at_start );
	}

	/**
	 * A job's log line in PHP's error log, through JobPresenter::clean() like every text that leaves the engine
	 * (fixed text when a mask fails).
	 *
	 * @param string                $line  Line (redacted).
	 * @param array<string, string> $extra Extra placeholder => path (the job's storage directory).
	 * @return void
	 */
	public static function to_php_log( string $line, array $extra = array() ): void {
		error_log( 'WP Checkpoint: ' . Plugin::instance()->job_presenter()->clean( $line, $extra ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the job's own log cannot be written.
	}

	/**
	 * Whether the job stands at a step only WP-CLI runs.
	 *
	 * @param Job $job Job.
	 * @return bool
	 */
	private function at_cli_only_step( Job $job ): bool {
		$type = $this->types->get( $job->type );
		if ( null === $type ) {
			return false;
		}
		$first = null;
		foreach ( $type->steps() as $step ) {
			if ( ! $step instanceof Step ) {
				continue;
			}
			$first = $first ?? $step;
			if ( $step->id() === $job->step ) {
				return $step instanceof CliOnly;
			}
		}
		return '' === $job->step && $first instanceof CliOnly;
	}

	/**
	 * What a driver other than WP-CLI says about a job at a step only WP-CLI runs.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	private function cli_message( Job $job ): string {
		return $this->texts->cli_only( $job->id );
	}

	/**
	 * The site state a step's cursor stands for (HoldsSite), or null for a step that does not change the site.
	 *
	 * @param Step                 $step   Step.
	 * @param array<string, mixed> $cursor Cursor.
	 * @return int|null
	 * @throws \UnexpectedValueException When the step gives a value that is not one of Job::SITE_*.
	 */
	private static function site_state_of( Step $step, array $cursor ) {
		if ( ! $step instanceof HoldsSite ) {
			return null;
		}
		$state = $step::site_state( JobContext::strip_reserved( $cursor ) );
		if ( null !== $state && ! in_array( $state, array( Job::SITE_UNTOUCHED, Job::SITE_CHANGING, Job::SITE_SWAPPED ), true ) ) {
			throw new \UnexpectedValueException( sprintf( 'Step "%s" gave a site state that is none of the known ones.', $step->id() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message; the presenter cleans it.
		}
		return $state;
	}

	/**
	 * The maintenance file's mark a step's cursor carries (MarksSite), or null.
	 *
	 * @param Step                 $step   Step.
	 * @param array<string, mixed> $cursor Cursor.
	 * @return string|null
	 */
	private static function site_mark_of( Step $step, array $cursor ) {
		return $step instanceof MarksSite ? $step::site_mark( JobContext::strip_reserved( $cursor ) ) : null;
	}

	/**
	 * Build a step context.
	 *
	 * @param Job                  $job        Job.
	 * @param array<string, mixed> $cursor     Stored cursor.
	 * @param Budget               $budget     Budget.
	 * @param Logger               $logger     Logger.
	 * @param float                $started_at Tick start.
	 * @param callable|null        $checkpoint Checkpoint callback.
	 * @param string               $token      Lock token ('' outside a run: no lease checks).
	 * @return JobContext
	 */
	private function context( Job $job, array $cursor, Budget $budget, Logger $logger, float $started_at, $checkpoint, string $token = '' ): JobContext {
		$lease  = '' === $token ? null : function ( bool $force ) use ( $job, $token ): void {
			if ( $force ) {
				if ( ! $this->repository->heartbeat( $job, $token, $this->lease ) ) {
					throw new LockLost( sprintf( 'Job %d: the lock is no longer held.', $job->id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message.
				}
				return;
			}
			$this->maybe_heartbeat( $job, $token );
		};
		$record = '' === $token ? null : function ( string $key, $value ) use ( $job, $token ): void {
			try {
				$this->repository->save_record( $job, $token, $key, $value );
			} catch ( StaleJob $e ) {
				throw new LockLost( $e->getMessage(), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message.
			}
		};
		return new JobContext(
			$job,
			$cursor,
			$budget,
			$logger,
			$this->clock,
			$this->memory,
			$started_at,
			$this->memory_limit,
			$checkpoint,
			$lease,
			array(
				'cli'   => $this->cli,
				'table' => $this->repository->jobs_table(),
			),
			$record,
			$token,
			'' !== $token && null !== $this->tick_units && $job->id === $this->tick_units['job'] ? $this->tick_units['units'] : null
		);
	}

	/**
	 * Why a job that was taken over MAX_TAKEOVERS times at the same position
	 * fails: which step and phase, never a path or the site. A takeover means
	 * the run ended without releasing the lock: killed at the time limit, a
	 * fatal error at the memory limit (the more common one at 128 MB), a
	 * crash, a restarted worker. The message does not guess which.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	private static function takeover_message( Job $job ): string {
		$phase = isset( $job->cursor['phase'] ) && is_string( $job->cursor['phase'] ) && 1 === preg_match( '/\A[a-z_]{1,32}\z/', $job->cursor['phase'] ) ? $job->cursor['phase'] : '-';
		return sprintf(
			'Stopped: step "%1$s" (phase %2$s) was interrupted at the same point %3$d times in a row without finishing (ended by the server\'s time or memory limit, or a crash). The job log shows where it stopped; the PHP error log shows why. Please report it with both.',
			'' === $job->step ? '-' : $job->step,
			$phase,
			$job->takeovers
		);
	}

	/**
	 * Runner state stored in the cursor.
	 *
	 * @param array<string, mixed> $cursor Stored cursor.
	 * @return array{retries: int, no_progress: int}
	 */
	private function state_of( array $cursor ): array {
		$state = isset( $cursor[ self::RESERVED_KEY ] ) && is_array( $cursor[ self::RESERVED_KEY ] ) ? $cursor[ self::RESERVED_KEY ] : array();
		return array(
			'retries'     => isset( $state['retries'] ) ? (int) $state['retries'] : 0,
			'no_progress' => isset( $state['no_progress'] ) ? (int) $state['no_progress'] : 0,
		);
	}

	/**
	 * State after real progress.
	 *
	 * @param array{retries: int, no_progress: int} $state State.
	 * @return array{retries: int, no_progress: int}
	 */
	private function reset( array $state ): array {
		$state['retries']     = 0;
		$state['no_progress'] = 0;
		return $state;
	}

	/**
	 * Overall percentage from the step index and the progress inside it.
	 *
	 * @param int $index   Step index.
	 * @param int $count   Number of steps.
	 * @param int $percent Progress within the step.
	 * @return int
	 */
	public static function overall( int $index, int $count, int $percent ): int {
		if ( $count <= 0 ) {
			return 0;
		}
		$percent = max( 0, min( 100, $percent ) );
		return (int) floor( ( $index + $percent / 100 ) / $count * 100 );
	}

	/**
	 * Fenced cursor write: the step's cursor is stripped of reserved keys,
	 * then the runner's state is added.
	 *
	 * @param Job                                   $job      Job (updated in place).
	 * @param string                                $token    Lock token.
	 * @param string                                $step     Step id.
	 * @param array<string, mixed>                  $cursor   Step cursor.
	 * @param array{retries: int, no_progress: int} $state    Runner state.
	 * @param int                                   $percent  Overall progress.
	 * @param string                                $message  Progress text.
	 * @param bool                                  $advanced Whether real progress was made (drives the stall timestamp).
	 * @param int|null                              $site_state Job::SITE_* the cursor stands for (HoldsSite), or null to leave it.
	 * @param string|null                           $site_mark  The maintenance file's mark the cursor carries (MarksSite), or null to leave it.
	 * @return void
	 * @throws LockLost When the write refused.
	 * @throws FenceClosed When the write would enter the site with the uninstall fence closed.
	 */
	private function persist( Job $job, string $token, string $step, array $cursor, array $state, int $percent, string $message, bool $advanced, $site_state = null, $site_mark = null ): void {
		$cursor                       = JobContext::strip_reserved( $cursor );
		$cursor[ self::RESERVED_KEY ] = $state;
		if ( null !== $this->tick_units && $job->id === $this->tick_units['job'] && array() !== $this->tick_units['units']->estimates() ) {
			$cursor[ self::RESERVED_KEY ][ self::UNITS_KEY ] = $this->tick_units['units']->estimates();
		}
		if ( null !== $this->on_persist ) {
			// Test seam: a replay test throws LockLost here to simulate a process that died after the disk
			// changed and before this cursor was written; nothing else is written after LockLost.
			call_user_func( $this->on_persist, $job, $step, $cursor );
		}
		$this->keep_in_full( $job, $message );
		try {
			$outrun = $this->repository->save_progress( $job, $token, $step, $cursor, $percent, $message, $advanced, $site_state, $site_mark );
		} catch ( StaleJob $e ) {
			throw new LockLost( $e->getMessage(), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message.
		}
		if ( $outrun > 0 ) {
			// The only word the person who asked to cancel gets on why the restore finished all the same.
			$this->logger_for( $job )->info( 'A cancel was requested while the site was being swapped; the swap was complete before it could act, so the restore goes on to its end', array( 'requested_at' => $outrun ) );
		}
	}

	/**
	 * Before a progress message that does not fit its column is stored, cut with a marker that says the job log has the
	 * full text (JobStore::cut_message()), the full text goes to the job log, so that what the marker says is so: once,
	 * not again while the column holds it cut the same way (a step that says the same each tick). Messages are written
	 * to fit (StoredMessageLengthTest): this is for what was not foreseen (a translation, a text with a long value).
	 *
	 * @param Job    $job     Job, as last written.
	 * @param string $message The message about to be stored.
	 * @return void
	 */
	private function keep_in_full( Job $job, string $message ): void {
		if ( JobStore::fits( $message ) || JobStore::cut_message( $message, $this->texts->cut_marker() ) === $job->progress_message ) {
			return;
		}
		$this->logger_for( $job )->info( 'The job\'s message in full (its column holds it cut)', array( 'message' => $message ) );
	}

	/**
	 * Extend the lease when less than half of it is left.
	 *
	 * @param Job    $job   Job.
	 * @param string $token Lock token.
	 * @return void
	 * @throws LockLost When the heartbeat refused.
	 */
	private function maybe_heartbeat( Job $job, string $token ): void {
		// The repository's clock is the database's (JobRepository::now()): lease written and judged on one clock.
		if ( $job->locked_until - $this->repository->now() >= (int) ( $this->lease / 2 ) ) {
			return;
		}
		if ( ! $this->repository->heartbeat( $job, $token, $this->lease ) ) {
			throw new LockLost( sprintf( 'Job %d: the lock is no longer held.', $job->id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message.
		}
	}

	/**
	 * Fenced status change.
	 *
	 * @param Job      $job     Job.
	 * @param string   $token   Lock token.
	 * @param string   $to      Target status.
	 * @param string   $error   Error message.
	 * @param string   $failure Kind of a failure (Job::FAILURE_*).
	 * @param string   $retry_from Id of the step a retry of a failed job starts at ('' for none).
	 * @param string[] $forget   Ids of questions whose answers a failure removes.
	 * @param int      $at       For undone: the finished_at to write (Undone::at(); 0 for now).
	 * @return void
	 * @throws LockLost When the write refused.
	 */
	private function transition( Job $job, string $token, string $to, string $error, string $failure = '', string $retry_from = '', array $forget = array(), int $at = 0 ): void {
		if ( in_array( $to, array( Job::CANCELLED, Job::UNDONE ), true ) && '' !== $error ) {
			// Said as the job's progress message (JobStore::write_transition(), redacted there as here).
			$this->keep_in_full( $job, $this->redactor->redact( $error ) );
		}
		try {
			$this->repository->transition( $job, $to, $error, $token, $failure, $retry_from, $forget, $at );
		} catch ( StaleJob $e ) {
			throw new LockLost( $e->getMessage(), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message.
		}
	}

	/**
	 * Give the lock back between ticks; a refusal means it was lost.
	 *
	 * @param Job    $job   Job.
	 * @param string $token Lock token.
	 * @return void
	 * @throws LockLost When the lock was not ours.
	 */
	private function release( Job $job, string $token ): void {
		if ( ! $this->repository->release( $job, $token ) ) {
			throw new LockLost( sprintf( 'Job %d: the lock is no longer held.', $job->id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message.
		}
	}

	/**
	 * Budget spent: release and ask for the next tick.
	 *
	 * @param Job    $job    Job.
	 * @param string $token  Lock token.
	 * @param Logger $logger Logger.
	 * @param string $reason Stop reason.
	 * @return TickResult
	 */
	private function pause( Job $job, string $token, Logger $logger, string $reason ): TickResult {
		$logger->info(
			'Budget spent',
			array(
				'reason'   => $reason,
				'progress' => $job->progress,
			)
		);
		$this->release( $job, $token );
		return new TickResult( TickResult::MORE, 0, $job, $job->progress_message );
	}

	/**
	 * Fail the job (fenced).
	 *
	 * @param Job      $job     Job.
	 * @param string   $token   Lock token.
	 * @param Logger   $logger  Logger.
	 * @param string   $message Error message (paths already masked).
	 * @param string   $failure Job::FAILURE_TEMPORARY (a passing problem), Job::FAILURE_FINAL (lost work
	 *                          files: a retry fails the same way; with a reason, see failure_of()), or ''
	 *                          when the cause does not say.
	 * @param string   $retry_from Id of the step a retry starts at (RetryFrom), '' to continue the failing one.
	 * @param string[] $forget   Ids of questions whose answers stopped the job (Stopped), removed in the same write.
	 * @return TickResult
	 */
	private function fail( Job $job, string $token, Logger $logger, string $message, string $failure = '', string $retry_from = '', array $forget = array() ): TickResult {
		$logger->error( 'Job failed', array( 'error' => $message ) );
		$this->transition( $job, $token, Job::FAILED, $message, $failure, $retry_from, $forget );
		return new TickResult( TickResult::FAILED, -1, $job, $this->redactor->redact( $message ) );
	}

	/**
	 * Fail a job whose row cannot be read (JobRepository::fail_unreadable()); one that holds the site changed is not
	 * failed (a failed job no longer puts the site back): it is not run, and goes on once its row is repaired.
	 *
	 * @param Job $job Job, as read.
	 * @return TickResult
	 */
	private function fail_unreadable( Job $job ): TickResult {
		$this->needs( 'fail_unreadable', 'note_held_back', 'owns_files_of', 'log_event' );
		$message = $this->texts->unreadable( JobRepository::unreadable_text( $job->unreadable_columns ) );
		$outcome = $this->repository->fail_unreadable( $job, $message ); // Not one that holds the site: FAIL_HELD.
		if ( JobRepository::FAIL_ERROR === $outcome ) {
			return new TickResult( TickResult::BLOCKED, JobRepository::BACKOFF_SECONDS[ count( JobRepository::BACKOFF_SECONDS ) - 1 ], $job, $this->redactor->redact( $message ) );
		}
		if ( JobRepository::FAIL_HELD === $outcome ) {
			$now = $this->repository->find( $job->id );
			if ( null === $now ) {
				return new TickResult( TickResult::MISSING, -1, null );
			}
			if ( ! in_array( $now->status, array( Job::QUEUED, Job::RUNNING, Job::PAUSED ), true ) ) {
				return new TickResult( TickResult::FINISHED, -1, $now );
			}
			if ( Job::SITE_UNTOUCHED !== $now->site_state && ! $now->is_locked( time() ) ) {
				// Not failed. A job that waits for an answer, or stands at a step only WP-CLI runs, says so as before:
				// no driver follows either up (a blocked tick is followed up after the back-off).
				if ( $now->awaiting_answer() ) {
					return new TickResult( TickResult::PAUSED, -1, $now, $this->texts->waiting() );
				}
				if ( ! $this->cli && $this->at_cli_only_step( $now ) ) {
					return new TickResult( TickResult::CLI, -1, $now, $this->cli_message( $now ) );
				}
				// Said as what it is, every time it is ticked; written to its log when the reason changes. The job's message
				// is a head that fits its column whole (written without a run: a cut one would say the log has what it may
				// not have), and names what cannot be read, so that another reason is another message.
				$said = $this->redactor->redact( $message ) . ' ' . $this->texts->held_unreadable();
				// From the same read as the reason said and logged ($job's), so the two name the same columns.
				if ( $this->repository->note_held_back( $now, $this->texts->held_unreadable_head( JobRepository::unreadable_parts( $job->unreadable_columns ) ) ) ) {
					$this->note( $now, Logger::WARNING, 'The job is not run', array( 'reason' => $said ) );
				}
				return new TickResult( TickResult::BLOCKED, JobRepository::BACKOFF_SECONDS[ count( JobRepository::BACKOFF_SECONDS ) - 1 ], $now, $said );
			}
			return new TickResult( TickResult::BUSY, self::BUSY_RETRY_SECONDS, $now, $this->texts->busy() );
		}
		$this->note( $job, Logger::ERROR, 'Job failed', array( 'error' => $message ) );
		return new TickResult( TickResult::FAILED, -1, $job, $this->redactor->redact( $message ) );
	}

	/**
	 * Fail a job the table cannot hold (JobRepository::fail_for_missing_columns()).
	 *
	 * @param Job      $job      Job, as read.
	 * @param string[] $problems What the table lacks (Schema::column_problems()).
	 * @return TickResult
	 */
	private function fail_for_missing_columns( Job $job, array $problems ): TickResult {
		$this->needs( 'fail_for_missing_columns', 'note_held_back', 'owns_files_of', 'log_event' );
		$message  = Schema::problem_message( $problems );
		$unusable = array_map( array( Schema::class, 'problem_column' ), $problems );
		$outcome  = $this->repository->fail_for_missing_columns( $job, $message, $unusable );
		if ( JobRepository::FAIL_ERROR === $outcome ) {
			// Not even the failure could be written: say why, and try again later (the columns may come back).
			return new TickResult( TickResult::BLOCKED, JobRepository::BACKOFF_SECONDS[ count( JobRepository::BACKOFF_SECONDS ) - 1 ], $job, $this->redactor->redact( $message ) );
		}
		if ( JobRepository::FAIL_HELD === $outcome ) {
			// A live run holds it (its own next tick fails it), or it ended meanwhile.
			$now = $this->repository->find( $job->id );
			if ( null === $now ) {
				return new TickResult( TickResult::MISSING, -1, null );
			}
			if ( ! in_array( $now->status, array( Job::QUEUED, Job::RUNNING, Job::PAUSED ), true ) ) {
				return new TickResult( TickResult::FINISHED, -1, $now );
			}
			if ( Job::SITE_UNTOUCHED !== $now->site_state && ! $now->is_locked( time() ) ) {
				// Not failed: a failed job no longer puts the site back. Said as what it is; written to its log when the
				// reason changes, through columns the table has (the statement would fail on a missing one).
				// The job's message: a head that fits its column whole, marked with what the table lacks (see fail_unreadable());
				// the log line carries the same mark, so the one on the page can be matched to its reason.
				$said = $this->redactor->redact( $message ) . ' ' . $this->texts->held_columns();
				$mark = substr( hash( 'sha256', implode( ',', $problems ) ), 0, 8 );
				if ( array() === array_intersect( array( 'progress_message', 'status', 'site_state', 'lock_token', 'locked_until' ), $unusable ) && $this->repository->note_held_back( $now, $this->texts->held_columns_head( $mark ) ) ) {
					$this->note(
						$now,
						Logger::WARNING,
						'The job is not run',
						array(
							'reason'  => $said,
							'problem' => $mark,
						)
					);
				}
				return new TickResult( TickResult::BLOCKED, JobRepository::BACKOFF_SECONDS[ count( JobRepository::BACKOFF_SECONDS ) - 1 ], $now, $said );
			}
			return new TickResult( TickResult::BUSY, self::BUSY_RETRY_SECONDS, $now, $this->texts->busy() );
		}
		$this->note( $job, Logger::ERROR, 'Job failed', array( 'error' => $message ) );
		return new TickResult( TickResult::FAILED, -1, $job, $this->redactor->redact( $message ) );
	}

	/**
	 * The kind of failure an exception from a step means (Job::stamp_failure()):
	 * final for lost work files, a table that changed under the export, a
	 * restore ledger of an older version, a restore on a server this
	 * version does not restore on, a backup whose file changed or is
	 * damaged, a swap's plan written for another site and a target
	 * database that cannot take what the backup uses, no kind for
	 * anything else.
	 *
	 * @param \Throwable $e Exception.
	 * @return string
	 */
	private static function failure_of( \Throwable $e ): string {
		if ( $e instanceof TableChanged ) {
			return Job::FAILURE_FINAL . ':' . Job::REASON_TABLE_CHANGED;
		}
		return $e instanceof WorkLost || $e instanceof LedgerOutdated || $e instanceof PlatformUnsupported || $e instanceof BackupUnusable || $e instanceof SiteChanged || $e instanceof TargetIncompatible ? Job::FAILURE_FINAL : '';
	}

	/**
	 * Class and message of an exception, with installation paths masked
	 * (fail closed to a fixed text). Secrets are redacted by the logger and
	 * the repository when the text is stored.
	 *
	 * @param \Throwable $e Exception.
	 * @return string
	 */
	private function describe( \Throwable $e ): string {
		$class  = get_class( $e );
		$short  = false !== strrpos( $class, '\\' ) ? substr( $class, strrpos( $class, '\\' ) + 1 ) : $class;
		$text   = $short . ': ' . $e->getMessage();
		$paths  = $this->paths;
		$masked = Report::mask_paths( $text, $paths );
		return is_string( $masked ) ? $masked : $short . ': ' . Report::failure_text();
	}
}
