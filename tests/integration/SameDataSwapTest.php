<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\PutBack;
use WPCheckpoint\Jobs\Redo;
use WPCheckpoint\Jobs\Undo;
use WPCheckpoint\Jobs\Runner;
use WPCheckpoint\Jobs\SwapStep;
use WPCheckpoint\Jobs\TickResult;
use WPCheckpoint\Jobs\WebRun;
use WPCheckpoint\Plugin;
use WPCheckpoint\Restore\SameData;
use WPCheckpoint\Standalone\Credentials;
use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Support\Schema;
use WPCheckpoint\Tests\Fixtures\Restore\SwapTestCase;
use WPCheckpoint\Tests\Fixtures\Restore\WrappedWpdb;

/**
 * The two connections of a restore (the job row through $wpdb, the tables over the restore's own, made with
 * wp-config.php's settings) and the proof that they reach the same data (Restore\SameData), at the swap: under a
 * $wpdb a database drop-in wrapped, the restore and a visitor's put-back go as ever; a swap, an undo and a redo whose
 * connection does not read what WordPress wrote fail before they change the site, each time the same, and go on once
 * a retry reads it; a swap that reads it late goes on; and what a run
 * without WordPress says when the database it connects to has no job of the maintenance file's mark.
 *
 * "Does not read what WordPress wrote" is made without a second database: the tick's writes through $wpdb stay in
 * the test's open transaction, which no other connection reads.
 */
final class SameDataSwapTest extends SwapTestCase {

	/** @var int[] The waits the proof asked for, in milliseconds. */
	private $waits = array();

	public function tear_down(): void {
		WrappedWpdb::take_away();
		$actions = Plugin::instance()->job_actions();
		$actions->put_back_gate( new PutBack( Plugin::instance()->jobs() ) );
		$actions->undo_gate( new Undo( Plugin::instance()->jobs() ) );
		$actions->redo_gate( new Redo( Plugin::instance()->jobs() ) );
		parent::tear_down();
	}

	/**
	 * The job actions, with the undo's, the redo's and the put-back's checks for the test's site.
	 *
	 * @return \WPCheckpoint\Jobs\JobActions
	 */
	private function actions() {
		$actions = Plugin::instance()->job_actions();
		$parts   = array(
			'abspath'       => $this->abspath,
			'restore_types' => array( $this->type ),
		);
		$actions->undo_gate( new Undo( Plugin::instance()->jobs(), $parts ) );
		$actions->redo_gate( $this->redo_checks() );
		$actions->put_back_gate( new PutBack( Plugin::instance()->jobs(), $parts ) );
		return $actions;
	}

	/**
	 * One tick as WP-CLI drives it whose writes through $wpdb no other connection reads (they are not committed until
	 * the tick is over).
	 */
	private function unread_tick( Job $job ): TickResult {
		global $wpdb;
		$runner = new Runner( Plugin::instance()->jobs(), Plugin::instance()->job_types(), new Redactor( Redactor::installation_secrets() ), array( 'cli' => true ) );
		$wpdb->query( 'COMMIT' );
		try {
			return $runner->tick( $job->id, microtime( true ) );
		} finally {
			$wpdb->query( 'COMMIT' );
		}
	}

	public function test_under_a_wpdb_a_drop_in_wrapped_the_restore_runs_and_a_visitor_puts_a_half_swap_back(): void {
		$jobs    = Schema::jobs_table();
		$wrapped = WrappedWpdb::put();
		$this->assertSame( $wrapped, $GLOBALS['wpdb'], 'the control: the wrapped instance is what the plugin finds' );

		// Killed half way, put back by runs without WordPress (which load no drop-in and connect on their own).
		$this->swap_parts['batch'] = 1;
		$this->register_type();
		$job    = $this->at_swap();
		$before = $this->site();
		$this->killed_at( $job, 'batch_sent', 2 );
		$half = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::SITE_CHANGING, $half->site_state, 'the control: the swap half made' );
		$this->assertNotSame( $before, $this->site(), 'the control: renamed' );
		$written = array_filter(
			$wrapped->wrapped_queries,
			static function ( string $sql ) use ( $jobs ): bool {
				return 0 === strpos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, $jobs );
			}
		);
		$this->assertNotSame( array(), $written, 'the control: the job row was written through the wrapped $wpdb' );
		list( $web, $runs ) = $this->run_without_wordpress( $half );
		$this->assertNotSame( TickResult::LEFT, end( $runs )->status, 'not left to WP-CLI: ' . end( $runs )->message . ' ' . implode( ' | ', $this->web_notes ) );
		$this->assertSame( Job::FAILED, $web->status, 'a rollback fails the job, for a retry' );
		$this->assertStringContainsString( 'A visitor\'s request put the site back', (string) $web->last_error );
		$this->assertSame( $before, $this->site(), 'put back as it was before the restore' );
		$this->assertSame( array(), $this->maintenance_files() );

		// And a restore to its end: the proof read the token both times, in this process.
		$this->tear_down_swap();
		$this->set_up_swap();
		$job    = $this->at_swap();
		$before = $this->site();
		$done   = $this->cli_run( $job );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertRestored( $before );
		$this->assertSame( $wrapped, $GLOBALS['wpdb'], 'still wrapped at the end' );
	}

	/**
	 * The job failed as a proof that did not read the token fails it: what was seen, for a retry, after every read.
	 */
	private function assertNotRead( Job $now, string $when ): void {
		$this->assertSame( Job::FAILED, $now->status, $when );
		$this->assertSame( 'Step "' . SwapStep::ID . '": NotSameData: ' . SameData::REFUSAL, (string) $now->last_error, $when );
		$this->assertSame( '', (string) $now->failure_kind, $when . ': not read in a given time is no proof, it is not final' );
		$this->assertTrue( $now->can_retry(), $when );
		$this->assertSame( SameData::WAITS_MS, $this->waits, $when . ': after every read, in one tick' );
		$this->assertSame( array(), $this->maintenance_files(), $when );
	}

	public function test_a_swap_whose_connection_does_not_read_what_wordpress_wrote_fails_before_the_site_is_entered_each_time_and_a_retry_that_reads_it_goes_on(): void {
		$this->swap_parts['pause_ms'] = function ( int $milliseconds ): void {
			$this->waits[] = $milliseconds;
		};
		$this->register_type();
		$job    = $this->at_swap();
		$before = $this->site();
		$seams  = count( $this->seams );

		foreach ( array( 'the first time', 'retried, not read again' ) as $round => $when ) {
			if ( $round > 0 ) {
				$this->assertNotNull( $this->actions()->retry( $job->id ), $when );
			}
			$this->waits = array();
			$this->unread_tick( $job );
			$now = Plugin::instance()->jobs()->find( $job->id );
			$this->assertNotRead( $now, $when );
			$this->assertSame( SwapStep::ID, $now->step, $when . ': where a retry comes back to' );
			$this->assertSame( Job::SITE_UNTOUCHED, $now->site_state, $when );
			$this->assertSame( '', (string) $now->site_mark, $when . ': no mark was made for a maintenance file' );
			$this->assertSame( $before, $this->site(), $when . ': the site is as it was' );
			$this->assertSame( $seams, count( $this->seams ), $when . ': the swap passed none of its seams' );
		}

		// Retried and read: the swap enters the site and ends, without a wait.
		$this->assertNotNull( $this->actions()->retry( $job->id ) );
		$this->waits = array();
		$done        = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertContains( 'entered', $this->seams );
		$this->assertSame( array(), $this->waits, 'read at once' );
		$this->assertRestored( $before );
	}

	public function test_an_undo_whose_connection_does_not_read_it_fails_before_it_changes_the_site_and_a_retry_that_reads_it_undoes(): void {
		$this->swap_parts['pause_ms'] = function ( int $milliseconds ): void {
			$this->waits[] = $milliseconds;
		};
		$this->register_type();
		$before = $this->site();
		$job    = $this->cli_run( $this->at_swap() );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->last_error );
		$this->assertSame( array(), $this->waits, 'the control: the swap read it at once' );
		$restored = $this->site();
		$this->assertNotSame( $before, $restored, 'the control: restored' );
		$told = $this->actions()->undo( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
		$this->assertTrue( $this->actions()->undo( $job->id, $told['code'] )['ok'] );

		foreach ( array( 'the first time', 'retried, not read again' ) as $round => $when ) {
			if ( $round > 0 ) {
				$this->assertNotNull( $this->actions()->retry( $job->id ), $when );
			}
			$this->waits = array();
			$this->unread_tick( $job );
			$now = Plugin::instance()->jobs()->find( $job->id );
			$this->assertNotRead( $now, $when );
			$this->assertSame( 'undo', $now->cursor['phase'] ?? '', $when . ': where a retry comes back to' );
			$this->assertSame( Job::SITE_SWAPPED, $now->site_state, $when );
			$this->assertSame( $restored, $this->site(), $when . ': the restored site stays as it is' );
		}

		$this->assertNotNull( $this->actions()->retry( $job->id ) );
		$this->waits = array();
		$done        = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( array(), $this->waits, 'read at once' );
		$this->assertSame( $before, $this->site(), 'undone: the site as it was before the restore' );
	}

	public function test_a_redo_whose_connection_does_not_read_it_fails_before_it_changes_the_site_and_a_retry_that_reads_it_swaps_back_in(): void {
		$this->swap_parts['pause_ms'] = function ( int $milliseconds ): void {
			$this->waits[] = $milliseconds;
		};
		$this->register_type();
		$before = $this->site();
		$job    = $this->cli_run( $this->at_swap() );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->last_error );
		$told = $this->actions()->undo( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
		$this->assertTrue( $this->actions()->undo( $job->id, $told['code'] )['ok'] );
		$undone = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $undone->status, $undone->last_error . ' ' . $undone->progress_message );
		$this->assertSame( $before, $this->site(), 'the control: undone' );
		$told = $this->actions()->redo( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
		$this->assertTrue( $this->actions()->redo( $job->id, $told['code'] )['ok'] );

		foreach ( array( 'the first time', 'retried, not read again' ) as $round => $when ) {
			if ( $round > 0 ) {
				$this->assertNotNull( $this->actions()->retry( $job->id ), $when );
			}
			$this->waits = array();
			$this->unread_tick( $job );
			$now = Plugin::instance()->jobs()->find( $job->id );
			$this->assertNotRead( $now, $when );
			$this->assertSame( 'redo', $now->cursor['phase'] ?? '', $when . ': where a retry comes back to, not given up' );
			$this->assertSame( Job::SITE_UNTOUCHED, $now->site_state, $when );
			$this->assertSame( $before, $this->site(), $when . ': the site stays as the undo left it' );
		}

		$this->assertNotNull( $this->actions()->retry( $job->id ) );
		$this->waits = array();
		$done        = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::COMPLETED, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( array(), $this->waits, 'read at once' );
		$this->assertRestored( $before );
	}

	public function test_a_swap_whose_connection_reads_it_late_goes_on(): void {
		global $wpdb;
		// What WordPress wrote arrives at the other connection during the first wait.
		$this->swap_parts['pause_ms'] = function ( int $milliseconds ) use ( $wpdb ): void {
			$this->waits[] = $milliseconds;
			$wpdb->query( 'COMMIT' );
			$wpdb->query( 'SET autocommit = 1' );
		};
		$this->register_type();
		$job    = $this->at_swap();
		$before = $this->site();
		try {
			$result = $this->unread_tick( $job );
		} finally {
			$wpdb->query( 'SET autocommit = 0' );
		}
		$this->assertSame( array( SameData::WAITS_MS[0] ), $this->waits, 'not read at once, read at the second read: ' . $result->status . ' ' . $result->message );
		$done = $this->cli_run( $job );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertRestored( $before );
	}

	/**
	 * A run without WordPress as the maintenance file's code makes it: by the mark.
	 *
	 * @return array{0: TickResult, 1: string[]} What it returned, and its notes.
	 */
	private function run_by_mark( string $mark, Credentials $credentials ): array {
		$notes = array();
		$run   = new WebRun(
			$credentials,
			$this->abspath,
			is_multisite(),
			plugin_basename( WPCHECKPOINT_FILE ),
			static function ( string $line ) use ( &$notes ): void {
				$notes[] = $line;
			},
			null,
			array(
				'type'  => $this->type,
				'parts' => $this->swap_parts,
			)
		);
		$result = $this->autocommit(
			static function () use ( $run, $mark ): TickResult {
				return $run->tick_mark( $mark, microtime( true ) );
			}
		);
		return array( $result, $notes );
	}

	public function test_a_run_without_wordpress_that_finds_no_job_of_the_mark_says_what_that_may_mean_and_writes_nothing(): void {
		global $wpdb;
		$this->swap_parts['batch'] = 1;
		$this->register_type();
		$job = $this->at_swap();
		$this->killed_at( $job, 'batch_sent', 2 );
		$half = Plugin::instance()->jobs()->find( $job->id );
		$this->assertNotSame( '', (string) $half->site_mark, 'the control: the job holds the site under a mark' );
		$this->past_grace( $half->id );
		$wpdb->query( 'COMMIT' );
		$jobs = Schema::jobs_table();
		$rows = function () use ( $jobs ): array {
			$GLOBALS['wpdb']->query( 'COMMIT' );
			return array( $this->rows_of( $jobs ), $this->site() );
		};
		$held = $rows();

		// Another mark than any job's: as when the database this run connects to is not the one WordPress wrote the job to.
		list( $result, $notes ) = $this->run_by_mark( str_repeat( 'ab', 16 ), Credentials::from_wordpress() );
		$this->assertSame( TickResult::MISSING, $result->status, $result->message );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'No job holds the site with this maintenance file in the database this run connects to (the one wp-config.php names): the restore that put the file up may have ended, or this may not be the database WordPress uses here', $notes[0] );
		$this->assertStringContainsString( 'Nothing was taken on and nothing was written', $notes[0] );
		$this->assertSame( $held, $rows(), 'no row and nothing of the site changed' );

		// A database without the jobs table (the settings name a prefix nothing has).
		$elsewhere = Credentials::from_values(
			array(
				'name'     => DB_NAME,
				'user'     => DB_USER,
				'password' => DB_PASSWORD,
				'host'     => DB_HOST,
				'prefix'   => 'wcpnowhere_',
			)
		);
		list( $result, $notes ) = $this->run_by_mark( (string) $half->site_mark, $elsewhere );
		$this->assertSame( TickResult::UNAVAILABLE, $result->status, $result->message );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'has no jobs table: it may not be the database WordPress uses here', $notes[0] );
		$this->assertStringContainsString( 'Nothing was taken on and nothing was written', $notes[0] );
		$this->assertSame( $held, $rows(), 'no row and nothing of the site changed' );

		// The control: by the job's mark, with the site's settings, the same observation sees the run take the job on.
		list( $result, $notes ) = $this->run_by_mark( (string) $half->site_mark, Credentials::from_wordpress() );
		$this->assertNotContains( $result->status, array( TickResult::MISSING, TickResult::UNAVAILABLE, TickResult::LEFT ), $result->message . ' ' . implode( ' | ', $notes ) );
		$this->assertNotSame( $held, $rows(), 'the control: a run that takes the job on is seen by the same reading' );
	}
}
