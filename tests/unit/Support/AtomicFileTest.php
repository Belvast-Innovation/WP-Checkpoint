<?php

namespace WPCheckpoint\Tests\Unit\Support;

use WPCheckpoint\Restore\StagingLayout;
use WPCheckpoint\Support\AtomicFile;
use WPCheckpoint\Support\AtomicWriteFailed;
use WPCheckpoint\Tests\Fixtures\Support\MemoryStream;
use WPCheckpoint\Tests\Fixtures\ExpectedPath;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * A file written with AtomicFile is either complete under its name or not
 * there; a process that dies on the way leaves only a temporary file that
 * does not end like the final one, under a name the residue catalogue
 * knows. The irreversible steps are confirmed first.
 */
final class AtomicFileTest extends TestCase {

	const NAME = 'wp-checkpoint-probe-a1b2c3d4e5f6-7-0123456789abcdef.php';

	/** @var string */
	private $dir;

	protected function set_up(): void {
		parent::set_up();
		$this->dir = sys_get_temp_dir() . '/wpcheckpoint-atomic-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
	}

	protected function tear_down(): void {
		foreach ( (array) glob( $this->dir . '/*' ) as $file ) {
			is_dir( (string) $file ) ? rmdir( (string) $file ) : unlink( (string) $file );
		}
		rmdir( $this->dir );
	}

	/**
	 * The names in the directory.
	 *
	 * @return string[]
	 */
	private function names(): array {
		return array_values( array_diff( (array) scandir( $this->dir ), array( '.', '..' ) ) );
	}

	private static function dies_at( string $at ): array {
		return array(
			'at' => static function ( string $stage ) use ( $at ): void {
				if ( $at === $stage ) {
					throw new \RuntimeException( 'dies here' );
				}
			},
		);
	}

	public function test_a_file_is_written_whole_under_its_name_and_nothing_else_is_left(): void {
		$confirmed = 0;
		$path      = AtomicFile::write(
			$this->dir,
			self::NAME,
			"<?php\n// Nothing.\n",
			array(
				'confirm' => static function () use ( &$confirmed ): void {
					++$confirmed;
				},
			)
		);
		$this->assertSame( ExpectedPath::native( $this->dir, self::NAME ), $path );
		$this->assertSame( "<?php\n// Nothing.\n", file_get_contents( $path ) );
		$this->assertSame( array( self::NAME ), $this->names() );
		$this->assertSame( 1, $confirmed, 'confirmed once, before the rename' );
		// Over an existing file: replaced whole.
		AtomicFile::write( $this->dir, self::NAME, 'second' );
		$this->assertSame( 'second', file_get_contents( $path ) );
		$this->assertSame( array( self::NAME ), $this->names() );
	}

	public function test_a_process_that_dies_before_the_rename_leaves_a_registered_temporary_file_only(): void {
		try {
			AtomicFile::write( $this->dir, self::NAME, '<?php // x', self::dies_at( 'written' ) );
			$this->fail( 'went on' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'dies here', $e->getMessage(), 'the control: it died at that stage' );
		}
		$names = $this->names();
		$this->assertCount( 1, $names, 'the temporary file' );
		$this->assertMatchesRegularExpression( '/\.php\.[a-f0-9]{16}\.tmp\z/', $names[0] );
		$this->assertNotNull( StagingLayout::parse( $names[0] ), 'a name the residue catalogue knows' );
		$this->assertSame( array(), glob( $this->dir . '/*.php' ), 'nothing ends in .php' );
	}

	public function test_a_process_that_dies_after_the_rename_leaves_the_whole_file(): void {
		try {
			AtomicFile::write( $this->dir, self::NAME, '<?php // x', self::dies_at( 'renamed' ) );
			$this->fail( 'went on' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'dies here', $e->getMessage() );
		}
		$this->assertSame( array( self::NAME ), $this->names() );
		$this->assertSame( '<?php // x', file_get_contents( $this->dir . '/' . self::NAME ) );
	}

	public function test_a_refused_confirmation_leaves_neither_file(): void {
		file_put_contents( $this->dir . '/' . self::NAME, 'the one before' );
		try {
			AtomicFile::write(
				$this->dir,
				self::NAME,
				'new',
				array(
					'confirm' => static function (): void {
						throw new \RuntimeException( 'lease lost' );
					},
				)
			);
			$this->fail( 'went on' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'lease lost', $e->getMessage() );
		}
		$this->assertSame( array( self::NAME ), $this->names(), 'no temporary file' );
		$this->assertSame( 'the one before', file_get_contents( $this->dir . '/' . self::NAME ), 'the final file untouched' );
	}

	public function test_a_file_that_does_not_read_back_as_written_is_removed_even_when_the_lease_is_gone(): void {
		$dir       = $this->dir;
		$confirmed = 0;
		try {
			AtomicFile::write(
				$this->dir,
				self::NAME,
				'<?php // x',
				array(
					'confirm' => static function () use ( &$confirmed ): void {
						if ( ++$confirmed > 1 ) {
							throw new \RuntimeException( 'Lease lost.' ); // Only the first confirmation, before the rename, succeeds.
						}
					},
					'at'      => static function ( string $stage ) use ( $dir ): void {
						if ( 'renamed' === $stage ) {
							file_put_contents( $dir . '/' . self::NAME, '<?php // changed' ); // Something else wrote it meanwhile.
						}
					},
				)
			);
			$this->fail( 'accepted' );
		} catch ( AtomicWriteFailed $e ) {
			$this->assertSame( 'The file did not read back as written.', $e->getMessage() );
		}
		$this->assertSame( 1, $confirmed, 'before the rename only: removing a file of unknown contents asks no one' );
		$this->assertSame( array(), $this->names(), 'nothing of unknown contents is left where it may be loaded' );
	}

	public function test_a_file_another_run_renamed_onto_the_name_meanwhile_is_left(): void {
		$dir   = $this->dir;
		$final = $this->dir . '/' . self::NAME;
		// How the name comes to hold other contents after this call's rename: 'renamed' is another run's whole
		// file renamed there, 'rewritten' is this call's own file written through.
		foreach ( array( 'rewritten', 'renamed' ) as $how ) {
			try {
				AtomicFile::write(
					$this->dir,
					self::NAME,
					'<?php // mine',
					array(
						'at' => static function ( string $stage ) use ( $dir, $final, $how ): void {
							if ( 'renamed' !== $stage ) {
								return;
							}
							if ( 'rewritten' === $how ) {
								file_put_contents( $final, '<?php // changed' );
								return;
							}
							file_put_contents( $dir . '/another-run', '<?php // theirs' );
							rename( $dir . '/another-run', $final );
						},
					)
				);
				$this->fail( 'accepted: ' . $how );
			} catch ( AtomicWriteFailed $e ) {
				$this->assertSame( 'The file did not read back as written.', $e->getMessage(), $how );
			}
			if ( 'rewritten' === $how ) {
				$this->assertSame( array(), $this->names(), 'the control: the file this call put there is removed' );
				continue;
			}
			$this->assertSame( array( self::NAME ), $this->names(), 'the other run\'s file is still there, and nothing else' );
			$this->assertSame( '<?php // theirs', file_get_contents( $final ), 'as the other run wrote it' );
		}
	}

	public function test_a_file_whose_identity_cannot_be_told_is_left_when_it_does_not_read_back(): void {
		$final = $this->dir . '/' . self::NAME;
		// Which file is asked about: 'neither' (a file system that reports no inode number), 'made' (the temporary
		// file's could not be read), and the control 'both', where this call's own file, rewritten in place, goes
		// (last: each write before it renames over the file the one before left).
		foreach ( array( 'neither', 'made', 'both' ) as $told ) {
			$asked = 0;
			try {
				AtomicFile::write(
					$this->dir,
					self::NAME,
					'<?php // mine',
					array(
						'at'       => static function ( string $stage ) use ( $final ): void {
							if ( 'renamed' === $stage ) {
								file_put_contents( $final, '<?php // changed' );
							}
						},
						'identity' => static function ( string $path ) use ( $told, $final, &$asked ) {
							++$asked;
							if ( 'neither' === $told || ( 'made' === $told && $path !== $final ) ) {
								return null;
							}
							return AtomicFile::identity( $path );
						},
					)
				);
				$this->fail( 'accepted: ' . $told );
			} catch ( AtomicWriteFailed $e ) {
				$this->assertSame( 'The file did not read back as written.', $e->getMessage(), $told );
			}
			$this->assertGreaterThan( 0, $asked, 'the control: the identity was asked for: ' . $told );
			if ( 'both' === $told ) {
				$this->assertSame( array(), $this->names(), 'the control: told on both sides, the file this call put there is removed' );
				continue;
			}
			$this->assertSame( array( self::NAME ), $this->names(), 'left: ' . $told );
			$this->assertSame( '<?php // changed', file_get_contents( $final ), $told );
		}
	}

	public function test_a_file_that_cannot_be_moved_into_place_leaves_no_temporary_file(): void {
		mkdir( $this->dir . '/' . self::NAME ); // A directory in the way.
		try {
			AtomicFile::write( $this->dir, self::NAME, 'x' );
			$this->fail( 'written' );
		} catch ( AtomicWriteFailed $e ) {
			$this->assertSame( 'The file could not be moved into place.', $e->getMessage() );
		}
		$this->assertSame( array( self::NAME ), $this->names(), 'only the directory' );
	}

	public function test_a_file_that_cannot_be_created_throws_and_leaves_nothing(): void {
		try {
			AtomicFile::write( $this->dir . '/missing', self::NAME, 'x' );
			$this->fail( 'written' );
		} catch ( AtomicWriteFailed $e ) {
			$this->assertSame( 'The file could not be created.', $e->getMessage() );
			$this->assertStringNotContainsString( $this->dir, $e->getMessage(), 'no path' );
		}
		$this->assertSame( array(), $this->names() );
	}

	public function test_only_names_of_the_catalogue_and_small_contents_are_written(): void {
		// The last two are registered names whose temporary name is not: a process dying before the rename would
		// leave a file the reaper never recognises.
		foreach ( array( '', 'probe.php', 'a/' . self::NAME, "a\0b", 'wp-checkpoint-stage-a1b2c3d4e5f6-7-' . str_repeat( 'ab', 16 ), self::NAME . '.0123456789abcdef.tmp' ) as $name ) {
			try {
				AtomicFile::write( $this->dir, $name, 'x' );
				$this->fail( 'written: ' . $name );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertSame( 'Not a file name this plugin writes.', $e->getMessage() );
			}
		}
		try {
			AtomicFile::write( $this->dir, self::NAME, str_repeat( 'x', AtomicFile::MAX_BYTES + 1 ) );
			$this->fail( 'written' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertSame( 'Too large to write this way.', $e->getMessage() );
		}
		$this->assertSame( array(), $this->names() );
		AtomicFile::write( $this->dir, self::NAME, str_repeat( 'x', AtomicFile::MAX_BYTES ) );
		$this->assertSame( AtomicFile::MAX_BYTES, filesize( $this->dir . '/' . self::NAME ), 'the control: the largest is written' );
	}

	public function test_the_temporary_file_is_synced_before_the_rename(): void {
		$synced = array();
		$dir    = $this->dir;
		AtomicFile::write(
			$this->dir,
			self::NAME,
			'x',
			array(
				'sync' => static function ( $handle ) use ( &$synced, $dir ): bool {
					$synced[] = array(
						basename( (string) stream_get_meta_data( $handle )['uri'] ),
						file_exists( $dir . '/' . self::NAME ),
					);
					return true;
				},
			)
		);
		$this->assertCount( 1, $synced, 'once' );
		$this->assertStringStartsWith( self::NAME . '.', $synced[0][0], 'the temporary file' );
		$this->assertStringEndsWith( '.tmp', $synced[0][0] );
		$this->assertFalse( $synced[0][1], 'before the final name exists' );

		try {
			AtomicFile::write(
				$this->dir,
				self::NAME,
				'y',
				array(
					'sync' => static function (): bool {
						return false;
					},
				)
			);
			$this->fail( 'written' );
		} catch ( AtomicWriteFailed $e ) {
			$this->assertSame( 'The file could not be synced to disk.', $e->getMessage() );
		}
		$this->assertSame( array( self::NAME ), $this->names(), 'a failed sync leaves no temporary file, and the file written before stays' );
	}

	public function test_fsync_is_called_where_php_has_it_and_its_absence_is_the_known_limit(): void {
		$this->assertSame( function_exists( 'fsync' ), null !== AtomicFile::sync(), 'the default is fsync() exactly where it exists' );
		MemoryStream::register();
		$dir = MemoryStream::SCHEME . '://dir';
		// The control: with no sync, the in-memory file system takes the whole write.
		AtomicFile::write( $dir, self::NAME, 'x', array( 'sync' => null ) );
		$this->assertSame( 'x', MemoryStream::$files[ $dir . DIRECTORY_SEPARATOR . self::NAME ] ?? null );
		MemoryStream::$files = array();
		if ( ! function_exists( 'fsync' ) ) {
			// PHP 7.4 and 8.0: nothing to call; the write goes through unsynced (the documented limit).
			AtomicFile::write( $dir, self::NAME, 'x' );
			$this->assertSame( 'x', MemoryStream::$files[ $dir . DIRECTORY_SEPARATOR . self::NAME ] ?? null );
			return;
		}
		// PHP 8.1 and later: the default calls fsync(), which cannot sync this stream, so the write stops there.
		try {
			AtomicFile::write( $dir, self::NAME, 'x' );
			$this->fail( 'fsync() was not called' );
		} catch ( AtomicWriteFailed $e ) {
			$this->assertSame( 'The file could not be synced to disk.', $e->getMessage() );
		}
		$this->assertSame( array(), MemoryStream::$files, 'nothing left' );
		$this->assertTrue( call_user_func( AtomicFile::sync(), fopen( $this->dir . '/plain', 'wb' ) ), 'a plain file syncs' );
		unlink( $this->dir . '/plain' );
	}

	/**
	 * @requires OS Linux|Darwin
	 */
	public function test_a_staging_roots_protection_files_are_written_there_only_and_replace_a_link(): void {
		$root = $this->dir . '/wp-checkpoint-stage-a1b2c3d4e5f6-7-' . str_repeat( 'ab', 16 );
		mkdir( $root );
		$outside = $this->dir . '/outside.txt';
		file_put_contents( $outside, 'keep' );
		symlink( $outside, $root . '/.htaccess' );
		AtomicFile::write( $root, '.htaccess', 'Require all denied' );
		$this->assertFalse( is_link( $root . '/.htaccess' ), 'the link itself was replaced' );
		$this->assertSame( 'Require all denied', file_get_contents( $root . '/.htaccess' ) );
		$this->assertSame( 'keep', file_get_contents( $outside ), 'what it pointed to is untouched' );
		AtomicFile::write( $root, 'index.php', '<?php' );
		$this->assertSame( '<?php', file_get_contents( $root . '/index.php' ), 'the control: index.php too' );
		foreach ( array( $this->dir, $this->dir . '/wp-checkpoint-probe-a1b2c3d4e5f6-7-0123456789abcdef' ) as $elsewhere ) {
			if ( ! is_dir( $elsewhere ) ) {
				mkdir( $elsewhere );
			}
			try {
				AtomicFile::write( $elsewhere, '.htaccess', 'x' );
				$this->fail( 'written in ' . basename( $elsewhere ) );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertSame( 'Not a file name this plugin writes.', $e->getMessage() );
			}
		}
		try {
			AtomicFile::write( $root, 'other.php', 'x' );
			$this->fail( 'another name in a root' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertSame( 'Not a file name this plugin writes.', $e->getMessage() );
		}
		exec( 'rm -rf ' . escapeshellarg( $root ) . ' ' . escapeshellarg( $this->dir . '/wp-checkpoint-probe-a1b2c3d4e5f6-7-0123456789abcdef' ) );
		unlink( $outside );
	}
}
