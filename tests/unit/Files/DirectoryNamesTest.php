<?php

namespace WPCheckpoint\Tests\Unit\Files;

use WPCheckpoint\Files\DirectoryNames;
use WPCheckpoint\Files\TooManyEntries;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class DirectoryNamesTest extends TestCase {

	/** @var string */
	private $sandbox = '';

	public function set_up(): void {
		parent::set_up();
		$this->sandbox = Sandbox::make( 'names' );
	}

	public function tear_down(): void {
		if ( '' !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tear_down();
	}

	/**
	 * A directory of empty files.
	 *
	 * @param string $name  Its name in the sandbox.
	 * @param int    $count How many.
	 * @return string
	 */
	private function directory( string $name, int $count ): string {
		$dir = $this->sandbox . DIRECTORY_SEPARATOR . $name;
		mkdir( $dir );
		for ( $i = 0; $i < $count; $i++ ) {
			touch( $dir . DIRECTORY_SEPARATOR . sprintf( 'image-%07d-scaled-300x200.jpg', $i ) );
		}
		return $dir;
	}

	/**
	 * The child's answer under a limit of what it holds plus $megabytes.
	 *
	 * @param string $dir       Directory.
	 * @param int    $megabytes Megabytes.
	 * @param string $mode      '': the names as the scan reads them; 'unbounded': without the check; 'scanner': the scan itself.
	 * @return array{exit: int, out: string, err: string}
	 */
	private function child( string $dir, int $megabytes, string $mode = '' ): array {
		$process = proc_open(
			array_merge( array( PHP_BINARY, dirname( __DIR__, 2 ) . '/Fixtures/Files/directory-names-child.php', $dir, (string) $megabytes ), '' === $mode ? array() : array( $mode ) ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		return array(
			'exit' => proc_close( $process ),
			'out'  => trim( $out ),
			'err'  => $err,
		);
	}

	public function test_the_names_are_the_directorys_without_the_dots_and_none_for_one_that_cannot_be_opened(): void {
		$dir = $this->directory( 'few', 5 );
		mkdir( $dir . DIRECTORY_SEPARATOR . 'sub' );
		$names = DirectoryNames::of( $dir );
		$this->assertIsArray( $names );
		sort( $names, SORT_STRING );
		$this->assertSame( array( 'image-0000000-scaled-300x200.jpg', 'image-0000001-scaled-300x200.jpg', 'image-0000002-scaled-300x200.jpg', 'image-0000003-scaled-300x200.jpg', 'image-0000004-scaled-300x200.jpg', 'sub' ), $names );
		$this->assertSame( array(), DirectoryNames::of( $dir . DIRECTORY_SEPARATOR . 'sub' ) );
		$this->assertNull( DirectoryNames::of( $dir . DIRECTORY_SEPARATOR . 'not-there' ) );
		$this->assertNull( DirectoryNames::of( $dir . DIRECTORY_SEPARATOR . 'image-0000000-scaled-300x200.jpg' ), 'a file' );
		$this->assertNull( DirectoryNames::of( '' ), 'never the working directory' );
	}

	public function test_the_reading_stops_and_names_the_directory_when_the_limit_leaves_too_little(): void {
		$dir = $this->directory( 'many', 3000 );
		// The control: with room, and without a limit, all of them.
		$this->assertCount( 3000, DirectoryNames::of( $dir, memory_get_usage( true ) + DirectoryNames::HEADROOM + 64 * 1048576 ) );
		$this->assertCount( 3000, DirectoryNames::of( $dir, -1 ) );
		$this->assertCount( 3000, DirectoryNames::of( $dir, 0 ), 'a limit that could not be read is none' );
		// No more free than the headroom: the first look, after CHECK_EVERY names, finds too little.
		$limit = memory_get_usage( true ) + DirectoryNames::HEADROOM;
		try {
			DirectoryNames::of( $dir, $limit );
			$this->fail( 'the reading went on' );
		} catch ( TooManyEntries $e ) {
			$this->assertStringContainsString( $dir, $e->getMessage() );
			$this->assertStringContainsString( 'over ' . DirectoryNames::CHECK_EVERY . ')', $e->getMessage() );
			$this->assertStringContainsString( '(' . (int) round( $limit / 1048576 ) . ' MB)', $e->getMessage() );
			$this->assertStringContainsString( 'Raise memory_limit, or exclude that directory', $e->getMessage() );
		}
		// A directory with fewer names than one look is never held against the limit.
		$this->assertCount( 5, DirectoryNames::of( $this->directory( 'few', 5 ), $limit ) );
	}

	public function test_under_a_real_limit_a_large_directory_is_listed_or_refused_and_never_ends_the_process(): void {
		$count = 40000;
		$dir   = $this->directory( 'large', $count );
		$said  = array();
		foreach ( array( 9, 10, 12, 14, 16, 20, 24, 32, 48 ) as $megabytes ) {
			$child = $this->child( $dir, $megabytes );
			$told  = sprintf( "%d MB: exit %d\nstdout: %s\nstderr: %s", $megabytes, $child['exit'], substr( $child['out'], -300 ), substr( $child['err'], -300 ) );
			$this->assertSame( 0, $child['exit'], $told );
			$this->assertMatchesRegularExpression( '/\A(listed ' . $count . '|too many \d+)\z/', $child['out'], $told );
			$said[ $megabytes ] = 0 === strpos( $child['out'], 'listed' ) ? 'listed' : 'refused';
		}
		$this->assertContains( 'refused', $said, 'the control: some of these limits are too little for it: ' . wp_json_encode_or_export( $said ) );
		$this->assertContains( 'listed', $said, 'the control: and some are enough: ' . wp_json_encode_or_export( $said ) );
		// The control: under a limit the check refuses, reading without the check ends the process with PHP's error.
		$least = (int) array_search( 'refused', $said, true );
		$child = $this->child( $dir, $least, 'unbounded' );
		$this->assertNotSame( 0, $child['exit'], 'without the check: ' . $child['out'] );
		$this->assertStringContainsString( 'Allowed memory size', $child['out'] . $child['err'] );
		// The scan reads its directories this way: under that limit it says the same, and under the most it lists.
		$child = $this->child( $dir, $least, 'scanner' );
		$this->assertSame( 0, $child['exit'], $child['out'] . $child['err'] );
		$this->assertMatchesRegularExpression( '/\Atoo many \d+\z/', $child['out'], $child['err'] );
		$child = $this->child( $dir, 48, 'scanner' );
		$this->assertSame( 'scanned ' . $count, $child['out'], 'the control: ' . $child['err'] );
	}
}

/**
 * A value as text for a failure message.
 *
 * @param mixed $value Value.
 * @return string
 */
function wp_json_encode_or_export( $value ): string {
	return (string) json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- no WordPress in the unit suite.
}
