<?php

namespace WPCheckpoint\Tests\Unit\Files;

use WPCheckpoint\Archive\Completeness;
use WPCheckpoint\Files\Exclusions;
use WPCheckpoint\Files\FileScanner;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Tests\Fixtures\Permissions;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Every chosen group the resolution of an export's roots gives no directory to scan gets a mark root, after the
 * others, with what is at its path (ScanRoots::judge_path(), one judgement): positively not there (also a link to
 * nothing): absent; something else than a directory (also a link to one): not a directory; anything that cannot be
 * looked at (also a link that leads there): cannot be read, recorded as unreadable. A scanner built from the roots,
 * whoever builds it, records each mark when it comes to it, a group that cannot be read once.
 */
final class ScanRootsMarksTest extends TestCase {

	/** @var string */
	private $root = '';

	protected function set_up(): void {
		parent::set_up();
		$this->root = Sandbox::make( 'scanroots-marks' );
	}

	protected function tear_down(): void {
		if ( '' !== $this->root ) {
			@chmod( $this->root . '/hidden', 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- may be gone.
			Sandbox::remove( $this->root );
		}
		parent::tear_down();
	}

	/**
	 * A site whose groups are all directories, and a directory "hidden" outside it.
	 *
	 * @return array<string, string> The directories of ScanRoots::resolve_dirs().
	 */
	private function site(): array {
		$content = $this->root . '/site/wp-content';
		foreach ( array( 'plugins', 'themes', 'uploads', 'mu-plugins' ) as $group ) {
			mkdir( $content . '/' . $group, 0700, true );
			file_put_contents( $content . '/' . $group . '/a.txt', 'a' );
		}
		mkdir( $this->root . '/hidden/uploads', 0700, true );
		file_put_contents( $this->root . '/hidden/uploads/b.txt', 'b' );
		file_put_contents( $this->root . '/a-file', 'a file where a directory is named' );
		return array(
			'abspath'       => $this->root . '/site/',
			'content'       => $content,
			'plugins'       => $content . '/plugins',
			'themes'        => $content . '/themes',
			'mu-plugins'    => $content . '/mu-plugins',
			'uploads'       => $content . '/uploads',
			'other-content' => $content,
		);
	}

	/**
	 * The mark of a group, or null when it has a root to scan.
	 *
	 * @param array<string, mixed> $resolved ScanRoots::resolve_dirs().
	 * @param string               $group    Group.
	 * @return array<string, mixed>|null
	 */
	private static function mark( array $resolved, string $group ) {
		foreach ( $resolved['roots'] as $root ) {
			if ( $group === $root['group'] ) {
				return $root['mark'] ?? null;
			}
		}
		return null;
	}

	/**
	 * Every form of what can be at a group's path (uploads), and what is judged of it.
	 *
	 * @return array<string, array{callable, string, string, bool}> Set it up (root, dirs) => dirs; state, reason, recorded.
	 */
	public function forms(): array {
		return array(
			'positively not there'               => array( static function ( string $root, array $dirs ): array { return array( 'uploads' => $dirs['content'] . '/no-such' ) + $dirs; }, 'absent', '', false ),
			'a file'                             => array( static function ( string $root, array $dirs ): array { return array( 'uploads' => $root . '/a-file' ) + $dirs; }, 'unread', Completeness::REASON_NOT_A_DIRECTORY, false ),
			'no path at all'                     => array( static function ( string $root, array $dirs ): array { return array( 'uploads' => '' ) + $dirs; }, 'unread', Completeness::REASON_NOT_A_DIRECTORY, false ),
			'a link to nothing'                  => array( static function ( string $root, array $dirs ): array { symlink( $root . '/no-such', $root . '/to-nothing' ); return array( 'uploads' => $root . '/to-nothing' ) + $dirs; }, 'absent', '', false ),
			'a link to a file'                   => array( static function ( string $root, array $dirs ): array { symlink( $root . '/a-file', $root . '/to-file' ); return array( 'uploads' => $root . '/to-file' ) + $dirs; }, 'unread', Completeness::REASON_NOT_A_DIRECTORY, false ),
			'a link to a link to a file'         => array( static function ( string $root, array $dirs ): array { symlink( $root . '/a-file', $root . '/to-file' ); symlink( 'to-file', $root . '/to-to-file' ); return array( 'uploads' => $root . '/to-to-file' ) + $dirs; }, 'unread', Completeness::REASON_NOT_A_DIRECTORY, false ),
			'a loop of links'                    => array( static function ( string $root, array $dirs ): array { symlink( $root . '/loop-b', $root . '/loop-a' ); symlink( $root . '/loop-a', $root . '/loop-b' ); return array( 'uploads' => $root . '/loop-a' ) + $dirs; }, 'unread', Completeness::REASON_CANNOT_BE_READ, true ),
			'a directory that cannot be looked at' => array( static function ( string $root, array $dirs ): array { chmod( $root . '/hidden', 0644 ); return array( 'uploads' => $root . '/hidden/uploads' ) + $dirs; }, 'unread', Completeness::REASON_CANNOT_BE_READ, true ),
			'a link to one that cannot be looked at' => array( static function ( string $root, array $dirs ): array { chmod( $root . '/hidden', 0644 ); symlink( $root . '/hidden/uploads', $root . '/to-hidden' ); return array( 'uploads' => $root . '/to-hidden' ) + $dirs; }, 'unread', Completeness::REASON_CANNOT_BE_READ, true ),
			'the same directory as another'      => array( static function ( string $root, array $dirs ): array { return array( 'uploads' => $dirs['plugins'] ) + $dirs; }, 'unread', Completeness::REASON_MERGED, false ),
		);
	}

	/**
	 * @dataProvider forms
	 *
	 * @param callable $form     Set it up.
	 * @param string   $state    The state judged.
	 * @param string   $reason   The reason judged.
	 * @param bool     $recorded Whether its path is recorded as unreadable.
	 */
	public function test_what_is_at_a_groups_path_is_judged_and_recorded_once( callable $form, string $state, string $reason, bool $recorded ): void {
		Permissions::require_enforced();
		$dirs = $this->site();
		$this->assertNull( self::mark( ScanRoots::resolve_dirs( $dirs, ScanRoots::GROUPS ), 'uploads' ), 'the control: a directory of its own has a root to scan' );

		$resolved = ScanRoots::resolve_dirs( $form( $this->root, $dirs ), ScanRoots::GROUPS );
		$this->assertSame( array( 'state' => $state, 'reason' => $reason, 'record' => $recorded ), self::mark( $resolved, 'uploads' ) );
		$this->assertSame( $state, $resolved['states']['uploads'] );
		$this->assertSame( 'uploads', $resolved['roots'][ count( $resolved['roots'] ) - 1 ]['group'], 'the mark root comes after every root that is scanned' );
		$this->assertCount( 5, $resolved['roots'], 'one root for every group' );

		// A scanner built from the roots, as the export's and every test's: the mark is recorded, and nothing of it listed.
		$recorded_paths = array();
		$scanner        = new FileScanner(
			$resolved['roots'],
			new Exclusions( array(), array() ),
			PHP_INT_SIZE,
			16777216,
			array(
				'abspath' => $dirs['abspath'],
				'lists'   => static function ( string $list, string $p ) use ( &$recorded_paths ): void {
					$recorded_paths[ $list ][] = $p;
				},
			)
		);
		$state_now = FileScanner::initial_state();
		$lines     = array();
		while ( empty( $state_now['done'] ) ) {
			$state_now = $scanner->scan_unit(
				$state_now,
				static function ( array $line ) use ( &$lines ): void {
					$lines[] = $line['p'];
				}
			);
		}
		$this->assertContains( 'wp-content/plugins/a.txt', $lines, 'the control: the other groups are scanned' );
		$this->assertSame( array(), preg_grep( '#^wp-content/uploads/#', $lines ), 'nothing of it is listed' );
		$this->assertSame( $recorded ? array( 'wp-content/uploads' ) : array(), $recorded_paths['unread'] ?? array(), 'recorded once when it cannot be read, else not at all' );
		$this->assertSame( $recorded ? array( 'uploads' ) : array(), $state_now['unread_roots'] );
		$this->assertSame( $state, $state_now['group_states']['uploads'] );
		$this->assertSame( '' === $reason ? array() : array( 'uploads' => $reason ), $state_now['group_reasons'] );
	}

	public function test_what_the_resolution_says_of_each(): void {
		Permissions::require_enforced();
		$dirs = $this->site();
		chmod( $this->root . '/hidden', 0644 );
		symlink( $this->root . '/hidden/uploads', $this->root . '/to-hidden' );
		$this->assertContains(
			'The directory of the "uploads" group (or where it leads) cannot be looked at and was not backed up.',
			ScanRoots::resolve_dirs( array( 'uploads' => $this->root . '/to-hidden' ) + $dirs, ScanRoots::GROUPS )['warnings'],
			'a link to where nothing can be looked at is not said to be missing (the second review round)'
		);
		$this->assertContains(
			'The path of the "uploads" group is not a directory (a file, or a link to something that is not a directory) and was not backed up.',
			ScanRoots::resolve_dirs( array( 'uploads' => $this->root . '/a-file' ) + $dirs, ScanRoots::GROUPS )['warnings'],
			'a file is not said to be missing'
		);
		$this->assertContains(
			'The directory of the "uploads" group does not exist and was not backed up.',
			ScanRoots::resolve_dirs( array( 'uploads' => $dirs['content'] . '/no-such' ) + $dirs, ScanRoots::GROUPS )['warnings']
		);
	}
}
