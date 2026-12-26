<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\QuestionText;
use WPCheckpoint\Jobs\SwapStep;
use WPCheckpoint\Jobs\TickResult;
use WPCheckpoint\Plugin;
use WPCheckpoint\Restore\Maintenance;
use WPCheckpoint\Restore\SelfCheck;
use WPCheckpoint\Support\StoredNames;
use WPCheckpoint\Support\Uninstaller;
use WPCheckpoint\Tests\Fixtures\Restore\SwapTestCase;

/**
 * A restored site whose checks could not tell whether it works: checked again after waits (a new key each time),
 * then let out and asked whether to keep it (undo puts the site back, the maintenance file held again first), or
 * decided by the restore policy without asking (undo: in maintenance mode, never let out); nobody answering for 7
 * days keeps it, and the job is not failed. The checks are stood in for ("verify" part), or made for real with every
 * request failing (pre_http_request).
 */
final class SwapUncheckedTest extends SwapTestCase {

	/**
	 * What a check that could not tell says.
	 *
	 * @return array{verdict: string, check: string, why: string, status: int}
	 */
	private static function unknown(): array {
		return array(
			'verdict' => 'unknown',
			'check'   => 'home',
			'why'     => 'status',
			'status'  => 404,
		);
	}

	/**
	 * WP-CLI ticks through the waits until the job is no longer queued or running.
	 *
	 * @param Job   $job   Job.
	 * @param int[] $waits The waits seen (filled).
	 * @return Job
	 */
	private function through( Job $job, array &$waits = array() ): Job {
		for ( $i = 0; $i < 60; $i++ ) {
			$result = $this->cli_tick( $job );
			if ( TickResult::WAITING === $result->status ) {
				$waits[] = $result->retry_after;
			}
			$now = Plugin::instance()->jobs()->find( $job->id );
			if ( ! in_array( $now->status, array( Job::QUEUED, Job::RUNNING ), true ) ) {
				return $now;
			}
		}
		$this->fail( 'the job did not stop' );
	}

	private function row(): ?string {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM ' . SelfCheck::table( $wpdb->base_prefix ) . ' WHERE option_name = %s', StoredNames::SELF_CHECK ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the options table.
		return null === $value ? null : (string) $value;
	}

	private function asked( Job $job ): Job {
		$waits = array();
		$keys  = array();
		$this->swap_parts['verify'] = static function ( $context, array $pass ) use ( &$keys ): array {
			$keys[] = $pass['key'];
			return self::unknown();
		};
		$this->retype( $job );
		$paused = $this->through( $job, $waits );
		$this->assertSame( Job::PAUSED, $paused->status, (string) $paused->last_error );
		$this->assertSame( array( 15, 60, 120 ), $waits, 'checked again after the waits' );
		$this->assertCount( SwapStep::CHECK_TRIES, array_unique( $keys ), 'four tries, each with a key of its own' );
		$this->assertSame( SwapStep::UNVERIFIED_QUESTION, $paused->questions[0]['id'] ?? null );
		$this->assertSame( array( 'keep', 'undo' ), $paused->questions[0]['choices'] ?? null );
		$this->assertSame( Job::SITE_SWAPPED, $paused->site_state, 'it holds the site, swapped' );
		$this->assertSame( array(), $this->maintenance_files(), 'open to visitors while it waits: the file is down' );
		$this->assertNull( $this->row(), 'the self-check row is gone' );
		return $paused;
	}

	public function test_a_check_that_could_not_tell_is_made_again_after_waits_with_a_new_key(): void {
		$job    = $this->at_swap();
		$before = $this->site();
		$tries  = 0;
		$keys   = array();
		$this->swap_parts['verify'] = static function ( $context, array $pass ) use ( &$tries, &$keys ) {
			$keys[] = $pass['key'];
			return ++$tries < 4 ? self::unknown() : true;
		};
		$this->retype( $job );
		$waits = array();
		$done  = $this->through( $job, $waits );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertSame( array( 15, 60, 120 ), $waits );
		$this->assertCount( 4, array_unique( $keys ) );
		$this->assertRestored( $before );
		$this->assertSame( array(), $done->questions, 'passed on the last try: nothing asked' );
	}

	public function test_a_site_that_could_not_be_checked_is_let_out_and_asked_about_and_kept(): void {
		$job    = $this->at_swap();
		$before = $this->site();
		$paused = $this->asked( $job );
		$this->assertRestored( $before );
		$text = QuestionText::for_job( $paused, Plugin::instance()->directories(), array( Plugin::instance()->job_presenter(), 'clean' ) )[0]['text'] ?? '';
		$this->assertStringContainsString( 'The restored site could not be checked after the swap: the home page answered HTTP 404.', $text );
		$this->assertStringContainsString( 'everything written on the site since the swap', $text, 'what undoing costs' );
		$this->assertStringContainsString( sprintf( 'Restore job %d waits for an answer: whether to keep the restored site', $job->id ), implode( "\n", Plugin::instance()->half_swapped_warnings() ), 'WP-CLI says what it waits for' );
		$this->assertSame( 'restored_asks', Plugin::instance()->job_actions()->cancel( $job->id )['reason'] ?? null, 'while it asks, a cancel says so' );
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'keep' ) );
		$this->assertSame( 'swapped', Plugin::instance()->job_actions()->cancel( $job->id )['reason'] ?? null, 'answered and not run yet: there is no question to point to' );
		$done = $this->through( $job );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertRestored( $before );
		$this->assertSame( array(), $this->maintenance_files() );
	}

	public function test_undo_after_the_site_was_let_out_holds_the_file_again_and_puts_the_site_back(): void {
		$before = $this->site();
		$job    = $this->at_swap();
		$this->asked( $job );
		$held = array();
		$this->swap_parts['at'] = function ( string $point ) use ( &$held ): void {
			$this->seams[] = $point;
			if ( 'table_back' === $point ) {
				$held[] = Maintenance::held_in( $this->abspath );
			}
		};
		// The site as put back passes its check (one that does not asks whether to keep it: RedoTest).
		$this->swap_parts['verify'] = static function (): bool {
			return true;
		};
		$this->retype( $job );
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'undo' ) );
		$done = $this->through( $job );
		$this->assertUndone( $done );
		$this->assertNotSame( array(), $held, 'the control: tables were put back' );
		$this->assertSame( array( true ), array_unique( $held ), 'held again before the first rename back' );
		$this->assertSame( $before, $this->site(), 'the site as it was' );
		$this->assertSame( Job::SITE_UNTOUCHED, $done->site_state );
	}

	public function test_undo_after_the_site_was_let_out_waits_for_someone_elses_maintenance_file(): void {
		global $wpdb;
		$before = $this->site();
		$job    = $this->at_swap();
		$this->asked( $job );
		$restored = $this->site();
		unset( $restored['maintenance'] );
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'undo' ) );
		$update = "<?php \$upgrading = " . time() . "; // an update\n";
		file_put_contents( $this->abspath . '/.maintenance', $update );
		foreach ( array( 1, 2 ) as $tick ) {
			$result = $this->cli_tick( $job );
			$this->assertSame( TickResult::WAITING, $result->status, $tick . ': ' . $result->message );
			$this->assertStringContainsString( 'Another maintenance file is in the WordPress directory', $result->message, $tick );
			$now = Plugin::instance()->jobs()->find( $job->id );
			$this->assertNotSame( 'reverse', $now->cursor['phase'] ?? '', $tick . ': the undo not recorded yet' );
			$this->assertSame( 0, (int) ( $now->cursor['__runner']['retries'] ?? 0 ), $tick . ': nothing counted against it' );
			$site = $this->site();
			unset( $site['maintenance'] );
			$this->assertSame( $restored, $site, $tick . ': nothing moved' );
			$this->assertSame( array( '.maintenance' => $update ), $this->maintenance_files(), $tick . ': left as it was' );
		}
		$this->remove_maintenance();
		// Once it is gone the undo starts; another file put up after the first rename back is waited out too.
		$seen = 0;
		$this->swap_parts['at'] = function ( string $point ) use ( &$seen, $update ): void {
			$this->seams[] = $point;
			if ( 'table_back' === $point && 1 === ++$seen ) {
				$this->remove_maintenance(); // An update takes the held file down and puts up its own.
				file_put_contents( $this->abspath . '/.maintenance', $update );
			}
		};
		// The site as put back passes its check (one that does not asks whether to keep it: RedoTest).
		$this->swap_parts['verify'] = static function (): bool {
			return true;
		};
		$this->retype( $job );
		$result = $this->cli_tick( $job );
		$this->assertGreaterThanOrEqual( 1, $seen, 'the control: tables were put back (all of them before the directories)' );
		$this->assertSame( TickResult::WAITING, $result->status, $result->message );
		$this->assertStringContainsString( 'the undo waits for it to go before it moves anything', $result->message );
		$this->assertSame( 'reverse', Plugin::instance()->jobs()->find( $job->id )->cursor['phase'] ?? '', 'recorded, and continued from there' );
		$result = $this->cli_tick( $job );
		$this->assertSame( TickResult::WAITING, $result->status, 'a later run waits too: ' . $result->message );
		$this->remove_maintenance();
		$done = $this->through( $job );
		$this->assertUndone( $done );
		$this->assertSame( $before, $this->site(), 'once it is gone, put back' );
	}

	/**
	 * An undo after the site was let out ends the job undone, not failed: no error, no kind of failure, no Retry.
	 */
	private function assertUndone( Job $done ): void {
		$this->assertSame( Job::UNDONE, $done->status );
		$this->assertStringContainsString( 'The restore was undone', $done->progress_message );
		$this->assertSame( '', $done->last_error );
		$this->assertSame( '', $done->failure_kind );
		$this->assertFalse( $done->can_retry() );
		$this->assertFalse( $done->retry_useful() );
		$this->assertTrue( $done->is_terminal() );
		$this->assertGreaterThan( 0, $done->finished_at );
		$this->assertSame( Job::UNDONE, Plugin::instance()->jobs()->find( $done->id )->status, 'read back' );
		$data = Plugin::instance()->job_presenter()->present( $done, false );
		$this->assertSame( 'Undone', $data['status_text'] );
		$this->assertSame( '', $data['failure_text'] );
		$this->assertFalse( $data['retry_useful'] );
		$this->assertFalse( $data['retryable'] );
		$this->assertSame( 'progress', \WPCheckpoint\Admin\JobProgress::state( $data ), 'not shown as a failure' );
	}

	public function test_a_cancel_after_the_site_was_put_back_takes_its_own_bare_file_down(): void {
		$job  = $this->at_swap();
		$plan = $this->plan_of( $job );
		$last = $plan['dirs'][ count( $plan['dirs'] ) - 1 ];
		rename( $last['stage'], $last['stage'] . '-away' ); // Its rename fails: the swap rolls back.
		$this->killed_at( $job, 'reverted', 1 );
		rename( $last['stage'] . '-away', $last['stage'] );
		$this->assertSame( 'reverted', Plugin::instance()->jobs()->find( $job->id )->cursor['phase'] ?? '' );
		\WPCheckpoint\Tests\Fixtures\Sandbox::remove( $this->abspath . '/' . Maintenance::DATA ); // Its data file taken away (a scanner).
		$this->assertSame( array( '.maintenance' ), array_keys( $this->maintenance_files() ), 'the control: the code is left, naming no restore' );
		Plugin::instance()->job_actions()->cancel( $job->id );
		$this->assertSame( Job::CANCELLED, Plugin::instance()->jobs()->find( $job->id )->status );
		$this->assertSame( array(), $this->maintenance_files(), 'this job\'s, put up and let go by it: taken down' );
	}

	public function test_a_cancel_leaves_a_maintenance_file_that_names_no_restore(): void {
		$job = $this->at_swap();
		file_put_contents( $this->abspath . '/.maintenance', Maintenance::CODE ); // No data file: it names no restore.
		$result = $this->cli_tick( $job );
		$this->assertSame( TickResult::WAITING, $result->status, 'the control: the swap waits for it' );
		$this->assertStringContainsString( 'A WP Checkpoint maintenance file without its data file is in the WordPress directory', $result->message );
		Plugin::instance()->job_actions()->cancel( $job->id );
		$this->assertSame( Job::CANCELLED, Plugin::instance()->jobs()->find( $job->id )->status );
		$this->assertSame( array( '.maintenance' => Maintenance::CODE ), $this->maintenance_files(), 'not this restore\'s to take down' );
		$this->remove_maintenance();
		// The control: the same cancel takes this restore's own file down (the cleanup runs, and removes).
		$this->tear_down_swap();
		$this->set_up_swap();
		$this->register_type();
		$job = $this->at_swap();
		file_put_contents( $this->abspath . '/.maintenance', "<?php \$upgrading = time(); // an update\n" );
		$this->assertSame( TickResult::WAITING, $this->cli_tick( $job )->status, 'the control: it waits, its mark recorded' );
		$mark = (string) ( Plugin::instance()->jobs()->find( $job->id )->cursor['mark'] ?? '' );
		$this->assertNotSame( '', $mark );
		$this->remove_maintenance();
		$this->put_maintenance( $mark, time() - 3600 );
		Plugin::instance()->job_actions()->cancel( $job->id );
		$this->assertSame( Job::CANCELLED, Plugin::instance()->jobs()->find( $job->id )->status );
		$this->assertSame( array(), $this->maintenance_files(), 'its own file goes with the cancel' );
	}

	public function test_a_cancel_leaves_the_code_beside_a_directory_in_the_data_files_place_when_it_never_held_the_site(): void {
		$job  = $this->at_swap();
		$data = $this->abspath . '/' . Maintenance::DATA;
		file_put_contents( $this->abspath . '/.maintenance', Maintenance::CODE );
		mkdir( $data ); // What is no data file: the code names no restore.
		try {
			$result = $this->cli_tick( $job );
			$this->assertSame( TickResult::WAITING, $result->status, 'the control: the swap waits for what is in its place: ' . $result->message );
			$this->assertNotSame( '', (string) ( Plugin::instance()->jobs()->find( $job->id )->cursor['mark'] ?? '' ), 'the control: its mark is recorded (the cleanup looks)' );
			Plugin::instance()->job_actions()->cancel( $job->id );
			$this->assertSame( Job::CANCELLED, Plugin::instance()->jobs()->find( $job->id )->status );
			clearstatcache();
			$this->assertSame( Maintenance::CODE, file_get_contents( $this->abspath . '/.maintenance' ), 'not this restore\'s to take down: it never held the site' );
			$this->assertDirectoryExists( $data );
		} finally {
			\WPCheckpoint\Tests\Fixtures\Sandbox::remove( $data );
			$this->remove_maintenance();
		}
	}

	public function test_the_policy_undo_puts_the_site_back_in_maintenance_mode_without_letting_it_out(): void {
		$before = $this->site();
		$job    = $this->at_swap( array( 'policy' => array( 'unverified' => 'undo' ) ) );
		$this->swap_parts['verify'] = static function (): array {
			return self::unknown();
		};
		$this->retype( $job );
		$done = $this->through( $job );
		$this->assertSame( Job::FAILED, $done->status, 'never let out: a failure as before, not undone' );
		$this->assertStringContainsString( 'could not be checked, and the swap was undone as chosen', (string) $done->last_error );
		$this->assertTrue( $done->retry_useful(), 'Retry is offered: nothing was written on the restored site' );
		$this->assertNotContains( 'unheld_commit', $this->seams, 'never let out' );
		$this->assertNotContains( 'asked', $this->seams );
		$this->assertContains( 'self_check_removed', $this->seams, 'the control: the seams are seen' );
		$this->assertSame( $before, $this->site() );
		$this->assertSame( array(), $done->questions );
	}

	public function test_the_policy_keep_keeps_the_site_without_asking(): void {
		$job    = $this->at_swap( array( 'policy' => array( 'unverified' => 'keep' ) ) );
		$before = $this->site();
		$this->swap_parts['verify'] = static function (): array {
			return self::unknown();
		};
		$this->retype( $job );
		$done = $this->through( $job );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertNotContains( 'asked', $this->seams );
		$this->assertContains( 'unheld_commit', $this->seams, 'the control: let out' );
		$this->assertRestored( $before );
	}

	public function test_seven_days_without_an_answer_keep_the_site_and_the_next_wp_cli_run_finishes(): void {
		global $wpdb;
		$job    = $this->at_swap();
		$before = $this->site();
		$this->asked( $job );
		$wpdb->update( \WPCheckpoint\Jobs\JobRepository::table(), array( 'updated_at' => time() - 8 * 86400 ), array( 'id' => $job->id ) );
		$wpdb->query( 'COMMIT' );
		Plugin::instance()->jobs()->reap();
		$kept = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::PAUSED, $kept->status, 'not failed: ' . (string) $kept->last_error );
		$this->assertSame( array(), $kept->questions, 'answered' );
		$this->assertSame( 'keep', $kept->options['answers'][ SwapStep::UNVERIFIED_QUESTION ] ?? null );
		$this->assertSame( 'No answer within 7 days: the restored site, which could not be checked, was kept. Finish with wp wpcheckpoint job run ' . $job->id . '.', (string) $kept->progress_message );
		$this->assertTrue( Plugin::instance()->jobs()->holds_site( $kept ), 'it still holds the site' );
		$held = Uninstaller::holding();
		$this->assertSame( array( $job->id ), $held['kept'] ?? null );
		$this->assertStringContainsString( 'then finish the restore with: wp wpcheckpoint job run ' . $job->id, Uninstaller::held_back( $held ) );
		$done = $this->through( $kept );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertRestored( $before );
		$this->assertFalse( Plugin::instance()->jobs()->holds_site( $done ) );
	}

	public function test_the_checks_go_to_this_sites_own_address_whatever_address_the_backup_holds(): void {
		global $wpdb;
		$options = $wpdb->base_prefix . 'options';
		$read    = static function ( string $name ) use ( $wpdb, $options ): string {
			return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$options}` WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the options table.
		};
		$write   = static function ( string $home, string $site ) use ( $wpdb, $options ): void {
			$wpdb->update( $options, array( 'option_value' => $home ), array( 'option_name' => 'home' ) );
			$wpdb->update( $options, array( 'option_value' => $site ), array( 'option_name' => 'siteurl' ) );
			$wpdb->query( 'COMMIT' );
		};
		$was     = array( $read( 'home' ), $read( 'siteurl' ) );
		$asked   = array();
		$there   = array();

		$this->real_checks                    = true;
		$this->swap_parts['config_addresses'] = static function (): array {
			return array( null, null ); // As on a site whose wp-config.php defines neither address.
		};
		$this->swap_parts['http']             = static function ( string $url ) use ( &$asked, &$there, $read ): array {
			$asked[] = $url;
			$there[] = $read( 'home' ); // What the options table in place says when the request is made.
			return array(
				'status'   => 0,
				'body'     => '',
				'location' => '',
			);
		};
		try {
			// The backup is of a site at another address than the one it is restored onto.
			$write( 'http://backup.invalid', 'http://backup.invalid/core' );
			$this->register_type();
			$job    = $this->at_swap(
				array(),
				static function () use ( $write ): void {
					$write( 'http://own.invalid/site', 'http://own.invalid/site/wp' );
				}
			);
			$paused = $this->through( $job );
			$this->assertSame( Job::PAUSED, $paused->status, (string) $paused->last_error );
			$this->assertSame( SwapStep::UNVERIFIED_QUESTION, $paused->questions[0]['id'] ?? null );
			$this->assertSame( array( 'http://backup.invalid' ), array_values( array_unique( $there ) ), 'the control: the options table in place was the backup\'s at every request' );
			$this->assertGreaterThanOrEqual( SwapStep::CHECK_TRIES * 3, count( $asked ), 'the control: the checks made their requests' );
			foreach ( $asked as $url ) {
				$this->assertMatchesRegularExpression( '#\Ahttp://own\.invalid/site/(\?|wp/wp-login\.php\?)#', $url );
			}
			$this->assertStringNotContainsString( 'backup.invalid', implode( ' ', $asked ) );

			// The site put back is checked at the same address, read from the table in place again.
			$asked = array();
			$there = array();
			Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'undo' ) );
			$undone = $this->through( $job );
			$this->assertSame( Job::PAUSED, $undone->status, (string) $undone->last_error );
			$this->assertSame( SwapStep::AFTER_UNDO_QUESTION, $undone->questions[0]['id'] ?? null );
			$this->assertSame( array( 'http://own.invalid/site' ), array_values( array_unique( $there ) ), 'the control: the site\'s own table is in place again' );
			$this->assertNotSame( array(), $asked );
			foreach ( $asked as $url ) {
				$this->assertMatchesRegularExpression( '#\Ahttp://own\.invalid/site/(\?|wp/wp-login\.php\?)#', $url );
			}
			Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::AFTER_UNDO_QUESTION => \WPCheckpoint\Jobs\RestoreJob::KEEP ) );
			$this->through( $job );
		} finally {
			$write( $was[0], $was[1] );
		}
		$this->assertSame( $was, array( $read( 'home' ), $read( 'siteurl' ) ), 'the test site has its own address again' );
	}

	/**
	 * The table the swap moved aside is gone when the restore is undone: the rollback leaves the options table in
	 * place as it is (it cannot tell whose it is), and the check after the undo makes no request at all.
	 */
	public function test_after_an_undo_that_cannot_tell_whose_options_table_is_in_place_no_request_is_made(): void {
		global $wpdb;
		$options = $wpdb->base_prefix . 'options';
		$parked  = 'swt_parked_options';
		$read    = static function ( string $name ) use ( $wpdb, $options ): string {
			return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$options}` WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the options table.
		};
		$write   = static function ( string $home, string $site ) use ( $wpdb, $options ): void {
			$wpdb->update( $options, array( 'option_value' => $home ), array( 'option_name' => 'home' ) );
			$wpdb->update( $options, array( 'option_value' => $site ), array( 'option_name' => 'siteurl' ) );
			$wpdb->query( 'COMMIT' );
		};
		$back    = static function () use ( $wpdb, $options, $parked ): void {
			// This site's own options table, parked by this test, takes its place again.
			if ( $parked === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $parked ) ) ) ) {
				// In one statement, so that no moment is without an options table; the copy the restore put there goes after.
				if ( false === $wpdb->query( "RENAME TABLE `{$options}` TO `swt_restored_options`, `{$parked}` TO `{$options}`" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed names.
					$wpdb->query( "RENAME TABLE `{$parked}` TO `{$options}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nothing was in place.
				}
				$wpdb->query( 'DROP TABLE IF EXISTS `swt_restored_options`' );
				wp_cache_flush();
			}
		};
		$was     = array( $read( 'home' ), $read( 'siteurl' ) );
		$asked   = array();

		$this->real_checks                    = true;
		$this->swap_parts['config_addresses'] = static function (): array {
			return array( null, null );
		};
		$this->swap_parts['http']             = static function ( string $url ) use ( &$asked ): array {
			$asked[] = $url;
			return array(
				'status'   => 0,
				'body'     => '',
				'location' => '',
			);
		};
		try {
			$write( 'http://backup.invalid', 'http://backup.invalid/core' );
			$this->register_type();
			$job    = $this->at_swap(
				array(),
				static function () use ( $write ): void {
					$write( 'http://own.invalid/site', 'http://own.invalid/site/wp' );
				}
			);
			$paused = $this->through( $job );
			$this->assertSame( SwapStep::UNVERIFIED_QUESTION, $paused->questions[0]['id'] ?? null, (string) $paused->last_error );
			$this->assertNotSame( array(), $asked, 'the control: a check\'s requests are seen here' );

			// The moved-aside table goes (kept under another name, to come back when the test ends).
			$old = '';
			foreach ( $this->plan_of( $paused )['tables'] as $entry ) {
				if ( $options === $entry['live'] ) {
					$old = (string) $entry['old'];
				}
			}
			$this->assertNotSame( '', $old, 'the control: the plan replaces the options table' );
			$this->assertNotFalse( $wpdb->query( "RENAME TABLE `{$old}` TO `{$parked}`" ), $wpdb->last_error ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- names of the plan.

			$asked = array();
			Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'undo' ) );
			$undone = $this->through( $job );
			$this->assertSame( SwapStep::AFTER_UNDO_QUESTION, $undone->questions[0]['id'] ?? null, (string) $undone->last_error );
			$this->assertSame( 'http://backup.invalid', $read( 'home' ), 'the control: the table in place is still the backup\'s' );
			$this->assertSame( array(), $asked, 'no request was made' );
			$this->assertSame( \WPCheckpoint\Restore\SiteCheck::UNKNOWN, $undone->cursor['after_undo'] ?? null );

			$back();
			Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::AFTER_UNDO_QUESTION => \WPCheckpoint\Jobs\RestoreJob::KEEP ) );
			$this->through( $job );
		} finally {
			$back();
			$write( $was[0], $was[1] );
		}
		$this->assertSame( $was, array( $read( 'home' ), $read( 'siteurl' ) ), 'the test site has its own address again' );
	}

	public function test_requests_that_all_fail_cannot_be_told_and_the_site_is_asked_about(): void {
		$this->real_checks          = true;
		$this->swap_parts['urls']   = static function (): array {
			return array(
				'home'  => 'http://site.invalid/?wpcheckpoint_check=1',
				'login' => 'http://site.invalid/wp-login.php?wpcheckpoint_check=1',
				'self'  => 'http://site.invalid/?rest_route=' . SelfCheck::PATH,
			);
		};
		$asked = 0;
		$block = static function () use ( &$asked ) {
			++$asked;
			return new \WP_Error( 'http_request_failed', 'blocked by the test' );
		};
		$this->register_type();
		$job = $this->at_swap(); // The steps before the swap make their own requests: blocked only for the checks.
		add_filter( 'pre_http_request', $block );
		try {
			$done = $this->through( $job );
		} finally {
			remove_filter( 'pre_http_request', $block );
		}
		$this->assertSame( Job::PAUSED, $done->status, (string) $done->last_error );
		$this->assertSame( SwapStep::UNVERIFIED_QUESTION, $done->questions[0]['id'] ?? null );
		$this->assertGreaterThanOrEqual( SwapStep::CHECK_TRIES * 3, $asked, 'the control: every request went to the filter' );
		$text = QuestionText::for_job( $done, Plugin::instance()->directories(), array( Plugin::instance()->job_presenter(), 'clean' ) )[0]['text'] ?? '';
		$this->assertStringContainsString( 'did not answer (no connection, or no answer in time)', $text );
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'keep' ) );
		$this->assertSame( Job::COMPLETED, $this->through( $job )->status );
	}

	public function test_a_job_that_left_the_self_check_row_has_it_removed_when_its_work_is_reclaimed_and_only_its_own(): void {
		global $wpdb;
		$repo   = Plugin::instance()->jobs();
		$table  = SelfCheck::table( $wpdb->base_prefix );
		$failed = $repo->create( \WPCheckpoint\Jobs\RestoreJob::ID, self::$admin_id, array(), array( 'base' => 'site-20260923-120000-ab12' ) );
		$failed = $repo->transition( $failed, Job::FAILED, 'Stopped.' );
		$other  = SelfCheck::value( $failed->id + 1000, str_repeat( 'c', 64 ), str_repeat( 'd', 64 ) );
		$wpdb->replace( $table, array( 'option_name' => StoredNames::SELF_CHECK, 'option_value' => $other, 'autoload' => 'no' ) );
		$wpdb->query( 'COMMIT' );
		$repo->reclaim_work( $failed );
		$this->assertSame( $other, $this->row(), 'another job\'s row stays' );
		$own = SelfCheck::value( $failed->id, str_repeat( 'c', 64 ), str_repeat( 'd', 64 ) );
		$wpdb->replace( $table, array( 'option_name' => StoredNames::SELF_CHECK, 'option_value' => $own, 'autoload' => 'no' ) );
		$wpdb->query( 'COMMIT' );
		$this->assertSame( $own, $this->row(), 'the control: its own row is there' );
		$holding = clone $failed;
		$holding->site_state = Job::SITE_SWAPPED;
		$repo->reclaim_work( $holding );
		$this->assertSame( $own, $this->row(), 'a job that holds the site is not reclaimed: its row stays' );
		$repo->reclaim_work( $failed );
		$this->assertNull( $this->row(), 'its own row goes with its work' );
	}

	public function test_the_checks_stop_at_their_next_request_once_another_run_took_the_job_over(): void {
		global $wpdb;
		$this->real_checks        = true;
		$this->swap_parts['urls'] = static function (): array {
			return array(
				'home'  => 'http://site.invalid/?wpcheckpoint_check=1',
				'login' => 'http://site.invalid/wp-login.php?wpcheckpoint_check=1',
				'self'  => 'http://site.invalid/?rest_route=' . SelfCheck::PATH,
			);
		};
		$this->register_type();
		$job      = $this->at_swap();
		$requests = 0;
		$taken    = static function () use ( &$requests, $wpdb, $job ) {
			if ( 1 === ++$requests ) {
				// Another run takes the job over while this one is in its first request.
				$wpdb->update( \WPCheckpoint\Jobs\JobRepository::table(), array( 'lock_token' => 'another run' ), array( 'id' => $job->id ) );
				$wpdb->query( 'COMMIT' );
			}
			return new \WP_Error( 'http_request_failed', 'no answer' );
		};
		add_filter( 'pre_http_request', $taken );
		try {
			for ( $i = 0; $i < 10 && 0 === $requests; $i++ ) {
				try {
					$this->cli_tick( $job );
				} catch ( \Throwable $e ) {
					$this->assertStringContainsString( 'no longer held', $e->getMessage() );
				}
			}
		} finally {
			remove_filter( 'pre_http_request', $taken );
		}
		$this->assertSame( 1, $requests, 'no request after the one during which the job was taken over' );
		$this->assertSame( 'another run', Plugin::instance()->jobs()->find( $job->id )->lock_token, 'the control: it was taken over' );
	}

	/**
	 * A restored site that could not be checked, let out and asked about, answered "undo" in a tick whose writes the
	 * restore's own connection does not read: asked again.
	 *
	 * @return array{0: Job, 1: array<string, mixed>, 2: array<string, mixed>} The job as asked again, the site before the restore, the site restored.
	 */
	private function undo_not_read(): array {
		$before = $this->site();
		$job    = $this->at_swap();
		$this->asked( $job );
		$restored = $this->site();
		// The site as put back passes its check.
		$this->swap_parts['verify'] = static function (): bool {
			return true;
		};
		$this->proof_waits();
		$this->retype( $job );
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'undo' ) );
		$seams             = count( $this->seams );
		$this->proof_waits = array();
		// The row as a run that dies at the seam leaves it: read there, while the step runs.
		$recorded                                    = null;
		$this->at_seam['unverified_unread_recorded'] = static function () use ( $job, &$recorded ): void {
			$recorded = Plugin::instance()->jobs()->find( $job->id );
		};
		$this->unread_tick( $job );
		$this->at_seam = array();
		$now           = Plugin::instance()->jobs()->find( $job->id );
		$this->assertAskedAgain( $now, SwapStep::UNVERIFIED_QUESTION, SwapStep::UNVERIFIED_UNREAD_KIND, 1, 'not read' );
		$this->assertInstanceOf( Job::class, $recorded, 'the control: the row was read at the seam' );
		$this->assertSame( array( Job::RUNNING, array() ), array( $recorded->status, $recorded->questions ), 'the control: read before the question was written' );
		$this->assertSame( array( 1, $now->cursor['ask'] ), array( $recorded->cursor['unread'] ?? null, $recorded->cursor['ask'] ?? null ), 'the new asking is in the row before the question is: a run that dies between the two leaves an asking no answer was given to' );
		$this->assertSame( array( 'committed', 'ask' ), array( $now->cursor['phase'] ?? '', $now->cursor['post'] ?? '' ), 'where it is' );
		$this->assertSame( array( 'keep', 'undo' ), $now->questions[0]['choices'] ?? null, 'both answers, as before' );
		$this->assertSame( Job::SITE_SWAPPED, $now->site_state );
		$this->assertSame( $restored, $this->site(), 'the restored site stays as it is' );
		$this->assertSame( array( 'unverified_unread_recorded', 'asked' ), array_slice( $this->seams, $seams ), 'no seam but the asking recorded and the question asked: nothing of the undo' );
		$text = QuestionText::for_job( $now, Plugin::instance()->directories(), array( Plugin::instance()->job_presenter(), 'clean' ) )[0]['text'] ?? '';
		$this->assertStringContainsString( 'Your answer to undo could not be acted on, and it does not stand: the restore\'s own database connection (made with the settings of wp-config.php) did not read within 4 seconds what WordPress had just written for this job.', $text );
		$this->assertStringContainsString( 'The most likely causes: a database drop-in (wp-content/db.php) sends WordPress to another database than the one wp-config.php names, or the database\'s replication was behind.', $text );
		$this->assertStringContainsString( 'or answer "keep": the restored site then stays and the restore is completed.', $text, 'the way out' );
		$this->assertStringContainsString( 'The restored site could not be checked after the swap: the home page answered HTTP 404.', $text, 'and the question itself, as before' );
		$this->assertStringNotContainsString( 'is not the database', $text, 'not said: it was not seen (the text is read: the lines above)' );
		return array( $now, $before, $restored );
	}

	public function test_an_undo_answered_after_the_site_was_let_out_that_cannot_be_proved_is_asked_again_and_keep_completes_the_restore(): void {
		list( $job, $before, $restored ) = $this->undo_not_read();
		$first                           = (string) $job->cursor['ask'];
		$this->assertSame( 'undo', $job->options['answers'][ SwapStep::UNVERIFIED_QUESTION ] ?? null, 'the control: the answer is still in the options, and does not stand' );

		// A run that died between recording the asking and writing the question: the next one, which reads, asks; it does
		// not take the answer that was given before.
		$this->question_not_written( $job );
		$seams             = count( $this->seams );
		$this->proof_waits = array();
		$again             = $this->through( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::PAUSED, $again->status, (string) $again->last_error );
		$this->assertSame( SwapStep::UNVERIFIED_UNREAD_KIND, $again->questions[0]['kind'] ?? '', 'asked, as the same kind' );
		$this->assertSame( $first, (string) $again->cursor['ask'], 'the same asking: nothing new was recorded' );
		$this->assertSame( array( 'asked' ), array_slice( $this->seams, $seams ), 'asked, and nothing undone' );
		$this->assertSame( $restored, $this->site() );

		// Answered "undo" again, not read again: a new asking, and neither answer stands.
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'undo' ) );
		$this->assertSame( $first, Plugin::instance()->jobs()->find( $job->id )->options[ \WPCheckpoint\Jobs\JobRepository::ANSWERED ][ SwapStep::UNVERIFIED_QUESTION ] ?? null, 'the control: this answer was given to the first asking' );
		$this->proof_waits = array();
		$this->unread_tick( $job );
		$twice = Plugin::instance()->jobs()->find( $job->id );
		$this->assertAskedAgain( $twice, SwapStep::UNVERIFIED_QUESTION, SwapStep::UNVERIFIED_UNREAD_KIND, 2, 'not read a second time' );
		$second = (string) $twice->cursor['ask'];
		$this->assertNotSame( $first, $second, 'a new asking each time' );
		$this->assertSame( $restored, $this->site() );
		$this->question_not_written( $twice );
		$seams             = count( $this->seams );
		$this->proof_waits = array();
		$again             = $this->through( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::PAUSED, $again->status, 'neither of the two answers to undo is taken: ' . $again->last_error );
		$this->assertSame( $second, (string) $again->cursor['ask'] );
		$this->assertSame( array( 'asked' ), array_slice( $this->seams, $seams ) );
		$this->assertSame( $restored, $this->site(), 'nothing undone' );

		// Answered "keep": the restore is completed, the restored site in place.
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'keep' ) );
		$done = $this->through( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertRestored( $before );
		$this->assertSame( array(), $this->maintenance_files() );
		$this->assertContains( 'exited', $this->seams, 'the control: the seams of this run are recorded' );
		$this->assertNotContains( 'table_back', $this->seams, 'nothing was put back' );
	}

	public function test_an_undo_asked_again_and_answered_undo_is_made_once_the_connection_reads(): void {
		list( $job, $before ) = $this->undo_not_read();
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'undo' ) );
		$seams             = count( $this->seams );
		$this->proof_waits = array();
		$done              = $this->through( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertUndone( $done );
		$this->assertSame( array(), $this->proof_waits, 'read at once' );
		$this->assertContains( 'table_back', array_slice( $this->seams, $seams ), 'the control: an undo that goes on passes seams' );
		$this->assertSame( $before, $this->site(), 'the site as it was' );
	}

	public function test_an_undo_asked_again_and_not_answered_for_seven_days_keeps_the_site(): void {
		global $wpdb;
		list( $job, $before ) = $this->undo_not_read();
		$wpdb->update( \WPCheckpoint\Jobs\JobRepository::table(), array( 'updated_at' => time() - 8 * 86400 ), array( 'id' => $job->id ) );
		$wpdb->query( 'COMMIT' );
		Plugin::instance()->jobs()->reap();
		$kept = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( array(), $kept->questions, 'answered' );
		$this->assertSame( 'keep', $kept->options['answers'][ SwapStep::UNVERIFIED_QUESTION ] ?? null );
		$this->assertSame( (string) $job->cursor['ask'], $kept->options[ \WPCheckpoint\Jobs\JobRepository::ANSWERED ][ SwapStep::UNVERIFIED_QUESTION ] ?? null, 'given to the asking that stands' );
		$done = $this->through( $kept );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertRestored( $before );
	}

	/**
	 * The job's row, every column, as the database has it.
	 *
	 * @param int $id Job id.
	 * @return array<string, mixed>
	 */
	private function whole_row( int $id ): array {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . \WPCheckpoint\Jobs\JobRepository::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public function test_an_answer_left_in_the_options_is_not_taken_for_the_first_asking_nor_by_a_run_that_died_before_the_question_was_written(): void {
		// The options hold an answer to this very question from before it was asked (an earlier asking of the job).
		$job    = $this->at_swap( array( 'answers' => array( SwapStep::UNVERIFIED_QUESTION => 'undo' ) ) );
		$before = $this->site();
		// The row as a run that dies at the seam leaves it: read there, while the step runs.
		$recorded                                 = null;
		$this->at_seam['unverified_ask_recorded'] = static function () use ( $job, &$recorded ): void {
			$recorded = Plugin::instance()->jobs()->find( $job->id );
		};
		$paused        = $this->asked( $job ); // Asked: the answer in the options was not taken (it would have undone the swap).
		$this->at_seam = array();
		$this->assertSame( 'undo', $paused->options['answers'][ SwapStep::UNVERIFIED_QUESTION ] ?? null, 'the control: the answer is in the options' );
		$ask = (string) ( $paused->cursor['ask'] ?? '' );
		$this->assertNotSame( '', $ask, 'the first asking records itself' );
		$this->assertArrayNotHasKey( 'unread', $paused->cursor, 'a first asking, not one asked again' );
		$this->assertSame( SwapStep::UNVERIFIED_KIND, $paused->questions[0]['kind'] ?? '' );
		$this->assertInstanceOf( Job::class, $recorded, 'the control: the row was read at the seam' );
		$this->assertSame( array( Job::RUNNING, array() ), array( $recorded->status, $recorded->questions ), 'the control: read before the question was written' );
		$this->assertSame( $ask, $recorded->cursor['ask'] ?? null, 'the asking is in the row before the question is' );
		$this->assertRestored( $before );

		// A run that died between the two writes: the next one asks, as the same asking; nothing is undone.
		$this->question_not_written( $paused );
		$seams = count( $this->seams );
		$again = $this->through( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::PAUSED, $again->status, 'the answer left in the options is not taken: ' . $again->last_error );
		$this->assertSame( array( SwapStep::UNVERIFIED_QUESTION ), array_column( $again->questions, 'id' ) );
		$this->assertSame( $ask, $again->cursor['ask'] ?? null, 'the same asking: nothing new was recorded' );
		$this->assertSame( array( 'asked' ), array_slice( $this->seams, $seams ), 'asked, and nothing undone' );
		$this->assertRestored( $before );

		// An answer given to this asking is taken.
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'keep' ) );
		$this->assertSame( $ask, Plugin::instance()->jobs()->find( $job->id )->options[ \WPCheckpoint\Jobs\JobRepository::ANSWERED ][ SwapStep::UNVERIFIED_QUESTION ] ?? null, 'recorded as given to it' );
		$done = $this->through( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertRestored( $before );
	}

	public function test_a_job_asked_before_every_asking_recorded_itself_is_asked_again_and_then_takes_the_answer(): void {
		global $wpdb;
		$before = $this->site();
		$job    = $this->at_swap();
		$paused = $this->asked( $job );
		$after  = $this->site();
		// The row as an earlier version left it: asking, its cursor without an asking.
		$cursor = $paused->cursor;
		$this->assertArrayHasKey( 'ask', $cursor, 'the control: there is one to take out' );
		unset( $cursor['ask'] );
		$wpdb->update( \WPCheckpoint\Jobs\JobRepository::table(), array( 'cursor_json' => wp_json_encode( $cursor ) ), array( 'id' => $job->id ) );
		$wpdb->query( 'COMMIT' );
		$this->swap_parts['verify'] = static function (): bool {
			return true; // The site as put back passes its check.
		};
		$this->retype( $job );
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'undo' ) );
		$answered = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( 'undo', $answered->options['answers'][ SwapStep::UNVERIFIED_QUESTION ] ?? null, 'the control: answered' );
		$this->assertArrayNotHasKey( SwapStep::UNVERIFIED_QUESTION, (array) ( $answered->options[ \WPCheckpoint\Jobs\JobRepository::ANSWERED ] ?? array() ), 'given to no asking: the cursor recorded none' );
		$seams = count( $this->seams );
		$again = $this->through( $answered );
		$this->assertSame( Job::PAUSED, $again->status, 'asked again rather than undone on an answer given to no asking: ' . $again->last_error );
		$this->assertSame( SwapStep::UNVERIFIED_KIND, $again->questions[0]['kind'] ?? '', 'as the question it is' );
		$this->assertNotSame( '', (string) ( $again->cursor['ask'] ?? '' ), 'with an asking recorded now' );
		$this->assertSame( array( 'unverified_ask_recorded', 'asked' ), array_slice( $this->seams, $seams ), 'recorded, asked, nothing undone' );
		$this->assertSame( $after, $this->site(), 'the restored site stays' );
		// Answered again: taken.
		Plugin::instance()->job_actions()->answer( $job->id, array( SwapStep::UNVERIFIED_QUESTION => 'undo' ) );
		$done = $this->through( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertUndone( $done );
		$this->assertSame( $before, $this->site(), 'the site as it was' );
	}

	public function test_an_undo_asked_again_is_not_cancelled_or_retried_and_a_failure_there_retried_asks_again(): void {
		list( $job, , $restored ) = $this->undo_not_read();
		$row                      = $this->whole_row( $job->id );
		$this->assertSame( Job::PAUSED, $row['status'] ?? null, 'the control: the row is read' );

		// Cancel: refused, said as what the job waits for, nothing written.
		$cancel = Plugin::instance()->job_actions()->cancel( $job->id );
		$this->assertSame( 'restored_asks', $cancel['reason'] ?? null );
		$this->assertContains( 'restored_asks', \WPCheckpoint\Jobs\JobActions::CANCEL_REFUSED );
		$this->assertStringContainsString( 'the restore asks whether to keep it: cancelling the job cannot change the site back', \WPCheckpoint\Rest\JobsController::cancel_message( 'restored_asks' ) );
		$this->assertFalse( $cancel['cleaned'] );
		$this->assertSame( $row, $this->whole_row( $job->id ), 'the row is as it was' );

		// Retry: refused (it has not failed), nothing written.
		$refused = null;
		try {
			Plugin::instance()->job_actions()->retry( $job->id );
		} catch ( \WPCheckpoint\Jobs\InvalidTransition $e ) {
			$refused = $e;
		}
		$this->assertNotNull( $refused, 'a job that asks is not retried' );
		$this->assertSame( $row, $this->whole_row( $job->id ), 'the row is as it was' );
		$this->assertSame( $restored, $this->site() );

		// Failed where it asks again (a run that could not take the maintenance file down, say), then retried: the
		// asking and its count stay, the question is asked again as the same asking, the answer that did not stand
		// is not taken.
		$this->question_not_written( $job );
		$this->set_row(
			$job->id,
			array(
				'status'       => Job::FAILED,
				'last_error'   => 'simulated',
				'finished_at'  => time(),
				'lock_token'   => '',
				'locked_until' => 0,
			)
		);
		$this->assertNotNull( Plugin::instance()->job_actions()->retry( $job->id ) );
		$retried = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::QUEUED, $retried->status, 'the control: retried' );
		$this->assertSame( array( $job->cursor['ask'], 1 ), array( $retried->cursor['ask'] ?? null, $retried->cursor['unread'] ?? null ), 'the retry keeps the asking' );
		$this->assertSame( 'undo', $retried->options['answers'][ SwapStep::UNVERIFIED_QUESTION ] ?? null, 'the control: the answer is still in the options' );
		$seams = count( $this->seams );
		$again = $this->through( $retried );
		$this->assertSame( Job::PAUSED, $again->status, (string) $again->last_error );
		$this->assertSame( SwapStep::UNVERIFIED_UNREAD_KIND, $again->questions[0]['kind'] ?? '' );
		$this->assertSame( $job->cursor['ask'], $again->cursor['ask'] ?? null );
		$this->assertSame( array( 'asked' ), array_slice( $this->seams, $seams ), 'asked, nothing undone' );
		$this->assertSame( $restored, $this->site() );
	}

	public function test_the_uninstall_takes_a_site_for_kept_only_on_an_answer_given_to_the_asking_that_stands(): void {
		$job    = $this->at_swap();
		$paused = $this->asked( $job );
		$ask    = (string) $paused->cursor['ask'];
		// Paused with no question (answered and not run yet, or a run that died before it wrote the question), "keep"
		// in the options from another asking: not a site that was kept. The step asks again.
		$options                                      = $paused->options;
		$options['answers']                           = array( SwapStep::UNVERIFIED_QUESTION => 'keep' );
		$options[ \WPCheckpoint\Jobs\JobRepository::ANSWERED ] = array( SwapStep::UNVERIFIED_QUESTION => 'another asking' );
		$this->set_row(
			$job->id,
			array(
				'questions_json' => null,
				'options_json'   => wp_json_encode( $options ),
			)
		);
		$held = Uninstaller::holding();
		$this->assertSame( 1, $held['all'] ?? null, 'the control: the job is seen holding the site' );
		$this->assertSame( array(), $held['kept'] ?? null, 'not taken for kept' );
		$this->assertStringNotContainsString( 'its restored site was kept', Uninstaller::held_back( $held ) );
		$this->assertStringContainsString( 'a restore holds the site changed', Uninstaller::held_back( $held ) );
		// Given to the asking the cursor records: kept, as the step reads it.
		$options[ \WPCheckpoint\Jobs\JobRepository::ANSWERED ] = array( SwapStep::UNVERIFIED_QUESTION => $ask );
		$this->set_row( $job->id, array( 'options_json' => wp_json_encode( $options ) ) );
		$held = Uninstaller::holding();
		$this->assertSame( array( $job->id ), $held['kept'] ?? null );
		$this->assertStringContainsString( 'its restored site was kept', Uninstaller::held_back( $held ) );
		$done = $this->through( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::COMPLETED, $done->status, 'and the step takes it too: ' . $done->last_error );
	}

	/**
	 * Set columns of a job's row.
	 *
	 * @param int                  $id     Job id.
	 * @param array<string, mixed> $values Column => value.
	 */
	private function set_row( int $id, array $values ): void {
		global $wpdb;
		$wpdb->update( \WPCheckpoint\Jobs\JobRepository::table(), $values, array( 'id' => $id ) );
		$wpdb->query( 'COMMIT' );
	}
}
