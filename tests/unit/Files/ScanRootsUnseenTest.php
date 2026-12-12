<?php

namespace WPCheckpoint\Tests\Unit\Files;

use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Tests\Fixtures\Permissions;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The resolution of an export's roots names the groups whose directory cannot be looked at ("unseen"): they get no
 * root, and the scan names them as groups whose directory could not be read (FileScanner::unseen_roots()). Not a
 * group that is positively not there, nor one with something else at its path.
 */
final class ScanRootsUnseenTest extends TestCase {

	/** @var string */
	private $root = '';

	protected function set_up(): void {
		parent::set_up();
		$this->root = Sandbox::make( 'scanroots-unseen' );
	}

	protected function tear_down(): void {
		if ( '' !== $this->root ) {
			@chmod( $this->root . '/hidden', 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- may be gone.
			Sandbox::remove( $this->root );
		}
		parent::tear_down();
	}

	public function test_a_group_whose_directory_cannot_be_looked_at_is_unseen_and_said_so(): void {
		Permissions::require_enforced();
		$content = $this->root . '/site/wp-content';
		foreach ( array( 'plugins', 'themes', 'mu-plugins' ) as $group ) {
			mkdir( $content . '/' . $group, 0700, true );
		}
		mkdir( $this->root . '/hidden/uploads', 0700, true );
		file_put_contents( $content . '/languages', 'a file where a directory is named' );
		$dirs = array(
			'abspath'       => $this->root . '/site/',
			'content'       => $content,
			'plugins'       => $content . '/plugins',
			'themes'        => $content . '/themes',
			'mu-plugins'    => $content . '/mu-plugins',
			'uploads'       => $this->root . '/hidden/uploads',
			'other-content' => $content,
		);

		$this->assertSame( array(), ScanRoots::resolve_dirs( $dirs, ScanRoots::GROUPS )['unseen'], 'the control: every directory can be looked at' );

		chmod( $this->root . '/hidden', 0644 );
		$resolved = ScanRoots::resolve_dirs( $dirs, ScanRoots::GROUPS );
		$this->assertSame( array( 'uploads' ), $resolved['unseen'] );
		$this->assertSame( 'unread', $resolved['states']['uploads'] );
		$this->assertNotContains( 'uploads', array_column( $resolved['roots'], 'group' ) );
		$this->assertContains( 'The directory of the "uploads" group cannot be looked at and was not backed up.', $resolved['warnings'] );

		// Positively not there, or something else at its path: not unseen.
		$gone = ScanRoots::resolve_dirs( array( 'uploads' => $content . '/no-such' ) + $dirs, ScanRoots::GROUPS );
		$this->assertSame( array(), $gone['unseen'] );
		$this->assertSame( 'absent', $gone['states']['uploads'] );
		$file = ScanRoots::resolve_dirs( array( 'uploads' => $content . '/languages' ) + $dirs, ScanRoots::GROUPS );
		$this->assertSame( array(), $file['unseen'] );
		$this->assertSame( 'unread', $file['states']['uploads'] );
		$this->assertContains( 'The directory of the "uploads" group does not exist and was not backed up.', $file['warnings'] );
		$none = ScanRoots::resolve_dirs( array( 'uploads' => '' ) + $dirs, ScanRoots::GROUPS );
		$this->assertSame( array(), $none['unseen'], 'no directory named: nothing to look at' );
	}
}
