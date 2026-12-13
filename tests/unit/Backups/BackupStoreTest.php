<?php

namespace WPCheckpoint\Tests\Unit\Backups;

use WPCheckpoint\Archive\ArchiveVerifier;
use WPCheckpoint\Backups\BackupStore;
use WPCheckpoint\Backups\VerifyRecord;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Tests\Fixtures\Archive\ArchiveBuilder;
use WPCheckpoint\Tests\Fixtures\Support\CountingStream;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The backups directory as the Backups screen sees it: which files are a
 * backup's own, what a summary says, what deleting touches and whether a
 * record of a check still belongs to the manifest.
 */
final class BackupStoreTest extends TestCase {

	const BASE  = ArchiveBuilder::BASE; // example-20260918-100000-a1b2
	const OLDER = 'example-20260101-000000-0000';
	const NEWER = 'another-20261231-235959-ffff';

	/** @var ArchiveBuilder|null */
	private $builder;

	/** @var string */
	private $dir;

	protected function set_up(): void {
		parent::set_up();
		$this->builder = ( new ArchiveBuilder() )->typical()->build();
		$this->dir     = $this->builder->dir;
	}

	protected function tear_down(): void {
		$this->builder->cleanup();
		// PHPUnit keeps finished test objects: release the fixture's contents.
		$this->builder = null;
	}

	private function store(): BackupStore {
		return new BackupStore( $this->dir );
	}

	private function put( string $name, string $content = 'x' ): void {
		file_put_contents( $this->dir . '/' . $name, $content );
	}

	private function names(): array {
		$names = array_values( array_diff( (array) scandir( $this->dir ), array( '.', '..' ) ) );
		sort( $names );
		return $names;
	}

	private function job( string $type, string $base, int $id = 5 ): Job {
		$job          = new Job();
		$job->id      = $id;
		$job->type    = $type;
		$job->status  = Job::RUNNING;
		$job->options = array( 'base' => $base );
		return $job;
	}

	private function write_record( string $base, string $manifest_sha256 ): void {
		$result = ArchiveVerifier::open( $this->builder->manifest_path, $this->builder->work_dir(), ArchiveVerifier::DEPTH_STRUCTURE )->run();
		$this->put( VerifyRecord::file_name( $base ), VerifyRecord::to_json( VerifyRecord::from_result( $base, $manifest_sha256, 1758600000, ArchiveVerifier::DEPTH_STRUCTURE, $result, 3 ) ) );
	}

	public function test_own_files_are_the_manifest_the_record_and_the_volumes_of_that_name(): void {
		foreach ( array( '.manifest.json', '.verify.json', '.wpcheckpoint.zip', '.wpcheckpoint.tar', '.part001.wpcheckpoint.zip', '.part1000.wpcheckpoint.tar' ) as $suffix ) {
			$this->assertTrue( BackupStore::is_own_file( self::BASE, self::BASE . $suffix ), $suffix );
		}
		foreach ( array(
			self::BASE . '.manifest.json.bak',
			self::BASE . '.part01.wpcheckpoint.zip',
			self::BASE . '.partABC.wpcheckpoint.zip',
			self::BASE . '.notes.wpcheckpoint.zip',
			self::BASE . '.log',
			self::BASE . '.wpcheckpoint.zip/x',
			self::BASE . 'x.manifest.json',
			'x' . self::BASE . '.manifest.json',
			self::OLDER . '.manifest.json',
			'.htaccess',
			'index.php',
		) as $name ) {
			$this->assertFalse( BackupStore::is_own_file( self::BASE, $name ), $name );
		}
	}

	public function test_backups_are_listed_newest_export_first_and_other_files_are_not_backups(): void {
		copy( $this->builder->manifest_path, $this->dir . '/' . self::OLDER . '.manifest.json' );
		copy( $this->builder->manifest_path, $this->dir . '/' . self::NEWER . '.manifest.json' );
		$this->put( 'notes.manifest.json' );
		$this->put( 'Example-20260918-100000-a1b2.manifest.json' );
		mkdir( $this->dir . '/dir-20260918-100000-a1b2.manifest.json' );
		$this->assertSame( array( self::NEWER, self::BASE, self::OLDER ), $this->store()->bases() );
		$page = $this->store()->page( 2, 2, array() );
		$this->assertSame( 3, $page['total'] );
		$this->assertSame( array( self::OLDER ), array_column( $page['items'], 'base' ) );
	}

	public function test_a_storage_path_with_glob_characters_still_lists_and_deletes(): void {
		$odd = dirname( $this->dir ) . '/store[ab]'; // A character class: glob() would look for storea or storeb.
		mkdir( $odd );
		copy( $this->builder->manifest_path, $odd . '/' . self::BASE . '.manifest.json' );
		file_put_contents( $odd . '/' . self::BASE . '.verify.json', '{}' );
		$store = new BackupStore( $odd );
		$this->assertSame( array( self::BASE ), $store->bases() );
		$this->assertSame( 2, $store->delete( self::BASE, array() ) );
		$this->assertSame( array( '.', '..' ), scandir( $odd ) );
	}

	public function test_a_summary_counts_the_volumes_and_says_whether_all_are_here(): void {
		$summary = $this->store()->page( 1, 10, array() )['items'][0];
		$this->assertTrue( $summary['valid'] );
		$this->assertTrue( $summary['complete'] );
		$this->assertSame( count( $this->builder->volumes ), $summary['volumes'] );
		$this->assertSame( array_sum( array_map( 'filesize', $this->builder->volumes ) ), $summary['bytes'] );
		$this->assertSame( '', $summary['in_use'] );
		$this->assertFalse( $summary['delete_incomplete'] );
		$this->assertSame( 'none', $summary['verification']['state'] );

		$handle = fopen( $this->builder->volumes[0], 'r+' );
		ftruncate( $handle, 10 );
		fclose( $handle );
		$details = $this->store()->details( self::BASE, array() );
		$this->assertFalse( $details['complete'] );
		$this->assertFalse( $details['volume_files'][0]['size_ok'] );
		$this->assertTrue( $details['volume_files'][0]['present'] );
		$this->assertNull( $details['volume_files'][0]['sha256'], 'the first volume is block-hashed: its manifest hash is not a file hash' );
		$last = count( $details['volume_files'] ) - 1;
		$this->assertSame( hash_file( 'sha256', $this->builder->volumes[ $last ] ), $details['volume_files'][ $last ]['sha256'] );
		$this->assertSame( hash_file( 'sha256', $this->builder->manifest_path ), $details['manifest_file']['sha256'] );
		$this->assertNull( $this->store()->details( self::OLDER, array() ) );
	}

	/**
	 * The manifest of the fixture with files.unread set (null: without it, as one made before it was recorded).
	 *
	 * @param array<string, mixed>|null $unread files.unread.
	 */
	private function with_unread( $unread, string $base = self::BASE, array $lists = array() ): void {
		$manifest = json_decode( (string) file_get_contents( $this->builder->manifest_path ), true );
		unset( $manifest['files']['unread'], $manifest['files']['left_out'], $manifest['files']['not_held'] );
		if ( null !== $unread ) {
			$manifest['files']['unread'] = $unread;
		}
		$manifest['files'] = array_merge( $manifest['files'], $lists ); // files.left_out, files.not_held.
		file_put_contents( $this->dir . '/' . $base . '.manifest.json', json_encode( $manifest, JSON_UNESCAPED_SLASHES ) );
	}

	public function test_a_backup_says_whether_it_is_incomplete_and_what_is_not_in_it_and_the_newest_is_found(): void {
		$this->with_unread( null );
		$this->assertNull( $this->store()->page( 1, 10, array() )['items'][0]['unread'], 'not said: not "complete"' );
		$this->assertNull( $this->store()->newest_incomplete() );
		$this->assertSame( array(), $this->store()->details( self::BASE, array() )['unread_paths'] );

		$this->with_unread(
			array(
				'count' => 3,
				'paths' => array( 'wp-content/uploads/locked' ),
				'more'  => 2,
			)
		);
		$this->assertSame( 3, $this->store()->page( 1, 10, array() )['items'][0]['unread'] );
		$details = $this->store()->details( self::BASE, array() );
		$this->assertSame( array( 'wp-content/uploads/locked' ), $details['unread_paths'] );
		$this->assertSame( 2, $details['unread_more'] );
		$of = array(
			'complete' => false,
			'unread'   => 3,
			'left_out' => 0,
			'not_held' => 0,
			'groups'   => array(),
		);
		$this->assertSame(
			array(
				'base' => self::BASE,
				'of'   => $of,
			),
			$this->store()->newest_incomplete()
		);
		$this->assertSame( $of, $this->store()->page( 1, 10, array() )['items'][0]['completeness'] );

		// Entries left out make it incomplete; entries the format does not hold do not, and are named in the details.
		$none = array(
			'count' => 0,
			'paths' => array(),
			'more'  => 0,
		);
		$this->with_unread(
			$none,
			self::BASE,
			array(
				'left_out' => array( 'count' => 1, 'paths' => array( 'wp-content/uploads/bad?.txt' ), 'more' => 0 ),
				'not_held' => array( 'count' => 4, 'paths' => array( 'wp-content/plugins/dev' ), 'more' => 3 ),
			)
		);
		$this->assertSame( 1, $this->store()->newest_incomplete()['of']['left_out'] );
		$details = $this->store()->details( self::BASE, array() );
		$this->assertSame( array( 'wp-content/uploads/bad?.txt' ), $details['left_out_paths'] );
		$this->assertSame( array( 'wp-content/plugins/dev' ), $details['not_held_paths'] );
		$this->assertSame( 3, $details['not_held_more'] );
		$this->with_unread( $none, self::BASE, array( 'not_held' => array( 'count' => 4, 'paths' => array(), 'more' => 4 ) ) );
		$this->assertNull( $this->store()->newest_incomplete(), 'links and special files alone leave it complete' );
		$this->assertSame( 4, $this->store()->page( 1, 10, array() )['items'][0]['completeness']['not_held'] );

		// Only the newest: an older incomplete one behind a complete one is not news.
		$this->with_unread( array( 'count' => 3, 'paths' => array( 'wp-content/uploads/locked' ), 'more' => 2 ) );
		$this->with_unread(
			array(
				'count' => 0,
				'paths' => array(),
				'more'  => 0,
			),
			'example-20991231-235959-ffff'
		);
		$this->assertNull( $this->store()->newest_incomplete() );
		$this->assertSame( 0, $this->store()->page( 1, 10, array() )['items'][0]['unread'], 'the control: the newest is listed first and complete' );
	}

	public function test_details_say_nothing_that_identifies_the_site_or_the_server(): void {
		$details = $this->store()->details( self::BASE, array() );
		$this->assertSame( array( 'charset', 'collate', 'locale', 'multisite', 'php_version', 'table_prefix', 'wp_version' ), self::sorted_keys( $details['site'] ) );
		$json = (string) json_encode( $details );
		$this->assertStringNotContainsString( 'example.com', $json );
		$this->assertStringNotContainsString( '/var/www/html', $json );
		$this->assertStringNotContainsString( 'MariaDB', $json );
	}

	private static function sorted_keys( array $data ): array {
		$keys = array_keys( $data );
		sort( $keys );
		return $keys;
	}

	public function test_a_file_larger_than_any_manifest_is_never_read(): void {
		CountingStream::register();
		try {
			$store = new BackupStore( CountingStream::url( $this->dir ) );
			$this->write_record( self::BASE, hash_file( 'sha256', $this->builder->manifest_path ) );
			$store->page( 1, 10, array() );
			$this->assertGreaterThan( 0, CountingStream::bytes_read( $this->builder->manifest_path ), 'the observer sees reads of a manifest of normal size' );

			$handle = fopen( $this->builder->manifest_path, 'r+' );
			ftruncate( $handle, \WPCheckpoint\Archive\Manifest::MAX_JSON_BYTES + 1 );
			fclose( $handle );
			CountingStream::$read = array();
			$store->page( 1, 10, array() );
			$store->details( self::BASE, array() );
			$store->verification( self::BASE );
			$this->assertSame( 0, CountingStream::bytes_read( $this->builder->manifest_path ), 'not one byte of it is read, let alone hashed' );
		} finally {
			CountingStream::unregister();
		}
	}

	public function test_an_interrupted_delete_is_shown_and_can_be_finished(): void {
		$failing = $this->builder->volumes[1];
		$store   = new BackupStore(
			$this->dir,
			static function ( string $path ) use ( $failing ): bool {
				return $path === $failing ? false : unlink( $path );
			}
		);
		$this->write_record( self::BASE, hash_file( 'sha256', $this->builder->manifest_path ) );
		try {
			$store->delete( self::BASE, array() );
			$this->fail( 'the delete must report the file it could not remove' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'A file of the backup could not be deleted (2 of 4 deleted); delete it again once the file can be removed.', $e->getMessage() );
		}
		$summary = $this->store()->page( 1, 10, array() )['items'][0];
		$this->assertTrue( $summary['delete_incomplete'], 'the list says the delete did not finish' );
		$this->assertFalse( $summary['complete'] );
		$this->assertTrue( $this->store()->delete_incomplete( self::BASE ) );
		$this->assertFileExists( $this->builder->manifest_path, 'the manifest goes last, so the backup stays listed' );
		$this->assertFileDoesNotExist( $this->dir . '/' . VerifyRecord::file_name( self::BASE ), 'no record says anything about a half-deleted backup' );

		$this->assertSame( 2, $this->store()->delete( self::BASE, array() ) );
		$this->assertSame( array(), $this->names() );
		$this->assertFalse( $this->store()->delete_incomplete( self::BASE ) );
	}

	public function test_a_delete_that_died_after_writing_its_marker_is_shown(): void {
		$this->put( self::BASE . BackupStore::DELETING_SUFFIX, '' );
		$summary = $this->store()->page( 1, 10, array() )['items'][0];
		$this->assertTrue( $summary['delete_incomplete'] );
		$this->assertTrue( BackupStore::is_own_file( self::BASE, self::BASE . '.deleting' ) );
		$this->assertSame( 3, $this->store()->delete( self::BASE, array() ) );
		$this->assertSame( array(), $this->names() );
	}

	public function test_a_file_larger_than_any_manifest_is_not_valid_and_no_record_applies_to_it(): void {
		$this->write_record( self::BASE, hash_file( 'sha256', $this->builder->manifest_path ) );
		$handle = fopen( $this->builder->manifest_path, 'r+' );
		ftruncate( $handle, \WPCheckpoint\Archive\Manifest::MAX_JSON_BYTES + 1 );
		fclose( $handle );
		$this->assertSame( 'manifest_changed', $this->store()->verification( self::BASE )['state'] );
		$this->assertFalse( $this->store()->page( 1, 10, array() )['items'][0]['valid'] );
	}

	public function test_an_unreadable_manifest_is_listed_as_not_valid(): void {
		$this->put( self::OLDER . '.manifest.json', '{"format":' );
		$items = $this->store()->page( 1, 10, array() )['items'];
		$this->assertSame( self::OLDER, $items[1]['base'] );
		$this->assertFalse( $items[1]['valid'] );
	}

	public function test_delete_removes_exactly_the_backups_own_files(): void {
		// A backup whose manifest lists the volumes of another: deleting it never follows that list.
		copy( $this->builder->manifest_path, $this->dir . '/' . self::OLDER . '.manifest.json' );
		$this->put( self::OLDER . '.part001.wpcheckpoint.zip' );
		$this->put( self::OLDER . '.verify.json' );
		$this->put( self::OLDER . '.manifest.json.bak' );
		$this->put( self::OLDER . '.log' );
		$before = $this->names();
		$this->assertSame( 3, $this->store()->delete( self::OLDER, array() ) );
		$this->assertSame(
			array_values( array_diff( $before, array( self::OLDER . '.manifest.json', self::OLDER . '.part001.wpcheckpoint.zip', self::OLDER . '.verify.json' ) ) ),
			$this->names()
		);
		foreach ( $this->builder->volumes as $volume ) {
			$this->assertFileExists( $volume );
		}
	}

	public function test_a_backup_in_use_is_neither_deleted_nor_touched(): void {
		$before = $this->names();
		foreach ( array( 'verify', 'restore' ) as $type ) {
			$active = array( $this->job( $type, self::BASE ) );
			$this->assertNotSame( '', $this->store()->page( 1, 10, $active )['items'][0]['in_use'] );
			try {
				$this->store()->delete( self::BASE, $active );
				$this->fail( 'a backup in use must not be deleted' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( sprintf( 'This backup is being %s (job 5).', 'verify' === $type ? 'verified' : 'restored' ), $e->getMessage() );
			}
			$this->assertSame( $before, $this->names() );
		}
		// A job about another backup does not hold this one.
		$this->assertSame( '', $this->store()->page( 1, 10, array( $this->job( 'restore', self::OLDER ) ) )['items'][0]['in_use'] );
	}

	public function test_a_record_applies_only_to_the_manifest_it_was_made_for(): void {
		$this->write_record( self::BASE, hash_file( 'sha256', $this->builder->manifest_path ) );
		$verification = $this->store()->verification( self::BASE );
		$this->assertSame( 'current', $verification['state'] );
		$this->assertSame( 'passed_partial', $verification['record']['outcome'] );

		// The manifest replaced (uploaded again, edited by hand): the record no longer applies.
		file_put_contents( $this->builder->manifest_path, "\n", FILE_APPEND );
		$this->assertSame( 'manifest_changed', $this->store()->verification( self::BASE )['state'] );

		// A damaged record, or one about another backup, is no record.
		$this->put( VerifyRecord::file_name( self::BASE ), '{"format":"wpcheckpoint-verify"' );
		$this->assertSame( array( 'state' => 'none', 'record' => null ), $this->store()->verification( self::BASE ) );
		$this->write_record( self::OLDER, hash_file( 'sha256', $this->builder->manifest_path ) );
		rename( $this->dir . '/' . VerifyRecord::file_name( self::OLDER ), $this->dir . '/' . VerifyRecord::file_name( self::BASE ) );
		$this->assertSame( 'none', $this->store()->verification( self::BASE )['state'] );
	}
}
