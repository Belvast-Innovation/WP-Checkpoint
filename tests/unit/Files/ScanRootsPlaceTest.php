<?php

namespace WPCheckpoint\Tests\Unit\Files;

use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * ScanRoots::place(): where a path is, whatever way it is spelled. Two spellings of one place (through a link of a
 * parent, with or without the last name there) are one; two places are two; a path whose ancestors do not resolve
 * up to the root of the file system, of a drive or of a network share is compared as written.
 */
final class ScanRootsPlaceTest extends TestCase {

	/** @var string|null */
	private $sandbox;

	protected function set_up(): void {
		parent::set_up();
		$this->sandbox = Sandbox::make( 'place' );
	}

	protected function tear_down(): void {
		if ( null !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tear_down();
	}

	public function test_two_spellings_of_one_place_are_one_and_two_places_are_two(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'symlinks need privileges on Windows' );
		}
		$site = $this->sandbox . '/releases/5';
		mkdir( $site . '/wp-content/plugins', 0700, true );
		mkdir( $this->sandbox . '/releases/6/wp-content', 0700, true );
		symlink( $site, $this->sandbox . '/current' );
		$cases = array(
			'a directory'                  => array( $site . '/wp-content/plugins', $this->sandbox . '/current/wp-content/plugins' ),
			'the link itself'              => array( $site, $this->sandbox . '/current' ),
			'a path that is not there'     => array( $site . '/wp-content/uploads', $this->sandbox . '/current/wp-content/uploads' ),
			'two levels that are not there' => array( $site . '/wp-content/a/b', $this->sandbox . '/current/wp-content/a/b' ),
			'a trailing slash'             => array( $site . '/', $this->sandbox . '/current' ),
		);
		foreach ( $cases as $name => $pair ) {
			$this->assertSame( ScanRoots::place( $pair[0] ), ScanRoots::place( $pair[1] ), $name );
		}
		// Two places: another release, and the same name under another directory, there or not.
		$this->assertNotSame( ScanRoots::place( $site . '/wp-content' ), ScanRoots::place( $this->sandbox . '/releases/6/wp-content' ) );
		$this->assertNotSame( ScanRoots::place( $site . '/wp-content/uploads' ), ScanRoots::place( $this->sandbox . '/releases/6/wp-content/uploads' ) );
		$this->assertNotSame( ScanRoots::place( $site . '/wp-content/uploads' ), ScanRoots::place( $site . '/wp-content/plugins' ) );
		// The link pointed at another release: its spelling now leads elsewhere.
		$before = ScanRoots::place( $this->sandbox . '/current/wp-content/uploads' );
		rename( $this->sandbox . '/current', $this->sandbox . '/current.old' );
		symlink( $this->sandbox . '/releases/6', $this->sandbox . '/current' );
		$this->assertNotSame( $before, ScanRoots::place( $this->sandbox . '/current/wp-content/uploads' ), 'a change, seen after the realpath cache is cleared' );
		$this->assertSame( '', ScanRoots::place( '' ) );
	}

	public function test_a_path_on_a_network_share_that_does_not_resolve_is_compared_as_written(): void {
		$share = '//wpc-no-such-host/share/wp-content/uploads';
		$want  = 'Windows' === PHP_OS_FAMILY ? strtolower( $share ) : $share;
		$this->assertSame( $want, ScanRoots::place( $share ), 'not walked up past the share' );
		$this->assertNotSame( ScanRoots::place( '//wpc-no-such-host/other/wp-content/uploads' ), ScanRoots::place( $share ) );
	}

	public function test_the_root_of_a_drive_is_that_root_and_not_the_drives_current_directory(): void {
		if ( 'Windows' !== PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'Drives are Windows\'s.' );
		}
		$drive = substr( (string) getcwd(), 0, 2 );
		$this->assertSame( ScanRoots::place( $drive . '/' ), ScanRoots::place( $drive ) );
		$this->assertSame( strtolower( $drive ), rtrim( ScanRoots::place( $drive ), '/' ) );
	}
}
