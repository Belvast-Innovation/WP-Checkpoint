<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\Residue;
use WPCheckpoint\Jobs\RestorePlatformStep;
use WPCheckpoint\Jobs\TempTables;
use WPCheckpoint\Plugin;
use WPCheckpoint\Support\Directories;
use WPCheckpoint\Tests\Fixtures\Restore\RestoreTestCase;

/**
 * Restoring onto a Windows server is refused in this version, first, before
 * anything of the restore is read, probed or written.
 */
final class RestorePlatformTest extends RestoreTestCase {

	/**
	 * A restore job whose platform check sees this operating system family.
	 */
	private function restore_on( string $family, string $base, $engine = null ): Job {
		$type = 'restore_on_' . strtolower( $family ) . '_' . bin2hex( random_bytes( 2 ) );
		$this->register(
			$type,
			self::restore_steps_with(
				new RestorePlatformStep(
					static function () use ( $family ): string {
						return $family;
					},
					null === $engine ? null : static function () use ( $engine ) {
						return '' === $engine ? null : $engine;
					}
				)
			)
		);
		return Plugin::instance()->jobs()->create( $type, self::$admin_id, array(), array( 'base' => $base ) );
	}

	/**
	 * What a restore makes: its work directory, its temporary tables, its staging and probes next to the site.
	 *
	 * @return array{work: bool, tables: string[], site: int}
	 */
	private static function made( Job $job ): array {
		global $wpdb;
		return array(
			'work'   => is_dir( Residue::work_dir( $job->storage_path, $job->id ) ),
			'tables' => (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( TempTables::job_prefix( $job->storage_token, $job->id ) ) . '%' ) ),
			'site'   => count( Residue::scan_site( Residue::site_dirs( ScanRoots::site_directories() ), Directories::own_tokens() ) ),
		);
	}

	public function test_a_jobs_table_that_is_not_innodb_is_refused_before_anything_is_made(): void {
		$base = $this->backup( self::site_tables(), null, null, array( 'files' => array( 'wp-content/uploads/a.txt' => 'a' ) ) );
		// As the step reads it: another engine is refused for good, before the restore makes anything.
		$job = $this->run_restore( $this->restore_on( 'Linux', $base, 'myisam' ) );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'The jobs table is myisam, not InnoDB: a restore cannot lock its job row before it writes. Convert the table to InnoDB', (string) $job->last_error );
		$this->assertSame( Job::FAILURE_FINAL, $job->failure_kind, 'retrying cannot change it' );
		$this->assertSame( array( 'work' => false, 'tables' => array(), 'site' => 0 ), self::made( $job ), 'nothing of the restore was made' );
		// From the table itself: the real jobs table MyISAM, the schema's conversion refused (as without the ALTER
		// privilege), is refused the same way by the step reading the engine on its own.
		global $wpdb;
		$table  = \WPCheckpoint\Support\Schema::jobs_table();
		$broken = static function ( $sql ) {
			return 0 === strpos( (string) $sql, 'ALTER TABLE' ) && false !== stripos( (string) $sql, 'ENGINE=InnoDB' ) ? 'ALTER TABLE no_such_table ENGINE=InnoDB' : $sql;
		};
		try {
			$this->assertNotFalse( $wpdb->query( "ALTER TABLE {$table} ENGINE=MyISAM" ), $wpdb->last_error );
			add_filter( 'query', $broken );
			$job = $this->run_restore( $this->restore_on( 'Linux', $base ) );
			$this->assertSame( Job::FAILED, $job->status );
			// The step's own text, not the fence's (which refuses the same table after the import, with work made).
			$this->assertStringContainsString( 'The jobs table is myisam, not InnoDB: a restore cannot lock its job row before it writes. Convert the table to InnoDB', (string) $job->last_error, 'read from the table, by the step' );
			$this->assertSame( Job::FAILURE_FINAL, $job->failure_kind );
			$this->assertSame( array( 'work' => false, 'tables' => array(), 'site' => 0 ), self::made( $job ), 'nothing of the restore was made' );
		} finally {
			remove_filter( 'query', $broken );
			$this->assertNotFalse( $wpdb->query( "ALTER TABLE {$table} ENGINE=InnoDB" ), 'the jobs table could not be put back: ' . $wpdb->last_error );
		}
		// The control: InnoDB (the table as the schema makes it) goes past the check.
		$this->assertSame( 'innodb', \WPCheckpoint\Support\Schema::jobs_table_engine(), 'the control: the table as the schema makes it' );
		$job = $this->run_restore( $this->restore_on( 'Linux', $base ) );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->last_error );
	}

	public function test_a_windows_server_is_refused_before_anything_is_made_and_another_goes_on(): void {
		$base = $this->backup( self::site_tables(), null, null, array( 'files' => array( 'wp-content/uploads/a.txt' => 'a' ) ) );

		$job = $this->run_restore( $this->restore_on( 'Windows', $base ) );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'This version of WP Checkpoint cannot restore onto a Windows server yet. Backups and exports are not affected.', (string) $job->last_error );
		$this->assertSame( Job::FAILURE_FINAL, $job->failure_kind, 'retrying cannot change it' );
		$this->assertSame(
			array(
				'work'   => false,
				'tables' => array(),
				'site'   => 0,
			),
			self::made( $job ),
			'nothing of the restore was made'
		);

		// The control: the same restore on Linux goes past the check, and the same observation sees what it made.
		$job = $this->run_restore( $this->restore_on( 'Linux', $base ) );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->last_error );
		$made = self::made( $job );
		$this->assertTrue( $made['work'], 'its work directory' );
		$this->assertNotSame( array(), $made['tables'], 'its temporary tables' );
	}

	/**
	 * A restore whose platform check waits as the test says between the reads of its proof.
	 */
	private function restore_pausing( string $base, callable $pause ): Job {
		$type = 'restore_pausing_' . bin2hex( random_bytes( 2 ) );
		$this->register( $type, self::restore_steps_with( new RestorePlatformStep( null, null, null, $pause ) ) );
		return Plugin::instance()->jobs()->create( $type, self::$admin_id, array(), array( 'base' => $base ) );
	}

	/**
	 * Ticks whose writes through $wpdb stay in the test's open transaction until they are over: the restore's own
	 * connection, made with wp-config.php's settings, does not read them (as when a database drop-in sends WordPress
	 * elsewhere, or a replica is behind). Until the job is no longer queued or running.
	 *
	 * @return array{0: Job, 1: int} The job, and the ticks made.
	 */
	private function unread_ticks( Job $job ): array {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$runner = Plugin::instance()->runner();
		for ( $i = 0; $i < 30; $i++ ) {
			$now = Plugin::instance()->jobs()->find( $job->id );
			if ( ! in_array( $now->status, array( Job::QUEUED, Job::RUNNING ), true ) ) {
				break;
			}
			$runner->tick( $job->id, microtime( true ) );
		}
		$wpdb->query( 'COMMIT' );
		return array( Plugin::instance()->jobs()->find( $job->id ), $i );
	}

	public function test_a_connection_that_does_not_read_what_wordpress_wrote_fails_before_anything_is_made_each_time_and_a_retry_that_reads_it_goes_on(): void {
		global $wpdb;
		$base  = $this->backup( self::site_tables(), null, null, array( 'files' => array( 'wp-content/uploads/a.txt' => 'a' ) ) );
		$waits = array();
		$job   = $this->restore_pausing(
			$base,
			static function ( int $milliseconds ) use ( &$waits ): void {
				$waits[] = $milliseconds;
			}
		);
		$nothing = array(
			'work'   => false,
			'tables' => array(),
			'site'   => 0,
		);
		$failure = 'Step "' . RestorePlatformStep::ID . '": NotReadBack: ' . \WPCheckpoint\Restore\SameData::REFUSAL;
		// Not read, twice: the same failure each time, one a person can retry, and nothing made.
		foreach ( array( 'the first time', 'retried, not read again' ) as $round => $when ) {
			if ( $round > 0 ) {
				$this->assertNotNull( Plugin::instance()->job_actions()->retry( $job->id ), $when );
			}
			$waits            = array();
			list( $now, $i ) = $this->unread_ticks( $job );
			$this->assertSame( $nothing, self::made( $now ), $when . ': nothing of the restore was made (the job is ' . $now->status . ' at ' . $now->step . ' after ' . $i . ' ticks: ' . $now->last_error . ')' );
			$this->assertSame( array(), (array) $wpdb->get_col( $wpdb->prepare( 'SELECT job_id FROM `' . $wpdb->base_prefix . \WPCheckpoint\Restore\SwapPlan::TABLE . '` WHERE job_id = %d', $job->id ) ), $when . ': no row of a plan' );
			$this->assertSame( Job::FAILED, $now->status, $when );
			$this->assertSame( $failure, (string) $now->last_error, $when );
			$this->assertSame( '', (string) $now->failure_kind, $when . ': not read in a given time is no proof, it is not final' );
			$this->assertTrue( $now->can_retry(), $when );
			$this->assertSame( \WPCheckpoint\Restore\SameData::WAITS_MS, $waits, $when . ': after every read, in one tick' );
			$this->assertSame( 1, $i, $when . ': one tick' );
		}

		// Retried and read: the restore goes on from the check, without a wait, and the same observation sees what it made.
		$this->assertNotNull( Plugin::instance()->job_actions()->retry( $job->id ) );
		$waits = array();
		$done  = $this->run_restore( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		$this->assertSame( array(), $waits, 'read at once' );
		$made = self::made( $done );
		$this->assertTrue( $made['work'], 'its work directory' );
		$this->assertNotSame( array(), $made['tables'], 'its temporary tables' );
	}

	public function test_a_connection_that_reads_it_late_goes_on(): void {
		global $wpdb;
		$base  = $this->backup( self::site_tables(), null, null, array( 'files' => array( 'wp-content/uploads/a.txt' => 'a' ) ) );
		$waits = array();
		// What WordPress wrote arrives at the other connection during the second wait.
		$job = $this->restore_pausing(
			$base,
			static function ( int $milliseconds ) use ( &$waits, $wpdb ): void {
				$waits[] = $milliseconds;
				if ( 2 === count( $waits ) ) {
					$wpdb->query( 'COMMIT' );
					$wpdb->query( 'SET autocommit = 1' );
				}
			}
		);
		try {
			Plugin::instance()->runner()->tick( $job->id, microtime( true ) );
		} finally {
			$wpdb->query( 'SET autocommit = 0' );
		}
		$this->assertSame( array_slice( \WPCheckpoint\Restore\SameData::WAITS_MS, 0, 2 ), $waits, 'read at the third read' );
		$job = $this->run_restore( $job );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->last_error );
		$this->assertSame( array_slice( \WPCheckpoint\Restore\SameData::WAITS_MS, 0, 2 ), $waits, 'and not asked again' );
	}
}
