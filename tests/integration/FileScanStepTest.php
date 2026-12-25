<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Files\Exclusions;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Jobs\Budget;
use WPCheckpoint\Jobs\FileScanStep;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\JobRepository;
use WPCheckpoint\Jobs\JobTypes;
use WPCheckpoint\Jobs\Residue;
use WPCheckpoint\Jobs\Runner;
use WPCheckpoint\Jobs\TickResult;
use WPCheckpoint\Support\Deleter;
use WPCheckpoint\Support\Directories;
use WPCheckpoint\Support\Options;
use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Support\Schema;
use WPCheckpoint\Tests\Fixtures\Jobs\FixtureJobType;
use WPCheckpoint\Tests\Fixtures\Jobs\JobTestCase;

/**
 * The first real step under the engine: bounded units, checkpoints, a
 * crash between checkpoint and tick, cancellation, and the roots as
 * WordPress resolves them.
 */
final class FileScanStepTest extends JobTestCase {

	/** @var float */
	private $now;

	/** @var JobRepository */
	private $repo;

	/** @var JobTypes */
	private $types;

	/** @var Directories */
	private $dirs;

	/** @var string */
	private $root;

	/** @var string */
	private $site;

	public function set_up(): void {
		parent::set_up();
		$this->root = sys_get_temp_dir() . '/wpcheckpoint-scanstep-' . bin2hex( random_bytes( 4 ) );
		$this->site = $this->root . '/site';
		mkdir( $this->site . '/wp-content/uploads/2024', 0755, true );
		mkdir( $this->site . '/wp-includes', 0755, true );
		for ( $i = 0; $i < 1500; $i++ ) {
			file_put_contents( sprintf( '%s/wp-content/uploads/2024/f%04d.txt', $this->site, $i ), (string) $i );
		}
		file_put_contents( $this->site . '/wp-content/uploads/top.txt', 'top' );
		$this->dirs  = new Directories( array( 'is_web_request' => false, 'document_root' => '', 'abspath' => $this->site . '/' ) );
		$this->now   = 1_800_000_000.0;
		$this->repo  = new JobRepository( $this->dirs, null, function (): int {
			return (int) floor( $this->now );
		} );
		$this->types = new JobTypes();
		Schema::ensure();
	}

	public function tear_down(): void {
		Deleter::empty_directory( $this->root );
		@rmdir( $this->root );
		parent::tear_down();
	}

	/**
	 * A runner whose clock advances one second per reading: with a small budget a tick ends after a few units.
	 */
	private function runner( int $seconds, float $per_reading = 1.0 ): Runner {
		return new Runner(
			$this->repo,
			$this->types,
			new Redactor( Redactor::installation_secrets() ),
			array(
				'clock'        => function () use ( $per_reading ): float {
					$this->now += $per_reading;
					return $this->now;
				},
				'memory'       => static function (): int {
					return 10 * 1048576;
				},
				'budget'       => new Budget( $seconds, 32 * 1048576, false ),
				'memory_limit' => -1,
				'paths'        => array( '{abspath}' => rtrim( ABSPATH, '/' ) ),
			)
		);
	}

	private function step(): FileScanStep {
		$roots = array( array( 'group' => 'uploads', 'path' => $this->site . '/wp-content/uploads', 'prefix' => 'wp-content/uploads' ) );
		return new FileScanStep( $roots, new Exclusions() );
	}

	private function index_lines( Job $job ): array {
		$path = Residue::work_dir( $job->storage_path, $job->id ) . '/files.index.jsonl';
		$this->assertFileExists( $path );
		return array_values( array_filter( explode( "\n", (string) file_get_contents( $path ) ) ) );
	}

	public function test_the_scan_spans_ticks_survives_a_crash_after_the_last_checkpoint_and_ends_with_a_summary(): void {
		$this->types->add( new FixtureJobType( 'scan-only', array( $this->step() ) ) );
		$job = $this->repo->create( 'scan-only' );

		$result = $this->runner( 1 )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::MORE, $result->status, 'a one-second budget on a clock that advances per reading ends the tick after the first unit' );
		$stored = $this->repo->find( $job->id );
		$this->assertSame( Job::RUNNING, $stored->status );
		$this->assertArrayHasKey( 'scan', $stored->cursor );
		$this->assertArrayHasKey( 'bytes', $stored->cursor );
		$this->assertGreaterThan( 0, $stored->cursor['bytes'] );
		$lines = $this->index_lines( $stored );
		$this->assertSame( (int) $stored->cursor['scan']['counts']['files'], count( $lines ), 'the index holds exactly what the cursor says' );
		$this->assertStringNotContainsString( $this->site, wp_json_encode( $stored->cursor ), 'the cursor carries relative paths only' );

		// A unit that ran after the last checkpoint and died: lines beyond the recorded length.
		$path = Residue::work_dir( $stored->storage_path, $stored->id ) . '/files.index.jsonl';
		file_put_contents( $path, "{\"p\":\"wp-content/uploads/ghost.txt\",\"b\":1,\"m\":1}\n", FILE_APPEND );

		$ticks = 1;
		while ( TickResult::MORE === $result->status && $ticks < 200 ) {
			$result = $this->runner( 3 )->tick( $job->id, $this->now );
			++$ticks;
		}
		$this->assertSame( TickResult::COMPLETED, $result->status );
		$this->assertGreaterThanOrEqual( 2, $ticks, 'the scan needed more than one tick' );
		$stored = $this->repo->find( $job->id );
		$lines  = $this->index_lines( $stored );
		$this->assertCount( 1501, $lines, 'every file once; the ghost line was cut off on resume' );
		$this->assertStringNotContainsString( 'ghost', implode( "\n", $lines ) );
		$this->assertSame( count( $lines ), count( array_unique( $lines ) ) );
		$this->assertSame( 'wp-content/uploads/2024/f0000.txt', json_decode( $lines[0], true )['p'] );
		$this->assertSame( 'wp-content/uploads/top.txt', json_decode( $lines[1500], true )['p'] );

		$summary = json_decode( (string) file_get_contents( Residue::work_dir( $stored->storage_path, $stored->id ) . '/' . FileScanStep::SUMMARY ), true );
		$this->assertSame( 1501, $summary['counts']['files'] );
		$this->assertSame( 2, $summary['counts']['directories'] );
		$this->assertSame( array(), $summary['lists']['unreadable'] );
		$this->assertSame( Exclusions::DEFAULTS, $summary['exclusions'] );
		$this->assertArrayHasKey( 'normalization_available', $summary );
		$log = (string) file_get_contents( $this->dirs->base() . '/' . $stored->log_path );
		$this->assertStringContainsString( 'Scan finished', $log );
		$this->assertStringNotContainsString( $this->site, $log );
	}

	/**
	 * The scan times its units: one that took long in the last tick keeps a second from starting in a tick whose time
	 * left does not cover it, though the budget is far from spent; the tick after that one, whose units were quick,
	 * goes on to the end.
	 */
	public function test_a_unit_is_not_started_when_the_time_left_does_not_cover_the_slowest_of_the_last_tick(): void {
		// Entries for four units or more: a tick that does one unit leaves two.
		mkdir( $this->site . '/wp-content/uploads/2025' );
		for ( $i = 0; $i < 1500; $i++ ) {
			touch( sprintf( '%s/wp-content/uploads/2025/g%04d.txt', $this->site, $i ) );
		}
		$this->types->add( new FixtureJobType( 'scan-only', array( $this->step() ) ) );
		$job = $this->repo->create( 'scan-only' );

		// A tick whose clock moves 100 seconds a reading: its one unit took 100 seconds or more.
		$result = $this->runner( 1, 100.0 )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::MORE, $result->status );
		$first = (int) $this->repo->find( $job->id )->cursor['scan']['counts']['files'];

		// 120 seconds, a second a reading: the first unit goes, and 150 seconds are not left for a second.
		$result = $this->runner( 120 )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::MORE, $result->status, 'the budget was not spent: the unit was not started' );
		$stored = $this->repo->find( $job->id );
		$second = (int) $stored->cursor['scan']['counts']['files'];
		$this->assertGreaterThan( $first, $second, 'the tick\'s first unit ran' );
		$this->assertLessThanOrEqual( $first + \WPCheckpoint\Files\FileScanner::UNIT_ENTRIES, $second, 'and only that one' );
		$this->assertSame( 0, (int) ( $stored->cursor[ Runner::RESERVED_KEY ]['no_progress'] ?? 0 ) );

		// That tick's unit took a second: the same budget now covers every unit that is left.
		$result = $this->runner( 120 )->tick( $job->id, $this->now );
		$this->assertSame( TickResult::COMPLETED, $result->status, 'the control: 120 seconds are enough for the whole scan' );
		$this->assertSame( 3001, (int) $this->summary_of( $this->repo->find( $job->id ) )['counts']['files'] );
	}

	/**
	 * Every path the scan records as unreadable goes to its list in the work directory once, whatever the ticks: the
	 * list is cut back to the checkpoint's length on resume as the index is, and the summary says how many and how
	 * long, which is what the manifest takes them by.
	 */
	public function test_the_unreadable_paths_are_listed_once_across_ticks_and_a_crash_after_the_last_checkpoint(): void {
		\WPCheckpoint\Tests\Fixtures\Permissions::require_enforced();
		$closed   = array();
		$expected = array();
		for ( $i = 0; $i < 60; $i++ ) {
			$closed[]   = sprintf( '%s/wp-content/uploads/2024/f%04d.txt', $this->site, $i * 20 );
			$expected[] = sprintf( 'wp-content/uploads/2024/f%04d.txt', $i * 20 );
		}
		try {
			foreach ( $closed as $file ) {
				chmod( $file, 0000 );
			}
			$this->types->add( new FixtureJobType( 'scan-only', array( $this->step() ) ) );
			$job    = $this->repo->create( 'scan-only' );
			$result = $this->runner( 1 )->tick( $job->id, $this->now );
			$this->assertSame( TickResult::MORE, $result->status );
			$stored = $this->repo->find( $job->id );
			$list   = Residue::work_dir( $stored->storage_path, $stored->id ) . '/' . FileScanStep::UNREAD;
			$this->assertGreaterThan( 0, (int) ( $stored->cursor['unread'] ?? 0 ), 'the control: the first tick recorded some' );
			$this->assertLessThanOrEqual( filesize( $list ), (int) $stored->cursor['unread'], 'recorded no further than written' );

			// A unit that ran after the last checkpoint and died: a line beyond the recorded length.
			file_put_contents( $list, "\"wp-content/uploads/ghost.txt\"\n", FILE_APPEND );

			$ticks = 1;
			while ( TickResult::MORE === $result->status && $ticks < 200 ) {
				$result = $this->runner( 3 )->tick( $job->id, $this->now );
				++$ticks;
			}
			$this->assertSame( TickResult::COMPLETED, $result->status );
			$this->assertGreaterThanOrEqual( 2, $ticks );
			$stored = $this->repo->find( $job->id );
			$lines  = array_map(
				static function ( string $line ) {
					return json_decode( $line, true );
				},
				array_values( array_filter( explode( "\n", (string) file_get_contents( $list ) ) ) )
			);
			$this->assertSame( $expected, $lines, 'each once, in the order recorded; the ghost line was cut off on resume' );
			$summary = $this->summary_of( $stored );
			$this->assertSame(
				array(
					'count' => 60,
					'bytes' => filesize( $list ),
				),
				$summary['unread']
			);
			$this->assertSame( array(), $summary['unread_roots'], 'its group\'s own directory was read' );
			$this->assertSame( 1441, $summary['counts']['files'], 'the control: the others are listed' );
		} finally {
			foreach ( $closed as $file ) {
				@chmod( $file, 0600 );
			}
		}
	}

	/**
	 * Each list of entries not in the backup (FileScanStep::LISTS) is a file with a committed length in the cursor:
	 * cut shorter than that, the next tick fails (the work directory was changed) and the file is not made longer.
	 */
	public function test_a_list_shorter_than_the_checkpoint_recorded_fails_the_scan_and_is_not_lengthened(): void {
		\WPCheckpoint\Tests\Fixtures\Permissions::require_enforced();
		$dir    = $this->site . '/wp-content/uploads/2024';
		$closed = $dir . '/a-closed.txt';
		file_put_contents( $closed, 'x' );
		chmod( $closed, 0000 );
		symlink( $dir . '/f0001.txt', $dir . '/a-link' );
		file_put_contents( $dir . "/a-bad\xff.txt", 'x' );
		try {
			foreach ( array_keys( FileScanStep::LISTS ) as $list ) {
				$this->types->add( new FixtureJobType( 'scan-' . $list, array( $this->step() ) ) );
				$job    = $this->repo->create( 'scan-' . $list );
				$result = $this->runner( 1 )->tick( $job->id, $this->now );
				$this->assertSame( TickResult::MORE, $result->status );
				$stored = $this->repo->find( $job->id );
				$file   = Residue::work_dir( $stored->storage_path, $stored->id ) . '/' . FileScanStep::LISTS[ $list ];
				$length = (int) ( $stored->cursor[ $list ] ?? 0 );
				$this->assertGreaterThan( 0, $length, 'the control: the first tick recorded an entry of ' . $list );
				$handle = fopen( $file, 'r+b' );
				ftruncate( $handle, $length - 1 );
				fclose( $handle );
				clearstatcache();

				$result = $this->runner( 1 )->tick( $job->id, $this->now );
				$failed = $this->repo->find( $job->id );
				$this->assertSame( TickResult::FAILED, $result->status, $list );
				$this->assertStringContainsString( 'shorter than the last checkpoint recorded', (string) $failed->last_error, $list );
				clearstatcache();
				$this->assertSame( $length - 1, filesize( $file ), $list . ': not lengthened' );
			}
		} finally {
			chmod( $closed, 0600 );
		}
	}

	/**
	 * A scan an earlier version began (its checkpoint without the list of unreadable paths) and this one finishes: what
	 * it read before the update is not in the list, so the summary says nothing of the list and the manifest does not
	 * call the backup complete. The control: the same scan begun here says it.
	 */
	public function test_a_scan_an_earlier_version_began_does_not_say_how_many_entries_it_could_not_read(): void {
		\WPCheckpoint\Tests\Fixtures\Permissions::require_enforced();
		global $wpdb;
		$closed = sprintf( '%s/wp-content/uploads/2024/f%04d.txt', $this->site, 0 );
		chmod( $closed, 0000 );
		// Enough files for the scan to go on for more than two ticks after the update (FileScanner::UNIT_ENTRIES a tick).
		mkdir( $this->site . '/wp-content/uploads/2025' );
		for ( $i = 0; $i < 2600; $i++ ) {
			file_put_contents( sprintf( '%s/wp-content/uploads/2025/g%04d.txt', $this->site, $i ), (string) $i );
		}
		try {
			$this->types->add( new FixtureJobType( 'scan-only', array( $this->step() ) ) );
			$run = function ( bool $as_before ): Job {
				global $wpdb;
				$job    = $this->repo->create( 'scan-only' );
				$result = $this->runner( 1 )->tick( $job->id, $this->now );
				$this->assertSame( TickResult::MORE, $result->status, 'the scan spans ticks' );
				if ( $as_before ) {
					$table  = $wpdb->prefix . 'wpcheckpoint_jobs';
					$cursor = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT cursor_json FROM `{$table}` WHERE id = %d", $job->id ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$this->assertSame( 1, $cursor['scan']['unread_paths'], 'the control: the unreadable file was read before the update' );
					unset( $cursor['unread'], $cursor['left_out'], $cursor['not_held'], $cursor['scan']['unread_paths'], $cursor['scan']['left_out_paths'], $cursor['scan']['not_held_paths'], $cursor['scan']['unread_roots'] );
					$this->assertSame( 1, $wpdb->update( $table, array( 'cursor_json' => wp_json_encode( $cursor ) ), array( 'id' => $job->id ) ) );
				}
				$nulls = 0;
				for ( $ticks = 1; TickResult::MORE === $result->status && $ticks < 200; $ticks++ ) {
					$result = $this->runner( 1 )->tick( $job->id, $this->now );
					$row    = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT cursor_json FROM `{$wpdb->prefix}wpcheckpoint_jobs` WHERE id = %d", $job->id ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					if ( is_array( $row ) && array_key_exists( 'unread', $row ) && null === $row['unread'] ) {
						++$nulls;
					}
				}
				$this->assertSame( TickResult::COMPLETED, $result->status );
				if ( $as_before ) {
					// The null the first tick after the update writes is read back by the ticks after it (a review finding:
					// a test of two ticks never read it back).
					$this->assertGreaterThanOrEqual( 2, $nulls, 'the control: more than one tick ran on the null it wrote' );
				} else {
					$this->assertSame( 0, $nulls );
				}
				return $this->repo->find( $job->id );
			};
			$now = $run( false );
			$this->assertSame( 1, $this->summary_of( $now )['unread']['count'] );
			$this->assertSame( 1, \WPCheckpoint\Jobs\ManifestStep::entry_lists( Residue::work_dir( $now->storage_path, $now->id ) )['unread']['count'] );

			$before  = $run( true );
			$summary = $this->summary_of( $before );
			foreach ( array( 'unread', 'left_out', 'not_held' ) as $list ) {
				$this->assertArrayNotHasKey( $list, $summary, 'not "none": not known' );
			}
			$this->assertSame( 1, $summary['counts']['unreadable'], 'the control: it was found' );
			$this->assertSame( array(), \WPCheckpoint\Jobs\ManifestStep::entry_lists( Residue::work_dir( $before->storage_path, $before->id ) ), 'the manifest says nothing of them' );
		} finally {
			chmod( $closed, 0600 );
		}
	}

	/**
	 * The groups of the roots that are scanned (not the mark roots of groups without a directory of their own).
	 *
	 * @param array<int, array<string, mixed>> $roots Roots.
	 * @return string[]
	 */
	private static function scanned_groups( array $roots ): array {
		$out = array();
		foreach ( $roots as $root ) {
			if ( ! isset( $root['mark'] ) ) {
				$out[] = $root['group'];
			}
		}
		return $out;
	}

	/**
	 * The groups the resolution gives a mark root (no directory of their own to scan), with their reasons.
	 *
	 * @param array<int, array<string, mixed>> $roots Roots.
	 * @return array<string, string>
	 */
	private static function marked_groups( array $roots ): array {
		$out = array();
		foreach ( $roots as $root ) {
			if ( isset( $root['mark'] ) ) {
				$out[ $root['group'] ] = $root['mark']['reason'];
			}
		}
		return $out;
	}

	/**
	 * The scan's summary of a job.
	 *
	 * @param Job $job Job.
	 * @return array<string, mixed>
	 */
	private function summary_of( Job $job ): array {
		return (array) json_decode( (string) file_get_contents( Residue::work_dir( $job->storage_path, $job->id ) . '/' . FileScanStep::SUMMARY ), true );
	}

	/**
	 * A scan gives its paths the layout of ScanRoots::prefix() from its first unit on and says so in its summary,
	 * with where the site has each group: the word comes from the scan's first checkpoint, not from the version
	 * that writes the summary. (The roots here are given, the same throughout. An export resolves its roots on
	 * every tick and does not go on with a scan begun without the word: the test after this one.)
	 */
	public function test_a_scan_begun_here_says_its_layout_and_one_begun_before_the_layout_does_not(): void {
		$uploads = $this->site . '/wp-content/uploads';
		$roots   = array( array( 'group' => 'uploads', 'path' => $uploads, 'prefix' => 'wp-content/uploads' ) );
		$step    = static function () use ( $roots, $uploads ): FileScanStep {
			return new FileScanStep( $roots, new Exclusions(), array(), \WPCheckpoint\Archive\Manifest::DEFAULT_CHUNK, null, array( 'themes' => ScanRoots::ABSENT ), array( 'uploads' => $uploads, 'themes' => '/srv/themes' ) );
		};
		$this->types->add( new FixtureJobType( 'scan-layout', array( $step() ) ) );
		$run = function ( bool $as_before ): array {
			global $wpdb;
			$job    = $this->repo->create( 'scan-layout' );
			$result = $this->runner( 1 )->tick( $job->id, $this->now );
			$this->assertSame( TickResult::MORE, $result->status, 'the scan spans ticks' );
			$stored = $this->repo->find( $job->id );
			$this->assertSame( ScanRoots::LAYOUT, $stored->cursor['scan']['layout'] ?? null, 'said from the first checkpoint on' );
			if ( $as_before ) {
				// The checkpoint as a version before the layout wrote it.
				$table  = $wpdb->prefix . 'wpcheckpoint_jobs';
				$cursor = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT cursor_json FROM `{$table}` WHERE id = %d", $job->id ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->assertSame( ScanRoots::LAYOUT, $cursor['scan']['layout'] );
				unset( $cursor['scan']['layout'] );
				$this->assertSame( 1, $wpdb->update( $table, array( 'cursor_json' => wp_json_encode( $cursor ) ), array( 'id' => $job->id ) ) );
			}
			for ( $ticks = 1; TickResult::MORE === $result->status && $ticks < 200; $ticks++ ) {
				$result = $this->runner( 3 )->tick( $job->id, $this->now );
			}
			$this->assertSame( TickResult::COMPLETED, $result->status );
			return $this->summary_of( $this->repo->find( $job->id ) );
		};
		$now = $run( false );
		$this->assertSame( 'canonical', $now['layout'] );
		$this->assertSame( array( 'uploads' => $uploads, 'themes' => '/srv/themes' ), $now['group_sources'], 'where the site has each group, read or not' );
		$this->assertSame( 1501, $now['counts']['files'] );

		$before = $run( true );
		$this->assertSame( '', $before['layout'], 'no layout is said of a scan that did not begin with it' );
		$this->assertSame( 1501, $before['counts']['files'], 'the control: the same scan, to its end' );
	}

	/**
	 * A site whose directories are not valid UTF-8 (a server path need not be): the record of the roots is in the cursor,
	 * which is stored as JSON. The scan spans ticks and ends, with each path read back as its bytes; and a group that
	 * keeps changing is held out at the path recorded, tick after tick.
	 */
	public function test_a_site_whose_directories_are_not_utf8_is_scanned_across_ticks_and_its_paths_are_read_back_as_they_were(): void {
		$bad = $this->root . "/k\xe4se";
		$names = array( 'one', 'two', 'three', 'four', 'five', 'six', 'seven' );
		foreach ( array_merge( $names, array( 'plugins' ) ) as $name ) {
			mkdir( $bad . '/wp-content/' . $name, 0755, true );
			for ( $i = 0; $i < 40; $i++ ) {
				file_put_contents( sprintf( '%s/wp-content/%s/f%02d.txt', $bad, $name, $i ), $name );
			}
		}
		if ( ! is_dir( $bad . '/wp-content/one' ) || false !== json_encode( $bad ) ) {
			$this->markTestSkipped( 'this file system does not keep a name that is not UTF-8' );
		}
		$dirs = static function ( string $uploads ) use ( $bad ): array {
			return array(
				'abspath'    => $bad . '/',
				'content'       => $bad . '/wp-content',
				'other-content' => $bad . '/wp-content',
				'plugins'    => $bad . '/wp-content/plugins',
				'mu-plugins' => $bad . '/wp-content/mu-plugins',
				'themes'     => $bad . '/wp-content/themes',
				'uploads'    => $bad . '/wp-content/' . $uploads,
			);
		};
		$run  = function ( string $type, callable $directories, array $groups = array( 'uploads' ) ): array {
			$this->types->add( new FixtureJobType( $type, array( FileScanStep::from_plan_in( $directories, \WPCheckpoint\Archive\Manifest::DEFAULT_CHUNK, null, 5 ) ) ) );
			$job  = $this->repo->create( $type );
			$work = Residue::work_dir( $job->storage_path, $job->id );
			$this->assertTrue( wp_mkdir_p( $work ) );
			\WPCheckpoint\Jobs\ExportPlan::write( $work, \WPCheckpoint\Jobs\ExportPlan::PLAN, array( 'groups' => $groups, 'exclusions' => array() ) );
			$records = array();
			$result  = $this->runner( 1 )->tick( $job->id, $this->now );
			for ( $ticks = 1; TickResult::MORE === $result->status && $ticks < 400; $ticks++ ) {
				$records[] = (array) ( $this->repo->find( $job->id )->cursor['roots'] ?? array() );
				$result    = $this->runner( 1 )->tick( $job->id, $this->now );
			}
			$stored = $this->repo->find( $job->id );
			$this->assertSame( TickResult::COMPLETED, $result->status, (string) $stored->last_error );
			return array( $records, $stored );
		};

		// The directories stay as they are: every file once, over more than one tick.
		list( $records, $job ) = $run(
			'scan-bytes',
			static function () use ( $dirs ): array {
				return $dirs( 'one' );
			}
		);
		$this->assertGreaterThan( 1, count( $records ), 'the control: the scan went on from a stored cursor' );
		foreach ( $records as $record ) {
			$this->assertSame( array( 'hex' => bin2hex( $bad . '/wp-content/one' ) ), $record['paths']['uploads'] ?? null, 'the path, as its bytes' );
			$this->assertSame( array( 'hex' => bin2hex( $bad . '/wp-content/plugins' ) ), $record['paths']['plugins'] ?? null, 'and that of a group not chosen' );
		}
		$this->assertCount( 40, $this->index_lines( $job ) );

		// One group is somewhere else every time it is asked for: held out at a path recorded, and that path stays
		// while the other group, which stays where it is, is listed over the ticks that follow.
		$asked                 = 0;
		list( $records, $job ) = $run(
			'scan-bytes-held',
			static function () use ( $dirs, $names, &$asked ): array {
				// Seven places by turns: whatever the number of times a tick asks, two it compares are not the same one.
				return $dirs( $names[ ++$asked % 7 ] );
			},
			array( 'plugins', 'uploads' )
		);
		$held = array();
		foreach ( $records as $record ) {
			if ( isset( $record['held']['uploads'] ) ) {
				$held[] = $record['held']['uploads'];
			}
		}
		$this->assertGreaterThan( 1, count( $held ), 'the control: the group was held out, and a tick went on from that' );
		$this->assertCount( 1, array_unique( array_map( 'serialize', $held ) ), 'the same path on every tick after' );
		$this->assertContains(
			$held[0],
			array_map(
				static function ( string $name ) use ( $bad ): array {
					return array( 'hex' => bin2hex( $bad . '/wp-content/' . $name ) );
				},
				$names
			)
		);
		$lines = $this->index_lines( $job );
		$this->assertCount( 40, $lines, 'the group that stayed, each file once' );
		$this->assertSame( array(), preg_grep( '#"p":"wp-content/plugins/#', $lines, PREG_GREP_INVERT ), 'and none of the files of the group held out' );
	}

	/**
	 * An export's scan resolves the roots on every tick. A checkpoint a version before the canonical paths wrote
	 * has lines under that version's prefixes: the scan stops with the reason instead of adding lines under others.
	 */
	public function test_an_exports_scan_begun_before_the_layout_stops_and_says_to_start_again(): void {
		global $wpdb;
		$this->types->add( new FixtureJobType( 'scan-from-plan', array( FileScanStep::from_plan() ) ) );
		$table = $wpdb->prefix . 'wpcheckpoint_jobs';
		$run   = function ( array $scan, array $groups = array( 'mu-plugins' ) ) use ( $wpdb, $table ): Job {
			$job  = $this->repo->create( 'scan-from-plan' );
			$work = Residue::work_dir( $job->storage_path, $job->id );
			$this->assertTrue( wp_mkdir_p( $work ) );
			\WPCheckpoint\Jobs\ExportPlan::write(
				$work,
				\WPCheckpoint\Jobs\ExportPlan::PLAN,
				array(
					'groups'     => $groups,
					'exclusions' => array(),
				)
			);
			// The checkpoint of a scan under way: its state and the length of its (empty) index.
			$this->assertSame(
				1,
				$wpdb->update(
					$table,
					array(
						'step'        => FileScanStep::ID,
						'cursor_json' => wp_json_encode(
							array(
								'scan'  => $scan,
								'bytes' => 0,
							)
						),
					),
					array( 'id' => $job->id )
				)
			);
			$result = $this->runner( 3 )->tick( $job->id, $this->now );
			for ( $ticks = 1; TickResult::MORE === $result->status && $ticks < 50; $ticks++ ) {
				$result = $this->runner( 3 )->tick( $job->id, $this->now );
			}
			return $this->repo->find( $job->id );
		};
		$before = $run( \WPCheckpoint\Files\FileScanner::initial_state() );
		$this->assertSame( Job::FAILED, $before->status );
		$this->assertStringContainsString( 'This backup was started by an earlier version of WP Checkpoint, which listed the files under other paths than this version reads them by. It cannot be continued: start the backup again.', (string) $before->last_error );
		$this->assertFileDoesNotExist( Residue::work_dir( $before->storage_path, $before->id ) . '/' . FileScanStep::SUMMARY );
		$this->assertSame( Job::FAILURE_FINAL, $before->failure_kind, 'final: a retry would go on from the same checkpoint' );
		$this->assertFalse( $before->retry_useful() );

		// The control: the same checkpoint with the word is gone on with to the end.
		$now = $run( \WPCheckpoint\Files\FileScanner::initial_state() + array( 'layout' => ScanRoots::LAYOUT ) );
		$this->assertSame( Job::COMPLETED, $now->status, (string) $now->last_error );
		$this->assertSame( 'canonical', $this->summary_of( $now )['layout'] );

		// A backup of the database alone lists no file: nothing of an earlier version's paths can be mixed in.
		$none = $run( \WPCheckpoint\Files\FileScanner::initial_state(), array() );
		$this->assertSame( Job::COMPLETED, $none->status, (string) $none->last_error );
	}

	public function test_a_content_root_that_is_a_link_is_followed_and_its_target_reaches_the_summary_only_masked(): void {
		// A deployment layout: uploads is a link to a shared directory beside the site.
		$shared = $this->root . '/shared/uploads';
		mkdir( $shared, 0755, true );
		file_put_contents( $shared . '/photo.jpg', 'photo' );
		$link = $this->root . '/linked-uploads';
		$this->assertTrue( symlink( $shared, $link ) );
		$this->assertStringContainsString( $this->root, (string) realpath( $link ), 'the control: where it leads names the server path' );
		$step = new FileScanStep(
			array( array( 'group' => 'uploads', 'path' => $link, 'prefix' => 'wp-content/uploads' ) ),
			new Exclusions(),
			array(),
			\WPCheckpoint\Archive\Manifest::DEFAULT_CHUNK,
			static function ( string $text ): string {
				return \WPCheckpoint\Plugin::instance()->job_presenter()->clean( $text );
			}
		);
		$this->types->add( new FixtureJobType( 'scan-link', array( $step ) ) );
		$job = $this->repo->create( 'scan-link' );
		for ( $i = 0; $i < 20 && TickResult::MORE === $this->runner( 20 )->tick( $job->id, $this->now )->status; $i++ ) {
			$this->now += 1.0;
		}
		$this->assertSame( Job::COMPLETED, $this->repo->find( $job->id )->status );
		$this->assertSame( array( '{"p":"wp-content/uploads/photo.jpg"' ), array_map( static function ( string $line ): string {
			return substr( $line, 0, strpos( $line, ',' ) );
		}, $this->index_lines( $job ) ), 'the files behind the link are listed under the canonical prefix' );
		$summary = json_decode( (string) file_get_contents( Residue::work_dir( $job->storage_path, $job->id ) . '/' . FileScanStep::SUMMARY ), true );
		$warning = implode( "\n", $summary['warnings'] );
		$this->assertStringContainsString( 'The "uploads" content directory is a link; the directory it leads to was backed up (wp-content/uploads -> {tmp}/', $warning, 'the report says so, with the target masked' );
		$this->assertStringEndsWith( '/shared/uploads).', $warning );
		$this->assertStringNotContainsString( $this->root, $warning );
		$this->assertSame( array( 'wp-content/uploads' => \WPCheckpoint\Files\Links::fingerprint( $shared ) ), $summary['root_ids'], 'the summary tells the pack step where the root led' );
		$this->assertSame( array( 'wp-content/uploads' => 'uploads' ), $summary['root_groups'], 'and the manifest step which group\'s files are under the prefix' );
		$log = (string) file_get_contents( $this->dirs->base() . '/' . $this->repo->find( $job->id )->log_path );
		$this->assertStringContainsString( 'content directory is a link', $log, 'the control: the job log has the warning' );
		$this->assertStringNotContainsString( $this->root, $log );
	}

	public function test_a_group_that_is_a_link_into_another_group_keeps_its_own_path_and_is_backed_up_once(): void {
		$content = $this->site . '/wp-content';
		mkdir( $content . '/plugins/media/sub', 0755, true );
		mkdir( $content . '/themes/t', 0755, true );
		file_put_contents( $content . '/plugins/p.php', 'p' );
		file_put_contents( $content . '/plugins/media/m.jpg', 'm' );
		file_put_contents( $content . '/plugins/media/sub/s.jpg', 's' );
		file_put_contents( $content . '/themes/t/style.css', 't' );
		// uploads leads into the plugins directory, mu-plugins into a directory inside uploads' target.
		$this->assertTrue( symlink( $content . '/plugins/media', $this->root . '/uploads-link' ) );
		$this->assertTrue( symlink( $content . '/plugins/media/sub', $this->root . '/mu-link' ) );
		$overrides = array(
			'abspath'    => $this->site,
			'content'    => $content,
			'plugins'    => $content . '/plugins',
			'themes'     => $content . '/themes',
			'uploads'    => $this->root . '/uploads-link',
			'mu-plugins' => $this->root . '/mu-link',
		);
		$resolved = ScanRoots::resolve( array( 'plugins', 'themes', 'uploads', 'mu-plugins' ), '', $overrides );
		$this->assertSame( array( 'plugins', 'themes', 'uploads', 'mu-plugins' ), array_column( $resolved['roots'], 'group' ), 'a group that is a link stays a root of its own' );
		$this->assertSame( array(), $resolved['warnings'] );
		list( $lines, $state ) = $this->scan_roots( $resolved['roots'] );
		$this->assertSame(
			array( 'wp-content/plugins/p.php', 'wp-content/themes/t/style.css', 'wp-content/uploads/m.jpg', 'wp-content/mu-plugins/s.jpg' ),
			$lines,
			'each file once, under the path of the group whose link leads to it; neither link is refused for leading where the other leads'
		);
		$this->assertSame( 0, $state['counts']['unreadable'] );
	}

	/**
	 * Scan the roots to the end; returns the archive paths and the final state.
	 *
	 * @return array{0: string[], 1: array<string, mixed>}
	 */
	private function scan_roots( array $roots ): array {
		$scanner = new \WPCheckpoint\Files\FileScanner( $roots, new Exclusions(), PHP_INT_SIZE, \WPCheckpoint\Archive\Manifest::DEFAULT_CHUNK, array( 'abspath' => $this->site ) );
		$state   = \WPCheckpoint\Files\FileScanner::initial_state();
		$lines   = array();
		while ( empty( $state['done'] ) ) {
			$state = $scanner->scan_unit(
				$state,
				static function ( array $line ) use ( &$lines ): void {
					$lines[] = $line['p'];
				}
			);
		}
		return array( $lines, $state );
	}

	public function test_nothing_is_merged_into_a_group_that_is_a_link_and_a_link_may_not_lead_over_other_groups(): void {
		$content = $this->site . '/wp-content';
		mkdir( $content . '/plugins/p', 0755, true );
		mkdir( $content . '/themes/t', 0755, true );
		file_put_contents( $content . '/plugins/p/p.php', 'p' );
		file_put_contents( $content . '/themes/t/style.css', 't' );
		file_put_contents( $content . '/index.php', 'i' );
		$all   = array( 'plugins', 'themes', 'uploads', 'other-content' );
		$same  = 'The "uploads" directory is the same directory as the "other-content" directory and is backed up as part of it.';
		$cases = array(
			// Where uploads leads, which groups are chosen, the roots, the scan's finding count, the warning (of the
			// roots or the scan), a file that must be backed up, and the same file a second time through the link.
			// The old wp-content/uploads directory is a finding wherever the content directory is backed up: its
			// archive path is the uploads group's, which is elsewhere (here: the content directory itself).
			'the content directory' => array( $content, $all, array( 'plugins', 'themes', 'other-content' ), 1, $same, 'wp-content/plugins/p/p.php', 'wp-content/uploads/plugins/p/p.php' ),
			'the content directory, no other group chosen' => array( $content, array( 'uploads', 'other-content' ), array( 'other-content' ), 1, $same, 'wp-content/index.php', 'wp-content/uploads/index.php' ),
			// Refused, and the old wp-content/uploads directory at the link's archive path is left out whether or not
			// the link is refused (so that the scan and the pack step agree): two findings the pre-flight asks about.
			'the site'              => array( $this->site, $all, $all, 2, 'it leads to the WordPress directory', 'wp-content/themes/t/style.css', 'wp-content/uploads/wp-content/themes/t/style.css' ),
			'the content directory, only uploads chosen' => array( $content, array( 'uploads' ), array( 'uploads' ), 1, 'it leads to the content directory or a directory that holds it', '', 'wp-content/uploads/index.php' ),
		);
		foreach ( $cases as $case => list( $target, $groups, $roots, $findings, $warning, $kept, $twice ) ) {
			@unlink( $this->root . '/uploads-link' );
			$this->assertTrue( symlink( $target, $this->root . '/uploads-link' ) );
			$overrides = array(
				'abspath'       => $this->site,
				'content'       => $content,
				'plugins'       => $content . '/plugins',
				'themes'        => $content . '/themes',
				'uploads'       => $this->root . '/uploads-link',
				'other-content' => $content,
			);
			$resolved = ScanRoots::resolve( $groups, '', $overrides );
			$this->assertSame( $roots, self::scanned_groups( $resolved['roots'] ), $case . ': nothing is merged into the link' );
			list( $lines, $state ) = $this->scan_roots( $resolved['roots'] );
			if ( '' !== $kept ) {
				$this->assertContains( $kept, $lines, $case . ': the control, the file is backed up under its own path' );
			}
			$this->assertNotContains( $twice, $lines, $case . ': not a second time under the link\'s path' );
			$this->assertSame( array_values( array_unique( $lines ) ), $lines, $case . ': no archive path twice' );
			$this->assertSame( $findings, $state['counts']['unreadable'] + $state['counts']['group_paths'], $case . ': a root not scanned, and the old directory at the group\'s path, each a finding of its kind' );
			$this->assertStringContainsString( $warning, implode( "\n", array_merge( $resolved['warnings'], $state['warnings'] ) ), $case );
		}
	}

	public function test_a_group_spelled_inside_a_group_that_is_a_link_is_backed_up_once_with_everything_else(): void {
		// uploads is a link to network storage; mu-plugins is configured inside it (a plain directory there).
		$content = $this->site . '/wp-content';
		$nfs     = $this->root . '/nfs';
		mkdir( $nfs . '/mu', 0755, true );
		file_put_contents( $nfs . '/photo.jpg', 'p' );
		file_put_contents( $nfs . '/mu/m.php', 'm' );
		Deleter::empty_directory( $content . '/uploads' );
		rmdir( $content . '/uploads' );
		$this->assertTrue( symlink( $nfs, $content . '/uploads' ) );
		$overrides = array(
			'abspath'    => $this->site,
			'content'    => $content,
			'uploads'    => $content . '/uploads',
			'mu-plugins' => $content . '/uploads/mu',
		);
		$resolved = ScanRoots::resolve( array( 'uploads', 'mu-plugins' ), '', $overrides );
		$this->assertSame( array( 'wp-content/uploads', 'wp-content/mu-plugins' ), array_column( $resolved['roots'], 'prefix' ), 'each group under its own name, wherever its directory is' );
		list( $lines, $state ) = $this->scan_roots( $resolved['roots'] );
		sort( $lines );
		$this->assertSame( array( 'wp-content/mu-plugins/m.php', 'wp-content/uploads/photo.jpg' ), $lines, 'each file once, nothing refused' );
		$this->assertSame( 0, $state['counts']['unreadable'] );
	}

	public function test_groups_in_one_directory_are_backed_up_once(): void {
		// uploads is the content directory itself (upload_path set to it), and mu-plugins is the plugins directory.
		$content = $this->site . '/wp-content';
		mkdir( $content . '/plugins/p', 0755, true );
		file_put_contents( $content . '/plugins/p/p.php', 'p' );
		file_put_contents( $content . '/index.php', 'i' );
		$overrides = array(
			'abspath'       => $this->site,
			'content'       => $content,
			'plugins'       => $content . '/plugins',
			'mu-plugins'    => $content . '/plugins',
			'uploads'       => $content,
			'other-content' => $content,
		);
		$resolved = ScanRoots::resolve( array( 'plugins', 'uploads', 'mu-plugins', 'other-content' ), '', $overrides );
		$this->assertSame( array( 'plugins', 'other-content' ), self::scanned_groups( $resolved['roots'] ), 'uploads is the content directory, mu-plugins the plugins directory: each is backed up once' );
		$this->assertSame( array( 'uploads' => 'merged', 'mu-plugins' => 'merged' ), self::marked_groups( $resolved['roots'] ), 'and each has a mark root saying so' );
		$this->assertContains( 'The "uploads" directory is the same directory as the "other-content" directory and is backed up as part of it.', $resolved['warnings'] );
		$this->assertContains( 'The "mu-plugins" directory is the same directory as the "plugins" directory and is backed up as part of it.', $resolved['warnings'] );
		list( $lines, $state ) = $this->scan_roots( $resolved['roots'] );
		$this->assertSame( array_values( array_unique( $lines ) ), $lines, 'no archive path twice' );
		$this->assertContains( 'wp-content/plugins/p/p.php', $lines, 'the control: the plugins are backed up' );
		$this->assertContains( 'wp-content/index.php', $lines );
		// The directory named "uploads" in the content directory is not the uploads group's (that is the content
		// directory itself), and its archive path would be read as the group's: left out, and said.
		$this->assertFileExists( $content . '/uploads/top.txt', 'the control: the directory has a file' );
		$this->assertNotContains( 'wp-content/uploads/top.txt', $lines );
		$this->assertSame( array( 'wp-content/uploads' ), $state['lists']['group_paths'] );
		$this->assertContains( 'wp-content/uploads in the content directory is not in the backup: in a backup that path is the "uploads" group\'s, and this site has that group\'s directory in another place.', $state['warnings'] );
	}

	public function test_a_group_that_leads_to_another_groups_directory_is_backed_up_once(): void {
		$content = $this->site . '/wp-content';
		mkdir( $content . '/plugins/p', 0755, true );
		file_put_contents( $content . '/plugins/p/p.php', 'p' );
		$this->assertTrue( symlink( $content . '/plugins', $this->root . '/uploads-link' ) );
		// uploads leads to the plugins directory; then plugins and mu-plugins are one link, spelled the same.
		$this->assertTrue( symlink( $content . '/plugins', $this->root . '/shared-plugins' ) );
		foreach ( array(
			'uploads to plugins'       => array( array( 'plugins' => $content . '/plugins', 'uploads' => $this->root . '/uploads-link' ), array( 'plugins', 'uploads' ), array( 'plugins' ), 'The "uploads" directory is the same directory as the "plugins" directory and is backed up as part of it.' ),
			'one link for two groups'  => array( array( 'plugins' => $this->root . '/shared-plugins', 'mu-plugins' => $this->root . '/shared-plugins' ), array( 'plugins', 'mu-plugins' ), array( 'plugins' ), 'The "mu-plugins" directory is the same directory as the "plugins" directory and is backed up as part of it.' ),
		) as $case => list( $groups_dirs, $groups, $roots, $warning ) ) {
			$overrides = array_merge( array( 'abspath' => $this->site, 'content' => $content ), $groups_dirs );
			$resolved  = ScanRoots::resolve( $groups, '', $overrides );
			$this->assertSame( $roots, self::scanned_groups( $resolved['roots'] ), $case );
			$this->assertSame( array_fill_keys( array_diff( $groups, $roots ), 'merged' ), self::marked_groups( $resolved['roots'] ), $case . ': marked as merged' );
			$this->assertContains( $warning, $resolved['warnings'], $case );
			list( $lines, $state ) = $this->scan_roots( $resolved['roots'] );
			$this->assertSame( array( 'wp-content/plugins/p/p.php' ), $lines, $case . ': once' );
			$this->assertSame( 0, $state['counts']['unreadable'], $case . ': nothing is left out' );
		}
	}

	public function test_a_group_inside_a_links_target_that_lies_inside_a_plain_group_is_backed_up_once(): void {
		// plugins is a plain directory; themes is a link to plugins/bundle; mu-plugins is plain at plugins/bundle/mu.
		$content = $this->site . '/wp-content';
		mkdir( $content . '/plugins/bundle/mu', 0755, true );
		file_put_contents( $content . '/plugins/p.php', 'p' );
		file_put_contents( $content . '/plugins/bundle/b.css', 'b' );
		file_put_contents( $content . '/plugins/bundle/mu/m.php', 'm' );
		$this->assertTrue( symlink( $content . '/plugins/bundle', $this->root . '/themes-link' ) );
		$overrides = array(
			'abspath'    => $this->site,
			'content'    => $content,
			'plugins'    => $content . '/plugins',
			'themes'     => $this->root . '/themes-link',
			'mu-plugins' => $content . '/plugins/bundle/mu',
		);
		$resolved = ScanRoots::resolve( array( 'plugins', 'themes', 'mu-plugins' ), '', $overrides );
		list( $lines, $state ) = $this->scan_roots( $resolved['roots'] );
		sort( $lines );
		$this->assertSame( array( 'wp-content/mu-plugins/m.php', 'wp-content/plugins/p.php', 'wp-content/themes/b.css' ), $lines, 'each file once, each under the path of the group that backs it up' );
		$this->assertSame( 0, $state['counts']['unreadable'] );
	}

	public function test_a_group_in_the_directory_named_after_another_is_backed_up_under_its_own_name(): void {
		// uploads is kept outside the site, and mu-plugins is configured as the old wp-content/uploads directory:
		// each is archived under its own group's path, whatever its directory is called.
		$content   = $this->site . '/wp-content';
		$elsewhere = $this->root . '/srv-uploads';
		mkdir( $elsewhere, 0755 );
		file_put_contents( $elsewhere . '/new.jpg', 'new' );
		$overrides = array(
			'abspath'    => $this->site,
			'content'    => $content,
			'uploads'    => $elsewhere,
			'mu-plugins' => $content . '/uploads',
		);
		$resolved = ScanRoots::resolve( array( 'uploads', 'mu-plugins' ), '', $overrides );
		$this->assertSame( array( 'wp-content/uploads', 'wp-content/mu-plugins' ), array_column( $resolved['roots'], 'prefix' ) );
		list( $lines, $state ) = $this->scan_roots( $resolved['roots'] );
		$this->assertContains( 'wp-content/mu-plugins/top.txt', $lines, 'what is in the old wp-content/uploads directory is the must-use plugins\'' );
		$this->assertSame( array( 'wp-content/uploads/new.jpg' ), array_values( preg_grep( '#\Awp-content/uploads/#', $lines ) ), 'and the uploads are the ones kept elsewhere, nothing of the other directory under their path' );
		$this->assertSame( array(), array_values( preg_grep( '#\Awp-content/(?:uploads|mu-plugins)/#', $lines, PREG_GREP_INVERT ) ) );
		$this->assertSame( 0, $state['counts']['unreadable'] );
	}

	public function test_a_group_left_out_by_the_user_stays_out_of_the_content_directory(): void {
		$content = $this->site . '/wp-content';
		mkdir( $content . '/plugins/p', 0755, true );
		file_put_contents( $content . '/plugins/p/p.php', 'p' );
		file_put_contents( $content . '/index.php', 'i' );
		$overrides = array(
			'abspath'       => $this->site,
			'content'       => $content,
			'plugins'       => $content . '/plugins',
			'other-content' => $content,
		);
		list( $lines ) = $this->scan_roots( ScanRoots::resolve( array( 'other-content' ), '', $overrides )['roots'] );
		$this->assertContains( 'wp-content/index.php', $lines, 'the control: the content directory is backed up' );
		$this->assertNotContains( 'wp-content/plugins/p/p.php', $lines, 'the plugins, not chosen, are not swept into it' );
		list( $lines ) = $this->scan_roots( ScanRoots::resolve( array( 'plugins', 'other-content' ), '', $overrides )['roots'] );
		$this->assertContains( 'wp-content/plugins/p/p.php', $lines, 'the control: chosen, they are backed up' );
	}

	public function test_a_group_directory_that_is_or_holds_the_site_or_lies_in_the_storage_is_not_scanned(): void {
		$content = $this->site . '/wp-content';
		$storage = $this->root . '/storage';
		mkdir( $storage . '/backups', 0755, true );
		file_put_contents( $storage . '/backups/old.zip', 'z' );
		file_put_contents( $this->root . '/other-site.txt', 'o' );
		foreach ( array(
			// A plain uploads directory (not a link) set to: the WordPress directory, the directory above it, the
			// content directory, and a directory in the plugin's storage.
			'the site'          => array( $this->site, 'it is the WordPress directory or a directory that holds it' ),
			'above the site'    => array( $this->root, 'it is the WordPress directory or a directory that holds it' ),
			'the content'       => array( $content, 'it is the content directory or a directory that holds it' ),
			'in the storage'    => array( $storage . '/backups', "it lies in the plugin's storage directory" ),
		) as $case => list( $uploads, $reason ) ) {
			$resolved = ScanRoots::resolve( array( 'uploads' ), $storage, array( 'abspath' => $this->site, 'content' => $content, 'uploads' => $uploads ) );
			list( $lines, $state ) = $this->scan_roots( $resolved['roots'] );
			$this->assertSame( array(), $lines, $case );
			$this->assertSame( 1, $state['counts']['unreadable'], $case );
			$this->assertStringContainsString( 'The "uploads" content directory was not scanned: ' . $reason, implode( "\n", $state['warnings'] ), $case );
		}
		// The control: the same group in its usual place is scanned.
		$resolved      = ScanRoots::resolve( array( 'uploads' ), $storage, array( 'abspath' => $this->site, 'content' => $content, 'uploads' => $content . '/uploads' ) );
		list( $lines ) = $this->scan_roots( $resolved['roots'] );
		$this->assertContains( 'wp-content/uploads/top.txt', $lines );
	}

	public function test_a_refused_link_does_not_take_its_path_from_a_group_that_can_be_backed_up(): void {
		// plugins is configured as wp-content/themes and is a link to the site (refused); themes is kept elsewhere
		// and archived as wp-content/themes, its own group's path.
		$content = $this->site . '/wp-content';
		$themes  = $this->root . '/srv-themes';
		mkdir( $themes . '/t', 0755, true );
		file_put_contents( $themes . '/t/style.css', 't' );
		$this->assertTrue( symlink( $this->site, $content . '/themes' ) );
		$resolved = ScanRoots::resolve( array( 'plugins', 'themes' ), '', array( 'abspath' => $this->site, 'content' => $content, 'plugins' => $content . '/themes', 'themes' => $themes ) );
		$this->assertSame( array( 'wp-content/plugins', 'wp-content/themes' ), array_column( $resolved['roots'], 'prefix' ) );
		list( $lines, $state ) = $this->scan_roots( $resolved['roots'] );
		$this->assertSame( array( 'wp-content/themes/t/style.css' ), $lines );
		$this->assertSame( 1, $state['counts']['unreadable'], 'only the refused link' );
		unlink( $content . '/themes' );
	}

	public function test_where_a_link_and_a_directory_are_one_directory_the_directory_keeps_its_path(): void {
		$content = $this->site . '/wp-content';
		$this->assertTrue( symlink( $content . '/uploads', $this->root . '/plugins-link' ) );
		$resolved = ScanRoots::resolve( array( 'plugins', 'uploads' ), '', array( 'abspath' => $this->site, 'content' => $content, 'plugins' => $this->root . '/plugins-link', 'uploads' => $content . '/uploads' ) );
		$this->assertSame( array( 'uploads' ), self::scanned_groups( $resolved['roots'] ) );
		$this->assertSame( array( 'plugins' => 'merged' ), self::marked_groups( $resolved['roots'] ) );
		$this->assertContains( 'The "plugins" directory is the same directory as the "uploads" directory and is backed up as part of it.', $resolved['warnings'] );
		list( $lines ) = $this->scan_roots( $resolved['roots'] );
		$this->assertContains( 'wp-content/uploads/top.txt', $lines, 'the media keep their own path' );
	}

	public function test_a_directory_at_the_archive_path_of_a_group_kept_elsewhere_is_left_out_with_a_warning(): void {
		// uploads is configured outside the site ("wp-content/uploads" in the archive); an old wp-content/uploads
		// directory is still there and would give the same archive paths.
		$content = $this->site . '/wp-content';
		$elsewhere = $this->root . '/srv-uploads';
		mkdir( $elsewhere . '/2026', 0755, true );
		file_put_contents( $elsewhere . '/2026/new.jpg', 'new' );
		file_put_contents( $content . '/index.php', 'i' );
		$overrides = array(
			'abspath'       => $this->site,
			'content'       => $content,
			'uploads'       => $elsewhere,
			'other-content' => $content,
		);
		$this->assertFileExists( $content . '/uploads/top.txt', 'the control: the old directory has files at the same archive paths' );
		$resolved = ScanRoots::resolve( array( 'uploads', 'other-content' ), '', $overrides );
		$this->assertSame( array( 'wp-content/uploads', 'wp-content' ), array_column( $resolved['roots'], 'prefix' ) );
		list( $lines, $state ) = $this->scan_roots( $resolved['roots'] );
		$this->assertSame( array( 'wp-content/uploads/2026/new.jpg', 'wp-content/index.php' ), $lines, 'each archive path once, from the directory the site uses' );
		$this->assertSame( array( 'wp-content/uploads' ), $state['lists']['group_paths'], 'the old directory is a finding the pre-flight asks about' );
		$this->assertSame( array(), $state['lists']['unreadable'], 'and not one of the entries that could not be read' );
		$this->assertContains( 'wp-content/uploads in the content directory is not in the backup: in a backup that path is the "uploads" group\'s, and this site has that group\'s directory in another place.', $state['warnings'] );

		// The control: with uploads where WordPress keeps it by default, nothing is left out and nothing is said.
		$plain = ScanRoots::resolve( array( 'uploads', 'other-content' ), '', array_merge( $overrides, array( 'uploads' => $content . '/uploads' ) ) );
		$this->assertSame( array(), $plain['warnings'] );
	}

	public function test_a_cancelled_scan_leaves_no_work_directory(): void {
		$this->types->add( new FixtureJobType( 'scan-cancel', array( $this->step() ) ) );
		$job = $this->repo->create( 'scan-cancel' );
		$this->assertSame( TickResult::MORE, $this->runner( 1 )->tick( $job->id, $this->now )->status );
		$this->assertDirectoryExists( Residue::work_dir( $job->storage_path, $job->id ) );
		$stored = $this->repo->find( $job->id );
		$this->repo->transition( $stored, Job::CANCELLED );
		$this->runner( 3 )->cleanup( $this->repo->find( $job->id ) );
		$this->assertDirectoryDoesNotExist( Residue::work_dir( $job->storage_path, $job->id ), 'the engine removes the work directory; the step itself has nothing to clean' );
	}

	public function test_roots_resolve_to_canonical_prefixes_and_skip_the_storage_directory(): void {
		$resolved = ScanRoots::resolve( ScanRoots::GROUPS, $this->dirs->base() );
		$groups   = array_column( $resolved['roots'], 'group' );
		$this->assertContains( 'plugins', $groups );
		$this->assertContains( 'other-content', $groups );
		foreach ( $resolved['roots'] as $root ) {
			$this->assertStringStartsWith( 'wp-content', $root['prefix'], $root['group'] );
			$this->assertStringNotContainsString( '\\', $root['prefix'] );
			$this->assertContains( rtrim( $this->dirs->base(), '/' ), $root['skip'], 'the plugin never backs up its own storage' );
			if ( 'other-content' === $root['group'] ) {
				$this->assertContains( rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' ), $root['also_skip'], 'the other groups are not scanned twice' );
			}
		}
		// Whatever the directories are called and wherever they are: each group under its own name.
		$this->assertSame( 'wp-content/plugins', ScanRoots::prefix( 'plugins' ) );
		$this->assertSame( 'wp-content/mu-plugins', ScanRoots::prefix( 'mu-plugins' ) );
		$this->assertSame( 'wp-content', ScanRoots::prefix( 'other-content' ) );
	}
}
