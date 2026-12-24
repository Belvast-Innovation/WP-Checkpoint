<?php

namespace WPCheckpoint\Tests\Integration;

use WP_UnitTestCase;
use WPCheckpoint\Jobs\Budget;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\JobContext;
use WPCheckpoint\Jobs\JobRepository;
use WPCheckpoint\Jobs\JobStore;
use WPCheckpoint\Jobs\JobTypes;
use WPCheckpoint\Jobs\LockFile;
use WPCheckpoint\Jobs\Runner;
use WPCheckpoint\Jobs\StepResult;
use WPCheckpoint\Jobs\TableChanged;
use WPCheckpoint\Jobs\TickResult;
use WPCheckpoint\Jobs\TickUnits;
use WPCheckpoint\Jobs\WorkLost;
use WPCheckpoint\Jobs\TransientFailure;
use WPCheckpoint\Support\Deleter;
use WPCheckpoint\Support\Directories;
use WPCheckpoint\Support\Options;
use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Support\Schema;
use WPCheckpoint\Tests\Fixtures\Jobs\ClosureStep;
use WPCheckpoint\Tests\Fixtures\Jobs\FixtureJobType;
use WPCheckpoint\Tests\Fixtures\StorageDirs;

final class RunnerTest extends WP_UnitTestCase {

	/** @var string[]|null The storage directories in wp-content when the test started (StorageDirs); null before set_up(). */
	private $storage_before = null;

	/** @var Directories */
	private $dirs;

	/** @var string */
	private $base;

	/** @var float */
	private $now;

	/** @var int */
	private $memory;

	/** @var JobRepository */
	private $repo;

	/** @var JobTypes */
	private $types;

	/** @var string */
	private $root;

	public function set_up(): void {
		parent::set_up();
		\WPCheckpoint\Tests\Fixtures\RunTables::note(); // The run tables as the test finds them, put back at its end.
		$this->storage_before = StorageDirs::listing();
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::jobs_table() );
		Options::delete( Schema::OPTION );
		Options::delete( Directories::OPTION );
		$this->root = sys_get_temp_dir() . '/wpcheckpoint-runner-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->root . '/releases/a/wp-includes', 0755, true );
		mkdir( $this->root . '/releases/b/wp-includes', 0755, true );
		$this->dirs   = $this->site( 'releases/a' );
		$this->base   = $this->dirs->base();
		$this->now    = 1_800_000_000.0;
		$this->memory = 10 * 1048576;
		$this->repo   = $this->repo_for( $this->dirs );
		$this->types  = new JobTypes();
		Schema::ensure();
	}

	public function tear_down(): void {
		\WPCheckpoint\Tests\Fixtures\OpenTransaction::roll_back(); // What the test left uncommitted is not committed by what follows.
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::jobs_table() );
		Deleter::empty_directory( $this->root );
		@rmdir( $this->root );
		Options::delete( Schema::OPTION );
		Options::delete( Directories::OPTION );
		\WPCheckpoint\Tests\Fixtures\RunTables::put_back(); // The tables as the test found them, for the tests after it.
		parent::tear_down();
		if ( null !== $this->storage_before ) {
			StorageDirs::remove_made_since( $this->storage_before ); // The Directories it made has its directory in wp-content.
		}
	}

	private function site( string $abspath ): Directories {
		return new Directories( array( 'is_web_request' => false, 'document_root' => '', 'abspath' => $this->root . '/' . $abspath . '/' ) );
	}

	private function repo_for( Directories $dirs ): JobRepository {
		return new JobRepository( $dirs, null, function (): int {
			return (int) floor( $this->now );
		} );
	}

	/**
	 * A runner on the fake clock and fake memory reader.
	 */
	private function runner( int $seconds = 20, int $memory_budget = 32 * 1048576, array $options = array() ): Runner {
		return new Runner(
			$this->repo,
			$this->types,
			new Redactor( Redactor::installation_secrets() ),
			array_merge(
				array(
					'clock'        => function (): float {
						return $this->now;
					},
					'memory'       => function (): int {
						return $this->memory;
					},
					'budget'       => new Budget( $seconds, $memory_budget, false ),
					'memory_limit' => -1,
					'paths'        => array( '{abspath}' => rtrim( ABSPATH, '/' ) ),
				),
				$options
			)
		);
	}

	private function register( string $id, array $steps ): void {
		$this->types->add( new FixtureJobType( $id, $steps ) );
	}

	/**
	 * A counting step: one unit per loop, $units in total, each unit calls $on_unit( n ).
	 */
	private function counting_step( string $id, int $units, callable $on_unit ): ClosureStep {
		return new ClosureStep( $id, function ( JobContext $ctx ) use ( $units, $on_unit ): StepResult {
			$n = isset( $ctx->cursor()['n'] ) ? (int) $ctx->cursor()['n'] : 0;
			while ( $n < $units ) {
				if ( $ctx->should_stop() ) {
					return StepResult::progress( array( 'n' => $n ), (int) ( $n / $units * 100 ) );
				}
				++$n;
				$on_unit( $n, $ctx );
			}
			return StepResult::done( 'all ' . $units );
		} );
	}

	/**
	 * A step that times its units (JobContext::may_start_unit(), unit_took()) on the fake clock: unit n takes
	 * $cost( n ) seconds; a run returns progress after $per_run units, or when a unit is declined. $ran records each
	 * run ("run") and each unit ("id:n").
	 *
	 * @param string   $id      Step id.
	 * @param string   $kind    Kind of its units.
	 * @param int      $units   Units in total.
	 * @param callable $cost    function( int $n ): float.
	 * @param int      $per_run Units a run does at most.
	 * @param string[] $ran     What ran (by reference).
	 * @return ClosureStep
	 */
	private function timed_step( string $id, string $kind, int $units, callable $cost, int $per_run, array &$ran ): ClosureStep {
		return new ClosureStep(
			$id,
			function ( JobContext $ctx ) use ( $id, $kind, $units, $cost, $per_run, &$ran ): StepResult {
				$n     = (int) ( $ctx->cursor()['n'] ?? 0 );
				$here  = 0;
				$ran[] = 'run';
				while ( $n < $units ) {
					if ( $here >= $per_run || ! $ctx->may_start_unit( $kind ) ) {
						return StepResult::progress( array( 'n' => $n ), 50 );
					}
					$started = $ctx->elapsed();
					++$n;
					++$here;
					$this->now += $cost( $n );
					$ran[]      = $id . ':' . $n;
					$ctx->unit_took( $kind, $ctx->elapsed() - $started );
				}
				return StepResult::done( 'done' );
			}
		);
	}

	/**
	 * The Runner's own state of the job (the cursor's reserved key).
	 *
	 * @param int $id Job id.
	 * @return array<string, mixed>
	 */
	private function runner_state( int $id ): array {
		$cursor = $this->repo->find( $id )->cursor;
		return is_array( $cursor[ Runner::RESERVED_KEY ] ?? null ) ? $cursor[ Runner::RESERVED_KEY ] : array();
	}

	public function test_a_second_run_of_a_step_in_a_tick_does_not_start_a_unit_that_would_not_fit(): void {
		// Units of 9 seconds under a 20-second budget, a run doing one: after the first, 11 seconds are left, less than
		// 9 times TickUnits::MARGIN. The Runner runs the step again (its budget is not spent); that run's first unit is
		// not the tick's first, so it does not start, and the tick ends.
		$ran = array();
		$this->register(
			'timed',
			array(
				$this->timed_step(
					'slow',
					'test.slow',
					5,
					static function (): float {
						return 9.0;
					},
					1,
					$ran
				),
			)
		);
		$job    = $this->repo->create( 'timed' );
		$result = $this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::MORE, $result->status, $result->message );
		$this->assertSame( array( 'run', 'slow:1', 'run' ), $ran, 'run again in the tick, which started no unit, and not run a third time' );
		$this->assertSame( 1, $this->repo->find( $job->id )->cursor['n'] ?? null );
		$state = $this->runner_state( $job->id );
		$this->assertSame( 0, (int) ( $state['no_progress'] ?? -1 ), 'the run told no is not a run without progress' );
		$this->assertSame( 9.0, (float) ( $state[ Runner::UNITS_KEY ]['test.slow'] ?? 0.0 ), 'its time kept for the next tick' );
		// The next tick's first unit goes, whatever the estimate.
		$ran    = array();
		$result = $this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( array( 'run', 'slow:2', 'run' ), $ran );
	}

	public function test_a_kind_never_measured_does_not_start_second_in_a_tick_and_starts_first_in_the_next(): void {
		$ran = array();
		$one = static function (): float {
			return 1.0;
		};
		$this->register(
			'two',
			array(
				$this->timed_step( 'first', 'test.first', 1, $one, 10, $ran ),
				$this->timed_step( 'second', 'test.second', 3, $one, 10, $ran ),
			)
		);
		$job    = $this->repo->create( 'two' );
		$result = $this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::MORE, $result->status, $result->message );
		$this->assertSame( array( 'run', 'first:1', 'run' ), $ran, 'the second step\'s kind was never measured: it did not start, with 18 seconds left' );
		$this->assertSame( 'second', $this->repo->find( $job->id )->step );
		$this->assertSame( 0, (int) ( $this->runner_state( $job->id )['no_progress'] ?? -1 ) );
		$ran    = array();
		$result = $this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::COMPLETED, $result->status, $result->message );
		$this->assertSame( array( 'run', 'second:1', 'second:2', 'second:3' ), $ran, 'the next tick\'s first unit measured it, and the rest followed' );
	}

	public function test_a_tick_judges_a_kind_by_the_slowest_of_it_in_earlier_ticks(): void {
		// The first unit takes 9 seconds, every other 2. A 20-second budget: 13.5 seconds (9 times TickUnits::MARGIN)
		// must be left to start one.
		$ran = array();
		$this->register(
			'est',
			array(
				$this->timed_step(
					'kind',
					'test.kind',
					20,
					static function ( int $n ): float {
						return 1 === $n ? 9.0 : 2.0;
					},
					100,
					$ran
				),
			)
		);
		$job = $this->repo->create( 'est' );
		$this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( array( 'run', 'kind:1' ), $ran, 'the first tick: 11 seconds left after the slow one, and the step not run again' );
		$ran = array();
		$this->runner( 20 )->tick( $job->id, $this->now );
		// Units 2 to 5 take 8 seconds; then 12 are left, under the 13.5 the earlier tick's 9 seconds ask for (this
		// tick's own slowest, 2 seconds, would have let units start until 3 were left).
		$this->assertSame( array( 'run', 'kind:2', 'kind:3', 'kind:4', 'kind:5' ), $ran );
		$this->assertSame( 1.5, TickUnits::MARGIN, 'the control: the margin these numbers assume' );
		// The next tick judges by the slowest of the last tick that ran one (2 seconds), not by the 9 seconds of the
		// one before: units start while 3 seconds are left, nine of them (18 seconds).
		$ran = array();
		$this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( array( 'run', 'kind:6', 'kind:7', 'kind:8', 'kind:9', 'kind:10', 'kind:11', 'kind:12', 'kind:13', 'kind:14' ), $ran, 'one slow unit weighed on the next tick, not on every tick after it' );
	}

	public function test_a_tick_judges_by_its_own_slowest_when_it_is_slower_than_the_one_kept(): void {
		// Units of 2 seconds, but the tenth takes 9. The first tick runs nine (while 3 seconds are left) and keeps 2.
		$ran = array();
		$this->register(
			'own',
			array(
				$this->timed_step(
					'kind',
					'test.own',
					20,
					static function ( int $n ): float {
						return 10 === $n ? 9.0 : 2.0;
					},
					100,
					$ran
				),
			)
		);
		$job = $this->repo->create( 'own' );
		$this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertCount( 10, $ran, 'the control: nine units in the first tick: ' . implode( ' ', $ran ) );
		// The next tick's first unit takes 9 seconds: 11 are left, under 13.5. Kept, 2 seconds would have let it go on.
		$ran = array();
		$this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( array( 'run', 'kind:10' ), $ran );
	}

	/**
	 * A step that moves its cursor with no unit it times: a ready checkpoint, an untimed phase. $then returns what
	 * its second run returns.
	 *
	 * @param string   $id   Step id.
	 * @param string[] $ran  What ran (by reference).
	 * @param bool     $done Whether its first run ends the step (else it moves its cursor and returns progress).
	 * @return ClosureStep
	 */
	private function untimed_step( string $id, array &$ran, bool $done ): ClosureStep {
		return new ClosureStep(
			$id,
			function ( JobContext $ctx ) use ( $id, &$ran, $done ): StepResult {
				$ran[]      = $id;
				$this->now += 1.0;
				if ( $done ) {
					return StepResult::done( 'done' );
				}
				$n = (int) ( $ctx->cursor()['n'] ?? 0 );
				if ( 0 === $n ) {
					return StepResult::progress( array( 'n' => 1 ), 10 );
				}
				// Its second run in the tick: a timed unit, after work this tick did without one.
				if ( ! $ctx->may_start_unit( 'test.after' ) ) {
					return StepResult::progress( array( 'n' => 1 ), 10 );
				}
				$ran[] = $id . ':unit';
				$ctx->unit_took( 'test.after', 1.0 );
				return StepResult::done( 'done' );
			}
		);
	}

	public function test_work_a_tick_did_without_a_timed_unit_makes_the_next_unit_not_its_first(): void {
		// After a run that moved the cursor (the Runner runs the step again)...
		$ran = array();
		$this->register( 'moved', array( $this->untimed_step( 'plain', $ran, false ) ) );
		$job = $this->repo->create( 'moved' );
		$this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( array( 'plain', 'plain' ), $ran, 'its second run asked about a kind never measured, not the tick\'s first unit: it did not start' );
		// ...and after a step that ended (the Runner moves on to the next).
		$ran = array();
		$one = static function (): float {
			return 1.0;
		};
		$this->register( 'ended', array( $this->untimed_step( 'before', $ran, true ), $this->timed_step( 'after', 'test.after2', 2, $one, 10, $ran ) ) );
		$job = $this->repo->create( 'ended' );
		$this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( array( 'before', 'run' ), $ran, 'the next step\'s unit is not the tick\'s first: a kind never measured, it did not start' );
		// The control: as a tick's first unit it goes.
		$ran = array();
		$this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( array( 'run', 'after:1', 'after:2' ), $ran );
	}

	public function test_a_run_that_did_a_unit_and_moved_nothing_is_a_run_without_progress_though_then_told_no(): void {
		// A unit of 15 seconds that moves nothing, then the next is told no (5 seconds left): that run made no
		// progress, as before the tick kept its units; only a run told no before any unit is not counted.
		$runs = 0;
		$this->register(
			'stuck',
			array(
				new ClosureStep(
					'stuck',
					function ( JobContext $ctx ) use ( &$runs ): StepResult {
						++$runs;
						while ( $ctx->may_start_unit( 'test.stuck' ) ) {
							$started    = $ctx->elapsed();
							$this->now += 15.0;
							$ctx->unit_took( 'test.stuck', $ctx->elapsed() - $started );
						}
						return StepResult::progress( $ctx->cursor(), 10 ); // Its cursor as it was given.
					}
				),
			)
		);
		$job = $this->repo->create( 'stuck' );
		$this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( 1, $runs );
		$this->assertSame( 1, (int) ( $this->runner_state( $job->id )['no_progress'] ?? -1 ), 'counted' );
		$this->runner( 20 )->tick( $job->id, $this->now );
		$this->runner( 20 )->tick( $job->id, $this->now );
		$this->assertSame( Job::FAILED, $this->repo->find( $job->id )->status, 'three runs without progress fail it, as before' );
	}

	public function test_with_no_time_left_a_ticks_first_unit_still_goes_and_no_other(): void {
		// A tick started an hour ago: TickUnits lets its first unit go, whatever the budget, and no other.
		$ran = array();
		$one = static function (): float {
			return 1.0;
		};
		$this->register( 'late', array( $this->timed_step( 'unit', 'test.late', 3, $one, 10, $ran ) ) );
		$job = $this->repo->create( 'late' );
		foreach ( array( 1, 2, 3 ) as $n ) {
			$ran = array();
			$this->runner( 20 )->tick( $job->id, $this->now - 3600 );
			$this->assertSame( array( 'run', 'unit:' . $n ), $ran, "tick {$n}: its first unit, no other" );
		}
		$this->assertSame( Job::COMPLETED, $this->repo->find( $job->id )->status );
	}

	/**
	 * On the injected clock the budget rule is exact: a tick runs units until the first should_stop() after the
	 * budget is used up, so it goes over the budget by at most one unit, and the next tick carries on where it
	 * stopped. Twelve units of 0.3 seconds under a 2 second budget: seven in the first tick (2.1 seconds, one unit
	 * over), five in the second (1.5 seconds, done).
	 */
	public function test_a_tick_stops_at_the_first_unit_after_the_budget_is_used_up_and_ticks_add_up_to_one_run(): void {
		$seen = array();
		$this->register( 'paced', array( $this->counting_step( 'count', 12, function ( int $n ) use ( &$seen ): void {
			$this->now += 0.3;
			$seen[]     = $n;
		} ) ) );
		$job = $this->repo->create( 'paced' );

		$started = $this->now;
		$result  = $this->runner( 2 )->tick( $job->id, $started );
		$this->assertSame( TickResult::MORE, $result->status );
		$this->assertSame( 0, $result->retry_after );
		$this->assertSame( range( 1, 7 ), $seen, 'the budget is used up at unit 7 (2.1 seconds): one unit over, not two' );
		$this->assertEqualsWithDelta( 2.1, $this->now - $started, 0.0001, 'the tick returns right after the unit that used the budget up' );
		$this->assertSame( 7, $this->repo->find( $job->id )->cursor['n'] );

		$started = $this->now;
		$result  = $this->runner( 2 )->tick( $job->id, $started );
		$this->assertSame( TickResult::COMPLETED, $result->status );
		$this->assertSame( range( 1, 12 ), $seen, 'no unit repeated or skipped across ticks' );
		$this->assertEqualsWithDelta( 1.5, $this->now - $started, 0.0001, 'the rest fits in one budget' );
		$this->assertSame( Job::COMPLETED, $this->repo->find( $job->id )->status );
	}

	/**
	 * The same run on the real clock (no clock injected), which only shows that the Runner reads the real clock when
	 * none is given: the exact rule is the fake-clock test above. The wall-clock bounds are loose, as a busy host
	 * stretches a tick for reasons that have nothing to do with the budget; the lower bound (the budget is used up
	 * before a MORE is returned) is the part that cannot be stretched the wrong way.
	 */
	public function test_slow_step_respects_a_real_time_budget_and_ticks_add_up_to_one_run(): void {
		$seen = array();
		$this->register( 'slow', array( $this->counting_step( 'count', 12, function ( int $n ) use ( &$seen ): void {
			usleep( 300000 );
			$seen[] = $n;
		} ) ) );
		$runner = new Runner( $this->repo, $this->types, new Redactor(), array( 'budget' => new Budget( 2, 32 * 1048576, false ), 'memory_limit' => -1 ) );

		$job   = $this->repo->create( 'slow' );
		$ticks = 0;
		do {
			$started = microtime( true );
			$result  = $runner->tick( $job->id, $started );
			$took    = microtime( true ) - $started;
			++$ticks;
			$this->assertLessThan( 10.0, $took, 'a tick returns within budget + one unit, with room for a busy host' );
			if ( TickResult::MORE === $result->status ) {
				$this->assertGreaterThanOrEqual( 2.0, $took, 'the budget is used up before returning' );
				$this->assertSame( 0, $result->retry_after );
			}
		} while ( TickResult::COMPLETED !== $result->status && $ticks < 10 );

		$this->assertSame( TickResult::COMPLETED, $result->status );
		$this->assertGreaterThanOrEqual( 2, $ticks, 'the work did not fit in one budget' );
		$this->assertSame( range( 1, 12 ), $seen, 'no unit repeated or skipped across ticks' );
		$this->assertSame( Job::COMPLETED, $this->repo->find( $job->id )->status );
	}

	public function test_steps_run_in_order_with_progress_mapping_and_a_redacted_log(): void {
		$this->register( 'two', array(
			$this->counting_step( 'a', 3, function ( int $n, JobContext $ctx ): void {
				$this->now += 3; // Each unit costs 3 seconds on the fake clock.
				$ctx->logger()->info( 'unit ' . $n . ' with ' . DB_PASSWORD );
			} ),
			new ClosureStep( 'b', static function (): StepResult {
				return StepResult::done( 'b done' );
			} ),
		) );
		$job = $this->repo->create( 'two' );

		$result = $this->runner( 5 )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::MORE, $result->status );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::RUNNING, $stored->status );
		$this->assertSame( 'a', $stored->step );
		$this->assertSame( 2, $stored->cursor['n'], 'two units of 3 seconds fit a 5 second budget' );
		$this->assertSame( 33, $stored->progress, 'step a at 66% of 2 steps' );
		$this->assertSame( '', $stored->lock_token, 'released between ticks' );
		$this->assertFileExists( LockFile::path( $this->base, $job->id ), 'the lock file stays' );

		$result = $this->runner( 5 )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::COMPLETED, $result->status );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::COMPLETED, $stored->status );
		$this->assertSame( 100, $stored->progress );
		$this->assertSame( 'b', $stored->step );
		$this->assertFileDoesNotExist( LockFile::path( $this->base, $job->id ) );

		$log = (string) file_get_contents( $this->base . '/' . $stored->log_path );
		$this->assertStringContainsString( 'Tick started', $log );
		$this->assertStringContainsString( 'Step done', $log );
		$this->assertStringContainsString( 'Job completed', $log );
		$this->assertStringContainsString( 'unit 1', $log );
		$this->assertStringNotContainsString( DB_PASSWORD, $log );
	}

	public function test_lock_lost_during_a_step_stops_it_at_once(): void {
		$reached = false;
		$other   = $this->repo_for( $this->dirs );
		$this->register( 'cancelled', array( new ClosureStep( 'c', function ( JobContext $ctx ) use ( &$reached, $other ): StepResult {
			$ctx->checkpoint( array( 'i' => 1 ), 10 );
			$other->transition( $other->find( $ctx->job()->id ), Job::CANCELLED ); // An administrator cancels meanwhile.
			$ctx->checkpoint( array( 'i' => 2 ), 20 ); // Throws LockLost.
			$reached = true;
			return StepResult::done();
		} ) ) );
		$job    = $this->repo->create( 'cancelled' );
		$result = $this->runner()->tick( $job->id );
		$this->assertSame( TickResult::LOST, $result->status );
		$this->assertFalse( $reached, 'the step did not continue after the lock was lost' );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::CANCELLED, $stored->status );
		$this->assertSame( 1, $stored->cursor['i'], 'the cursor stays at the last successful checkpoint' );
		$this->assertSame( '', $stored->lock_token );
	}

	public function test_a_record_outlives_the_step_and_is_not_written_once_the_lock_is_lost(): void {
		$other = $this->repo_for( $this->dirs );
		$seen  = null;
		$this->register(
			'recording',
			array(
				new ClosureStep(
					'count',
					static function ( JobContext $ctx ): StepResult {
						$ctx->record( 'collations_mapped', 3 );
						return StepResult::done();
					}
				),
				new ClosureStep(
					'show',
					function ( JobContext $ctx ) use ( &$seen, $other ): StepResult {
						$seen = $ctx->options()['recorded'] ?? null;
						$ctx->checkpoint( array( 'i' => 1 ), 10 );
						$other->transition( $other->find( $ctx->job()->id ), Job::CANCELLED ); // An administrator cancels meanwhile.
						$ctx->record( 'late', 1 ); // Throws LockLost.
						return StepResult::done();
					}
				),
			)
		);
		$job    = $this->repo->create( 'recording', 0, array(), array( 'base' => 'kept' ) );
		$result = $this->runner()->tick( $job->id );
		$this->assertSame( TickResult::LOST, $result->status );
		$this->assertSame( array( 'collations_mapped' => 3 ), $seen, 'the next step reads what the first recorded' );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::CANCELLED, $stored->status );
		$this->assertSame( 'kept', $stored->options['base'], 'the options the job was created with stay' );
		$this->assertSame( array( 'collations_mapped' => 3 ), $stored->options['recorded'], 'written on the row, and the late record was not' );
	}

	public function test_transient_failures_back_off_and_fail_after_the_limit(): void {
		$this->register( 'flaky', array( new ClosureStep( 'f', static function (): StepResult {
			throw new TransientFailure( 'remote timed out' );
		} ) ) );
		$job     = $this->repo->create( 'flaky' );
		$created = $this->repo->find( $job->id )->progress_at;
		foreach ( array( 5, 15, 60, 300, 300 ) as $attempt => $wait ) {
			$result = $this->runner()->tick( $job->id );
			$this->assertSame( TickResult::WAITING, $result->status, 'attempt ' . ( $attempt + 1 ) );
			$this->assertSame( $wait, $result->retry_after );
			$this->assertStringContainsString( 'remote timed out', $result->message );
			$stored = $this->repo->find( $job->id );
			$this->assertSame( Job::RUNNING, $stored->status );
			$this->assertSame( $attempt + 1, $stored->cursor['__runner']['retries'] );
			$this->assertSame( $created, $stored->progress_at, 'a retried failure is not progress' );
			$this->now += $wait;
		}
		$result = $this->runner()->tick( $job->id );
		$this->assertSame( TickResult::FAILED, $result->status );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::FAILED, $stored->status );
		$this->assertStringContainsString( 'failed 6 times', $stored->last_error );
		$this->assertStringContainsString( 'TransientFailure: remote timed out', $stored->last_error );
		$this->assertSame( Job::FAILURE_TEMPORARY, $stored->failure_kind, 'a problem of the moment: retrying may help' );
		$this->assertTrue( $stored->retry_useful() );
		$this->repo->transition( $stored, Job::QUEUED );
		$this->assertSame( '', $this->repo->find( $job->id )->failure_kind, 'a retry clears it' );
	}

	public function test_lost_work_files_fail_the_job_for_good(): void {
		$this->register( 'lost', array(
			new ClosureStep( 'only', static function (): StepResult {
				throw new WorkLost( 'The index is missing; the work directory was lost or changed.' );
			} ),
		) );
		$job = $this->repo->create( 'lost' );
		$result = $this->runner()->tick( $job->id );
		$this->assertSame( TickResult::FAILED, $result->status );
		$this->assertFalse( $result->job->retry_useful(), 'the tick answers with Retry hidden already' );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::FAILURE_FINAL, $stored->failure_kind, 'a retry resumes from the same lost files' );
		$this->assertSame( '', $stored->failure_reason, 'lost work files need no reason' );
		$this->assertFalse( $stored->retry_useful() );
		$this->assertTrue( $stored->can_retry(), 'still accepted by the engine; the screen only stops offering it' );
	}

	public function test_a_table_changed_under_the_export_fails_the_job_for_good_with_its_reason(): void {
		$this->register( 'rekeyed', array(
			new ClosureStep( 'only', static function (): StepResult {
				throw new TableChanged( 'The structure of table wp_x changed while it was being exported.' );
			} ),
		) );
		$job    = $this->repo->create( 'rekeyed' );
		$result = $this->runner()->tick( $job->id );
		$this->assertSame( Job::FAILURE_FINAL, $result->job->failure_kind );
		$this->assertSame( Job::REASON_TABLE_CHANGED, $result->job->failure_reason, 'the tick answers with the reason already' );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::FAILURE_FINAL, $stored->failure_kind );
		$this->assertSame( Job::REASON_TABLE_CHANGED, $stored->failure_reason );
		$this->assertFalse( $stored->retry_useful() );
		$this->repo->transition( $stored, Job::QUEUED );
		$this->assertSame( '', $this->repo->find( $job->id )->failure_reason, 'a retry clears it with the kind' );
	}

	public function test_other_exceptions_fail_the_job_with_a_masked_message_and_cleanup_runs(): void {
		$cleaned = array();
		$this->register( 'broken', array(
			new ClosureStep( 'first', static function (): StepResult {
				return StepResult::done();
			}, function () use ( &$cleaned ): void {
				$cleaned[] = 'first';
			} ),
			new ClosureStep( 'second', static function (): StepResult {
				throw new \RuntimeException( 'cannot write ' . ABSPATH . 'wp-content/x with ' . DB_PASSWORD );
			}, function () use ( &$cleaned ): void {
				$cleaned[] = 'second';
				throw new \RuntimeException( 'cleanup broke' );
			} ),
			new ClosureStep( 'third', static function (): StepResult {
				return StepResult::done();
			}, function () use ( &$cleaned ): void {
				$cleaned[] = 'third';
			} ),
		) );
		$job    = $this->repo->create( 'broken' );
		$result = $this->runner()->tick( $job->id );
		$this->assertSame( TickResult::FAILED, $result->status );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::FAILED, $stored->status );
		$this->assertSame( 'second', $stored->step );
		$this->assertStringContainsString( 'Step "second": RuntimeException: cannot write {abspath}/wp-content/x', $stored->last_error );
		$this->assertStringNotContainsString( rtrim( ABSPATH, '/' ), $stored->last_error );
		$this->assertStringNotContainsString( DB_PASSWORD, $stored->last_error );
		$this->assertSame( '', $stored->failure_kind, 'the cause does not say whether it repeats: a retry is offered' );
		$this->assertTrue( $stored->retry_useful() );
		$this->assertStringNotContainsString( DB_PASSWORD, $result->message );
		$this->assertFileDoesNotExist( LockFile::path( $this->base, $job->id ) );

		$this->assertSame( 1, $this->runner()->cleanup( $stored ), 'steps up to the current one; a failing cleanup is logged' );
		$this->assertSame( array( 'first', 'second' ), $cleaned );
		$this->assertStringContainsString( 'Cleanup failed', (string) file_get_contents( $this->base . '/' . $stored->log_path ) );
	}

	/**
	 * A cursor JSON cannot hold as it is (a string that is not valid UTF-8) is never written as something else: the
	 * job fails at the step, with the cursor as last written, however the step handed the cursor over.
	 *
	 * @dataProvider ways_to_hand_a_cursor_over
	 *
	 * @param string $way How the step hands its cursor over.
	 */
	public function test_a_cursor_that_json_cannot_hold_fails_the_job_and_is_not_written_as_something_else( string $way ): void {
		$read = null;
		$make = static function ( string $name ) use ( $way, &$read ): ClosureStep {
			return new ClosureStep(
				's',
				static function ( JobContext $ctx ) use ( $way, $name, &$read ): StepResult {
					$cursor = array(
						'seen' => 1 + (int) ( $ctx->cursor()['seen'] ?? 0 ),
						'name' => $name,
					);
					if ( $cursor['seen'] > 1 ) {
						$read = $ctx->cursor()['name'] ?? null; // What the step is given back, in this tick or a later one.
						return StepResult::done();
					}
					if ( 'checkpoint' === $way ) {
						$ctx->checkpoint( $cursor, 10, 'at a name' );
					}
					if ( 'wait' === $way ) {
						return StepResult::wait( 5, $cursor, 'waiting' );
					}
					if ( 'ask' === $way ) {
						return StepResult::ask(
							$cursor,
							array(
								array(
									'id'      => 'go_on',
									'kind'    => 'confirm',
									'choices' => array( 'yes', 'no' ),
								),
							),
							'asking'
						);
					}
					return StepResult::progress( $cursor, 10, 'at a name' );
				}
			);
		};

		// The control: with a name JSON holds, the cursor is written and read back as the step gave it.
		$this->register( 'named', array( $make( 'plain.txt' ) ) );
		$job = $this->repo->create( 'named' );
		$this->assertNotSame( TickResult::FAILED, $this->runner()->tick( $job->id )->status );
		// The step went on within the tick and was given the name back, or the tick ended (a wait, a question) and the
		// row holds it.
		$this->assertSame( 'plain.txt', $read ?? ( $this->repo->find( $job->id )->cursor['name'] ?? null ) );
		$read = null;

		$this->types = new JobTypes();
		$this->register( 'named', array( $make( "bad\xff.txt" ) ) );
		$job    = $this->repo->create( 'named' );
		$result = $this->runner()->tick( $job->id );
		$this->assertSame( TickResult::FAILED, $result->status );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::FAILED, $stored->status );
		$this->assertStringContainsString( 'Step "s": JsonException', $stored->last_error );
		$this->assertArrayNotHasKey( 'name', $stored->cursor, 'nothing of the cursor was written' );
		$this->assertArrayNotHasKey( 'seen', $stored->cursor );
		$this->assertNull( $read, 'and the step was not run again on it' );
		$this->assertSame( array(), $stored->questions );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function ways_to_hand_a_cursor_over(): array {
		return array(
			'progress'   => array( 'progress' ),
			'checkpoint' => array( 'checkpoint' ),
			'wait'       => array( 'wait' ),
			'ask'        => array( 'ask' ),
		);
	}

	public function test_no_progress_three_times_fails_but_checkpoints_count_as_progress(): void {
		$this->register( 'stuck', array( new ClosureStep( 's', static function ( JobContext $ctx ): StepResult {
			return StepResult::progress( $ctx->cursor(), 0, 'still here' );
		} ) ) );
		$job = $this->repo->create( 'stuck' );
		foreach ( array( 1, 2 ) as $attempt ) {
			$result = $this->runner()->tick( $job->id );
			$this->assertSame( TickResult::MORE, $result->status );
			$this->assertSame( $attempt, $this->repo->find( $job->id )->cursor['__runner']['no_progress'] );
		}
		$result = $this->runner()->tick( $job->id );
		$this->assertSame( TickResult::FAILED, $result->status );
		$this->assertStringContainsString( 'could not make progress within the budget (3 attempts)', $this->repo->find( $job->id )->last_error );

		$this->register( 'checkpointing', array( new ClosureStep( 'c', function ( JobContext $ctx ): StepResult {
			$i = isset( $ctx->cursor()['i'] ) ? (int) $ctx->cursor()['i'] : 0;
			$ctx->checkpoint( array( 'i' => $i + 1 ), 50 );
			$this->now += 30; // Budget spent after the checkpoint.
			return StepResult::progress( array( 'i' => $i + 1 ), 50 );
		} ) ) );
		$job = $this->repo->create( 'checkpointing' );
		foreach ( array( 1, 2, 3, 4 ) as $i ) {
			$result = $this->runner()->tick( $job->id, $this->now );
			$this->assertSame( TickResult::MORE, $result->status );
			$this->assertSame( 0, $this->repo->find( $job->id )->cursor['__runner']['no_progress'], 'the cursor moved through the checkpoint' );
			$this->assertSame( $i, $this->repo->find( $job->id )->cursor['i'] );
		}
	}

	public function test_a_dead_process_is_taken_over_from_the_last_checkpoint(): void {
		$seen = array();
		$this->register( 'resumable', array( $this->counting_step( 'count', 6, function ( int $n, JobContext $ctx ) use ( &$seen ): void {
			$seen[] = $n;
			$ctx->checkpoint( array( 'n' => $n ), $n * 16 );
			$this->now += 4;
		} ) ) );
		$job    = $this->repo->create( 'resumable' );
		$result = $this->runner( 10 )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::MORE, $result->status );
		$this->assertSame( array( 1, 2, 3 ), $seen );

		// Another process takes the lock and dies without releasing it.
		$dead = $this->repo->acquire( $job->id, 120 );
		$this->assertNotNull( $dead );
		$this->assertSame( TickResult::BUSY, $this->runner( 10 )->tick( $job->id, $this->now )->status );
		$this->now += 121;

		$result = $this->runner( 10 )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::COMPLETED, $result->status, 'the expired lock was taken over and the rest fits one budget' );
		$this->assertSame( range( 1, 6 ), $seen, 'resumed from the last checkpoint, nothing repeated' );
	}

	public function test_gate_busy_finished_and_missing_results(): void {
		$this->register( 'plain', array( new ClosureStep( 'p', static function (): StepResult {
			return StepResult::done();
		} ) ) );
		$this->assertSame( TickResult::MISSING, $this->runner()->tick( 424242 )->status );

		$job  = $this->repo->create( 'plain' );
		$held = $this->repo->acquire( $job->id );
		$busy = $this->runner()->tick( $job->id );
		$this->assertSame( TickResult::BUSY, $busy->status );
		$this->assertSame( 5, $busy->retry_after );
		$this->repo->release( $held['job'], $held['token'] );

		$this->assertSame( TickResult::COMPLETED, $this->runner()->tick( $job->id )->status );
		$done = $this->runner()->tick( $job->id );
		$this->assertSame( TickResult::FINISHED, $done->status );
		$this->assertSame( -1, $done->retry_after );

		$old  = $this->repo->create( 'plain' );
		$next = $this->site( 'releases/b' );
		$next->base();
		$this->assertTrue( $next->state()['clone_detected'] );
		$this->repo = $this->repo_for( $next );
		$blocked    = $this->runner()->tick( $old->id );
		$this->assertSame( TickResult::BLOCKED, $blocked->status );
		$this->assertSame( 5, $blocked->retry_after );
		$this->assertSame( 15, $this->runner()->tick( $old->id )->retry_after, 'back-off grows' );
		$this->assertStringContainsString( 'clone notice', $blocked->message );
	}

	public function test_memory_budget_stops_after_the_unit_that_crosses_it(): void {
		$this->register( 'hungry', array( $this->counting_step( 'eat', 10, function (): void {
			$this->memory += 20 * 1048576;
		} ) ) );

		$job    = $this->repo->create( 'hungry' );
		$result = $this->runner( 20, 32 * 1048576 )->tick( $job->id );
		$this->assertSame( TickResult::MORE, $result->status );
		$this->assertSame( 2, $this->repo->find( $job->id )->cursor['n'], '10 + 20 fits, 10 + 40 exceeds the 32 MB growth budget' );

		$this->memory = 10 * 1048576;
		$job          = $this->repo->create( 'hungry' );
		$result       = $this->runner( 20, 100 * 1048576, array( 'memory_limit' => 64 * 1048576 ) )->tick( $job->id );
		$this->assertSame( TickResult::MORE, $result->status );
		$this->assertSame( 3, $this->repo->find( $job->id )->cursor['n'], '70 MB + 8 MB headroom exceeds the 64 MB limit; 50 MB did not' );

		$this->memory = 10 * 1048576;
		$job          = $this->repo->create( 'hungry' );
		$result       = $this->runner( 20, 100 * 1048576, array( 'memory_limit' => -1 ) )->tick( $job->id );
		$this->assertSame( 5, $this->repo->find( $job->id )->cursor['n'], 'unlimited: only the growth budget stops it' );
	}

	public function test_a_job_that_only_waits_is_still_given_up_after_a_day(): void {
		$this->register( 'patient', array( new ClosureStep( 'w', static function ( JobContext $ctx ): StepResult {
			return StepResult::wait( 3600, $ctx->cursor(), 'remote busy' );
		} ) ) );
		$job     = $this->repo->create( 'patient' );
		$created = $this->repo->find( $job->id )->progress_at;
		for ( $i = 0; $i < 25; $i++ ) {
			$result = $this->runner()->tick( $job->id );
			$this->assertSame( TickResult::WAITING, $result->status );
			$this->assertSame( 300, $result->retry_after, 'capped at the gate back-off maximum' );
			$this->assertSame( $created, $this->repo->find( $job->id )->progress_at, 'waiting is not progress' );
			$this->now += 3600;
		}
		$this->assertStringContainsString( 'Wait shortened to the maximum', (string) file_get_contents( $this->base . '/' . $this->repo->find( $job->id )->log_path ) );
		$this->repo->reap();
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::FAILED, $stored->status );
		$this->assertStringContainsString( '24 hours', $stored->last_error );
		$this->assertSame( '', $stored->failure_kind, 'nothing drove it: not a problem of the server, and nothing says it repeats' );
		$this->assertTrue( $stored->retry_useful() );
	}

	public function test_a_message_longer_than_its_column_is_stored_cut_with_the_marker_and_the_job_log_has_it_whole_once(): void {
		$long = 'The step waits for ' . implode( ' ', array_fill( 0, 30, 'something' ) ) . ' to end.';
		$run  = 'wait:' . str_repeat( 'no-space-in-it-', 20 );
		$said = 'A short wait.';
		$this->register(
			'wordy',
			array(
				new ClosureStep(
					'w',
					static function ( JobContext $ctx ) use ( &$said ): StepResult {
						return StepResult::wait( 60, $ctx->cursor(), $said );
					}
				),
			)
		);
		$job  = $this->repo->create( 'wordy' );
		$log  = function () use ( $job ): string {
			$stored = $this->repo->find( $job->id );
			return (string) @file_get_contents( $this->base . '/' . $stored->log_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- none yet is ''.
		};
		$tick = function () use ( $job ): Job {
			$this->now += 600;
			$this->assertSame( TickResult::WAITING, $this->runner()->tick( $job->id )->status );
			return $this->repo->find( $job->id );
		};
		$full = 'The job\'s message in full (its column holds it cut)';

		// The control: a message that fits is stored as it is, with no marker, and nothing more is logged.
		$this->assertSame( 'A short wait.', $tick()->progress_message );
		$this->assertStringContainsString( 'Tick started', $log(), 'the control: the log is there and read' );
		$this->assertSame( 0, substr_count( $log(), $full ), 'the line is counted below, where it is written' );

		$said   = $long;
		$stored = $tick()->progress_message;
		$this->assertLessThanOrEqual( 191, mb_strlen( $stored ) );
		$this->assertStringEndsWith( JobStore::CUT_MARKER, $stored, 'through the column\'s own fitting (wpdb) too' );
		$this->assertStringStartsWith( 'The step waits for something something', $stored );
		$this->assertSame( 1, substr_count( $log(), $full ) );
		$this->assertStringContainsString( '"message":"' . $long . '"', $log(), 'whole' );
		$this->assertSame( $stored, $tick()->progress_message, 'the same again' );
		$this->assertSame( 1, substr_count( $log(), $full ), 'not again while the column holds it cut the same way' );

		// No word's end early enough: the marker alone, nothing of the run.
		$said   = $run;
		$stored = $tick()->progress_message;
		$this->assertSame( ltrim( JobStore::CUT_MARKER ), $stored );
		$this->assertSame( 2, substr_count( $log(), $full ) );
		$this->assertStringContainsString( $run, $log() );
	}

	public function test_steps_cannot_overwrite_the_runner_state_through_the_cursor(): void {
		$this->register( 'sneaky', array( new ClosureStep( 'x', function ( JobContext $ctx ): StepResult {
			$this->assertArrayNotHasKey( '__runner', $ctx->cursor(), 'the step never sees the runner state' );
			$ctx->checkpoint( array( '__runner' => array( 'retries' => 99, 'no_progress' => 99 ), '__runner_extra' => 1, 'k' => 1 ), 10 );
			throw new TransientFailure( 'after checkpoint' );
		} ) ) );
		$job = $this->repo->create( 'sneaky' );
		$this->assertSame( 5, $this->runner()->tick( $job->id )->retry_after, 'the checkpoint moved the cursor: first failure' );
		$this->assertSame( array( 'k' => 1, '__runner' => array( 'retries' => 1, 'no_progress' => 0 ) ), $this->repo->find( $job->id )->cursor );
		$this->assertSame( 15, $this->runner()->tick( $job->id )->retry_after, 'an identical checkpoint is not progress: second failure' );
		$this->assertSame( array( 'k' => 1, '__runner' => array( 'retries' => 2, 'no_progress' => 0 ) ), $this->repo->find( $job->id )->cursor );

		$this->register( 'stuck', array( new ClosureStep( 's', static function ( JobContext $ctx ): StepResult {
			$cursor              = $ctx->cursor();
			$cursor['__runner']  = array( 'no_progress' => 0 );
			$cursor['__runner2'] = 'x';
			return StepResult::progress( $cursor, 0 );
		} ) ) );
		$job = $this->repo->create( 'stuck' );
		$this->assertSame( TickResult::MORE, $this->runner()->tick( $job->id )->status );
		$this->assertSame( array( '__runner' => array( 'retries' => 0, 'no_progress' => 1 ) ), $this->repo->find( $job->id )->cursor );
		$this->assertSame( TickResult::MORE, $this->runner()->tick( $job->id )->status );
		$this->assertSame( 2, $this->repo->find( $job->id )->cursor['__runner']['no_progress'] );
		$this->assertSame( TickResult::FAILED, $this->runner()->tick( $job->id )->status );
	}

	public function test_a_runtime_with_no_room_for_a_step_fails_the_job_with_the_real_cause(): void {
		$this->register( 'plain', array( new ClosureStep( 'p', static function (): StepResult {
			return StepResult::done();
		} ) ) );
		$job    = $this->repo->create( 'plain' );
		$runner = $this->runner( 20, 32 * 1048576, array(
			'budget' => static function ( int $usage ): Budget {
				return Budget::compute( null, null, $usage, array( 'memory_bytes' => 64 * 1048576, 'max_execution_time' => 20 ) );
			},
		) );
		$this->memory = 60 * 1048576; // A busy admin request; the fake fallback limit is the old fixed assumption.
		$result       = $runner->tick( $job->id, $this->now );
		$this->assertSame( TickResult::FAILED, $result->status );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::FAILED, $stored->status );
		$this->assertStringContainsString( 'memory limit of this server (64 MB)', $stored->last_error );
		$this->assertStringContainsString( 'raise memory_limit', $stored->last_error );
		$this->assertSame( '', $stored->lock_token );
		$this->assertStringContainsString( 'raise memory_limit', (string) file_get_contents( $this->base . '/' . $stored->log_path ) );

		// Cleanup after a cancel does not need a budget and must not trip over the same limit.
		$job = $this->repo->create( 'plain' );
		$this->repo->transition( $job, Job::CANCELLED );
		$this->assertSame( 1, $runner->cleanup( $this->repo->find( $job->id ) ) );
	}

	public function test_a_wp_cli_run_is_budgeted_from_its_own_process_and_a_web_run_from_the_probe(): void {
		$seen = array();
		$this->register( 'plain', array( new ClosureStep( 'p', static function ( JobContext $ctx ) use ( &$seen ): StepResult {
			$seen[] = $ctx->budget()->memory_bytes;
			return StepResult::done();
		} ) ) );
		$asked   = array();
		$options = array(
			'budget' => null,
			// The web server's limit, as the probe found it: less than this process uses already.
			'probe'  => static function ( int $usage ) use ( &$asked ): Budget {
				$asked[] = 'probe';
				return Budget::from_probe( array( 'memory_bytes' => 64 * 1048576, 'max_execution_time' => 30 ), $usage );
			},
			'own'    => static function ( int $usage ) use ( &$asked ): Budget {
				$asked[] = 'own';
				return Budget::of_process( $usage, array( 'memory_bytes' => 512 * 1048576, 'max_execution_time' => 0 ) );
			},
		);
		$this->memory = 70 * 1048576;

		// The control: a run that is not WP-CLI asks the probe, and its limit has no room.
		$job    = $this->repo->create( 'plain' );
		$result = $this->runner( 20, 32 * 1048576, $options + array( 'cli' => false ) )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::FAILED, $result->status );
		$this->assertSame( array( 'probe' ), $asked );
		$this->assertStringContainsString( 'memory limit of this server (64 MB)', $this->repo->find( $job->id )->last_error );
		$this->assertSame( array(), $seen );

		$asked  = array();
		$job    = $this->repo->create( 'plain' );
		$result = $this->runner( 20, 32 * 1048576, $options + array( 'cli' => true ) )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::COMPLETED, $result->status );
		$this->assertSame( array( 'own' ), $asked );
		$this->assertSame( array( 32 * 1048576 ), $seen );
	}

	public function test_unknown_type_or_step_fails_the_job(): void {
		$job    = $this->repo->create( 'nope' );
		$result = $this->runner()->tick( $job->id );
		$this->assertSame( TickResult::FAILED, $result->status );
		$this->assertStringContainsString( 'Unknown job type "nope"', $this->repo->find( $job->id )->last_error );

		$this->register( 'plain', array( new ClosureStep( 'p', static function (): StepResult {
			return StepResult::done();
		} ) ) );
		$job  = $this->repo->create( 'plain' );
		$held = $this->repo->acquire( $job->id );
		$this->repo->save_progress( $held['job'], $held['token'], 'zzz', array(), 0 );
		$this->repo->release( $held['job'], $held['token'] );
		$this->assertSame( TickResult::FAILED, $this->runner()->tick( $job->id )->status );
		$this->assertStringContainsString( 'Unknown step "zzz"', $this->repo->find( $job->id )->last_error );
	}

	/**
	 * A step that checkpoints two bounded units (a, b) and then dies in a third (c) while $kill says so: the
	 * death is a LockLost thrown from inside the unit, which makes the Runner return at once without a write
	 * or a release, exactly what a request killed by the server leaves behind.
	 */
	private function killable_step( bool &$kill, int &$calls ): ClosureStep {
		return new ClosureStep(
			'work',
			function ( JobContext $ctx ) use ( &$kill, &$calls ): StepResult {
				$cursor = $ctx->cursor();
				foreach ( array( 'a', 'b' ) as $unit ) {
					if ( empty( $cursor[ $unit ] ) ) {
						$cursor[ $unit ] = true;
						$ctx->checkpoint( $cursor, 30 );
					}
				}
				++$calls;
				if ( $kill ) {
					throw new \WPCheckpoint\Jobs\LockLost( 'killed by the server (simulated)' );
				}
				$cursor['c'] = ( $cursor['c'] ?? 0 ) + 1;
				$this->now  += 30; // The unit takes longer than the 20-second budget: the run ends after it.
				return $cursor['c'] >= 5 ? StepResult::done( 'done' ) : StepResult::progress( $cursor, 60, 'c' );
			}
		);
	}

	/**
	 * The next driver after the killed run's lease expired.
	 */
	private function tick_after_expiry( int $id ): TickResult {
		$this->now += JobRepository::LOCK_SECONDS + 1;
		return $this->runner()->tick( $id, $this->now );
	}

	public function test_a_step_knows_whether_the_run_is_cli(): void {
		$seen = array();
		$kill = true;
		$this->register(
			'facts',
			array(
				new ClosureStep(
					'work',
					static function ( JobContext $ctx ) use ( &$seen, &$kill ): StepResult {
						$seen[] = array( 'work', $ctx->is_cli() );
						if ( $kill ) {
							throw new \WPCheckpoint\Jobs\LockLost( 'killed by the server (simulated)' );
						}
						$n = (int) ( $ctx->cursor()['n'] ?? 0 ) + 1;
						return $n >= 2 ? StepResult::done( 'work done' ) : StepResult::progress( array( 'n' => $n ), 50, 'work' );
					}
				),
				new ClosureStep(
					'next',
					static function ( JobContext $ctx ) use ( &$seen ): StepResult {
						$seen[] = array( 'next', $ctx->is_cli() );
						return StepResult::done( 'next done' );
					}
				),
			)
		);
		$job = $this->repo->create( 'facts' );
		$this->assertSame( TickResult::LOST, $this->runner()->tick( $job->id, $this->now )->status, 'the first run dies without releasing the job' );
		$kill = false;
		$this->now += JobRepository::LOCK_SECONDS + 1;
		$this->runner( 20, 32 * 1048576, array( 'cli' => true ) )->tick( $job->id, $this->now );
		$this->assertSame(
			array(
				array( 'work', false ),
				array( 'work', true ),
				array( 'work', true ),
				array( 'next', true ),
			),
			$seen,
			'the cli option reaches every step of a run, and a run without it is not cli'
		);
	}

	public function test_three_takeovers_at_the_same_position_fail_the_job_even_after_bounded_units_made_progress(): void {
		$kill  = true;
		$calls = 0;
		$this->register( 'killed', array( $this->killable_step( $kill, $calls ) ) );
		$job = $this->repo->create( 'killed' );
		$this->assertSame( TickResult::LOST, $this->runner()->tick( $job->id, $this->now )->status, 'the first run checkpoints a and b, then dies in c' );
		$this->assertSame( array( 'a' => true, 'b' => true ), JobContext::strip_reserved( $this->repo->find( $job->id )->cursor ) );
		$this->assertSame( TickResult::LOST, $this->tick_after_expiry( $job->id )->status );
		$this->assertSame( 1, $this->repo->find( $job->id )->takeovers );
		$this->assertSame( TickResult::LOST, $this->tick_after_expiry( $job->id )->status );
		$this->assertSame( 2, $this->repo->find( $job->id )->takeovers, 'the same position: counted, although the first run made progress' );
		$result = $this->tick_after_expiry( $job->id );
		$this->assertSame( TickResult::FAILED, $result->status );
		$failed = $this->repo->find( $job->id );
		$this->assertSame( Job::FAILED, $failed->status );
		$this->assertSame( 3, $calls, 'the third takeover fails before running the unit again' );
		$this->assertStringContainsString( 'Stopped: step "work" (phase -) was interrupted at the same point 3 times in a row without finishing (ended by the server\'s time or memory limit, or a crash)', $failed->last_error );
		$this->assertStringContainsString( 'the PHP error log shows why', $failed->last_error );
		$this->assertStringNotContainsString( 'max_execution_time', $failed->last_error, 'no single setting is blamed' );
		$this->assertStringNotContainsString( $this->base, $failed->last_error );
		$log = (string) file_get_contents( $this->base . '/' . $failed->log_path );
		$this->assertSame( 3, substr_count( $log, 'The previous run ended without finishing; continuing from the last checkpoint' ) );
		// A retry starts the count over.
		$this->repo->transition( $failed, Job::QUEUED );
		$this->assertSame( 0, $this->repo->find( $job->id )->takeovers );
		$this->assertSame( '', $this->repo->find( $job->id )->takeover_mark );
	}

	public function test_a_takeover_at_another_position_starts_the_count_over_and_a_released_run_is_no_takeover(): void {
		$kill  = true;
		$calls = 0;
		$this->register( 'killed', array( $this->killable_step( $kill, $calls ) ) );
		$job = $this->repo->create( 'killed' );
		$this->runner()->tick( $job->id, $this->now );
		$this->tick_after_expiry( $job->id );
		$this->assertSame( 1, $this->repo->find( $job->id )->takeovers );
		// The second takeover finds the unit going through: the position moves (c = 1) and the run releases.
		$kill = false;
		$this->assertSame( TickResult::MORE, $this->tick_after_expiry( $job->id )->status );
		$this->assertSame( 2, $this->repo->find( $job->id )->takeovers, 'taken over twice at the old position' );
		// A released run is no takeover; this one dies at the new position.
		$kill = true;
		$this->assertSame( TickResult::LOST, $this->runner()->tick( $job->id, $this->now )->status );
		$this->assertSame( 2, $this->repo->find( $job->id )->takeovers, 'a normal acquire counts nothing' );
		// Taken over at the new position: the count starts over at 1, the job goes on.
		$this->assertSame( TickResult::LOST, $this->tick_after_expiry( $job->id )->status );
		$this->assertSame( 1, $this->repo->find( $job->id )->takeovers );
		$this->assertSame( Job::RUNNING, $this->repo->find( $job->id )->status );
	}

	public function test_a_run_that_lost_its_lease_stops_before_the_next_unit_and_before_a_transition(): void {
		$units  = array();
		$marker = $this->root . '/renamed';
		$this->register(
			'lease',
			array(
				new ClosureStep(
					'work',
					function ( JobContext $ctx ) use ( &$units, $marker ): StepResult {
						$units[] = 1;
						$ctx->checkpoint( array( 'n' => 1 ), 10 );
						// Another driver takes the lock over while this run is suspended past its lease.
						$this->steal_lock( $ctx->job()->id );
						$this->now += JobRepository::LOCK_SECONDS + 1;
						if ( $ctx->should_stop() ) { // Throws: the lease is gone.
							return StepResult::progress( array( 'n' => 1 ), 10 );
						}
						$units[] = 2;
						return StepResult::done( 'done' );
					}
				),
			)
		);
		$job = $this->repo->create( 'lease' );
		$this->assertSame( TickResult::LOST, $this->runner()->tick( $job->id, $this->now )->status );
		$this->assertSame( array( 1 ), $units, 'no unit after the lease was lost' );

		$this->register(
			'transition',
			array(
				new ClosureStep(
					'work',
					function ( JobContext $ctx ) use ( $marker ): StepResult {
						$this->steal_lock( $ctx->job()->id );
						$ctx->confirm_lease(); // Always asks the database, whatever the local clock says.
						touch( $marker );
						return StepResult::done( 'done' );
					}
				),
			)
		);
		$job = $this->repo->create( 'transition' );
		$this->assertSame( TickResult::LOST, $this->runner()->tick( $job->id, $this->now )->status );
		$this->assertFileDoesNotExist( $marker, 'the transition did not happen' );
	}

	public function test_a_held_lease_is_renewed_between_units_on_the_database_clock(): void {
		$renewed = 0;
		$this->register(
			'renew',
			array(
				new ClosureStep(
					'work',
					function ( JobContext $ctx ) use ( &$renewed ): StepResult {
						$ctx->checkpoint( array( 'n' => 1 ), 10 );
						$this->now += JobRepository::LOCK_SECONDS - 10; // Less than half of the lease left.
						$ctx->should_stop();
						$renewed = $this->repo->find( $ctx->job()->id )->locked_until;
						return StepResult::done( 'done' );
					}
				),
			)
		);
		$renewed = 0;
		$job     = $this->repo->create( 'renew' );
		$before  = (int) $this->now;
		$this->assertSame( TickResult::COMPLETED, $this->runner()->tick( $job->id, $this->now )->status, 'renewed, not lost' );
		$this->assertSame( $before + JobRepository::LOCK_SECONDS - 10 + JobRepository::LOCK_SECONDS, $renewed, 'the lease was renewed between the units, from the repository clock' );

		// Without an injected clock the repository reads the database's clock (one query), not the web server's.
		global $wpdb;
		$repo = new JobRepository( $this->dirs );
		$wpdb->query( 'SET timestamp = 2000000000' );
		try {
			$this->assertEqualsWithDelta( 2000000000, $repo->now(), 2, 'the database clock' );
		} finally {
			$wpdb->query( 'SET timestamp = DEFAULT' );
		}
	}

	public function test_the_database_clock_is_asked_again_after_a_failed_read_and_the_failure_is_logged(): void {
		global $wpdb;
		$repo   = new JobRepository( $this->dirs );
		$failed = 0;
		// The clock query fails, and nothing else: the storage log is written (and masked) on the real connection.
		$filter = static function ( $sql ) use ( &$failed ) {
			if ( 'SELECT UNIX_TIMESTAMP()' === trim( (string) $sql ) ) {
				++$failed;
				return 'SELECT UNIX_TIMESTAMP() FROM a_table_that_is_not_there_for_this_test';
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$quiet = $wpdb->suppress_errors( true );
		try {
			$this->assertEqualsWithDelta( time(), $repo->now(), 2, 'the web server clock stands in for this call' );
		} finally {
			$wpdb->suppress_errors( $quiet );
			remove_filter( 'query', $filter );
		}
		$this->assertSame( 1, $failed, 'the control: the clock query was the one that failed' );
		$log = (string) file_get_contents( $this->base . '/logs/storage.log' );
		$this->assertStringContainsString( 'The database clock could not be read', $log );
		// Not cached: the next call reads the database clock.
		$wpdb->query( 'SET timestamp = 2000000000' );
		try {
			$this->assertEqualsWithDelta( 2000000000, $repo->now(), 2 );
		} finally {
			$wpdb->query( 'SET timestamp = DEFAULT' );
		}
	}

	public function test_another_writer_on_the_work_directory_is_retried_and_logged_not_failed(): void {
		$first = true;
		$this->register(
			'concurrent',
			array(
				new ClosureStep(
					'work',
					function ( JobContext $ctx ) use ( &$first ): StepResult {
						if ( $first ) {
							$first = false;
							throw new \WPCheckpoint\Archive\ConcurrentWriter( 'Another process is writing the same work directory (test).' );
						}
						return StepResult::done( 'done' );
					}
				),
			)
		);
		$job    = $this->repo->create( 'concurrent' );
		$result = $this->runner()->tick( $job->id, $this->now );
		$this->assertSame( TickResult::WAITING, $result->status, 'retried after the back-off, not failed' );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( '', (string) $stored->last_error, 'not in last_error' );
		$log = (string) file_get_contents( $this->base . '/' . $stored->log_path );
		$this->assertStringContainsString( 'Another process wrote the same work directory; the volume is cut back to the last checkpoint and the step retried', $log );
		$this->now += 10;
		$this->assertSame( TickResult::COMPLETED, $this->runner()->tick( $job->id, $this->now )->status );
	}

	/**
	 * Give the job's lock to another (imaginary) driver.
	 */
	private function steal_lock( int $id ): void {
		global $wpdb;
		$wpdb->update( Schema::jobs_table(), array( 'lock_token' => str_repeat( 'f', 32 ) ), array( 'id' => $id ) );
	}
}
