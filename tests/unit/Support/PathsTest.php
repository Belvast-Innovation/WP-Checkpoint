<?php

namespace WPCheckpoint\Tests\Unit\Support;

use WPCheckpoint\Support\Paths;
use WPCheckpoint\Tests\Fixtures\Junction;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class PathsTest extends TestCase {

	/** @var string */
	private $root;

	protected function set_up(): void {
		parent::set_up();
		$this->root = sys_get_temp_dir() . '/wpcheckpoint-paths-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->root . '/base/sub', 0700, true );
		mkdir( $this->root . '/outside', 0700, true );
		touch( $this->root . '/base/file.txt' );
		touch( $this->root . '/base/sub/deep.txt' );
		touch( $this->root . '/outside/secret.txt' );
	}

	protected function tear_down(): void {
		$this->remove( $this->root );
	}

	private function remove( string $path ): void {
		if ( is_link( $path ) ) {
			// On Windows a symlink to a directory must be removed with rmdir().
			if ( ! @unlink( $path ) ) {
				rmdir( $path );
			}
			return;
		}
		if ( is_file( $path ) ) {
			unlink( $path );
			return;
		}
		foreach ( scandir( $path ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove( $path . '/' . $entry );
			}
		}
		rmdir( $path );
	}

	private function base(): string {
		return $this->root . '/base';
	}

	private function require_symlinks(): void {
		$probe = $this->root . '/probe-link';
		if ( ! @symlink( $this->root . '/outside/secret.txt', $probe ) ) {
			$this->markTestSkipped( 'Symbolic links cannot be created in this environment.' );
		}
		unlink( $probe );
	}

	public function test_trailing_separator_on_a_symlink_is_still_rejected(): void {
		$this->require_symlinks();
		symlink( $this->base() . '/sub', $this->base() . '/link-in' );
		symlink( $this->root . '/outside', $this->base() . '/link-out' );

		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/link-in/' ) );
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/link-in//' ) );
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/link-out/' ) );
		$this->assertTrue( Paths::is_inside( $this->base(), $this->base() . '/sub/' ), 'trailing slash on a real directory is fine' );
	}

	public function test_only_separators_is_rejected(): void {
		$this->assertFalse( Paths::is_inside( $this->base(), '/' ) );
		$this->assertFalse( Paths::is_inside( $this->base(), '///' ) );
	}

	public function test_prefix_comparison_normalises_separators(): void {
		$this->assertTrue( Paths::is_prefix( 'C:\\sites\\base', 'C:/sites/base/file.txt', false ) );
		$this->assertTrue( Paths::is_prefix( '/srv/base/', '/srv/base//sub/file.txt', false ) );
		$this->assertFalse( Paths::is_prefix( '/srv/base', '/srv/base', false ) );
		$this->assertFalse( Paths::is_prefix( '/srv/base', '/srv/base/', false ) );
		$this->assertFalse( Paths::is_prefix( '/srv/base', '/srv/base-evil/file.txt', false ) );
	}

	public function test_prefix_comparison_is_case_sensitive_unless_asked(): void {
		$this->assertFalse( Paths::is_prefix( '/srv/base', '/srv/BASE/file.txt', false ) );
		$this->assertTrue( Paths::is_prefix( '/srv/base', '/srv/BASE/file.txt', true ) );
		$this->assertTrue( Paths::is_prefix( 'c:\\Sites\\Base', 'C:\\sites\\base\\file.txt', true ), 'drive letter and directory case are ignored on Windows' );
		$this->assertFalse( Paths::is_prefix( 'c:\\sites\\base', 'D:\\sites\\base\\file.txt', true ), 'a different drive is never inside' );
	}

	public function test_case_differences_on_a_case_sensitive_filesystem_are_rejected(): void {
		if ( Paths::is_windows() ) {
			$this->markTestSkipped( 'Case-sensitive filesystem only.' );
		}
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/FILE.txt' ) );
	}

	public function test_windows_case_and_drive_letter_are_ignored(): void {
		if ( ! Paths::is_windows() ) {
			$this->markTestSkipped( 'Windows only.' );
		}
		$upper = strtoupper( substr( $this->base(), 0, 1 ) ) . substr( $this->base(), 1 );
		$lower = strtolower( substr( $this->base(), 0, 1 ) ) . substr( $this->base(), 1 );
		$this->assertTrue( Paths::is_inside( $lower, $upper . '/FILE.TXT' ) );
		$this->assertTrue( Paths::is_inside( $upper, $lower . '\\sub\\deep.txt' ) );
		$this->assertFalse( Paths::is_inside( $upper, $this->root . '/OUTSIDE/secret.txt' ) );
	}

	public function test_file_inside_base_is_inside(): void {
		$this->assertTrue( Paths::is_inside( $this->base(), $this->base() . '/file.txt' ) );
		$this->assertTrue( Paths::is_inside( $this->base(), $this->base() . '/sub' ) );
		$this->assertTrue( Paths::is_inside( $this->base(), $this->base() . '/sub/deep.txt' ) );
	}

	public function test_base_itself_is_not_inside(): void {
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() ) );
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/' ) );
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/sub/..' ) );
	}

	public function test_paths_outside_base_are_rejected(): void {
		$this->assertFalse( Paths::is_inside( $this->base(), $this->root . '/outside/secret.txt' ) );
		$this->assertFalse( Paths::is_inside( $this->base(), $this->root ) );
	}

	public function test_dot_dot_traversal_is_rejected(): void {
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/sub/../../outside/secret.txt' ) );
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/../outside' ) );
	}

	public function test_sibling_directory_with_base_as_prefix_is_rejected(): void {
		mkdir( $this->root . '/base-evil' );
		touch( $this->root . '/base-evil/x.txt' );
		$this->assertFalse( Paths::is_inside( $this->base(), $this->root . '/base-evil/x.txt' ) );
	}

	public function test_symlink_target_is_rejected_even_when_inside(): void {
		$this->require_symlinks();
		symlink( $this->base() . '/file.txt', $this->base() . '/link-inside' );
		symlink( $this->root . '/outside/secret.txt', $this->base() . '/link-outside' );
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/link-inside' ) );
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/link-outside' ) );
	}

	public function test_path_through_symlinked_directory_pointing_outside_is_rejected(): void {
		$this->require_symlinks();
		symlink( $this->root . '/outside', $this->base() . '/linked-dir' );
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/linked-dir/secret.txt' ) );
	}

	public function test_a_path_through_a_junction_pointing_outside_is_rejected(): void {
		Junction::make( $this->root . '/outside', $this->base() . '/junction-dir' );
		try {
			$this->assertFileExists( $this->base() . '/junction-dir/secret.txt', 'the control: the junction leads outside' );
			$this->assertTrue( Paths::is_inside( $this->base(), $this->base() . '/sub/deep.txt' ), 'the control: a plain path inside' );
			$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/junction-dir/secret.txt' ) );
		} finally {
			Junction::remove( $this->base() . '/junction-dir' );
		}
	}

	public function test_symlinked_base_resolves_to_real_directory(): void {
		if ( Paths::is_windows() ) {
			// PHP's realpath() on Windows leaves a symlink alone when it is the final path
			// component, so a symlinked base is not resolved there; is_inside() then rejects
			// every target (fail-closed), which is acceptable but not what this test asserts.
			$this->markTestSkipped( 'realpath() does not resolve a final-component symlink on Windows.' );
		}
		$this->require_symlinks();
		symlink( $this->base(), $this->root . '/base-link' );
		$this->assertTrue( Paths::is_inside( $this->root . '/base-link', $this->base() . '/file.txt' ) );
		$this->assertFalse( Paths::is_inside( $this->root . '/base-link', $this->root . '/outside/secret.txt' ) );
	}

	public function test_missing_paths_and_empty_strings_are_rejected(): void {
		$this->assertFalse( Paths::is_inside( $this->base(), $this->base() . '/does-not-exist' ) );
		$this->assertFalse( Paths::is_inside( $this->root . '/missing-base', $this->base() . '/file.txt' ) );
		$this->assertFalse( Paths::is_inside( '', $this->base() . '/file.txt' ) );
		$this->assertFalse( Paths::is_inside( $this->base(), '' ) );
	}

	public function test_same_or_inside_counts_the_base_itself(): void {
		$this->assertTrue( Paths::is_same_or_inside( $this->base(), $this->base() ) );
		$this->assertTrue( Paths::is_same_or_inside( $this->base(), $this->base() . '/' ) );
		$this->assertTrue( Paths::is_same_or_inside( $this->base(), $this->base() . '/sub/deep.txt' ) );
		$this->assertFalse( Paths::is_same_or_inside( $this->base(), $this->root . '/outside' ) );
		$this->assertFalse( Paths::is_same_or_inside( $this->base(), $this->root . '/base-missing' ) );
		$this->assertTrue( Paths::same( '/a/b/', '/a//b', false ) );
		$this->assertFalse( Paths::same( '/a/B', '/a/b', false ) );
		$this->assertTrue( Paths::same( 'C:\\A\\B', 'c:/a/b/', true ) );
	}

	public function test_empty_and_separator_only_inputs_fail_closed_everywhere(): void {
		$cwd = getcwd();
		chdir( $this->root . '/base' );
		try {
			foreach ( array( '', '/', '//', '\\', '/\\/' ) as $bad ) {
				$this->assertFalse( Paths::is_inside( $bad, $this->root . '/base/file.txt' ), "is_inside base [{$bad}]" );
				$this->assertFalse( Paths::is_inside( $this->root . '/base', $bad ), "is_inside target [{$bad}]" );
				$this->assertFalse( Paths::is_same_or_inside( $bad, $this->root . '/base' ), "is_same_or_inside base [{$bad}]" );
				$this->assertFalse( Paths::is_same_or_inside( $this->root . '/base', $bad ), "is_same_or_inside target [{$bad}]" );
				$this->assertFalse( Paths::same( $bad, $bad, false ), "same [{$bad}]" );
				$this->assertFalse( Paths::same( $bad, $this->root . '/base', true ), "same one side [{$bad}]" );
			}
			// The working directory is the base here, and still nothing empty resolves to it.
			$this->assertFalse( Paths::is_same_or_inside( '', $this->root . '/base' ) );
			$this->assertTrue( Paths::is_same_or_inside( $this->root . '/base', $this->root . '/base/' ), 'a trailing separator on a real path is still fine' );
		} finally {
			chdir( (string) $cwd );
		}
	}

	public function test_base_must_be_a_directory(): void {
		$this->assertFalse( Paths::is_inside( $this->base() . '/file.txt', $this->base() . '/file.txt' ) );
	}

	public function test_same_location_compares_resolved_paths_not_spellings(): void {
		$base = $this->root . '/base';
		$this->assertTrue( Paths::same_location( $base, $base . '/' ), 'the same as written' );
		$this->assertTrue( Paths::same_location( $base, $this->root . '/base/sub/..' ), 'another spelling of the same directory' );
		$this->assertTrue( Paths::same_location( $base, $this->root . '/outside/../base' ) );
		$this->assertFalse( Paths::same_location( $base, $this->root . '/outside' ), 'the control: another directory' );
		// A path that cannot be resolved is compared as written only.
		$this->assertTrue( Paths::same_location( $this->root . '/gone', $this->root . '/gone/' ) );
		$this->assertFalse( Paths::same_location( $this->root . '/gone', $this->root . '/base/../gone' ), 'no evidence that they are the same' );
		$this->assertFalse( Paths::same_location( '', '' ) );
	}

	public function test_same_location_follows_a_link_to_the_directory(): void {
		$link = $this->root . '/link-to-base';
		if ( ! @symlink( $this->root . '/base', $link ) ) {
			$this->markTestSkipped( 'Symbolic links cannot be created here.' );
		}
		$this->assertFalse( Paths::same( $this->root . '/base', $link, Paths::is_windows() ), 'the control: the spellings differ' );
		// On the Windows runner realpath() returns the link's target with its 8.3 short name (RUNNER~1) and the
		// directory with its long one; Paths::real() resolves them to one spelling.
		$target = Paths::real( $this->root . '/base' );
		$via    = Paths::real( $link );
		if ( false === $via || false === $target || ! Paths::same( $via, $target, Paths::is_windows() ) ) {
			// Not resolved to its target here: nothing shows that the two are the same, and the answer is no, the
			// direction in which callers wait instead of acting.
			$this->assertFalse( Paths::same_location( $this->root . '/base', $link ) );
			return;
		}
		$this->assertTrue( Paths::same_location( $this->root . '/base', $link ) );
	}

	public function test_positively_gone_only_on_a_listing_without_it(): void {
		$this->assertTrue( Paths::positively_gone( $this->root . '/base/nothing-here' ), 'listed, not there' );
		$this->assertFalse( Paths::positively_gone( $this->root . '/base/sub' ), 'the control: there' );
		$this->assertFalse( Paths::positively_gone( $this->root . '/base/SUB' ), 'there but for case: a case-insensitive file system would find it' );
		$this->assertFalse( Paths::positively_gone( $this->root . '/base/file.txt/x' ), 'a parent that is a file cannot be listed' );
		$this->assertTrue( Paths::positively_gone( $this->root . '/no-such-parent/x' ), 'the nearest ancestor that lists lacks the next segment' );
		$this->assertFalse( Paths::positively_gone( $this->root . '/base/sub/../sub' ), 'found by the file system itself' );
		$this->assertFalse( Paths::positively_gone( 'relative/path' ), 'relative: no evidence' );
		$this->assertFalse( Paths::positively_gone( '' ) );
		$listings = array();
		$this->assertTrue( Paths::positively_gone( $this->root . '/base/a', $listings ) );
		touch( $this->root . '/base/a' );
		$this->assertFalse( Paths::positively_gone( $this->root . '/base/a', $listings ), 'a listing kept from before never makes a path that is there gone' );
	}

	public function test_positively_gone_with_a_limit_lists_no_directory_holding_more_and_tells_nothing_of_it(): void {
		$held = count( array_diff( (array) scandir( $this->root . '/base' ), array( '.', '..' ) ) );
		$this->assertGreaterThan( 1, $held, 'the control: the directory holds entries' );
		$listings = array();
		$this->assertTrue( Paths::positively_gone( $this->root . '/base/nothing-here', $listings, $held ), 'as many entries as the limit: listed, not there' );
		$this->assertCount( $held, (array) reset( $listings ), 'listed whole' );
		$listings = array();
		$this->assertFalse( Paths::positively_gone( $this->root . '/base/nothing-here', $listings, $held - 1 ), 'one more than the limit: not listed, so not told' );
		$this->assertSame( array( null ), array_values( $listings ), 'kept as a directory that cannot be listed' );
		$this->assertTrue( Paths::positively_gone( $this->root . '/base/nothing-here' ), 'the control: without the limit, the same directory\'s listing answers' );
	}

	public function test_positively_gone_climbs_only_through_what_is_not_there(): void {
		$this->assertTrue( Paths::positively_gone( $this->root . '/no-such/deeper/x' ), 'a whole missing tree: the nearest ancestor that exists lists without it' );
		// ".." after what is not there: the file system resolves no such path (PathsDotsTest has the rest).
		$this->assertFalse( Paths::positively_gone( $this->root . '/base/nothing/../sub' ), 'a lexical climb would be no evidence' );
		$this->assertFalse( Paths::positively_gone( $this->root . '/base/nothing/../gone' ), 'nor for a path that is not there either' );
		$this->assertTrue( Paths::positively_gone( $this->root . '/base/./nothing' ), 'a "." is dropped' );
		$this->assertFalse( Paths::positively_gone( $this->root . "/base/nothing\0x" ), 'a NUL byte: no answer from the file system' );
		// Ancestors that could not be listed, up to a root that is there: no evidence.
		$listings = array(
			'/a/b' => null,
			'/a'   => null,
			'/'    => null,
		);
		$this->assertFalse( Paths::positively_gone( '/a/b/c', $listings ) );
		// An ancestor that is there but cannot be listed (an automount's view: its parent's listing does not show
		// it) stops the climb: nothing above it is evidence.
		// Seeded listings are looked up by the normalised path (forward slashes on Windows too).
		$root = Paths::normalize( $this->root );
		$view = array(
			$root . '/base/sub' => null,
			$root . '/base'     => array( '.', '..', 'file.txt' ),
		);
		$this->assertFalse( Paths::positively_gone( $this->root . '/base/sub/missing', $view ) );
		// The control: an ancestor that is not there is climbed past, and the listing above it answers.
		$view = array( $root . '/base' => array( '.', '..', 'file.txt' ) );
		$this->assertTrue( Paths::positively_gone( $this->root . '/base/nothing/missing', $view ) );
		// A network share that is not reachable: its server is not a directory, nothing above it is evidence.
		$this->assertFalse( Paths::positively_gone( '//server-that-is-not-there/share/x' ) );
		$this->assertFalse( Paths::positively_gone( '//server-that-is-not-there/share' ) );
		if ( Paths::is_windows() ) {
			// The climb ends at the drive's root, whose listing (seeded here) answers.
			$drive = strtoupper( substr( (string) realpath( $this->root ), 0, 1 ) ) . ':/';
			$top   = 'no-such-top-' . bin2hex( random_bytes( 4 ) );
			$seen  = array( $drive => array( '.', '..', 'windows' ) );
			$this->assertTrue( Paths::positively_gone( $drive . $top . '/x', $seen ) );
			$seen = array( $drive => array( '.', '..', strtolower( $top ) ) );
			$this->assertFalse( Paths::positively_gone( $drive . $top . '/x', $seen ), 'the control: the root listed with it' );
		} else {
			$this->assertFalse( Paths::positively_gone( 'C:/nope/x' ), 'a drive letter is not absolute here' );
		}
	}
}
