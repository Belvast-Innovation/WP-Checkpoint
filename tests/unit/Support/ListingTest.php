<?php

namespace WPCheckpoint\Tests\Unit\Support;

use WPCheckpoint\Support\Listing;
use WPCheckpoint\Tests\Fixtures\ExpectedPath;
use WPCheckpoint\Tests\Fixtures\Permissions;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Listing on real directories: the three results of a listing, what a listed name is, and whether a directory can
 * be entered.
 */
final class ListingTest extends TestCase {

	/** @var string */
	private $root = '';

	/** @var string[] Directories closed to the process, to open again before removing. */
	private $closed = array();

	protected function set_up(): void {
		parent::set_up();
		$this->root   = Sandbox::make( 'listing' );
		$this->closed = array();
	}

	protected function tear_down(): void {
		foreach ( $this->closed as $dir ) {
			@chmod( $dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- may be gone.
		}
		if ( '' !== $this->root ) {
			Sandbox::remove( $this->root );
		}
		parent::tear_down();
	}

	private function close( string $dir, int $mode ): void {
		$this->closed[] = $dir;
		chmod( $dir, $mode );
	}

	public function test_a_listing_with_names_without_names_and_one_that_cannot_be_made_are_three_results(): void {
		mkdir( $this->root . '/full' );
		touch( $this->root . '/full/a' );
		mkdir( $this->root . '/full/b' );
		mkdir( $this->root . '/none' );
		touch( $this->root . '/file' );

		$full = Listing::of( $this->root . '/full' );
		$this->assertSame( Listing::LISTED, $full->state() );
		$this->assertTrue( $full->listable() );
		$names = $full->names();
		sort( $names );
		$this->assertSame( array( 'a', 'b' ), $names, 'without . and ..' );

		$none = Listing::of( $this->root . '/none' );
		$this->assertSame( Listing::EMPTY, $none->state() );
		$this->assertTrue( $none->listable() );
		$this->assertSame( array(), $none->names() );

		foreach ( array( $this->root . '/missing', $this->root . '/file', '' ) as $path ) {
			$this->assertSame( Listing::UNLISTABLE, Listing::of( $path )->state(), $path );
			$this->assertFalse( Listing::of( $path )->listable(), $path );
		}
	}

	public function test_a_directory_closed_to_listing_is_unlistable_never_empty_and_its_names_are_not_none(): void {
		Permissions::require_enforced();
		foreach ( array( 0311, 0000 ) as $mode ) {
			$dir = $this->root . '/closed-' . decoct( $mode );
			mkdir( $dir );
			touch( $dir . '/inside' );
			$this->close( $dir, $mode );
			$listing = Listing::of( $dir );
			$this->assertSame( Listing::UNLISTABLE, $listing->state(), decoct( $mode ) );
			try {
				$listing->names();
				$this->fail( 'the names of an unlistable directory are no answer' );
			} catch ( \LogicException $e ) {
				$this->assertStringContainsString( 'could not be listed', $e->getMessage() );
			}
		}
		$this->assertSame( Listing::LISTED, Listing::of( $this->root )->state(), 'the control: its parent lists' );
	}

	public function test_a_listed_name_is_told_by_what_it_is_and_unknown_where_it_cannot_be_looked_at(): void {
		Permissions::require_enforced();
		mkdir( $this->root . '/d' );
		touch( $this->root . '/f' );
		$this->assertSame( Listing::DIR, Listing::kind( $this->root . '/d' ) );
		$this->assertSame( Listing::REGULAR, Listing::kind( $this->root . '/f' ) );
		$this->assertSame( Listing::GONE, Listing::kind( $this->root . '/never-there' ), 'its directory lists without it' );
		if ( @symlink( $this->root . '/nowhere', $this->root . '/l' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- probing.
			$this->assertSame( Listing::LINK, Listing::kind( $this->root . '/l' ), 'a link, even to nothing, is not followed' );
		}
		if ( function_exists( 'posix_mkfifo' ) && posix_mkfifo( $this->root . '/p', 0600 ) ) {
			$this->assertSame( Listing::OTHER, Listing::kind( $this->root . '/p' ) );
		}

		// Lists, cannot be entered: its names are there, what each is is not.
		mkdir( $this->root . '/shut' );
		touch( $this->root . '/shut/f' );
		mkdir( $this->root . '/shut/d' );
		$this->close( $this->root . '/shut', 0644 );
		$this->assertContains( 'f', Listing::of( $this->root . '/shut' )->names(), 'the control: it lists' );
		$this->assertSame( Listing::UNKNOWN, Listing::kind( $this->root . '/shut/f' ) );
		$this->assertSame( Listing::UNKNOWN, Listing::kind( $this->root . '/shut/d' ) );
		$this->assertSame( Listing::GONE, Listing::kind( $this->root . '/shut/never-there' ), 'its directory lists without it: that is the evidence' );
	}

	public function test_a_directory_can_be_entered_when_a_path_through_it_resolves(): void {
		Permissions::require_enforced();
		foreach ( array(
			0700 => true,
			0311 => true,
			0644 => false,
			0000 => false,
		) as $mode => $enterable ) {
			$dir = $this->root . '/m-' . decoct( $mode );
			mkdir( $dir );
			$this->close( $dir, $mode );
			$this->assertSame( $enterable, Listing::enterable( $dir ), decoct( $mode ) );
			$this->assertSame( $enterable, Listing::enterable( $dir . '/' ), decoct( $mode ) . ' with a trailing slash' );
		}
		$this->assertFalse( Listing::enterable( $this->root . '/missing' ) );
		$this->assertFalse( Listing::enterable( '' ), 'no directory named is none to enter' );
	}

	public function test_names_of_one_directory_are_told_with_one_listing_of_it(): void {
		Permissions::require_enforced();
		mkdir( $this->root . '/shut' );
		touch( $this->root . '/shut/a' );
		touch( $this->root . '/shut/b' );
		$this->close( $this->root . '/shut', 0644 );
		$listings = array();
		$this->assertSame( Listing::UNKNOWN, Listing::kind( $this->root . '/shut/a', $listings ) );
		$this->assertArrayHasKey( ExpectedPath::slashed( $this->root, 'shut' ), $listings, 'the directory was listed for it' );
		$listings[ $this->root . '/shut' ] = array( '.', '..' ); // As if listed without b: the listing given is the one used.
		$this->assertSame( Listing::GONE, Listing::kind( $this->root . '/shut/b', $listings ) );
	}
}
