<?php

namespace WPCheckpoint\Tests\Unit\Support;

use WPCheckpoint\Support\Paths;
use WPCheckpoint\Tests\Fixtures\Restore\MaintenanceStates;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Paths::positively_gone() below a directory that is there and cannot be listed, on real directories: the look-up by
 * name of the entry under it is the evidence only where every condition holds, each with a test of its own (mode 0111
 * is what 0711 is to a user who is not the directory's owner: it can be entered, not listed):
 * - not Windows (taken for Windows through Paths::replace_windows_for_lstat());
 * - the directory can be entered now (mode 0: it cannot);
 * - the path is one PHP looks up (shorter than PHP_MAXPATHLEN);
 * - the look-up did not fail on open_basedir (a child process under the restriction, a link out of it).
 * What is there stays there: a file, a link to nothing, a name below a file.
 */
final class PathsUnlistedTest extends TestCase {

	/**
	 * The sandbox, '' until made.
	 *
	 * @var string
	 */
	private $root = '';

	protected function set_up(): void {
		parent::set_up();
		$this->root = Sandbox::make( 'paths-unlisted' );
	}

	protected function tear_down(): void {
		Paths::replace_windows_for_lstat( null );
		if ( '' !== $this->root ) {
			$this->open_all( $this->root );
			Sandbox::remove( $this->root );
		}
		parent::tear_down();
	}

	public function test_below_a_directory_that_can_be_entered_and_not_listed_a_name_not_found_is_gone(): void {
		$this->can_hide();
		$site = $this->dir( 'site' );
		$this->assertNotFalse( file_put_contents( $site . '/here', 'x' ) );
		$this->assertTrue( symlink( $this->root . '/nowhere', $site . '/link' ) );

		// The control: listed, the listing tells.
		$this->assertTrue( Paths::positively_gone( $site . '/none' ) );

		chmod( $site, 0111 );
		$this->assertFalse( is_array( @scandir( $site ) ), 'the directory cannot be listed' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$this->assertTrue( Paths::positively_gone( $site . '/none' ), 'not found by its name: gone' );
		$this->assertSame( '', Paths::unseen_why( $site . '/none' ) );
		$this->assertTrue( Paths::positively_gone( $site . '/none/deeper' ), 'nor anything below what is not there' );
		$this->assertFalse( Paths::positively_gone( $site . '/here' ), 'a file that is there' );
		$this->assertFalse( Paths::positively_gone( $site . '/link' ), 'a link to nothing is there' );
		$this->assertFalse( Paths::positively_gone( $site . '/here/x' ), 'below a file: nothing told' );
	}

	public function test_on_windows_a_name_not_found_below_a_directory_that_cannot_be_listed_is_not_told(): void {
		$this->can_hide();
		$site = $this->dir( 'site' );
		chmod( $site, 0111 );
		$this->assertTrue( Paths::positively_gone( $site . '/none' ), 'the control: here it is told' );
		Paths::replace_windows_for_lstat( true );
		$this->assertFalse( Paths::positively_gone( $site . '/none' ), 'there a failed look-up can be a denied one' );
		$this->assertSame( Paths::UNSEEN_WINDOWS, Paths::unseen_why( $site . '/none' ) );
	}

	public function test_below_a_directory_that_cannot_be_entered_a_name_not_found_is_not_told(): void {
		$this->can_hide();
		$shut = $this->dir( 'shut' );
		$open = $this->dir( 'open' );
		chmod( $open, 0111 );
		chmod( $shut, 0 );
		$this->assertTrue( Paths::positively_gone( $open . '/none' ), 'the control: one that can be entered tells' );
		$this->assertFalse( @lstat( $shut . '/.' ), 'the directory cannot be entered' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$this->assertFalse( Paths::positively_gone( $shut . '/none' ) );
		$this->assertSame( Paths::UNSEEN_ENTER, Paths::unseen_why( $shut . '/none' ) );
	}

	public function test_a_path_too_long_to_be_looked_up_is_not_told(): void {
		$this->can_hide();
		// A directory whose own path is just short of what PHP looks up: the path of a name in it is longer, so a
		// look-up of it fails before the file system is asked, whether a file is there or not (one can be, made by a
		// name relative to the directory; none is made here: nothing could remove it by its whole path).
		$dir = $this->root;
		while ( strlen( $dir ) < PHP_MAXPATHLEN - 246 ) {
			$dir .= '/' . str_repeat( 'd', 200 );
			$this->assertTrue( mkdir( $dir ), 'a directory of the chain' );
		}
		$this->assertLessThan( PHP_MAXPATHLEN - 6, strlen( $dir ), 'the directory itself is looked up' );
		$name = str_repeat( 'f', 250 );
		$this->assertGreaterThanOrEqual( PHP_MAXPATHLEN, strlen( $dir . '/' . $name ) );
		chmod( $dir, 0111 );
		$this->assertTrue( Paths::positively_gone( $dir . '/none' ), 'the control: a short name not there is told' );
		$this->assertFalse( Paths::positively_gone( $dir . '/' . $name ), 'a name too long to look up: not told' );
		$this->assertSame( Paths::UNSEEN_LONG, Paths::unseen_why( $dir . '/' . $name ) );
	}

	public function test_under_open_basedir_a_link_out_of_it_is_not_told_and_a_name_not_there_is(): void {
		$this->can_hide();
		$in  = $this->dir( 'in' );
		$out = $this->dir( 'outside' );
		$this->assertTrue( symlink( $out, $in . '/out' ) );
		$cases = array(
			'out'  => $in . '/out',
			'none' => $in . '/none',
		);
		chmod( $in, 0111 );

		// The control: without the restriction the link is found.
		$free = $this->child( $cases, '' );
		$this->assertSame(
			array(
				'out'  => false,
				'none' => true,
			),
			$free['gone']
		);

		$held = $this->child( $cases, $in );
		$this->assertSame(
			array(
				'out'  => false,
				'none' => true,
			),
			$held['gone'],
			'the link is there though its look-up fails on the restriction; a name not there is still told'
		);
		$this->assertSame(
			array(
				'out'  => Paths::UNSEEN_BASEDIR,
				'none' => '',
			),
			$held['why']
		);
	}

	/**
	 * What the child process says for each path, under an open_basedir restriction ('' for none).
	 *
	 * @param array<string, string> $paths   Paths by label.
	 * @param string                $basedir The restriction.
	 * @return array{gone: array<string, bool>, why: array<string, string>}
	 */
	private function child( array $paths, string $basedir ): array {
		$file = $this->root . DIRECTORY_SEPARATOR . 'cases.json';
		file_put_contents( $file, (string) json_encode( $paths ) );
		$output = array();
		$status = 0;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) . '/Fixtures/Support/gone-child.php' ) . ' ' . escapeshellarg( $file ) . ( '' === $basedir ? '' : ' ' . escapeshellarg( $basedir ) ) . ' 2>&1', $output, $status );
		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$result = json_decode( (string) end( $output ), true );
		$this->assertIsArray( $result, implode( "\n", $output ) );
		$this->assertSame( $basedir, $result['open_basedir'] ?? null, 'the child ran under the restriction given' );
		Sandbox::remove( $file );
		return array(
			'gone' => $result['gone'],
			'why'  => $result['why'],
		);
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
	 * Give every directory under one its owner's rights back, so the sandbox can be removed.
	 *
	 * @param string $dir Directory.
	 * @return void
	 */
	private function open_all( string $dir ): void {
		@chmod( $dir, 0755 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		foreach ( (array) @scandir( $dir ) as $name ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$path = $dir . DIRECTORY_SEPARATOR . $name;
			if ( '.' !== $name && '..' !== $name && is_dir( $path ) && ! is_link( $path ) ) {
				$this->open_all( $path );
			}
		}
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
