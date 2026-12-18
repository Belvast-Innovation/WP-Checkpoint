<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\PutBack;
use WPCheckpoint\Jobs\Redo;
use WPCheckpoint\Jobs\Undo;
use WPCheckpoint\Jobs\SwapStep;
use WPCheckpoint\Jobs\TickResult;
use WPCheckpoint\Jobs\WebRun;
use WPCheckpoint\Plugin;
use WPCheckpoint\Restore\SameData;
use WPCheckpoint\Standalone\Credentials;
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

	public function test_a_swap_whose_connection_does_not_read_what_wordpress_wrote_fails_before_the_site_is_entered_each_time_and_a_retry_that_reads_it_goes_on(): void {
		$this->proof_waits();
		$this->register_type();
		$job    = $this->at_swap();
		$before = $this->site();
		$seams  = count( $this->seams );

		foreach ( array( 'the first time', 'retried, not read again' ) as $round => $when ) {
			if ( $round > 0 ) {
				$this->assertNotNull( $this->actions()->retry( $job->id ), $when );
			}
			$this->proof_waits = array();
			$this->unread_tick( $job );
			$now = Plugin::instance()->jobs()->find( $job->id );
			$this->assertNotReadBack( $now, $when );
			$this->assertSame( SwapStep::ID, $now->step, $when . ': where a retry comes back to' );
			$this->assertSame( Job::SITE_UNTOUCHED, $now->site_state, $when );
			$this->assertSame( '', (string) $now->site_mark, $when . ': no mark was made for a maintenance file' );
			$this->assertSame( $before, $this->site(), $when . ': the site is as it was' );
			$this->assertSame( $seams, count( $this->seams ), $when . ': the swap passed none of its seams' );
		}

		// Retried and read: the swap enters the site and ends, without a wait.
		$this->assertNotNull( $this->actions()->retry( $job->id ) );
		$this->proof_waits = array();
		$done        = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertContains( 'entered', $this->seams );
		$this->assertSame( array(), $this->proof_waits, 'read at once' );
		$this->assertRestored( $before );
	}

	public function test_a_swap_that_waited_proves_it_again_in_the_tick_that_enters_the_site_right_before_its_first_change(): void {
		$this->proof_waits();
		$this->register_type();
		$job    = $this->at_swap();
		$before = $this->site();
		// Where it starts the swap reads it at once, then waits for someone else's maintenance file.
		file_put_contents( $this->abspath . '/.maintenance', "<?php \$upgrading = time();\n" );
		$result = $this->cli_tick( $job );
		$this->assertSame( TickResult::WAITING, $result->status, $result->message );
		$waiting = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( 'ready', $waiting->cursor['phase'] ?? '', 'the control: started, judged, counted, and waiting to enter' );
		$this->assertSame( array(), $this->proof_waits, 'the control: where it started, it read at once' );
		$this->remove_maintenance();
		$this->assertSame( $before, $this->site(), 'the control: the other file gone, the site as it was' );
		$seams = count( $this->seams );

		// The tick that would enter the site does not read it: failed before the first change, each time.
		foreach ( array( 'the first time', 'retried, not read again' ) as $round => $when ) {
			if ( $round > 0 ) {
				$this->assertNotNull( $this->actions()->retry( $job->id ), $when );
			}
			$this->proof_waits = array();
			$this->unread_tick( $job );
			$now = Plugin::instance()->jobs()->find( $job->id );
			$this->assertNotReadBack( $now, $when );
			$this->assertSame( 'ready', $now->cursor['phase'] ?? '', $when . ': where a retry comes back to, the site not recorded as entered' );
			$this->assertSame( Job::SITE_UNTOUCHED, $now->site_state, $when );
			$this->assertSame( $before, $this->site(), $when . ': the site is as it was' );
			$this->assertSame( $seams, count( $this->seams ), $when . ': the swap passed none of its seams' );
		}

		// Retried and read: it enters the site and ends.
		$this->assertNotNull( $this->actions()->retry( $job->id ) );
		$this->proof_waits = array();
		$done              = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertContains( 'entered', $this->seams, 'the control: a swap that enters passes that seam' );
		$this->assertSame( array(), $this->proof_waits, 'read at once' );
		$this->assertRestored( $before );
	}

	public function test_an_undo_whose_connection_does_not_read_it_fails_before_it_changes_the_site_and_a_retry_that_reads_it_undoes(): void {
		$this->proof_waits();
		$this->register_type();
		$before = $this->site();
		$job    = $this->cli_run( $this->at_swap() );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->last_error );
		$this->assertSame( array(), $this->proof_waits, 'the control: the swap read it at once' );
		$restored = $this->site();
		$this->assertNotSame( $before, $restored, 'the control: restored' );
		$told = $this->actions()->undo( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
		$this->assertTrue( $this->actions()->undo( $job->id, $told['code'] )['ok'] );
		$seams = count( $this->seams );

		foreach ( array( 'the first time', 'retried, not read again' ) as $round => $when ) {
			if ( $round > 0 ) {
				$this->assertNotNull( $this->actions()->retry( $job->id ), $when );
			}
			$this->proof_waits = array();
			$this->unread_tick( $job );
			$now = Plugin::instance()->jobs()->find( $job->id );
			$this->assertNotReadBack( $now, $when, sprintf( SameData::CANCEL_UNDO, $job->id ) );
			$this->assertSame( 'undo', $now->cursor['phase'] ?? '', $when . ': where a retry comes back to' );
			$this->assertSame( Job::SITE_SWAPPED, $now->site_state, $when );
			$this->assertSame( $restored, $this->site(), $when . ': the restored site stays as it is' );
			$this->assertSame( $seams, count( $this->seams ), $when . ': the undo passed none of its seams' );
			$this->assertSame( sprintf( 'Restore job %1$d stopped partway through and holds the site: no job can start until it has ended (a backup now would capture a half restored site). Resolve it with: wp wpcheckpoint job retry %1$d, then wp wpcheckpoint job run %1$d. Or, to keep the restored site instead of undoing it: wp wpcheckpoint job cancel %1$d', $job->id ), $this->held_reason(), $when . ': what a new job is told' );
		}

		$this->assertNotNull( $this->actions()->retry( $job->id ) );
		$this->proof_waits = array();
		$done        = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( array(), $this->proof_waits, 'read at once' );
		$this->assertGreaterThan( $seams, count( $this->seams ), 'the control: an undo that goes on passes seams' );
		$this->assertSame( $before, $this->site(), 'undone: the site as it was before the restore' );
	}

	/**
	 * What a new job is told while a job holds the site (JobActions::held_reason()).
	 */
	private function held_reason(): string {
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$reason = new \ReflectionMethod( \WPCheckpoint\Jobs\JobActions::class, 'held_reason' );
		$reason->setAccessible( true );
		return (string) $reason->invoke( Plugin::instance()->job_actions() );
	}

	/**
	 * A restore completed (the site before it, the site restored), its waits of the proof recorded.
	 *
	 * @return array{0: Job, 1: array<string, mixed>, 2: array<string, mixed>}
	 */
	private function restored(): array {
		$this->proof_waits();
		$this->register_type();
		$before = $this->site();
		$job    = $this->cli_run( $this->at_swap() );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->last_error );
		$restored = $this->site();
		$this->assertNotSame( $before, $restored, 'the control: restored' );
		return array( $job, $before, $restored );
	}

	public function test_the_cancel_an_undos_failure_names_keeps_the_restored_site_and_completes_the_restore_again(): void {
		list( $job, , $restored ) = $this->restored();
		$told                     = $this->actions()->undo( $job->id, '' );
		$this->assertTrue( $this->actions()->undo( $job->id, $told['code'] )['ok'] );
		$this->proof_waits = array();
		$this->unread_tick( $job );
		$failed = Plugin::instance()->jobs()->find( $job->id );
		$this->assertNotReadBack( $failed, 'not read', sprintf( SameData::CANCEL_UNDO, $job->id ) );
		$this->assertStringContainsString( 'wp wpcheckpoint job cancel ' . $job->id . ' (the restore is then completed again, with the restored site in place)', (string) $failed->last_error );
		// The command it names (JobCommand::cancel() calls this).
		$this->actions()->cancel( $job->id );
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$now = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::COMPLETED, $now->status, 'completed again: ' . $now->last_error );
		$this->assertSame( Job::SITE_SWAPPED, $now->site_state );
		$this->assertSame( $restored, $this->site(), 'the restored site in place' );
		$this->assertSame( '', $this->held_reason(), 'and nothing holds the site against a new job' );
	}

	public function test_the_cancel_a_redos_failure_names_gives_the_redo_up_and_the_restore_stays_undone(): void {
		list( $job, $before ) = $this->restored();
		$told                 = $this->actions()->undo( $job->id, '' );
		$this->assertTrue( $this->actions()->undo( $job->id, $told['code'] )['ok'] );
		$undone = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $undone->status, $undone->last_error . ' ' . $undone->progress_message );
		$told = $this->actions()->redo( $job->id, '' );
		$this->assertTrue( $this->actions()->redo( $job->id, $told['code'] )['ok'] );
		$this->proof_waits = array();
		$this->unread_tick( $job );
		$failed = Plugin::instance()->jobs()->find( $job->id );
		$this->assertNotReadBack( $failed, 'not read', sprintf( SameData::CANCEL_REDO, $job->id ) );
		$this->assertStringContainsString( 'wp wpcheckpoint job cancel ' . $job->id . ' (the restore then stays undone, with the site as the undo left it)', (string) $failed->last_error );
		$this->actions()->cancel( $job->id );
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$now = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::UNDONE, $now->status, 'undone again: ' . $now->last_error );
		$this->assertSame( $before, $this->site(), 'the site as the undo left it' );
	}

	public function test_a_redo_whose_time_ran_out_is_given_up_without_the_proof(): void {
		list( $job, $before ) = $this->restored();
		$told                 = $this->actions()->undo( $job->id, '' );
		$this->assertTrue( $this->actions()->undo( $job->id, $told['code'] )['ok'] );
		$undone = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $undone->status, $undone->last_error . ' ' . $undone->progress_message );
		$told = $this->actions()->redo( $job->id, '' );
		$this->assertTrue( $this->actions()->redo( $job->id, $told['code'] )['ok'] );
		// The control, within its time: the same tick asks the proof, which fails it (the waits are recorded).
		$this->proof_waits = array();
		$this->unread_tick( $job );
		$this->assertNotReadBack( Plugin::instance()->jobs()->find( $job->id ), 'within its time', sprintf( SameData::CANCEL_REDO, $job->id ) );
		$this->assertNotNull( $this->actions()->retry( $job->id ) );
		// The time a redo can be made in runs out before a run takes it up again (the swap's clock).
		$this->clock_offset = Undo::WINDOW_SECONDS + 3600;
		$this->proof_waits  = array();
		$this->unread_tick( $job );
		$now = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::UNDONE, $now->status, 'given up, undone as before: ' . $now->last_error );
		$this->assertStringContainsString( 'The redo did not go on; the job log says why.', $now->progress_message );
		$this->assertStringContainsString( 'and that time ran out', \WPCheckpoint\Tests\Fixtures\Jobs\JobLog::of( $now ), 'why: in the log' );
		$this->assertSame( array(), $this->proof_waits, 'the proof was not asked' );
		$this->assertSame( $before, $this->site() );
	}

	public function test_an_undo_whose_time_ran_out_is_given_up_without_the_proof(): void {
		global $wpdb;
		list( $job, , $restored ) = $this->restored();
		$told                     = $this->actions()->undo( $job->id, '' );
		$this->assertTrue( $this->actions()->undo( $job->id, $told['code'] )['ok'] );
		// The control, within its time: the same tick asks the proof, which fails it (the waits are recorded).
		$this->proof_waits = array();
		$this->unread_tick( $job );
		$this->assertNotReadBack( Plugin::instance()->jobs()->find( $job->id ), 'within its time', sprintf( SameData::CANCEL_UNDO, $job->id ) );
		$this->assertNotNull( $this->actions()->retry( $job->id ) );
		// The time it can be undone in runs out before a run takes the undo up again.
		$wpdb->update( Schema::jobs_table(), array( 'committed_at' => time() - Undo::WINDOW_SECONDS - 60 ), array( 'id' => $job->id ) );
		$this->proof_waits = array();
		// A tick the restore's own connection does not read: the proof would fail it (the tests above), and is not asked.
		$this->unread_tick( $job );
		$now = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::COMPLETED, $now->status, 'given up, the restore completed again: ' . $now->last_error );
		$this->assertStringContainsString( 'The time this restore could be undone in ran out before the undo changed the site: the restored site stays.', $now->progress_message );
		// Shown as it ended, not with the summary of the restore it completed as before (RestoreSummary::for_job()).
		$this->assertSame( \WPCheckpoint\Jobs\RestoreSummary::headline(), $now->options['recorded'][ \WPCheckpoint\Jobs\RestoreSummary::RECORD ] ?? null, 'the control: the restore recorded its summary' );
		$this->assertSame( $now->progress_message, Plugin::instance()->job_presenter()->present( $now )['message'] );
		$this->assertSame( array(), $this->proof_waits, 'the proof was not asked' );
		$this->assertSame( $restored, $this->site() );
	}

	public function test_a_redo_whose_connection_does_not_read_it_fails_before_it_changes_the_site_and_a_retry_that_reads_it_swaps_back_in(): void {
		$this->proof_waits();
		$this->register_type();
		$before = $this->site();
		$job    = $this->cli_run( $this->at_swap() );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->last_error );
		$told = $this->actions()->undo( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
		$this->assertTrue( $this->actions()->undo( $job->id, $told['code'] )['ok'] );
		// The control of what a new job is told: an undo failed the same way holds the site, and is named.
		$this->unread_tick( $job );
		$this->assertStringContainsString( sprintf( 'Restore job %d stopped partway through and holds the site', $job->id ), $this->held_reason() );
		$this->assertNotNull( $this->actions()->retry( $job->id ) );
		$undone = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $undone->status, $undone->last_error . ' ' . $undone->progress_message );
		$this->assertSame( $before, $this->site(), 'the control: undone' );
		$told = $this->actions()->redo( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
		$this->assertTrue( $this->actions()->redo( $job->id, $told['code'] )['ok'] );
		$seams = count( $this->seams );

		foreach ( array( 'the first time', 'retried, not read again' ) as $round => $when ) {
			if ( $round > 0 ) {
				$this->assertNotNull( $this->actions()->retry( $job->id ), $when );
			}
			$this->proof_waits = array();
			$this->unread_tick( $job );
			$now = Plugin::instance()->jobs()->find( $job->id );
			$this->assertNotReadBack( $now, $when, sprintf( SameData::CANCEL_REDO, $job->id ) );
			$this->assertSame( 'redo', $now->cursor['phase'] ?? '', $when . ': where a retry comes back to, not given up' );
			$this->assertSame( Job::SITE_UNTOUCHED, $now->site_state, $when );
			$this->assertSame( $before, $this->site(), $when . ': the site stays as the undo left it' );
			$this->assertSame( $seams, count( $this->seams ), $when . ': the redo passed none of its seams' );
			$this->assertSame( '', $this->held_reason(), $when . ': a failed redo has not changed the site and does not hold it against a new job' );
		}

		$this->assertNotNull( $this->actions()->retry( $job->id ) );
		$this->proof_waits = array();
		$done        = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::COMPLETED, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( array(), $this->proof_waits, 'read at once' );
		$this->assertGreaterThan( $seams, count( $this->seams ), 'the control: a redo that goes on passes seams' );
		$this->assertRestored( $before );
	}

	public function test_a_swap_whose_connection_reads_it_late_goes_on(): void {
		global $wpdb;
		// What WordPress wrote arrives at the other connection during the first wait.
		$this->swap_parts['pause_ms'] = function ( int $milliseconds ) use ( $wpdb ): void {
			$this->proof_waits[] = $milliseconds;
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
		$this->assertSame( array( SameData::WAITS_MS[0] ), $this->proof_waits, 'not read at once, read at the second read: ' . $result->status . ' ' . $result->message );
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
