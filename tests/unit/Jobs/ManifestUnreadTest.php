<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Jobs\ExportPlan;
use WPCheckpoint\Jobs\FileScanStep;
use WPCheckpoint\Jobs\ManifestStep;
use WPCheckpoint\Jobs\WorkLost;
use WPCheckpoint\Tests\Fixtures\MemoryBudget;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * ManifestStep::unread(): the manifest's files.unread from the scan's summary and its list of unreadable paths, read
 * a line at a time and no further than the caps.
 */
final class ManifestUnreadTest extends TestCase {

	/** @var string */
	private $work = '';

	protected function set_up(): void {
		parent::set_up();
		$this->work = Sandbox::make( 'manifest-unread' );
	}

	protected function tear_down(): void {
		if ( '' !== $this->work ) {
			Sandbox::remove( $this->work );
		}
		parent::tear_down();
	}

	/**
	 * The scan's summary and list, as the scan step writes them: one JSON string a line.
	 *
	 * @param string[] $paths Paths.
	 * @return int The list's length.
	 */
	private function scanned( array $paths, ?int $count = null, ?int $bytes = null ): int {
		$list = '';
		foreach ( $paths as $p ) {
			$list .= json_encode( $p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		}
		file_put_contents( $this->work . '/' . FileScanStep::UNREAD, $list );
		ExportPlan::write(
			$this->work,
			FileScanStep::SUMMARY,
			array(
				'unread' => array(
					'count' => null === $count ? count( $paths ) : $count,
					'bytes' => null === $bytes ? strlen( $list ) : $bytes,
				),
			)
		);
		return strlen( $list );
	}

	public function test_the_paths_are_taken_up_to_the_caps_and_the_rest_counted(): void {
		$this->scanned( array( 'wp-content/uploads/locked', 'wp-content/caf' . "\u{00E9}" . '/a "b".txt' ) );
		$this->assertSame(
			array(
				'unread' => array(
					'count' => 2,
					'paths' => array( 'wp-content/uploads/locked', 'wp-content/caf' . "\u{00E9}" . '/a "b".txt' ),
					'more'  => 0,
				),
			),
			ManifestStep::unread( $this->work )
		);

		// More than the most paths: the first MAX_UNREAD_PATHS, the rest counted.
		$many = array();
		for ( $i = 0; $i < Manifest::MAX_UNREAD_PATHS + 7; $i++ ) {
			$many[] = sprintf( 'wp-content/uploads/%05d', $i );
		}
		$this->scanned( $many );
		$unread = ManifestStep::unread( $this->work )['unread'];
		$this->assertSame( array_slice( $many, 0, Manifest::MAX_UNREAD_PATHS ), $unread['paths'] );
		$this->assertSame( 7, $unread['more'] );

		// More than the most bytes: the paths that fit, the rest counted.
		$long = array();
		for ( $i = 0; $i < 70; $i++ ) {
			$long[] = str_pad( sprintf( 'wp-content/uploads/%02d/', $i ), 4000, 'x' );
		}
		$this->scanned( $long );
		$unread = ManifestStep::unread( $this->work )['unread'];
		$this->assertCount( intdiv( Manifest::MAX_UNREAD_BYTES, 4000 ), $unread['paths'] );
		$this->assertSame( 70, $unread['count'] );
		$this->assertSame( 70 - count( $unread['paths'] ), $unread['more'] );
		$this->assertLessThanOrEqual( Manifest::MAX_UNREAD_BYTES, strlen( implode( '', $unread['paths'] ) ) );

		// Every result is what the manifest reads.
		foreach ( array( $unread ) as $field ) {
			$base                    = json_decode( (string) file_get_contents( __DIR__ . '/../../Fixtures/Manifest/valid/base.json' ), true );
			$base['files']['unread'] = $field;
			$this->assertSame( $field, Manifest::from_json( (string) json_encode( $base ) )->unread() );
		}
	}

	public function test_none_unread_is_a_complete_backup_and_a_scan_that_did_not_keep_the_list_says_nothing(): void {
		$this->scanned( array() );
		$this->assertSame( array( 'unread' => array( 'count' => 0, 'paths' => array(), 'more' => 0 ) ), ManifestStep::unread( $this->work ) );
		Sandbox::remove( $this->work . '/' . FileScanStep::UNREAD );
		$this->assertSame( array( 'unread' => array( 'count' => 0, 'paths' => array(), 'more' => 0 ) ), ManifestStep::unread( $this->work ), 'none to read: no list needed' );

		// A scan of a version before the list was kept: whether the backup is complete is not known.
		ExportPlan::write( $this->work, FileScanStep::SUMMARY, array( 'counts' => array( 'unreadable' => 3 ) ) );
		$this->assertSame( array(), ManifestStep::unread( $this->work ) );
		$this->assertSame( array(), ManifestStep::unread( $this->work . '/no-such-work' ), 'and none without a scan (a backup of the database)' );
	}

	public function test_a_list_shorter_than_the_scan_recorded_is_a_changed_work_directory_and_a_line_not_a_path_fails(): void {
		$length = $this->scanned( array( 'wp-content/a', 'wp-content/b' ) );
		$this->scanned( array( 'wp-content/a', 'wp-content/b' ), 2, $length + 1 );
		try {
			ManifestStep::unread( $this->work );
			$this->fail( 'a short list was taken' );
		} catch ( WorkLost $e ) {
			$this->assertStringContainsString( 'shorter than the scan recorded', $e->getMessage() );
		}

		Sandbox::remove( $this->work . '/' . FileScanStep::UNREAD );
		try {
			ManifestStep::unread( $this->work );
			$this->fail( 'a missing list was taken' );
		} catch ( WorkLost $e ) {
			$this->assertStringContainsString( 'missing', $e->getMessage() );
		}

		$bad = "\"wp-content/a\"\n{\"not\":\"a path\"}\n";
		file_put_contents( $this->work . '/' . FileScanStep::UNREAD, $bad );
		ExportPlan::write( $this->work, FileScanStep::SUMMARY, array( 'unread' => array( 'count' => 2, 'bytes' => strlen( $bad ) ) ) );
		try {
			ManifestStep::unread( $this->work );
			$this->fail( 'a line that is not a path was taken' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'A line of the list of unreadable paths is not a path.', $e->getMessage() );
		}

		// Bytes past the length the scan recorded (a unit that ran after its last checkpoint) are not read.
		$length = $this->scanned( array( 'wp-content/a' ) );
		file_put_contents( $this->work . '/' . FileScanStep::UNREAD, "\"wp-content/after\"\n", FILE_APPEND );
		$this->assertSame( array( 'wp-content/a' ), ManifestStep::unread( $this->work )['unread']['paths'] );
		$this->assertSame( 1, ManifestStep::unread( $this->work )['unread']['count'] );
		$this->assertSame( strlen( "\"wp-content/a\"\n" ), $length, 'the control: what the scan recorded' );
	}

	/**
	 * Lines that are not listed (a path longer than any the manifest takes) count toward the caps: the reading stops
	 * there, it does not go on through the list for a path it can take.
	 */
	public function test_no_more_lines_are_read_than_paths_could_be_listed(): void {
		$paths = array_fill( 0, Manifest::MAX_UNREAD_PATHS, 'wp-content/' . str_repeat( 'x', Manifest::MAX_STRING ) );
		$paths[] = 'wp-content/after.txt';
		$this->scanned( $paths );
		$unread = ManifestStep::unread( $this->work )['unread'];
		$this->assertSame( array(), $unread['paths'] );
		$this->assertSame( Manifest::MAX_UNREAD_PATHS + 1, $unread['more'] );
	}

	/**
	 * However long the list, taking the manifest's part of it holds a bounded part of it in memory: the caps, not the
	 * list (a list of 400,000 paths, about 16 MB, read within 4 MB).
	 */
	public function test_the_list_is_read_within_a_bound_whatever_its_length(): void {
		$handle = fopen( $this->work . '/' . FileScanStep::UNREAD, 'wb' );
		$line   = json_encode( str_pad( 'wp-content/uploads/', 40, 'x' ) ) . "\n";
		for ( $i = 0; $i < 400000; $i++ ) {
			fwrite( $handle, $line );
		}
		fclose( $handle );
		ExportPlan::write( $this->work, FileScanStep::SUMMARY, array( 'unread' => array( 'count' => 400000, 'bytes' => 400000 * strlen( $line ) ) ) );
		$this->assertGreaterThan( 16000000, filesize( $this->work . '/' . FileScanStep::UNREAD ), 'the control: the list is far over the bound' );
		$unread = MemoryBudget::within(
			4 * 1048576,
			function (): array {
				return ManifestStep::unread( $this->work )['unread'];
			}
		);
		$this->assertCount( Manifest::MAX_UNREAD_PATHS, $unread['paths'] );
		$this->assertSame( 400000 - Manifest::MAX_UNREAD_PATHS, $unread['more'] );
	}
}
