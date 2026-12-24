<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Archive\ChunkHasher;
use WPCheckpoint\Archive\IndexLine;
use WPCheckpoint\Archive\Limits;
use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Archive\Packer;
use WPCheckpoint\Archive\ZipReader;
use WPCheckpoint\Files\Links;
use WPCheckpoint\Jobs\ExportPlan;
use WPCheckpoint\Jobs\DatabaseExportStep;
use WPCheckpoint\Jobs\FileScanStep;
use WPCheckpoint\Jobs\PackStep;
use WPCheckpoint\Jobs\StepResult;
use WPCheckpoint\Tests\Fixtures\Jobs\WorkContext;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The pack step over real files: the plan becomes fact in the packed
 * index, chunks are units with their own hash contexts, the three
 * committed lengths move together and are cut back together, and a file
 * that changes under the step is started over or given up.
 */
final class PackStepTest extends TestCase {

	const CHUNK = 65536;
	const BASE  = 'site-20260922-100000-ab12';

	/** @var WorkContext */
	private $ctx;

	/** @var string */
	private $site;

	protected function set_up(): void {
		parent::set_up();
		$this->ctx  = new WorkContext( 'wpcheckpoint-pack-' );
		$this->site = $this->ctx->root . '/site/wp-content/uploads';
		mkdir( $this->site, 0700, true );
		ExportPlan::write(
			$this->ctx->work(),
			ExportPlan::PLAN,
			array(
				'base'       => self::BASE,
				'tables'     => array(),
				'groups'     => array( 'uploads' ),
				'exclusions' => array( 'wp-content/uploads/cache' ),
			)
		);
		ExportPlan::write(
			$this->ctx->work(),
			ExportPlan::REVIEW,
			array(
				'findings'  => array(),
				'decisions' => array(
					'exclude_tables'   => array(),
					'exclude_oversize' => array(),
					'exclude_paths'    => array( 'wp-content/uploads/[2024]/node_modules' ),
					'notes'            => array(),
				),
			)
		);
		file_put_contents( $this->ctx->work() . '/database.index.jsonl', '' );
	}

	protected function tear_down(): void {
		$this->ctx->remove();
	}

	/**
	 * A file under uploads with deterministic content; returns its archive path.
	 */
	private function file( string $rel, int $bytes, int $seed = 1 ): string {
		$path = $this->site . '/' . $rel;
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0700, true );
		}
		$handle = fopen( $path, 'wb' );
		mt_srand( $seed );
		$left = $bytes;
		while ( $left > 0 ) {
			$piece = '';
			for ( $i = 0; $i < min( $left, 4096 ); $i++ ) {
				$piece .= chr( mt_rand( 32, 126 ) );
			}
			fwrite( $handle, $piece );
			$left -= strlen( $piece );
		}
		fclose( $handle );
		return 'wp-content/uploads/' . $rel;
	}

	/**
	 * Write the scan index for the given archive paths (stat as they are now).
	 *
	 * @param string[] $paths Archive paths.
	 */
	private function index( array $paths ): void {
		$lines = array();
		foreach ( $paths as $p ) {
			$abs     = $this->site . substr( $p, strlen( 'wp-content/uploads' ) );
			$lines[] = json_encode(
				array(
					'p' => $p,
					'b' => filesize( $abs ),
					'm' => filemtime( $abs ),
				),
				JSON_UNESCAPED_SLASHES
			);
		}
		file_put_contents( $this->ctx->work() . '/files.index.jsonl', implode( "\n", $lines ) . "\n" );
	}

	private function roots(): array {
		return array(
			array(
				'group'  => 'uploads',
				'path'   => $this->site,
				'prefix' => 'wp-content/uploads',
				'skip'   => array(),
			),
		);
	}

	private function options( array $extra = array() ): array {
		return array_merge(
			array(
				'volume_bytes'       => 300000,
				'volume_chunk_bytes' => self::CHUNK,
				'deflate_max_bytes'  => 4096,
				'disk_free'          => static function (): int {
					return PHP_INT_MAX;
				},
			),
			$extra
		);
	}

	private function step( $after_chunk = null, array $extra = array() ): PackStep {
		return new PackStep( $this->roots(), $this->options( $extra ), self::CHUNK, $after_chunk );
	}

	/**
	 * Run the step tick by tick from a cursor until done; returns the results.
	 *
	 * @return array{0: StepResult, 1: int, 2: array<string, mixed>}
	 */
	private function drive( PackStep $step, array $cursor = array(), int $seconds = 20, int $max = 200 ): array {
		$ticks = 0;
		do {
			$result = $step->run( $this->ctx->context( $cursor, $seconds ) );
			++$ticks;
			if ( StepResult::PROGRESS === $result->kind ) {
				$cursor = $result->cursor;
			}
			$this->assertLessThan( $max, $ticks, 'the step must finish' );
		} while ( StepResult::DONE !== $result->kind );
		return array( $result, $ticks, $cursor );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function packed(): array {
		$lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $this->ctx->work() . '/' . PackStep::PACKED_INDEX ) ) ) );
		return array_map(
			function ( string $line ): array {
				return IndexLine::files( $line, self::CHUNK );
			},
			$lines
		);
	}

	private function summary(): array {
		return ExportPlan::read( $this->ctx->work(), PackStep::SUMMARY );
	}

	/**
	 * Entry names in archive order: the sealed volumes' central directories, then the open volume's records.
	 *
	 * @return string[]
	 */
	private function entry_names(): array {
		$names = array();
		$dir   = $this->ctx->work() . '/' . PackStep::VOLUMES;
		$zips  = glob( $dir . '/*.wpcheckpoint.zip' ) ?: array();
		sort( $zips );
		foreach ( $zips as $volume ) {
			foreach ( ZipReader::open( $volume )->entries() as $entry ) {
				$names[] = $entry['name'];
			}
		}
		foreach ( glob( $dir . '/*.cdr' ) ?: array() as $records ) {
			foreach ( array_filter( explode( "\n", (string) file_get_contents( $records ) ) ) as $line ) {
				$names[] = json_decode( $line, true )['name'];
			}
		}
		return $names;
	}

	public function test_the_plan_becomes_fact_across_ticks_with_hashes_matching_the_files(): void {
		$paths = array( $this->file( 'a.txt', 100 ), $this->file( 'big.bin', 3 * self::CHUNK + 500, 2 ), $this->file( 'cache/x.tmp', 50 ), $this->file( '[2024]/node_modules/m.js', 60 ), $this->file( '2/node_modules/keep.js', 70 ), $this->file( 'gone.txt', 80 ), $this->file( 'grew.txt', 90 ) );
		$this->index( $paths );
		unlink( $this->site . '/gone.txt' );
		file_put_contents( $this->site . '/grew.txt', str_repeat( 'g', 900 ) );
		// A 20-second budget on a clock that moves 3 seconds per reading: a chunk "takes" 6 seconds, so after
		// two chunks the remaining 8 seconds are less than 1.5 times the last chunk and the tick ends.
		$this->ctx->tick        = 3.0;
		list( $result, $ticks ) = $this->drive( $this->step( null, array( 'volume_bytes' => 100000 ) ) );
		$this->assertGreaterThan( 2, $ticks, 'the measured chunk cost ended ticks early' );
		$packed = $this->packed();
		$this->assertSame( array( 'wp-content/uploads/a.txt', 'wp-content/uploads/big.bin', 'wp-content/uploads/2/node_modules/keep.js', 'wp-content/uploads/grew.txt' ), array_column( $packed, 'p' ), 'plan order; cache excluded by pattern, [2024]/node_modules by literal path, gone.txt missing' );
		$this->assertSame( 900, $packed[3]['b'], 'the size as packed, not as scanned' );
		$this->assertSame( hash( 'sha256', str_repeat( 'g', 900 ) ), $packed[3]['h'] );
		$big = $packed[1];
		$this->assertCount( 4, $big['hc'] );
		$this->assertSame( ChunkHasher::list_hash( $big['hc'] ), $big['h'] );
		$this->assertSame( ChunkHasher::hash_chunks( $this->site . '/big.bin', self::CHUNK ), $big['hc'], 'chunk hashes from the same read as the pack equal ChunkHasher on the file' );
		$summary = $this->summary();
		$this->assertSame( 4, $summary['files'] );
		$this->assertSame( 2, $summary['excluded'] );
		$this->assertSame(
			array(
				'count'  => 1,
				'listed' => array( 'wp-content/uploads/gone.txt' ),
			),
			$summary['skipped']
		);
		$this->assertCount( 1, preg_grep( '/1 files listed by the scan were missing or unreadable/', $summary['warnings'] ) );
		$this->assertFileExists( $this->ctx->work() . '/' . PackStep::STATE );
		// The volumes hold exactly those entries, in order, and every sealed volume is hashed.
		$state = ExportPlan::read( $this->ctx->work(), PackStep::STATE );
		$this->assertGreaterThanOrEqual( 1, count( $state['sealed'] ), 'small volumes: at least one sealed' );
		foreach ( $state['sealed'] as $sealed ) {
			$this->assertGreaterThan( 0, $sealed['hashed'] );
		}
		$this->assertSame( array( 'files/wp-content/uploads/a.txt', 'files/wp-content/uploads/big.bin', 'files/wp-content/uploads/2/node_modules/keep.js', 'files/wp-content/uploads/grew.txt' ), $this->entry_names(), 'the volumes hold exactly the packed entries, in order; the last volume stays open for the manifest step' );
	}

	/**
	 * A file system may say a time before 1970, which an index line does not hold: the file is packed and its line
	 * says the nearest time the format holds (IndexLine::time()). The control: a file of an ordinary time keeps it.
	 */
	public function test_a_file_whose_time_is_before_1970_is_packed_with_the_nearest_time_the_index_holds(): void {
		$old   = $this->file( 'old.txt', 100 );
		$plain = $this->file( 'plain.txt', 100, 2 );
		touch( $this->site . '/old.txt', 0 );
		touch( $this->site . '/plain.txt', 1700000000 );
		$this->index( array( $old, $plain ) ); // As the scan lists them: its lines hold times the format takes.
		touch( $this->site . '/old.txt', -86400 );
		clearstatcache();
		if ( -86400 !== filemtime( $this->site . '/old.txt' ) ) {
			$this->markTestSkipped( 'this file system does not keep a time before 1970' );
		}

		list( $result ) = $this->drive( $this->step() );

		$this->assertSame( StepResult::DONE, $result->kind );
		$packed = $this->packed();
		$this->assertSame( array( $old, $plain ), array_column( $packed, 'p' ) );
		$this->assertSame( 0, $packed[0]['m'] );
		$this->assertSame( 1700000000, $packed[1]['m'] );
	}

	public function test_committed_lengths_are_cut_back_together_and_a_shorter_file_fails_closed(): void {
		$this->index( array( $this->file( 'one.bin', 2 * self::CHUNK + 10, 3 ), $this->file( 'two.bin', 100, 4 ) ) );
		// A reference run in a second work directory with the same files.
		$reference = new WorkContext( 'wpcheckpoint-pack-ref-' );
		foreach ( array( ExportPlan::PLAN, ExportPlan::REVIEW, 'database.index.jsonl', 'files.index.jsonl' ) as $name ) {
			copy( $this->ctx->work() . '/' . $name, $reference->work() . '/' . $name );
		}
		$ref_step = new PackStep( $this->roots(), $this->options(), self::CHUNK );
		do {
			$result = $ref_step->run( $reference->context( isset( $result ) ? $result->cursor : array() ) );
		} while ( StepResult::DONE !== $result->kind );
		$expected = array_column(
			array_map(
				function ( string $line ): array {
					return IndexLine::files( $line, self::CHUNK );
				},
				array_values( array_filter( explode( "\n", (string) file_get_contents( $reference->work() . '/' . PackStep::PACKED_INDEX ) ) ) )
			),
			'h'
		);
		$reference->remove();

		// One unit per tick (the clock makes every chunk cost 10 of the 20 seconds); stop after the first chunk of one.bin.
		$this->ctx->tick = 5.0;
		$cursor          = array();
		$mid             = null;
		for ( $i = 0; $i < 50 && null === $mid; $i++ ) {
			$result = $this->step()->run( $this->ctx->context( $cursor ) );
			$this->assertSame( StepResult::PROGRESS, $result->kind );
			$cursor = $result->cursor;
			if ( isset( $cursor['file']['p'] ) && 'wp-content/uploads/one.bin' === $cursor['file']['p'] && 1 === (int) $cursor['file']['chunk'] ) {
				$mid = $cursor;
			}
		}
		$this->assertNotNull( $mid, 'a cursor right after the first chunk of one.bin' );
		// The tick then died after more work: bytes beyond every committed length.
		file_put_contents( $this->ctx->work() . '/' . PackStep::PACKED_INDEX, "{\"p\":\"ghost\"}\n", FILE_APPEND );
		file_put_contents( $this->ctx->work() . '/' . PackStep::CHUNKS, "{\"i\":9,\"h\":\"x\"}\n", FILE_APPEND );
		$partial = glob( $this->ctx->work() . '/' . PackStep::VOLUMES . '/*.partial' )[0];
		file_put_contents( $partial, str_repeat( 'Z', 5000 ), FILE_APPEND );
		$this->ctx->tick = 0.0;
		list( $result )  = $this->drive( $this->step(), $mid );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( $expected, array_column( $this->packed(), 'h' ), 'the same hashes as an uninterrupted run: nothing duplicated, nothing lost' );
		$this->assertStringNotContainsString( 'ghost', (string) file_get_contents( $this->ctx->work() . '/' . PackStep::PACKED_INDEX ) );

		// A volume shorter than the committed length: refused, not padded.
		$this->ctx->remove();
		$this->set_up();
		$this->index( array( $this->file( 'one.bin', 2 * self::CHUNK + 10, 3 ), $this->file( 'two.bin', 100, 4 ) ) );
		$this->ctx->tick = 5.0;
		$cursor          = array();
		for ( $i = 0; $i < 10; $i++ ) { // One unit per tick: the phase switch, the volume, the file, then its first chunk.
			$result = $this->step()->run( $this->ctx->context( $cursor ) );
			$cursor = $result->cursor;
			if ( isset( $cursor['file']['chunk'] ) && $cursor['file']['chunk'] >= 1 ) {
				break;
			}
		}
		$this->assertGreaterThanOrEqual( 1, $cursor['file']['chunk'], 'a chunk is committed' );
		$partial = glob( $this->ctx->work() . '/' . PackStep::VOLUMES . '/*.partial' )[0];
		$h       = fopen( $partial, 'r+b' );
		ftruncate( $h, 10 );
		fclose( $h );
		try {
			$this->step()->run( $this->ctx->context( $cursor ) );
			$this->fail( 'must refuse' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'shorter than its recorded committed length', $e->getMessage() );
		}
		clearstatcache( true, $partial );
		$this->assertSame( 10, filesize( $partial ), 'not lengthened' );
		// The same for the packed index.
		$this->ctx->remove();
		$this->set_up();
		$this->index( array( $this->file( 'a.txt', 10 ), $this->file( 'b.txt', 10 ) ) );
		$this->ctx->tick = 5.0;
		$cursor          = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$result = $this->step()->run( $this->ctx->context( $cursor ) );
			$cursor = $result->cursor;
			if ( $cursor['packed_bytes'] > 0 ) {
				break;
			}
		}
		$this->assertGreaterThan( 0, $result->cursor['packed_bytes'] );
		file_put_contents( $this->ctx->work() . '/' . PackStep::PACKED_INDEX, '' );
		try {
			$this->step()->run( $this->ctx->context( $result->cursor ) );
			$this->fail( 'must refuse' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'shorter than its recorded committed length', $e->getMessage() );
		}
	}

	public function test_a_file_changed_between_two_chunks_of_one_tick_is_started_over_and_ends_up_consistent(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'A file open for reading cannot be renamed over on Windows (access denied), so the swap this test makes cannot happen there.' );
		}
		$p = $this->file( 'live.bin', 3 * self::CHUNK, 5 );
		$this->index( array( $p ) );
		$abs            = $this->site . '/live.bin';
		$changed        = false;
		$step           = $this->step(
			function ( string $path, int $chunk ) use ( $abs, &$changed ): void {
				if ( ! $changed && 1 === $chunk ) {
						// Same size, same second, new content: only the inode differs (write a copy and rename it over).
						$copy = $abs . '.new';
						file_put_contents( $copy, str_repeat( 'N', 3 * self::CHUNK ) );
						touch( $copy, filemtime( $abs ) );
						rename( $copy, $abs );
						$changed = true;
				}
			}
		);
		list( $result ) = $this->drive( $step );
		$this->assertSame( StepResult::DONE, $result->kind );
		$packed = $this->packed();
		$this->assertCount( 1, $packed );
		$this->assertSame( str_repeat( 'N', 3 * self::CHUNK ), (string) file_get_contents( $abs ) );
		$this->assertSame( ChunkHasher::hash_chunks( $abs, self::CHUNK ), $packed[0]['hc'], 'the packed content is the new file, whole' );
		$this->assertSame( ChunkHasher::list_hash( $packed[0]['hc'] ), $packed[0]['h'] );
		$this->assertStringContainsString( 'starting it over', $this->ctx->log() );
		$this->assertSame( 0, $this->summary()['changed']['count'], 'a restart that succeeded is not a warning' );
		$restarted = array_filter(
			$this->ctx->checkpoints,
			static function ( array $c ): bool {
				// Sent back to its index line with its count (begin_file() judges it again from there).
				return isset( $c['cursor']['pending']['restarts'] ) && $c['cursor']['pending']['restarts'] > 0;
			}
		);
		$this->assertNotEmpty( $restarted, 'the restart count is in the cursor: a restart is progress for the runner' );
	}

	public function test_a_file_that_shrinks_mid_chunk_is_started_over_from_the_packer_report(): void {
		$p = $this->file( 'shrink.bin', 3 * self::CHUNK, 6 );
		$this->index( array( $p ) );
		$abs = $this->site . '/shrink.bin';
		$cut = false;
		// The seam runs after a chunk; cutting the file here without touching mtime or size checks would be
		// caught by the stat before the next chunk, so cut it and keep mtime, size differs anyway: the stat
		// path. To reach the packer's own short read, cut it *and* restore the recorded size/mtime/ino... not
		// possible for size; so this test covers the stat path and the next one the packer path.
		$step           = $this->step(
			function ( string $path, int $chunk ) use ( $abs, &$cut ): void {
				if ( ! $cut && 1 === $chunk ) {
						$h = fopen( $abs, 'r+b' );
						ftruncate( $h, self::CHUNK + 5 );
						fclose( $h );
						$cut = true;
				}
			}
		);
		list( $result ) = $this->drive( $step );
		$this->assertSame( StepResult::DONE, $result->kind );
		$packed = $this->packed();
		$this->assertSame( self::CHUNK + 5, $packed[0]['b'] );
		$this->assertSame( ChunkHasher::hash_chunks( $abs, self::CHUNK ), $packed[0]['hc'] );
	}

	public function test_after_three_restarts_a_shrinking_file_is_left_out_and_a_changing_one_is_finished_with_a_warning(): void {
		$shrink = $this->file( 'shrink.bin', 2 * self::CHUNK, 7 );
		$grow   = $this->file( 'grow.bin', 2 * self::CHUNK, 8 );
		$this->index( array( $shrink, $grow ) );
		$sizes          = array(
			'shrink.bin' => 2 * self::CHUNK,
			'grow.bin'   => 2 * self::CHUNK,
		);
		$step           = $this->step(
			function ( string $path, int $chunk ) use ( &$sizes ): void {
				$name = basename( $path );
				if ( 0 !== $chunk ) {
						return;
				}
				$abs = $this->site . '/' . $name;
				if ( 'shrink.bin' === $name ) {
					$sizes[ $name ] -= 10;
				} else {
					$sizes[ $name ] += 10;
				}
				$h = fopen( $abs, 'r+b' );
				ftruncate( $h, $sizes[ $name ] );
				fclose( $h );
				touch( $abs, time() + 100 + $sizes[ $name ] );
			}
		);
		list( $result ) = $this->drive( $step );
		$this->assertSame( StepResult::DONE, $result->kind );
		$packed  = $this->packed();
		$summary = $this->summary();
		$this->assertSame( array( 'wp-content/uploads/grow.bin' ), array_column( $packed, 'p' ), 'the shrinking file is left out' );
		$this->assertSame(
			array(
				'count'  => 1,
				'listed' => array( 'wp-content/uploads/shrink.bin' ),
			),
			$summary['unstable']
		);
		$this->assertSame(
			array(
				'count'  => 0,
				'listed' => array(),
			),
			$summary['skipped'],
			'a file that kept changing is its own kind, not "missing"'
		);
		$this->assertSame(
			array(
				'count'  => 1,
				'listed' => array( 'wp-content/uploads/grow.bin' ),
			),
			$summary['changed']
		);
		$this->assertContains( '1 files changed repeatedly while they were being packed and are not in the backup: wp-content/uploads/shrink.bin', $summary['warnings'] );
		$this->assertContains( '1 files were modified while they were being packed; their content in the backup may be inconsistent: wp-content/uploads/grow.bin', $summary['warnings'] );
		$this->assertStringContainsString( 'shrank; left out', $this->ctx->log() );
		$this->assertSame( 2 * self::CHUNK + 40, $packed[0]['b'], 'finished as declared after the fourth stat' );
	}

	public function test_packing_does_not_start_when_the_archive_would_not_fit(): void {
		$this->index( array( $this->file( 'a.bin', 200000, 3 ) ) );
		ExportPlan::write(
			$this->ctx->work(),
			FileScanStep::SUMMARY,
			array(
				'counts' => array(
					'files' => 1,
					'bytes' => 200000,
				),
			)
		);
		ExportPlan::write(
			$this->ctx->work(),
			DatabaseExportStep::SUMMARY,
			array(
				'tables' => array(
					array(
						'name'  => 'wp_posts',
						'bytes' => 3 * 1048576,
					),
				),
			)
		);
		// The chunks are on disk already: only their copies in the volumes still need room.
		$needed = ExportPlan::required_bytes( 200000, 1, 3 * 1048576, true );
		$short  = static function () use ( $needed ): float {
			return $needed - 1;
		};
		try {
			$this->step( null, array( 'disk_free' => $short ) )->run( $this->ctx->context( array(), 20 ) );
			$this->fail( 'one byte short must stop before the first volume' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'Not enough free disk space to pack this backup: ', $e->getMessage() );
			$this->assertStringContainsString( '(0 MB of files, 3 MB of exported database)', $e->getMessage() );
			$this->assertStringContainsString( 'keep their work files for 7 days', $e->getMessage() );
		}
		$this->assertSame( array(), glob( $this->ctx->work() . '/' . PackStep::VOLUMES . '/*' ), 'no volume was started' );
		list( $result ) = $this->drive(
			$this->step(
				null,
				array(
					'disk_free' => static function () use ( $needed ): float {
						return $needed;
					},
				)
			)
		);
		$this->assertSame( StepResult::DONE, $result->kind );
	}

	public function test_a_chunk_slower_than_the_whole_budget_fails_with_the_reason(): void {
		$this->index( array( $this->file( 'slow.bin', 2 * self::CHUNK, 9 ) ) );
		$this->ctx->tick = 25.0; // A unit's two clock readings put its cost at 25 seconds, more than the 20-second budget.
		$cursor          = array();
		try {
			// The phase switch and the file's opening cost nothing and end their ticks on the budget; the first
			// chunk is the first unit that moves bytes, and it is measured.
			for ( $i = 0; $i < 5; $i++ ) {
				$result = $this->step()->run( $this->ctx->context( $cursor, 20 ) );
				$cursor = $result->cursor;
			}
			$this->fail( 'the slow chunk must fail the step' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'Disk throughput is too low', $e->getMessage() );
			$this->assertStringContainsString( 'more than the 20-second time budget', $e->getMessage() );
		}
	}

	public function test_database_chunks_are_verified_against_their_index_lines(): void {
		$chunk = $this->ctx->work() . '/database';
		mkdir( $chunk );
		file_put_contents( $chunk . '/wp_posts.0001.sql', "-- wpcheckpoint table=wp_posts chunk=1 pk_from=null\nINSERT ...;\n-- wpcheckpoint end table=wp_posts chunk=1 rows=1 pk_to=[\"1\"]\n" );
		$sql  = (string) file_get_contents( $chunk . '/wp_posts.0001.sql' );
		$line = array(
			't' => 'wp_posts',
			'c' => 1,
			'p' => 'database/wp_posts.0001.sql',
			'b' => strlen( $sql ),
			'h' => hash( 'sha256', $sql ),
		);
		file_put_contents( $this->ctx->work() . '/database.index.jsonl', json_encode( $line, JSON_UNESCAPED_SLASHES ) . "\n" );
		$this->index( array( $this->file( 'a.txt', 10 ) ) );
		list( $result ) = $this->drive( $this->step( null, array( 'volume_bytes' => 100 ) ) );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( 1, $this->summary()['entries'] );
		$this->assertSame( array( 'database/wp_posts.0001.sql', 'files/wp-content/uploads/a.txt' ), $this->entry_names(), 'database chunks first, in index order; the tiny volume sealed after the chunk' );
		$this->assertCount( 1, glob( $this->ctx->work() . '/' . PackStep::VOLUMES . '/*.wpcheckpoint.zip' ) ?: array() );

		// A chunk file that no longer hashes to its line fails the step.
		$this->ctx->remove();
		$this->set_up();
		$chunk = $this->ctx->work() . '/database';
		mkdir( $chunk );
		file_put_contents( $chunk . '/wp_posts.0001.sql', str_pad( 'changed', strlen( $sql ), '.' ) );
		file_put_contents( $this->ctx->work() . '/database.index.jsonl', json_encode( $line, JSON_UNESCAPED_SLASHES ) . "\n" );
		$this->index( array() );
		try {
			$this->step()->run( $this->ctx->context() );
			$this->fail();
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'does not hash to what its index line records', $e->getMessage() );
		}
	}

	public function test_a_deflate_cap_above_the_chunk_size_is_held_to_it_so_every_entry_has_one_hash_per_chunk(): void {
		// Compressible content two and a half chunks long, with a deflate cap of four chunks: without the
		// clamp the packer would deflate it in one piece and the index line would carry one hash for three chunks.
		if ( ! is_dir( $this->site . '/2024' ) ) {
			mkdir( $this->site . '/2024', 0700, true );
		}
		file_put_contents( $this->site . '/2024/text.log', str_repeat( "line of text\n", (int) ( 2.5 * self::CHUNK / 13 ) ) );
		$this->index( array( 'wp-content/uploads/2024/text.log' ) );
		list( $result ) = $this->drive( $this->step( null, array( 'deflate_max_bytes' => 4 * self::CHUNK ) ) );
		$this->assertSame( StepResult::DONE, $result->kind );
		$line = json_decode( trim( (string) file_get_contents( $this->ctx->work() . '/' . PackStep::PACKED_INDEX ) ), true );
		$this->assertCount( 3, $line['hc'] );
		$this->assertSame( ChunkHasher::list_hash( $line['hc'] ), $line['h'] );
		$this->assertSame( self::CHUNK, PackStep::packer_options_for( array( 'deflate_max_bytes' => 4 * self::CHUNK ), self::CHUNK )['deflate_max_bytes'] );
		$this->assertSame( 4096, PackStep::packer_options_for( array( 'deflate_max_bytes' => 4096 ), self::CHUNK )['deflate_max_bytes'], 'a lower cap stays' );
		$this->assertSame( Packer::DEFLATE_MAX_BYTES, PackStep::packer_options_for( array(), Manifest::DEFAULT_CHUNK )['deflate_max_bytes'], 'the default cap is below the default chunk and stays' );
		$this->assertSame( Limits::INFLATE_BYTES, PackStep::packer_options_for( array( 'deflate_max_bytes' => 4 * Limits::INFLATE_BYTES ), 4 * Limits::INFLATE_BYTES )['deflate_max_bytes'], 'never more than a reader inflates, whatever the chunk' );
	}

	public function test_the_chunk_size_must_be_whole_pieces_or_smaller_than_one(): void {
		$this->assertInstanceOf( PackStep::class, new PackStep( $this->roots(), $this->options(), 65536 ), 'smaller than a piece: read as one piece' );
		$this->assertInstanceOf( PackStep::class, new PackStep( $this->roots(), $this->options(), 2 * Packer::PIECE_BYTES ) );
		$this->expectException( \InvalidArgumentException::class );
		new PackStep( $this->roots(), $this->options(), Packer::PIECE_BYTES + 1048576 );
	}

	public function test_a_file_deleted_between_two_ticks_while_its_entry_is_open_is_skipped_and_the_job_goes_on(): void {
		$gone = $this->file( 'gone.bin', 3 * self::CHUNK, 11 );
		$keep = $this->file( 'keep.bin', 1000, 12 );
		$this->index( array( $gone, $keep ) );
		$this->ctx->tick = 5.0; // One unit per tick: the entry stays open across ticks.
		$cursor          = array();
		$deleted         = false;
		for ( $i = 0; $i < 60; $i++ ) {
			$result = $this->step()->run( $this->ctx->context( $cursor ) );
			if ( StepResult::DONE === $result->kind ) {
				break;
			}
			$cursor = $result->cursor;
			if ( ! $deleted && isset( $cursor['file']['p'] ) && 'wp-content/uploads/gone.bin' === $cursor['file']['p'] && $cursor['file']['chunk'] >= 1 ) {
				unlink( $this->site . '/gone.bin' ); // Between the ticks: the next chunk finds it gone.
				$deleted = true;
			}
		}
		$this->assertTrue( $deleted );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( array( 'wp-content/uploads/keep.bin' ), array_column( $this->packed(), 'p' ) );
		$this->assertSame(
			array(
				'count'  => 1,
				'listed' => array( 'wp-content/uploads/gone.bin' ),
			),
			$this->summary()['skipped']
		);
		$this->assertStringContainsString( 'vanished', $this->ctx->log() );
	}

	public function test_a_directory_replaced_by_a_link_to_outside_the_root_after_the_scan_is_left_out(): void {
		$inside  = $this->file( '2024/in.txt', 500, 13 );
		$linked  = $this->file( 'media/a.txt', 500, 14 );
		$linked2 = $this->file( 'media/b.txt', 500, 15 );
		$this->index( array( $inside, $linked, $linked2 ) );
		// After the scan, "media" becomes a link to a directory outside the uploads root holding files of the same names.
		$outside = $this->ctx->root . '/elsewhere';
		mkdir( $outside, 0700 );
		file_put_contents( $outside . '/a.txt', 'secret a' );
		file_put_contents( $outside . '/b.txt', 'secret b' );
		unlink( $this->site . '/media/a.txt' );
		unlink( $this->site . '/media/b.txt' );
		rmdir( $this->site . '/media' );
		if ( ! @symlink( $outside, $this->site . '/media' ) ) {
			$this->markTestSkipped( 'Symbolic links cannot be created in this environment.' );
		}
		list( $result ) = $this->drive( $this->step() );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( array( 'wp-content/uploads/2024/in.txt' ), array_column( $this->packed(), 'p' ) );
		$summary = $this->summary();
		$this->assertSame(
			array(
				'count'  => 2,
				'listed' => array( 'wp-content/uploads/media/a.txt', 'wp-content/uploads/media/b.txt' ),
			),
			$summary['outside']
		);
		$this->assertContains( '2 files resolve outside their content directory (through a link) and are not in the backup: wp-content/uploads/media/a.txt, wp-content/uploads/media/b.txt', $summary['warnings'] );
		$this->assertStringContainsString( 'resolves outside its content directory', $this->ctx->log() );
		$this->assertStringNotContainsString( 'secret', implode( '', array_map( 'file_get_contents', glob( $this->ctx->work() . '/volumes/*' ) ?: array() ) ) );
	}

	public function test_a_content_root_that_is_a_link_is_packed_through_it_until_it_leads_somewhere_the_scan_refuses(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'symlinks need privileges on Windows' );
		}
		// The uploads root is a link to a shared directory (a deployment tool's layout): packed through it.
		$shared = $this->ctx->root . '/shared/uploads';
		mkdir( dirname( $shared ), 0700 );
		rename( $this->site, $shared );
		symlink( $shared, $this->site );
		$photo = $this->file( '2026/photo.txt', 500, 21 );
		$this->index( array( $photo ) );
		$this->scanned_at( $this->site );
		list( $result ) = $this->drive( $this->step() );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( array( $photo ), array_column( $this->packed(), 'p' ), 'the control: a root that is a link, still leading where the scan saw it, is packed' );
		$this->assertSame( 0, $this->summary()['outside']['count'] );
	}

	/**
	 * The scan summary's record of where the uploads root led.
	 */
	private function scanned_at( string $root ): void {
		ExportPlan::write( $this->ctx->work(), FileScanStep::SUMMARY, array( 'root_ids' => array( 'wp-content/uploads' => Links::fingerprint( $root ) ) ) );
	}

	public function test_a_content_root_link_pointed_elsewhere_after_the_scan_is_left_out_even_where_the_rule_allows_it(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'symlinks need privileges on Windows' );
		}
		// At the scan, uploads led to one shared directory; before packing it leads to another one that the rule for
		// links allows as well (another account's uploads), holding a file of the same name.
		$shared = $this->ctx->root . '/shared/uploads';
		mkdir( dirname( $shared ), 0700 );
		rename( $this->site, $shared );
		symlink( $shared, $this->site );
		$photo = $this->file( '2026/photo.txt', 500, 22 );
		$this->index( array( $photo ) );
		$this->scanned_at( $this->site );
		$other = $this->ctx->root . '/other/uploads/2026';
		mkdir( $other, 0700, true );
		copy( $shared . '/2026/photo.txt', $other . '/photo.txt' );
		unlink( $this->site );
		symlink( dirname( $other ), $this->site );
		$this->assertFileExists( $this->site . '/2026/photo.txt', 'the control: the listed path exists behind the new target' );
		list( $result ) = $this->drive( $this->step() );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( array(), $this->packed() );
		$this->assertSame( array( 'count' => 1, 'listed' => array( $photo ) ), $this->summary()['moved'] );
	}

	/**
	 * A root pointed after the scan at another directory that does not hold the file (a redeploy that made a new, empty
	 * shared directory): the file is not "gone" from the site because it is not where the root leads now; the root
	 * changed, and it is left out (files.left_out), before anything is looked up through the new target. A review
	 * finding: the look through the new target came first, the parent listed without the file, and the file was
	 * taken as gone and put in no list.
	 */
	public function test_a_content_root_link_pointed_at_a_directory_without_the_file_leaves_it_out_and_does_not_call_it_gone(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'symlinks need privileges on Windows' );
		}
		$shared = $this->ctx->root . '/shared/uploads';
		mkdir( dirname( $shared ), 0700 );
		rename( $this->site, $shared );
		symlink( $shared, $this->site );
		$photo = $this->file( '2026/photo.txt', 500, 23 );
		$this->index( array( $photo ) );
		$this->scanned_at( $this->site );
		$other = $this->ctx->root . '/redeployed/uploads';
		mkdir( $other, 0700, true );
		rename( $this->site, $this->ctx->root . '/the-link-as-it-was' );
		symlink( $other, $this->site );
		$this->assertFileDoesNotExist( $this->site . '/2026/photo.txt', 'the control: the new target does not hold it' );
		list( $result ) = $this->drive( $this->step() );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( array(), $this->packed() );
		$this->assertSame( 1, $this->summary()['moved']['count'], 'left out because its root changed' );
		$this->assertSame( 0, $this->summary()['skipped']['count'], 'not "missing or unreadable"' );
		$this->assertSame( array( 'count' => 1, 'bytes' => strlen( json_encode( $photo, JSON_UNESCAPED_SLASHES ) ) + 1 ), $this->summary()['left_out'] );
		$this->assertSame( '"' . $photo . "\"\n", (string) file_get_contents( $this->ctx->work() . '/' . PackStep::LISTS['left_out'] ) );
	}

	public function test_a_content_root_link_pointed_at_the_root_of_the_file_system_after_the_scan_is_left_out(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'symlinks need privileges on Windows' );
		}
		// The scan listed a path; before packing, the uploads root became a link to "/", where a file of that path
		// exists (this test file): everything under "/" is inside the root's real path, so only the scan's rule for
		// a root that is a link, applied again, keeps it out.
		$here = (string) realpath( __FILE__ );
		$p    = 'wp-content/uploads' . $here;
		rmdir( $this->site );
		symlink( '/', $this->site );
		try {
			$this->assertFileExists( $this->site . $here, 'the control: the listed path exists through the link' );
			file_put_contents( $this->ctx->work() . '/files.index.jsonl', json_encode( array( 'p' => $p, 'b' => filesize( $here ), 'm' => filemtime( $here ) ), JSON_UNESCAPED_SLASHES ) . "\n" );
			list( $result ) = $this->drive( $this->step() );
			$this->assertSame( StepResult::DONE, $result->kind );
			$this->assertSame( array(), $this->packed() );
			$this->assertSame(
				array(
					'count'  => 1,
					'listed' => array( $p ),
				),
				$this->summary()['moved']
			);
		} finally {
			unlink( $this->site ); // The link only, before anything removes the sandbox.
		}
	}

	/**
	 * The root is judged for every file, not once a tick: pointed elsewhere after one file of a tick was packed, the
	 * next file of the same tick is left out ('moved'), not read through the new target. (Found by ExportShiftsTest,
	 * seed 1: the judgement was once a tick.)
	 */
	public function test_a_root_pointed_elsewhere_between_two_files_of_one_tick_leaves_the_rest_out(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'symlinks need privileges on Windows' );
		}
		$shared = $this->ctx->root . '/shared/uploads';
		mkdir( dirname( $shared ), 0700 );
		rename( $this->site, $shared );
		symlink( $shared, $this->site );
		$a = $this->file( 'a.txt', 500, 31 );
		$b = $this->file( 'b.txt', 500, 32 );
		$this->index( array( $a, $b ) );
		$this->scanned_at( $this->site );
		$other = $this->ctx->root . '/other/uploads';
		mkdir( $other, 0700, true );
		file_put_contents( $other . '/b.txt', 'secret b' );
		$turned = false;
		$step   = $this->step(
			function ( string $p ) use ( $a, $other, &$turned ): void {
				if ( $a === $p && ! $turned ) {
					rename( $this->site, $this->ctx->root . '/the-link-as-it-was' );
					symlink( $other, $this->site );
					$turned = true;
				}
			}
		);
		list( $result, $ticks ) = $this->drive( $step );
		$this->assertTrue( $turned );
		$this->assertSame( 1, $ticks, 'the control: both files in one tick' );
		$this->assertSame( array( $a ), array_column( $this->packed(), 'p' ) );
		$this->assertSame(
			array(
				'count'  => 1,
				'listed' => array( $b ),
			),
			$this->summary()['moved']
		);
		$this->assertStringNotContainsString( 'secret', implode( '', array_map( 'file_get_contents', glob( $this->ctx->work() . '/volumes/*' ) ?: array() ) ) );
	}

	/**
	 * A root directory moved aside and another made at the same path (the same real path, the same fingerprint): told
	 * apart by its identity (device and inode, the scan's root_nodes), before the pack and between two files of a tick.
	 * (Found by ExportShiftsTest, seed 277.)
	 */
	public function test_a_root_directory_replaced_by_another_at_the_same_path_leaves_its_files_out(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'No inode on Windows: a directory replaced at the same path cannot be told apart there (a known limit).' );
		}
		foreach ( array( 'before the pack', 'between two files of a tick' ) as $when ) {
			if ( 'between two files of a tick' === $when ) {
				$this->ctx->remove();
				$this->set_up();
			}
			$a = $this->file( 'a.txt', 500, 33 );
			$b = $this->file( 'b.txt', 500, 34 );
			$this->index( array( $a, $b ) );
			ExportPlan::write(
				$this->ctx->work(),
				FileScanStep::SUMMARY,
				array(
					'root_ids'   => array( 'wp-content/uploads' => Links::fingerprint( $this->site ) ),
					'root_nodes' => array( 'wp-content/uploads' => \WPCheckpoint\Files\ScanRoots::node( $this->site ) ),
				)
			);
			$replace = function (): void {
				rename( $this->site, $this->site . '.aside' );
				mkdir( $this->site, 0700 );
				file_put_contents( $this->site . '/a.txt', 'secret a' );
				file_put_contents( $this->site . '/b.txt', 'secret b' );
				clearstatcache( true );
			};
			$done = false;
			if ( 'before the pack' === $when ) {
				$replace();
				$step = $this->step();
			} else {
				$step = $this->step(
					function ( string $p ) use ( $a, $replace, &$done ): void {
						if ( $a === $p && ! $done ) {
							$replace();
							$done = true;
						}
					}
				);
			}
			list( $result, $ticks ) = $this->drive( $step );
			// The control: the replaced directory has the fingerprint the scan recorded; only its identity tells.
			$this->assertSame( Links::fingerprint( $this->site ), ExportPlan::read( $this->ctx->work(), FileScanStep::SUMMARY )['root_ids']['wp-content/uploads'], $when );
			$this->assertNotSame( \WPCheckpoint\Files\ScanRoots::node( $this->site ), ExportPlan::read( $this->ctx->work(), FileScanStep::SUMMARY )['root_nodes']['wp-content/uploads'], $when );
			$this->assertSame( StepResult::DONE, $result->kind );
			$want = 'before the pack' === $when ? array( $a, $b ) : array( $b );
			$this->assertSame( 'before the pack' === $when ? array() : array( $a ), array_column( $this->packed(), 'p' ), $when );
			$this->assertSame(
				array(
					'count'  => count( $want ),
					'listed' => $want,
				),
				$this->summary()['moved'],
				$when
			);
			if ( 'between two files of a tick' === $when ) {
				$this->assertSame( 1, $ticks, 'the control: both files in one tick' );
			}
			$this->assertStringNotContainsString( 'secret', implode( '', array_map( 'file_get_contents', glob( $this->ctx->work() . '/volumes/*' ) ?: array() ) ), $when );
		}
	}

	/**
	 * A root replaced by an empty directory at the same path between two files of a tick: the next file is not found
	 * where the root leads now, and it is left out because its root changed ('moved'), not taken for gone from the site.
	 * The root is judged before the missing file is: the stat is taken first, its result read after.
	 */
	public function test_a_root_replaced_by_an_empty_directory_within_a_tick_leaves_the_file_out_as_moved_not_gone(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'No inode on Windows: a directory replaced at the same path cannot be told apart there (a known limit).' );
		}
		$a = $this->file( 'a.txt', 500, 35 );
		$b = $this->file( 'b.txt', 500, 36 );
		$this->index( array( $a, $b ) );
		ExportPlan::write(
			$this->ctx->work(),
			FileScanStep::SUMMARY,
			array(
				'root_ids'   => array( 'wp-content/uploads' => Links::fingerprint( $this->site ) ),
				'root_nodes' => array( 'wp-content/uploads' => \WPCheckpoint\Files\ScanRoots::node( $this->site ) ),
			)
		);
		$done = false;
		$step = $this->step(
			function ( string $p ) use ( $a, &$done ): void {
				if ( $a === $p && ! $done ) {
					rename( $this->site, $this->site . '.aside' );
					mkdir( $this->site, 0700 );
					$done = true;
				}
			}
		);
		list( $result, $ticks ) = $this->drive( $step );
		$this->assertTrue( $done );
		$this->assertSame( 1, $ticks, 'the control: both files in one tick' );
		$this->assertSame( array( $a ), array_column( $this->packed(), 'p' ) );
		$this->assertSame(
			array(
				'count'  => 1,
				'listed' => array( $b ),
			),
			$this->summary()['moved']
		);
		$this->assertSame( 0, $this->summary()['skipped']['count'], 'not "missing or unreadable"' );
	}

	/**
	 * Between two chunks of one tick, the root of the file in progress pointed at another directory that holds the
	 * very same file (a hard link: the same device and inode, so the packer's own check cannot tell), or a directory on
	 * the way replaced by a link outside the root to it: the chunk's own judgement leaves the file out ('moved',
	 * 'outside'); the packer would have read it on through the handle it holds.
	 */
	public function test_between_two_chunks_a_changed_root_is_seen_even_where_the_packer_holds_the_same_file(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'symlinks need privileges on Windows' );
		}
		foreach ( array( 'moved', 'outside' ) as $kind ) {
			$this->ctx->remove();
			$this->set_up();
			$shared = $this->ctx->root . '/shared/uploads';
			mkdir( dirname( $shared ), 0700 );
			rename( $this->site, $shared );
			symlink( $shared, $this->site );
			$p = $this->file( 'sub/big.bin', 3 * self::CHUNK, 37 );
			$this->index( array( $p ) );
			$this->scanned_at( $this->site );
			$other = $this->ctx->root . '/other';
			mkdir( $other . '/sub', 0700, true );
			$this->assertTrue( link( $shared . '/sub/big.bin', $other . '/sub/big.bin' ), 'a hard link' );
			$done = false;
			$step = $this->step(
				function ( string $path, int $chunk ) use ( $kind, $shared, $other, &$done ): void {
					if ( $done || 0 !== $chunk ) {
						return;
					}
					if ( 'moved' === $kind ) {
						rename( $this->site, $this->ctx->root . '/the-link-as-it-was' );
						symlink( $other, $this->site );
					} else {
						rename( $shared . '/sub', $shared . '/sub.aside' );
						symlink( $other . '/sub', $shared . '/sub' );
					}
					$done = true;
				}
			);
			list( $result, $ticks ) = $this->drive( $step );
			$this->assertTrue( $done, $kind );
			$this->assertSame( array(), $this->packed(), $kind );
			$this->assertSame(
				array(
					'count'  => 1,
					'listed' => array( $p ),
				),
				$this->summary()[ $kind ],
				$kind
			);
		}
	}

	/**
	 * A file replaced the usual safe way (a copy renamed over it) after the step judged it and before the packer began
	 * its entry: the packer finds another file (SourceMoved), and the root, judged again, has not changed, so it is the
	 * file that changed: it is judged again from its line and packed as it is now, and the other files of its directory
	 * are packed. A file replaced every time is left out after MAX_RESTARTS ('unstable'), still alone. (A review
	 * finding: SourceMoved was taken for its root changing, and the rest of the group was left out as 'moved'.)
	 */
	public function test_a_file_renamed_over_between_its_judgement_and_its_entry_is_packed_again_and_not_its_root_left_out(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'No inode on Windows, and a file open for reading cannot be renamed over there.' );
		}
		foreach ( array( 'once', 'every time' ) as $how ) {
			$this->ctx->remove();
			$this->set_up();
			$names = array( 'a.txt', 'b.txt', 'c.txt', 'd.txt' );
			$paths = array();
			foreach ( $names as $i => $name ) {
				$paths[] = $this->file( $name, 300, 40 + $i );
			}
			$this->index( $paths );
			ExportPlan::write(
				$this->ctx->work(),
				FileScanStep::SUMMARY,
				array(
					'root_ids'   => array( 'wp-content/uploads' => Links::fingerprint( $this->site ) ),
					'root_nodes' => array( 'wp-content/uploads' => \WPCheckpoint\Files\ScanRoots::node( $this->site ) ),
				)
			);
			$step     = $this->step();
			$replaced = 0;
			$seam     = new \ReflectionProperty( PackStep::class, 'after_judge' );
			$seam->setAccessible( true );
			$seam->setValue(
				$step,
				function ( string $p ) use ( $how, &$replaced ): void {
					if ( 'wp-content/uploads/a.txt' !== $p || ( 'once' === $how && $replaced > 0 ) ) {
						return;
					}
					$copy = $this->site . '/a.txt.new';
					file_put_contents( $copy, str_repeat( 'N', 300 + ( ++$replaced ) ) );
					rename( $copy, $this->site . '/a.txt' );
				}
			);
			list( $result ) = $this->drive( $step );
			$this->assertSame( StepResult::DONE, $result->kind, $how );
			$summary = $this->summary();
			$this->assertSame( 0, $summary['moved']['count'], $how . ': its root did not change' );
			if ( 'once' === $how ) {
				$this->assertSame( $paths, array_column( $this->packed(), 'p' ), 'every file, the replaced one as it is now' );
				$this->assertSame( hash( 'sha256', str_repeat( 'N', 301 ) ), $this->packed()[0]['h'] );
				$this->assertStringContainsString( 'File replaced while it was being packed; starting it over', $this->ctx->log() );
			} else {
				$this->assertSame( array_slice( $paths, 1 ), array_column( $this->packed(), 'p' ), 'the others are packed' );
				$this->assertSame(
					array(
						'count'  => 1,
						'listed' => array( $paths[0] ),
					),
					$summary['unstable']
				);
				$this->assertSame( PackStep::MAX_RESTARTS + 1, $replaced, 'judged again up to MAX_RESTARTS times' );
			}
		}
	}

	/**
	 * The same between the judgement before a chunk and the packer of a new tick opening the file again: the packer
	 * finds another file (SourceMoved), the root has not changed, and the file starts over from its line and is packed
	 * as it is now; the next file of the directory is packed.
	 */
	public function test_a_file_renamed_over_between_the_judgement_of_a_chunk_and_its_open_starts_over(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'No inode on Windows, and a file open for reading cannot be renamed over there.' );
		}
		$big   = $this->file( 'big.bin', 3 * self::CHUNK, 45 );
		$small = $this->file( 'small.txt', 300, 46 );
		$this->index( array( $big, $small ) );
		ExportPlan::write(
			$this->ctx->work(),
			FileScanStep::SUMMARY,
			array(
				'root_ids'   => array( 'wp-content/uploads' => Links::fingerprint( $this->site ) ),
				'root_nodes' => array( 'wp-content/uploads' => \WPCheckpoint\Files\ScanRoots::node( $this->site ) ),
			)
		);
		$step   = $this->step();
		$judged = 0;
		$seam   = new \ReflectionProperty( PackStep::class, 'after_judge' );
		$seam->setAccessible( true );
		$seam->setValue(
			$step,
			function ( string $p ) use ( $big, &$judged ): void {
				// The second judgement of big.bin is before its first chunk, read by a packer of its own tick.
				if ( $big === $p && 2 === ++$judged ) {
					$copy = $this->site . '/big.bin.new';
					file_put_contents( $copy, str_repeat( 'N', 3 * self::CHUNK ) );
					rename( $copy, $this->site . '/big.bin' );
				}
			}
		);
		$this->ctx->tick = 5.0; // One unit a tick.
		list( $result )  = $this->drive( $step, array(), 20, 400 );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertGreaterThanOrEqual( 2, $judged );
		$this->assertSame( array( $big, $small ), array_column( $this->packed(), 'p' ) );
		$this->assertSame( ChunkHasher::hash_chunks( $this->site . '/big.bin', self::CHUNK ), $this->packed()[0]['hc'], 'the file as it is now, whole' );
		$this->assertSame( 0, $this->summary()['moved']['count'], 'its root did not change' );
		$this->assertStringContainsString( 'replaced before chunk 1', $this->ctx->log() );
	}

	/**
	 * A group WordPress gives another directory at pack time than at the scan is a root changed after the scan: its lines
	 * are left out ('moved'). The same directory spelled another way (through a link of a parent) is not: compared by
	 * real path. The control: the path as at the scan packs them.
	 */
	public function test_a_group_given_another_path_at_pack_time_than_at_the_scan_leaves_its_files_out(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'symlinks need privileges on Windows' );
		}
		$sandbox = Sandbox::make( 'pack-paths' );
		try {
			$content = $sandbox . '/site/wp-content';
			$uploads = $content . '/uploads';
			mkdir( $uploads, 0700, true );
			file_put_contents( $uploads . '/a.txt', 'a' );
			file_put_contents( $uploads . '/b.txt', 'b' );
			// The same directory spelled through a link of a parent (WP-CLI's --path through "current"), and another
			// directory holding files of the same names.
			symlink( $sandbox . '/site', $sandbox . '/current' );
			mkdir( $sandbox . '/elsewhere/uploads', 0700, true );
			file_put_contents( $sandbox . '/elsewhere/uploads/a.txt', 'A' );
			file_put_contents( $sandbox . '/elsewhere/uploads/b.txt', 'B' );
			foreach ( array( 'as at the scan' => $uploads, 'spelled another way' => $sandbox . '/current/wp-content/uploads', 'another path' => $sandbox . '/elsewhere/uploads' ) as $how => $given ) {
				$this->ctx->remove();
				$this->set_up();
				$lines = array();
				foreach ( array( 'a.txt', 'b.txt' ) as $name ) {
					$lines[] = json_encode(
						array(
							'p' => 'wp-content/uploads/' . $name,
							'b' => 1,
							'm' => filemtime( $uploads . '/' . $name ),
						),
						JSON_UNESCAPED_SLASHES
					);
				}
				file_put_contents( $this->ctx->work() . '/files.index.jsonl', implode( "\n", $lines ) . "\n" );
				ExportPlan::write(
					$this->ctx->work(),
					FileScanStep::SUMMARY,
					array(
						'layout'        => 'canonical',
						'root_ids'      => array( 'wp-content/uploads' => Links::fingerprint( $uploads ) ),
						'group_sources' => array( 'uploads' => $uploads ),
					)
				);
				$dirs = array(
					'abspath'       => $sandbox . '/site/',
					'content'       => $content,
					'other-content' => $content,
					'plugins'       => $content . '/plugins',
					'themes'        => $content . '/themes',
					'mu-plugins'    => $content . '/mu-plugins',
					'uploads'       => $given,
				);
				$step = PackStep::in_directories(
					static function () use ( $dirs ): array {
						return $dirs;
					},
					$this->options(),
					self::CHUNK
				);
				list( $result ) = $this->drive( $step );
				$this->assertSame( StepResult::DONE, $result->kind, $how );
				if ( 'another path' !== $how ) {
					// The control, and one directory given in two spellings (a review finding: compared as written).
					$this->assertSame( array( 'wp-content/uploads/a.txt', 'wp-content/uploads/b.txt' ), array_column( $this->packed(), 'p' ), $how . ': packed' );
					$this->assertSame( 0, $this->summary()['moved']['count'], $how );
				} else {
					$this->assertSame( array(), $this->packed(), $how );
					$this->assertSame(
						array(
							'count'  => 2,
							'listed' => array( 'wp-content/uploads/a.txt', 'wp-content/uploads/b.txt' ),
						),
						$this->summary()['moved'],
						$how
					);
				}
			}
		} finally {
			Sandbox::remove( $sandbox );
		}
	}

	public function test_a_line_is_packed_only_under_the_root_the_scan_listed_it_under(): void {
		// At the scan, uploads was a root of its own. At pack time it is gone from the roots (a group left out, a
		// directory replaced): its lines would fall to the content directory's root and be read from there.
		$photo   = $this->file( '2026/photo.txt', 500, 23 );
		$content = dirname( $this->site );
		$this->index( array( $photo ) );
		$only_content = array(
			array(
				'group'  => 'other-content',
				'path'   => $content,
				'prefix' => 'wp-content',
				'skip'   => array(),
			),
		);
		ExportPlan::write( $this->ctx->work(), FileScanStep::SUMMARY, array( 'root_ids' => array( 'wp-content/uploads' => Links::fingerprint( $this->site ), 'wp-content' => Links::fingerprint( $content ) ) ) );
		list( $result ) = $this->drive( new PackStep( $only_content, $this->options(), self::CHUNK ) );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( array(), $this->packed() );
		$this->assertSame( array( 'count' => 1, 'listed' => array( $photo ) ), $this->summary()['moved'] );
		$this->assertStringContainsString( 'File left out: its content directory changed after the scan', $this->ctx->log() );
	}

	/**
	 * Where the scan left no record of its roots (a summary an earlier version wrote), the root of a line is the
	 * one whose prefix is the longest that holds the path, wherever it comes in the list: uploads outside the
	 * content directory are listed as wp-content/uploads, and a directory of that name in the content directory is
	 * not where they are.
	 */
	public function test_a_line_is_read_from_the_root_with_the_longest_prefix_whatever_the_order_of_the_roots(): void {
		$photo     = $this->file( '2026/photo.txt', 500, 31 ); // In the content directory: not the uploads.
		$elsewhere = $this->ctx->root . '/elsewhere/uploads';
		mkdir( $elsewhere . '/2026', 0700, true );
		file_put_contents( $elsewhere . '/2026/photo.txt', 'the uploads directory' );
		$this->index( array( $photo ) );
		$content = array(
			'group'  => 'other-content',
			'path'   => dirname( $this->site ),
			'prefix' => 'wp-content',
			'skip'   => array(),
		);
		$uploads = array(
			'group'  => 'uploads',
			'path'   => $elsewhere,
			'prefix' => 'wp-content/uploads',
			'skip'   => array(),
		);
		foreach ( array( array( $content, $uploads ), array( $uploads, $content ) ) as $roots ) {
			list( $result ) = $this->drive( new PackStep( $roots, $this->options(), self::CHUNK ) );
			$this->assertSame( StepResult::DONE, $result->kind );
			$packed = $this->packed();
			$this->assertCount( 1, $packed );
			$this->assertSame( strlen( 'the uploads directory' ), $packed[0]['b'], 'read from the uploads root, not from the directory of that name in the content directory' );
			$this->assertSame( hash( 'sha256', 'the uploads directory' ), $packed[0]['h'] );
		}
	}

	public function test_where_two_roots_share_a_path_the_one_not_refused_packs_the_line(): void {
		// Another group was set to the same archive path and is refused (never scanned); it comes first in scan order.
		$photo = $this->file( '2026/photo.txt', 500, 26 );
		$other = $this->ctx->root . '/other';
		mkdir( $other . '/2026', 0700, true );
		file_put_contents( $other . '/2026/photo.txt', 'another directory' );
		$this->index( array( $photo ) );
		$this->scanned_at( $this->site );
		$roots = array_merge(
			array(
				array(
					'group'  => 'plugins',
					'path'   => $other,
					'prefix' => 'wp-content/uploads',
					'skip'   => array(),
					'refuse' => 'another content group is backed up under the same path',
				),
			),
			$this->roots()
		);
		list( $result ) = $this->drive( new PackStep( $roots, $this->options(), self::CHUNK ) );
		$this->assertSame( StepResult::DONE, $result->kind );
		$packed = $this->packed();
		$this->assertSame( array( $photo ), array_column( $packed, 'p' ), 'packed, not left out' );
		$this->assertSame( hash_file( 'sha256', $this->site . '/2026/photo.txt' ), $packed[0]['h'], 'from the directory the scan read' );
	}

	public function test_without_the_scan_record_of_the_roots_lines_are_packed_as_before(): void {
		// A scan summary written before the record existed (an export started before an upgrade): no comparison.
		$photo   = $this->file( '2026/photo.txt', 500, 24 );
		$content = dirname( $this->site );
		$this->index( array( $photo ) );
		ExportPlan::write( $this->ctx->work(), FileScanStep::SUMMARY, array( 'warnings' => array() ) );
		$only_content = array(
			array(
				'group'  => 'other-content',
				'path'   => $content,
				'prefix' => 'wp-content',
				'skip'   => array(),
			),
		);
		list( $result ) = $this->drive( new PackStep( $only_content, $this->options(), self::CHUNK ) );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( array( $photo ), array_column( $this->packed(), 'p' ) );
	}

	public function test_a_content_root_link_into_a_directory_it_skips_is_left_out_at_pack_time(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'symlinks need privileges on Windows' );
		}
		$store = $this->ctx->root . '/store';
		mkdir( $store, 0700 );
		rename( $this->site, $store . '/uploads' );
		symlink( $store . '/uploads', $this->site );
		$photo = $this->file( '2026/photo.txt', 500, 25 );
		$this->index( array( $photo ) );
		$this->assertSame( '', Links::root_verdict( $this->site, ABSPATH )['refusal'], 'the control: with nothing skipped there, the rule lets this link be followed' );
		$roots            = $this->roots();
		$roots[0]['skip'] = array( $store );
		list( $result ) = $this->drive( new PackStep( $roots, $this->options(), self::CHUNK ) );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( array(), $this->packed() );
		$this->assertSame( 1, $this->summary()['moved']['count'] );
	}

	public function test_listed_paths_stop_at_the_cap_while_the_count_and_the_warning_go_on(): void {
		$paths = array();
		for ( $i = 0; $i < PackStep::MAX_LISTED + 10; $i++ ) {
			$paths[] = sprintf( 'wp-content/uploads/missing-%03d.bin', $i );
		}
		$lines = array();
		foreach ( $paths as $p ) {
			$lines[] = json_encode(
				array(
					'p' => $p,
					'b' => 10,
					'm' => 1,
				),
				JSON_UNESCAPED_SLASHES
			);
		}
		file_put_contents( $this->ctx->work() . '/files.index.jsonl', implode( "\n", $lines ) . "\n" );
		list( $result ) = $this->drive( $this->step() );
		$this->assertSame( StepResult::DONE, $result->kind );
		$summary = $this->summary();
		$this->assertSame( PackStep::MAX_LISTED + 10, $summary['skipped']['count'] );
		$this->assertCount( PackStep::MAX_LISTED, $summary['skipped']['listed'], 'the cap is reached with the maximal input' );
		$this->assertSame( array_slice( $paths, 0, PackStep::MAX_LISTED ), $summary['skipped']['listed'] );
		$this->assertCount( 1, $summary['warnings'] );
		$this->assertStringEndsWith( ' and 10 more', $summary['warnings'][0] );
		$this->assertStringContainsString( sprintf( '%d files listed by the scan were missing', PackStep::MAX_LISTED + 10 ), $summary['warnings'][0] );
	}

	public function test_more_changing_files_than_the_manifest_can_list_still_give_one_warning(): void {
		// Over Manifest::MAX_WARNINGS files that keep changing: without aggregation the manifest would be refused
		// at the very end. Tiny chunks keep the fixture small; every file is finished "as it is" after MAX_RESTARTS.
		$count = Manifest::MAX_WARNINGS + 1;
		$paths = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$paths[] = $this->file( sprintf( 'c/f%04d.bin', $i ), 2 * 1024, $i + 1 );
		}
		$this->index( $paths );
		$grown          = array();
		$step           = new PackStep(
			$this->roots(),
			$this->options(),
			1024,
			function ( string $p, int $chunk ) use ( &$grown ): void {
				if ( 0 !== $chunk || ( $grown[ $p ] ?? 0 ) > PackStep::MAX_RESTARTS ) {
					return;
				}
				$grown[ $p ] = ( $grown[ $p ] ?? 0 ) + 1;
				$abs         = $this->site . substr( $p, strlen( 'wp-content/uploads' ) );
				file_put_contents( $abs, 'x', FILE_APPEND );
				touch( $abs, time() + 100 * $grown[ $p ] );
			}
		);
		list( $result ) = $this->drive( $step, array(), 20, 20000 );
		$this->assertSame( StepResult::DONE, $result->kind );
		$summary = $this->summary();
		$this->assertSame( $count, $summary['changed']['count'] );
		$this->assertCount( PackStep::MAX_LISTED, $summary['changed']['listed'] );
		$this->assertCount( 1, $summary['warnings'], 'one warning however many files changed' );
		$this->assertLessThanOrEqual( Manifest::MAX_WARNINGS, count( $summary['warnings'] ) );
		$this->assertCount( $count, array_filter( explode( "\n", (string) file_get_contents( $this->ctx->work() . '/' . PackStep::PACKED_INDEX ) ) ), 'every file was packed' );
	}

	/**
	 * 32-bit PHP: a volume stops at the platform bound (max_volume_bytes, injected here). A file that keeps
	 * growing next to another one no longer fits after its first restart and goes back to its index line; the
	 * volume is sealed and the file begun again in the next one. Its restart count travels with it, so
	 * MAX_RESTARTS still ends the loop: without that, every return to the line would start the count over and
	 * a file written to all the time could be restarted for ever.
	 */
	public function test_a_file_sent_back_to_its_line_by_the_volume_bound_keeps_its_restart_count(): void {
		$first = $this->file( 'first.bin', 100000, 21 );
		$live  = $this->file( 'live.bin', 3 * self::CHUNK, 22 );
		$this->index( array( $first, $live ) );
		$abs            = $this->site . '/live.bin';
		$grown          = 0;
		$bound          = 365000; // first.bin and its header, live.bin as scanned and the central directory allowance fit; 4 KB more do not.
		$step           = $this->step(
			function ( string $p, int $chunk ) use ( $abs, &$grown ): void {
				if ( 'wp-content/uploads/live.bin' !== $p || 0 !== $chunk ) {
					return;
				}
				// Written to all the time: every attempt finds it grown.
				file_put_contents( $abs, str_repeat( 'g', 4000 ), FILE_APPEND );
				touch( $abs, time() + 100 + ( ++$grown ) );
				clearstatcache( true, $abs );
			},
			array(
				'max_volume_bytes' => $bound,
				'volume_bytes'     => 10 * 1048576,
			)
		);
		list( $result ) = $this->drive( $step, array(), 20, 400 );
		$this->assertSame( StepResult::DONE, $result->kind );
		$log = $this->ctx->log();
		$this->assertSame( PackStep::MAX_RESTARTS, substr_count( $log, 'starting it over' ), 'at most MAX_RESTARTS restarts for the file, across the return to its line' );
		$this->assertSame( 1, substr_count( $log, 'packed as it is now' ), 'then it is finished as it is' );
		$deferred = array_filter(
			$this->ctx->checkpoints,
			static function ( array $c ): bool {
				return isset( $c['cursor']['pending']['restarts'] ) && 1 === $c['cursor']['pending']['restarts'];
			}
		);
		$this->assertNotEmpty( $deferred, 'the file went back to its line carrying its first restart' );
		$packed = $this->packed();
		$this->assertSame( array( 'wp-content/uploads/first.bin', 'wp-content/uploads/live.bin' ), array_column( $packed, 'p' ), 'each file once' );
		$summary = $this->summary();
		$this->assertSame(
			array(
				'count'  => 1,
				'listed' => array( 'wp-content/uploads/live.bin' ),
			),
			$summary['changed'],
			'counted once, when its entry was complete'
		);
		$this->assertSame( 0, $summary['unstable']['count'] );
		$this->assertCount( 1, glob( $this->ctx->work() . '/' . PackStep::VOLUMES . '/*.wpcheckpoint.zip' ) ?: array(), 'the first volume was sealed at the bound' );
		$this->assertCount( 1, glob( $this->ctx->work() . '/' . PackStep::VOLUMES . '/*.partial' ) ?: array(), 'the file went on in the next one, left open for the manifest step' );
		// The entry holds the file as it was when it was finished as declared: its first b bytes.
		$copy = $this->ctx->root . '/live.prefix';
		$in   = fopen( $abs, 'rb' );
		$out  = fopen( $copy, 'wb' );
		stream_copy_to_stream( $in, $out, $packed[1]['b'] );
		fclose( $in );
		fclose( $out );
		$this->assertSame( ChunkHasher::hash_chunks( $copy, self::CHUNK ), $packed[1]['hc'] );
	}

	/**
	 * A file already being finished as it is (past MAX_RESTARTS) and then replaced by writing a copy and renaming it over
	 * the path, between two chunks: the next tick's packer opens the path again. The rest of the entry must not come
	 * from the other file: the file is left out ('unstable'), not packed as the first chunks of one file and the last
	 * of another. Before the stat check and the packer's own (device and inode) covered this phase, it was packed so,
	 * with only the "may be inconsistent" warning; the failure message says which chunks came from which file.
	 */
	public function test_a_file_renamed_over_while_it_is_finished_as_it_is_is_left_out_not_packed_from_two_files(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'A file open for reading cannot be renamed over on Windows (access denied), and there is no inode to tell the files apart.' );
		}
		$p = $this->file( 'rot.bin', 3 * self::CHUNK, 25 );
		$this->index( array( $p ) );
		$abs     = $this->site . '/rot.bin';
		$zero    = 0;
		$swapped = false;
		$old     = array();
		$new     = array();
		$step    = $this->step(
			function ( string $path, int $chunk ) use ( $abs, &$zero, &$swapped, &$old, &$new ): void {
				if ( 0 === $chunk && ++$zero <= PackStep::MAX_RESTARTS + 1 ) {
					// Grown before every attempt up to the last restart: the file is then finished as it is.
					file_put_contents( $abs, str_repeat( 'g', 10 ), FILE_APPEND );
					touch( $abs, time() + 100 + $zero );
					clearstatcache( true, $abs );
					return;
				}
				if ( ! $swapped && 1 === $chunk && $zero > PackStep::MAX_RESTARTS + 1 ) {
					// The attempt that finishes it as it is: after its second chunk, a copy of the same size and second,
					// other content, renamed over the path (an editor's or a deploy's save).
					$old  = ChunkHasher::hash_chunks( $abs, self::CHUNK );
					$copy = $abs . '.new';
					clearstatcache( true, $abs );
					file_put_contents( $copy, str_repeat( 'N', (int) filesize( $abs ) ) );
					touch( $copy, (int) filemtime( $abs ) );
					rename( $copy, $abs );
					clearstatcache( true, $abs );
					$new     = ChunkHasher::hash_chunks( $abs, self::CHUNK );
					$swapped = true;
				}
			}
		);
		// One unit a tick: the chunk after the swap is read by another tick's packer, which opens the path again.
		$this->ctx->tick = 5.0;
		list( $result )  = $this->drive( $step, array(), 20, 400 );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertTrue( $swapped, 'the swap happened while the file was being finished as it is' );
		$this->assertSame( 1, substr_count( $this->ctx->log(), 'packed as it is now' ), 'it was being finished as it is' );
		$packed = $this->packed();
		$from   = array();
		foreach ( isset( $packed[0]['hc'] ) ? $packed[0]['hc'] : array() as $i => $h ) {
			$from[] = ( $old[ $i ] ?? null ) === $h ? 'old' : ( ( $new[ $i ] ?? null ) === $h ? 'new' : 'neither' );
		}
		$this->assertSame( array(), array_column( $packed, 'p' ), 'not packed; its chunks came from: ' . implode( ', ', $from ) );
		$summary = $this->summary();
		$this->assertSame(
			array(
				'count'  => 1,
				'listed' => array( 'wp-content/uploads/rot.bin' ),
			),
			$summary['unstable']
		);
		$this->assertSame( 0, $summary['changed']['count'], 'not counted as packed with a warning' );
		$this->assertStringContainsString( 'File changed again while it was being packed as it was; left out', $this->ctx->log() );
	}

	/**
	 * An export whose scan a version before the canonical paths began has an index under that version's prefixes.
	 * The pack step that resolves the roots itself (the export's) does not go on with it: under the roots of now a
	 * line would have no root, or another root's directory.
	 */
	public function test_the_exports_pack_step_stops_at_a_scan_that_does_not_say_the_layout_of_its_paths(): void {
		$photo = $this->file( '2026/photo.txt', 500, 24 );
		$this->index( array( $photo ) );
		foreach ( array( array( 'warnings' => array() ), array( 'layout' => '' ), array( 'layout' => 'flat' ) ) as $summary ) {
			ExportPlan::write( $this->ctx->work(), FileScanStep::SUMMARY, $summary );
			try {
				$this->drive( new PackStep( null, $this->options(), self::CHUNK ) );
				$this->fail( 'packed from the roots of now' );
			} catch ( \WPCheckpoint\Jobs\WorkLost $e ) {
				// Final: a retry would go on from the same files.
				$this->assertSame( 'This backup was started by an earlier version of WP Checkpoint, which listed the files under other paths than this version reads them by. It cannot be continued: start the backup again.', $e->getMessage() );
			}
			$this->assertSame( array(), $this->packed(), 'nothing was packed' );
		}
		// A backup with files whose scan summary is not there is not packed from the roots of now either.
		$summary = $this->ctx->work() . '/' . FileScanStep::SUMMARY;
		$this->assertTrue( rename( $summary, $summary . '.aside' ) );
		try {
			$this->drive( new PackStep( null, $this->options(), self::CHUNK ) );
			$this->fail( 'packed without the scan\'s summary' );
		} catch ( \WPCheckpoint\Jobs\WorkLost $e ) {
			$this->assertStringContainsString( FileScanStep::SUMMARY, $e->getMessage() );
		}
		$this->assertTrue( rename( $summary . '.aside', $summary ) );
		// A backup of the database alone has no path that could be mixed: the layout is not asked for. (What
		// stops this run instead is that the unit suite has no WordPress to resolve directories from.)
		ExportPlan::write( $this->ctx->work(), ExportPlan::PLAN, array( 'base' => self::BASE, 'tables' => array(), 'groups' => array(), 'exclusions' => array() ) );
		try {
			$this->drive( new PackStep( null, $this->options(), self::CHUNK ) );
		} catch ( \Throwable $e ) {
			$this->assertNotInstanceOf( \WPCheckpoint\Jobs\WorkLost::class, $e, $e->getMessage() );
			$this->assertStringNotContainsString( 'earlier version', $e->getMessage() );
		}
		ExportPlan::write( $this->ctx->work(), ExportPlan::PLAN, array( 'base' => self::BASE, 'tables' => array(), 'groups' => array( 'uploads' ), 'exclusions' => array( 'wp-content/uploads/cache' ) ) );
		// The control: the same summary with roots given (a test's, not resolved now) is packed, as before.
		list( $result ) = $this->drive( $this->step() );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( array( $photo ), array_column( $this->packed(), 'p' ) );
	}
}
