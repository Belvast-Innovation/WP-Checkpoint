<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use WPCheckpoint\Tests\Fixtures\Sandbox;
use WPCheckpoint\Tests\Fixtures\SandboxGit;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * bin/wp-env-run.sh against a stand-in npx in the sandbox: tried again only when wp-env failed before it started the
 * command with the closed connection; any other failure, or one after the command started, reported as it is, once.
 * The command is given what the script read of the WordPress test library wp-env mounts: the stand-in's "wp-env
 * status" names a directory of the sandbox as wp-env's, and the checkouts there are repositories made here.
 */
final class WpEnvRunScriptTest extends TestCase {

	/** The line wp-env prints when that connection fails, and the error it names. */
	const CLOSED = "✖ Socket closed before the connection was established\nError [ERR_SOCKET_CLOSED_BEFORE_CONNECTION]: Socket closed before the connection was established";

	/** @var string The sandbox; '' before set_up() made it. */
	private $sandbox = '';

	protected function set_up(): void {
		parent::set_up();
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'A bash script for the development machine.' );
		}
		if ( '' === trim( (string) shell_exec( 'command -v bash' ) ) || '' === trim( (string) shell_exec( 'command -v node' ) ) || ! SandboxGit::available() ) {
			$this->markTestSkipped( 'Needs bash, node and git.' );
		}
		$this->sandbox = Sandbox::make( 'wp-env-run' );
		mkdir( $this->sandbox . '/bin', 0755, true );
		// The stand-in: each call takes the next line of "plan" (what that try does), records its arguments.
		file_put_contents(
			$this->sandbox . '/bin/npx',
			"#!/usr/bin/env bash\n" .
			'dir="$(cd "$(dirname "$0")/.." && pwd)"' . "\n" .
			'if [ "$2" = status ]; then' . "\n" .
			'  s=$(( $(cat "$dir/status-calls" 2>/dev/null || echo 0) + 1 )); echo "$s" > "$dir/status-calls"' . "\n" .
			'  printf "%s\n" "$*" >> "$dir/status-args"' . "\n" .
			'  case "$(sed -n "${s}p" "$dir/status-plan" 2>/dev/null)" in' . "\n" .
			"    closed) printf '%s\\n' " . escapeshellarg( self::CLOSED ) . " >&2; exit 1 ;;\n" .
			"    other) echo 'Error: docker is not running' >&2; exit 1 ;;\n" .
			"    nowhere) echo '{\"status\":\"running\",\"runtime\":\"docker\"}'; exit 0 ;;\n" .
			"  esac\n" .
			'  echo "npm notice run npx"; printf "{\"status\":\"running\",\"installPath\":\"%s\"}\n" "$dir/wp-env"; exit 0' . "\n" .
			"fi\n" .
			'n=$(( $(cat "$dir/calls" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$dir/calls"' . "\n" .
			'printf "%s\n" "$*" >> "$dir/args"' . "\n" .
			'case "$(sed -n "${n}p" "$dir/plan")" in' . "\n" .
			"  closed) printf '%s\\n' " . escapeshellarg( self::CLOSED ) . " >&2; exit 1 ;;\n" .
			"  other) echo 'Error: the containers are not running' >&2; exit 1 ;;\n" .
			"  ok) echo \"ℹ Starting 'cmd' on the tests-cli container.\"; echo 'the command ran'; exit 0 ;;\n" .
			"  failed) echo \"ℹ Starting 'cmd' on the tests-cli container.\"; printf '%s\\n' " . escapeshellarg( self::CLOSED ) . "; echo 'the command failed' >&2; exit 3 ;;\n" .
			"esac\n" .
			"echo 'no plan' >&2; exit 99\n"
		);
		chmod( $this->sandbox . '/bin/npx', 0755 );
		$this->checkout( 'tests-WordPress-PHPUnit', '7.2.0', '{ "name": "WordPress", "version": "7.2.0", "engines": { "node": { "version": ">=24.18.0" } } }' );
	}

	/**
	 * A checkout of the test library as wp-env keeps one: a repository with a commit, a tag at it, a package.json.
	 *
	 * @param string $name    The checkout's directory in wp-env's.
	 * @param string $tag     The tag at the commit; '' for none.
	 * @param string $package The content of package.json; '' for no file.
	 * @return string The checkout.
	 */
	private function checkout( string $name, string $tag, string $package ): string {
		$dir = $this->sandbox . '/wp-env/' . $name;
		mkdir( $dir, 0755, true );
		file_put_contents( $dir . '/readme', $name );
		foreach ( array_filter( array( 'init -q', 'add readme', 'commit -q -m library', '' === $tag ? '' : 'tag ' . $tag ) ) as $args ) {
			$run = SandboxGit::run( $dir, $args );
			$this->assertSame( 0, $run['code'], 'git ' . $args . ': ' . $run['stdout'] . $run['stderr'] );
		}
		if ( '' !== $package ) {
			file_put_contents( $dir . '/package.json', $package );
		}
		return $dir;
	}

	protected function tear_down(): void {
		if ( '' !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tear_down();
	}

	/**
	 * Run the script with a plan of tries.
	 *
	 * @param string[] $plan     What each call of "npx wp-env run" does: closed, other, ok, failed.
	 * @param int      $attempts WPCHECKPOINT_WPENV_ATTEMPTS.
	 * @param string[] $args     The script's arguments.
	 * @param string[] $status   What each call of "npx wp-env status" does: closed, other, nowhere; anything else names wp-env's directory.
	 * @return array{code: int, stdout: string, stderr: string, calls: int, args: string}
	 */
	private function run_script( array $plan, int $attempts = 6, array $args = array( 'tests-cli', '--env-cwd=a dir', 'sh', '-c', 'echo "two words"' ), array $status = array() ): array {
		file_put_contents( $this->sandbox . '/plan', implode( "\n", $plan ) . "\n" );
		file_put_contents( $this->sandbox . '/status-plan', implode( "\n", $status ) . "\n" );
		foreach ( array( 'calls', 'args', 'status-calls', 'status-args' ) as $record ) {
			if ( is_file( $this->sandbox . '/' . $record ) ) {
				Sandbox::remove( $this->sandbox . '/' . $record );
			}
		}
		$run = SandboxGit::command(
			$this->sandbox,
			array_merge( array( 'bash', dirname( __DIR__, 3 ) . '/bin/wp-env-run.sh' ), $args ),
			array(
				'PATH'                             => $this->sandbox . '/bin:' . (string) getenv( 'PATH' ),
				'TMPDIR'                           => $this->sandbox,
				'WPCHECKPOINT_WPENV_ATTEMPTS'      => (string) $attempts,
				'WPCHECKPOINT_WPENV_RETRY_SECONDS' => '0',
			)
		);
		return array(
			'code'   => $run['code'],
			'stdout' => $run['stdout'],
			'stderr' => $run['stderr'],
			'calls'  => (int) @file_get_contents( $this->sandbox . '/calls' ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- none when it never ran.
			'args'   => (string) @file_get_contents( $this->sandbox . '/args' ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
		);
	}

	/**
	 * What a run said, for a failed assertion.
	 *
	 * @param array{code: int, stdout: string, stderr: string, calls: int, args: string} $run Run.
	 * @return string
	 */
	private static function said( array $run ): string {
		return sprintf( "exit %d, %d calls\nstdout: %s\nstderr: %s", $run['code'], $run['calls'], $run['stdout'], $run['stderr'] );
	}

	public function test_a_command_that_runs_is_run_once_with_its_arguments_as_given(): void {
		$run = $this->run_script( array( 'ok' ) );
		$this->assertSame( 0, $run['code'], self::said( $run ) );
		$this->assertSame( 1, $run['calls'], self::said( $run ) );
		$this->assertSame( "wp-env run tests-cli --env-cwd=a dir env WPCHECKPOINT_TEST_LIBRARY_TAG=7.2.0 WPCHECKPOINT_TEST_LIBRARY_PACKAGE=7.2.0 sh -c echo \"two words\"\n", $run['args'] );
		$this->assertStringContainsString( 'the command ran', $run['stdout'] );
		$this->assertSame( '', $run['stderr'], self::said( $run ) );
	}

	public function test_a_connection_closed_before_the_command_started_is_tried_again_until_it_starts(): void {
		$run = $this->run_script( array( 'closed', 'closed', 'ok' ) );
		$this->assertSame( 0, $run['code'], self::said( $run ) );
		$this->assertSame( 3, $run['calls'], self::said( $run ) );
		$this->assertStringContainsString( 'try 1 of 6', $run['stderr'] );
		$this->assertStringContainsString( 'try 2 of 6', $run['stderr'] );
		$this->assertStringContainsString( 'ERR_SOCKET_CLOSED_BEFORE_CONNECTION', $run['stdout'], 'what wp-env said is shown' );
		$this->assertStringContainsString( 'the command ran', $run['stdout'] );
	}

	public function test_a_connection_closed_on_every_try_ends_with_69_and_nothing_run(): void {
		$run = $this->run_script( array( 'closed', 'closed', 'closed', 'ok' ), 3 );
		$this->assertSame( 69, $run['code'], self::said( $run ) );
		$this->assertSame( 3, $run['calls'], 'no more than the tries: ' . self::said( $run ) );
		$this->assertStringContainsString( 'never started the command (3 tries', $run['stderr'] );
	}

	public function test_another_failure_before_the_command_started_is_not_tried_again(): void {
		$run = $this->run_script( array( 'other', 'ok' ) );
		$this->assertSame( 1, $run['code'], self::said( $run ) );
		$this->assertSame( 1, $run['calls'], self::said( $run ) );
		$this->assertStringContainsString( 'the containers are not running', $run['stdout'] );
		$this->assertStringNotContainsString( 'try 1 of', $run['stderr'] );
	}

	public function test_a_failure_after_the_command_started_is_not_tried_again_whatever_it_printed(): void {
		$run = $this->run_script( array( 'failed', 'ok' ) );
		$this->assertSame( 3, $run['code'], 'the command\'s own status: ' . self::said( $run ) );
		$this->assertSame( 1, $run['calls'], 'never run twice: ' . self::said( $run ) );
		$this->assertStringContainsString( 'ERR_SOCKET_CLOSED_BEFORE_CONNECTION', $run['stdout'], 'the control: its output named the error' );
		$this->assertStringContainsString( 'the command failed', $run['stdout'] );
	}

	/**
	 * The two readings a run of the script handed to the command, as they are on wp-env's command line.
	 *
	 * @param array{code: int, stdout: string, stderr: string, calls: int, args: string} $run Run.
	 * @return string
	 */
	private static function handed( array $run ): string {
		return 1 === preg_match( '/ env (WPCHECKPOINT_TEST_LIBRARY_TAG=\S* WPCHECKPOINT_TEST_LIBRARY_PACKAGE=\S*) /', $run['args'], $m ) ? $m[1] : 'nothing handed: ' . $run['args'];
	}

	public function test_the_library_read_is_the_one_of_the_container_s_site(): void {
		$this->checkout( 'WordPress-PHPUnit', '7.1.4', '{ "version": "7.1.4" }' );
		$run = $this->run_script( array( 'ok' ) );
		$this->assertSame( 'WPCHECKPOINT_TEST_LIBRARY_TAG=7.2.0 WPCHECKPOINT_TEST_LIBRARY_PACKAGE=7.2.0', self::handed( $run ), 'the tests site\'s' );
		$this->assertSame( "wp-env status --json\n", (string) file_get_contents( $this->sandbox . '/status-args' ), 'wp-env was asked where its directory is, once' );
		foreach ( array( 'tests-wordpress' => '7.2.0', 'cli' => '7.1.4', 'wordpress' => '7.1.4' ) as $container => $version ) {
			$run = $this->run_script( array( 'ok' ), 6, array( $container, 'wp', 'core', 'version' ) );
			$this->assertSame( 'wp-env run ' . $container . ' env WPCHECKPOINT_TEST_LIBRARY_TAG=' . $version . ' WPCHECKPOINT_TEST_LIBRARY_PACKAGE=' . $version . " wp core version\n", $run['args'], $container );
			$this->assertSame( '', $run['stderr'], self::said( $run ) );
		}
	}

	public function test_the_readings_go_before_the_command_and_after_the_options_of_wp_env_run(): void {
		$given = 'env WPCHECKPOINT_TEST_LIBRARY_TAG=7.2.0 WPCHECKPOINT_TEST_LIBRARY_PACKAGE=7.2.0';
		foreach (
			array(
				'wp-env run tests-cli --env-cwd a/dir --debug ' . $given . " sh -c --filter x\n" => array( 'tests-cli', '--env-cwd', 'a/dir', '--debug', 'sh', '-c', '--filter x' ),
				'wp-env run tests-cli --config other.json -- ' . $given . " wp --info\n" => array( 'tests-cli', '--config', 'other.json', '--', 'wp', '--info' ),
				"wp-env run tests-cli --env-cwd=a\n" => array( 'tests-cli', '--env-cwd=a' ),
				"wp-env run tests-cli\n"             => array( 'tests-cli' ),
			) as $expected => $args
		) {
			$run = $this->run_script( array( 'ok' ), 6, $args );
			$this->assertSame( $expected, $run['args'] );
		}
	}

	public function test_a_reading_that_cannot_be_made_is_handed_on_empty_and_said_and_the_command_still_runs(): void {
		$dir = $this->sandbox . '/wp-env/tests-WordPress-PHPUnit';

		// The control, then a commit after the tag: no tag at what is checked out.
		$this->assertSame( 'WPCHECKPOINT_TEST_LIBRARY_TAG=7.2.0 WPCHECKPOINT_TEST_LIBRARY_PACKAGE=7.2.0', self::handed( $this->run_script( array( 'ok' ) ) ) );
		file_put_contents( $dir . '/readme', 'a branch moved on' );
		foreach ( array( 'add readme', 'commit -q -m later' ) as $args ) {
			$this->assertSame( 0, SandboxGit::run( $dir, $args )['code'] );
		}
		$run = $this->run_script( array( 'ok' ) );
		$this->assertSame( 'WPCHECKPOINT_TEST_LIBRARY_TAG= WPCHECKPOINT_TEST_LIBRARY_PACKAGE=7.2.0', self::handed( $run ) );
		$this->assertSame( 0, $run['code'], self::said( $run ) );
		$this->assertSame( 1, $run['calls'], 'the command ran, once' );
		$this->assertStringContainsString( 'could not be read on the host (tag: none read; package.json: 7.2.0;', $run['stderr'] );

		// Two tags at it: which one was checked out is not said.
		foreach ( array( 'tag 7.2.1', 'tag 7.2.2' ) as $args ) {
			$this->assertSame( 0, SandboxGit::run( $dir, $args )['code'] );
		}
		$this->assertSame( 'WPCHECKPOINT_TEST_LIBRARY_TAG= WPCHECKPOINT_TEST_LIBRARY_PACKAGE=7.2.0', self::handed( $this->run_script( array( 'ok' ) ) ) );

		// A tag that is more than a version's characters is not put on a command line.
		$other = $this->checkout( 'WordPress-PHPUnit', 'a=b', '{ "version": "7.2.0" }' );
		$this->assertSame( 'WPCHECKPOINT_TEST_LIBRARY_TAG= WPCHECKPOINT_TEST_LIBRARY_PACKAGE=7.2.0', self::handed( $this->run_script( array( 'ok' ), 6, array( 'cli', 'wp' ) ) ) );

		// package.json: without a version, not JSON, a version that is more than a version, not there.
		foreach ( array( '{ "name": "WordPress" }', '{ "version": "7.2.0"', '{ "version": "7.2.0 x" }', '{ "version": { "is": "7.2.0" } }' ) as $package ) {
			file_put_contents( $other . '/package.json', $package );
			$this->assertSame( 0, SandboxGit::run( $other, 'tag -f 7.2.0' )['code'] );
			SandboxGit::run( $other, 'tag -d a=b' );
			$run = $this->run_script( array( 'ok' ), 6, array( 'cli', 'wp' ) );
			$this->assertSame( 'WPCHECKPOINT_TEST_LIBRARY_TAG=7.2.0 WPCHECKPOINT_TEST_LIBRARY_PACKAGE=', self::handed( $run ), $package );
			$this->assertStringContainsString( 'could not be read on the host (tag: 7.2.0; package.json: none read;', $run['stderr'] );
		}
		Sandbox::remove( $other . '/package.json' );
		$this->assertSame( 'WPCHECKPOINT_TEST_LIBRARY_TAG=7.2.0 WPCHECKPOINT_TEST_LIBRARY_PACKAGE=', self::handed( $this->run_script( array( 'ok' ), 6, array( 'cli', 'wp' ) ) ) );
	}

	public function test_a_directory_of_wp_env_s_that_is_no_checkout_gives_no_reading_of_a_repository_above_it(): void {
		// wp-env's directory itself a repository with a tag at its commit, the checkout's directory without one of its own.
		Sandbox::remove( $this->sandbox . '/wp-env/tests-WordPress-PHPUnit/.git' );
		file_put_contents( $this->sandbox . '/wp-env/above', 'x' );
		foreach ( array( 'init -q', 'add above', 'commit -q -m above', 'tag 9.9.9' ) as $args ) {
			$this->assertSame( 0, SandboxGit::run( $this->sandbox . '/wp-env', $args )['code'], $args );
		}
		$this->assertSame( '9.9.9', trim( SandboxGit::run( $this->sandbox . '/wp-env/tests-WordPress-PHPUnit', 'tag --points-at HEAD' )['stdout'] ), 'the control: git, asked from there, finds the one above' );
		$run = $this->run_script( array( 'ok' ) );
		$this->assertSame( 'WPCHECKPOINT_TEST_LIBRARY_TAG= WPCHECKPOINT_TEST_LIBRARY_PACKAGE=7.2.0', self::handed( $run ) );
	}

	public function test_wp_env_is_asked_for_its_directory_with_the_same_tries_and_without_an_answer_nothing_is_read(): void {
		$run = $this->run_script( array( 'ok' ), 6, array( 'tests-cli', 'wp' ), array( 'closed', 'closed', 'here' ) );
		$this->assertSame( 'WPCHECKPOINT_TEST_LIBRARY_TAG=7.2.0 WPCHECKPOINT_TEST_LIBRARY_PACKAGE=7.2.0', self::handed( $run ), 'asked again after the closed connection' );
		$this->assertSame( '3', trim( (string) file_get_contents( $this->sandbox . '/status-calls' ) ) );

		foreach (
			array(
				'closed on every try'  => array( array( 'closed', 'closed', 'here' ), 2 ),
				'another failure'      => array( array( 'other', 'here' ), 1 ),
				'no directory named'   => array( array( 'nowhere', 'here' ), 1 ),
			) as $case => $plan
		) {
			$run = $this->run_script( array( 'ok' ), 2, array( 'tests-cli', 'wp' ), $plan[0] );
			$this->assertSame( 'WPCHECKPOINT_TEST_LIBRARY_TAG= WPCHECKPOINT_TEST_LIBRARY_PACKAGE=', self::handed( $run ), $case );
			$this->assertSame( (string) $plan[1], trim( (string) file_get_contents( $this->sandbox . '/status-calls' ) ), $case );
			$this->assertStringContainsString( 'wp-env\'s directory: not named by wp-env status', $run['stderr'], $case );
			$this->assertSame( 0, $run['code'], $case . ': the command ran all the same: ' . self::said( $run ) );
			$this->assertSame( 1, $run['calls'], $case );
		}
	}
}
