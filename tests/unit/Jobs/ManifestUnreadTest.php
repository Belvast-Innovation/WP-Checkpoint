<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Jobs\ExportPlan;
use WPCheckpoint\Jobs\FileScanStep;
use WPCheckpoint\Jobs\ManifestStep;
use WPCheckpoint\Jobs\PackStep;
use WPCheckpoint\Jobs\WorkLost;
use WPCheckpoint\Tests\Fixtures\MemoryBudget;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * ManifestStep::entry_lists(): the manifest's files.unread, files.left_out and files.not_held from the lists the scan
 * and the pack step kept (each in its summary), read a line at a time and no further than the caps of each list.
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
	 * A list as the steps write them: one JSON string a line.
	 *
	 * @param string[] $paths Paths.
	 * @return string
	 */
	private static function lines( array $paths ): string {
		$list = '';
		foreach ( $paths as $p ) {
			$list .= json_encode( $p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		}
		return $list;
	}

	/**
	 * The scan's summary and its lists.
	 *
	 * @param array<string, string[]>                        $lists List => paths (a list not given is not said).
	 * @param array<string, array{0: int|null, 1: int|null}> $said  List => [count, bytes] to say instead of the true ones.
	 * @return int The unread list's length.
	 */
	private function scanned( array $lists, array $said = array() ): int {
		$summary = array();
		foreach ( $lists as $list => $paths ) {
			$text = self::lines( $paths );
			file_put_contents( $this->work . '/' . FileScanStep::LISTS[ $list ], $text );
			$summary[ $list ] = array(
				'count' => $said[ $list ][0] ?? count( $paths ),
				'bytes' => $said[ $list ][1] ?? strlen( $text ),
			);
		}
		ExportPlan::write( $this->work, FileScanStep::SUMMARY, $summary );
		return isset( $lists['unread'] ) ? strlen( self::lines( $lists['unread'] ) ) : 0;
	}

	/**
	 * The pack step's summary and its lists.
	 *
	 * @param array<string, string[]>|null $lists List => paths; null: a pack step that kept none (a version before them).
	 * @return void
	 */
	private function packed( $lists ): void {
		$summary = array( 'files' => 1 );
		foreach ( null === $lists ? array() : $lists as $list => $paths ) {
			$text = self::lines( $paths );
			file_put_contents( $this->work . '/' . PackStep::LISTS[ $list ], $text );
			$summary[ $list ] = array(
				'count' => count( $paths ),
				'bytes' => strlen( $text ),
			);
		}
		ExportPlan::write( $this->work, PackStep::SUMMARY, $summary );
	}

	public function test_the_paths_are_taken_up_to_the_caps_and_the_rest_counted(): void {
		$this->scanned( array( 'unread' => array( 'wp-content/uploads/locked', 'wp-content/caf' . "\u{00E9}" . '/a "b".txt' ) ) );
		$this->assertSame(
			array(
				'unread'   => array(
					'count' => 2,
					'paths' => array( 'wp-content/uploads/locked', 'wp-content/caf' . "\u{00E9}" . '/a "b".txt' ),
					'more'  => 0,
				),
				'left_out' => array( 'count' => 0, 'paths' => array(), 'more' => 0 ),
				'not_held' => array( 'count' => 0, 'paths' => array(), 'more' => 0 ),
			),
			ManifestStep::entry_lists( $this->work ),
			'a list a step does not say has none'
		);

		// More than the most paths: the first MAX_UNREAD_PATHS, the rest counted.
		$many = array();
		for ( $i = 0; $i < Manifest::MAX_UNREAD_PATHS + 7; $i++ ) {
			$many[] = sprintf( 'wp-content/uploads/%05d', $i );
		}
		$this->scanned( array( 'unread' => $many ) );
		$unread = ManifestStep::entry_lists( $this->work )['unread'];
		$this->assertSame( array_slice( $many, 0, Manifest::MAX_UNREAD_PATHS ), $unread['paths'] );
		$this->assertSame( 7, $unread['more'] );

		// More than the most bytes: the paths that fit, the rest counted.
		$long = array();
		for ( $i = 0; $i < 70; $i++ ) {
			$long[] = str_pad( sprintf( 'wp-content/uploads/%02d/', $i ), 4000, 'x' );
		}
		$this->scanned( array( 'unread' => $long ) );
		$unread = ManifestStep::entry_lists( $this->work )['unread'];
		$this->assertCount( intdiv( Manifest::MAX_UNREAD_BYTES, 4000 ), $unread['paths'] );
		$this->assertSame( 70, $unread['count'] );
		$this->assertSame( 70 - count( $unread['paths'] ), $unread['more'] );
		$this->assertLessThanOrEqual( Manifest::MAX_UNREAD_BYTES, strlen( implode( '', $unread['paths'] ) ) );

		// Every result is what the manifest reads.
		$base           = json_decode( (string) file_get_contents( __DIR__ . '/../../Fixtures/Manifest/valid/base.json' ), true );
		$base['files'] += ManifestStep::entry_lists( $this->work );
		$read           = Manifest::from_json( (string) json_encode( $base ) );
		$this->assertSame( $unread, $read->unread() );
		$this->assertSame( 0, $read->left_out()['count'] );

		// What JSON makes of a path is what counts: quotes and line separators take more than themselves (a review
		// finding), so fewer of them are listed, and what is listed stays within its bytes in the manifest.
		$quoted = array();
		for ( $i = 0; $i < 70; $i++ ) {
			$quoted[] = sprintf( 'wp-content/uploads/%02d/', $i ) . str_repeat( '"', 1000 ) . str_repeat( "\u{2028}", 1000 );
		}
		$this->scanned( array( 'unread' => $quoted ) );
		$listed  = ManifestStep::entry_lists( $this->work )['unread'];
		$encoded = 0;
		foreach ( $listed['paths'] as $p ) {
			$encoded += strlen( (string) json_encode( $p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) - 2;
		}
		$this->assertLessThanOrEqual( Manifest::MAX_UNREAD_BYTES, $encoded );
		$this->assertGreaterThan( 0, count( $listed['paths'] ) );
		$this->assertLessThan( intdiv( Manifest::MAX_UNREAD_BYTES, strlen( $quoted[0] ) ), count( $listed['paths'] ), 'the control: counted by their own bytes, more would have been listed' );
		$this->assertSame( 70, $listed['count'] );
	}

	public function test_each_list_has_its_own_caps_and_the_pack_steps_come_after_the_scans(): void {
		$links = array();
		for ( $i = 0; $i < Manifest::MAX_UNREAD_PATHS + 5; $i++ ) {
			$links[] = sprintf( 'wp-content/plugins/link-%05d', $i );
		}
		$this->scanned(
			array(
				'unread'   => array( 'wp-content/uploads/locked' ),
				'left_out' => array( 'wp-content/uploads/bad-name' ),
				'not_held' => $links,
			)
		);
		$this->packed(
			array(
				'unread'   => array( 'wp-content/uploads/locked-since.jpg' ),
				'left_out' => array( 'wp-content/uploads/outside' ),
			)
		);
		$lists = ManifestStep::entry_lists( $this->work );
		$this->assertSame( array( 'wp-content/uploads/locked', 'wp-content/uploads/locked-since.jpg' ), $lists['unread']['paths'], 'many entries of another list crowd none of these out' );
		$this->assertSame( 2, $lists['unread']['count'] );
		$this->assertSame( array( 'wp-content/uploads/bad-name', 'wp-content/uploads/outside' ), $lists['left_out']['paths'] );
		$this->assertCount( Manifest::MAX_UNREAD_PATHS, $lists['not_held']['paths'] );
		$this->assertSame( 5, $lists['not_held']['more'] );

		// The pack step's lists start where the scan's leave off: a full list takes none of them.
		$full = array();
		for ( $i = 0; $i < Manifest::MAX_UNREAD_PATHS; $i++ ) {
			$full[] = sprintf( 'wp-content/uploads/%05d', $i );
		}
		$this->scanned( array( 'unread' => $full ) );
		$lists = ManifestStep::entry_lists( $this->work );
		$this->assertSame( $full, $lists['unread']['paths'] );
		$this->assertSame( Manifest::MAX_UNREAD_PATHS + 1, $lists['unread']['count'], 'and counts them all the same' );
	}

	public function test_none_unread_is_a_complete_backup_and_a_step_that_did_not_keep_the_lists_says_nothing(): void {
		$none = array( 'count' => 0, 'paths' => array(), 'more' => 0 );
		$this->scanned( array( 'unread' => array(), 'left_out' => array(), 'not_held' => array() ) );
		$this->packed( array( 'unread' => array(), 'left_out' => array() ) );
		$this->assertSame( array( 'unread' => $none, 'left_out' => $none, 'not_held' => $none ), ManifestStep::entry_lists( $this->work ) );
		Sandbox::remove( $this->work . '/' . FileScanStep::UNREAD );
		$this->assertSame( $none, ManifestStep::entry_lists( $this->work )['unread'], 'none to read: no list needed' );

		// A pack step of a version before the lists were kept: what it left out is in none of them, so none is said.
		$this->packed( null );
		$this->assertSame( array(), ManifestStep::entry_lists( $this->work ) );

		// A scan of a version before the lists were kept: whether the backup is complete is not known.
		Sandbox::remove( $this->work . '/' . PackStep::SUMMARY );
		ExportPlan::write( $this->work, FileScanStep::SUMMARY, array( 'counts' => array( 'unreadable' => 3 ) ) );
		$this->assertSame( array(), ManifestStep::entry_lists( $this->work ) );
		$this->assertSame( array(), ManifestStep::entry_lists( $this->work . '/no-such-work' ), 'and none without a scan (a backup of the database)' );
	}

	public function test_a_list_shorter_than_the_scan_recorded_is_a_changed_work_directory_and_a_line_not_a_path_fails(): void {
		$length = $this->scanned( array( 'unread' => array( 'wp-content/a', 'wp-content/b' ) ) );
		$this->scanned( array( 'unread' => array( 'wp-content/a', 'wp-content/b' ) ), array( 'unread' => array( 2, $length + 1 ) ) );
		try {
			ManifestStep::entry_lists( $this->work );
			$this->fail( 'a short list was taken' );
		} catch ( WorkLost $e ) {
			$this->assertStringContainsString( 'shorter than its step recorded', $e->getMessage() );
		}

		Sandbox::remove( $this->work . '/' . FileScanStep::UNREAD );
		try {
			ManifestStep::entry_lists( $this->work );
			$this->fail( 'a missing list was taken' );
		} catch ( WorkLost $e ) {
			$this->assertStringContainsString( 'missing', $e->getMessage() );
		}

		// The pack step's lists alike.
		$this->scanned( array( 'unread' => array() ) );
		$this->packed( array( 'left_out' => array( 'wp-content/x' ) ) );
		ExportPlan::write(
			$this->work,
			PackStep::SUMMARY,
			array(
				'unread'   => array( 'count' => 0, 'bytes' => 0 ),
				'left_out' => array( 'count' => 1, 'bytes' => 100 ),
			)
		);
		try {
			ManifestStep::entry_lists( $this->work );
			$this->fail( 'a short list of the pack step was taken' );
		} catch ( WorkLost $e ) {
			$this->assertStringContainsString( 'shorter than its step recorded', $e->getMessage() );
		}
		Sandbox::remove( $this->work . '/' . PackStep::SUMMARY );

		$bad = "\"wp-content/a\"\n{\"not\":\"a path\"}\n";
		file_put_contents( $this->work . '/' . FileScanStep::UNREAD, $bad );
		ExportPlan::write( $this->work, FileScanStep::SUMMARY, array( 'unread' => array( 'count' => 2, 'bytes' => strlen( $bad ) ) ) );
		try {
			ManifestStep::entry_lists( $this->work );
			$this->fail( 'a line that is not a path was taken' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'A line of a list of entries not in the backup is not a path.', $e->getMessage() );
		}

		// Bytes past the length the scan recorded (a unit that ran after its last checkpoint) are not read.
		$length = $this->scanned( array( 'unread' => array( 'wp-content/a' ) ) );
		file_put_contents( $this->work . '/' . FileScanStep::UNREAD, "\"wp-content/after\"\n", FILE_APPEND );
		$this->assertSame( array( 'wp-content/a' ), ManifestStep::entry_lists( $this->work )['unread']['paths'] );
		$this->assertSame( 1, ManifestStep::entry_lists( $this->work )['unread']['count'] );
		$this->assertSame( strlen( "\"wp-content/a\"\n" ), $length, 'the control: what the scan recorded' );
	}

	/**
	 * Lines that are not listed (a path longer than any the manifest takes) count toward the caps: the reading stops
	 * there, it does not go on through the list for a path it can take.
	 */
	public function test_no_more_lines_are_read_than_paths_could_be_listed(): void {
		$paths   = array_fill( 0, Manifest::MAX_UNREAD_PATHS, 'wp-content/' . str_repeat( 'x', Manifest::MAX_STRING ) );
		$paths[] = 'wp-content/after.txt';
		$this->scanned( array( 'unread' => $paths ) );
		$unread = ManifestStep::entry_lists( $this->work )['unread'];
		$this->assertSame( array(), $unread['paths'] );
		$this->assertSame( Manifest::MAX_UNREAD_PATHS + 1, $unread['more'] );
	}

	/**
	 * However long the lists, taking the manifest's part of them holds a bounded part of them in memory: the caps, not
	 * the lists (three lists of 400,000 paths, about 16 MB each, read within 4 MB).
	 */
	public function test_the_lists_are_read_within_a_bound_whatever_their_length(): void {
		$line    = json_encode( str_pad( 'wp-content/uploads/', 40, 'x' ) ) . "\n";
		$summary = array();
		foreach ( FileScanStep::LISTS as $list => $name ) {
			$handle = fopen( $this->work . '/' . $name, 'wb' );
			for ( $i = 0; $i < 400000; $i++ ) {
				fwrite( $handle, $line );
			}
			fclose( $handle );
			$summary[ $list ] = array(
				'count' => 400000,
				'bytes' => 400000 * strlen( $line ),
			);
			$this->assertGreaterThan( 16000000, filesize( $this->work . '/' . $name ), 'the control: the list is far over the bound' );
		}
		ExportPlan::write( $this->work, FileScanStep::SUMMARY, $summary );
		$lists = MemoryBudget::within(
			4 * 1048576,
			function (): array {
				return ManifestStep::entry_lists( $this->work );
			}
		);
		foreach ( Manifest::ENTRY_LISTS as $list ) {
			$this->assertCount( Manifest::MAX_UNREAD_PATHS, $lists[ $list ]['paths'], $list );
			$this->assertSame( 400000 - Manifest::MAX_UNREAD_PATHS, $lists[ $list ]['more'], $list );
		}
	}
}
