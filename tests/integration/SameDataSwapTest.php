<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Jobs\Job;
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
 * $wpdb a database drop-in wrapped, the restore and a visitor's put-back go as ever; a swap whose connection does not
 * read what WordPress wrote is refused before the site is entered; one that reads it late goes on; and what a run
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
		parent::tear_down();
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

	public function test_a_swap_whose_connection_does_not_read_what_wordpress_wrote_is_refused_before_the_site_is_entered(): void {
		$this->swap_parts['pause_ms'] = function ( int $milliseconds ): void {
			$this->waits[] = $milliseconds;
		};
		$this->register_type();
		$job    = $this->at_swap();
		$before = $this->site();
		$seams  = count( $this->seams );

		$result = $this->unread_tick( $job );
		$now    = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::FAILED, $now->status, $result->status . ': ' . $result->message );
		$this->assertSame( 'Step "' . SwapStep::ID . '": NotSameData: ' . SameData::REFUSAL, (string) $now->last_error );
		$this->assertSame( Job::FAILURE_FINAL, $now->failure_kind, 'retrying cannot change it' );
		$this->assertSame( SameData::WAITS_MS, $this->waits, 'after every read' );
		$this->assertSame( Job::SITE_UNTOUCHED, $now->site_state );
		$this->assertSame( '', (string) $now->site_mark, 'no mark was made for a maintenance file' );
		$this->assertSame( $before, $this->site(), 'the site is as it was' );
		$this->assertSame( array(), $this->maintenance_files() );
		$this->assertSame( $seams, count( $this->seams ), 'the swap passed none of its seams' );

		// The control: the same swap, its tick's writes read by the other connection, enters the site and ends.
		$this->tear_down_swap();
		$this->set_up_swap();
		$this->waits = array();
		$job         = $this->at_swap();
		$before      = $this->site();
		$done        = $this->cli_run( $job );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertContains( 'entered', $this->seams );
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
