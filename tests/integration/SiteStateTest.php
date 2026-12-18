<?php

namespace WPCheckpoint\Tests\Integration;

use WP_UnitTestCase;
use WPCheckpoint\Admin\Notices;
use WPCheckpoint\Jobs\Budget;
use WPCheckpoint\Jobs\Cancelled;
use WPCheckpoint\Jobs\InvalidTransition;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\JobActions;
use WPCheckpoint\Jobs\JobContext;
use WPCheckpoint\Jobs\JobRepository;
use WPCheckpoint\Jobs\JobTypes;
use WPCheckpoint\Jobs\Loopback;
use WPCheckpoint\Jobs\Residue;
use WPCheckpoint\Jobs\Runner;
use WPCheckpoint\Jobs\StaleJob;
use WPCheckpoint\Jobs\StepResult;
use WPCheckpoint\Jobs\TickResult;
use WPCheckpoint\Support\Directories;
use WPCheckpoint\Support\Logger;
use WPCheckpoint\Support\Options;
use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Support\Schema;
use WPCheckpoint\Support\Uninstaller;
use WPCheckpoint\Support\UninstallSetting;
use WPCheckpoint\Tests\Fixtures\Jobs\ClosureStep;
use WPCheckpoint\Tests\Fixtures\Jobs\CliHoldingStep;
use WPCheckpoint\Tests\Fixtures\Jobs\FixtureJobType;
use WPCheckpoint\Tests\Fixtures\Jobs\HoldingStep;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use WPCheckpoint\Tests\Fixtures\StorageDirs;

/**
 * A job that holds the site changed (site_state), and a step only WP-CLI runs (CliOnly): what the engine does
 * and does not do with them. Every rule has its control: the same with a job that holds nothing.
 */
final class SiteStateTest extends WP_UnitTestCase {

	/** @var string[]|null The storage directories in wp-content when the test started (StorageDirs); null before set_up(). */
	private $storage_before = null;

	/** @var string The test's directory; '' before set_up() made it. */
	private $root = '';

	/** @var Directories */
	private $dirs;

	/** @var float */
	private $now;

	/** @var JobRepository */
	private $repo;

	/** @var JobTypes */
	private $types;

	/** @var mixed The plugin's version option before the test (the DROP TABLE of the jobs table commits what a test wrote). */
	private $version;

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
		$this->root = sys_get_temp_dir() . '/wpcheckpoint-site-state-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->root . '/releases/a/wp-includes', 0755, true );
		mkdir( $this->root . '/releases/b/wp-includes', 0755, true );
		$this->dirs  = $this->site( 'releases/a' );
		$this->now   = 1_800_000_000.0;
		$this->repo  = $this->repo_for( $this->dirs );
		$this->types   = new JobTypes();
		$this->version = get_option( Uninstaller::OPTION_VERSION );
		Schema::ensure();
	}

	public function tear_down(): void {
		\WPCheckpoint\Tests\Fixtures\OpenTransaction::roll_back(); // What the test left uncommitted is not committed by what follows.
		global $wpdb;
		// What the uninstall tests changed and committed is put back; the DROP TABLE below commits that.
		UninstallSetting::save( false );
		false === $this->version ? delete_option( Uninstaller::OPTION_VERSION ) : update_option( Uninstaller::OPTION_VERSION, $this->version );
		// Before the DROP TABLE, which commits them: after it, parent::tear_down()'s rollback would undo the deletes and
		// leave this test's storage state (a clone detected, a removed directory) to the tests after it.
		Options::delete( Schema::OPTION );
		Options::delete( Directories::OPTION );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::jobs_table() );
		\WPCheckpoint\Tests\Fixtures\RunTables::put_back(); // What a test's uninstall dropped, for the tests after it.
		if ( '' !== $this->root ) {
			Sandbox::remove( $this->root );
		}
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

	private function runner( bool $cli, ?JobRepository $repo = null ): Runner {
		return new Runner(
			$repo ?? $this->repo,
			$this->types,
			new Redactor( Redactor::installation_secrets() ),
			array(
				'clock'        => function (): float {
					return $this->now;
				},
				'memory'       => static function (): int {
					return 10 * 1048576;
				},
				'budget'       => new Budget( 20, 32 * 1048576, false ),
				'memory_limit' => -1,
				'cli'          => $cli,
			)
		);
	}

	private function register( string $id, array $steps ): void {
		$this->types->add( new FixtureJobType( $id, $steps ) );
	}

	/**
	 * The job's row as stored.
	 *
	 * @return array<string, mixed>
	 */
	private function row( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::jobs_table() . ' WHERE id = %d', $id ), ARRAY_A );
	}

	/**
	 * A job's log as written, in this test's storage directory (the plugin's presenter reads only its own).
	 *
	 * @param int $id Job id.
	 * @return string
	 */
	private function log_of( int $id ): string {
		$job  = $this->repo->find( $id );
		$path = $job->storage_path . '/' . ( '' !== $job->log_path ? $job->log_path : 'logs/job-' . $id . '.log' );
		clearstatcache( true, $path );
		return is_file( $path ) ? (string) file_get_contents( $path ) : '';
	}

	/**
	 * Set columns of a job's row.
	 *
	 * @param array<string, mixed> $columns Columns.
	 */
	private function set( int $id, array $columns ): void {
		global $wpdb;
		$this->assertSame( 1, (int) $wpdb->update( Schema::jobs_table(), $columns, array( 'id' => $id ) ), 'the control: the row was set' );
	}

	/**
	 * A job of a type with one plain step, with its work directory, stored as $columns say.
	 *
	 * @param array<string, mixed> $columns Columns.
	 */
	private function job( array $columns ): Job {
		if ( ! $this->types->get( 'plain' ) ) {
			$this->register( 'plain', array( new ClosureStep( 'plain', static function (): StepResult {
				return StepResult::done( 'done' );
			} ) ) );
		}
		$job = $this->repo->create( 'plain' );
		$this->set( $job->id, $columns );
		mkdir( Residue::work_dir( $job->storage_path, $job->id ), 0755, true );
		return $this->repo->find( $job->id );
	}

	private function work_left( Job $job ): bool {
		clearstatcache();
		return is_dir( Residue::work_dir( $job->storage_path, $job->id ) );
	}

	public function test_a_tick_from_another_driver_leaves_a_job_at_a_cli_only_step_alone_and_wp_cli_runs_it(): void {
		$ran = 0;
		$this->register(
			'cli',
			array(
				new CliHoldingStep(
					'swap',
					static function () use ( &$ran ): StepResult {
						++$ran;
						return StepResult::done( 'swapped' );
					}
				),
			)
		);
		$job = $this->repo->create( 'cli' );
		$this->set( $job->id, array( 'cron_deferrals' => 3 ) ); // Written back to 0 by any tick that reaches the Runner's gate.
		$before = $this->row( $job->id );
		$this->now += 5;
		$result = $this->runner( false )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::CLI, $result->status );
		$this->assertSame( -1, $result->retry_after );
		$this->assertStringContainsString( 'wp wpcheckpoint job run ' . $job->id, $result->message );
		$this->assertSame( 0, $ran );
		$this->assertSame( $before, $this->row( $job->id ), 'the row is not written: no lock, no count, no time' );

		Loopback::schedule( $job->id, 60 );
		$this->assertNotFalse( wp_next_scheduled( Loopback::HOOK, array( $job->id ) ), 'the control: an event was there' );
		( new Loopback( false ) )->after_tick( $result );
		$this->assertFalse( wp_next_scheduled( Loopback::HOOK, array( $job->id ) ), 'no driver is scheduled' );

		// A question the step asked is answered anywhere: a tick from another driver says the job waits for it.
		$this->set( $job->id, array( 'status' => Job::PAUSED, 'questions_json' => wp_json_encode( array( array( 'id' => 'keep', 'kind' => 'choice', 'choices' => array( 'keep', 'undo' ) ) ) ) ) );
		$this->assertSame( TickResult::PAUSED, $this->runner( false )->tick( $job->id, $this->now )->status );
		$this->set( $job->id, array( 'status' => Job::RUNNING, 'questions_json' => null ) );

		$done = $this->runner( true )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::COMPLETED, $done->status, 'WP-CLI runs it' );
		$this->assertSame( 1, $ran );
		$this->assertSame( 0, $this->repo->find( $job->id )->cron_deferrals, 'the control: a tick that reaches the gate writes the count back' );
	}

	public function test_a_tick_from_another_driver_stops_where_the_next_step_runs_in_wp_cli_only(): void {
		$ran = 0;
		$this->register(
			'two',
			array(
				new ClosureStep( 'check', static function (): StepResult {
					return StepResult::done( 'checked' );
				} ),
				new CliHoldingStep(
					'swap',
					static function () use ( &$ran ): StepResult {
						++$ran;
						return StepResult::done( 'swapped' );
					}
				),
			)
		);
		$job    = $this->repo->create( 'two' );
		$result = $this->runner( false )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::CLI, $result->status );
		$this->assertSame( 0, $ran );
		$row = $this->repo->find( $job->id );
		$this->assertSame( 'swap', $row->step, 'the step before it is done' );
		$this->assertSame( Job::RUNNING, $row->status );
		$this->assertSame( '', $row->lock_token, 'the lock is given back' );
		$this->assertSame( TickResult::COMPLETED, $this->runner( true )->tick( $job->id, $this->now )->status );
		$this->assertSame( 1, $ran );
	}

	public function test_the_site_state_is_written_in_the_statement_that_writes_the_cursor(): void {
		global $wpdb;
		$seen = array();
		$this->register(
			'hold',
			array(
				new HoldingStep(
					'swap',
					function ( JobContext $ctx ) use ( &$seen ): StepResult {
						$n = (int) ( $ctx->cursor()['n'] ?? 0 );
						if ( 0 === $n ) {
							$ctx->checkpoint(
								array(
									'n'    => 1,
									'site' => Job::SITE_CHANGING,
								),
								10
							);
							$seen[] = (int) $this->row( $ctx->job()->id )['site_state'];
							return StepResult::progress(
								array(
									'n'    => 2,
									'site' => Job::SITE_SWAPPED,
								),
								50
							);
						}
						return StepResult::done( 'swapped' );
					}
				),
			)
		);
		$this->register( 'plain2', array( new ClosureStep( 'plain', static function ( JobContext $ctx ): StepResult {
			$ctx->checkpoint( array( 'n' => 1 ), 10 );
			return StepResult::done( 'done' );
		} ) ) );
		$updates = array();
		$filter  = static function ( string $sql ) use ( &$updates ): string {
			if ( 0 === strpos( $sql, 'UPDATE' ) && false !== strpos( $sql, '`cursor_json` =' ) ) {
				$updates[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		try {
			$job = $this->repo->create( 'hold' );
			$this->runner( true )->tick( $job->id, $this->now );
			$held    = $updates;
			$updates = array();
			$plain   = $this->repo->create( 'plain2' );
			$this->runner( true )->tick( $plain->id, $this->now );
		} finally {
			remove_filter( 'query', $filter );
		}
		$this->assertSame( array( Job::SITE_CHANGING ), $seen, 'the checkpoint wrote it' );
		$after = $this->repo->find( $job->id );
		$this->assertSame( Job::COMPLETED, $after->status );
		$this->assertSame( Job::SITE_SWAPPED, $after->site_state, 'the step\'s last state stays when it is done (its empty cursor says nothing)' );
		$this->assertNotEmpty( $held, 'the control: the cursor writes were seen' );
		$with = array_filter(
			$held,
			static function ( string $sql ): bool {
				return false !== strpos( $sql, '`site_state`' );
			}
		);
		$this->assertCount( 2, $with, 'the checkpoint and the progress each wrote it with their cursor, in one statement' );
		$this->assertNotEmpty( $updates, 'the control: the plain job\'s cursor writes were seen' );
		foreach ( $updates as $sql ) {
			$this->assertStringNotContainsString( 'site_state', $sql, 'a step that does not hold the site leaves the column alone' );
		}
		$this->assertSame( Job::SITE_UNTOUCHED, $this->repo->find( $plain->id )->site_state );
	}

	public function test_the_commit_time_is_written_when_a_swap_is_committed_and_cleared_when_the_site_is_untouched(): void {
		$seen  = array();
		$start = (int) floor( $this->now );
		$this->register(
			'commit',
			array(
				new HoldingStep(
					'swap',
					function ( JobContext $ctx ) use ( &$seen ): StepResult {
						$states = array( Job::SITE_CHANGING, Job::SITE_SWAPPED, Job::SITE_SWAPPED, Job::SITE_CHANGING, Job::SITE_SWAPPED, Job::SITE_CHANGING, Job::SITE_UNTOUCHED, Job::SITE_CHANGING, Job::SITE_SWAPPED );
						foreach ( $states as $n => $state ) {
							$this->now += 10;
							$ctx->checkpoint(
								array(
									'n'    => $n,
									'site' => $state,
								),
								10 + $n
							);
							$seen[] = (int) $this->row( $ctx->job()->id )['committed_at'];
						}
						return StepResult::done( 'swapped' );
					}
				),
			)
		);
		$job = $this->repo->create( 'commit' );
		$this->runner( true )->tick( $job->id, $this->now );
		$first  = $start + 20;
		$second = $start + 90;
		$this->assertSame( array( 0, $first, $first, $first, $first, $first, 0, 0, $second ), $seen, 'written with the swapped state; kept while it stays, or is changed and swapped again without being put back; cleared once the site is untouched; written anew by the next commit' );
		$this->assertSame( $second, $this->repo->find( $job->id )->committed_at, 'read back' );
	}

	/**
	 * This installation's storage in a custom directory (WPCHECKPOINT_STORAGE_DIR) of the stand-in site.
	 */
	private function custom( string $name ): Directories {
		return new Directories( array( 'is_web_request' => false, 'document_root' => '', 'abspath' => $this->root . '/releases/a/', 'custom_dir' => $this->root . '/' . $name ) );
	}

	public function test_a_job_that_holds_the_site_goes_on_after_the_storage_directory_moved_and_one_that_does_not_is_refused(): void {
		$ran = 0;
		$this->register(
			'hold2',
			array(
				new CliHoldingStep(
					'swap',
					static function () use ( &$ran ): StepResult {
						++$ran;
						return StepResult::progress( array( 'site' => Job::SITE_UNTOUCHED ), 50 );
					}
				),
			)
		);
		mkdir( $this->root . '/store-a' );
		mkdir( $this->root . '/store-b' );
		$first = $this->repo_for( $this->custom( 'store-a' ) );
		$held  = $first->create( 'hold2' );
		$plain = $first->create( 'hold2' );
		$this->set( $held->id, array( 'site_state' => Job::SITE_CHANGING, 'status' => Job::RUNNING ) );
		$this->set( $plain->id, array( 'status' => Job::RUNNING ) );
		// The directory is moved (the constant set to another place): a new token, the old one kept as this installation's.
		$moved = $this->custom( 'store-b' );
		$this->assertNotSame( $held->storage_token, (string) $moved->state()['token'], 'the control: another token' );
		$this->assertContains( $held->storage_token, Directories::own_tokens( $moved->state() ), 'the control: the old token is still this installation\'s' );
		$other = $this->repo_for( $moved );

		$this->assertSame( TickResult::BLOCKED, $this->runner( true, $other )->tick( $plain->id, $this->now )->status, 'the control: a job that holds nothing is refused' );
		$this->assertSame( 0, $ran );
		$result = $this->runner( true, $other )->tick( $held->id, $this->now );
		$this->assertSame( TickResult::MORE, $result->status, (string) $result->message );
		$this->assertGreaterThan( 0, $ran, 'the job that holds the site ran' );
	}

	public function test_a_copied_database_s_job_that_holds_the_site_is_not_run_by_the_copy(): void {
		$ran = 0;
		$this->register(
			'hold3',
			array(
				new CliHoldingStep(
					'swap',
					static function () use ( &$ran ): StepResult {
						++$ran;
						return StepResult::progress( array( 'site' => Job::SITE_CHANGING ), 50 );
					}
				),
			)
		);
		$held = $this->repo->create( 'hold3' );
		$this->set( $held->id, array( 'site_state' => Job::SITE_CHANGING, 'status' => Job::RUNNING ) );
		$held = $this->repo->find( $held->id ); // As stored: the gate judges the job that holds the site.
		$this->assertSame( Job::SITE_CHANGING, $held->site_state, 'the control' );
		// Another ABSPATH with the same stored state: a copy of the site (the clone notice is pending).
		$copy = $this->site( 'releases/b' );
		$copy->base();
		$this->assertTrue( $copy->state()['clone_detected'], 'the control: the copy is detected' );
		$repo = $this->repo_for( $copy );
		$gate = $repo->gate( $held );
		$this->assertFalse( $gate['allowed'] );
		$this->assertStringContainsString( 'Resolve the clone notice', $gate['message'], 'the way on is named' );
		$this->assertNull( $repo->acquire( $held->id ), 'the storage token is part of the compare-and-set' );
		$this->assertSame( TickResult::BLOCKED, $this->runner( true, $repo )->tick( $held->id, $this->now )->status );
		$this->assertSame( 0, $ran );
		$this->assertSame( TickResult::MORE, $this->runner( true )->tick( $held->id, $this->now )->status, 'the control: the original runs it' );
		$this->assertGreaterThan( 0, $ran );
	}

	public function test_a_job_that_holds_the_site_started_on_a_copy_after_it_was_detected_runs_there(): void {
		$ran = 0;
		$this->register(
			'hold5',
			array(
				new CliHoldingStep(
					'swap',
					static function () use ( &$ran ): StepResult {
						++$ran;
						return StepResult::progress( array( 'site' => Job::SITE_CHANGING ), 50 );
					}
				),
			)
		);
		$this->repo->create( 'hold5' ); // The original's directory and token.
		$copy = $this->site( 'releases/b' );
		$this->assertNotSame( '', $copy->base(), $copy->last_error() );
		$state = $copy->state();
		$this->assertTrue( $state['clone_detected'], 'the control: the copy is detected, the notice unresolved' );
		$this->assertSame( array(), Directories::own_tokens( $state ), 'the control: no token is this installation\'s yet' );
		$repo = $this->repo_for( $copy );
		$held = $repo->create( 'hold5' ); // A restore started on the copy, with the copy's new token.
		$this->assertSame( (string) $state['token'], $held->storage_token );
		$this->set( $held->id, array( 'site_state' => Job::SITE_CHANGING, 'status' => Job::RUNNING ) );
		$held = $repo->find( $held->id );
		$this->assertTrue( $repo->gate( $held )['allowed'], 'its own job, holding its site changed, goes on' );
		$result = $this->runner( true, $repo )->tick( $held->id, $this->now );
		$this->assertSame( TickResult::MORE, $result->status, (string) $result->message );
		$this->assertGreaterThan( 0, $ran );
	}

	public function test_a_job_another_installation_took_over_is_managed_by_that_installation_alone(): void {
		global $wpdb;
		$ran = 0;
		$this->register(
			'hold6',
			array(
				new CliHoldingStep(
					'swap',
					static function () use ( &$ran ): StepResult {
						++$ran;
						return StepResult::progress( array( 'site' => Job::SITE_CHANGING ), 50 );
					}
				),
			)
		);
		$held = $this->repo->create( 'hold6' ); // Started by the original, with its token.
		$this->set( $held->id, array( 'site_state' => Job::SITE_CHANGING, 'status' => Job::RUNNING ) );
		$copy = $this->site( 'releases/b' );
		$this->assertNotSame( '', $copy->base(), $copy->last_error() );
		$theirs = (string) $copy->state()['token'];
		$this->assertNotSame( $held->storage_token, $theirs, 'the control: the copy holds a token of its own' );
		$repo    = $this->repo_for( $copy );
		$actions = new JobActions( $repo, $this->runner( true, $repo ), new Loopback( false ) );
		$job     = $repo->find( $held->id );
		$this->assertFalse( $repo->manages( $job ), 'the control: not taken over, the copy does not manage it' );
		$this->assertFalse( $repo->gate( $job )['allowed'] );
		$this->assertNull( $repo->acquire( $held->id ) );
		$this->assertSame( 'elsewhere', $actions->cancel( $held->id )['reason'], 'a cancel is refused, not requested' );
		$this->assertSame( 0, (int) $this->row( $held->id )['cancel_requested'] );
		$this->assertSame( (string) $held->storage_token, (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ' . Job::MANAGING_SQL . ' FROM ' . Schema::jobs_table() . ' WHERE id = %d', $held->id ) ), 'the SQL form agrees: no held_by, the token it started with' );
		// Taken over by the copy: the copy manages it, by held_by; its storage token (its names) stays.
		$this->set( $held->id, array( 'held_by' => $theirs ) );
		$job = $repo->find( $held->id );
		$this->assertSame( $held->storage_token, $job->storage_token, 'the names stay with the token it started with' );
		$this->assertSame( $theirs, $job->managing_token() );
		$this->assertSame( $theirs, (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ' . Job::MANAGING_SQL . ' FROM ' . Schema::jobs_table() . ' WHERE id = %d', $held->id ) ), 'the SQL form agrees: held_by' );
		$this->assertTrue( $repo->manages( $job ) );
		$this->assertTrue( $repo->gate( $job )['allowed'] );
		$result = $this->runner( true, $repo )->tick( $held->id, $this->now );
		$this->assertSame( TickResult::MORE, $result->status, (string) $result->message );
		$this->assertGreaterThan( 0, $ran );
		// The original no longer manages it: it does not run it, nor cancel it.
		$job = $this->repo->find( $held->id );
		$this->assertFalse( $this->repo->manages( $job ) );
		$this->assertFalse( $this->repo->gate( $job )['allowed'] );
		$this->now += JobRepository::LOCK_SECONDS + 1;
		$this->assertNull( $this->repo->acquire( $held->id ), 'the compare-and-set goes by the managing token too' );
		$mine = new JobActions( $this->repo, $this->runner( true ), new Loopback( false ) );
		$this->assertSame( 'elsewhere', $mine->cancel( $held->id )['reason'] );
		try {
			$this->repo->request_cancel( $this->repo->find( $held->id ) ); // Past the check in JobActions: the statement itself.
			$this->fail( 'a cancel request of a job another installation manages is refused' );
		} catch ( StaleJob $e ) {
			$this->assertSame( 0, (int) $this->row( $held->id )['cancel_requested'], 'and nothing was written' );
		}
		$this->assertSame( 'requested', $actions->cancel( $held->id )['reason'], 'the control: the copy that took it over may' );
	}

	public function test_the_lost_token_rule_goes_by_the_managing_token(): void {
		$lost    = str_repeat( 'a', 12 );
		$current = (string) $this->dirs->state()['token'];
		$taken   = $this->job( array( 'status' => Job::QUEUED, 'storage_token' => $lost, 'held_by' => $current ) );
		$left    = $this->job( array( 'status' => Job::QUEUED, 'storage_token' => $lost ) );
		$state   = Options::get( Directories::OPTION, array() );
		$state['lost_tokens'][ $lost ] = (int) $this->now;
		Options::set( Directories::OPTION, $state );
		$dirs = $this->site( 'releases/a' );
		$this->assertNotSame( '', $dirs->base(), $dirs->last_error() );
		$this->assertArrayHasKey( $lost, (array) $dirs->state()['lost_tokens'], 'the control: the token is recorded as lost' );
		$repo = $this->repo_for( $dirs );
		$this->assertSame( 1, $repo->settle_storage() );
		$this->assertSame( Job::FAILED, $repo->find( $left->id )->status, 'the control: a job the lost token manages is failed' );
		$this->assertSame( Job::FAILURE_FINAL, $repo->find( $left->id )->failure_kind );
		$this->assertSame( Job::QUEUED, $repo->find( $taken->id )->status, 'a job taken over is managed by the token that took it over' );
		$this->assertTrue( $repo->gate( $repo->find( $taken->id ) )['allowed'] );
		// Taken over by yet another token: not the lost one's, so not failed as lost (the storage changed, retryable).
		$state                         = Options::get( Directories::OPTION, array() );
		$state['lost_tokens'][ $lost ] = (int) $this->now;
		Options::set( Directories::OPTION, $state );
		$elsewhere = $this->job( array( 'status' => Job::QUEUED, 'storage_token' => $lost, 'held_by' => str_repeat( 'b', 12 ) ) );
		$repo      = $this->repo_for( $this->site( 'releases/a' ) );
		$repo->settle_storage();
		$this->assertSame( Job::FAILED, $repo->find( $elsewhere->id )->status );
		$this->assertNotSame( Job::FAILURE_FINAL, $repo->find( $elsewhere->id )->failure_kind, 'not the lost token\'s rule' );
	}

	public function test_the_work_of_a_job_taken_over_is_not_an_orphan_of_another_token(): void {
		$current = (string) $this->dirs->state()['token'];
		$taken   = $this->job( array( 'status' => Job::QUEUED, 'storage_token' => 'ffffffffffff', 'held_by' => $current ) );
		$theirs  = $this->job( array( 'status' => Job::QUEUED, 'storage_token' => 'ffffffffffff' ) );
		$this->repo->reap_residue();
		$this->assertFalse( $this->work_left( $theirs ), 'the control: another token\'s job here is an orphan' );
		$this->assertTrue( $this->work_left( $taken ), 'a job this installation took over is not' );
		// A cancel takes the lock by the managing token too, and cleans up here.
		$actions = new JobActions( $this->repo, $this->runner( true ), new Loopback( false ) );
		$this->assertSame( 'cleaned', $actions->cancel( $taken->id )['reason'] );
		$other = $this->job( array( 'status' => Job::QUEUED, 'storage_token' => 'ffffffffffff' ) );
		$this->assertNotSame( 'cleaned', $actions->cancel( $other->id )['reason'], 'the control: another token\'s job is not taken in hand here' );
	}

	public function test_a_copy_with_a_custom_directory_runs_none_of_the_originals_jobs_that_hold_the_site(): void {
		$ran = 0;
		$this->register(
			'hold6',
			array(
				new CliHoldingStep(
					'swap',
					static function () use ( &$ran ): StepResult {
						++$ran;
						return StepResult::progress( array( 'site' => Job::SITE_CHANGING ), 50 );
					}
				),
			)
		);
		mkdir( $this->root . '/store-a' );
		$original = $this->repo_for( $this->custom( 'store-a' ) );
		$held     = $original->create( 'hold6' );
		$this->set( $held->id, array( 'site_state' => Job::SITE_CHANGING, 'status' => Job::RUNNING ) );
		$held = $original->find( $held->id );
		// The same stored state and custom directory, another ABSPATH: the directory is the original's.
		$copy = new Directories( array( 'is_web_request' => false, 'document_root' => '', 'abspath' => $this->root . '/releases/b/', 'custom_dir' => $this->root . '/store-a' ) );
		$this->assertSame( '', $copy->base(), 'the control: the copy gets no directory' );
		$this->assertTrue( $copy->state()['clone_detected'] );
		$this->assertSame( $held->storage_token, (string) $copy->state()['token'], 'the control: the copied token is the one the job carries' );
		$repo = $this->repo_for( $copy );
		$this->assertFalse( $repo->gate( $held )['allowed'] );
		$this->assertNull( $repo->acquire( $held->id ), 'acquire refuses it too, not only the gate' );
		$this->assertSame( 0, $ran );

		// The copy's operator empties the copied directory (it said "another installation's"): the copy now resolves
		// a usable directory, with the copied token still. The original's job is still not the copy's to run.
		Sandbox::remove( $this->root . '/store-a' );
		mkdir( $this->root . '/store-a' );
		$again = new Directories( array( 'is_web_request' => false, 'document_root' => '', 'abspath' => $this->root . '/releases/b/', 'custom_dir' => $this->root . '/store-a' ) );
		$this->assertNotSame( '', $again->base(), 'the control: the copy has a directory now: ' . $again->last_error() );
		$this->assertTrue( $again->state()['clone_detected'] );
		$this->assertNotSame( $held->storage_token, (string) $again->state()['token'], 'the copy took a token of its own before using the directory' );
		$repo = $this->repo_for( $again );
		$this->assertFalse( $repo->gate( $held )['allowed'] );
		$this->assertNull( $repo->acquire( $held->id ) );
		$this->assertSame( 0, $ran );
	}

	public function test_a_job_that_holds_the_site_is_not_run_by_code_older_than_the_table(): void {
		$ran = 0;
		$this->register(
			'hold4',
			array(
				new CliHoldingStep(
					'swap',
					static function () use ( &$ran ): StepResult {
						++$ran;
						return StepResult::progress( array( 'site' => Job::SITE_CHANGING ), 50 );
					}
				),
			)
		);
		$held   = $this->repo->create( 'hold4' );
		$stored = Options::get( Schema::OPTION );
		$this->set( $held->id, array( 'site_state' => Job::SITE_CHANGING, 'status' => Job::RUNNING ) );
		Options::set( Schema::OPTION, array_merge( (array) $stored, array( 'min_compatible' => Schema::CURRENT + 1 ) ) );
		try {
			$result = $this->runner( true )->tick( $held->id, $this->now );
		} finally {
			Options::set( Schema::OPTION, $stored );
		}
		$this->assertSame( TickResult::BLOCKED, $result->status );
		$this->assertStringContainsString( 'newer version', (string) $result->message );
		$this->assertSame( 0, $ran );
		$this->assertSame( TickResult::MORE, $this->runner( true )->tick( $held->id, $this->now )->status, 'the control: runs with the schema compatible' );
	}

	public function test_a_checkpoint_the_database_refuses_stops_the_run_before_it_goes_on(): void {
		global $wpdb;
		$after = 0;
		$this->register(
			'hold5',
			array(
				new CliHoldingStep(
					'swap',
					static function ( JobContext $ctx ) use ( &$after ): StepResult {
						$ctx->checkpoint( array( 'site' => Job::SITE_CHANGING ), 10 );
						++$after; // What the step would change once the row says so.
						return StepResult::progress( array( 'site' => Job::SITE_SWAPPED ), 50 );
					}
				),
			)
		);
		$refuse = true;
		$filter = static function ( string $sql ) use ( &$refuse ): string {
			if ( $refuse && 0 === strpos( $sql, 'UPDATE' ) && false !== strpos( $sql, '`site_state` =' ) ) {
				return 'SELECT * FROM a_table_that_is_not_there_' . bin2hex( random_bytes( 3 ) );
			}
			return $sql;
		};
		$job = $this->repo->create( 'hold5' );
		add_filter( 'query', $filter );
		$quiet = $wpdb->suppress_errors( true );
		try {
			$result = $this->runner( true )->tick( $job->id, $this->now );
		} finally {
			$wpdb->suppress_errors( $quiet );
			remove_filter( 'query', $filter );
		}
		$this->assertSame( TickResult::LOST, $result->status );
		$this->assertStringContainsString( 'The database refused to save the job\'s progress', (string) $result->message, 'said as what it is, not as a cancel or a takeover' );
		$this->assertSame( 0, $after, 'the step did not go on' );
		$this->assertSame( Job::SITE_UNTOUCHED, $this->repo->find( $job->id )->site_state );

		$this->set( $job->id, array( 'locked_until' => 1 ) );
		$refuse = false;
		$this->runner( true )->tick( $job->id, $this->now );
		$this->assertGreaterThan( 0, $after, 'the control: with the write stored it goes on' );
		$this->assertSame( Job::SITE_SWAPPED, $this->repo->find( $job->id )->site_state );
	}

	public function test_a_progress_message_the_column_cannot_hold_whole_is_stored_cut_not_refused(): void {
		// 300 characters, the 191st inside a word, multi-byte ones around the cut.
		$long = str_repeat( 'é', 150 ) . ' /srv/account/' . str_repeat( 'x', 135 );
		$this->register(
			'long',
			array(
				new CliHoldingStep(
					'swap',
					static function () use ( $long ): StepResult {
						return StepResult::progress( array( 'site' => Job::SITE_CHANGING ), 50, $long );
					}
				),
			)
		);
		$job    = $this->repo->create( 'long' );
		$result = $this->runner( true )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::MORE, $result->status, (string) $result->message );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::SITE_CHANGING, $stored->site_state, 'the cursor was stored' );
		$this->assertSame( str_repeat( 'é', 150 ) . \WPCheckpoint\Jobs\JobStore::CUT_MARKER, $stored->progress_message, 'cut at the end of the last whole word, no part of the path, and the marker that says the log has the rest' );
		$this->assertStringContainsString( 'The job\'s message in full (its column holds it cut)', $this->log_of( $job->id ), 'which it has' );
		$this->assertStringContainsString( str_repeat( 'x', 135 ), $this->log_of( $job->id ) );
	}

	public function test_the_engine_refuses_what_would_leave_the_site_changed_behind(): void {
		$cases = array(
			'retry from an earlier step'   => static function (): StepResult {
				throw new \WPCheckpoint\Jobs\RetryFrom( 'from the start', 'first' );
			},
			'cancelled while changing'     => static function (): StepResult {
				throw new Cancelled( 'cancelled' );
			},
			'done while changing'          => static function (): StepResult {
				return StepResult::done( 'done' );
			},
			'a site state out of range'    => static function (): StepResult {
				return StepResult::progress( array( 'site' => 7 ), 50 );
			},
		);
		foreach ( $cases as $label => $end ) {
			$type = 'refuse_' . md5( $label );
			$this->register(
				$type,
				array(
					new ClosureStep( 'first', static function (): StepResult {
						return StepResult::done( 'first' );
					} ),
					new CliHoldingStep( 'swap', $end ),
				)
			);
			$job = $this->repo->create( $type );
			$this->set( $job->id, array( 'step' => 'swap', 'status' => Job::RUNNING, 'site_state' => Job::SITE_CHANGING ) );
			$this->runner( true )->tick( $job->id, $this->now );
			$after = $this->repo->find( $job->id );
			$this->assertSame( Job::FAILED, $after->status, $label );
			$this->assertSame( Job::SITE_CHANGING, $after->site_state, $label );
			$this->assertSame( '', $after->lock_token, $label . ': the lock is given back' );
			$this->assertArrayNotHasKey( JobRepository::RETRY_FROM_KEY, $after->cursor, $label . ': a retry continues this step' );
		}
		// Not past any step while the site is half changed, the last or another.
		$this->register(
			'refuse_middle',
			array(
				new CliHoldingStep( 'swap', $cases['done while changing'] ),
				new ClosureStep( 'after', static function (): StepResult {
					return StepResult::done( 'after' );
				} ),
			)
		);
		$job = $this->repo->create( 'refuse_middle' );
		$this->set( $job->id, array( 'step' => 'swap', 'status' => Job::RUNNING, 'site_state' => Job::SITE_CHANGING ) );
		$this->runner( true )->tick( $job->id, $this->now );
		$after = $this->repo->find( $job->id );
		$this->assertSame( Job::FAILED, $after->status, 'a step that is not the last' );
		$this->assertSame( 'swap', $after->step, 'the next step never ran' );
		// A step's cancel is taken only with a request and the site as it was: each half of that alone fails the job.
		foreach ( array(
			'a request, the site still changing' => array( Job::SITE_CHANGING, 5, 'while it still holds the site changed' ),
			'the site as it was, no request'     => array( Job::SITE_UNTOUCHED, 0, 'while no cancel was requested' ),
		) as $label => $case ) {
			$type = 'cancel_' . md5( $label );
			$this->register( $type, array( new CliHoldingStep( 'swap', $cases['cancelled while changing'] ) ) );
			$job = $this->repo->create( $type );
			$this->set( $job->id, array( 'step' => 'swap', 'status' => Job::RUNNING, 'site_state' => $case[0], 'cancel_requested' => $case[1] ) );
			$this->runner( true )->tick( $job->id, $this->now );
			$after = $this->repo->find( $job->id );
			$this->assertSame( Job::FAILED, $after->status, $label );
			$this->assertStringContainsString( $case[2], (string) $after->last_error, $label );
		}
		// The control: with the site as it was, a retry from an earlier step is recorded.
		$this->register( 'refuse_control', array( new ClosureStep( 'first', static function (): StepResult {
			return StepResult::done( 'first' );
		} ), new CliHoldingStep( 'swap', $cases['retry from an earlier step'] ) ) );
		$job = $this->repo->create( 'refuse_control' );
		$this->set( $job->id, array( 'step' => 'swap', 'status' => Job::RUNNING ) );
		$this->runner( true )->tick( $job->id, $this->now );
		$this->assertSame( 'first', $this->repo->find( $job->id )->cursor[ JobRepository::RETRY_FROM_KEY ] ?? null );
	}

	public function test_time_and_storage_rules_leave_a_job_that_holds_the_site_alone(): void {
		$old   = (int) $this->now - JobRepository::STALL_SECONDS - 3600;
		$held  = $this->job( array( 'status' => Job::RUNNING, 'site_state' => Job::SITE_CHANGING, 'progress_at' => $old, 'created_at' => $old, 'started_at' => $old ) );
		$plain = $this->job( array( 'status' => Job::RUNNING, 'progress_at' => $old, 'created_at' => $old, 'started_at' => $old ) );
		$this->repo->reap();
		$this->assertSame( Job::FAILED, $this->repo->find( $plain->id )->status, 'the control: 24 hours without progress fail a job' );
		$this->assertSame( Job::RUNNING, $this->repo->find( $held->id )->status );

		$held2  = $this->job( array( 'status' => Job::RUNNING, 'site_state' => Job::SITE_SWAPPED ) );
		$plain2 = $this->job( array( 'status' => Job::RUNNING ) );
		$next   = $this->site( 'releases/b' );
		$next->base();
		( new Notices( $next ) )->record_dismissal( 'clone_detected' ); // Keeps the new directory: settles the jobs.
		$this->assertSame( Job::FAILED, $this->repo->find( $plain2->id )->status, 'the control: another storage directory fails a job' );
		$this->assertSame( Job::RUNNING, $this->repo->find( $held2->id )->status );
	}

	public function test_expiry_purge_and_the_residue_rules_leave_a_job_that_holds_the_site_alone(): void {
		$long   = (int) $this->now - 400 * 86400;
		$failed = $this->job( array( 'status' => Job::FAILED, 'site_state' => Job::SITE_CHANGING, 'finished_at' => $long ) );
		$done   = $this->job( array( 'status' => Job::COMPLETED, 'site_state' => Job::SITE_SWAPPED, 'finished_at' => $long ) );
		$plain1 = $this->job( array( 'status' => Job::FAILED, 'finished_at' => $long ) );
		$plain2 = $this->job( array( 'status' => Job::COMPLETED, 'finished_at' => $long ) );
		$this->repo->purge();
		$this->assertNull( $this->repo->find( $plain1->id ), 'the control: an old failed job goes' );
		$this->assertNull( $this->repo->find( $plain2->id ), 'the control: an old completed job goes' );
		$this->assertFalse( $this->work_left( $plain1 ) );
		foreach ( array( $failed, $done ) as $job ) {
			$now = $this->repo->find( $job->id );
			$this->assertNotNull( $now );
			$this->assertSame( 0, $now->work_expired_at );
			$this->assertTrue( $this->work_left( $job ) );
		}

		$recent = (int) $this->now - 60;
		$swapped = $this->job( array( 'status' => Job::COMPLETED, 'site_state' => Job::SITE_SWAPPED, 'finished_at' => $recent ) );
		$ended   = $this->job( array( 'status' => Job::COMPLETED, 'finished_at' => $recent ) );
		$this->repo->reap_residue();
		$this->assertFalse( $this->work_left( $ended ), 'the control: a completed job\'s work is an orphan' );
		$this->assertTrue( $this->work_left( $swapped ) );
		$this->assertFalse( $this->repo->reclaim_work( $this->repo->find( $swapped->id ) ) );
		$this->assertTrue( $this->work_left( $swapped ) );
	}

	public function test_a_cancel_is_only_requested_while_the_site_is_changing_and_refused_once_it_is_swapped(): void {
		$this->register( 'plain', array( new ClosureStep( 'plain', static function (): StepResult {
			return StepResult::done( 'done' );
		} ) ) );
		$actions  = new JobActions( $this->repo, $this->runner( false ), new Loopback( false ) );
		$changing = $this->job( array( 'status' => Job::RUNNING, 'site_state' => Job::SITE_CHANGING ) );
		$outcome  = $actions->cancel( $changing->id );
		$this->assertSame( 'requested', $outcome['reason'] );
		$now = $this->repo->find( $changing->id );
		$this->assertSame( Job::RUNNING, $now->status );
		$this->assertSame( (int) $this->now, $now->cancel_requested );
		$this->assertTrue( $this->work_left( $changing ) );

		$swapped = $this->job( array( 'status' => Job::RUNNING, 'site_state' => Job::SITE_SWAPPED ) );
		$this->assertSame( 'swapped', $actions->cancel( $swapped->id )['reason'] );
		$this->assertStringContainsString( 'cannot change it back', \WPCheckpoint\Rest\JobsController::cancel_message( 'swapped' ) );
		$this->assertSame( Job::RUNNING, $this->repo->find( $swapped->id )->status );

		$plain = $this->job( array( 'status' => Job::RUNNING ) );
		$this->assertSame( 'cleaned', $actions->cancel( $plain->id )['reason'], 'the control: a job that holds nothing is cancelled' );
		$this->assertSame( Job::CANCELLED, $this->repo->find( $plain->id )->status );
	}

	public function test_no_transition_from_outside_cancels_or_fails_a_job_that_holds_the_site(): void {
		$lapsed   = (int) $this->now - 10;
		$changing = $this->job( array( 'status' => Job::RUNNING, 'site_state' => Job::SITE_CHANGING, 'lock_token' => 'a-dead-run', 'locked_until' => $lapsed ) );
		$this->assertNull( $this->repo->acquire_for_cancel( $changing->id ), 'a cancel does not take the lapsed lock of a job that holds the site' );
		try {
			$this->repo->transition( $this->repo->find( $changing->id ), Job::CANCELLED );
			$this->fail( 'the job was cancelled from outside' );
		} catch ( StaleJob $e ) {
			$this->assertSame( Job::RUNNING, $this->repo->find( $changing->id )->status );
		}
		$plain = $this->job( array( 'status' => Job::RUNNING, 'lock_token' => 'a-dead-run', 'locked_until' => $lapsed ) );
		$this->assertNotNull( $this->repo->acquire_for_cancel( $plain->id ), 'the control: the lapsed lock of a job that holds nothing is taken' );
		$plain2 = $this->job( array( 'status' => Job::RUNNING ) );
		$this->repo->transition( $plain2, Job::CANCELLED );
		$this->assertSame( Job::CANCELLED, $this->repo->find( $plain2->id )->status, 'the control: cancelled from outside' );

		// Failed from outside: a question nobody answered for the retention period.
		$long     = (int) $this->now - JobRepository::WORK_RETENTION_SECONDS - 60;
		$question = wp_json_encode( array( array( 'id' => 'keep', 'kind' => 'choice', 'choices' => array( 'keep', 'undo' ) ) ) );
		$asking   = $this->job( array( 'status' => Job::PAUSED, 'site_state' => Job::SITE_SWAPPED, 'questions_json' => $question, 'updated_at' => $long ) );
		$plain3   = $this->job( array( 'status' => Job::PAUSED, 'questions_json' => $question, 'updated_at' => $long ) );
		$this->repo->reap();
		$this->assertSame( Job::FAILED, $this->repo->find( $plain3->id )->status, 'the control: an unanswered job is failed from outside' );
		$this->assertSame( Job::PAUSED, $this->repo->find( $asking->id )->status );
		$this->assertTrue( $this->work_left( $asking ) );
	}

	public function test_late_cron_requests_never_fail_a_job_that_holds_the_site(): void {
		$held  = $this->job( array( 'status' => Job::RUNNING, 'site_state' => Job::SITE_CHANGING, 'cron_deferrals' => 10 ) );
		$plain = $this->job( array( 'status' => Job::RUNNING, 'cron_deferrals' => 10 ) );
		$this->assertSame( JobRepository::FAIL_DONE, $this->repo->fail_for_late_cron( $plain, 'late', 10 ), 'the control: a job that holds nothing is failed' );
		$this->assertSame( JobRepository::FAIL_HELD, $this->repo->fail_for_late_cron( $held, 'late', 10 ) );
		$this->assertSame( Job::RUNNING, $this->repo->find( $held->id )->status );
	}

	public function test_a_step_that_put_the_site_back_after_a_cancel_request_ends_the_job_cancelled_and_cleaned(): void {
		$cleaned = 0;
		$this->register(
			'undo',
			array(
				new CliHoldingStep(
					'swap',
					static function ( JobContext $ctx ): StepResult {
						if ( 0 === $ctx->job()->cancel_requested ) {
							return StepResult::progress( array( 'site' => Job::SITE_CHANGING ), 50 );
						}
						$ctx->checkpoint( array( 'site' => Job::SITE_UNTOUCHED, 'back' => true ), 60 );
						throw new Cancelled( 'The site is as it was; the restore is cancelled.' );
					},
					static function () use ( &$cleaned ): void {
						++$cleaned;
					}
				),
			)
		);
		$job = $this->repo->create( 'undo' );
		mkdir( Residue::work_dir( $job->storage_path, $job->id ), 0755, true );
		$this->assertSame( TickResult::MORE, $this->runner( true )->tick( $job->id, $this->now )->status );
		$this->assertSame( Job::SITE_CHANGING, $this->repo->find( $job->id )->site_state );
		$actions = new JobActions( $this->repo, $this->runner( false ), new Loopback( false ) );
		$this->assertSame( 'requested', $actions->cancel( $job->id )['reason'] );
		$this->assertSame( 0, $cleaned, 'the control: nothing is cleaned while the site is changing' );

		$result = $this->runner( true )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::FINISHED, $result->status );
		$after = $this->repo->find( $job->id );
		$this->assertSame( Job::CANCELLED, $after->status );
		$this->assertSame( Job::SITE_UNTOUCHED, $after->site_state );
		$this->assertSame( 1, $cleaned );
		$this->assertFalse( $this->work_left( $job ), 'the engine reclaimed its work' );
	}

	public function test_the_log_of_a_job_that_holds_the_site_goes_to_php_when_its_file_cannot_be_written(): void {
		$sink  = $this->root . '/php-error.log';
		$was   = ini_get( 'error_log' );
		$redac = new Redactor( array() );
		ini_set( 'error_log', $sink );
		try {
			( new Logger( $this->root . '/missing/dir/job.log', \WPCheckpoint\Support\TextMask::redact_only( $redac ) ) )->info( 'dropped line' );
			( new Logger( $this->root . '/missing/dir/job.log', \WPCheckpoint\Support\TextMask::redact_only( $redac ), Logger::DEFAULT_MAX_BYTES, array( Runner::class, 'to_php_log' ) ) )->info( 'kept line', array( 'at' => ABSPATH . 'wp-content/x' ) );
			( new Logger( $this->root . '/job.log', \WPCheckpoint\Support\TextMask::redact_only( $redac ), Logger::DEFAULT_MAX_BYTES, array( Runner::class, 'to_php_log' ) ) )->info( 'file line' );
			// The whole pipeline, not only the paths: a backup's name (it carries the site's slug), a terminal's escape
			// sequence, and a storage directory away from the site.
			Runner::to_php_log( "piped line: /srv/elsewhere/store/backups/shop-example-com-20260930-101010-abcd.part001.wpcheckpoint.zip \033[31mred", array( '{storage}' => '/srv/elsewhere/store' ) );
		} finally {
			ini_set( 'error_log', (string) $was );
		}
		$php = (string) @file_get_contents( $sink );
		$this->assertStringContainsString( 'kept line', $php );
		$this->assertStringContainsString( '{wp-content}/x', $php, 'the paths in it are masked' );
		$this->assertStringNotContainsString( rtrim( ABSPATH, '/' ), $php );
		$this->assertStringContainsString( 'piped line: {storage}/backups/[backup].part001.wpcheckpoint.zip', $php, 'the storage directory and the backup\'s name are masked' );
		$this->assertStringNotContainsString( 'shop-example-com', $php );
		$this->assertStringNotContainsString( "\033", $php, 'no escape sequence reaches the log' );
		$this->assertStringContainsString( 'red', $php, 'the control: the rest of the line is there' );
		$this->assertStringNotContainsString( 'dropped line', $php, 'without the fallback a line is dropped, as before' );
		$this->assertStringNotContainsString( 'file line', $php, 'a writable file takes the line' );
		$this->assertStringContainsString( 'file line', (string) file_get_contents( $this->root . '/job.log' ), 'the control: the file was written' );
	}

	public function test_uninstalling_keeps_everything_while_a_job_holds_the_site(): void {
		$was = ini_get( 'error_log' );
		ini_set( 'error_log', $this->root . '/php-error.log' );
		try {
			$this->uninstall_with_a_held_site();
		} finally {
			ini_set( 'error_log', (string) $was );
		}
		$this->assertStringContainsString( 'left in place', (string) file_get_contents( $this->root . '/php-error.log' ), 'the reason is logged' );
	}

	private function uninstall_with_a_held_site(): void {
		UninstallSetting::save( true );
		update_option( Uninstaller::OPTION_VERSION, '1.2.3' );
		$held = $this->job( array( 'status' => Job::COMPLETED, 'site_state' => Job::SITE_SWAPPED ) );
		$live = $this->job( array( 'status' => Job::RUNNING ) );
		$this->assertSame( 1, Uninstaller::jobs_holding_the_site() );
		Uninstaller::run();
		$this->assertTrue( Schema::table_exists(), 'the jobs table stays' );
		$this->assertSame( '1.2.3', get_option( Uninstaller::OPTION_VERSION ) );
		$this->assertSame( Job::RUNNING, $this->repo->find( $live->id )->status, 'no job is cancelled' );
		$this->assertSame( Job::SITE_SWAPPED, $this->repo->find( $held->id )->site_state );

		$this->set( $held->id, array( 'site_state' => Job::SITE_UNTOUCHED ) );
		$this->assertSame( 0, Uninstaller::jobs_holding_the_site() );
		Uninstaller::run();
		$this->assertFalse( Schema::table_exists(), 'the control: without it the data goes as the user chose' );
		$this->assertFalse( get_option( Uninstaller::OPTION_VERSION ) );
	}

	/**
	 * Each read of whether a job holds the site, made to fail or not to run at all.
	 *
	 * @return array<string, array{0: string, 1: bool}> The read's text, and whether the filter drops it (not run).
	 */
	public function unreadable_reads(): array {
		return array(
			'the table cannot be listed'   => array( 'SHOW TABLES LIKE', false ),
			'the columns cannot be listed' => array( "LIKE 'site_state'", false ),
			'the count cannot be read'     => array( 'WHERE site_state <> 0', false ),
			'the undos cannot be read'     => array( 'WHERE site_state = 0 AND step', false ),
			'the listing never runs'       => array( 'SHOW TABLES LIKE', true ),
		);
	}

	/**
	 * @dataProvider unreadable_reads
	 */
	public function test_uninstalling_keeps_everything_when_whether_a_job_holds_the_site_cannot_be_read( string $read, bool $dropped ): void {
		global $wpdb;
		UninstallSetting::save( true );
		update_option( Uninstaller::OPTION_VERSION, '1.2.3' );
		$this->job( array( 'status' => Job::RUNNING ) );
		$this->assertSame( 0, Uninstaller::jobs_holding_the_site(), 'the control: readable, it holds none' );
		$filter = static function ( string $sql ) use ( $read, $dropped ): string {
			if ( false === strpos( $sql, $read ) ) {
				return $sql;
			}
			return $dropped ? '' : 'SELECT * FROM a_table_that_is_not_there';
		};
		$was   = ini_get( 'error_log' );
		$quiet = $wpdb->suppress_errors( true );
		ini_set( 'error_log', $this->root . '/php-error.log' );
		add_filter( 'query', $filter );
		try {
			$this->assertNull( Uninstaller::jobs_holding_the_site() );
			$this->assertNotSame( Uninstaller::NOT_RUN, $wpdb->last_error, 'no mark is left for anyone else to find' );
			Uninstaller::run();
		} finally {
			remove_filter( 'query', $filter );
			ini_set( 'error_log', (string) $was );
			$wpdb->suppress_errors( $quiet );
		}
		$this->assertTrue( Schema::table_exists(), 'the jobs table stays' );
		$this->assertSame( '1.2.3', get_option( Uninstaller::OPTION_VERSION ) );
		$this->assertStringContainsString( 'could not tell', (string) file_get_contents( $this->root . '/php-error.log' ) );
	}

	public function test_a_cancel_request_ends_with_the_swap_and_with_a_retry_of_a_job_that_holds_nothing(): void {
		$this->register(
			'swaps',
			array(
				new CliHoldingStep(
					'swap',
					static function ( JobContext $ctx ): StepResult {
						$ctx->checkpoint( array( 'site' => Job::SITE_SWAPPED ), 90 );
						return StepResult::done( 'swapped' );
					}
				),
			)
		);
		$job = $this->repo->create( 'swaps' );
		$this->set( $job->id, array( 'status' => Job::RUNNING, 'site_state' => Job::SITE_CHANGING, 'cancel_requested' => 5 ) );
		$this->runner( true )->tick( $job->id, $this->now );
		$after = $this->repo->find( $job->id );
		$this->assertSame( Job::COMPLETED, $after->status );
		$this->assertSame( 0, $after->cancel_requested, 'a request the swap outran does not act on what changes the site later' );
		$said = 'A cancel was requested while the site was being swapped; the swap was complete before it could act';
		$this->assertStringContainsString( $said, (string) file_get_contents( $after->storage_path . '/' . $after->log_path ), 'and the person who asked is told why' );

		// A request that lands during the tick (in the row, not in the job the tick read) is told of too.
		$this->register(
			'swaps-late',
			array(
				new CliHoldingStep(
					'swap',
					function ( JobContext $ctx ): StepResult {
						$this->set( $ctx->job()->id, array( 'cancel_requested' => 7 ) );
						$ctx->checkpoint( array( 'site' => Job::SITE_SWAPPED ), 90 );
						return StepResult::done( 'swapped' );
					}
				),
			)
		);
		$late = $this->repo->create( 'swaps-late' );
		$this->set( $late->id, array( 'status' => Job::RUNNING, 'site_state' => Job::SITE_CHANGING ) );
		$this->runner( true )->tick( $late->id, $this->now );
		$late = $this->repo->find( $late->id );
		$this->assertSame( 0, $late->cancel_requested );
		$this->assertStringContainsString( $said, (string) file_get_contents( $late->storage_path . '/' . $late->log_path ) );

		// The control: without a request, nothing of the kind.
		$plain = $this->repo->create( 'swaps' );
		$this->set( $plain->id, array( 'status' => Job::RUNNING, 'site_state' => Job::SITE_CHANGING ) );
		$this->runner( true )->tick( $plain->id, $this->now );
		$plain = $this->repo->find( $plain->id );
		$this->assertSame( Job::COMPLETED, $plain->status );
		$this->assertStringNotContainsString( $said, (string) file_get_contents( $plain->storage_path . '/' . $plain->log_path ) );

		$held  = $this->job( array( 'status' => Job::FAILED, 'site_state' => Job::SITE_CHANGING, 'cancel_requested' => 5, 'finished_at' => (int) $this->now ) );
		$plain = $this->job( array( 'status' => Job::FAILED, 'cancel_requested' => 5, 'finished_at' => (int) $this->now ) );
		$this->repo->transition( $held, Job::QUEUED );
		$this->repo->transition( $plain, Job::QUEUED );
		$this->assertSame( 5, $this->repo->find( $held->id )->cancel_requested, 'kept: the retry puts the site back, then cancels' );
		$this->assertSame( 0, $this->repo->find( $plain->id )->cancel_requested );
	}

	public function test_a_table_without_columns_this_code_needs_never_fails_a_job_that_holds_the_site(): void {
		$held  = $this->job( array( 'status' => Job::RUNNING, 'site_state' => Job::SITE_CHANGING ) );
		$plain = $this->job( array( 'status' => Job::RUNNING ) );
		$this->assertSame( JobRepository::FAIL_DONE, $this->repo->fail_for_missing_columns( $plain, 'columns missing', array( 'x' ) ), 'the control' );
		$this->assertSame( JobRepository::FAIL_HELD, $this->repo->fail_for_missing_columns( $held, 'columns missing', array( 'x' ) ) );
		$this->assertSame( Job::RUNNING, $this->repo->find( $held->id )->status );
	}

	public function test_a_run_on_a_table_without_columns_this_code_needs_says_why_a_job_that_holds_the_site_waits(): void {
		global $wpdb;
		$this->register( 'hold7', array( new CliHoldingStep( 'swap', static function (): StepResult {
			return StepResult::progress( array( 'site' => Job::SITE_CHANGING ), 50 );
		} ) ) );
		$held  = $this->repo->create( 'hold7' );
		$plain = $this->repo->create( 'hold7' );
		$this->set( $held->id, array( 'status' => Job::RUNNING, 'site_state' => Job::SITE_CHANGING ) );
		$this->set( $plain->id, array( 'status' => Job::RUNNING ) );
		$wpdb->query( 'ALTER TABLE ' . Schema::jobs_table() . ' DROP COLUMN takeover_mark' ); // A table older than this code.
		$result = $this->runner( true )->tick( $held->id, $this->now );
		$this->assertSame( TickResult::BLOCKED, $result->status, (string) $result->message );
		$this->assertStringContainsString( 'This job holds the site changed, so it is not failed', (string) $result->message );
		$this->assertSame( Job::RUNNING, $this->repo->find( $held->id )->status );
		$control = $this->runner( true )->tick( $plain->id, $this->now );
		$this->assertSame( TickResult::FAILED, $control->status, 'the control: a job that holds nothing is failed with the reason' );
		// Said on every tick; written to its log, and as its progress message, only when the reason changes.
		$this->runner( true )->tick( $held->id, $this->now );
		$this->runner( true )->tick( $held->id, $this->now );
		$log = $this->log_of( $held->id );
		$this->assertSame( 1, substr_count( $log, 'The job is not run' ), 'once in three ticks: ' . $log );
		$this->assertStringContainsString( 'takeover_mark', $log, 'with the reason' );
		// Its progress message: a head the column holds whole (written without a run: no "the job log has the full text"
		// that the log might not bear out), marked with what the table lacks.
		$first = $this->repo->find( $held->id )->progress_message;
		$this->assertSame( 1, preg_match( '/\AThis job holds the site changed and is not run until the job table has the columns it needs \(problem ([0-9a-f]{8})\)\.\z/', $first, $mark ), $first );
		$this->assertStringContainsString( '"problem":"' . $mark[1] . '"', $log, 'the same mark in the log line, next to the reason' );
		// The control: the reason in full is longer than the column, and stored as it is would be cut with the marker.
		$this->assertStringContainsString( \WPCheckpoint\Jobs\JobStore::CUT_MARKER, \WPCheckpoint\Jobs\JobStore::cut_message( (string) $result->message ) );
		$this->assertStringNotContainsString( \WPCheckpoint\Jobs\JobStore::CUT_MARKER, $first );
		$wpdb->query( 'ALTER TABLE ' . Schema::jobs_table() . ' DROP COLUMN cron_deferrals' ); // Another reason.
		$this->runner( true )->tick( $held->id, $this->now );
		$this->runner( true )->tick( $held->id, $this->now );
		$log = $this->log_of( $held->id );
		$this->assertSame( 2, substr_count( $log, 'The job is not run' ), 'once more when the reason changed: ' . $log );
		$this->assertStringContainsString( 'cron_deferrals', $log );
		$this->assertNotSame( $first, $this->repo->find( $held->id )->progress_message, 'another reason, another message' );
		$this->assertStringNotContainsString( \WPCheckpoint\Jobs\JobStore::CUT_MARKER, $this->repo->find( $held->id )->progress_message );
		// While a live run holds it, that is what is said.
		$this->set( $held->id, array( 'lock_token' => 'a-live-run', 'locked_until' => time() + 600 ) );
		$busy = $this->runner( true )->tick( $held->id, $this->now );
		$this->assertSame( TickResult::BUSY, $busy->status, (string) $busy->message );
	}
}

