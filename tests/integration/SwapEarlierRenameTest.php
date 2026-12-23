<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\JobRepository;
use WPCheckpoint\Jobs\SwapCheckStep;
use WPCheckpoint\Jobs\TickResult;
use WPCheckpoint\Plugin;
use WPCheckpoint\Restore\EarlierRename;
use WPCheckpoint\Restore\ImportSession;
use WPCheckpoint\Restore\SwapPlan;
use WPCheckpoint\Restore\SwapRules;
use WPCheckpoint\Standalone\Connection;
use WPCheckpoint\Standalone\Credentials;
use WPCheckpoint\Tests\Fixtures\Restore\SwapTestCase;

/**
 * The swap and a RENAME that is not this run's own: one whose connection was lost while the server went on with it
 * (the listing shows the tables as they were until it ends), and tables that are not where the put-back left them
 * when it is about to be recorded.
 */
final class SwapEarlierRenameTest extends SwapTestCase {

	/**
	 * Connections of the test, closed at its end.
	 *
	 * @var \mysqli[]
	 */
	private $opened = array();

	public function tear_down(): void {
		foreach ( $this->opened as $db ) {
			@mysqli_query( $db, 'ROLLBACK' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a test: the connection may be gone.
			@mysqli_close( $db ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a test.
		}
		$this->opened = array();
		parent::tear_down();
	}

	/**
	 * A connection of the test's own to the site's database.
	 *
	 * @param int $read Seconds a read may take.
	 * @return \mysqli
	 */
	private function connection( int $read = 30 ): \mysqli {
		$db             = Connection::connect( Credentials::from_wordpress(), 10, $read );
		$this->opened[] = $db;
		return $db;
	}

	/**
	 * The other connections at a RENAME TABLE now, as the swap asks.
	 *
	 * @return int[]
	 */
	private static function renaming(): array {
		$db = ImportSession::open( Credentials::from_wordpress() );
		try {
			return EarlierRename::running( $db );
		} finally {
			$db->close();
		}
	}

	/**
	 * A run sent the tables' RENAME and lost its connection while the server still had the statement (here: held up
	 * by a transaction that read one of the tables; the connection's read gave up after a second). The next run lists
	 * the tables as they were before the swap. It decides nothing from that: it waits, with the swap as recorded, and
	 * once the statement has ended it goes on from what the statement did.
	 */
	public function test_a_rename_still_at_the_server_is_waited_out_before_anything_is_decided_from_a_listing(): void {
		global $wpdb;
		$job    = $this->at_swap();
		$before = $this->site();
		$plan   = $this->plan_of( $job );
		$this->killed_at( $job, 'batch_recorded', 1 );
		$this->assertSame( 'rename', Plugin::instance()->jobs()->find( $job->id )->cursor['phase'] ?? '', 'the control: the rename was recorded, and not sent' );
		$this->assertSame( 'live', $this->site()['tables']['swt_keep'][0]['v'] );
		$batches = SwapRules::batches( $plan['tables'], SwapRules::MAX_BATCH );
		$this->assertCount( 1, $batches );
		$this->assertSame( array(), self::renaming(), 'the control: nothing is renaming yet' );

		$holder = $this->connection();
		mysqli_query( $holder, 'SET autocommit = 0' );
		$this->assertNotFalse( mysqli_query( $holder, "SELECT * FROM `{$wpdb->prefix}swt_keep`" ) );
		$lost = $this->connection( 1 );
		mysqli_query( $lost, 'SET SESSION lock_wait_timeout = 300' );
		$sent  = @mysqli_query( $lost, $batches[0]['sql'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a test: the read gives up.
		$errno = (int) mysqli_errno( $lost );
		$this->assertFalse( $sent );
		$this->assertContains( $errno, array( 2006, 2013 ), 'the connection was lost while the statement ran' );
		$this->assertCount( 1, self::renaming(), 'the control: the server still has the statement' );

		// The run after it: nothing decided, nothing put back, nothing recorded.
		$result = $this->cli_tick( $job );
		$now    = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( TickResult::WAITING, $result->status, $result->message . ' / ' . $now->last_error );
		$this->assertStringContainsString( 'still renaming tables on the database server', $result->message );
		$this->assertSame( 'rename', $now->cursor['phase'] ?? '', 'the swap as it was recorded' );
		$this->assertSame( Job::SITE_CHANGING, $now->site_state );
		$this->assertNotContains( 'rollback', $this->seams, 'it did not start to put the site back' );
		$this->assertFileExists( $this->abspath . '/.maintenance' );

		// What held the statement up goes away, and it ends on its own.
		mysqli_query( $holder, 'COMMIT' );
		for ( $i = 0; $i < 100 && array() !== self::renaming(); $i++ ) {
			usleep( 100000 );
		}
		$this->assertSame( array(), self::renaming(), 'the statement ended' );
		$this->assertSame( 'backup', $this->site()['tables']['swt_keep'][0]['v'], 'the control: and it renamed the tables' );

		$done = $this->cli_run( $job );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertSame( Job::SITE_SWAPPED, $done->site_state );
		$this->assertRestored( $before );
	}

	/**
	 * Right before a put-back is recorded the tables are listed once more. One that is by then where the swap would
	 * have it (here: renamed by another connection after this run had put every table back) means nothing is
	 * recorded; the next run puts back what it finds, and only then is the site said to be as it was.
	 */
	public function test_a_put_back_is_not_recorded_while_a_table_is_not_where_it_was_before_the_swap(): void {
		global $wpdb;
		$this->swap_parts['batch'] = 1;
		$this->register_type();
		$job    = $this->at_swap();
		$before = $this->site();
		$plan   = $this->plan_of( $job );
		$entry  = null;
		foreach ( $plan['tables'] as $one ) {
			if ( $wpdb->prefix . 'swt_keep' === $one['live'] ) {
				$entry = $one;
			}
		}
		$this->assertNotNull( $entry );
		$this->assertSame( SwapPlan::TABLE_OF, $entry['kind'] );
		$this->assertTrue( (bool) $entry['had_live'] );
		// A table made under a restored name since the check: the last batch fails after the others were sent, and
		// the swap rolls back in the same tick (as SwapCrashTest's K16).
		$this->create( $wpdb->prefix . 'swt_new', '(id INT UNSIGNED NOT NULL PRIMARY KEY, v VARCHAR(20) NOT NULL) ENGINE=InnoDB' );
		$wpdb->query( 'COMMIT' );
		$before['tables']['swt_new'] = array();
		$other                       = $this->connection();
		$renamed                     = array();
		$this->at_seam['dirs_back']  = static function () use ( $other, $entry, &$renamed ): void {
			if ( array() === $renamed ) {
				$ok        = mysqli_query( $other, sprintf( 'RENAME TABLE `%1$s` TO `%2$s`, `%3$s` TO `%1$s`', $entry['live'], $entry['old'], $entry['stage'] ) );
				$renamed[] = false === $ok ? mysqli_error( $other ) : '';
			}
		};

		$result = $this->cli_tick( $job );
		$now    = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( array( '' ), $renamed, 'the control: the table was renamed behind the run, once every table was back' );
		$this->assertContains( 'table_back', $this->seams, 'the control: the run had put tables back' );
		$this->assertSame( TickResult::WAITING, $result->status, $result->message . ' / ' . $now->last_error );
		$this->assertStringContainsString( 'not all where they were before the swap', $result->message );
		$this->assertSame( 'rollback', $now->cursor['phase'] ?? '', 'not recorded as put back' );
		$this->assertNotContains( 'restored', $this->seams );
		$this->assertFileExists( $this->abspath . '/.maintenance' );
		$this->assertSame( 'backup', $this->site()['tables']['swt_keep'][0]['v'], 'the control: the restored table is under the live name' );

		unset( $this->at_seam['dirs_back'] );
		$done = $this->cli_run( $job );
		$this->assertSame( Job::FAILED, $done->status, (string) $done->last_error );
		$this->assertSame( Job::SITE_UNTOUCHED, $done->site_state );
		$this->assertSame( SwapCheckStep::ID, $done->cursor[ JobRepository::RETRY_FROM_KEY ] ?? null );
		$this->assertStringContainsString( 'the site is as it was before the restore', (string) $done->last_error );
		$this->assertSame( $before, $this->site(), 'the site is as it was' );
		$this->undo( $done );
		$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}swt_new`" );
	}
}
