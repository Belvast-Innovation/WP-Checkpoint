<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\Residue;
use WPCheckpoint\Restore\Loader;
use WPCheckpoint\Restore\Maintenance;
use WPCheckpoint\Tests\Fixtures\Restore\MaintenanceStates;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * What the reaper's scans of the WordPress directory and of the must-use plugins directory find where the directory
 * can be entered and not listed (mode 0111): the names that are not random, each looked up (the data file, the files of
 * a run without WordPress, the loader), and nothing under a random temporary name (found only by a listing). Whether
 * what is found may go stays the reaper's rules' (JobRepository, the uninstall), as for a listed directory.
 */
final class ResidueUnlistedTest extends TestCase {

	/**
	 * The sandbox, '' until made.
	 *
	 * @var string
	 */
	private $root = '';

	protected function set_up(): void {
		parent::set_up();
		$this->root = Sandbox::make( 'residue-unlisted' );
	}

	protected function tear_down(): void {
		if ( '' !== $this->root ) {
			foreach ( (array) glob( $this->root . '/*', GLOB_ONLYDIR ) as $dir ) {
				chmod( (string) $dir, 0755 );
			}
			Sandbox::remove( $this->root );
		}
		parent::tear_down();
	}

	public function test_in_a_wordpress_directory_that_cannot_be_listed_the_fixed_names_are_found_and_no_random_one(): void {
		$this->can_hide();
		$dir   = $this->dir( 'site' );
		$names = array( Maintenance::DATA, '.wpcheckpoint-visitor.php', '.wpcheckpoint-runtime.php', '.wpcheckpoint-runtime-log.php', '.maintenance.0123456789abcdef.tmp' );
		foreach ( $names as $name ) {
			$this->assertNotFalse( file_put_contents( $dir . '/' . $name, 'x' ) );
		}
		$this->assertTrue( mkdir( $dir . '/.wpcheckpoint-runtime-log.php.0123456789abcdef.tmp' ), 'not a regular file: never found' );

		// The control: listed, all of them.
		$this->assertSame( array( Maintenance::DATA, '.wpcheckpoint-visitor.php', '.wpcheckpoint-runtime.php', '.wpcheckpoint-runtime-log.php', '.maintenance.0123456789abcdef.tmp' ), self::found( Residue::scan_maintenance( $dir ) ) );

		chmod( $dir, 0111 );
		$this->assertFalse( is_array( @scandir( $dir ) ), 'the directory cannot be listed' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$found = Residue::scan_maintenance( $dir );
		$this->assertSame( array( Maintenance::DATA, '.wpcheckpoint-visitor.php', '.wpcheckpoint-runtime.php', '.wpcheckpoint-runtime-log.php' ), self::found( $found ), 'by name; the temporary file is random' );
		$this->assertSame( array( Residue::MAINTENANCE_DATA, Residue::MAINTENANCE_WEB, Residue::MAINTENANCE_WEB, Residue::MAINTENANCE_WEB ), array_column( $found, 'kind' ) );

		// Those that are not there are not found.
		$empty = $this->dir( 'empty' );
		chmod( $empty, 0111 );
		$this->assertSame( array(), Residue::scan_maintenance( $empty ) );
	}

	public function test_in_a_must_use_plugins_directory_that_cannot_be_listed_the_loader_is_found_by_its_name(): void {
		$this->can_hide();
		$mu = $this->dir( 'mu-plugins' );
		$this->assertNotFalse( file_put_contents( $mu . '/' . Loader::NAME, 'x' ) );
		$this->assertNotFalse( file_put_contents( $mu . '/' . Loader::NAME . '.0123456789abcdef.tmp', 'x' ) );
		$this->assertSame( array( Loader::NAME, Loader::NAME . '.0123456789abcdef.tmp' ), self::found( Residue::scan_loader( $mu ) ), 'the control: listed' );

		chmod( $mu, 0111 );
		$found = Residue::scan_loader( $mu );
		$this->assertSame( array( Loader::NAME ), self::found( $found ) );
		$this->assertSame( Residue::LOADER, $found[0]['kind'] );
		$this->assertSame( array(), Residue::scan_loader( $this->root . '/no-such' ), 'a directory that is not there: nothing' );
	}

	/**
	 * The names of what a scan found, in its order (a listing's order sorted, so the control compares).
	 *
	 * @param array<int, array{path: string}> $found What the scan gave.
	 * @return string[]
	 */
	private static function found( array $found ): array {
		$names = array_map( 'basename', array_column( $found, 'path' ) );
		$order = array( Maintenance::DATA, '.wpcheckpoint-visitor.php', '.wpcheckpoint-runtime.php', '.wpcheckpoint-runtime-log.php' );
		usort(
			$names,
			static function ( string $a, string $b ) use ( $order ): int {
				$ia = array_search( $a, $order, true );
				$ib = array_search( $b, $order, true );
				return array( false === $ia ? 99 : $ia, $a ) <=> array( false === $ib ? 99 : $ib, $b );
			}
		);
		return $names;
	}

	/**
	 * A directory in the sandbox.
	 *
	 * @param string $name Its name.
	 * @return string
	 */
	private function dir( string $name ): string {
		$dir = $this->root . DIRECTORY_SEPARATOR . $name;
		$this->assertTrue( mkdir( $dir, 0755 ) );
		return $dir;
	}

	/**
	 * Skip where a directory cannot be kept from its user (root, Windows).
	 *
	 * @return void
	 */
	private function can_hide(): void {
		if ( ! MaintenanceStates::can_hide() ) {
			$this->markTestSkipped( 'Directories cannot be kept from their user here (root, or Windows).' );
		}
	}
}
