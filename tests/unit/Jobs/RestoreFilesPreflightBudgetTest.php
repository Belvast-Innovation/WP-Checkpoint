<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\RestoreFilesPreflightStep;
use WPCheckpoint\Support\Paths;
use WPCheckpoint\Tests\Fixtures\MemoryBudget;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * A unit of the files preflight's missing phase at its most fits the step's memory budget: what it keeps of directory
 * listings (RestoreFilesPreflightStep::MISSING_UNIT_ENTRIES, then one more directory of MISSING_LISTING_ENTRIES), with
 * names as long as a file system allows, and a directory too large to list read up to where it is given up.
 */
final class RestoreFilesPreflightBudgetTest extends TestCase {

	/** @var string */
	private $root = '';

	protected function set_up(): void {
		parent::set_up();
		$this->root = Sandbox::make( 'missing-budget' );
	}

	protected function tear_down(): void {
		if ( '' !== $this->root ) {
			Sandbox::remove( $this->root );
		}
		parent::tear_down();
	}

	/**
	 * A directory of $count files with names of 240 bytes.
	 */
	private function directory( string $name, int $count ): string {
		$dir = $this->root . '/' . $name;
		mkdir( $dir );
		for ( $i = 0; $i < $count; $i++ ) {
			touch( $dir . '/' . str_pad( (string) $i, 240, 'n' ) );
		}
		return $dir;
	}

	public function test_a_unit_of_paths_through_thousands_of_directories_that_are_not_there_stays_small_and_ends_at_its_cap(): void {
		$there = $this->root . '/there';
		mkdir( $there );
		$paths  = array();
		$places = array();
		for ( $i = 0; $i < RestoreFilesPreflightStep::MISSING_PAGE; $i++ ) {
			// About 4 KB, the longest string a manifest holds: some 2000 directories that are not there, each a look.
			$p            = 'p' . $i;
			$paths[]      = array(
				'p'    => $p,
				'from' => 'unread',
			);
			$places[ $p ] = array(
				'group' => 'uploads',
				'live'  => $there . '/x' . $i . str_repeat( '/a', 2000 ),
			);
		}
		$where = static function ( string $p ) use ( $places ) {
			return $places[ $p ];
		};
		$out   = MemoryBudget::within(
			2 * 1048576,
			static function () use ( $paths, $where ): array {
				return RestoreFilesPreflightStep::judge_page( $paths, 0, RestoreFilesPreflightStep::MISSING_PAGE, RestoreFilesPreflightStep::MISSING_LISTING_ENTRIES, RestoreFilesPreflightStep::MISSING_UNIT_ENTRIES, $where );
			}
		);
		$this->assertGreaterThan( 1, $out['at'], 'the control: more than one path judged' );
		$this->assertLessThan( RestoreFilesPreflightStep::MISSING_PAGE, $out['at'], 'it ends at its cap, before the page is full' );
		$this->assertGreaterThanOrEqual( RestoreFilesPreflightStep::MISSING_UNIT_ENTRIES, $out['read'] );
		$this->assertSame( array(), $out['counted'], 'the directory there lists without them: gone' );
	}

	public function test_a_unit_at_its_most_keeps_its_listings_within_the_step_budget(): void {
		$most = RestoreFilesPreflightStep::MISSING_LISTING_ENTRIES;
		// Listed whole until the unit has read MISSING_UNIT_ENTRIES: as many full directories as that takes, and one more.
		$full = (int) ceil( RestoreFilesPreflightStep::MISSING_UNIT_ENTRIES / $most ) + 1;
		$dirs = array();
		for ( $d = 0; $d < $full; $d++ ) {
			$dirs[] = $this->directory( 'full-' . $d, $most );
		}
		$large    = $this->directory( 'too-large', $most + 1 );
		$listings = array();
		$gone     = MemoryBudget::within(
			// The step's 32 MiB, less what the unit holds besides: the manifest's three lists (256 KiB each, twice) and
			// MISSING_PAGE lines of MISSING (4 KiB paths) at most.
			32 * 1048576 - 6 * 262144 - RestoreFilesPreflightStep::MISSING_PAGE * 4200,
			static function () use ( $dirs, $large, $most, &$listings ): array {
				$out = array();
				foreach ( array_merge( $dirs, array( $large ) ) as $dir ) {
					$out[] = Paths::positively_gone( $dir . '/absent', $listings, $most );
				}
				return $out;
			}
		);
		$this->assertSame( array_merge( array_fill( 0, $full, true ), array( false ) ), $gone, 'each full directory listed whole and found without the name; the larger one not told' );
		$kept = 0;
		foreach ( $listings as $listed ) {
			$kept += null === $listed ? 0 : count( $listed );
		}
		$this->assertSame( $full * $most, $kept, 'the control: every full directory\'s names were kept' );
		$this->assertGreaterThanOrEqual( RestoreFilesPreflightStep::MISSING_UNIT_ENTRIES + $most, $kept, 'at least what a unit may keep at its most' );
	}
}
