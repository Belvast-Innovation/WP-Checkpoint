<?php

namespace WPCheckpoint\Tests\Unit\Restore;

use WPCheckpoint\Restore\HeldCron;
use WPCheckpoint\Restore\Maintenance;
use WPCheckpoint\Tests\Fixtures\Restore\MaintenanceStates;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Whether WordPress may find an event due in what it reads, the only time the hold is judged (HeldCron::ready()): a time
 * at or before now, or a key that is not a time; nothing for an empty array or one of times still to come. And the
 * cron rule (HeldCron::held()), on real directories: one that can be entered but not listed (mode 0111: what 0711 is to
 * a user who is not its owner; its owner, who runs the test, could list 0711) with neither file in it lets cron start,
 * as the swap's own judgment of the same directory says (one rule: Paths::positively_gone()).
 */
final class HeldCronTest extends TestCase {

	/**
	 * The sandbox, '' until made.
	 *
	 * @var string
	 */
	private $root = '';

	protected function set_up(): void {
		parent::set_up();
		$this->root = Sandbox::make( 'held-cron' );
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

	public function test_an_event_is_due_at_or_before_now_and_not_after(): void {
		$now = 1800000000.5;
		$this->assertFalse( HeldCron::due( null, $now ), 'what WordPress reads when there is no cron option' );
		$this->assertFalse( HeldCron::due( array(), $now ) );
		$this->assertFalse( HeldCron::due( array( 1800000001 => array( 'a' => array() ) ), $now ), 'still to come' );
		$this->assertTrue( HeldCron::due( array( 1800000000 => array( 'a' => array() ) ), $now ), 'before now' );
		$this->assertTrue( HeldCron::due( array( '1800000000.5' => array( 'a' => array() ) ), $now ), 'at now' );
		$this->assertTrue( HeldCron::due( array( 1900000000 => array(), 1700000000 => array() ), $now ), 'one due among them, not first' );
	}

	public function test_what_is_not_a_time_is_taken_as_due(): void {
		$now = 1800000000.0;
		$this->assertTrue( HeldCron::due( array( 'later' => array( 'a' => array() ) ), $now ), 'a key WordPress compares as it is' );
		$this->assertTrue( HeldCron::due( 'not an array', $now ), 'what another filter gave in place of the array' );
	}

	public function test_a_directory_that_can_be_entered_and_not_listed_lets_cron_start_with_neither_file_in_it_as_the_swap_judges_it(): void {
		$this->can_hide();
		$site = $this->site( 'empty' );

		// The control: listed, neither file is there, by the swap's judgment as well.
		$this->assertSame( array( Maintenance::NONE, '' ), Maintenance::held_evidence( $site ) );
		$this->assertFalse( HeldCron::held( $site ) );

		chmod( $site, 0111 );
		$this->assertFalse( is_array( @scandir( $site ) ), 'the directory cannot be listed' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$this->assertFalse( HeldCron::held( $site ), 'neither file is there as lstat() sees it: cron starts' );
		$this->assertSame( self::due_events(), HeldCron::ready_in( self::due_events(), $site ), 'what WordPress is given: the due event' );
		$this->assertSame( array(), HeldCron::notice_in( $site ), 'and no notice that cron does not run' );

		// One judgment (Paths::positively_gone()): the swap's, the WP-CLI guard's and the warnings' is the same.
		$this->assertSame( array( Maintenance::NONE, '' ), Maintenance::held_evidence( $site ) );
		$this->assertFalse( Maintenance::held_in( $site ) );
		$this->assertSame( Maintenance::NONE, ( new Maintenance( $site, Maintenance::new_mark() ) )->state(), 'what the swap reads before it writes' );
		$this->assertFalse( Maintenance::code_in( $site ) );

		// Evidence given is used as it is: held is held (read again, the files here would let cron start).
		$this->assertTrue( HeldCron::held( $site, array( Maintenance::HELD, Maintenance::BY_DATA ) ) );
		$this->assertTrue( HeldCron::held( $site, array( Maintenance::UNKNOWN, Maintenance::UNTOLD_LISTING ) ), 'what cannot be told counts as held' );
	}

	public function test_in_a_directory_that_cannot_be_listed_a_file_that_is_there_still_holds_cron(): void {
		$this->can_hide();

		// The site held as the swap holds it: SwapStep::web_files() makes the Maintenance, put()s the time, hold()s.
		$held = $this->site( 'held' );
		$file = new Maintenance( $held, Maintenance::new_mark(), hash( 'sha256', 'a runtime' ) );
		$file->put( time() );
		$file->hold();
		chmod( $held, 0111 );
		$this->assertSame( array( Maintenance::HELD, Maintenance::BY_DATA ), Maintenance::held_evidence( $held ) );
		$this->assertTrue( HeldCron::held( $held ) );
		$this->assertSame( array(), HeldCron::ready_in( self::due_events(), $held ), 'no event is ready' );
		$this->assertSame( HeldCron::said(), HeldCron::notice_in( $held )['message'] ?? null );
		$this->assertFalse( HeldCron::notice_in( $held )['dismissible'] ?? null );

		// .maintenance alone, this plugin's code: its data file is positively not there (looked up by name), so the
		// code answers every request with nothing to let it lapse; held.
		$code = $this->site( 'code' );
		$this->assertNotFalse( file_put_contents( $code . DIRECTORY_SEPARATOR . Maintenance::FILE, Maintenance::CODE ) );
		chmod( $code, 0111 );
		$this->assertSame( array( Maintenance::HELD, Maintenance::BY_CODE ), Maintenance::held_evidence( $code ) );
		$this->assertTrue( HeldCron::held( $code ), 'a file that is there is not "neither file"' );

		// The data file alone, a link (to nothing): it is there, as lstat() sees it.
		$link = $this->site( 'link' );
		$this->assertTrue( symlink( $this->root . DIRECTORY_SEPARATOR . 'nowhere', $link . DIRECTORY_SEPARATOR . Maintenance::DATA ) );
		chmod( $link, 0111 );
		$this->assertSame( array( Maintenance::UNKNOWN, Maintenance::UNTOLD_DATA ), Maintenance::held_evidence( $link ) );
		$this->assertTrue( HeldCron::held( $link ) );
	}

	public function test_a_directory_that_cannot_be_entered_or_that_lists_a_name_differing_by_case_still_holds_cron(): void {
		$this->can_hide();

		// Cannot be entered: lstat() of a name in it finds nothing whether the file is there or not.
		$shut = $this->site( 'shut' );
		chmod( $shut, 0 );
		$this->assertFalse( @lstat( $shut . DIRECTORY_SEPARATOR . '.' ), 'the directory cannot be entered' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$this->assertSame( array( Maintenance::UNKNOWN, Maintenance::UNTOLD_LISTING ), Maintenance::held_evidence( $shut ) );
		$this->assertTrue( HeldCron::held( $shut ) );

		// Listed, with a name that differs from .maintenance only by case (a case-insensitive file system would read
		// it): the listing told, and what it told stands.
		$case = $this->site( 'case' );
		$this->assertNotFalse( file_put_contents( $case . DIRECTORY_SEPARATOR . strtoupper( Maintenance::FILE ), Maintenance::CODE ) );
		if ( false !== @lstat( $case . DIRECTORY_SEPARATOR . Maintenance::FILE ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->markTestSkipped( 'A case-insensitive file system.' );
		}
		$this->assertSame( array( Maintenance::UNKNOWN, Maintenance::UNTOLD_FILE ), Maintenance::held_evidence( $case ) );
		$this->assertTrue( HeldCron::held( $case ), 'the directory can be listed: the exception is not for it' );
	}

	/**
	 * An event that is due, as a filter before the rule could give it (no cron option is read).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function due_events(): array {
		return array( 1700000000 => array( 'wpcheckpoint_test_hook' => array() ) );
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
}
