<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Jobs\DatabaseImportStep;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Plugin;
use WPCheckpoint\Restore\ImportSession;
use WPCheckpoint\Standalone\Credentials;
use WPCheckpoint\Tests\Fixtures\Restore\RestoreTestCase;

/**
 * The engine a table was created with is read back from the server before
 * anything is inserted: a CREATE TABLE that names no engine gets the
 * session's default, which the statement itself does not show.
 */
final class RestoreCreatedEngineTest extends RestoreTestCase {

	/** @var string */
	private $table;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->table = $wpdb->base_prefix . 'wpce_plain';
		$this->create( $this->table, '(`id` int NOT NULL, `v` varchar(10), PRIMARY KEY (`id`)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4' );
		$wpdb->query( "INSERT INTO `{$this->table}` VALUES (1, 'a'), (2, 'b')" );
		$this->assertSame( '', $wpdb->last_error );
	}

	/**
	 * Restore a backup whose CREATE TABLE of the test's table names no engine, on a session with this default.
	 *
	 * @param string|null $default The session's default engine; null to leave the server's.
	 */
	private function restore_with_default( $default, string $options = ') DEFAULT' ): Job {
		$table = $this->table;
		$base  = $this->backup(
			array_merge( self::site_tables(), array( $table ) ),
			function ( string $name, array $chunks ) use ( $table, $options ): array {
				if ( $name === $table ) {
					$before    = $chunks[0];
					$chunks[0] = str_replace( ') ENGINE=MyISAM DEFAULT', $options, $before );
					$this->assertNotSame( $before, $chunks[0], 'the control: the statement named its engine and no longer does' );
				}
				return $chunks;
			}
		);
		$type  = 'restore_engine_' . bin2hex( random_bytes( 3 ) );
		$this->register(
			$type,
			self::restore_steps_with(
				new DatabaseImportStep(
					static function () use ( $default ): ImportSession {
						$session = ImportSession::open( Credentials::from_wordpress() );
						if ( null !== $default ) {
							$session->run( 'SET SESSION default_storage_engine = ' . $default );
						}
						return $session;
					}
				)
			)
		);
		return $this->run_restore( Plugin::instance()->jobs()->create( $type, self::$admin_id, array(), array( 'base' => $base ) ) );
	}

	public function test_a_table_the_server_made_with_an_engine_outside_the_list_is_not_imported_into(): void {
		global $wpdb;
		$job = $this->restore_with_default( 'MRG_MyISAM' );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'the database server created the table with the engine mrg_myisam', (string) $job->last_error );
		$this->assertStringContainsString( $this->table, (string) $job->last_error );
		$this->assertSame( array( array( '1', 'a' ), array( '2', 'b' ) ), $wpdb->get_results( "SELECT * FROM `{$this->table}` ORDER BY id", ARRAY_N ), 'the live table is as it was' );
	}

	public function test_a_versioned_comment_is_resolved_for_this_server_by_the_preflight_and_by_the_import(): void {
		global $wpdb;
		// One comment every supported server runs, one none does. Both steps read the statement: with no server to
		// resolve them for, either would refuse it.
		$job = $this->restore_with_default( null, ') ENGINE=MyISAM /*!40101 COMMENT=\'from a comment\' */ /*!999999 COMMENT=\'never\' */ DEFAULT' );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->last_error );
		$temporary = $this->temporary_names( $job )[ $this->table ];
		$this->assertSame( 'from a comment', $wpdb->get_var( $wpdb->prepare( 'SELECT TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $temporary ) ) );
	}

	public function test_the_same_backup_is_imported_where_the_default_is_an_engine_of_the_list(): void {
		// The control: the refusal above is about the engine, not about a statement without one.
		$job = $this->restore_with_default( 'MyISAM' );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->last_error );
	}
}
