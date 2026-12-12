<?php

namespace WPCheckpoint\Tests\Unit\Restore;

use WPCheckpoint\Cli\HeldGuard;
use WPCheckpoint\Restore\Maintenance;
use WPCheckpoint\Support\Paths;
use WPCheckpoint\Tests\Fixtures\Restore\MaintenanceStates;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Why the two files cannot be told of, where the reason is that the WordPress directory cannot be listed and a look-up
 * by name is no evidence there (Maintenance::UNTOLD_LISTING): the reason, why (listing_why()), and the words the
 * WP-CLI guard and the swap say, which send no one to make readable or remove a file that may not be there. A file
 * that is there and cannot be read keeps its own reason. On real directories: mode 0 (cannot be entered), mode 0111
 * taken for Windows.
 */
final class MaintenanceListingTest extends TestCase {

	/**
	 * The sandbox, '' until made.
	 *
	 * @var string
	 */
	private $root = '';

	protected function set_up(): void {
		parent::set_up();
		$this->root = Sandbox::make( 'maintenance-listing' );
	}

	protected function tear_down(): void {
		Paths::replace_windows_for_lstat( null );
		if ( '' !== $this->root ) {
			foreach ( (array) glob( $this->root . '/*', GLOB_ONLYDIR ) as $dir ) {
				chmod( (string) $dir, 0755 );
				foreach ( (array) glob( $dir . '/{,.}*', GLOB_BRACE ) as $file ) {
					if ( is_file( (string) $file ) ) {
						chmod( (string) $file, 0644 );
					}
				}
			}
			Sandbox::remove( $this->root );
		}
		parent::tear_down();
	}

	public function test_where_a_name_cannot_be_looked_up_in_a_directory_that_cannot_be_listed_the_reason_is_the_listing(): void {
		$this->can_hide();

		// Cannot be entered.
		$shut = $this->site( 'shut' );
		chmod( $shut, 0 );
		$this->assertSame( array( Maintenance::UNKNOWN, Maintenance::UNTOLD_LISTING ), Maintenance::held_evidence( $shut ) );
		$this->assertTrue( Maintenance::held_in( $shut ), 'what cannot be told counts as held' );
		$this->assertSame( Paths::UNSEEN_ENTER, Maintenance::listing_why( $shut ) );
		$note = ' The WordPress directory cannot be listed by the user this runs as, and it cannot be entered either, so a file in it cannot be looked up by its name, so that a file of it is not there cannot be shown: let this user list the directory, then retry.';
		$this->assertSame( $note, Maintenance::listing_note( $shut ) );
		$file = new Maintenance( $shut, Maintenance::new_mark() );
		$this->assertSame( $note, $file->untold_note() );
		$this->assertSame( Maintenance::UNKNOWN, $file->state() );
		try {
			$file->put( time() );
			$this->fail( 'a put-up writes nothing where what is there cannot be told' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Whether a maintenance file is in place cannot be told.' . $note, $e->getMessage() );
		}
		try {
			$file->let_go( time() );
			$this->fail( 'a release waits where what is there cannot be told' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'What is in place of the maintenance file or its data file cannot be told.' . $note, $e->getMessage() );
		}

		// Taken for Windows: one that can be entered.
		$site = $this->site( 'site' );
		chmod( $site, 0111 );
		$this->assertSame( array( Maintenance::NONE, '' ), Maintenance::held_evidence( $site ), 'the control: told here' );
		$this->assertSame( '', Maintenance::listing_why( $site ) );
		$this->assertSame( '', Maintenance::listing_note( $site ) );
		Paths::replace_windows_for_lstat( true );
		$this->assertSame( array( Maintenance::UNKNOWN, Maintenance::UNTOLD_LISTING ), Maintenance::held_evidence( $site ) );
		$this->assertSame( Paths::UNSEEN_WINDOWS, Maintenance::listing_why( $site ) );
	}

	public function test_a_file_that_is_there_and_cannot_be_read_keeps_its_own_reason_whether_the_directory_can_be_listed_or_not(): void {
		$this->can_hide();
		foreach ( array( 0755, 0111 ) as $mode ) {
			$data = $this->site( 'data-' . decoct( $mode ) );
			$this->assertNotFalse( file_put_contents( $data . '/' . Maintenance::DATA, '<?php // a held file' ) );
			chmod( $data . '/' . Maintenance::DATA, 0 );
			chmod( $data, $mode );
			$this->assertSame( array( Maintenance::UNKNOWN, Maintenance::UNTOLD_DATA ), Maintenance::held_evidence( $data ), decoct( $mode ) );
			$this->assertSame( '', Maintenance::listing_why( $data ), decoct( $mode ) . ': it is seen' );

			$file = $this->site( 'file-' . decoct( $mode ) );
			$this->assertNotFalse( file_put_contents( $file . '/' . Maintenance::FILE, '<?php // someone\'s' ) );
			chmod( $file . '/' . Maintenance::FILE, 0 );
			chmod( $file, $mode );
			$this->assertSame( array( Maintenance::UNKNOWN, Maintenance::UNTOLD_FILE ), Maintenance::held_evidence( $file ), decoct( $mode ) );
		}
	}

	public function test_the_wp_cli_refusal_says_the_listing_and_why_and_sends_no_one_to_a_file(): void {
		$said = HeldGuard::refusal( array( 'option', 'get', 'home' ), array( Maintenance::UNKNOWN, Maintenance::UNTOLD_LISTING ), '', Paths::UNSEEN_ENTER );
		$this->assertSame( 'Whether a restore holds this site cannot be told, and it is taken as held: the WordPress directory cannot be listed by the user running WP-CLI, and it cannot be entered either, so a file in it cannot be looked up by its name, so that no maintenance file of a restore (.maintenance, .wpcheckpoint-maintenance.php) is there cannot be shown. WP-CLI runs no command here but wp wpcheckpoint (and wp help) until it can be told: let this user list the WordPress directory, or run WP-CLI as the user the site\'s files belong to. wp wpcheckpoint job list shows whether a restore holds the site.', $said );
		$this->assertStringNotContainsString( 'readable', $said );
		$this->assertStringNotContainsString( 'remove', $said );
		// The control: the refusal for a file that cannot be read does send one there.
		$this->assertStringContainsString( 'make the file readable', HeldGuard::refusal( array( 'option' ), array( Maintenance::UNKNOWN, Maintenance::UNTOLD_DATA ) ) );
		foreach ( array( Paths::UNSEEN_WINDOWS, Paths::UNSEEN_BASEDIR, Paths::UNSEEN_LONG ) as $why ) {
			$this->assertStringContainsString( Maintenance::unseen_words( $why ), HeldGuard::refusal( array( 'option' ), array( Maintenance::UNKNOWN, Maintenance::UNTOLD_LISTING ), '', $why ), $why );
		}
		$this->assertSame( '', HeldGuard::refusal( array( 'wpcheckpoint', 'job', 'list' ), array( Maintenance::UNKNOWN, Maintenance::UNTOLD_LISTING ), '', Paths::UNSEEN_ENTER ), 'the plugin\'s own commands run' );
	}

	/**
	 * A directory in the sandbox.
	 *
	 * @param string $name Its name.
	 * @return string
	 */
	private function site( string $name ): string {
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
