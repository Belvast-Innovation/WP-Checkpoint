<?php

namespace WPCheckpoint\Tests\Integration;

use WP_UnitTestCase;
use WPCheckpoint\Tests\Fixtures\Leftovers;
use WPCheckpoint\Tests\Fixtures\Sandbox;

/**
 * The leftover check (tests/Fixtures/Leftovers.php) sees a real table of the restore's names and a real entry in the
 * temporary directory, and removes them: the control for every test that passes it by leaving nothing.
 */
final class LeftoversCheckTest extends WP_UnitTestCase {

	public function test_the_registered_check_watches_this_test_in_the_runs_own_temporary_directory(): void {
		$this->assertSame( self::class . '::' . __FUNCTION__, Leftovers::watching(), 'the listener in phpunit.xml.dist is on, and watching this test' );
		$this->assertNotSame( '', Leftovers::run_temp_dir(), 'the run has a temporary directory of its own (bin/test-integration.sh), so its entries are looked at' );
		$this->assertSame( Leftovers::run_temp_dir(), realpath( sys_get_temp_dir() ) );
	}

	public function test_it_sees_and_removes_a_real_table_and_a_real_temporary_entry(): void {
		global $wpdb;
		$table = 'wcptmpabcdef_1_beef_leftover_check';
		$other = 'wcpoldabcdef_1_beef_leftover_check';
		$dir   = Sandbox::make( 'leftover-check' );
		foreach ( array( $table, $other ) as $name ) {
			// On the connection itself: through wpdb a test's CREATE TABLE becomes a temporary table.
			$this->assertTrue( mysqli_query( $wpdb->dbh, "CREATE TABLE `{$name}` ( id int )" ), $name );
		}
		// A temporary table of the same form (what the core test case makes through wpdb) is gone with the connection.
		$temp = 'wcptmpabcdef_1_beef_leftover_temp';
		$this->assertTrue( mysqli_query( $wpdb->dbh, "CREATE TEMPORARY TABLE `{$temp}` ( id int )" ), $temp );
		$items = Leftovers::listing();
		mysqli_query( $wpdb->dbh, "DROP TEMPORARY TABLE IF EXISTS `{$temp}`" );
		$this->assertNotContains( 'table:' . $temp, $items, 'a temporary table is not listed' );
		$this->assertContains( 'table:' . $table, $items, 'the control: a base table of the same form is' );
		$this->assertContains( 'table:' . $other, $items );
		$this->assertContains( 'temp:' . Leftovers::run_temp_dir() . '/' . basename( $dir ), $items );

		Leftovers::removal( array( 'table:' . $table, 'table:' . $other, 'temp:' . Leftovers::run_temp_dir() . '/' . basename( $dir ) ) );
		$items = Leftovers::listing();
		$this->assertNotContains( 'table:' . $table, $items );
		$this->assertNotContains( 'table:' . $other, $items );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ( %s, %s )', $table, $other ) ), 'dropped' );
		clearstatcache();
		$this->assertDirectoryDoesNotExist( $dir );
	}

	public function test_the_plugins_option_rows_a_test_committed_are_put_back_as_they_were(): void {
		global $wpdb;
		$name   = 'wpcheckpoint_leftover_check';
		$before = \WPCheckpoint\Tests\Fixtures\OwnOptions::note();
		$this->assertArrayNotHasKey( 'o:' . $name, $before, 'the control: not there before' );
		// Committed, as a row is that a test wrote before a statement that commits.
		$wpdb->query( $wpdb->prepare( "INSERT INTO `{$wpdb->base_prefix}options` (option_name, option_value, autoload) VALUES (%s, 'left', 'no')", $name ) );
		$expect = array( 'added ' . $name );
		if ( is_multisite() ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->sitemeta} (site_id, meta_key, meta_value) VALUES (%d, %s, 'left')", get_current_network_id(), $name . '_network' ) );
			$expect[] = 'added ' . $name . '_network';
		}
		$wpdb->query( 'COMMIT' );
		try {
			$this->assertSame( $expect, \WPCheckpoint\Tests\Fixtures\OwnOptions::differences( $before, \WPCheckpoint\Tests\Fixtures\OwnOptions::note() ), 'the control: the rows are read' );
			$this->assertSame( $expect, \WPCheckpoint\Tests\Fixtures\OwnOptions::put_back( $before, 'the check of the put-back (LeftoversCheckTest)' ) );
			$this->assertSame( $before, \WPCheckpoint\Tests\Fixtures\OwnOptions::note(), 'as they were' );
			$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$wpdb->base_prefix}options` WHERE option_name = %s", $name ) ) );
			$this->assertSame( array(), \WPCheckpoint\Tests\Fixtures\OwnOptions::put_back( $before, 'nothing to put back' ), 'and nothing more to put back' );
			$this->assertArrayHasKey( 'the check of the put-back (LeftoversCheckTest)', \WPCheckpoint\Tests\Fixtures\OwnOptions::summary(), 'said when the run ends' );
			$this->assertArrayNotHasKey( 'nothing to put back', \WPCheckpoint\Tests\Fixtures\OwnOptions::summary() );
		} finally {
			$wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->base_prefix}options` WHERE option_name = %s", $name ) );
			if ( is_multisite() ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key = %s", $name . '_network' ) );
			}
			$wpdb->query( 'COMMIT' );
		}
	}

	public function test_it_sees_and_removes_a_real_sites_tables_and_on_a_network_its_row(): void {
		global $wpdb;
		// On the connection itself: through wpdb a test's CREATE TABLE becomes a temporary table, and its rows are rolled
		// back. Committed, as a site created with real tables is. Its id from the sites table's own counter (an id set
		// by hand would move the counter, and every later site's id, with it).
		$id = 424242;
		if ( is_multisite() ) {
			$this->assertTrue( mysqli_query( $wpdb->dbh, "INSERT INTO `{$wpdb->blogs}` ( site_id, domain, path ) VALUES ( 1, 'leftover.check', '/' )" ) );
			$id = (int) mysqli_insert_id( $wpdb->dbh );
			mysqli_query( $wpdb->dbh, 'COMMIT' );
		}
		$table = $wpdb->base_prefix . $id . '_leftover_check';
		$temp  = $wpdb->base_prefix . ( $id + 1 ) . '_leftover_check';
		$this->assertTrue( mysqli_query( $wpdb->dbh, "CREATE TABLE `{$table}` ( id int )" ), $table );
		// A site's temporary table (as the core test case makes them) is gone with the connection: not one left.
		$this->assertTrue( mysqli_query( $wpdb->dbh, "CREATE TEMPORARY TABLE `{$temp}` ( id int )" ), $temp );
		$items = Leftovers::listing();
		mysqli_query( $wpdb->dbh, "DROP TEMPORARY TABLE IF EXISTS `{$temp}`" );
		$this->assertNotContains( 'site-table:' . $temp, $items, 'a temporary table is not listed' );
		$this->assertContains( 'site-table:' . $table, $items, 'the control: a base table of the same form is' );
		$this->assertNotContains( 'site-table:' . $wpdb->posts, $items, 'the main site\'s tables are not a site\'s' );
		if ( is_multisite() ) {
			$this->assertContains( 'site:' . $id, $items );
			$this->assertNotContains( 'site:' . get_main_site_id(), $items, 'nor is the main site' );
		}

		$own = is_multisite() ? array( 'site-table:' . $table, 'site:' . $id ) : array( 'site-table:' . $table );
		Leftovers::removal( $own );
		$items = Leftovers::listing();
		$this->assertSame( array(), array_values( array_intersect( $own, $items ) ) );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $table ) ), 'dropped' );
		if ( is_multisite() ) {
			$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->blogs} WHERE blog_id = %d", $id ) ), 'its row deleted' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the sites table.
			$this->assertNotNull( get_site( get_main_site_id() ), 'the control: the main site is there' );
		}
		$this->assertContains( $wpdb->posts, (array) $wpdb->get_col( 'SHOW TABLES' ), 'the control: the main site\'s tables are kept' );
	}

	public function test_on_the_tests_database_an_earlier_runs_fixture_table_is_named_then_dropped_and_no_table_of_wordpress_or_the_plugin(): void {
		global $wpdb;
		$table = $wpdb->base_prefix . 'swt_leftover_check';
		$this->assertTrue( mysqli_query( $wpdb->dbh, "CREATE TABLE `{$table}` ( id int )" ), $table );
		$said    = array();
		$there   = null;
		$dropped = array();
		try {
			$dropped = Leftovers::start_cleanup(
				$wpdb,
				static function ( string $text ) use ( &$said, &$there, $wpdb, $table ): void {
					$said[] = $text;
					$there  = in_array( $table, (array) $wpdb->get_col( 'SHOW TABLES' ), true );
				}
			);
		} finally {
			mysqli_query( $wpdb->dbh, "DROP TABLE IF EXISTS `{$table}`" );
		}
		$this->assertSame( array( $table ), $dropped, 'dropped: the only one there' );
		$this->assertCount( 1, $said );
		$this->assertStringContainsString( "Dropping the tables an earlier run left that are neither WordPress's nor this plugin's:\n  " . $table, $said[0] );
		$this->assertTrue( $there, 'named while it was still there' );
		$this->assertNotContains( $table, (array) $wpdb->get_col( 'SHOW TABLES' ), 'dropped' );
		foreach ( array( $wpdb->posts, $wpdb->users, $wpdb->options, $wpdb->base_prefix . 'wpcheckpoint_fence', $wpdb->base_prefix . 'wpcheckpoint_swap_plan' ) as $known ) {
			$this->assertContains( $known, (array) $wpdb->get_col( 'SHOW TABLES' ), 'the control: there, and kept' );
		}
	}

	public function test_on_another_database_nothing_is_dropped_and_the_reason_is_said(): void {
		global $wpdb;
		$name = 'wpc_leftovers_not_tests';
		$this->assertTrue( mysqli_query( $wpdb->dbh, "CREATE DATABASE `{$name}`" ), 'a database of this test' );
		try {
			$other = new \wpdb( DB_USER, DB_PASSWORD, $name, DB_HOST );
			$other->set_prefix( $wpdb->base_prefix );
			$this->assertTrue( (bool) $other->query( "CREATE TABLE `{$wpdb->base_prefix}swt_other` ( id int )" ), 'a fixture-like table there' );
			$this->assertSame( array( 'table:' . $wpdb->base_prefix . 'swt_other' ), Leftovers::stray_listing( $other ), 'the control: listed as one an earlier run would leave' );
			$said    = array();
			$dropped = Leftovers::start_cleanup(
				$other,
				static function ( string $text ) use ( &$said ): void {
					$said[] = $text;
				}
			);
			$this->assertSame( array(), $dropped );
			$this->assertCount( 1, $said );
			$this->assertStringContainsString( 'the connection is to the database "' . $name . '", not to wp-env\'s tests database "tests-wordpress". Nothing was dropped.', $said[0] );
			$this->assertContains( $wpdb->base_prefix . 'swt_other', (array) $other->get_col( 'SHOW TABLES' ), 'still there' );
			$other->close();
		} finally {
			mysqli_query( $wpdb->dbh, "DROP DATABASE IF EXISTS `{$name}`" );
		}
	}

	public function test_on_another_database_a_sites_tables_are_not_removed(): void {
		global $wpdb;
		$name  = 'wpc_leftovers_sites_not_tests';
		$table = $wpdb->base_prefix . '5_leftover_other';
		$tests = $wpdb;
		$this->assertTrue( mysqli_query( $wpdb->dbh, "CREATE DATABASE `{$name}`" ), 'a database of this test' );
		try {
			$other = new \wpdb( DB_USER, DB_PASSWORD, $name, DB_HOST );
			$other->set_prefix( $wpdb->base_prefix );
			$this->assertTrue( (bool) $other->query( "CREATE TABLE `{$table}` ( id int )" ), 'a site\'s table there' );
			$GLOBALS['wpdb'] = $other; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- removal() works on the global connection; put back below.
			try {
				Leftovers::removal( array( 'site-table:' . $table ) );
			} finally {
				$GLOBALS['wpdb'] = $tests; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back.
			}
			$this->assertContains( $table, (array) $other->get_col( 'SHOW TABLES' ), 'still there' );
			$other->close();
			// The control: the same removal on the tests database drops a table of that name.
			$this->assertTrue( mysqli_query( $wpdb->dbh, "CREATE TABLE `{$table}` ( id int )" ), $table );
			$this->assertContains( $table, (array) $wpdb->get_col( 'SHOW TABLES' ) );
			Leftovers::removal( array( 'site-table:' . $table ) );
			$this->assertNotContains( $table, (array) $wpdb->get_col( 'SHOW TABLES' ), 'the control: dropped on the tests database' );
		} finally {
			$GLOBALS['wpdb'] = $tests; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back.
			mysqli_query( $wpdb->dbh, "DROP TABLE IF EXISTS `{$table}`" );
			mysqli_query( $wpdb->dbh, "DROP DATABASE IF EXISTS `{$name}`" );
		}
	}

	public function test_it_sees_and_removes_a_storage_directory_in_wp_content_other_than_the_stored_one(): void {
		$prefix = WP_CONTENT_DIR . '/' . \WPCheckpoint\Support\Directories::DIR_PREFIX;
		$dir    = $prefix . 'leftovercheck';
		$stored = $prefix . 'leftoverstored';
		try {
			$this->assertTrue( mkdir( $dir . '/tmp', 0755, true ) );
			file_put_contents( $dir . '/tmp/index.php', '<?php' );
			$this->assertTrue( mkdir( $stored ) );
			// A stored state that names $stored, in this test's transaction (read back on the same connection).
			\WPCheckpoint\Support\Options::set( \WPCheckpoint\Support\Directories::OPTION, array_merge( \WPCheckpoint\Support\Directories::load_state(), array( 'path' => $stored ) ) );
			wp_cache_flush();
			$this->assertSame( $stored, \WPCheckpoint\Tests\Fixtures\StorageDirs::stored_path(), 'read from the database' );
			$this->assertSame( $stored, rtrim( (string) \WPCheckpoint\Support\Directories::load_state()['path'], '/' ), 'as the plugin reads it' );
			$items = Leftovers::listing();
			$this->assertContains( 'storage:' . $dir, $items, 'a storage directory that is not the stored one' );
			$this->assertNotContains( 'storage:' . $stored, $items, 'the stored one is the plugin\'s own, kept from test to test' );
			Leftovers::removal( array( 'storage:' . $dir ) );
			clearstatcache();
			$this->assertDirectoryDoesNotExist( $dir, 'removed, though it has no owner marker' );
			$this->assertNotContains( 'storage:' . $dir, Leftovers::listing() );
			// Registered with the Deleter for that deletion only: the same directory, made again, is refused.
			$this->assertTrue( mkdir( $dir ) );
			$roots = \WPCheckpoint\Support\Deleter::replace_roots( array() );
			\WPCheckpoint\Support\Deleter::replace_roots( $roots );
			try {
				$this->assertNotSame( '', \WPCheckpoint\Support\Deleter::refusal( $dir ), 'not registered any more' );
				\WPCheckpoint\Support\Deleter::allow( $dir );
				$this->assertSame( '', \WPCheckpoint\Support\Deleter::refusal( $dir ), 'the control: registered, it is allowed' );
			} finally {
				\WPCheckpoint\Support\Deleter::replace_roots( $roots );
			}
		} finally {
			clearstatcache();
			\WPCheckpoint\Tests\Fixtures\StorageDirs::remove( array_values( array_filter( array( $dir, $stored ), 'is_dir' ) ) );
		}
		clearstatcache();
		$this->assertDirectoryDoesNotExist( $dir );
		$this->assertDirectoryDoesNotExist( $stored );
	}

	public function test_a_stored_state_left_after_its_directory_was_removed_goes_and_one_whose_directory_is_there_is_put_back(): void {
		$dirs  = '\\WPCheckpoint\\Tests\\Fixtures\\StorageDirs';
		$found = $dirs::stored_row();
		$this->assertNotNull( $found, 'the run settled a state before this test' );
		$this->assertDirectoryExists( $dirs::path_in( $found['value'] ) );
		try {
			// The test found a state whose directory is gone now, and left another: the one it left goes.
			$gone          = $found;
			$gone['value'] = str_replace( basename( $dirs::path_in( $found['value'] ) ), 'wp-checkpoint-0123456789ab', $found['value'] );
			$this->assertDirectoryDoesNotExist( $dirs::path_in( $gone['value'] ) );
			$dirs::put_back( $gone );
			$this->assertNull( $dirs::stored_row(), 'the row left after the directory was removed' );
		} finally {
			// The control, and the row as this test found it: its directory is there, so it is put back.
			$dirs::put_back( $found );
		}
		$this->assertSame( $found, $dirs::stored_row() );
	}

	public function test_removing_what_a_test_made_keeps_the_settled_directory_and_takes_the_state_the_test_left(): void {
		$dirs   = '\\WPCheckpoint\\Tests\\Fixtures\\StorageDirs';
		$found  = $dirs::stored_row();
		$this->assertNotNull( $found, 'the run settled a state before this test' );
		$own    = $dirs::path_in( $found['value'] );
		$before = $dirs::listing(); // As a test notes it: without the stored one.
		$this->assertNotContains( $own, $before );
		$made   = WP_CONTENT_DIR . '/wp-checkpoint-' . bin2hex( random_bytes( 6 ) );
		$left   = $found;
		$left['value'] = str_replace( basename( $own ), basename( $made ), $found['value'] );
		try {
			// A test that made a directory of its own and left its state committed.
			$this->assertTrue( mkdir( $made ) );
			$dirs::put_back( $left );
			$this->assertSame( $made, $dirs::stored_path(), 'the state the test left is the stored one' );
			$dirs::remove_made_since( $before );
			clearstatcache( true );
			$this->assertDirectoryDoesNotExist( $made );
			$this->assertNull( $dirs::stored_row(), 'the state that named it' );
			$this->assertDirectoryExists( $own, 'the directory the run settled' );
		} finally {
			$dirs::put_back( $found );
			if ( is_dir( $made ) ) {
				$dirs::remove( array( $made ) );
			}
		}
		$this->assertSame( $found, $dirs::stored_row() );
	}

	public function test_the_listener_itself_settles_the_storage_before_a_test_and_puts_state_and_rows_back_after_it(): void {
		global $wpdb;
		$dirs   = '\\WPCheckpoint\\Tests\\Fixtures\\StorageDirs';
		$found  = $dirs::stored_row();
		$this->assertNotNull( $found, 'the run settled a state before this test' );
		$name   = 'wpcheckpoint_leftover_wiring';
		$count  = static function () use ( $wpdb, $name ): string {
			return (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$wpdb->base_prefix}options` WHERE option_name = %s", $name ) );
		};
		$forget = static function () use ( $wpdb ): void {
			if ( is_multisite() ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d", \WPCheckpoint\Support\Directories::OPTION, get_current_network_id() ) );
			} else {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", \WPCheckpoint\Support\Directories::OPTION ) );
			}
			$wpdb->query( 'COMMIT' );
			wp_cache_flush();
		};
		// A listener as phpunit.xml.dist registers it (nothing given), taken through a test of its own.
		$listener = new Leftovers();
		$settled  = null;
		try {
			$forget(); // The test before it left no state.
			$this->assertNull( $dirs::stored_row(), 'the control: no state is stored' );
			$listener->startTest( $this );
			$settled = $dirs::stored_row();
			$this->assertNotNull( $settled, 'a state is stored before the test starts' );
			$this->assertDirectoryExists( $dirs::path_in( $settled['value'] ) );

			// The test commits a row of the plugin's and leaves no state.
			$wpdb->query( $wpdb->prepare( "INSERT INTO `{$wpdb->base_prefix}options` (option_name, option_value, autoload) VALUES (%s, 'left', 'no')", $name ) );
			$forget();
			$this->assertSame( '1', $count(), 'the control: the row is committed' );
			$this->assertNull( $dirs::stored_row() );
			$listener->endTest( $this, 0.0 );
			$this->assertSame( '0', $count(), 'the row the test left committed' );
			$this->assertSame( $settled, $dirs::stored_row(), 'the state as the test found it' );
		} finally {
			$wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->base_prefix}options` WHERE option_name = %s", $name ) );
			$wpdb->query( 'COMMIT' );
			$dirs::put_back( $found ); // This test's own, as the registered listener settled it.
			if ( null !== $settled && $dirs::path_in( $settled['value'] ) !== $dirs::path_in( $found['value'] ) ) {
				$dirs::remove( array_filter( array( $dirs::path_in( $settled['value'] ) ), 'is_dir' ) );
			}
			\WPCheckpoint\Plugin::instance()->reset_directories(); // The plugin's own no longer names the directory removed.
		}
		$this->assertSame( $found, $dirs::stored_row() );
	}

	/**
	 * Store a row as the storage state, committed (null: none).
	 *
	 * @param array{value: string, autoload: string}|null $row The row.
	 * @return void
	 */
	private static function store_state( ?array $row ): void {
		global $wpdb;
		if ( is_multisite() ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d", \WPCheckpoint\Support\Directories::OPTION, get_current_network_id() ) );
			if ( null !== $row ) {
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->sitemeta} (site_id, meta_key, meta_value) VALUES (%d, %s, %s)", get_current_network_id(), \WPCheckpoint\Support\Directories::OPTION, $row['value'] ) );
			}
		} else {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", \WPCheckpoint\Support\Directories::OPTION ) );
			if ( null !== $row ) {
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", \WPCheckpoint\Support\Directories::OPTION, $row['value'], $row['autoload'] ) );
			}
		}
		$wpdb->query( 'COMMIT' );
		wp_cache_flush();
	}

	/**
	 * A state's row that names a directory which is not there: the given one, the end of its path changed (the value
	 * keeps its length, so it is read as the same shape).
	 *
	 * @param array{value: string, autoload: string} $row A row.
	 * @return array{value: string, autoload: string}
	 */
	private function of_a_directory_that_is_gone( array $row ): array {
		$dirs = '\\WPCheckpoint\\Tests\\Fixtures\\StorageDirs';
		$path = $dirs::path_in( $row['value'] );
		$this->assertGreaterThan( 8, strlen( $path ), 'the control: the row names a path' );
		$gone = substr( $path, 0, -4 ) . 'zzzz';
		$this->assertDirectoryDoesNotExist( $gone, 'the control: no such directory' );
		$other = array(
			'value'    => str_replace( '"' . $path . '"', '"' . $gone . '"', $row['value'] ),
			'autoload' => $row['autoload'],
		);
		$this->assertSame( $gone, $dirs::path_in( $other['value'] ), 'the control: read as a state of that directory' );
		return $other;
	}

	/**
	 * The core test library (WordPress 7.2 on) takes the options as the first class finds them and puts them back
	 * after every class, deleting the rows that were not there: the state must be one of them.
	 */
	public function test_the_storage_state_was_committed_before_the_first_class_and_is_in_the_test_librarys_record_of_the_options(): void {
		$dirs  = '\\WPCheckpoint\\Tests\\Fixtures\\StorageDirs';
		$start = $dirs::at_start();
		$this->assertNotNull( $start, 'the tests\' bootstrap settled a state before the first class' );
		$this->assertNotSame( '', $dirs::path_in( $start['value'] ), 'one that names a directory' );
		if ( ! property_exists( 'WP_UnitTestCase_Base', 'original_options' ) ) {
			$this->assertFalse( method_exists( 'WP_UnitTestCase_Base', 'restore_options' ), 'a test library that keeps no record of the options puts none back' );
			return;
		}
		$record = new \ReflectionProperty( 'WP_UnitTestCase_Base', 'original_options' );
		$record->setAccessible( true );
		$rows = $record->getValue();
		$this->assertIsArray( $rows, 'the control: the record was taken' );
		$this->assertArrayHasKey( 'siteurl', $rows, 'the control: it is the options table' );
		if ( is_multisite() ) {
			$this->assertArrayNotHasKey( \WPCheckpoint\Support\Directories::OPTION, $rows, 'a network keeps the state with the network, which the record does not hold' );
			return;
		}
		$this->assertArrayHasKey( \WPCheckpoint\Support\Directories::OPTION, $rows, 'the state is a row of the record: no class\'s end deletes it' );
		$this->assertSame( $start['value'], $rows[ \WPCheckpoint\Support\Directories::OPTION ]->option_value, 'as it was committed before the first class' );
	}

	public function test_after_a_class_the_state_of_its_last_test_is_held_when_what_is_stored_names_no_directory_that_is_there(): void {
		$dirs  = '\\WPCheckpoint\\Tests\\Fixtures\\StorageDirs';
		$found = $dirs::stored_row();
		$this->assertNotNull( $found, 'the run settled a state before this test' );
		$this->assertDirectoryExists( $dirs::path_in( $found['value'] ), 'the control: its directory is there' );
		$gone = $this->of_a_directory_that_is_gone( $found );
		try {
			// Nothing to do: the stored state is the last test's; no row to hold; a row whose directory is gone.
			$this->assertSame( '', $dirs::hold( $found ) );
			$this->assertSame( '', $dirs::hold( null ) );
			$this->assertSame( '', $dirs::hold( $gone ), 'a row of a directory that is gone is not put back' );
			$this->assertSame( $found, $dirs::stored_row(), 'nothing was written' );

			// The options were put back to a state whose directory a test removed: the last test's is held.
			self::store_state( $gone );
			$this->assertSame( $gone, $dirs::stored_row(), 'the control: stored' );
			$said = $dirs::hold( $found );
			$this->assertStringContainsString( 'a directory that is not there (' . $dirs::path_in( $gone['value'] ) . ')', $said );
			$this->assertStringContainsString( $dirs::path_in( $found['value'] ), $said );
			$this->assertSame( $found, $dirs::stored_row() );
			// Committed: what this connection has not committed goes, and the row is still the one held.
			$GLOBALS['wpdb']->query( 'ROLLBACK' );
			$this->assertSame( $found, $dirs::stored_row(), 'the write was committed' );
			$this->assertSame( $dirs::path_in( $found['value'] ), rtrim( \WPCheckpoint\Plugin::instance()->directories()->base(), '/' ), 'and the plugin works in it' );

			// The state's row was deleted (it was not in the record): held too.
			self::store_state( null );
			$this->assertNull( $dirs::stored_row(), 'the control: none stored' );
			// Nothing is stored and the last test's directory is gone as well: there is nothing to hold the state to.
			$this->assertSame( '', $dirs::hold( $gone ) );
			$this->assertNull( $dirs::stored_row(), 'no state of a directory that is gone is written' );
			$this->assertStringContainsString( 'named nothing', $dirs::hold( $found ) );
			$this->assertSame( $found, $dirs::stored_row() );
		} finally {
			self::store_state( $found );
			\WPCheckpoint\Plugin::instance()->reset_directories();
		}
	}

	public function test_the_listener_holds_the_state_at_the_end_of_a_class(): void {
		$dirs  = '\\WPCheckpoint\\Tests\\Fixtures\\StorageDirs';
		$found = $dirs::stored_row();
		$this->assertNotNull( $found );
		$gone = $this->of_a_directory_that_is_gone( $found );
		// A listener as phpunit.xml.dist registers it, taken through a test and the end of its class.
		$listener = new Leftovers();
		$class    = new \PHPUnit\Framework\TestSuite( 'a class of tests' );
		try {
			$listener->startTest( $this );
			$listener->endTest( $this, 0.0 );
			$this->assertSame( $found, $dirs::stored_row(), 'the control: the test left the state as it found it' );
			// The class's tear-down: the test library puts the options back, to a state whose directory is gone.
			self::store_state( $gone );
			$listener->endTestSuite( $class );
			$this->assertSame( $found, $dirs::stored_row(), 'the state of the class\'s last test, whose directory is there' );
			// And at the end of a class whose stored state names a directory that is there, nothing is done.
			$listener->endTestSuite( $class );
			$this->assertSame( $found, $dirs::stored_row() );
		} finally {
			self::store_state( $found );
			\WPCheckpoint\Plugin::instance()->reset_directories();
		}
	}

	public function test_it_sees_an_entry_of_the_uploads_directory_and_removes_it_only_under_a_tests_name(): void {
		$dir    = \WPCheckpoint\Tests\Fixtures\UploadsLeftovers::dir();
		$tests  = $dir . '/wpcexport-leftovercheck';
		$others = $dir . '/leftovercheck-someone';
		try {
			$this->assertTrue( mkdir( $tests . '/a', 0755, true ) );
			file_put_contents( $tests . '/a/f.txt', 'x' );
			$this->assertTrue( mkdir( $others ) );
			$items = Leftovers::listing();
			$this->assertContains( 'uploads:' . $tests, $items );
			$this->assertContains( 'uploads:' . $others, $items, 'listed too: any entry but WordPress\'s own' );
			Leftovers::removal( array( 'uploads:' . $tests, 'uploads:' . $others ) );
			clearstatcache();
			$this->assertDirectoryDoesNotExist( $tests, 'under a test\'s name: removed' );
			$this->assertDirectoryExists( $others, 'under no test\'s name: left alone' );
		} finally {
			\WPCheckpoint\Support\Deleter::allow( $others );
			\WPCheckpoint\Support\Deleter::delete_tree( $dir, $others );
			if ( is_dir( $tests ) ) {
				\WPCheckpoint\Support\Deleter::allow( $tests );
				\WPCheckpoint\Support\Deleter::delete_tree( $dir, $tests );
			}
		}
	}

	public function test_it_sees_an_entry_of_wp_content_and_of_the_must_use_plugins_and_removes_only_a_tests(): void {
		$content = \WPCheckpoint\Tests\Fixtures\ContentLeftovers::dir();
		$mu      = \WPCheckpoint\Tests\Fixtures\ContentLeftovers::mu_dir();
		$groups  = array();
		foreach ( \WPCheckpoint\Restore\StagingLayout::GROUPS as $group ) {
			$groups[ $group ] = $content . '/' . $group;
		}
		$probe   = $mu . '/' . ( new \WPCheckpoint\Restore\StagingLayout( $groups, 'abcdef012345', 7, str_repeat( 'a', 32 ) ) )->probe_name( '.php' );
		$made    = array(
			'tests'      => $content . '/wpc-leftovercheck-' . bin2hex( random_bytes( 3 ) ),
			'someone'    => $content . '/leftovercheck-someone',
			'probe'      => $probe,
			'mu-someone' => $mu . '/leftovercheck-someone.php',
		);
		$had_mu  = is_dir( $mu );
		try {
			$this->assertTrue( mkdir( $made['tests'] . '/a', 0755, true ) );
			$this->assertTrue( mkdir( $made['someone'] ) );
			if ( ! $had_mu ) {
				mkdir( $mu );
			}
			file_put_contents( $made['probe'], '<?php' );
			file_put_contents( $made['mu-someone'], '<?php' );
			$items = Leftovers::listing();
			foreach ( array( 'tests', 'someone' ) as $key ) {
				$this->assertContains( 'content:' . $made[ $key ], $items, $key );
			}
			foreach ( array( 'probe', 'mu-someone' ) as $key ) {
				$this->assertContains( 'mu-plugins:' . $made[ $key ], $items, $key );
			}
			Leftovers::removal( array( 'content:' . $made['tests'], 'content:' . $made['someone'], 'mu-plugins:' . $made['probe'], 'mu-plugins:' . $made['mu-someone'] ) );
			clearstatcache();
			$this->assertFileDoesNotExist( $made['tests'], 'a test\'s wpc-* directory: removed' );
			$this->assertFileDoesNotExist( $made['probe'], 'a loader probe: removed' );
			$this->assertFileExists( $made['someone'], 'under no test\'s name: left alone' );
			$this->assertFileExists( $made['mu-someone'], 'not a probe: left alone' );
		} finally {
			foreach ( array( 'someone' => $content, 'mu-someone' => $mu, 'tests' => $content, 'probe' => $mu ) as $key => $dir ) {
				if ( file_exists( $made[ $key ] ) ) {
					\WPCheckpoint\Support\Deleter::allow( $made[ $key ] );
					\WPCheckpoint\Support\Deleter::delete_tree( $dir, $made[ $key ] );
				}
			}
		}
	}

	public function test_it_sees_a_restores_loader_left_in_the_must_use_plugins_and_removes_it(): void {
		\WPCheckpoint\Tests\Fixtures\RealMuPlugins::claim();
		$path = \WPCheckpoint\Tests\Fixtures\ContentLeftovers::mu_dir() . '/' . \WPCheckpoint\Restore\Loader::NAME;
		try {
			$this->assertNotContains( 'mu-plugins:' . $path, Leftovers::listing(), 'the control: not listed while it is not there' );
			\WPCheckpoint\Tests\Fixtures\RealMuPlugins::put();
			$this->assertContains( 'mu-plugins:' . $path, Leftovers::listing(), 'listed: the test that left it fails' );
			Leftovers::removal( array( 'mu-plugins:' . $path ) );
			clearstatcache();
			$this->assertFileDoesNotExist( $path, 'this plugin\'s loader, by its contents: removed (another file under its name is kept: ContentLeftoversTest, in a sandbox)' );
		} finally {
			foreach ( \WPCheckpoint\Tests\Fixtures\RealMuPlugins::listing() as $left ) {
				\WPCheckpoint\Tests\Fixtures\RealMuPlugins::remove( basename( $left ) );
			}
		}
	}

	public function test_every_wp_content_entry_registered_by_name_is_there(): void {
		$content = \WPCheckpoint\Tests\Fixtures\ContentLeftovers::dir();
		foreach ( array_keys( \WPCheckpoint\Tests\Fixtures\ContentLeftovers::OWN ) as $name ) {
			if ( isset( \WPCheckpoint\Tests\Fixtures\ContentLeftovers::MAY_BE_ABSENT[ $name ] ) ) {
				continue;
			}
			$this->assertFileExists( $content . '/' . $name, 'a registration that names nothing in the test site\'s wp-content is out of date: ' . $name );
		}
		foreach ( array_keys( \WPCheckpoint\Tests\Fixtures\ContentLeftovers::MAY_BE_ABSENT ) as $name ) {
			$this->assertArrayHasKey( $name, \WPCheckpoint\Tests\Fixtures\ContentLeftovers::OWN, 'what may be absent is registered: ' . $name );
		}
		$this->assertSame( array(), \WPCheckpoint\Tests\Fixtures\ContentLeftovers::entries( $content ), 'and nothing else is there now' );
	}

	public function test_a_test_that_leaves_the_uninstall_fence_closed_fails_by_name_and_the_next_one_finds_it_open(): void {
		global $wpdb;
		$leaver = '\\WPCheckpoint\\Tests\\Fixtures\\FenceLeaver';
		$shared = '\\WPCheckpoint\\Tests\\Fixtures\\SharedState';
		$closed = \WPCheckpoint\Jobs\UninstallFence::CLOSED . '/' . $leaver::BY;
		$this->assertSame( array(), $shared::stale(), 'no item of the register is stale' );
		$this->assertSame( array(), $shared::off_baseline(), 'the control: at its baseline when this test starts' );
		// The two tests, one after the other, as a run takes them: with the listener or without it.
		$run = static function ( ?Leftovers $listener ) use ( $leaver ): \PHPUnit\Framework\TestResult {
			$result = new \PHPUnit\Framework\TestResult();
			if ( null !== $listener ) {
				$result->addListener( $listener );
			}
			$leaver::$seen = null;
			( new $leaver( 'test_leaves_the_fence_closed' ) )->run( $result );
			( new $leaver( 'test_says_how_it_finds_the_fence' ) )->run( $result );
			return $result;
		};
		$told = static function ( \PHPUnit\Framework\TestResult $result ): string {
			$out = array();
			foreach ( array_merge( $result->failures(), $result->errors() ) as $failure ) {
				$out[] = $failure->getTestName() . ': ' . $failure->exceptionMessage();
			}
			return implode( "\n", $out );
		};
		try {
			// Without the listener the test after it finds the fence closed: the control for "finds it open" below.
			$result = $run( null );
			$this->assertSame( 2, $result->count(), $told( $result ) );
			$this->assertTrue( $result->wasSuccessful(), $told( $result ) );
			$this->assertSame( $closed, $leaver::$seen, 'the control: what the first test left, the second finds' );
			$wpdb->query( 'ROLLBACK' );
			$this->assertSame( $closed, $leaver::stored(), 'the control: committed (a rollback does not open it)' );
			$this->assertSame( array( 'the uninstall fence' => 'left "closed" (closed_by "' . $leaver::BY . '")' ), $shared::off_baseline(), 'the control: the register reads it' );
			$shared::restore( array( 'the uninstall fence' ) );
			$this->assertSame( array(), $shared::off_baseline() );

			// With a listener as phpunit.xml.dist registers it (nothing given).
			$result = $run( new Leftovers() );
			$this->assertSame( 2, $result->count(), $told( $result ) );
			$this->assertSame( 0, $result->errorCount(), $told( $result ) );
			$this->assertSame( 1, $result->failureCount(), $told( $result ) );
			$failure = $result->failures()[0];
			$this->assertSame( ltrim( $leaver, '\\' ) . '::test_leaves_the_fence_closed', $failure->getTestName(), 'the test that left it, by name' );
			$this->assertStringContainsString( "The test left shared state off its baseline (put back now):\n  the uninstall fence: left \"closed\" (closed_by \"" . $leaver::BY . '")', $failure->exceptionMessage() );
			$this->assertSame( \WPCheckpoint\Jobs\UninstallFence::OPEN . '/', $leaver::$seen, 'the test after it finds the fence open, with no owner' );
			$wpdb->query( 'ROLLBACK' );
			$this->assertSame( \WPCheckpoint\Jobs\UninstallFence::OPEN . '/', $leaver::stored(), 'committed (a rollback does not close it again)' );
		} finally {
			$shared::restore( array( 'the uninstall fence' ) );
		}
	}

	public function test_the_fences_row_gone_its_table_hidden_or_gone_is_off_the_baseline_and_put_back_open(): void {
		global $wpdb;
		$shared = '\\WPCheckpoint\\Tests\\Fixtures\\SharedState';
		$fence  = \WPCheckpoint\Jobs\UninstallFence::name();
		$this->assertSame( array(), $shared::off_baseline(), 'the control: at its baseline when this test starts' );
		try {
			$wpdb->query( "DELETE FROM `{$fence}`" );
			$this->assertSame( array( 'the uninstall fence' => 'its row is not there' ), $shared::off_baseline() );
			$shared::restore( array( 'the uninstall fence' ) );
			$this->assertSame( array(), $shared::off_baseline() );
			$this->assertSame( \WPCheckpoint\Jobs\UninstallFence::OPEN . '/', \WPCheckpoint\Tests\Fixtures\FenceLeaver::stored() );

			// A temporary table of its name, as a test's CREATE TABLE through wpdb makes: the connection reads it, not the fence.
			$wpdb->query( \WPCheckpoint\Jobs\UninstallFence::create_sql( $fence ) );
			$this->assertSame( array( 'the uninstall fence' => 'a temporary table of its name hides it on the test site\'s connection' ), $shared::off_baseline() );
			$this->assertSame( '', \WPCheckpoint\Tests\Fixtures\FenceLeaver::stored(), 'the control: the temporary table is what is read (it has no row)' );
			$shared::restore( array( 'the uninstall fence' ) );
			$this->assertSame( array(), $shared::off_baseline() );
			$this->assertSame( \WPCheckpoint\Jobs\UninstallFence::OPEN . '/', \WPCheckpoint\Tests\Fixtures\FenceLeaver::stored() );

			// On the connection itself: through wpdb a test's DROP TABLE becomes one of a temporary table.
			$this->assertTrue( mysqli_query( $wpdb->dbh, "DROP TABLE `{$fence}`" ) );
			$off = $shared::off_baseline();
			$this->assertSame( array( 'the uninstall fence' ), array_keys( $off ) );
			$this->assertStringStartsWith( 'its row cannot be read (', $off['the uninstall fence'] );
			$shared::restore( array( 'the uninstall fence' ) );
			$this->assertSame( array(), $shared::off_baseline() );
			$this->assertSame( \WPCheckpoint\Jobs\UninstallFence::OPEN . '/', \WPCheckpoint\Tests\Fixtures\FenceLeaver::stored() );
		} finally {
			$shared::restore( array( 'the uninstall fence' ) );
		}
	}

	public function test_an_earlier_runs_fence_is_put_back_and_said_and_a_classes_own_fails_as_the_class(): void {
		global $wpdb;
		$leaver = '\\WPCheckpoint\\Tests\\Fixtures\\FenceLeaver';
		$shared = '\\WPCheckpoint\\Tests\\Fixtures\\SharedState';
		$this->assertSame( array(), $shared::off_baseline(), 'the control: at its baseline when this test starts' );
		$this->assertSame( array(), Leftovers::listing(), 'nothing is there that a listener starting a run now would take for an earlier run\'s (an earlier run\'s own, kept by WPCHECKPOINT_TEST_REMOVE_STORAGE=0 or WPCHECKPOINT_TEST_MAINTENANCE_REMOVE=0, fails this test)' );
		$close = function () use ( $wpdb, $leaver ): void {
			$this->assertSame( \WPCheckpoint\Jobs\UninstallFence::DONE, \WPCheckpoint\Jobs\UninstallFence::close( $leaver::BY ) );
			$wpdb->query( 'COMMIT' );
		};
		$said     = array();
		// As phpunit.xml.dist registers it (no lister given), its notices kept; but no other table of this run's is
		// its to drop as an earlier run's.
		$listener = new Leftovers(
			null,
			null,
			static function ( string $text ) use ( &$said ): void {
				$said[] = $text;
			},
			static function (): array {
				return array();
			}
		);
		$result   = new \PHPUnit\Framework\TestResult();
		$result->addListener( $listener );
		$suite = new \PHPUnit\Framework\TestSuite( 'A class of the check' );
		try {
			// The start of a run that finds the fence closed: no test's of this run.
			$close();
			$result->startTestSuite( $suite );
			$this->assertStringContainsString( "Shared state an earlier run left off its baseline (put back now):\n  the uninstall fence: left \"closed\" (closed_by \"" . $leaver::BY . '")', implode( '', $said ) );
			$this->assertSame( \WPCheckpoint\Jobs\UninstallFence::OPEN . '/', $leaver::stored() );

			// A test of the class, which leaves nothing; then the class's own tear-down leaves the fence closed.
			( new $leaver( 'test_says_how_it_finds_the_fence' ) )->run( $result );
			$this->assertSame( 0, $result->failureCount(), 'the control: no failure before the class ends' );
			$close();
			$result->endTestSuite( $suite );
			$this->assertSame( 1, $result->failureCount() );
			$failure = $result->failures()[0];
			$this->assertStringContainsString( 'shared state after A class of the check', $failure->getTestName(), 'failed as the class' );
			$this->assertStringContainsString( "A class of the check left shared state off its baseline (put back now):\n  the uninstall fence: left \"closed\"", $failure->exceptionMessage() );
			$wpdb->query( 'ROLLBACK' );
			$this->assertSame( \WPCheckpoint\Jobs\UninstallFence::OPEN . '/', $leaver::stored(), 'put back, committed' );

			// A listener with no result to fail a test through says it, and puts it back all the same.
			$heard = array();
			$quiet = new Leftovers(
				null,
				null,
				static function ( string $text ) use ( &$heard ): void {
					$heard[] = $text;
				}
			);
			$close();
			$quiet->endTest( $this, 0.0 );
			$this->assertStringContainsString( "Shared state off its baseline after a test, with no result to fail it through (put back now):\n  the uninstall fence: left \"closed\"", implode( '', $heard ) );
			$wpdb->query( 'ROLLBACK' );
			$this->assertSame( \WPCheckpoint\Jobs\UninstallFence::OPEN . '/', $leaver::stored(), 'put back, committed' );
		} finally {
			$shared::restore( array( 'the uninstall fence' ) );
		}
	}

	public function test_a_stale_item_of_the_register_fails_the_run_at_its_first_test(): void {
		$leaver = '\\WPCheckpoint\\Tests\\Fixtures\\FenceLeaver';
		$shared = '\\WPCheckpoint\\Tests\\Fixtures\\SharedState';
		$run    = static function () use ( $leaver ): \PHPUnit\Framework\TestResult {
			$result = new \PHPUnit\Framework\TestResult();
			$result->addListener( new Leftovers() );
			( new $leaver( 'test_says_how_it_finds_the_fence' ) )->run( $result );
			( new $leaver( 'test_says_how_it_finds_the_fence' ) )->run( $result );
			return $result;
		};
		try {
			$result = $run();
			$this->assertSame( 0, $result->failureCount(), 'the control: the register as it is fails nothing' );
			$shared::replace( array( 'an item' => array( 'subject' => 'WPCheckpoint\\Jobs\\UninstallFence::GONE' ) + $shared::ITEMS['the uninstall fence'] ) );
			$result = $run();
			$this->assertSame( 1, $result->failureCount(), 'once a run, not once a test' );
			$failure = $result->failures()[0];
			$this->assertStringContainsString( 'the register of shared state', $failure->getTestName() );
			$this->assertStringContainsString( 'an item: its subject WPCheckpoint\\Jobs\\UninstallFence::GONE is not there', $failure->exceptionMessage() );
			// An item whose methods are gone is said as stale, and neither asked nor put back.
			$gone = array( 'an item' => array( 'subject' => $shared::ITEMS['the uninstall fence']['subject'], 'reads' => 'gone', 'restores' => 'gone' ) );
			$this->assertCount( 2, $shared::stale( $gone ) );
			$this->assertSame( array(), $shared::off_baseline( $gone ) );
			$shared::restore( array( 'an item' ), $gone );
		} finally {
			$shared::replace( null );
		}
		$this->assertSame( $shared::ITEMS, $shared::items() );
	}

	public function test_rows_left_in_the_run_tables_and_the_plugins_cron_events_are_off_the_baseline_and_taken(): void {
		global $wpdb;
		$shared = '\\WPCheckpoint\\Tests\\Fixtures\\SharedState';
		$jobs   = \WPCheckpoint\Support\Schema::jobs_table();
		$plan   = $wpdb->base_prefix . \WPCheckpoint\Restore\SwapPlan::TABLE;
		$hook   = \WPCheckpoint\Jobs\Loopback::HOOK;
		$on     = static function ( string $sql ) use ( $wpdb ) {
			$done = mysqli_query( $wpdb->dbh, $sql );
			return $done instanceof \mysqli_result ? mysqli_fetch_row( $done ) : $done;
		};
		$stored = static function () use ( $on, $wpdb ): string {
			$row = $on( "SELECT option_value FROM `{$wpdb->base_prefix}options` WHERE option_name = 'cron'" );
			return is_array( $row ) ? (string) $row[0] : '';
		};
		$this->assertSame( array(), $shared::off_baseline(), 'the control: at its baseline when this test starts' );
		$core = 'wpcheckpoint_check_not_the_plugins_hook';
		try {
			// Committed, as a test leaves them that commits midway.
			$this->assertTrue( $on( "INSERT IGNORE INTO `{$jobs}` () VALUES ()" ), mysqli_error( $wpdb->dbh ) );
			$this->assertTrue( $on( "INSERT INTO `{$plan}` (job_id, attempt, seq, kind, live, stage, old, had_live) VALUES (987655, 1, 0, 'move', 'a', '', 'b', 0)" ), mysqli_error( $wpdb->dbh ) );
			$this->assertTrue( $on( "INSERT INTO `{$plan}` (job_id, attempt, seq, kind, live, stage, old, had_live) VALUES (987655, 1, 1, 'move', 'c', '', 'd', 0)" ), mysqli_error( $wpdb->dbh ) );
			$this->assertTrue( $on( "INSERT INTO `{$wpdb->usermeta}` (user_id, meta_key, meta_value) VALUES (987655, '" . \WPCheckpoint\Admin\Notices::USER_META . "', 'a')" ), mysqli_error( $wpdb->dbh ) );
			wp_schedule_single_event( 2000000000, $hook, array( 987655 ) ); // With another's at its time, and alone at one.
			wp_schedule_single_event( 2000000000, $core, array( 1 ) ); // Another's event: stays.
			wp_schedule_single_event( 2000007200, $hook, array( 987655 ) );
			$wpdb->query( 'COMMIT' );
			// Unscheduled as a test does that puts things back without committing: the cache says the events are
			// gone, the table holds them.
			wp_clear_scheduled_hook( $hook, array( 987655 ) );
			$wpdb->query( 'ROLLBACK' );
			$this->assertFalse( wp_next_scheduled( $hook, array( 987655 ) ), 'the control: gone by the cache' );
			$this->assertSame(
				array(
					'the jobs table'        => '1 row(s) left in it',
					'the swap plan'         => '2 row(s) left in it',
					'the cron option'       => '2 time(s) with an event of ' . $hook,
					'the dismissed notices' => '1 row(s) of the key left',
				),
				$shared::off_baseline()
			);
			if ( is_multisite() ) {
				switch_to_blog( 987655 ); // Put back with another site current: the main site's all the same.
			}
			$shared::restore( array( 'the jobs table', 'the swap plan', 'the cron option', 'the dismissed notices' ) );
			if ( is_multisite() ) {
				restore_current_blog();
			}
			$wpdb->query( 'ROLLBACK' ); // What is stored.
			$this->assertSame( array(), $shared::off_baseline() );
			$this->assertSame( array( '0' ), $on( "SELECT COUNT(*) FROM `{$jobs}`" ) );
			$this->assertSame( array( '0' ), $on( "SELECT COUNT(*) FROM `{$plan}`" ) );
			$this->assertStringNotContainsString( '"' . $hook . '"', $stored() );
			$this->assertStringContainsString( '"' . $core . '"', $stored(), 'the control: the option is read, and another\'s event is left' );
			$this->assertStringNotContainsString( 'i:2000007200;', $stored(), 'a time left with no event goes' );
			$this->assertSame( array( '0' ), $on( "SELECT COUNT(*) FROM `{$wpdb->usermeta}` WHERE meta_key = '" . \WPCheckpoint\Admin\Notices::USER_META . "'" ) );

			// When the listener's end of a test returns, it has left no transaction open over any table it read
			// (the plugin's, and the site's it lists from): another connection can change their shape (the
			// table-shape check's rebuild). The control: a read alone holds each of them.
			$other = mysqli_init();
			$host  = (string) DB_HOST;
			$port  = null;
			if ( 1 === preg_match( '/\A(.*):([0-9]+)\z/', $host, $parts ) ) {
				$host = $parts[1];
				$port = (int) $parts[2];
			}
			$this->assertTrue( mysqli_real_connect( $other, $host, (string) DB_USER, (string) DB_PASSWORD, (string) DB_NAME, $port ) );
			mysqli_query( $other, 'SET SESSION lock_wait_timeout = 1' );
			$renames = static function ( string $table ) use ( $other ): bool {
				try {
					return true === mysqli_query( $other, "RENAME TABLE `{$table}` TO `{$table}_probe`, `{$table}_probe` TO `{$table}`" );
				} catch ( \mysqli_sql_exception $e ) {
					return false;
				}
			};
			$read = array( $jobs, $plan, \WPCheckpoint\Jobs\UninstallFence::name(), $wpdb->usermeta, $wpdb->base_prefix . 'options' );
			if ( is_multisite() ) {
				$read[] = $wpdb->sitemeta;
				$read[] = $wpdb->blogs;
			}
			$quiet = new Leftovers(
				null,
				null,
				static function ( string $text ): void {
				}
			);
			foreach ( $read as $table ) {
				$this->assertSame( array(), $shared::off_baseline() );
				$this->assertNotFalse( $on( "SELECT 1 FROM `{$table}` LIMIT 1" ) );
				$this->assertFalse( $renames( $table ), 'the control: a read holds ' . $table . ' against another connection' );
				$quiet->endTest( $this, 0.0 );
				$this->assertTrue( $renames( $table ), $table . ': ' . mysqli_error( $other ) );
			}
			mysqli_close( $other );

			// A temporary table of the name over the table (a schema check under the core test case's filters).
			$this->assertTrue( $on( "CREATE TEMPORARY TABLE `{$plan}` ( id int )" ), mysqli_error( $wpdb->dbh ) );
			$this->assertSame( array( 'the swap plan' => 'a temporary table of its name hides it on the test site\'s connection' ), $shared::off_baseline() );
			$shared::restore( array( 'the swap plan' ) );
			$this->assertSame( array(), $shared::off_baseline() );
			$this->assertStringNotContainsString( 'TEMPORARY', (string) $on( "SHOW CREATE TABLE `{$plan}`" )[1] );
		} finally {
			$on( "DROP TEMPORARY TABLE IF EXISTS `{$plan}`" );
			wp_cache_flush();
			wp_clear_scheduled_hook( $core, array( 1 ) );
			$shared::restore( array( 'the jobs table', 'the swap plan', 'the cron option', 'the dismissed notices' ) );
		}
	}
}
