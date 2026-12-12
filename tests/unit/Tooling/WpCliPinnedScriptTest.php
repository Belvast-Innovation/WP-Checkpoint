<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;
use WPCheckpoint\Tests\Fixtures\Sandbox;

/**
 * bin/wp-cli-pinned.sh, the WP-CLI of a pinned version for the tests that start it: a phar is used only when its
 * SHA-512 is the pinned one. What is fetched with another content is removed and the script fails; what is there
 * with another content is not used by --verify, which fetches nothing; a version that is not pinned is refused.
 *
 * The source and the pins are the test's own (a file in the sandbox, its sum): nothing is fetched from the network.
 */
final class WpCliPinnedScriptTest extends TestCase {

	/** @var string */
	private $sandbox = '';

	/** @var string The served phar's SHA-512, once read. */
	private $sum = '';

	protected function setUp(): void {
		parent::setUp();
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'A POSIX shell script.' );
		}
		foreach ( array( 'sha512sum', 'curl' ) as $tool ) {
			if ( '' === trim( (string) shell_exec( 'command -v ' . $tool ) ) ) {
				$this->markTestSkipped( 'Needs ' . $tool . '.' );
			}
		}
		$this->sandbox = Sandbox::make( 'wp-cli-pinned' );
		mkdir( $this->sandbox . '/output' );
		mkdir( $this->sandbox . '/source' );
		file_put_contents( $this->sandbox . '/source/wp-cli-9.9.9.phar', "#!/bin/sh\necho 'WP-CLI 9.9.9'\n" );
	}

	protected function tearDown(): void {
		if ( '' !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tearDown();
	}

	/**
	 * The SHA-512 of the phar the test's source serves.
	 */
	private function sum(): string {
		if ( '' === $this->sum ) {
			$this->sum = (string) hash_file( 'sha512', $this->sandbox . '/source/wp-cli-9.9.9.phar' );
		}
		return $this->sum;
	}

	/**
	 * Run the script: its status, standard output and error output.
	 *
	 * @param string[]              $args Arguments.
	 * @param array<string, string> $more More environment variables (the pins, by default the served phar's).
	 * @return array{0: int, 1: string, 2: string}
	 */
	private function pinned( array $args, array $more = array() ): array {
		$pipes   = array();
		$process = proc_open(
			array_merge( array( 'sh', dirname( __DIR__, 3 ) . '/bin/wp-cli-pinned.sh' ), $args ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$this->sandbox,
			$more + array(
				'PATH'                     => (string) getenv( 'PATH' ),
				'WPCHECKPOINT_WP_CLI_PINS' => '9.9.9 ' . $this->sum(),
				'WPCHECKPOINT_WP_CLI_URL'  => 'file://' . $this->sandbox . '/source/wp-cli-%s.phar#%s',
			)
		);
		$this->assertIsResource( $process );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		return array( proc_close( $process ), $out, $err );
	}

	public function test_a_phar_with_the_pinned_sum_is_kept_executable_and_its_directory_said(): void {
		list( $status, $out, $err ) = $this->pinned( array( '9.9.9', $this->sandbox . '/output' ) );
		$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
		$dir = $this->sandbox . '/output/wp-cli/9.9.9';
		$this->assertSame( realpath( $dir ), realpath( trim( $out ) ), 'the directory to put on the PATH' );
		$this->assertTrue( is_executable( $dir . '/wp' ) );
		$this->assertSame( $this->sum(), hash_file( 'sha512', $dir . '/wp' ) );
		$this->assertSame( array( 'wp' ), array_values( array_diff( (array) scandir( $dir ), array( '.', '..' ) ) ), 'nothing else is left there' );

		// There already: checked, and not fetched again (the source is gone).
		rename( $this->sandbox . '/source', $this->sandbox . '/source.away' );
		list( $status, $out, $err ) = $this->pinned( array( '9.9.9', $this->sandbox . '/output' ) );
		$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
		list( $status, $out, $err ) = $this->pinned( array( '--verify', '9.9.9', $this->sandbox . '/output' ) );
		$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
		$this->assertSame( realpath( $dir ), realpath( trim( $out ) ) );
	}

	public function test_what_is_fetched_with_another_sum_is_removed_and_the_script_fails(): void {
		$other = str_repeat( 'a', 128 );
		list( $status, $out, $err ) = $this->pinned( array( '9.9.9', $this->sandbox . '/output' ), array( 'WPCHECKPOINT_WP_CLI_PINS' => '9.9.9 ' . $other ) );
		$this->assertSame( 1, $status, "stdout: {$out}\nstderr: {$err}" );
		$this->assertSame( '', $out, 'no directory is said' );
		$this->assertStringContainsString( 'is not WP-CLI 9.9.9 as pinned (SHA-512 ' . $this->sum() . ' instead of ' . $other . ')', $err, 'both sums are said' );
		$this->assertSame( array(), array_values( array_diff( (array) scandir( $this->sandbox . '/output/wp-cli/9.9.9' ), array( '.', '..' ) ) ), 'nothing of it is left' );
	}

	public function test_a_file_there_with_another_content_is_fetched_again_and_never_passes_the_check(): void {
		list( $status ) = $this->pinned( array( '9.9.9', $this->sandbox . '/output' ) );
		$this->assertSame( 0, $status );
		$file = $this->sandbox . '/output/wp-cli/9.9.9/wp';
		file_put_contents( $file, "#!/bin/sh\necho 'WP-CLI 9.9.9'\necho changed\n" );

		list( $status, $out, $err ) = $this->pinned( array( '--verify', '9.9.9', $this->sandbox . '/output' ) );
		$this->assertSame( 1, $status, "stdout: {$out}\nstderr: {$err}" );
		$this->assertSame( '', $out );
		$this->assertStringContainsString( 'is not WP-CLI 9.9.9 as pinned', $err );
		$this->assertStringContainsString( 'changed', (string) file_get_contents( $file ), 'the check fetches nothing and changes nothing' );

		list( $status, $out, $err ) = $this->pinned( array( '9.9.9', $this->sandbox . '/output' ) );
		$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
		$this->assertSame( $this->sum(), hash_file( 'sha512', $file ), 'fetched again' );
	}

	public function test_what_cannot_be_put_in_place_fails_and_says_no_directory(): void {
		mkdir( $this->sandbox . '/output/wp-cli/9.9.9/wp/kept', 0755, true );
		list( $status, $out, $err ) = $this->pinned( array( '9.9.9', $this->sandbox . '/output' ) );
		$this->assertSame( array( 1, '' ), array( $status, $out ), $err );
		$this->assertStringContainsString( 'could not be removed; nothing was fetched', $err );
		$this->assertDirectoryExists( $this->sandbox . '/output/wp-cli/9.9.9/wp/kept', 'what was there is as it was' );
		$this->assertSame( array( 'wp' ), array_values( array_diff( (array) scandir( $this->sandbox . '/output/wp-cli/9.9.9' ), array( '.', '..' ) ) ) );
	}

	public function test_the_check_fails_for_a_phar_that_is_not_there_or_not_executable(): void {
		list( $status, $out, $err ) = $this->pinned( array( '--verify', '9.9.9', $this->sandbox . '/output' ) );
		$this->assertSame( array( 1, '' ), array( $status, $out ), $err );
		$this->assertStringContainsString( 'No pinned WP-CLI 9.9.9 at ', $err );
		$this->assertStringContainsString( 'sh bin/wp-cli-pinned.sh 9.9.9', $err, 'with what fetches it' );
		$this->assertFileDoesNotExist( $this->sandbox . '/output/wp-cli', 'the check makes nothing' );

		list( $status ) = $this->pinned( array( '9.9.9', $this->sandbox . '/output' ) );
		$this->assertSame( 0, $status );
		chmod( $this->sandbox . '/output/wp-cli/9.9.9/wp', 0644 );
		list( $status, $out, $err ) = $this->pinned( array( '--verify', '9.9.9', $this->sandbox . '/output' ) );
		$this->assertSame( array( 1, '' ), array( $status, $out ), $err );
		$this->assertStringContainsString( 'is not executable', $err );
	}

	public function test_a_version_that_is_not_pinned_and_a_pin_that_is_no_sum_are_refused(): void {
		list( $status, $out, $err ) = $this->pinned( array( '9.9.8', $this->sandbox . '/output' ) );
		$this->assertSame( array( 2, '' ), array( $status, $out ), $err );
		$this->assertStringContainsString( 'WP-CLI 9.9.8 is not pinned here', $err );
		list( $status, $out, $err ) = $this->pinned( array( '9.9.9', $this->sandbox . '/output' ), array( 'WPCHECKPOINT_WP_CLI_PINS' => '9.9.9 abc123' ) );
		$this->assertSame( array( 2, '' ), array( $status, $out ), $err );
		$this->assertStringContainsString( 'is not a SHA-512', $err );
		foreach ( array( array(), array( '../9.9.9', $this->sandbox . '/output' ), array( '9.9.9; id', $this->sandbox . '/output' ), array( '..', $this->sandbox . '/output' ), array( '.9', $this->sandbox . '/output' ), array( '9.', $this->sandbox . '/output' ), array( '9..9', $this->sandbox . '/output' ) ) as $args ) {
			// Pinned, each of them: what refuses them is that they are no version.
			$pins                       = "9.9.9 {$this->sum()}\n../9.9.9 {$this->sum()}\n.. {$this->sum()}\n.9 {$this->sum()}\n9. {$this->sum()}\n9..9 {$this->sum()}";
			list( $status, $out, $err ) = $this->pinned( $args, array( 'WPCHECKPOINT_WP_CLI_PINS' => $pins ) );
			$this->assertSame( array( 2, '' ), array( $status, $out ), implode( ' ', $args ) . ': ' . $err );
			$this->assertStringContainsString( 'Usage:', $err );
		}
		$this->assertSame( array( 'source' ), array_values( array_diff( (array) scandir( $this->sandbox ), array( '.', '..', 'output' ) ) ), 'and nothing was put beside the test output directory' );
		$this->assertFileDoesNotExist( $this->sandbox . '/output/wp-cli', 'nothing was fetched for any of them' );

		list( $status, $out, $err ) = $this->pinned( array( '9.9.9', $this->sandbox . '/no-such-directory' ) );
		$this->assertSame( array( 1, '' ), array( $status, $out ), $err );
		$this->assertStringContainsString( 'is not there', $err );
	}

	public function test_the_script_pins_the_versions_with_the_sums_of_their_releases(): void {
		// Written out here as well: a pin changed in the script alone fails this test, and is looked at.
		$script = (string) file_get_contents( dirname( __DIR__, 3 ) . '/bin/wp-cli-pinned.sh' );
		$this->assertStringContainsString( 'PINS="2.7.1 956b5e3e1a076bd5441c082ee754e3ff4517ec965b93c621f455c2bf5719358c36e67d52f676492700b59d42cacb34a50d382535c035f19da7a0b98bc41860de' . "\n", $script );
		$this->assertStringContainsString( "\n" . '2.12.0 be928f6b8ca1e8dfb9d2f4b75a13aa4aee0896f8a9a0a1c45cd5d2c98605e6172e6d014dda2e27f88c98befc16c040cbb2bd1bfa121510ea5cdf5f6a30fe8832' . "\n", $script );
		$this->assertStringContainsString( "\n" . '3.0.1 1483f4d6e463633adf961044b8dee3d231e74a5b44351cc37705ae42d48314262bd8f026218347211fab8b515d270f678d9665b97359de90c050403c70b6b66d"' . "\n", $script );
		$this->assertStringContainsString( "URL='https://github.com/wp-cli/wp-cli/releases/download/v%s/wp-cli-%s.phar'\n", $script );
	}
}
