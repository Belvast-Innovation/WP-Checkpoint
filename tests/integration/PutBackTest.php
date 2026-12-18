<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Admin\LogDownload;
use WPCheckpoint\Cli\JobCommand;
use WPCheckpoint\Cli\RunLoop;
use WPCheckpoint\Jobs\InvalidTransition;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\JobRepository;
use WPCheckpoint\Jobs\PutBack;
use WPCheckpoint\Jobs\PutBackEvidence;
use WPCheckpoint\Jobs\QuestionText;
use WPCheckpoint\Jobs\Residue;
use WPCheckpoint\Jobs\RestoreJob;
use WPCheckpoint\Jobs\SwapStep;
use WPCheckpoint\Jobs\TickResult;
use WPCheckpoint\Plugin;
use WPCheckpoint\Restore\SwapPlan;
use WPCheckpoint\Support\Deleter;
use WPCheckpoint\Support\Schema;
use WPCheckpoint\Tests\Fixtures\Jobs\JobLog;
use WPCheckpoint\Tests\Fixtures\Restore\SwapTestCase;

/**
 * wp wpcheckpoint job put-back (JobActions::put_back(), Jobs\PutBack): a restore that is stuck while it holds the site
 * is put back from its plan, what is there and its maintenance mark, without its cursor or options. A swap half made
 * ends cancelled, one committed ends undone. What the claim writes over is kept byte for byte next to the job's log
 * (PutBackEvidence) and the claim writes only while the row still holds it. Every refusal has its control.
 */
final class PutBackTest extends SwapTestCase {

	/** @var string[] Evidence directories there before the test (the test removes the ones it made). */
	private $evidence_before = array();

	/** @var int[] Rows this test put into the jobs table by hand (removed at its end). */
	private $rows = array();

	public function set_up(): void {
		parent::set_up();
		$this->evidence_before = array_column( Residue::scan_evidence( Plugin::instance()->directories()->base() ), 'path' );
	}

	public function tear_down(): void {
		global $wpdb;
		$base = Plugin::instance()->directories()->base();
		if ( '' !== $base ) {
			foreach ( Residue::scan_evidence( $base ) as $entry ) {
				if ( ! in_array( $entry['path'], $this->evidence_before, true ) ) {
					Deleter::delete_tree( $base . DIRECTORY_SEPARATOR . 'logs', $entry['path'] );
				}
			}
		}
		foreach ( $this->rows as $id ) {
			$wpdb->delete( Schema::jobs_table(), array( 'id' => $id ) );
		}
		$this->rows = array();
		Plugin::instance()->job_actions()->put_back_gate( new PutBack( Plugin::instance()->jobs() ) );
		Plugin::instance()->job_actions()->redo_gate( new \WPCheckpoint\Jobs\Redo( Plugin::instance()->jobs() ) );
		Plugin::instance()->job_actions()->undo_gate( new \WPCheckpoint\Jobs\Undo( Plugin::instance()->jobs() ) );
		parent::tear_down();
	}

	/**
	 * The job actions, with the put-back's checks for the test's site (its WordPress directory, its restore type).
	 *
	 * @return \WPCheckpoint\Jobs\JobActions
	 */
	private function actions() {
		$actions = Plugin::instance()->job_actions();
		$actions->put_back_gate(
			new PutBack(
				Plugin::instance()->jobs(),
				array(
					'abspath'       => $this->abspath,
					'restore_types' => array( $this->type ),
				)
			)
		);
		return $actions;
	}

	/**
	 * A restore killed between two batches of its renames: the swap half made.
	 *
	 * @return array{0: Job, 1: array<string, mixed>} The job, the site before the restore.
	 */
	private function half(): array {
		$this->swap_parts['batch'] = 1; // Every entry a batch of its own.
		$this->register_type();
		$job    = $this->at_swap();
		$before = $this->site();
		$this->killed_at( $job, 'batch_sent', 1 );
		$now = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::SITE_CHANGING, $now->site_state, 'the control: the swap half made' );
		$this->assertNotSame( $before, $this->site(), 'the control: something was renamed' );
		return array( $now, $before );
	}

	/**
	 * A restore killed right after its swap was committed.
	 *
	 * @return array{0: Job, 1: array<string, mixed>} The job, the site before the restore.
	 */
	private function committed(): array {
		$job    = $this->at_swap();
		$before = $this->site();
		$this->killed_at( $job, 'committed', 1 );
		$now = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::SITE_SWAPPED, $now->site_state, 'the control: the swap committed' );
		$this->assertSame( 'committed', $now->cursor['phase'] ?? '' );
		return array( $now, $before );
	}

	/**
	 * Its code, then the confirmed put-back.
	 *
	 * @param Job $job Job.
	 * @return array{ok: bool, message: string, confirmed: bool, code: string, lines: string[]} What the confirmed call said.
	 */
	private function claim( Job $job ): array {
		$told = $this->actions()->put_back( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] . "\n" . implode( "\n", $told['lines'] ) );
		$this->assertFalse( $told['confirmed'] );
		$sent    = array();
		$capture = static function ( $sql ) use ( &$sent ) {
			if ( is_string( $sql ) && false !== strpos( $sql, 'SHA2(CAST(cursor_json' ) ) {
				$sent[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $capture );
		try {
			$done = $this->actions()->put_back( $job->id, $told['code'] );
		} finally {
			remove_filter( 'query', $capture );
		}
		// What the claim's statement asked, condition by condition, when it did not go through.
		$this->assertTrue( $done['ok'], $done['message'] . "\n" . ( array() === $sent ? 'no claim sent' : print_r( self::conditions( (string) end( $sent ), $job->id ), true ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- test diagnostics.
		$this->assertTrue( $done['confirmed'] );
		return $done;
	}

	/**
	 * WP-CLI ticks to the end, with the message of the last tick (what the command prints last, RunLoop::report()).
	 *
	 * @param Job $job Job.
	 * @return array{0: Job, 1: string}
	 */
	private function run_out( Job $job ): array {
		$last = '';
		for ( $i = 0; $i < 50; $i++ ) {
			$result = $this->cli_tick( $job );
			$last   = (string) $result->message;
			$now    = Plugin::instance()->jobs()->find( $job->id );
			if ( ! in_array( $now->status, array( Job::QUEUED, Job::RUNNING ), true ) || TickResult::WAITING === $result->status ) {
				return array( $now, $last );
			}
		}
		$this->fail( 'the put-back did not end' );
	}

	/**
	 * Set columns of a job's row.
	 *
	 * @param int                  $id     Job id.
	 * @param array<string, mixed> $values Column => value.
	 */
	private function set( int $id, array $values ): void {
		global $wpdb;
		$wpdb->update( Schema::jobs_table(), $values, array( 'id' => $id ) );
		$wpdb->query( 'COMMIT' );
	}

	/**
	 * The evidence directory of the job's put-back, from its cursor.
	 *
	 * @param Job $job The job as claimed.
	 * @return string
	 */
	private function evidence( Job $job ): string {
		$relative = (string) ( $job->cursor['evidence'] ?? '' );
		$this->assertStringStartsWith( 'logs/job-' . $job->id . '-putback-', $relative );
		return Plugin::instance()->directories()->base() . '/' . $relative;
	}

	/**
	 * The job's restored copy: its tables under the staging names (TempTables), and whether its work directory is there.
	 *
	 * @param Job $job Job.
	 * @return array{tables: string[], work: bool}
	 */
	private function restored_copy( Job $job ): array {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$prefix = \WPCheckpoint\Jobs\TempTables::job_prefix( $job->storage_token, $job->id );
		$tables = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, %d) = %s', strlen( $prefix ), $prefix ) );
		clearstatcache();
		return array(
			'tables' => $tables,
			'work'   => is_dir( $this->work( $job ) ),
		);
	}

	/**
	 * The maintenance file and the self-check row are gone, and no job holds the site.
	 *
	 * @param string $why Label.
	 */
	private function assertNothingLeft( string $why ): void {
		$this->assertSame( array(), $this->maintenance_files(), $why . ': no maintenance file' );
		$this->assertSame( array(), Plugin::instance()->jobs()->holding_site(), $why . ': no job holds the site' );
	}

	public function test_a_swap_half_made_is_put_back_and_the_restore_cancelled(): void {
		list( $job, $before ) = $this->half();
		$raw                  = Plugin::instance()->jobs()->put_back_raw( $job->id );
		$half                 = $this->site();
		$this->assertNotSame( array(), $this->restored_copy( $job )['tables'], 'the control: the restored copy is there' );
		$this->assertTrue( $this->restored_copy( $job )['work'], 'the control: its work directory too' );

		$told = $this->actions()->put_back( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
		$this->assertFalse( $told['confirmed'], 'without the code nothing is done' );
		$this->assertMatchesRegularExpression( '/\A[0-9a-f]{16}\z/', $told['code'] );
		$this->assertStringContainsString( 'put-back ' . $job->id . ' --confirm=' . $told['code'], $told['message'] );
		$this->assertStringContainsString( 'the restore is cancelled', implode( "\n", $told['lines'] ) );
		$this->assertStringContainsString( 'Its restored copy is removed with it', implode( "\n", $told['lines'] ) );
		$this->assertSame( $half, $this->site(), 'nothing changed' );
		$this->assertSame( $raw, Plugin::instance()->jobs()->put_back_raw( $job->id ), 'the row as it was' );

		$wrong = $this->actions()->put_back( $job->id, str_repeat( '0', 16 ) );
		$this->assertFalse( $wrong['ok'] );
		$this->assertStringContainsString( 'does not match', $wrong['message'] );
		$this->assertSame( $raw, Plugin::instance()->jobs()->put_back_raw( $job->id ), 'a wrong code changes nothing' );

		$this->claim( $job );
		$claimed = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::QUEUED, $claimed->status );
		$this->assertSame( 'rollback', $claimed->cursor['phase'] ?? '' );
		$this->assertSame( SwapStep::PUT_BACK_REASON, $claimed->cursor['reason'] ?? '' );
		$this->assertGreaterThan( 0, $claimed->cancel_requested, 'its end is a cancel' );
		$this->assertSame( SwapStep::PUT_BACK_ENDS_CANCELLED, $claimed->cursor['ends'] ?? null, 'its end recorded by the claim' );
		$this->assertSame( $job->options, $claimed->options, 'readable options are left as they are' );
		$dir = $this->evidence( $claimed );
		$this->assertSame( $raw['cursor_json'], file_get_contents( $dir . '/cursor_json' ), 'the cursor as the row held it, byte for byte' );
		$this->assertStringContainsString( (string) $claimed->cursor['evidence'], Plugin::instance()->job_presenter()->log_tail( $claimed ), 'the log says where' );

		list( $done, $said ) = $this->run_out( $claimed );
		$this->assertSame( Job::CANCELLED, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( Job::SITE_UNTOUCHED, $done->site_state );
		$this->assertSame( SwapStep::PUT_BACK_ENDS_CANCELLED, $done->cursor['ends'] ?? null, 'its recorded end kept to the end' );
		$this->assertSame( $before, $this->site(), 'the site as it was before the restore' );
		$this->assertStringContainsString( 'put back as it was before the restore, and the restore cancelled', $done->progress_message );
		$this->assertStringContainsString( 'put back', $said, 'the command says it' );
		$this->assertNothingLeft( 'cancelled' );
		$this->assertDirectoryExists( $dir, 'what the claim wrote over stays (the cancel reclaims the work directory only)' );
		$this->assertSame(
			array(
				'tables' => array(),
				'work'   => false,
			),
			$this->restored_copy( $done ),
			'its cursor was read and is no redo\'s: the restored copy goes at the cancel'
		);
		$this->assertArrayNotHasKey( 'keep_work', $done->cursor );
	}

	public function test_a_committed_swap_is_put_back_as_an_undo_and_the_restore_ends_undone(): void {
		list( $job, $before ) = $this->committed();
		$told                 = $this->actions()->put_back( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
		$this->assertStringContainsString( 'Everything written on the site since', implode( "\n", $told['lines'] ) );
		$this->assertStringContainsString( 'kept for 7 days', implode( "\n", $told['lines'] ) );
		$this->assertTrue( $this->actions()->put_back( $job->id, $told['code'] )['ok'] );
		$claimed = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( 'reverse', $claimed->cursor['phase'] ?? '' );
		$this->assertTrue( $claimed->cursor['out'] ?? false );
		$this->assertSame( 0, $claimed->cancel_requested );
		$this->assertSame( SwapStep::PUT_BACK_ENDS_UNDONE, $claimed->cursor['ends'] ?? null, 'its end recorded by the claim' );

		list( $done ) = $this->run_out( $claimed );
		$this->assertSame( Job::UNDONE, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( SwapStep::PUT_BACK_ENDS_UNDONE, $done->cursor['ends'] ?? null, 'kept to the end' );
		$this->assertSame( $before, $this->site(), 'the site as it was before the restore' );
		$this->assertStringContainsString( 'put back as it was before the restore', $done->progress_message );
		$this->assertFalse( $done->can_retry(), 'an undone restore is not run again' );
		$this->assertNothingLeft( 'undone' );
	}

	public function test_a_committed_swap_put_back_is_swapped_back_in_by_a_redo_unless_its_options_were_reset(): void {
		foreach ( array( 'options', 'reset' ) as $case ) {
			$this->tear_down_swap();
			$this->set_up_swap();
			list( $job, $before ) = $this->committed();
			$restored             = array( 'maintenance' => false ) + $this->site();
			if ( 'reset' === $case ) {
				$this->set( $job->id, array( 'options_json' => 'not json' ) );
			}
			$this->claim( Plugin::instance()->jobs()->find( $job->id ) );
			list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
			$this->assertSame( Job::UNDONE, $done->status, $case . ': ' . $done->last_error );
			$this->assertSame( $before, $this->site(), $case );
			$actions = Plugin::instance()->job_actions();
			$actions->redo_gate( $this->redo_checks() );
			$told = $actions->redo( $job->id, '' );
			if ( 'reset' === $case ) {
				$this->assertFalse( $told['ok'], 'options reset by the put-back: refused' );
				$this->assertStringContainsString( 'were reset when it was put back', $told['message'] );
				$this->assertSame( Job::UNDONE, Plugin::instance()->jobs()->find( $job->id )->status );
				continue;
			}
			$this->assertTrue( $told['ok'], $told['message'] );
			$this->assertTrue( $actions->redo( $job->id, $told['code'] )['ok'] );
			$this->assertSame( RunLoop::EXIT_COMPLETED, $this->loop_code( Plugin::instance()->jobs()->find( $job->id ) ), $case );
			$this->assertSame( Job::COMPLETED, Plugin::instance()->jobs()->find( $job->id )->status, $case );
			$this->assertSame( $restored['files'], $this->site()['files'], $case . ': the restored site back in' );
			$this->assertSame( $restored['tables'], $this->site()['tables'], $case );
			$this->assertNothingLeft( $case );
		}
	}

	/**
	 * An undo half made: a restore run to its end, then undone (wp wpcheckpoint job undo, case "undo") or put back as a
	 * committed swap (case "put-back"), and killed once the first table was put back.
	 *
	 * @param string $case "undo" or "put-back".
	 * @return array{0: Job, 1: array<string, mixed>, 2: array<string, mixed>} The job, the site before the restore, the restored site.
	 */
	private function half_undo( string $case ): array {
		if ( 'undo' === $case ) {
			$job    = $this->at_swap();
			$before = $this->site();
			$done   = $this->cli_run( $job );
			$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
			$restored = $this->site();
			$actions  = Plugin::instance()->job_actions();
			$actions->undo_gate(
				new \WPCheckpoint\Jobs\Undo(
					Plugin::instance()->jobs(),
					array(
						'abspath'       => $this->abspath,
						'restore_types' => array( $this->type ),
					)
				)
			);
			$told = $actions->undo( $job->id, '' );
			$this->assertTrue( $told['ok'], $told['message'] );
			$this->assertTrue( $actions->undo( $job->id, $told['code'] )['ok'] );
		} else {
			list( $job, $before ) = $this->committed();
			$restored             = $this->site();
			$this->claim( Plugin::instance()->jobs()->find( $job->id ) );
		}
		$this->killed_at( Plugin::instance()->jobs()->find( $job->id ), 'table_back', 1 );
		$half = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::SITE_CHANGING, $half->site_state, $case . ': the control: half made' );
		$this->assertTrue( SwapStep::undoing( $half->cursor ), $case . ': the control: an undo\'s cursor' );
		$this->assertSame( 0, SwapStep::redo_at( $half->cursor ), $case . ': the control: no redo\'s' );
		$this->assertNotSame( $before['tables'], $this->site()['tables'], $case . ': the control: not all put back' );
		return array( $half, $before, $restored );
	}

	public function test_an_undo_half_made_and_put_back_ends_undone_as_of_now_with_its_restored_copy_kept(): void {
		foreach ( array( 'undo', 'put-back' ) as $case ) {
			$this->tear_down_swap();
			$this->set_up_swap();
			list( $job, $before, $restored ) = $this->half_undo( $case );
			$told                            = $this->actions()->put_back( $job->id, '' );
			$this->assertTrue( $told['ok'], $case . ': ' . $told['message'] );
			$this->assertStringContainsString( 'The undo (or an earlier put-back of the restore) was not complete', implode( "\n", $told['lines'] ), $case );
			$this->assertStringContainsString( 'the restore ends undone', implode( "\n", $told['lines'] ), $case );
			$this->assertStringContainsString( 'kept for 7 days', implode( "\n", $told['lines'] ), $case );
			// The code binds how it ends: the row's cursor made no undo's, the code given is refused and nothing changes.
			$raw   = Plugin::instance()->jobs()->put_back_raw( $job->id );
			$other = $job->cursor;
			unset( $other['out'] );
			$this->set( $job->id, array( 'cursor_json' => wp_json_encode( $other ) ) );
			$again = $this->actions()->put_back( $job->id, '' );
			$this->assertTrue( $again['ok'], $case . ': ' . $again['message'] );
			$this->assertStringContainsString( 'the restore is cancelled', implode( "\n", $again['lines'] ), $case . ': the control: no undo\'s now' );
			$this->assertNotSame( $told['code'], $again['code'], $case );
			$wrong = $this->actions()->put_back( $job->id, $told['code'] );
			$this->assertFalse( $wrong['ok'], $case );
			$this->assertStringContainsString( 'does not match', $wrong['message'], $case );
			$this->set( $job->id, array( 'cursor_json' => $raw['cursor_json'] ) );
			$this->assertSame( $raw, Plugin::instance()->jobs()->put_back_raw( $job->id ), $case . ': the row as it was' );
			$start = time();
			$this->claim( $job );
			$claimed = Plugin::instance()->jobs()->find( $job->id );
			$this->assertSame( SwapStep::PUT_BACK_REASON, $claimed->cursor['reason'] ?? '', $case );
			$this->assertSame( 'reverse', $claimed->cursor['phase'] ?? '', $case . ': reversed as the undo (job status says so)' );
			$this->assertTrue( $claimed->cursor['out'] ?? false, $case );
			$this->assertSame( 0, $claimed->cancel_requested, $case . ': no cancel recorded: it ends undone' );

			$lines = array();
			$this->assertSame( RunLoop::EXIT_COMPLETED, $this->loop_code( $claimed, $lines ), $case . ': ' . implode( "\n", $lines ) );
			$done = Plugin::instance()->jobs()->find( $job->id );
			$this->assertSame( Job::UNDONE, $done->status, $case . ': not cancelled: ' . $done->last_error . ' ' . $done->progress_message );
			$this->assertGreaterThanOrEqual( $start, $done->finished_at, $case . ': undone as of now' );
			$this->assertSame( 0, $done->work_expired_at, $case );
			$this->assertStringContainsString( 'The restored copy is kept for 7 days', $done->progress_message, $case );
			$this->assertSame( $before, $this->site(), $case . ': the site as it was before the restore' );
			$this->assertNothingLeft( $case );
			$kept = $this->restored_copy( $done );
			$this->assertNotSame( array(), $kept['tables'], $case . ': its restored copy kept' );
			$this->assertTrue( $kept['work'], $case );
			// Kept whole: swapped back in by a redo.
			$actions = Plugin::instance()->job_actions();
			$actions->redo_gate( $this->redo_checks() );
			$redo = $actions->redo( $job->id, '' );
			$this->assertTrue( $redo['ok'], $case . ': ' . $redo['message'] );
			$this->assertTrue( $actions->redo( $job->id, $redo['code'] )['ok'], $case );
			$this->assertSame( RunLoop::EXIT_COMPLETED, $this->loop_code( Plugin::instance()->jobs()->find( $job->id ) ), $case );
			$this->assertSame( $restored['files'], $this->site()['files'], $case . ': the restored site back in' );
			$this->assertSame( $restored['tables'], $this->site()['tables'], $case );
			$this->assertNothingLeft( $case . ': redone' );
		}
	}

	public function test_a_put_back_of_a_swap_half_made_stuck_itself_is_put_back_again_and_still_cancelled(): void {
		list( $job, $before ) = $this->half();
		$this->claim( $job );
		$this->killed_at( Plugin::instance()->jobs()->find( $job->id ), 'table_back', 1 );
		$stuck = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::SITE_CHANGING, $stuck->site_state, 'the control: the put-back half made' );
		$this->assertFalse( SwapStep::undoing( $stuck->cursor ), 'no undo\'s: the swap it put back was never made' );
		$told = $this->actions()->put_back( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
		$this->assertStringContainsString( 'Its restored copy is removed with it', implode( "\n", $told['lines'] ) );
		$this->claim( $stuck );
		list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::CANCELLED, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( $before, $this->site() );
		$this->assertNothingLeft( 'cancelled' );
	}

	/**
	 * The job made managed by another installation, and this site's job actions to take it over with.
	 *
	 * @param Job $job Job.
	 * @return array{0: \WPCheckpoint\Jobs\JobActions, 1: array{job: Job, assessment: array<string, mixed>}, 2: string} The actions, what they see, the rebind code.
	 */
	private function held_elsewhere( Job $job ): array {
		$this->set( $job->id, array( 'held_by' => 'ffffffffffff' ) );
		$here = new \WPCheckpoint\Jobs\JobActions(
			Plugin::instance()->jobs(),
			Plugin::instance()->runner(),
			new \WPCheckpoint\Jobs\Loopback( false ),
			new \WPCheckpoint\Jobs\HeldSite(
				array(
					'abspath'   => $this->abspath,
					'site_dirs' => function (): array {
						return $this->dirs;
					},
				)
			)
		);
		$held = $here->held_elsewhere( $job->id );
		$this->assertNotNull( $held );
		$this->assertSame( \WPCheckpoint\Jobs\HeldSite::SITE, $held['assessment']['branch'], $held['assessment']['why'] );
		return array( $here, $held, \WPCheckpoint\Jobs\HeldSite::code( \WPCheckpoint\Jobs\HeldSite::REBIND, $held['job'], '' ) );
	}

	public function test_a_put_back_taken_over_from_another_installation_refuses_then_continue_and_finishes_as_a_put_back(): void {
		list( $job, $before ) = $this->half();
		$this->claim( $job );
		$this->killed_at( Plugin::instance()->jobs()->find( $job->id ), 'table_back', 1 );
		$stuck = Plugin::instance()->jobs()->find( $job->id );
		$this->assertTrue( SwapStep::putting_back( $stuck->cursor ), 'the control: a put-back under way' );
		$this->assertSame( Job::SITE_CHANGING, $stuck->site_state, 'the control: half put back' );
		list( $here, $held, $code ) = $this->held_elsewhere( $stuck );
		$this->assertSame( '', $held['assessment']['direction'], 'the control: no direction the take-over reads as recorded' );
		$said = implode( "\n", \WPCheckpoint\Jobs\JobPresenter::held_lines( $held['job'], $held['assessment'] ) );
		$this->assertStringContainsString( '--then=rollback', $said, 'what the operator is told: ' . $said );
		$this->assertStringNotContainsString( '--then=continue', $said, $said );
		$this->assertStringContainsString( 'being put back', $said, $said );
		$raw = Plugin::instance()->jobs()->put_back_raw( $job->id );
		$no  = $here->rebind( $job->id, $code, 'continue' );
		$this->assertFalse( $no['ok'], '--then=continue is refused for a put-back' );
		$this->assertStringContainsString( 'being put back', $no['message'] );
		$this->assertSame( $raw, Plugin::instance()->jobs()->put_back_raw( $job->id ), 'nothing changed' );
		$this->assertFalse( Plugin::instance()->jobs()->manages( Plugin::instance()->jobs()->find( $job->id ) ), 'not taken over' );
		$yes = $here->rebind( $job->id, $code, 'rollback' );
		$this->assertTrue( $yes['ok'], $yes['message'] );
		list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::CANCELLED, $done->status, 'it ends as its put-back does: ' . $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( $before, $this->site() );
		$this->assertNothingLeft( 'put back' );
	}

	public function test_a_put_back_asking_about_its_carry_back_is_taken_over_with_then_continue_and_ends_undone(): void {
		list( $job, , $before ) = $this->asked();
		$this->assertTrue( SwapStep::putting_back( $job->cursor ), 'the control: a put-back' );
		$this->assertTrue( $job->cursor['out'] ?? false, 'the control: one that ends undone' );
		list( $here, $held, $code ) = $this->held_elsewhere( $job );
		$this->assertSame( '', $held['assessment']['direction'], 'the control: no direction the take-over reads as recorded' );
		$said = implode( "\n", \WPCheckpoint\Jobs\JobPresenter::held_lines( $held['job'], $held['assessment'] ) );
		$this->assertStringContainsString( '--then=continue', $said, $said );
		$this->assertStringContainsString( 'the restore ends undone', $said, $said );
		$this->assertStringNotContainsString( '--then=rollback', $said, 'not offered: a take-over takes a rollback only while the site is changing: ' . $said );
		$yes = $here->rebind( $job->id, $code, 'continue' );
		$this->assertTrue( $yes['ok'], $yes['message'] );
		$this->assertTrue( Plugin::instance()->jobs()->manages( Plugin::instance()->jobs()->find( $job->id ) ), 'taken over' );
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => SwapStep::PUT_BACK ) );
		list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( $before, $this->site() );
		$this->assertNothingLeft( 'answered' );
	}

	public function test_a_swap_half_made_and_not_put_back_is_taken_over_with_then_continue_as_before(): void {
		list( $job, $before ) = $this->half();
		$this->assertFalse( SwapStep::putting_back( $job->cursor ), 'the control: no put-back' );
		list( $here, $held, $code ) = $this->held_elsewhere( $job );
		$this->assertSame( '', $held['assessment']['direction'] );
		$this->assertStringContainsString( '--then=continue', implode( "\n", \WPCheckpoint\Jobs\JobPresenter::held_lines( $held['job'], $held['assessment'] ) ) );
		$this->assertStringContainsString( '--then=rollback', implode( "\n", \WPCheckpoint\Jobs\JobPresenter::held_lines( $held['job'], $held['assessment'] ) ), 'a swap half made: a rollback is offered' );
		$yes = $here->rebind( $job->id, $code, 'continue' );
		$this->assertTrue( $yes['ok'], $yes['message'] );
		$this->assertSame( 0, Plugin::instance()->jobs()->find( $job->id )->cancel_requested );
		$this->assertTrue( Plugin::instance()->jobs()->manages( Plugin::instance()->jobs()->find( $job->id ) ), 'taken over' );
		$done = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::FAILED, $done->status, 'rolled back as after any interruption: ' . $done->last_error );
		$this->assertSame( $before, $this->site() );
		$this->assertNothingLeft( 'rolled back' );
	}

	public function test_a_put_back_that_ends_cancelled_still_does_after_its_tries_ran_out_and_a_retry(): void {
		list( $job, $before ) = $this->half();
		$this->claim( $job );
		// Put back and recorded untouched, its maintenance file cannot be taken down until the tries run out.
		$fail  = true;
		$tries = 0;
		$this->retype(
			$job,
			array(
				'remove' => static function ( \WPCheckpoint\Restore\Maintenance $file, callable $confirm ) use ( &$fail, &$tries ): bool {
					++$tries;
					return $fail ? false : $file->remove( $confirm );
				},
			)
		);
		for ( $i = 0; $i <= \WPCheckpoint\Jobs\Runner::MAX_RETRIES; $i++ ) {
			$this->cli_tick( Plugin::instance()->jobs()->find( $job->id ) );
		}
		$failed = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::FAILED, $failed->status, 'the control: the tries ran out' );
		$this->assertGreaterThan( \WPCheckpoint\Jobs\Runner::MAX_RETRIES, $tries, 'the control: the file was tried each time' );
		$this->assertSame( Job::SITE_UNTOUCHED, $failed->site_state, 'the control: the site was put back first' );
		$this->assertSame( 'reverted', $failed->cursor['phase'] ?? '' );
		$this->assertTrue( SwapStep::putting_back( $failed->cursor ) );
		$this->assertSame( SwapStep::PUT_BACK_ENDS_CANCELLED, $failed->cursor['ends'] ?? null, 'its end as the claim recorded it, kept to here' );
		// Retried: the file comes down now, and the put-back ends as it would have.
		// Each run's end, retried after each failure (up to three): one run, cancelled.
		$fail  = false;
		$ended = array();
		for ( $round = 1; $round <= 3; $round++ ) {
			Plugin::instance()->job_actions()->retry( $job->id );
			$this->assertSame( Job::QUEUED, Plugin::instance()->jobs()->find( $job->id )->status, 'round ' . $round . ': retried' );
			$this->assertSame( 0, Plugin::instance()->jobs()->find( $job->id )->cancel_requested, 'round ' . $round . ': the control: the retry cleared the cancel request' );
			list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
			$ended[]      = $done->status . ( Job::FAILED === $done->status ? ': ' . $done->last_error : '' );
			if ( Job::FAILED !== $done->status ) {
				break;
			}
		}
		$this->assertSame( array( Job::CANCELLED ), $ended, 'it ends as its put-back does, at the first run after the retry' );
		$this->assertSame( $before, $this->site() );
		$this->assertNothingLeft( 'cancelled' );
	}

	public function test_a_put_back_taken_over_from_another_storage_directory_refuses_keep_at_its_question_and_says_put_back(): void {
		list( $job ) = $this->asked();
		$shown       = static function ( Job $job ): string {
			return implode( "\n", array_column( QuestionText::for_job( $job, Plugin::instance()->directories(), 'strval' ), 'text' ) );
		};
		$this->assertStringContainsString( 'could not carry WP Checkpoint\'s own settings back', $shown( $job ), 'the control: the question is read' );
		$this->assertStringNotContainsString( 'Here only "put back" can be answered', $shown( $job ), 'the control: keep can be answered from its own storage directory' );
		// Managed by another installation, from another storage directory: neither answer is offered from here.
		list( $here ) = $this->held_elsewhere( $job );
		$this->set( $job->id, array( 'storage_path' => $this->sandbox . '/another-storage-directory' ) );
		try {
			$away = Plugin::instance()->jobs()->find( $job->id );
			$this->assertFalse( Plugin::instance()->jobs()->manages( $away ), 'the control: managed elsewhere' );
			$this->assertStringContainsString( 'managed by another installation of WP Checkpoint: it is answered there, or taken over here first with wp wpcheckpoint job rebind ' . $job->id, $shown( $away ) );
			$this->assertStringNotContainsString( 'Here only "put back" can be answered', $shown( $away ), 'no answer offered that is not taken' );
			try {
				Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => RestoreJob::KEEP ) );
				$this->fail( 'keep is refused while it is managed elsewhere' );
			} catch ( \WPCheckpoint\Jobs\PutBackNotKept $e ) {
				$this->assertStringContainsString( 'managed by another installation', $e->getMessage() );
			}
			// Taken over here: what the put-back wrote over is kept in that other storage directory.
			$code = \WPCheckpoint\Jobs\HeldSite::code( \WPCheckpoint\Jobs\HeldSite::REBIND, $away, '' );
			$this->assertTrue( $here->rebind( $job->id, $code, 'continue' )['ok'] );
			$this->refused_keep_from_elsewhere( $job, $shown );
		} finally {
			$this->set( $job->id, array( 'storage_path' => $job->storage_path ) ); // Its own again, for the cleanup at the end.
		}
	}

	/**
	 * The put-back's question, its files in another storage directory: keep refused with why, put back answered.
	 *
	 * @param Job      $job   The job as asked, from its own storage directory.
	 * @param callable $shown What its question says.
	 */
	private function refused_keep_from_elsewhere( Job $job, callable $shown ): void {
		$moved = Plugin::instance()->jobs()->find( $job->id );
		$this->assertTrue( Plugin::instance()->jobs()->manages( $moved ), 'the control: managed here' );
		$this->assertSame( '', Plugin::instance()->jobs()->files_base( $moved ), 'the control: its files are not here' );
		$this->assertStringContainsString( 'Here only "put back" can be answered', $shown( $moved ), 'the question says it before anything is chosen' );
		$raw = Plugin::instance()->jobs()->put_back_raw( $job->id );
		try {
			Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => RestoreJob::KEEP ) );
			$this->fail( 'keep is refused' );
		} catch ( \WPCheckpoint\Jobs\PutBackNotKept $e ) {
			$this->assertStringContainsString( 'kept in another storage directory', $e->getMessage() );
			$this->assertStringContainsString( 'Only put back ("put_back") can be answered here', $e->getMessage() );
		}
		$this->assertSame( $raw, Plugin::instance()->jobs()->put_back_raw( $job->id ), 'nothing answered, nothing changed' );
		// From the page (REST): the same reason, with no host or path of the site in it.
		wp_set_current_user( self::$admin_id );
		$request = new \WP_REST_Request( 'POST', '/wp-checkpoint/v1/jobs/' . $job->id . '/answer' );
		$request->set_param( 'answers', array( SwapStep::CARRY_QUESTION => RestoreJob::KEEP ) );
		$response = rest_do_request( $request );
		$said     = (string) ( $response->get_data()['message'] ?? '' );
		$this->assertSame( 409, $response->get_status(), $said );
		$this->assertStringContainsString( 'kept in another storage directory', $said, 'the reason is said' );
		$this->assertStringNotContainsString( (string) wp_parse_url( home_url(), PHP_URL_HOST ), $said, 'no host' );
		$this->assertStringNotContainsString( ABSPATH, $said, 'no path' );
		$this->assertStringNotContainsString( $moved->storage_path, $said, 'no storage path' );
		$this->assertSame( $raw, Plugin::instance()->jobs()->put_back_raw( $job->id ), 'nothing changed from the page either' );
		$this->assertSame( SwapStep::CARRY_QUESTION, Plugin::instance()->jobs()->find( $job->id )->questions[0]['id'] ?? '', 'the question stands' );
		$answered = Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => SwapStep::PUT_BACK ) );
		$this->assertSame( SwapStep::PUT_BACK, $answered->options['answers'][ SwapStep::CARRY_QUESTION ] ?? null, 'put back is answered' );
	}

	public function test_with_its_cursor_and_options_unreadable_a_restore_is_put_back_all_the_same(): void {
		foreach ( array( 'half', 'committed' ) as $case ) {
			$this->tear_down_swap();
			$this->set_up_swap();
			list( $job, $before ) = 'half' === $case ? $this->half() : $this->committed();
			$cursor               = "{\"phase\":\"rena\x00 damaged " . $case;
			$options              = 'not json { ' . $case;
			$this->set(
				$job->id,
				array(
					'cursor_json'  => $cursor,
					'options_json' => $options,
				)
			);
			$read = Plugin::instance()->jobs()->find( $job->id );
			$this->assertEqualsCanonicalizing( array( 'cursor_json', 'options_json' ), $read->unreadable_columns, $case . ': the control: neither can be read' );

			$this->claim( $read );
			$claimed = Plugin::instance()->jobs()->find( $job->id );
			$this->assertSame( array(), $claimed->unreadable_columns, $case );
			$dir = $this->evidence( $claimed );
			$this->assertSame( $cursor, file_get_contents( $dir . '/cursor_json' ), $case . ': the cursor kept byte for byte' );
			$this->assertSame( $options, file_get_contents( $dir . '/options_json' ), $case . ': the options kept byte for byte' );
			$this->assertSame( array( JobRepository::OPTIONS_RESET ), array_keys( $claimed->options ), $case . ': the options reset, and it says so' );
			$this->assertStringContainsString( 'options reset', Plugin::instance()->job_presenter()->log_tail( $claimed ), $case );

			list( $done ) = $this->run_out( $claimed );
			$this->assertSame( 'half' === $case ? Job::CANCELLED : Job::UNDONE, $done->status, $case . ': ' . $done->last_error . ' ' . $done->progress_message );
			$this->assertSame( $before, $this->site(), $case . ': the site as it was before the restore' );
			$this->assertNothingLeft( $case );
		}
	}

	public function test_a_swap_half_made_whose_cursor_cannot_be_read_is_cancelled_with_its_restored_copy_kept_for_7_days(): void {
		list( $job, $before ) = $this->half();
		$this->set( $job->id, array( 'cursor_json' => '{"phase":"dirs","undone_at":' ) ); // Cut short: a redo's, or not.
		$read = Plugin::instance()->jobs()->find( $job->id );
		$this->assertContains( 'cursor_json', $read->unreadable_columns, 'the control: it cannot be read' );
		$told = $this->actions()->put_back( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
		$this->assertStringContainsString( 'whether it was a redo cannot be told: its restored copy is kept for 7 days, then removed', implode( "\n", $told['lines'] ) );
		$this->claim( $read );
		$claimed = Plugin::instance()->jobs()->find( $job->id );
		$this->assertTrue( $claimed->cursor['keep_work'] ?? false );
		$this->assertGreaterThan( 0, $claimed->cancel_requested, 'it ends cancelled' );
		// Killed once it is put back: the next run ends it the same (the cursor carries what to keep).
		$this->killed_at( $claimed, 'restored' );
		list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::CANCELLED, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertTrue( SwapStep::keeps_work( $done ) );
		$this->assertStringContainsString( 'Whether it was a redo could not be told: its restored copy is kept 7 days', $done->progress_message );
		$this->assertSame( $before, $this->site() );
		$this->assertNothingLeft( 'cancelled' );
		$kept = $this->restored_copy( $done );
		$this->assertNotSame( array(), $kept['tables'], 'its restored copy kept' );
		$this->assertTrue( $kept['work'] );
		$this->assertContains(
			array(
				'id'    => $job->id,
				'until' => $done->finished_at + JobRepository::WORK_RETENTION_SECONDS,
				'how'   => 'kept',
			),
			\WPCheckpoint\Support\Uninstaller::holding()['undo'],
			'an uninstall keeps it too'
		);
		// Not an orphan to the residue rules while it is kept.
		Plugin::instance()->jobs()->reap();
		$this->assertSame( $kept, $this->restored_copy( $done ), 'kept through a reap' );
		Plugin::instance()->jobs()->expire_work();
		$this->assertSame( $kept, $this->restored_copy( $done ), 'and through the expiry, before its time' );
		// Its time over: reclaimed as a failed job's work.
		$this->set( $job->id, array( 'finished_at' => time() - JobRepository::WORK_RETENTION_SECONDS - 60 ) );
		Plugin::instance()->jobs()->expire_work();
		$gone = Plugin::instance()->jobs()->find( $job->id );
		$this->assertGreaterThan( 0, $gone->work_expired_at );
		$this->assertSame(
			array(
				'tables' => array(),
				'work'   => false,
			),
			$this->restored_copy( $gone )
		);
	}

	public function test_a_put_back_that_keeps_its_restored_copy_keeps_it_through_a_cancel_and_an_uninstall_before_its_end(): void {
		list( $job ) = $this->half();
		$this->set( $job->id, array( 'cursor_json' => '{"phase":"dirs","undone_at":' ) );
		$this->claim( Plugin::instance()->jobs()->find( $job->id ) );
		// Put back, recorded untouched, and stopped before its end (its maintenance file not down yet).
		$this->killed_at( Plugin::instance()->jobs()->find( $job->id ), 'reverted' );
		$stopped = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( 'reverted', $stopped->cursor['phase'] ?? '', 'the control: stopped where meant' );
		$this->assertSame( Job::SITE_UNTOUCHED, $stopped->site_state );
		$this->assertTrue( $stopped->cursor['keep_work'] ?? false );
		$this->assertNotSame( array(), $this->maintenance_files(), 'the control: its maintenance file still up' );
		$kept = $this->restored_copy( $stopped );
		$this->assertNotSame( array(), $kept['tables'], 'the control: the restored copy is there' );
		// An uninstall now keeps it, though the job has not ended.
		$this->assertSame( 'kept', array_column( \WPCheckpoint\Support\Uninstaller::holding()['undo'], 'how', 'id' )[ $job->id ] ?? '' );
		// A cancel taken with the lock: the job cancelled, its restored copy left as the put-back's own end leaves it.
		$out = Plugin::instance()->job_actions()->cancel( $job->id );
		$this->assertSame( 'cleaned', $out['reason'], 'the control: the cancel took the job and ran the cleanup' );
		$done = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::CANCELLED, $done->status );
		$this->assertTrue( SwapStep::keeps_work( $done ) );
		$this->assertSame( $kept, $this->restored_copy( $done ), 'kept through the cancel\'s cleanup' );
		$this->assertSame( array(), $this->maintenance_files(), 'the steps\' cleanup ran: its maintenance file taken down' );
		// Its time over: reclaimed.
		$this->set( $job->id, array( 'finished_at' => time() - JobRepository::WORK_RETENTION_SECONDS - 60 ) );
		Plugin::instance()->jobs()->expire_work();
		$this->assertSame( array(), $this->restored_copy( Plugin::instance()->jobs()->find( $job->id ) )['tables'] );
	}

	public function test_a_row_changed_between_the_read_and_the_claim_is_not_written_over(): void {
		global $wpdb;
		$table = Schema::jobs_table();
		foreach ( array( 'cursor', 'lock' ) as $case ) {
			$this->tear_down_swap();
			$this->set_up_swap();
			list( $job, $before ) = $this->half();
			$raw                  = Plugin::instance()->jobs()->put_back_raw( $job->id );
			$told                 = $this->actions()->put_back( $job->id, '' );
			$this->assertTrue( $told['ok'], $case . ': ' . $told['message'] );
			$changed = false;
			$change  = function ( $sql ) use ( &$changed, $job, $case, $table, $wpdb ) {
				if ( ! $changed && is_string( $sql ) && 0 === strpos( $sql, 'UPDATE ' . $table . ' SET status = ' ) && false !== strpos( $sql, 'SHA2(CAST(cursor_json' ) ) {
					$changed = true; // Right before the claim is sent: another writer meanwhile (a run's checkpoint, or a run taking the lock).
					if ( 'cursor' === $case ) {
						$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET cursor_json = %s WHERE id = %d", '{"phase":"rename","changed":1}', $job->id ) );
					} else {
						$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET lock_token = 'another-run', locked_until = %d WHERE id = %d", time() + 60, $job->id ) );
					}
				}
				return $sql;
			};
			add_filter( 'query', $change );
			try {
				$claimed = $this->actions()->put_back( $job->id, $told['code'] );
			} finally {
				remove_filter( 'query', $change );
			}
			$this->assertTrue( $changed, $case . ': the control: the row was changed right before the claim' );
			$this->assertFalse( $claimed['ok'], $case );
			$this->assertStringContainsString( 'changed meanwhile, or a run holds it; nothing was changed', $claimed['message'], $case );
			$now = Plugin::instance()->jobs()->find( $job->id );
			if ( 'cursor' === $case ) {
				$this->assertSame( '{"phase":"rename","changed":1}', Plugin::instance()->jobs()->put_back_raw( $job->id )['cursor_json'], 'the change stays, not written over' );
			} else {
				$this->assertSame( 'another-run', $now->lock_token, 'the run keeps the job' );
			}
			$this->assertSame( Job::SITE_CHANGING, $now->site_state, $case );
			$this->assertNotSame( SwapStep::PUT_BACK_REASON, $now->cursor['reason'] ?? '', $case . ': not claimed' );
			// The control: once the other writer is done, the same job is put back.
			$this->set(
				$job->id,
				array(
					'cursor_json'  => $raw['cursor_json'],
					'lock_token'   => $raw['lock_token'],
					'locked_until' => $raw['locked_until'],
				)
			);
			$this->claim( Plugin::instance()->jobs()->find( $job->id ) );
			list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
			$this->assertSame( Job::CANCELLED, $done->status, $case );
			$this->assertSame( $before, $this->site(), $case );
		}
	}

	public function test_a_plan_that_cannot_be_read_is_refused_with_what_can_be_read_and_the_job_keeps_the_site(): void {
		global $wpdb;
		list( $job ) = $this->half();
		$raw         = Plugin::instance()->jobs()->put_back_raw( $job->id );
		$plan        = $wpdb->base_prefix . SwapPlan::TABLE;
		$complete    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$plan} WHERE job_id = %d AND kind = %s", $job->id, SwapPlan::COMPLETE ), ARRAY_A );
		$this->assertIsArray( $complete, 'the control: the plan was complete' );
		$wpdb->delete( $plan, array( 'id' => $complete['id'] ) );
		$wpdb->query( 'COMMIT' );
		try {
			$told = $this->actions()->put_back( $job->id, '' );
			$this->assertFalse( $told['ok'] );
			$this->assertStringContainsString( 'inconsistent state and needs a person', $told['message'] );
			$lines = implode( "\n", $told['lines'] );
			$this->assertStringContainsString( 'not marked complete', $lines, 'the plan rows, by attempt' );
			$this->assertMatchesRegularExpression( '/wcpold[0-9a-f]{6}_' . $job->id . '_\w+: moved aside by the swap/', $lines, 'the job\'s tables, what each is' );
			$this->assertStringContainsString( 'a table is there under this name', $lines, 'which live names are there' );
			$this->assertSame( $raw, Plugin::instance()->jobs()->put_back_raw( $job->id ), 'nothing changed' );
			$this->assertSame( array( $job->id ), Plugin::instance()->jobs()->holding_site(), 'it keeps holding the site' );
		} finally {
			$wpdb->insert( $plan, $complete );
			$wpdb->query( 'COMMIT' );
		}
		$this->assertTrue( $this->actions()->put_back( $job->id, '' )['ok'], 'the control: with the plan whole it goes' );
	}

	public function test_put_back_is_refused_with_the_reason_while_something_is_in_the_way(): void {
		global $wpdb;
		list( $job ) = $this->half();
		$this->assertTrue( $this->actions()->put_back( $job->id, '' )['ok'], 'the control' );

		$this->set( $job->id, array( 'held_by' => 'aaaaaaaaaaaa' ) );
		$this->assertStringContainsString( 'managed by another installation', $this->actions()->put_back( $job->id, '' )['message'] );
		$this->set( $job->id, array( 'held_by' => '' ) );

		$this->set(
			$job->id,
			array(
				'lock_token'   => 'a-run',
				'locked_until' => time() + 60,
			)
		);
		$this->assertStringContainsString( 'A run holds restore job', $this->actions()->put_back( $job->id, '' )['message'] );
		$this->set(
			$job->id,
			array(
				'lock_token'   => '',
				'locked_until' => 0,
			)
		);

		$wpdb->insert(
			Schema::jobs_table(),
			array(
				'type'          => $this->type,
				'status'        => Job::FAILED,
				'site_state'    => Job::SITE_CHANGING,
				'storage_token' => $job->storage_token,
				'storage_path'  => $job->storage_path,
				'created_at'    => time(),
			)
		);
		$wpdb->query( 'COMMIT' );
		$this->rows[] = (int) $wpdb->insert_id;
		$this->assertStringContainsString( 'holds the site too', $this->actions()->put_back( $job->id, '' )['message'] );
		$wpdb->delete( Schema::jobs_table(), array( 'id' => array_pop( $this->rows ) ) );
		$wpdb->query( 'COMMIT' );

		$this->assertTrue( $this->actions()->put_back( $job->id, '' )['ok'], 'the control: nothing in the way' );
	}

	/**
	 * A put-back of a committed swap whose carry back fails (not for a moment), claimed and run until it asks.
	 *
	 * @param array<string, string> $left Answers to leave in the options before the claim (question => answer).
	 * @return array{0: Job, 1: array<string, mixed>, 2: array<string, mixed>} The job as asked, the row before the claim, the site before the restore.
	 */
	private function asked( array $left = array() ): array {
		list( $job, $before ) = $this->committed();
		if ( array() !== $left ) {
			// Answers left in the options from an asking before the put-back, given to that asking.
			$options                                               = $job->options;
			$options['answers']                                    = $left;
			$options[ \WPCheckpoint\Jobs\JobRepository::ANSWERED ] = array_fill_keys( array_keys( $left ), 'another asking' );
			$this->set( $job->id, array( 'options_json' => wp_json_encode( $options ) ) );
			$job = Plugin::instance()->jobs()->find( $job->id );
		}
		$raw                  = Plugin::instance()->jobs()->put_back_raw( $job->id );
		$thrown               = false;
		$this->swap_parts['at'] = function ( string $point ) use ( &$thrown ): void {
			$this->seams[] = $point;
			if ( 'carry_back_locked' === $point && ! $thrown ) {
				$thrown = true;
				throw new \RuntimeException( 'Table is marked as crashed and should be repaired' );
			}
		};
		$this->retype( $job );
		$this->claim( $job );
		$asked = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::PAUSED, $asked->status, $asked->last_error . ' ' . $asked->progress_message );
		$this->assertSame( SwapStep::CARRY_QUESTION, $asked->questions[0]['id'] ?? '' );
		$this->assertSame( array( SwapStep::PUT_BACK, RestoreJob::KEEP ), $asked->questions[0]['choices'] ?? null, 'no default' );
		$this->assertSame( Job::SITE_SWAPPED, $asked->site_state, 'nothing was put back' );
		$this->assertTrue( $thrown, 'the control: the carry back failed' );
		return array( $asked, $raw, $before );
	}

	public function test_a_put_backs_question_is_seen_waits_with_no_deadline_and_keep_puts_the_job_back_as_it_was(): void {
		list( $job, $raw ) = $this->asked();
		// Seen in job status and on the page.
		$status = JobCommand::status_layout( Plugin::instance()->job_presenter()->present( $job ), 'json' );
		$this->assertStringContainsString( SwapStep::CARRY_QUESTION, (string) wp_json_encode( $status['rows'] ), 'job status shows the question' );
		$text = QuestionText::for_job( $job, Plugin::instance()->directories(), 'strval' );
		$this->assertStringContainsString( 'could not carry WP Checkpoint\'s own settings back', $text[0]['text'], 'the page says it' );
		$this->assertStringNotContainsString( 'deadline', strtolower( $text[0]['text'] ), 'no deadline is named' );

		// Long unanswered: nothing gives it up or answers it.
		$this->set(
			$job->id,
			array(
				'committed_at' => time() - 30 * 86400,
				'updated_at'   => time() - 30 * 86400,
				'progress_at'  => time() - 30 * 86400,
			)
		);
		Plugin::instance()->jobs()->reap();
		$still = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::PAUSED, $still->status, 'not given up' );
		$this->assertTrue( $still->awaiting_answer(), 'not answered' );
		$this->assertSame( array(), (array) ( $still->options['answers'] ?? array() ) );
		// Nor does a driver: a job that waits for an answer is not run (the step's own lack of a deadline is tested by
		// answering late, in the test after this one).
		$this->retype( $still );
		$again = $this->cli_run( $still );
		$this->assertSame( Job::PAUSED, $again->status, 'still asked after the wait' );
		$this->assertSame( SwapStep::CARRY_QUESTION, $again->questions[0]['id'] ?? '' );
		$this->assertSame( Job::SITE_SWAPPED, $again->site_state );

		// Managed by another installation (taken over meanwhile): not given up from here.
		$this->set( $job->id, array( 'held_by' => 'aaaaaaaaaaaa' ) );
		try {
			Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => RestoreJob::KEEP ) );
			$this->fail( 'a job managed elsewhere is not given up from here' );
		} catch ( \WPCheckpoint\Jobs\PutBackNotKept $e ) {
			$this->assertStringContainsString( 'managed by another installation', $e->getMessage() );
		}
		$this->set( $job->id, array( 'held_by' => '' ) );

		// The record of another put-back than the one answered (a later claim meanwhile): not used.
		$answered = Plugin::instance()->jobs()->find( $job->id );
		$later    = array( 'evidence' => 'logs/job-' . $job->id . '-putback-20990101000000-0000abcd' ) + $answered->cursor;
		$this->set( $job->id, array( 'cursor_json' => wp_json_encode( $later ) ) );
		try {
			Plugin::instance()->jobs()->give_up_put_back( $answered );
			$this->fail( 'an answer to an earlier put-back does not give up a later one' );
		} catch ( \WPCheckpoint\Jobs\StaleJob $e ) {
			$this->assertStringContainsString( 'changed while it was being answered', $e->getMessage() );
		}
		$this->set( $job->id, array( 'cursor_json' => wp_json_encode( $answered->cursor ) ) );

		// A record that was changed is refused, the question kept.
		$file  = $this->evidence( $still ) . '/cursor_json';
		$bytes = (string) file_get_contents( $file );
		file_put_contents( $file, $bytes . ' ' );
		try {
			Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => RestoreJob::KEEP ) );
			$this->fail( 'a changed record is not used' );
		} catch ( \WPCheckpoint\Jobs\PutBackNotKept $e ) {
			$this->assertStringContainsString( 'cannot be read back', $e->getMessage() );
		}
		$this->assertTrue( Plugin::instance()->jobs()->find( $job->id )->awaiting_answer(), 'still asked' );
		file_put_contents( $file, $bytes );

		// From the page (REST): a refused keep and a write the database refuses are answered as errors, nothing changed.
		wp_set_current_user( self::$admin_id );
		$rest = static function ( int $id ): \WP_REST_Response {
			$request = new \WP_REST_Request( 'POST', '/wp-checkpoint/v1/jobs/' . $id . '/answer' );
			$request->set_param( 'answers', array( SwapStep::CARRY_QUESTION => RestoreJob::KEEP ) );
			return rest_do_request( $request );
		};
		$file = $this->evidence( Plugin::instance()->jobs()->find( $job->id ) ) . '/cursor_json';
		file_put_contents( $file, $bytes . ' ' );
		$refused = $rest( $job->id );
		file_put_contents( $file, $bytes );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertStringContainsString( 'The put-back could not be given up', (string) ( $refused->get_data()['message'] ?? '' ) );
		$failing = false;
		$break   = static function ( $sql ) use ( &$failing ) {
			if ( is_string( $sql ) && false !== strpos( $sql, 'UNHEX(' ) && 0 === strpos( $sql, 'UPDATE ' ) ) {
				$failing = true;
				return 'UPDATE wpcheckpoint_no_such_table SET x = 1';
			}
			return $sql;
		};
		add_filter( 'query', $break );
		try {
			$quiet = $GLOBALS['wpdb']->suppress_errors( true );
			$written = $rest( $job->id );
			$GLOBALS['wpdb']->suppress_errors( $quiet );
		} finally {
			remove_filter( 'query', $break );
		}
		$this->assertTrue( $failing, 'the control: the keep\'s write was sent, and refused' );
		$this->assertSame( 409, $written->get_status(), 'said as an error, not a fatal one' );
		$this->assertTrue( Plugin::instance()->jobs()->find( $job->id )->awaiting_answer(), 'still asked' );

		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => RestoreJob::KEEP ) );
		$back = Plugin::instance()->jobs()->put_back_raw( $job->id );
		$this->assertNotSame( '', $raw['lock_token'], 'the control: the stuck row held the expired token of the run that died' );
		$this->assertSame( array_replace( $raw, array( 'lock_token' => '', 'locked_until' => 0 ) ), $back, 'every column the claim wrote over is as it was before the put-back, but the lock' );
		$this->assertFalse( Plugin::instance()->jobs()->heartbeat( Plugin::instance()->jobs()->find( $job->id ), (string) $raw['lock_token'] ), 'the run that died does not get the job back with its old token' );
		$kept = Plugin::instance()->jobs()->find( $job->id );
		$this->assertNotSame( Job::COMPLETED, $kept->status, 'never completed' );
		$this->assertSame( Job::SITE_SWAPPED, $kept->site_state );
		$this->assertSame( array( $job->id ), Plugin::instance()->jobs()->holding_site(), 'it still holds the site' );
		$this->assertStringContainsString( 'put-back was given up as the administrator chose', Plugin::instance()->job_presenter()->log_tail( $kept ) );

		// It still needs a way on, and has one: put back again (the carry back no longer fails).
		$this->retype( $kept );
		$this->claim( $kept );
		list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $done->status, $done->last_error . ' ' . $done->progress_message );
	}

	public function test_a_put_backs_question_answered_put_back_that_cannot_be_proved_is_asked_again_and_keep_puts_the_job_back_as_it_was(): void {
		list( $job, $raw, $before ) = $this->asked();
		$restored                   = $this->site();
		$this->proof_waits();
		$this->retype( $job );
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => SwapStep::PUT_BACK ) );
		$seams             = count( $this->seams );
		$this->proof_waits = array();
		$this->unread_tick( $job );
		$now = Plugin::instance()->jobs()->find( $job->id );
		$this->assertAskedAgain( $now, SwapStep::CARRY_QUESTION, SwapStep::CARRY_UNREAD_KIND, 1, 'not read' );
		$this->assertTrue( SwapStep::putting_back( $now->cursor ), 'still the put-back\'s question' );
		$this->assertSame( array( 'carry_unread_recorded', 'carry_asked' ), array_slice( $this->seams, $seams ), 'nothing put back' );
		$this->assertSame( $restored, $this->site() );
		$text = QuestionText::for_job( $now, Plugin::instance()->directories(), 'strval' );
		$this->assertStringContainsString( 'Your answer to put the site back could not be acted on, and it does not stand', $text[0]['text'] );

		// The way out it names: keep puts the job back as it was before the put-back.
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => RestoreJob::KEEP ) );
		$back = Plugin::instance()->jobs()->put_back_raw( $job->id );
		$this->assertSame( array_replace( $raw, array( 'lock_token' => '', 'locked_until' => 0 ) ), $back, 'every column the claim wrote over is as it was before the put-back, but the lock' );
		$kept = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::SITE_SWAPPED, $kept->site_state );
		$this->assertSame( $restored, $this->site(), 'the restored site in place' );

		// And put back again, read this time: it ends undone.
		$this->retype( $kept );
		$this->claim( $kept );
		list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( $before, $this->site() );
	}

	public function test_a_put_backs_question_answered_put_back_drops_the_plugins_state_and_ends_undone(): void {
		list( $job, , $before ) = $this->asked();
		// Answered long after the swap (an undo's question would be past its deadline and kept): put back all the same.
		$this->set( $job->id, array( 'committed_at' => time() - 30 * 86400 ) );
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => SwapStep::PUT_BACK ) );
		list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( SwapStep::PUT_BACK_ENDS_UNDONE, $done->cursor['ends'] ?? null, 'its recorded end kept through the question and the answer' );
		$this->assertSame( $before, $this->site() );
		$this->assertStringContainsString( 'were not carried back, as chosen', Plugin::instance()->job_presenter()->log_tail( $done ) );
		$this->assertNothingLeft( 'answered' );
	}

	public function test_a_job_whose_options_were_reset_is_not_retried(): void {
		list( $job ) = $this->half();
		$this->set( $job->id, array( 'options_json' => 'not json' ) );
		$this->claim( Plugin::instance()->jobs()->find( $job->id ) );
		// As if its put-back then failed.
		$this->set(
			$job->id,
			array(
				'status'      => Job::FAILED,
				'finished_at' => time(),
			)
		);
		$failed = Plugin::instance()->jobs()->find( $job->id );
		$this->assertTrue( $failed->can_retry(), 'the control: retry would otherwise be offered' );
		$this->assertFalse( Plugin::instance()->job_presenter()->present( $failed )['retryable'], 'the page does not offer it' );
		try {
			Plugin::instance()->job_actions()->retry( $job->id );
			$this->fail( 'a retry with reset options is refused' );
		} catch ( InvalidTransition $e ) {
			$this->assertStringContainsString( 'reset by wp wpcheckpoint job put-back', $e->getMessage() );
		}
		$this->assertSame( Job::FAILED, Plugin::instance()->jobs()->find( $job->id )->status );
		// Put it back to running so that the swap's tear-down puts the site back by its own rules.
		$this->set(
			$job->id,
			array(
				'status'      => Job::RUNNING,
				'finished_at' => 0,
			)
		);
		$this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
	}

	public function test_a_check_that_fails_after_the_put_back_is_said_and_the_put_back_ends_as_it_would(): void {
		foreach ( array( 'half', 'committed' ) as $case ) {
			$this->tear_down_swap();
			$this->set_up_swap();
			list( $job, $before ) = 'half' === $case ? $this->half() : $this->committed();
			$this->retype( $job, array( 'verify' => static function (): string { return 'home'; } ) );
			$this->claim( $job );
			$this->seams          = array();
			list( $done, $said )  = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
			$this->assertSame( 'half' === $case ? Job::CANCELLED : Job::UNDONE, $done->status, $case . ': no question, no other end' );
			$this->assertContains( 'undo_checked', $this->seams, $case . ': checked' );
			$found = 'the home page did not answer as a WordPress site';
			$this->assertStringContainsString( 'check then failed; the job log says what.', $done->progress_message, $case . ': job status' );
			$this->assertStringContainsString( 'check then failed; the job log says what.', Plugin::instance()->job_presenter()->present( $done )['message'], $case . ': the page' );
			$this->assertStringContainsString( 'the job log says what', $said, $case . ': the command' );
			// What was found: in the log, its tail on the page and in job status, next to the end.
			$tail = Plugin::instance()->job_presenter()->present( $done )['log_tail'];
			$this->assertStringContainsString( 'did not pass its check; it is let out all the same', $tail, $case );
			$this->assertStringContainsString( 'The check of the site as put back failed {"found":"' . $found . '"}', $tail, $case . ': next to the end' );
			$this->assertSame( $before, $this->site(), $case );
			$this->assertNothingLeft( $case );
		}
	}

	public function test_the_exit_code_of_a_put_back_says_whether_the_site_as_put_back_passed_its_check(): void {
		$codes = array();
		foreach ( array( 'half', 'committed' ) as $case ) {
			foreach ( self::checks_after() as $verdict => $verify ) {
				$this->tear_down_swap();
				$this->set_up_swap();
				list( $job, $before ) = 'half' === $case ? $this->half() : $this->committed();
				$this->retype( $job, array( 'verify' => $verify ) );
				$this->claim( $job );
				$lines = array();
				$code  = $this->loop_code( Plugin::instance()->jobs()->find( $job->id ), $lines );
				$done  = Plugin::instance()->jobs()->find( $job->id );
				$this->assertSame( 'half' === $case ? Job::CANCELLED : Job::UNDONE, $done->status, $case . ', ' . $verdict . ': ended as it would' );
				$said = array(
					'passed'  => 'half' === $case ? 'The site was put back as it was before the restore, and the restore cancelled.' : 'The site was put back as it was before the restore.',
					'failed'  => 'check then failed; the job log says what.',
					'unknown' => 'could not be checked; the job log says why.',
				);
				$this->assertStringContainsString( $said[ $verdict ], $done->progress_message, $case . ', ' . $verdict );
				if ( 'passed' !== $verdict ) {
					$this->assertStringContainsString( 'the home page did not answer', JobLog::of( $done ), $case . ', ' . $verdict . ': in the log' );
				}
				$this->assertNotEmpty( $lines, $case . ', ' . $verdict . ': the loop printed its ticks' );
				$this->assertSame( $before, $this->site(), $case . ', ' . $verdict );
				$codes[ $case ][ $verdict ] = $code;
			}
		}
		$this->assertSame(
			array(
				'half'      => array(
					'passed'  => RunLoop::EXIT_CANCELLED,
					'failed'  => RunLoop::EXIT_UNCHECKED,
					'unknown' => RunLoop::EXIT_UNCHECKED,
				),
				'committed' => array(
					'passed'  => RunLoop::EXIT_COMPLETED,
					'failed'  => RunLoop::EXIT_UNCHECKED,
					'unknown' => RunLoop::EXIT_UNCHECKED,
				),
			),
			$codes
		);
	}

	public function test_a_put_back_killed_at_any_seam_is_finished_by_the_next_run(): void {
		foreach ( array( 'half', 'committed' ) as $case ) {
			$this->tear_down_swap();
			$this->set_up_swap();
			list( $job ) = 'half' === $case ? $this->half() : $this->committed();
			$this->retype( $job );
			$this->claim( $job );
			$this->seams = array();
			$this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
			$cases = array();
			$count = array();
			foreach ( $this->seams as $seam ) {
				$count[ $seam ] = ( $count[ $seam ] ?? 0 ) + 1;
				$cases[]        = array( $seam, $count[ $seam ] );
			}
			foreach ( array( 'rollback', 'restored', 'undo_checked', 'undo_verdict_recorded', 'unheld', 'reverted', 'maintenance_down' ) as $seam ) {
				$this->assertArrayHasKey( $seam, $count, $case . ': the control: a put-back passes ' . $seam );
			}
			foreach ( $cases as $one ) {
				list( $seam, $nth ) = $one;
				$label              = $case . ', ' . $seam . ' #' . $nth;
				$this->tear_down_swap();
				$this->set_up_swap();
				list( $job, $before ) = 'half' === $case ? $this->half() : $this->committed();
				$this->retype( $job );
				$this->claim( $job );
				$this->killed_at( Plugin::instance()->jobs()->find( $job->id ), $seam, $nth );
				$done = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
				$this->assertSame( 'half' === $case ? Job::CANCELLED : Job::UNDONE, $done->status, $label . ': ' . $done->last_error . ' ' . $done->progress_message );
				$this->assertSame( $before, $this->site(), $label . ': the site as it was before the restore' );
				$this->assertNothingLeft( $label );
			}
		}
	}

	public function test_what_the_claim_wrote_over_is_never_offered_and_goes_with_the_row(): void {
		list( $job ) = $this->half();
		$marker      = 'wpc-evidence-marker-' . bin2hex( random_bytes( 4 ) );
		$this->set( $job->id, array( 'cursor_json' => '{"damaged":"' . $marker ) );
		$this->claim( Plugin::instance()->jobs()->find( $job->id ) );
		$claimed = Plugin::instance()->jobs()->find( $job->id );
		$dir     = $this->evidence( $claimed );
		$this->assertStringContainsString( $marker, (string) file_get_contents( $dir . '/cursor_json' ), 'the control: the record holds it' );

		// The log download: the job's log (it names the record), never the record.
		$out    = fopen( 'php://memory', 'w+b' );
		$status = ( new LogDownload( Plugin::instance()->job_actions(), Plugin::instance()->job_presenter() ) )->handle( $job->id, static function (): void {}, $out );
		rewind( $out );
		$body = (string) stream_get_contents( $out );
		$this->assertSame( 200, $status );
		$this->assertStringContainsString( 'putback', $body, 'the control: the log was downloaded, and names where the record is' );
		$this->assertStringNotContainsString( $marker, $body, 'not the record' );

		// A request for it through the web server is refused.
		$host = rtrim( (string) getenv( 'WPCHECKPOINT_TEST_LOOPBACK_HOST' ), '/' );
		if ( '' !== $host ) {
			$this->assertStringStartsWith( WP_CONTENT_DIR . '/', $dir, 'the record is under wp-content, where the web server could reach it' );
			$url     = $host . '/wp-content/' . substr( $dir, strlen( WP_CONTENT_DIR ) + 1 ) . '/cursor_json';
			$control = wp_remote_get( $host . '/wp-content/index.php', array( 'timeout' => 20 ) );
			$this->assertSame( 200, wp_remote_retrieve_response_code( $control ), 'the control: the web server answers for wp-content' );
			$asked = wp_remote_get( $url, array( 'timeout' => 20 ) );
			$this->assertContains( wp_remote_retrieve_response_code( $asked ), array( 403, 404 ), 'refused' );
			$this->assertStringNotContainsString( $marker, (string) wp_remote_retrieve_body( $asked ) );
		}

		// It goes with the row; one whose row is gone is an orphan.
		$this->cli_run( $claimed );
		$ended  = Plugin::instance()->jobs()->find( $job->id );
		$delete = new \ReflectionMethod( JobRepository::class, 'delete_files_of' );
		$delete->setAccessible( true );
		$base   = Plugin::instance()->directories()->base();
		$orphan = PutBackEvidence::write( $base, 999999, array( 'cursor_json' => '{}' ), time() );
		$this->assertDirectoryExists( $base . '/' . $orphan['dir'] );
		Plugin::instance()->jobs()->reap_residue();
		$this->assertDirectoryDoesNotExist( $base . '/' . $orphan['dir'], 'an orphan, its row positively gone' );
		$this->assertDirectoryExists( $dir, 'the control: one whose row is there stays' );
		$delete->invoke( Plugin::instance()->jobs(), $ended );
		$this->assertDirectoryDoesNotExist( $dir, 'gone with the row\'s files' );
	}

	/**
	 * A connection of the restore's own that reads the database as it was when this was called, until it commits: a
	 * transaction with a snapshot, held open (as a replica that is behind reads, or a database WordPress no longer
	 * writes to). The put-back's checks are given it instead of a connection of their own.
	 *
	 * @return \WPCheckpoint\Restore\ImportSession
	 */
	private function connection_behind(): \WPCheckpoint\Restore\ImportSession {
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$session = \WPCheckpoint\Restore\ImportSession::open( \WPCheckpoint\Standalone\Credentials::from_wordpress() );
		$session->run( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' );
		$queries = new class( $session ) implements \WPCheckpoint\Restore\Queries {
			private $session;
			public function __construct( \WPCheckpoint\Restore\ImportSession $session ) {
				$this->session = $session;
			}
			public function run( string $sql ): int {
				return $this->session->run( $sql );
			}
			public function rows( string $sql, array $params = array() ): array {
				return $this->session->rows( $sql, $params );
			}
			public function write( string $sql, array $params ): int {
				return $this->session->write( $sql, $params );
			}
		};
		Plugin::instance()->job_actions()->put_back_gate(
			new PutBack(
				Plugin::instance()->jobs(),
				array(
					'abspath'       => $this->abspath,
					'restore_types' => array( $this->type ),
					'connect'       => static function () use ( $queries ) {
						return $queries;
					},
				)
			)
		);
		return $session;
	}

	public function test_a_committed_swap_is_not_put_back_while_the_restores_connection_does_not_read_the_row_as_wordpress_does_and_is_once_it_does(): void {
		global $wpdb;
		list( $job, $before ) = $this->committed();
		$restored             = $this->site();
		$seams                = count( $this->seams );
		$table                = \WPCheckpoint\Support\Schema::jobs_table();
		$row                  = function () use ( $wpdb, $table, $job ): array {
			$wpdb->query( 'COMMIT' );
			return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $job->id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the jobs table.
		};
		// The control: read back, the command gives its code and changes nothing.
		$told = $this->actions()->put_back( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
		$code = $told['code'];

		// The restore's own connection reads the row as it was; WordPress writes to it since.
		$behind = $this->connection_behind();
		try {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET progress_message = %s WHERE id = %d", 'written where the other connection does not read', $job->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the jobs table.
			$seen = $row();
			$this->assertSame( 'written where the other connection does not read', $seen['progress_message'], 'the control: WordPress reads its write' );
			// The same each time, without the code and with it, nothing changed (the command assesses before it compares
			// the code, and once more under the start lock before its claim: SiteEntriesTest holds the second to its place).
			foreach ( array( '', $code, '' ) as $round => $confirm ) {
				$said = Plugin::instance()->job_actions()->put_back( $job->id, $confirm );
				$this->assertFalse( $said['ok'], "round {$round}" );
				$this->assertFalse( $said['confirmed'], "round {$round}" );
				$this->assertSame( PutBack::NOT_READ_BACK, $said['message'], "round {$round}" );
				$this->assertSame( $seen, $row(), "round {$round}: the row is as it was" );
				$this->assertSame( $restored, $this->site(), "round {$round}: the restored site stays as it is" );
				$this->assertSame( $seams, count( $this->seams ), "round {$round}: none of the swap's seams was passed" );
			}
			// Read back once the connection reads what WordPress wrote: the same command, the same connection, goes on.
			$behind->run( 'COMMIT' );
			$told = Plugin::instance()->job_actions()->put_back( $job->id, '' );
			$this->assertTrue( $told['ok'], $told['message'] );
			$this->assertTrue( Plugin::instance()->job_actions()->put_back( $job->id, $told['code'] )['ok'] );
		} finally {
			$behind->close();
		}
		$this->assertStringContainsString( 'does not read this job\'s row as WordPress reads it', PutBack::NOT_READ_BACK );
		$this->assertStringContainsString( 'The most likely causes: a database drop-in (wp-content/db.php) sends WordPress to another database than the one wp-config.php names, or the database\'s replication is behind.', PutBack::NOT_READ_BACK );
		$this->assertStringContainsString( 'Nothing was changed. Run the command again', PutBack::NOT_READ_BACK );
		$this->actions(); // The checks with a connection of their own again.
		list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertGreaterThan( $seams, count( $this->seams ), 'the control: a put-back that goes on passes seams' );
		$this->assertSame( $before, $this->site(), 'the site as it was before the restore' );
	}

	public function test_a_row_that_cannot_be_read_back_is_told_apart_from_one_that_reads_differently(): void {
		list( $job ) = $this->committed();
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$row = function () use ( $job ): array {
			global $wpdb;
			$wpdb->query( 'COMMIT' );
			return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . \WPCheckpoint\Support\Schema::jobs_table() . ' WHERE id = %d', $job->id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the jobs table.
		};
		$seen = $row();
		$with = function ( \Throwable $e ) use ( $job ): array {
			$queries = new class( $e ) implements \WPCheckpoint\Restore\Queries {
				private $e;
				public function __construct( \Throwable $e ) {
					$this->e = $e;
				}
				public function run( string $sql ): int {
					throw new \LogicException( 'nothing is run before the row is read back: ' . $sql );
				}
				public function rows( string $sql, array $params = array() ): array {
					throw $this->e;
				}
				public function write( string $sql, array $params ): int {
					throw new \LogicException( 'nothing is written: ' . $sql );
				}
			};
			Plugin::instance()->job_actions()->put_back_gate(
				new PutBack(
					Plugin::instance()->jobs(),
					array(
						'abspath'       => $this->abspath,
						'restore_types' => array( $this->type ),
						'connect'       => static function () use ( $queries ) {
							return $queries;
						},
					)
				)
			);
			return Plugin::instance()->job_actions()->put_back( $job->id, '' );
		};
		// The read failed (the connection lost): not known, said as that.
		$said = $with( new \WPCheckpoint\Jobs\TransientFailure( 'The database is busy or the connection was lost (2006)', 2006 ) );
		$this->assertFalse( $said['ok'] );
		$this->assertSame( PutBack::READ_BACK_UNKNOWN, $said['message'] );
		// Refused for another reason than the table not being there: not known either.
		$said = $with( new \WPCheckpoint\Restore\StatementFailed( 'denied', 1142 ) );
		$this->assertSame( PutBack::READ_BACK_UNKNOWN, $said['message'] );
		// No jobs table in the database the connection reads: not the row WordPress reads.
		$said = $with( new \WPCheckpoint\Restore\StatementFailed( 'no such table', 1146 ) );
		$this->assertSame( PutBack::NOT_READ_BACK, $said['message'] );
		$this->assertSame( $seen, $row(), 'nothing changed' );
		// WordPress's own read of the row's bytes fails: not known either, and the other connection is not asked.
		$hits = 0;
		$fail = static function ( $sql ) use ( &$hits ) {
			if ( is_string( $sql ) && false !== strpos( $sql, \WPCheckpoint\Jobs\PutBackEvidence::bytes_select() ) ) {
				++$hits;
				return 'SELECT no_such_column FROM ' . \WPCheckpoint\Support\Schema::jobs_table();
			}
			return $sql;
		};
		add_filter( 'query', $fail );
		try {
			$said = $with( new \LogicException( 'not asked once WordPress\'s own read failed' ) );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertGreaterThan( 0, $hits, 'the control: the read of the bytes through $wpdb was the one that failed' );
		$this->assertFalse( $said['ok'] );
		$this->assertSame( PutBack::READ_BACK_UNKNOWN, $said['message'] );
		$this->assertSame( $seen, $row(), 'nothing changed' );
		// The control: with a connection of its own the command reads the row back and goes on.
		$told = $this->actions()->put_back( $job->id, '' );
		$this->assertTrue( $told['ok'], $told['message'] );
	}

	public function test_a_swap_half_made_is_put_back_whatever_the_restores_connection_reads_of_the_row(): void {
		global $wpdb;
		list( $job, $before ) = $this->half();
		$table                = \WPCheckpoint\Support\Schema::jobs_table();
		// The same difference as above: a swap half made is put back all the same (leaving it half made is worse).
		$behind = $this->connection_behind();
		try {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET progress_message = %s WHERE id = %d", 'written where the other connection does not read', $job->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the jobs table.
			$wpdb->query( 'COMMIT' );
			$told = Plugin::instance()->job_actions()->put_back( $job->id, '' );
			$this->assertTrue( $told['ok'], $told['message'] );
			$this->assertTrue( Plugin::instance()->job_actions()->put_back( $job->id, $told['code'] )['ok'] );
		} finally {
			$behind->close();
		}
		$this->actions();
		$wpdb->query( 'COMMIT' );
		list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::CANCELLED, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( $before, $this->site(), 'the site as it was before the restore' );
	}

	public function test_a_put_back_claimed_over_an_answer_left_in_the_options_keeps_it_and_does_not_take_it(): void {
		// An answer to put the site back is in the options when the put-back is claimed (an undo's asking left it).
		list( $job, , $before ) = $this->asked( array( SwapStep::CARRY_QUESTION => SwapStep::PUT_BACK ) );
		$restored               = $this->site();
		$this->assertSame( SwapStep::PUT_BACK, $job->options['answers'][ SwapStep::CARRY_QUESTION ] ?? null, 'the control: the claim left the answer in the options' );
		$ask = (string) ( $job->cursor['ask'] ?? '' );
		$this->assertNotSame( '', $ask, 'the put-back\'s asking records itself' );
		// The run died after it recorded the asking, before it wrote the question: the next one asks.
		$this->question_not_written( $job );
		$seams = count( $this->seams );
		$again = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::PAUSED, $again->status, 'asked, not put back on the answer left in the options: ' . $again->last_error . ' ' . $again->progress_message );
		$this->assertSame( array( SwapStep::CARRY_QUESTION ), array_column( $again->questions, 'id' ) );
		$this->assertSame( $ask, $again->cursor['ask'] ?? null, 'the same asking' );
		$this->assertNotContains( 'table_back', array_slice( $this->seams, $seams ), 'nothing put back' );
		$this->assertSame( $restored, $this->site() );
		// Answered now: put back.
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => SwapStep::PUT_BACK ) );
		list( $done ) = $this->run_out( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::UNDONE, $done->status, $done->last_error . ' ' . $done->progress_message );
		$this->assertSame( $before, $this->site() );
	}

	public function test_a_put_back_asked_again_is_not_cancelled_or_retried_and_a_take_over_changes_who_manages_it_only(): void {
		global $wpdb;
		list( $job ) = $this->asked();
		$restored    = $this->site();
		$this->proof_waits();
		$this->retype( $job );
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::CARRY_QUESTION => SwapStep::PUT_BACK ) );
		$this->proof_waits = array();
		$this->unread_tick( $job );
		$now = Plugin::instance()->jobs()->find( $job->id );
		$this->assertAskedAgain( $now, SwapStep::CARRY_QUESTION, SwapStep::CARRY_UNREAD_KIND, 1, 'not read' );
		$whole = function () use ( $wpdb, $job ): array {
			$wpdb->query( 'COMMIT' );
			return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::jobs_table() . ' WHERE id = %d', $job->id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		};
		$row   = $whole();
		$this->assertSame( Job::PAUSED, $row['status'] ?? null, 'the control: the row is read' );

		// Cancel: refused, said as what it is (a put-back that changed nothing and asks), nothing written.
		$cancel = Plugin::instance()->job_actions()->cancel( $job->id );
		$this->assertSame( 'put_back_asks', $cancel['reason'] ?? null );
		$this->assertContains( 'put_back_asks', \WPCheckpoint\Jobs\JobActions::CANCEL_REFUSED );
		$said = \WPCheckpoint\Rest\JobsController::cancel_message( 'put_back_asks' );
		$this->assertStringContainsString( 'The put-back has not changed the site: it asks how to go on, and it is not cancelled.', $said );
		$this->assertStringContainsString( 'which answers can be given from here', $said );
		$this->assertStringNotContainsString( 'keep', $said, 'keep is not promised: it may not be given from here' );
		$this->assertSame( $row, $whole(), 'the row is as it was' );

		// Retry: refused, nothing written.
		$refused = null;
		try {
			Plugin::instance()->job_actions()->retry( $job->id );
		} catch ( \WPCheckpoint\Jobs\InvalidTransition $e ) {
			$refused = $e;
		}
		$this->assertNotNull( $refused, 'a job that asks is not retried' );
		$this->assertSame( $row, $whole(), 'the row is as it was' );

		// Taken over from another installation: who manages it, the cancel request and the time of the write change,
		// nothing else; it says the job waits for an answer, and does not say to run it.
		list( $here, , $code ) = $this->held_elsewhere( $now );
		$elsewhere             = $whole();
		$this->assertSame( array( 'held_by' ), array_keys( array_diff_assoc( $elsewhere, $row ) ), 'the control: only who manages it was changed for the test' );
		$yes = $here->rebind( $job->id, $code, 'continue' );
		$this->assertTrue( $yes['ok'], $yes['message'] );
		$this->assertStringContainsString( sprintf( 'It waits for an answer: wp wpcheckpoint job status %d shows its question and how to answer it.', $job->id ), $yes['message'] );
		$this->assertStringNotContainsString( 'Run it', $yes['message'] );
		$taken   = $whole();
		$changed = array_keys( array_diff_assoc( $taken, $elsewhere ) );
		sort( $changed );
		$this->assertSame( array(), array_values( array_diff( $changed, array( 'cancel_requested', 'held_by', 'updated_at' ) ) ), 'no other column: ' . implode( ', ', $changed ) );
		$this->assertContains( 'held_by', $changed, 'the control: taken over' );
		$this->assertTrue( Plugin::instance()->jobs()->manages( Plugin::instance()->jobs()->find( $job->id ) ) );
		// The next run still asks, as the same asking; the answer that did not stand is not taken.
		$seams = count( $this->seams );
		$again = $this->cli_run( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::PAUSED, $again->status, $again->last_error . ' ' . $again->progress_message );
		$this->assertSame( $now->cursor['ask'], $again->cursor['ask'] ?? null );
		$this->assertSame( SwapStep::CARRY_UNREAD_KIND, $again->questions[0]['kind'] ?? '' );
		$this->assertNotContains( 'table_back', array_slice( $this->seams, $seams ) );
		$this->assertSame( $restored, $this->site() );
	}
}
