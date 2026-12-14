<?php

namespace WPCheckpoint\Tests\Unit\Archive;

use WPCheckpoint\Archive\ChunkHasher;
use WPCheckpoint\Archive\ConcurrentWriter;
use WPCheckpoint\Archive\IndexLine;
use WPCheckpoint\Archive\InsufficientSpace;
use WPCheckpoint\Archive\Packer;
use WPCheckpoint\Archive\SealRequired;
use WPCheckpoint\Archive\SourceChanged;
use WPCheckpoint\Archive\SourceGone;
use WPCheckpoint\Archive\SourceMoved;
use WPCheckpoint\Archive\ZipFormat;
use WPCheckpoint\Archive\ZipReader;
use WPCheckpoint\Tests\Fixtures\Archive\ArchiveBuilder;
use WPCheckpoint\Tests\Fixtures\MemoryBudget;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class PackerTest extends TestCase {

	/** @var string */
	private $root;

	/** @var string */
	private $src;

	/** @var string */
	private $out;

	protected function set_up(): void {
		parent::set_up();
		$this->root = sys_get_temp_dir() . '/wpcheckpoint-packer-' . bin2hex( random_bytes( 4 ) );
		$this->src  = $this->root . '/src';
		$this->out  = $this->root . '/out';
		mkdir( $this->src, 0700, true );
		mkdir( $this->out, 0700, true );
	}

	protected function tear_down(): void {
		$this->rm( $this->root );
	}

	private function rm( string $dir ): void {
		foreach ( scandir( $dir ) ?: array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$this->rm( $path );
			} else {
				unlink( $path );
			}
		}
		rmdir( $dir );
	}

	/**
	 * A deterministic source file.
	 */
	private function source( string $name, int $bytes, int $seed = 1 ): string {
		$path = $this->src . '/' . $name;
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0700, true );
		}
		$h    = fopen( $path, 'wb' );
		$left = $bytes;
		$i    = $seed;
		while ( $left > 0 ) {
			$piece = str_repeat( hash( 'sha256', (string) $i++, true ), 1024 ); // 32 KiB of pseudo-random, incompressible bytes.
			$piece = substr( $piece, 0, $left );
			fwrite( $h, $piece );
			$left -= strlen( $piece );
		}
		fclose( $h );
		return $path;
	}

	private function options( array $extra = array() ): array {
		return array_merge(
			array(
				'volume_bytes'       => 1048576,   // 1 MiB threshold, so tests cross it cheaply.
				'volume_chunk_bytes' => 262144,    // 256 KiB container chunks.
				'deflate_max_bytes'  => 65536,
				'disk_free'          => static function (): int {
					return PHP_INT_MAX;
				},
			),
			$extra
		);
	}

	/**
	 * Drive a packer through a list of [source, entry, mtime] with the given piece size.
	 */
	private function pack( array $files, array $options, int $piece = 4194304, $manifest = '{"embedded":true}' ): Packer {
		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', array(), $options );
		foreach ( $files as list( $source, $entry, $mtime ) ) {
			$this->add( $packer, $source, $entry, $mtime );
			while ( $packer->write_piece( $piece ) > 0 ) {
				continue;
			}
		}
		$index = $this->source( 'files.index.jsonl', 300 );
		$packer->prepare_finish( 300 + strlen( (string) $manifest ) + 4096 );
		$this->ready( $packer );
		$packer->finish( array( 'files.index.jsonl' => $index ), $manifest, 1758196800 );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$packer->close();
		return $packer;
	}

	private function unzip_ok( string $path ): bool {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			// Windows has no unzip; its own tar (bsdtar, in System32) reads zip archives and fails on a broken one.
			$tar = getenv( 'SystemRoot' ) . '\\System32\\tar.exe';
			if ( ! is_file( $tar ) ) {
				$this->markTestSkipped( 'Neither unzip nor the system tar is available.' );
			}
			// stdout and stderr read apart: merged into one pipe, the unbuffered skip message lands in the middle of
			// a buffered listing line ("…/empty.txttar.exe: Archive entry …") and no line can be told apart.
			$proc = proc_open( array( $tar, '-tf', $path ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
			if ( ! is_resource( $proc ) ) {
				$this->fail( 'The system tar could not be started.' );
			}
			$out  = (string) stream_get_contents( $pipes[1] );
			$err  = (string) stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			$code = proc_close( $proc );
			// Since libarchive 3.8.6 that tar skips an entry whose name the ANSI code page cannot represent (one
			// line each, exit code 1; tests/extractors/check.php has the full rule): the known difference is
			// accepted only in exactly that shape, with every other name listed.
			$entries = array_column( ZipReader::open( $path )->entries(), 'name' );
			$skipped = self::names_windows_tar_skips( $tar, $entries );
			if ( array() === $skipped ) {
				$this->assertSame( 0, $code, "the system tar lists the archive:\n" . $out . $err );
				return true;
			}
			$expected   = array_fill( 0, count( $skipped ), 'tar: Archive entry has empty or unreadable filename ... skipping' );
			$expected[] = 'tar: Error exit delayed from previous errors';
			$messages   = array();
			foreach ( preg_split( '/\r?\n/', trim( $err ) ) ?: array() as $line ) { // Prefixed by the name tar was invoked by: "tar:" or "tar.exe:".
				$messages[] = 1 === preg_match( '/^tar(?:\.exe)?: (.*)$/', $line, $m ) ? 'tar: ' . $m[1] : $line;
			}
			$listed = array_values( array_filter( preg_split( '/\r?\n/', $out ) ?: array(), 'strlen' ) );
			$this->assertSame( 1, $code, "exit code under the known difference (skipped: " . implode( ', ', $skipped ) . "):\n" . $out . $err );
			$this->assertSame( $expected, $messages, 'messages under the known difference' );
			$this->assertCount( count( $entries ) - count( $skipped ), $listed, "every other name listed:\n" . $out );
			return true;
		}
		if ( ! is_executable( '/usr/bin/unzip' ) ) {
			$this->markTestSkipped( 'unzip is not available' );
		}
		exec( '/usr/bin/unzip -t ' . escapeshellarg( $path ) . ' 2>&1', $lines, $code );
		return 0 === $code;
	}

	/**
	 * The entry names Windows's own tar skips: with libarchive 3.8.6 or later, those the ANSI code page cannot
	 * represent (converted there and back unchanged otherwise); none before 3.8.6, none when the version or the
	 * code page cannot be read (the strict comparison then applies), none under a UTF-8 code page.
	 *
	 * @param string[] $names Entry names (UTF-8).
	 * @return string[]
	 */
	public static function names_windows_tar_skips( string $tar, array $names ): array {
		exec( '"' . $tar . '" --version 2>&1', $version_lines, $code );
		if ( 0 !== $code || 1 !== preg_match( '/libarchive (\\d+\\.\\d+\\.\\d+)/', implode( ' ', $version_lines ), $m ) || version_compare( $m[1], '3.8.6', '<' ) ) {
			return array();
		}
		$code_page = function_exists( 'sapi_windows_cp_get' ) ? (int) sapi_windows_cp_get( 'ansi' ) : 0;
		if ( $code_page <= 0 || 65001 === $code_page || ! function_exists( 'sapi_windows_cp_conv' ) ) {
			return array();
		}
		$skipped = array();
		foreach ( $names as $name ) {
			$there = @sapi_windows_cp_conv( 65001, $code_page, $name );
			$back  = null === $there ? null : @sapi_windows_cp_conv( $code_page, 65001, $there );
			if ( $back !== $name ) {
				$skipped[] = $name;
			}
		}
		return $skipped;
	}

	public function test_a_single_volume_archive_is_a_valid_zip_that_other_tools_open(): void {
		$files  = array(
			array( $this->source( 'small.txt', 1000 ), 'files/wp-content/small.txt', 1758196800 ),
			array( $this->source( 'empty.txt', 0 ), 'files/wp-content/empty.txt', 1758196800 ),
			array( $this->source( 'big.bin', 200000 ), 'files/wp-content/uploads/2026/09/big.bin', 1600000000 ),
			array( $this->source( 'umlaut.txt', 10 ), 'files/wp-content/uploads/Übergrößen 中文.txt', 1758196800 ),
		);
		$packer = $this->pack( $files, $this->options() );
		$paths  = $packer->sealed_paths();
		$this->assertCount( 1, $paths );
		$this->assertStringEndsWith( 'site-20260918-100000-a1b2.wpcheckpoint.zip', $paths[0], 'a single volume takes the single name' );
		$this->assertTrue( $this->unzip_ok( $paths[0] ), 'unzip -t accepts it' );
		$this->assertSame( array(), glob( $this->out . '/*.partial' ) ?: array() );
		$this->assertSame( array(), glob( $this->out . '/*.cdr' ) ?: array() );

		$reader  = ZipReader::open( $paths[0] );
		$entries = $reader->entries();
		$this->assertSame( array( 'files/wp-content/small.txt', 'files/wp-content/empty.txt', 'files/wp-content/uploads/2026/09/big.bin', 'files/wp-content/uploads/Übergrößen 中文.txt', 'files.index.jsonl', 'manifest.json' ), array_column( $entries, 'name' ) );
		$this->assertSame( ZipFormat::METHOD_DEFLATE, $entries[0]['method'], 'small entries are deflated' );
		$this->assertSame( ZipFormat::METHOD_STORE, $entries[1]['method'], 'empty entries are stored' );
		$this->assertSame( ZipFormat::METHOD_STORE, $entries[2]['method'], 'large entries are stored' );
		foreach ( $entries as $entry ) {
			$this->assertSame( ZipFormat::FLAG_UTF8, $entry['flags'] & ZipFormat::FLAG_UTF8, 'UTF-8 names are flagged' );
			$this->assertNull( $entry['problem'] );
		}
		$this->assertSame( '{"embedded":true}', $reader->read( $reader->find( 'manifest.json' ) ) );

		$extracted = $this->root . '/x';
		mkdir( $extracted );
		foreach ( $entries as $entry ) {
			$reader->extract( $entry, $extracted );
		}
		foreach ( $files as list( $source, $entry ) ) {
			$this->assertSame( hash_file( 'sha256', $source ), hash_file( 'sha256', $extracted . '/' . $entry ), $entry );
		}

		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new \ZipArchive();
			$this->assertTrue( $zip->open( $paths[0] ) );
			$this->assertSame( 6, $zip->numFiles );
			$this->assertSame( hash_file( 'sha256', $files[2][0] ), hash( 'sha256', (string) $zip->getFromName( 'files/wp-content/uploads/2026/09/big.bin' ) ), 'ZipArchive reads a stored entry' );
			$this->assertSame( hash_file( 'sha256', $files[0][0] ), hash( 'sha256', (string) $zip->getFromName( 'files/wp-content/small.txt' ) ), 'ZipArchive inflates a deflated entry' );
			$zip->close();
		}

		$volumes = $packer->volume_entries();
		$this->assertCount( 1, $volumes );
		$expect = ChunkHasher::content_hash( $paths[0], 262144 );
		$this->assertSame( $expect['sha256'], $volumes[0]['sha256'] );
		$this->assertSame( $expect['chunks'], isset( $volumes[0]['chunks'] ) ? $volumes[0]['chunks'] : null, 'container chunks hashed after sealing match the format rule' );
	}

	/**
	 * An entry whose deflated form is not smaller than its content is stored: its method, sizes and CRC say so in
	 * both headers, and it reads back unchanged. keep_deflated (tests only) keeps it deflated, larger than it is.
	 */
	public function test_an_entry_that_does_not_shrink_is_stored(): void {
		$random = $this->src . '/random.bin';
		file_put_contents( $random, random_bytes( 40000 ) );
		$files = array(
			array( $random, 'files/random.bin', 1758196800 ),
			array( $this->source( 'text.txt', 40000 ), 'files/text.txt', 1758196800 ),
		);
		$path    = $this->pack( $files, $this->options() )->sealed_paths()[0];
		$reader  = ZipReader::open( $path );
		$entries = array_column( $reader->entries(), null, 'name' );
		$this->assertSame( ZipFormat::METHOD_STORE, $entries['files/random.bin']['method'], 'did not shrink: stored' );
		$this->assertSame( 40000, $entries['files/random.bin']['csize'] );
		$this->assertSame( ZipFormat::METHOD_DEFLATE, $entries['files/text.txt']['method'], 'the control: shrank, deflated' );
		$this->assertLessThan( 40000, $entries['files/text.txt']['csize'] );
		$this->assertSame( ZipFormat::METHOD_STORE, $reader->local_header( $entries['files/random.bin'] )['method'], 'the local header agrees' );
		$this->assertSame( ZipFormat::METHOD_DEFLATE, $reader->local_header( $entries['files/text.txt'] )['method'], 'the control: the local header of a deflated entry says so' );
		$this->assertSame( (string) file_get_contents( $random ), $reader->read( $entries['files/random.bin'] ) );
		$this->assertTrue( $this->unzip_ok( $path ), 'unzip -t accepts it' );

		$this->rm( $this->out );
		mkdir( $this->out );
		$kept = ZipReader::open( $this->pack( $files, $this->options( array( 'keep_deflated' => true ) ) )->sealed_paths()[0] )->find( 'files/random.bin' );
		$this->assertSame( ZipFormat::METHOD_DEFLATE, $kept['method'] );
		$this->assertGreaterThan( 40000, $kept['csize'], 'kept deflated, larger than its content' );
	}

	/**
	 * A run that stored an entry (it did not shrink) and stopped before its checkpoint is replayed from the state
	 * in which the entry was still to be deflated; the replay decides otherwise (here: keep_deflated). Both headers
	 * must name the method the replay wrote, or the entry reads as damaged.
	 */
	public function test_a_replay_that_decides_otherwise_leaves_both_headers_with_one_method(): void {
		$random = $this->src . '/random.bin';
		file_put_contents( $random, random_bytes( 40000 ) );
		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', array(), $this->options() );
		$this->add( $packer, $random, 'files/random.bin', 1758196800 );
		$saved = $packer->state();
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$packer->close(); // Stopped before the checkpoint: the entry was stored, the state says "to be deflated".

		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', $saved, $this->options( array( 'keep_deflated' => true ) ) );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$index = $this->source( 'files.index.jsonl', 300 );
		$packer->prepare_finish( 300 + 17 + 4096 );
		$this->ready( $packer );
		$packer->finish( array( 'files.index.jsonl' => $index ), '{"embedded":true}', 1758196800 );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$packer->close();
		$reader = ZipReader::open( $packer->sealed_paths()[0] );
		$entry  = $reader->find( 'files/random.bin' );
		$this->assertSame( ZipFormat::METHOD_DEFLATE, $entry['method'], 'the control: the replay deflated it' );
		$this->assertSame( $entry['method'], $reader->local_header( $entry )['method'], 'the local header says the same' );
		$this->assertSame( (string) file_get_contents( $random ), $reader->read( $entry ) );
	}

	public function test_volumes_are_sealed_between_entries_and_an_entry_never_spans_volumes(): void {
		$files = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$files[] = array( $this->source( "f$i.bin", 400000, $i + 1 ), "files/f$i.bin", 1758196800 );
		}
		$files[] = array( $this->source( 'huge.bin', 1500000, 9 ), 'files/huge.bin', 1758196800 ); // Larger than the volume threshold on its own.
		$packer  = $this->pack( $files, $this->options() );
		$paths   = $packer->sealed_paths();
		$this->assertGreaterThanOrEqual( 3, count( $paths ) );
		$this->assertStringEndsWith( '.part001.wpcheckpoint.zip', $paths[0] );
		$names = array();
		foreach ( $paths as $path ) {
			$this->assertTrue( $this->unzip_ok( $path ), basename( $path ) );
			$reader = ZipReader::open( $path );
			foreach ( $reader->entries() as $entry ) {
				$names[] = $entry['name'];
			}
		}
		$this->assertSame( array( 'files/f0.bin', 'files/f1.bin', 'files/f2.bin', 'files/f3.bin', 'files/f4.bin', 'files/huge.bin', 'files.index.jsonl', 'manifest.json' ), $names, 'every entry exactly once, in order, whole' );
		$huge = null;
		foreach ( $paths as $path ) {
			$found = ZipReader::open( $path )->find( 'files/huge.bin' );
			if ( null !== $found ) {
				$huge = filesize( $path );
			}
		}
		$this->assertGreaterThan( 1048576, $huge, 'the volume holding the oversized entry exceeds the threshold' );
		$entries = $packer->volume_entries();
		$this->assertCount( count( $paths ), $entries );
		foreach ( $entries as $i => $entry ) {
			$this->assertSame( ChunkHasher::content_hash( $paths[ $i ], 262144 )['sha256'], $entry['sha256'], basename( $paths[ $i ] ) );
		}
	}

	public function test_resuming_from_state_after_a_crash_yields_the_same_bytes(): void {
		$files = array(
			array( $this->source( 'a.bin', 300000, 1 ), 'files/a.bin', 1758196800 ),
			array( $this->source( 'b.txt', 3000, 2 ), 'files/b.txt', 1758196800 ),
			array( $this->source( 'c.bin', 700000, 3 ), 'files/c.bin', 1758196800 ),
		);
		$reference = $this->pack( $files, $this->options() );
		$expected  = array();
		foreach ( $reference->sealed_paths() as $path ) {
			$expected[ basename( $path ) ] = hash_file( 'sha256', $path );
		}
		$this->rm( $this->out );
		mkdir( $this->out );

		// Crash after every piece: keep only the state, corrupt what a dying tick may leave behind, resume.
		$state = array();
		$index = $this->source( 'files.index.jsonl', 300 );
		$step  = 0;
		foreach ( $files as list( $source, $entry, $mtime ) ) {
			$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', $state, $this->options() );
			$this->add( $packer, $source, $entry, $mtime );
			$state = $packer->state();
			$packer->close();
			do {
				$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', $state, $this->options() );
				$more   = $packer->write_piece( 100000 );
				$state  = $packer->state();
				$packer->close();
				// The tick died after the checkpoint: garbage after the committed point, a torn record line.
				foreach ( glob( $this->out . '/*.partial' ) ?: array() as $partial ) {
					file_put_contents( $partial, str_repeat( 'X', 1 + ( $step % 7 ) ), FILE_APPEND );
				}
				foreach ( glob( $this->out . '/*.cdr' ) ?: array() as $cdr ) {
					file_put_contents( $cdr, '{"torn":', FILE_APPEND );
				}
				++$step;
			} while ( $more > 0 );
		}
		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', $state, $this->options() );
		$packer->prepare_finish( 300 + 4096 );
		$this->ready( $packer );
		$packer->finish( array( 'files.index.jsonl' => $index ), '{"embedded":true}', 1758196800 );
		$state = $packer->state();
		$packer->close();
		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', $state, $this->options() );
		while ( $packer->hash_next_block() ) {
			$state  = $packer->state();
			$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', $state, $this->options() );
		}
		$this->assertGreaterThan( 10, $step, 'many ticks' );
		$actual = array();
		foreach ( $packer->sealed_paths() as $path ) {
			$actual[ basename( $path ) ] = hash_file( 'sha256', $path );
		}
		$this->assertSame( $expected, $actual, 'byte-for-byte identical to the uninterrupted run' );
		foreach ( $packer->sealed_paths() as $path ) {
			$this->assertTrue( $this->unzip_ok( $path ) );
		}
	}

	public function test_a_crash_between_the_seal_rename_and_the_checkpoint_is_replayed(): void {
		$files = array(
			array( $this->source( 'a.bin', 700000, 1 ), 'files/a.bin', 1758196800 ),
			array( $this->source( 'b.bin', 700000, 2 ), 'files/b.bin', 1758196800 ),
			array( $this->source( 'c.bin', 100000, 3 ), 'files/c.bin', 1758196800 ),
		);
		$reference = $this->pack( $files, $this->options() );
		$expected  = array();
		foreach ( $reference->sealed_paths() as $path ) {
			$expected[ basename( $path ) ] = hash_file( 'sha256', $path );
		}
		$this->rm( $this->out );
		mkdir( $this->out );

		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', array(), $this->options() );
		foreach ( array_slice( $files, 0, 2 ) as list( $source, $entry, $mtime ) ) {
			$this->add( $packer, $source, $entry, $mtime );
			while ( $packer->write_piece() > 0 ) {
				continue;
			}
		}
		$before = $packer->state();       // The last checkpoint: volume 1 open with two entries.
		$this->assertTrue( $packer->has_open_volume() );
		$packer->seal_volume();           // rename() happened ...
		$packer->close();                 // ... and the tick dies before the step writes its cursor.
		unset( $packer );
		$this->assertFileExists( $this->out . '/site-20260918-100000-a1b2.part001.wpcheckpoint.zip' );
		$this->assertFileDoesNotExist( $this->out . '/site-20260918-100000-a1b2.part001.wpcheckpoint.zip.partial' );

		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', $before, $this->options() );
		$this->assertFalse( $packer->has_open_volume(), 'the sealed volume was recognised from the stale cursor' );
		$this->assertSame( array(), glob( $this->out . '/*.cdr' ) ?: array(), 'the record file was cleaned up' );
		list( $source, $entry, $mtime ) = $files[2];
		$this->add( $packer, $source, $entry, $mtime );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$packer->prepare_finish( 300 + 4096 );
		$this->ready( $packer );
		$packer->finish( array( 'files.index.jsonl' => $this->source( 'files.index.jsonl', 300 ) ), '{"embedded":true}', 1758196800 );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$actual = array();
		foreach ( $packer->sealed_paths() as $path ) {
			$actual[ basename( $path ) ] = hash_file( 'sha256', $path );
		}
		$this->assertSame( $expected, $actual, 'byte-for-byte identical to the uninterrupted run' );

		// A genuinely foreign file under the next volume's name is still an error.
		$packer = Packer::open( $this->out, 'other', array(), $this->options() );
		file_put_contents( $this->out . '/other.part001.wpcheckpoint.zip', 'not ours' );
		$this->expectException( \RuntimeException::class );
		$this->add( $packer, $files[0][0], 'files/a.bin', 1758196800 );
	}

	public function test_a_crash_inside_finish_is_replayed_from_the_previous_checkpoint(): void {
		$files = array(
			array( $this->source( 'a.bin', 300000, 1 ), 'files/a.bin', 1758196800 ),
			array( $this->source( 'b.txt', 3000, 2 ), 'files/b.txt', 1758196800 ),
		);
		$index     = $this->source( 'files.index.jsonl', 300 );
		$reference = $this->pack( $files, $this->options() );
		$expected  = hash_file( 'sha256', $reference->sealed_paths()[0] );
		$this->rm( $this->out );
		mkdir( $this->out );

		$run = function ( array $state ): Packer {
			$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', $state, $this->options() );
			return $packer;
		};
		$packer = $run( array() );
		foreach ( $files as list( $source, $entry, $mtime ) ) {
			$this->add( $packer, $source, $entry, $mtime );
			while ( $packer->write_piece() > 0 ) {
				continue;
			}
		}
		$packer->prepare_finish( 300 + 4096 );
		$before = $packer->state(); // The checkpoint before finish(): prepared, the open volume keeps the summaries.

		// Crash 1: the summaries were appended and the volume sealed, but not renamed to the single name and not checkpointed.
		$this->add( $packer, $index, 'files.index.jsonl', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$packer->add_string_entry( 'manifest.json', '{"embedded":true}', 1758196800 );
		$packer->seal_volume();
		$packer->close();
		unset( $packer );
		$packer = $run( $before );
		$this->assertFalse( $packer->has_open_volume(), 'adopted although it holds two more entries than the cursor knows' );
		$packer->finish( array( 'files.index.jsonl' => $index ), '{"embedded":true}', 1758196800 );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$this->assertStringEndsWith( 'site-20260918-100000-a1b2.wpcheckpoint.zip', $packer->sealed_paths()[0] );
		$this->assertSame( $expected, hash_file( 'sha256', $packer->sealed_paths()[0] ), 'byte-identical' );
		$this->assertCount( 1, glob( $this->out . '/*.zip' ) ?: array() );
		$this->rm( $this->out );
		mkdir( $this->out );

		// Crash 2: finish() completed (single name applied) and the tick died before the checkpoint.
		$packer = $run( array() );
		foreach ( $files as list( $source, $entry, $mtime ) ) {
			$this->add( $packer, $source, $entry, $mtime );
			while ( $packer->write_piece() > 0 ) {
				continue;
			}
		}
		$packer->prepare_finish( 300 + 4096 );
		$before = $packer->state();
		$packer->finish( array( 'files.index.jsonl' => $index ), '{"embedded":true}', 1758196800 );
		$packer->close();
		unset( $packer );
		$packer = $run( $before );
		$this->assertFalse( $packer->has_open_volume(), 'adopted under the single-volume name' );
		$packer->finish( array( 'files.index.jsonl' => $index ), '{"embedded":true}', 1758196800 );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$this->assertSame( $expected, hash_file( 'sha256', $packer->sealed_paths()[0] ), 'byte-identical' );
		$this->assertCount( 1, glob( $this->out . '/*' ) ?: array(), 'no stray files' );

		// A sealed volume with a foreign extra entry is not adopted.
		$this->rm( $this->out );
		mkdir( $this->out );
		$packer = $run( array() );
		$this->add( $packer, $files[0][0], 'files/a.bin', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$before = $packer->state();
		$this->add( $packer, $files[1][0], 'files/not-a-summary.txt', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$packer->seal_volume();
		$packer->close();
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'The open volume is missing.' );
		$run( $before );
	}

	public function test_entry_names_must_be_utf8_and_volumes_are_sealed_at_the_entry_limit(): void {
		$source = $this->source( 'a.bin', 10, 1 );
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		$packer->open_volume();
		try {
			$packer->add_entry( $source, "files/latin1-\xE4.txt", 1758196800 );
			$this->fail( 'a Latin-1 name was accepted' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'not valid UTF-8', $e->getMessage() );
		}
		$this->assertFalse( $packer->has_open_entry(), 'refused before anything was written' );
		$this->assertSame( 0, $packer->state()['volume']['bytes'] );
		$this->assertLessThan( ZipReader::MAX_ENTRIES / 10, Packer::MAX_VOLUME_ENTRIES, 'the writer seals far below what the reader accepts' );
	}

	public function test_the_platform_volume_bound_seals_before_an_entry_would_cross_it(): void {
		$files = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$files[] = array( $this->source( "f$i.bin", 400000, $i + 1 ), "files/f$i.bin", 1758196800 );
		}
		// Every entry fits on its own; two would exceed the (lowered) platform bound.
		$packer = $this->pack( $files, $this->options( array( 'volume_bytes' => 10485760, 'max_volume_bytes' => 700000 ) ) );
		$paths  = $packer->sealed_paths();
		$this->assertCount( 3, $paths, 'one entry per volume although the seal threshold was never reached' );
		foreach ( $paths as $path ) {
			$this->assertLessThan( 700000, filesize( $path ) );
		}
		$this->assertSame( PHP_INT_SIZE >= 8 ? 4398046511104 : 2147483647 - 1048576, Packer::max_volume_bytes() );
	}

	public function test_a_volume_shorter_than_its_committed_length_is_refused_not_padded(): void {
		$source = $this->source( 'a.bin', 300000, 1 );
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		$this->add( $packer, $source, 'files/a.bin', 1758196800 );
		$packer->write_piece( 100000 );
		$packer->write_piece( 100000 );
		$state = $packer->state();
		$packer->close();
		// The file lost the last 50000 bytes the state says were committed (a changed work directory, or an OS
		// that dropped acknowledged writes): nothing can say what those bytes were, so nothing is padded.
		$partial = glob( $this->out . '/*.partial' )[0];
		$h       = fopen( $partial, 'r+b' );
		ftruncate( $h, filesize( $partial ) - 50000 );
		fclose( $h );
		clearstatcache( true, $partial );
		$before = filesize( $partial );
		try {
			Packer::open( $this->out, 'site', $state, $this->options() );
			$this->fail();
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'shorter than its recorded committed length', $e->getMessage() );
		}
		clearstatcache( true, $partial );
		$this->assertSame( $before, filesize( $partial ), 'the volume was not lengthened' );
	}

	public function test_an_aborted_entry_leaves_its_bytes_until_the_next_open_cuts_them_and_a_shrunken_source_is_reported(): void {
		$source = $this->source( 'a.bin', 300000, 1 );
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		$this->add( $packer, $source, 'files/a.bin', 1758196800 );
		$packer->write_piece( 100000 );
		$partial = glob( $this->out . '/*.partial' )[0];
		clearstatcache( true, $partial );
		$long = filesize( $partial );
		$packer->abort_entry();
		$this->assertFalse( $packer->has_open_entry() );
		$state = $packer->state();
		$packer->close();
		clearstatcache( true, $partial );
		$this->assertSame( $long, filesize( $partial ), 'the file is not cut before the state is persisted' );
		$this->assertLessThan( $long, $state['volume']['bytes'], 'the state points back at the entry header' );
		$packer = Packer::open( $this->out, 'site', $state, $this->options() );
		clearstatcache( true, $partial );
		$this->assertSame( $state['volume']['bytes'], filesize( $partial ), 'resume cuts the volume back to the committed length' );
		// The source shrinks under an open entry: a distinct exception, so the caller can start the entry over.
		$this->add( $packer, $source, 'files/a.bin', 1758196800 );
		$packer->write_piece( 100000 );
		$h = fopen( $source, 'r+b' );
		ftruncate( $h, 150000 );
		fclose( $h );
		try {
			while ( $packer->write_piece( 100000 ) > 0 ) {
				continue;
			}
			$this->fail();
		} catch ( SourceChanged $e ) {
			$this->assertStringContainsString( 'changed while it was being archived', $e->getMessage() );
		}
	}

	public function test_zip64_records_are_written_when_the_threshold_says_so(): void {
		$files  = array(
			array( $this->source( 'a.bin', 300000, 1 ), 'files/a.bin', 1758196800 ),
			array( $this->source( 'b.bin', 300000, 2 ), 'files/b.bin', 1758196800 ),
		);
		$packer = $this->pack( $files, $this->options( array( 'zip64_threshold' => 200000 ) ) );
		$path   = $packer->sealed_paths()[0];
		$this->assertTrue( $this->unzip_ok( $path ), 'unzip -t accepts the zip64 structures' );
		$reader = ZipReader::open( $path );
		$this->assertSame( 300000, $reader->find( 'files/b.bin' )['usize'], 'sizes come from the zip64 extra field' );
		$out = $this->root . '/x';
		mkdir( $out );
		$reader->extract( $reader->find( 'files/b.bin' ), $out );
		$this->assertSame( hash_file( 'sha256', $files[1][0] ), hash_file( 'sha256', $out . '/files/b.bin' ) );
		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new \ZipArchive();
			$this->assertTrue( $zip->open( $path ) );
			$this->assertSame( 300000, $zip->statName( 'files/a.bin' )['size'] );
			$zip->close();
		}
	}

	public function test_summaries_that_do_not_fit_get_their_own_last_volume(): void {
		$files  = array( array( $this->source( 'a.bin', 1000000, 1 ), 'files/a.bin', 1758196800 ) );
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		foreach ( $files as list( $source, $entry, $mtime ) ) {
			$this->add( $packer, $source, $entry, $mtime );
			while ( $packer->write_piece() > 0 ) {
				continue;
			}
		}
		$index = $this->source( 'files.index.jsonl', 200000 );
		$this->assertTrue( $packer->prepare_finish( 200000 + 4096 ), 'the summaries do not fit next to the data: the data volume is sealed first' );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$this->assertCount( 1, $packer->volume_entries(), 'the embedded copy lists the data volume: every volume but the one holding it' );
		$this->ready( $packer );
		$packer->finish( array( 'files.index.jsonl' => $index ), '{"embedded":true}', 1758196800 );
		$paths = $packer->sealed_paths();
		$this->assertCount( 2, $paths, 'the summaries did not fit next to the data: a volume of their own' );
		$this->assertSame( array( 'files.index.jsonl', 'manifest.json' ), array_column( ZipReader::open( $paths[1] )->entries(), 'name' ) );
	}

	public function test_disk_space_and_entry_limits(): void {
		$source = $this->source( 'a.bin', 300000, 1 );
		$packer = Packer::open( $this->out, 'site', array(), $this->options( array( 'disk_free' => static function (): int {
			return 1000;
		} ) ) );
		$caught = null;
		try {
			$this->add( $packer, $source, 'files/a.bin', 1758196800 );
		} catch ( InsufficientSpace $e ) {
			$caught = $e;
		}
		$this->assertInstanceOf( \WPCheckpoint\Jobs\TransientFailure::class, $caught, 'a full disk is a transient failure the runner retries with back-off' );

		$packer = Packer::open( $this->out, 'site2', array(), $this->options( array( 'disk_free' => static function () {
			return false; // Unknown: does not block.
		} ) ) );
		$this->add( $packer, $source, 'files/a.bin', 1758196800 );
		$this->assertGreaterThan( 0, $packer->write_piece( 1000 ) );
		$this->assertTrue( $packer->has_open_entry() );
		$message = '';
		try {
			$this->add( $packer, $source, 'files/b.bin', 1758196800 );
		} catch ( \RuntimeException $e ) {
			$message = $e->getMessage();
		}
		$this->assertStringContainsString( 'in progress', $message, 'an entry is still open' );
		$packer->abort_entry();
		$this->assertFalse( $packer->has_open_entry() );
		$message = '';
		try {
			$this->add( $packer, $source, '../evil', 1758196800 );
		} catch ( \RuntimeException $e ) {
			$message = $e->getMessage();
		}
		$this->assertStringContainsString( 'Invalid entry path', $message, 'entry paths are validated' );
		$this->assertSame( PHP_INT_SIZE >= 8 ? 4398046511104 : 2147483647, Packer::max_entry_bytes() );
		$this->assertSame( array( 'bytes' => 2147483647, 'limited_by' => 'int_size' ), Packer::max_file_bytes( 16777216, 4 ), 'on 32-bit PHP the container limit is the lower one' );
		$this->assertSame( array( 'bytes' => IndexLine::max_indexable_bytes( 16777216 ), 'limited_by' => 'index' ), Packer::max_file_bytes( 16777216, 8 ), 'on 64-bit PHP the index line is the lower one' );
		$this->assertSame( 4398046511104, Packer::max_file_bytes( 1073741824, 8 )['bytes'], 'with 1 GiB chunks the container limit is the lower one again' );
		$this->assertSame( Packer::VOLUME_BYTES + Packer::SPACE_MARGIN_BYTES, Packer::required_free_bytes() );
	}

	/**
	 * The acceptance case: 2 GiB of data packed within the step's 32 MB above what the process holds (well
	 * inside a 128 MB host).
	 * Sources are sparse (zeros) so only the archive costs disk; the stored
	 * entries are copied byte for byte, so the archive is real.
	 *
	 * @group slow
	 */
	public function test_two_gigabytes_are_packed_within_the_step_memory_budget(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'Sparse sources are not guaranteed on the Windows runner.' );
		}
		$files = array();
		foreach ( array( 700, 700, 748 ) as $i => $mb ) {
			$path = $this->src . "/big$i.bin";
			$h    = fopen( $path, 'wb' );
			fwrite( $h, "start$i" );
			ftruncate( $h, $mb * 1048576 );
			fclose( $h );
			$files[] = array( $path, "files/big$i.bin", 1758196800 );
		}
		$packer = MemoryBudget::within(
			32 * 1048576,
			function () use ( $files ): Packer {
				$packer = Packer::open( $this->out, 'big', array(), array( 'disk_free' => static function () {
					return false;
				} ) );
				foreach ( $files as list( $source, $entry, $mtime ) ) {
					$this->add( $packer, $source, $entry, $mtime );
					while ( $packer->write_piece() > 0 ) {
						continue;
					}
				}
				$packer->prepare_finish( 4096 );
				$this->ready( $packer );
				$packer->finish( array(), '{"embedded":true}', 1758196800 );
				while ( $packer->hash_next_block() ) {
					continue;
				}
				$packer->close();
				return $packer;
			}
		);
		$paths = $packer->sealed_paths();
		// 700 + 700 MB reach the 1 GiB threshold, so the first volume holds both (it exceeds the threshold
		// by its last entry, an entry never spans volumes) and the second holds the rest.
		$this->assertCount( 2, $paths );
		$this->assertGreaterThan( 1073741824, filesize( $paths[0] ), 'the seal threshold is not a size guarantee' );
		$total = 0;
		foreach ( $paths as $path ) {
			$total += filesize( $path );
			$this->assertTrue( $this->unzip_ok( $path ), basename( $path ) );
		}
		$this->assertGreaterThan( 2 * 1073741824, $total );
		$entries = $packer->volume_entries();
		$this->assertCount( ChunkHasher::chunk_count( (int) filesize( $paths[0] ), 268435456 ), $entries[0]['chunks'], '256 MiB container chunks' );
		$this->assertSame( ChunkHasher::content_hash( $paths[0], 268435456 )['sha256'], $entries[0]['sha256'] );
	}

	public function test_a_changed_source_is_refused(): void {
		$source = $this->source( 'a.bin', 300000, 1 );
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		$this->add( $packer, $source, 'files/a.bin', 1758196800 );
		$packer->write_piece( 100000 );
		$state = $packer->state();
		$packer->close();
		file_put_contents( $source, 'grown', FILE_APPEND );
		$packer = Packer::open( $this->out, 'site', $state, $this->options() );
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'changed while it was being archived' );
		$packer->write_piece( 100000 );
	}

	/**
	 * The entry is held to the file the caller checked (its device and inode): another file at the path when the
	 * entry is begun is refused before a byte is written; the control, the checked file's own identity, begins it.
	 */
	public function test_an_entry_is_begun_only_for_the_file_the_caller_checked(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'No inode on Windows: the check cannot tell two files apart there (a known limit).' );
		}
		$source  = $this->source( 'a.bin', 5000, 1 );
		$other   = $this->source( 'b.bin', 5000, 2 );
		$checked = stat( $other );
		$packer  = Packer::open( $this->out, 'site', array(), $this->options() );
		$packer->open_volume( 5000 );
		$before = $packer->state();
		try {
			$packer->add_entry(
				$source,
				'files/a.bin',
				1758196800,
				array(
					'dev' => (int) $checked['dev'],
					'ino' => (int) $checked['ino'],
				)
			);
			$this->fail( 'begun for another file than the one checked' );
		} catch ( SourceMoved $e ) {
			$this->assertStringContainsString( 'not the file that was checked', $e->getMessage() );
		}
		$this->assertFalse( $packer->has_open_entry() );
		$this->assertSame( $before, $packer->state(), 'nothing written, nothing recorded' );
		// The control: its own identity.
		$own = stat( $source );
		$packer->add_entry(
			$source,
			'files/a.bin',
			1758196800,
			array(
				'dev' => (int) $own['dev'],
				'ino' => (int) $own['ino'],
			)
		);
		$this->assertTrue( $packer->has_open_entry() );
		$this->assertGreaterThan( 0, $packer->write_piece( 5000 ) );
	}

	/**
	 * Every open of the source is checked by its handle (fstat()): a file renamed over the path after the entry was
	 * begun (same size: the size check passes) is not read; the handle is closed and SourceMoved thrown, on the first
	 * open and on the open of a later tick's packer. The control: the same steps without the rename read the file.
	 */
	public function test_a_file_renamed_over_the_source_is_not_read_through_the_handle_opened_on_it(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'No inode on Windows, and a file open for reading cannot be renamed over there.' );
		}
		foreach ( array( 'before the first open', 'before a later tick opens it again' ) as $when ) {
			$source = $this->source( 'a.bin', 300000, 1 );
			$packer = Packer::open( $this->out, 'site', array(), $this->options() );
			$this->add( $packer, $source, 'files/a.bin', 1758196800 );
			if ( 'before a later tick opens it again' === $when ) {
				$this->assertGreaterThan( 0, $packer->write_piece( 100000 ) );
				$state = $packer->state();
				$packer->close();
				$packer = Packer::open( $this->out, 'site', $state, $this->options() );
			}
			$read = $packer->state()['volume']['bytes'];
			$copy = $this->src . '/a.new';
			file_put_contents( $copy, str_repeat( 'N', 300000 ) );
			$this->assertTrue( rename( $copy, $source ) );
			try {
				$packer->write_piece( 100000 );
				$this->fail( 'read through another file: ' . $when );
			} catch ( SourceMoved $e ) {
				$this->assertStringContainsString( 'not the file the entry was begun with', $e->getMessage() );
			}
			$this->assertSame( $read, $packer->state()['volume']['bytes'], 'nothing of it was written: ' . $when );
			$packer->abort_entry();
			$packer->close();
			$this->rm( $this->out );
			mkdir( $this->out, 0700 );
		}
		// The control: the same entry, no rename, is read.
		$source = $this->source( 'a.bin', 300000, 3 );
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		$this->add( $packer, $source, 'files/a.bin', 1758196800 );
		$this->assertGreaterThan( 0, $packer->write_piece( 100000 ) );
		$state = $packer->state();
		$packer->close();
		$packer = Packer::open( $this->out, 'site', $state, $this->options() );
		$this->assertGreaterThan( 0, $packer->write_piece( 100000 ) );
	}

	public function test_a_crash_between_the_prepare_seal_and_its_checkpoint_is_replayed(): void {
		$files     = array( array( $this->source( 'a.bin', 1000000, 1 ), 'files/a.bin', 1758196800 ) );
		$index     = $this->source( 'files.index.jsonl', 200000 );
		$reference = $this->pack_two( $files, $index );
		$this->rm( $this->out );
		mkdir( $this->out );

		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', array(), $this->options() );
		$this->add( $packer, $files[0][0], 'files/a.bin', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$before = $packer->state(); // The last checkpoint: volume 1 open.
		$this->assertTrue( $packer->prepare_finish( 200000 + 4096 ) ); // Sealed and renamed ...
		$packer->close();                                                // ... and the tick died before the checkpoint.
		unset( $packer );

		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', $before, $this->options() );
		$this->assertFalse( $packer->has_open_volume(), 'the sealed data volume was adopted from the stale state' );
		$this->assertFalse( $packer->prepare_finish( 200000 + 4096 ), 'nothing left to seal' );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$this->assertCount( 1, $packer->volume_entries() );
		$this->ready( $packer );
		$packer->finish( array( 'files.index.jsonl' => $index ), '{"embedded":true}', 1758196800 );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$this->assertSame( $reference, $this->hashes_of( $packer ), 'byte for byte the uninterrupted run' );
	}

	public function test_a_crash_after_finish_created_the_summary_volume_is_replayed_not_refused(): void {
		$files     = array( array( $this->source( 'a.bin', 1000000, 1 ), 'files/a.bin', 1758196800 ) );
		$index     = $this->source( 'files.index.jsonl', 200000 );
		$reference = $this->pack_two( $files, $index );
		$this->rm( $this->out );
		mkdir( $this->out );

		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', array(), $this->options() );
		$this->add( $packer, $files[0][0], 'files/a.bin', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$this->assertTrue( $packer->prepare_finish( 200000 + 4096 ) );
		$before = $packer->state(); // The checkpoint after prepare_finish(): no volume open, one sealed.
		$this->ready( $packer );
		$packer->finish( array( 'files.index.jsonl' => $index ), '{"embedded":true}', 1758196800 ); // Volume 2 created, sealed ...
		$packer->close();                                                                              // ... and the tick died before the checkpoint.
		unset( $packer );
		$this->assertFileExists( $this->out . '/site-20260918-100000-a1b2.part002.wpcheckpoint.zip' );

		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', $before, $this->options() );
		$packer->finish( array( 'files.index.jsonl' => $index ), '{"embedded":true}', 1758196800 );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$this->assertSame( $reference, $this->hashes_of( $packer ), 'the summary volume on disk was adopted, not refused as a foreign file' );
		$this->assertCount( 2, glob( $this->out . '/*' ) ?: array(), 'no stray files' );

		// A leftover .partial of the summary volume (created, no checkpoint) is replaced, not refused.
		$this->rm( $this->out );
		mkdir( $this->out );
		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', array(), $this->options() );
		$this->add( $packer, $files[0][0], 'files/a.bin', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$packer->prepare_finish( 200000 + 4096 );
		$before = $packer->state();
		$packer->close();
		file_put_contents( $this->out . '/site-20260918-100000-a1b2.part002.wpcheckpoint.zip.partial', 'half a header' );
		file_put_contents( $this->out . '/site-20260918-100000-a1b2.part002.wpcheckpoint.zip.cdr', '' );
		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', $before, $this->options() );
		$this->ready( $packer );
		$packer->finish( array( 'files.index.jsonl' => $index ), '{"embedded":true}', 1758196800 );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$this->assertSame( $reference, $this->hashes_of( $packer ) );
	}

	public function test_finish_without_prepare_is_refused(): void {
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		$this->add( $packer, $this->source( 'a.bin', 1000, 1 ), 'files/a.bin', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'prepare_finish()' );
		$packer->finish( array(), '{"embedded":true}', 1758196800 );
	}

	public function test_a_missing_or_unreadable_source_is_reported_as_gone_not_as_changed(): void {
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		try {
			$this->add( $packer, $this->out . '/nope.bin', 'files/nope.bin', 1758196800 );
			$this->fail( 'a missing source must be refused' );
		} catch ( SourceGone $e ) {
			$this->assertFalse( $packer->has_open_entry(), 'nothing was written' );
		}
		$source = $this->source( 'gone.bin', 300000, 4 );
		$this->add( $packer, $source, 'files/gone.bin', 1758196800 );
		$packer->write_piece( 65536 );
		$state = $packer->state();
		$packer->close(); // The tick ends with the entry open; the file is deleted before the next one.
		unlink( $source );
		$packer = Packer::open( $this->out, 'site', $state, $this->options() );
		try {
			$packer->write_piece( 65536 );
			$this->fail( 'a source deleted mid-entry must be refused' );
		} catch ( SourceGone $e ) {
			$this->assertTrue( $packer->has_open_entry(), 'the entry is left for the caller to abort' );
		}
		$packer->abort_entry();
		$this->assertFalse( $packer->has_open_entry() );
	}

	public function test_sealing_right_after_an_abort_cuts_the_aborted_bytes(): void {
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		$this->add( $packer, $this->source( 'keep.bin', 100000, 1 ), 'files/keep.bin', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$this->add( $packer, $this->source( 'drop.bin', 300000, 2 ), 'files/drop.bin', 1758196800 );
		$packer->write_piece( 65536 );
		$packer->abort_entry();
		$sealed = $packer->seal_volume();
		$packer->close();
		$this->assertSame( $sealed['bytes'], filesize( $this->out . '/' . $sealed['path'] ), 'nothing after the end record' );
		$this->assertSame( array( 'files/keep.bin' ), array_column( ZipReader::open( $this->out . '/' . $sealed['path'] )->entries(), 'name' ) );
		$this->assertTrue( $this->unzip_ok( $this->out . '/' . $sealed['path'] ) );
	}

	/**
	 * A reference two-volume archive (data, then summaries) as sha256 by volume name.
	 *
	 * @return array<string, string>
	 */
	private function pack_two( array $files, string $index ): array {
		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', array(), $this->options() );
		foreach ( $files as list( $source, $entry, $mtime ) ) {
			$this->add( $packer, $source, $entry, $mtime );
			while ( $packer->write_piece() > 0 ) {
				continue;
			}
		}
		$this->assertTrue( $packer->prepare_finish( 200000 + 4096 ) );
		$this->ready( $packer );
		$packer->finish( array( 'files.index.jsonl' => $index ), '{"embedded":true}', 1758196800 );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$packer->close();
		$this->assertCount( 2, $packer->sealed_paths() );
		return $this->hashes_of( $packer );
	}

	/**
	 * @return array<string, string>
	 */
	private function hashes_of( Packer $packer ): array {
		$out = array();
		foreach ( $packer->sealed_paths() as $path ) {
			$out[ basename( $path ) ] = hash_file( 'sha256', $path );
		}
		return $out;
	}

	public function test_a_crash_after_the_single_volume_rename_with_no_volume_open_is_finished_not_duplicated(): void {
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		$this->add( $packer, $this->source( 'a.bin', 1000, 1 ), 'files/a.bin', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$packer->prepare_finish( 4096 );
		$this->ready( $packer );
		$packer->finish( array(), '{"embedded":true}', 1758196800 );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$expected = hash_file( 'sha256', $packer->sealed_paths()[0] );
		// The state as if persisted right after the seal and before the single-volume rename was recorded.
		$state                      = $packer->state();
		$state['finished']          = false;
		$state['sealed'][0]['path'] = 'site.part001.wpcheckpoint.zip';
		$packer->close();
		$packer = Packer::open( $this->out, 'site', $state, $this->options() );
		$this->assertTrue( $packer->already_finished(), 'the lone volume is found under the single name' );
		$packer->finish( array(), '{"embedded":true}', 1758196800 );
		$this->assertSame( array( 'site.wpcheckpoint.zip' ), array_map( 'basename', $packer->sealed_paths() ) );
		$this->assertSame( $expected, hash_file( 'sha256', $packer->sealed_paths()[0] ) );
		$this->assertCount( 1, glob( $this->out . '/*' ) ?: array(), 'no second volume was made for the summaries' );
	}

	public function test_another_process_writing_the_same_volume_is_named_not_reported_as_damage(): void {
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		$this->add( $packer, $this->source( 'a.bin', 100000, 1 ), 'files/a.bin', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$state = $packer->state(); // The last checkpoint of the run that will outlive its lease.
		$this->add( $packer, $this->source( 'b.bin', 300000, 2 ), 'files/b.bin', 1758196800 );
		$packer->write_piece( 65536 );
		// The new holder takes over from the checkpoint: cuts the volume back and writes on.
		$next = Packer::open( $this->out, 'site', $state, $this->options() );
		$this->add( $next, $this->source( 'b.bin', 300000, 2 ), 'files/b.bin', 1758196800 );
		$next->write_piece( 65536 );
		$next->write_piece( 65536 ); // Further than the old run got: the same bytes up to there, then more.
		// The old run wakes up: the file is longer than it left it, so it stops. (Had the new holder got exactly as
		// far, the old run's next write would put the same bytes at the same place, which is harmless.)
		try {
			$packer->write_piece( 65536 );
			$this->fail( 'the old run must notice the file is not as it left it' );
		} catch ( ConcurrentWriter $e ) {
			$this->assertStringContainsString( 'Another process is writing the same work directory', $e->getMessage() );
		}
		// Had it written on, the new holder notices the longer file before its next write.
		$h = fopen( $this->out . '/site.part001.wpcheckpoint.zip.partial', 'ab' );
		fwrite( $h, str_repeat( 'x', 1000 ) );
		fclose( $h );
		try {
			$next->write_piece( 65536 );
			$this->fail( 'the new holder must notice bytes it did not write' );
		} catch ( ConcurrentWriter $e ) {
			$this->assertStringContainsString( 'this run stops without touching the volume', $e->getMessage() );
		}
	}

	public function test_the_lease_is_confirmed_right_before_a_volume_file_is_created_or_renamed(): void {
		$calls   = 0;
		$refuse  = false;
		$options = $this->options(
			array(
				'confirm' => function () use ( &$calls, &$refuse ): void {
					++$calls;
					if ( $refuse ) {
						throw new \RuntimeException( 'lease lost (test)' );
					}
				},
			)
		);
		$packer  = Packer::open( $this->out, 'site', array(), $options );
		$packer->open_volume();
		$this->assertSame( 1, $calls, 'before the volume file was created' );
		$this->add( $packer, $this->source( 'a.bin', 1000, 1 ), 'files/a.bin', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$refuse = true;
		try {
			$packer->seal_volume();
			$this->fail( 'the seal must stop at the confirmation' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'lease lost (test)', $e->getMessage() );
		}
		$this->assertSame( 2, $calls );
		$this->assertFileExists( $this->out . '/site.part001.wpcheckpoint.zip.partial', 'not renamed' );
		$this->assertFileDoesNotExist( $this->out . '/site.part001.wpcheckpoint.zip' );
		$packer->close();
		$fresh = Packer::open( $this->out, 'other', array(), $options );
		try {
			$fresh->open_volume();
			$this->fail( 'a new volume must stop at the confirmation' );
		} catch ( \RuntimeException $e ) {
			$this->assertFileDoesNotExist( $this->out . '/other.part001.wpcheckpoint.zip.partial', 'not created' );
		}
	}

	public function test_the_single_volume_rename_is_confirmed_right_before_it_happens(): void {
		$calls   = 0;
		$refuse  = false;
		$options = $this->options(
			array(
				'confirm' => function () use ( &$calls, &$refuse ): void {
					++$calls;
					if ( $refuse && 3 === $calls ) {
						throw new \RuntimeException( 'lease lost at the rename (test)' );
					}
				},
			)
		);
		$packer  = Packer::open( $this->out, 'site', array(), $options );
		$this->add( $packer, $this->source( 'a.bin', 1000, 1 ), 'files/a.bin', 1758196800 ); // Confirm 1: the volume file.
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$packer->prepare_finish( 4096 );
		$refuse = true;
		try {
			$packer->finish( array(), '{"embedded":true}', 1758196800 ); // Confirm 2: the seal; confirm 3: the single name.
			$this->fail( 'the single-volume rename must stop at the confirmation' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'lease lost at the rename (test)', $e->getMessage() );
		}
		$this->assertSame( 3, $calls );
		$this->assertFileExists( $this->out . '/site.part001.wpcheckpoint.zip', 'sealed under its volume name' );
		$this->assertFileDoesNotExist( $this->out . '/site.wpcheckpoint.zip', 'not renamed to the single name' );
	}

	public function test_summaries_larger_than_a_whole_volume_stay_together_in_the_last_volume(): void {
		// The trigger is the summaries' total against the volume size, whatever the data volume held: here the
		// data volume is sealed by prepare_finish() and the indexes alone are more than two volumes' worth.
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		$this->add( $packer, $this->source( 'a.bin', 600000, 1 ), 'files/a.bin', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$files    = $this->source( 'files.index.jsonl', 2500000, 2 );
		$database = $this->source( 'database.index.jsonl', 900000, 3 );
		$this->assertTrue( $packer->prepare_finish( 3400000 + 4096 ) );
		$this->ready( $packer );
		$packer->finish( array( 'database.index.jsonl' => $database, 'files.index.jsonl' => $files ), '{"embedded":true}', 1758196800 );
		while ( $packer->hash_next_block() ) {
			continue;
		}
		$packer->close();
		$paths = $packer->sealed_paths();
		$this->assertCount( 2, $paths, 'the summaries were not split' );
		$this->assertSame( array( 'database.index.jsonl', 'files.index.jsonl', 'manifest.json' ), array_column( ZipReader::open( $paths[1] )->entries(), 'name' ) );
		$this->assertGreaterThan( 1048576 * 3, filesize( $paths[1] ), 'the last volume passes the volume size by its summaries' );
		$this->assertTrue( $this->unzip_ok( $paths[1] ) );
	}

	public function test_an_empty_open_volume_takes_summaries_larger_than_a_volume(): void {
		// The narrow case first registered: the pack step opened a volume and every remaining file was skipped.
		$packer = Packer::open( $this->out, 'site', array(), $this->options() );
		$packer->open_volume();
		$this->assertFalse( $packer->prepare_finish( 2500000 ), 'an empty volume is not sealed' );
		$packer->finish( array( 'database.index.jsonl' => $this->source( 'database.index.jsonl', 1500000, 4 ), 'files.index.jsonl' => $this->source( 'files.index.jsonl', 1000000, 5 ) ), '{"embedded":true}', 1758196800 );
		$packer->close();
		$this->assertSame( array( 'database.index.jsonl', 'files.index.jsonl', 'manifest.json' ), array_column( ZipReader::open( $packer->sealed_paths()[0] )->entries(), 'name' ) );
	}

	public function test_summaries_past_the_platform_bound_fail_with_the_reason_not_a_seal_request(): void {
		$packer = Packer::open( $this->out, 'site', array(), $this->options( array( 'max_volume_bytes' => 1000000 ) ) );
		$packer->open_volume();
		$packer->prepare_finish( 4096 );
		try {
			$packer->finish( array( 'database.index.jsonl' => $this->source( 'database.index.jsonl', 600000, 6 ), 'files.index.jsonl' => $this->source( 'files.index.jsonl', 600000, 7 ) ), '{"embedded":true}', 1758196800 );
			$this->fail( 'the second index does not fit the platform bound' );
		} catch ( SealRequired $e ) {
			$this->fail( 'a seal would split the summaries: ' . $e->getMessage() );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'The indexes of this backup are larger than one volume can hold on this server', $e->getMessage() );
		}
	}

	public function test_a_sealed_volume_with_summaries_is_adopted_only_when_they_start_at_the_committed_length(): void {
		$packer = Packer::open( $this->out, 'site-20260918-100000-a1b2', array(), $this->options() );
		$this->add( $packer, $this->source( 'a.bin', 300000, 1 ), 'files/a.bin', 1758196800 );
		while ( $packer->write_piece() > 0 ) {
			continue;
		}
		$packer->prepare_finish( 300 + 4096 );
		$before = $packer->state(); // The checkpoint before finish().
		$packer->finish( array( 'files.index.jsonl' => $this->source( 'files.index.jsonl', 300 ) ), '{"embedded":true}', 1758196800 );
		$packer->close();
		// A state whose committed length is not where the summaries start: not ours to adopt.
		$off                       = $before;
		$off['volume']['bytes']   -= 10;
		try {
			Packer::open( $this->out, 'site-20260918-100000-a1b2', $off, $this->options() );
			$this->fail( 'the summaries do not start at the committed length' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'The open volume is missing.', $e->getMessage() );
		}
		$this->assertFalse( Packer::open( $this->out, 'site-20260918-100000-a1b2', $before, $this->options() )->has_open_volume(), 'the exact state is adopted' );
	}

	/**
	 * Add an entry the way a step does: a volume open, sealed and reopened when it has no room.
	 */
	private function add( Packer $packer, string $source, string $entry, int $mtime ): void {
		if ( ! $packer->has_open_volume() ) {
			$packer->open_volume( is_file( $source ) ? (int) filesize( $source ) : 0 );
		} elseif ( is_file( $source ) && ! $packer->has_room( (int) filesize( $source ) ) ) {
			$packer->seal_volume();
			$packer->open_volume( (int) filesize( $source ) );
		}
		$packer->add_entry( $source, $entry, $mtime );
	}

	/**
	 * A volume for the summaries when prepare_finish() sealed the last data volume.
	 */
	private function ready( Packer $packer ): void {
		if ( ! $packer->has_open_volume() ) {
			$packer->open_volume();
		}
	}
}
