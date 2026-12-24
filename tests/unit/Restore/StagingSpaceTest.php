<?php

namespace WPCheckpoint\Tests\Unit\Restore;

use WPCheckpoint\Restore\StagingSpace;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The staged bytes plus 5 %, and at least 100 MiB, per file system.
 */
final class StagingSpaceTest extends TestCase {

	public function test_the_margin_is_five_percent_and_at_least_100_mib(): void {
		$this->assertSame( 104857600.0, StagingSpace::required( 0 ) );
		$this->assertSame( 1.0 + 104857600, StagingSpace::required( 1 ) );
		// 5 % reaches 100 MiB at 2000 MiB.
		$this->assertSame( 2097152000.0 + 104857600, StagingSpace::required( 2097152000 ) );
		$this->assertSame( 4194304000.0 + 209715200, StagingSpace::required( 4194304000 ) );
		$this->assertSame( 4194304001.0 + 209715201, StagingSpace::required( 4194304001 ), 'rounded up' );
	}

	public function test_a_file_adds_itself_and_each_directory_the_path_before_it_is_not_in(): void {
		$this->assertSame( 1, StagingSpace::entries( '', 'a' ), 'a file in no directory' );
		$this->assertSame( 4, StagingSpace::entries( '', 'uploads/2026/12/a.jpg' ), 'the file and three directories' );
		$this->assertSame( 1, StagingSpace::entries( 'uploads/2026/12/a.jpg', 'uploads/2026/12/b.jpg' ), 'the same directory' );
		$this->assertSame( 2, StagingSpace::entries( 'uploads/2026/12/b.jpg', 'uploads/2026/13/a.jpg' ), 'one new directory' );
		$this->assertSame( 3, StagingSpace::entries( 'uploads/2026/12/b.jpg', 'uploads/2026/12/x/y/a' ), 'two below it' );
		$this->assertSame( 2, StagingSpace::entries( 'uploads/2026/12/x/y/a', 'uploads/2027/a' ), 'back up and into another' );
		$this->assertSame( 4, StagingSpace::entries( 'uploads/a', 'plugins/b/c/d' ), 'nothing shared' );
		// A file named as a directory before it is, and a directory named as the file before it was, share no directory.
		$this->assertSame( 2, StagingSpace::entries( 'a/b', 'a/b/c' ), '"b" was a file: the directory "b" is new' );
		$this->assertSame( 1, StagingSpace::entries( 'a/b/c', 'a/b' ) );
		$this->assertSame( 2, StagingSpace::entries( 'a/b', 'ab/b' ), 'a name that begins as another is another' );

		// A list in order counts each directory once: the sum is the files plus the distinct directories.
		$paths = array( 'p/a/1', 'p/a/2', 'p/a/x/1', 'p/b/1', 'q/1', 'q/r/s/1', 'q/r/s/2', 'q/r/t/1', 'z' );
		$dirs  = array();
		$sum   = 0;
		$prev  = '';
		foreach ( $paths as $path ) {
			$sum += StagingSpace::entries( $prev, $path );
			$prev = $path;
			for ( $dir = dirname( $path ); '.' !== $dir; $dir = dirname( $dir ) ) {
				$dirs[ $dir ] = true;
			}
		}
		$this->assertSame( 8, count( $dirs ), 'the control: the list has directories at several depths' );
		$this->assertSame( count( $paths ) + count( $dirs ), $sum );
		// Out of order a directory is counted again, and none is left out.
		$sum  = 0;
		$prev = '';
		foreach ( array_reverse( $paths ) as $path ) {
			$sum += StagingSpace::entries( $prev, $path );
			$prev = $path;
		}
		$this->assertGreaterThanOrEqual( count( $paths ) + count( $dirs ), $sum );

		// What the count is for: empty files under the longest paths are megabytes of directories.
		$deep = str_repeat( 'd/', 2000 ) . 'f';
		$this->assertSame( 2001, StagingSpace::entries( '', $deep ) );
		$this->assertSame( 4096, StagingSpace::ENTRY_BYTES );
	}

	public function test_each_file_system_is_judged_on_its_own(): void {
		$check = StagingSpace::check(
			array(
				'1' => 10,
				'2' => 10,
				'3' => 10,
			),
			array(
				'1' => StagingSpace::required( 10 ),
				'2' => StagingSpace::required( 10 ) - 1,
				'3' => null,
			)
		);
		$this->assertSame(
			array(
				'2' => array(
					'need' => StagingSpace::required( 10 ),
					'free' => StagingSpace::required( 10 ) - 1,
				),
			),
			$check['short'],
			'exactly enough is enough; one byte less is not'
		);
		$this->assertSame( array( '3' => StagingSpace::required( 10 ) ), $check['unknown'] );
	}

	public function test_sums_past_the_integer_range_of_32_bit_php_are_exact(): void {
		// 3 GiB: past PHP_INT_MAX on 32-bit PHP, where an integer sum would turn into a float mid-way.
		$this->assertSame( 3221225472.0 + 161061274.0, StagingSpace::required( 3221225472.0 ) );
		$this->assertSame( 1e18 + 5e16, StagingSpace::required( 1e18 ) );
		// Five percent of it past PHP_INT_MAX even on 64-bit: what 32-bit PHP meets at 430 MB.
		$this->assertSame( 2e18 + 1e17, StagingSpace::required( 2e18 ) );
		$check = StagingSpace::check( array( 'a' => 3221225472.0 ), array( 'a' => 3221225472.0 ) );
		$this->assertSame( 3221225472.0 + 161061274.0, $check['short']['a']['need'] );
	}
}
