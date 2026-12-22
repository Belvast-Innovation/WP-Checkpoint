<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use WPCheckpoint\Tests\Fixtures\Sandbox;
use WPCheckpoint\Tests\Fixtures\SandboxGit;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * bin/full-run.sh in a repository of its own in the sandbox, with stand-ins for bin/wp-env-run.sh (records what it
 * was asked to run, ends with the status "plan" names for that call) and bin/wp-cli-pinned.sh (records the versions
 * asked for): every step hands the tests the older WP-CLI and says its test must run, unless the switch leaves it
 * out and the first line says so; every file of a run is named after the commit and the moment, and none is written
 * over.
 */
final class FullRunScriptTest extends TestCase {

	private const TIME = '20010101T000000Z';

	private const OLD = 'WPCHECKPOINT_TEST_OLD_WP_CLI=2.7.1 WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI=1 ';

	/** @var string The sandbox; '' before set_up() made it. */
	private $sandbox = '';

	/** @var string The repository in the sandbox. */
	private $repo = '';

	/** @var string The test output directory in the sandbox. */
	private $out = '';

	protected function set_up(): void {
		parent::set_up();
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'A bash script for the development machine.' );
		}
		if ( ! SandboxGit::available() || '' === trim( (string) shell_exec( 'command -v bash' ) ) ) {
			$this->markTestSkipped( 'Needs bash and git.' );
		}
		$this->sandbox = Sandbox::make( 'full-run' );
		$this->repo    = $this->sandbox . '/repo';
		$this->out     = $this->sandbox . '/out';
		mkdir( $this->repo . '/bin', 0755, true );
		copy( dirname( __DIR__, 3 ) . '/bin/full-run.sh', $this->repo . '/bin/full-run.sh' );
		file_put_contents(
			$this->repo . '/bin/wp-env-run.sh',
			"#!/usr/bin/env bash\n" .
			'dir="$(cd "$(dirname "$0")/../.." && pwd)"' . "\n" .
			'n=$(( $(cat "$dir/calls" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$dir/calls"' . "\n" .
			'printf "%s\n" "$*" >> "$dir/args"' . "\n" .
			'echo "output of call $n"' . "\n" .
			'status=$(sed -n "${n}p" "$dir/plan" 2>/dev/null)' . "\n" .
			'exit "${status:-0}"' . "\n"
		);
		file_put_contents(
			$this->repo . '/bin/wp-cli-pinned.sh',
			"#!/bin/sh\n" .
			'dir="$(cd "$(dirname "$0")/../.." && pwd)"' . "\n" .
			'printf "%s\n" "$1" >> "$dir/pinned"' . "\n" .
			'echo "$2/wp-cli/$1"' . "\n"
		);
		chmod( $this->repo . '/bin/wp-env-run.sh', 0755 );
		file_put_contents( $this->repo . '/tracked.txt', "as committed\n" );
		foreach ( array( 'init -q -b main', 'add bin tracked.txt', 'commit -q -m start' ) as $command ) {
			$this->git( $command );
		}
	}

	protected function tear_down(): void {
		if ( '' !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tear_down();
	}

	private function git( string $args ): string {
		$run = SandboxGit::run( $this->repo, $args );
		$this->assertSame( 0, $run['code'], 'git ' . $args . ': ' . $run['stdout'] . $run['stderr'] );
		return rtrim( $run['stdout'] . $run['stderr'], "\n" );
	}

	/**
	 * Run the script from somewhere else than the repository.
	 *
	 * @param string[] $args Arguments.
	 * @param string   $time The moment given to it; '' for the clock's.
	 * @return array{code: int, stdout: string, stderr: string}
	 */
	private function run_script( array $args = array(), string $time = self::TIME ): array {
		$env = array( 'WPCHECKPOINT_TEST_OUTPUT' => $this->out );
		if ( '' !== $time ) {
			$env['WPCHECKPOINT_FULL_RUN_TIME'] = $time;
		}
		return SandboxGit::command( $this->sandbox, array_merge( array( 'bash', $this->repo . '/bin/full-run.sh' ), $args ), $env );
	}

	/**
	 * @return string[] What the stand-in for bin/wp-env-run.sh was asked to run, one call a line.
	 */
	private function asked(): array {
		$file = $this->sandbox . '/args';
		return is_file( $file ) ? explode( "\n", rtrim( (string) file_get_contents( $file ), "\n" ) ) : array();
	}

	/**
	 * @return string[] The names in the test output directory.
	 */
	private function names(): array {
		$names = is_dir( $this->out ) ? array_values( array_diff( (array) scandir( $this->out ), array( '.', '..' ) ) ) : array();
		sort( $names );
		return $names;
	}

	public function test_every_step_hands_the_older_wp_cli_and_says_its_test_must_run(): void {
		$sha = $this->git( 'rev-parse --short HEAD' );
		$run = $this->run_script();
		$this->assertSame( 0, $run['code'], $run['stdout'] . $run['stderr'] );
		$stamp = $sha . '-' . self::TIME;
		$start = 'tests-cli --env-cwd=wp-content/plugins/wp-checkpoint sh -c ';
		$end   = 'WPCHECKPOINT_TEST_LOOPBACK_HOST=http://tests-wordpress sh bin/test-integration.sh ';
		$this->assertSame(
			array(
				$start . self::OLD . $end . '--log-junit junit-single-' . $stamp . '.xml',
				$start . 'WP_TESTS_MULTISITE=1 ' . self::OLD . $end . '--log-junit junit-ms-' . $stamp . '.xml',
				$start . 'WPCHECKPOINT_TEST_WP_CLI=2.12.0 ' . self::OLD . $end . '--group wp-cli --log-junit junit-cli-2.12.0-' . $stamp . '.xml',
				$start . 'WPCHECKPOINT_TEST_WP_CLI=3.0.1 ' . self::OLD . $end . '--group wp-cli --log-junit junit-cli-3.0.1-' . $stamp . '.xml',
			),
			$this->asked()
		);
		$this->assertSame( "2.7.1\n2.12.0\n3.0.1\n", file_get_contents( $this->sandbox . '/pinned' ), 'the phars the steps name, fetched first' );
		$first = strtok( $run['stdout'], "\n" );
		$this->assertSame( 'Older WP-CLI handed to every step: 2.7.1, and the test of the refusal must run (WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI=1).', $first );
		$this->assertSame(
			$first . "\nhead " . $sha . "; steps: single ms cli-2.12.0 cli-3.0.1\nsingle status=0\nms status=0\ncli-2.12.0 status=0\ncli-3.0.1 status=0\nall done\n",
			file_get_contents( $this->out . '/full-run-' . $stamp . '.txt' )
		);
	}

	public function test_the_older_wp_cli_is_left_out_only_by_the_switch_and_the_first_line_says_so(): void {
		$run = $this->run_script( array( '--without-old-wp-cli', 'ms', 'cli-3.0.1' ) );
		$this->assertSame( 0, $run['code'], $run['stdout'] . $run['stderr'] );
		$asked = $this->asked();
		$this->assertCount( 2, $asked, 'the control: the two steps named ran' );
		foreach ( $asked as $call ) {
			$this->assertStringContainsString( ' sh bin/test-integration.sh ', $call, 'the control: a run of the suite' );
			$this->assertStringNotContainsString( 'OLD_WP_CLI', $call );
		}
		$this->assertSame( "3.0.1\n", file_get_contents( $this->sandbox . '/pinned' ), '2.7.1 is not fetched for it' );
		$first = strtok( $run['stdout'], "\n" );
		$this->assertStringStartsWith( 'NO older WP-CLI is handed to the steps (--without-old-wp-cli)', $first );
		$status = array_values( (array) preg_grep( '/\Afull-run-/', $this->names() ) );
		$this->assertCount( 1, $status );
		$this->assertStringStartsWith( $first . "\n", (string) file_get_contents( $this->out . '/' . $status[0] ), 'the status file says it first as well' );
	}

	public function test_the_files_of_a_run_are_named_after_the_commit_and_the_moment_and_none_is_written_over(): void {
		$sha   = $this->git( 'rev-parse --short HEAD' );
		$stamp = $sha . '-' . self::TIME;
		$this->assertSame( 0, $this->run_script( array( 'single' ) )['code'] );
		$this->assertSame( array( 'full-run-' . $stamp . '.txt', 'single-' . $stamp . '.txt' ), $this->names(), 'the junit file is the suite\'s to write: the stand-in writes none' );
		$this->assertSame( "output of call 1\n", file_get_contents( $this->out . '/single-' . $stamp . '.txt' ) );

		// The same commit at the same moment: refused, and nothing ran.
		$again = $this->run_script( array( 'single' ) );
		$this->assertSame( 1, $again['code'] );
		$this->assertStringContainsString( 'full-run-' . $stamp . '.txt is there already; nothing is written over, and nothing ran.', $again['stderr'] );
		$this->assertCount( 1, $this->asked(), 'nothing ran' );
		$this->assertSame( "output of call 1\n", file_get_contents( $this->out . '/single-' . $stamp . '.txt' ), 'as it was' );

		// A junit file under the name a step would write: refused as well.
		$later = $sha . '-20010101T000001Z';
		file_put_contents( $this->out . '/junit-ms-' . $later . '.xml', 'an earlier result' );
		$taken = $this->run_script( array( 'single', 'ms' ), '20010101T000001Z' );
		$this->assertSame( 1, $taken['code'] );
		$this->assertStringContainsString( 'junit-ms-' . $later . '.xml is there already', $taken['stderr'] );
		$this->assertCount( 1, $this->asked(), 'nothing ran' );
		$this->assertSame( 'an earlier result', file_get_contents( $this->out . '/junit-ms-' . $later . '.xml' ) );

		// Another moment: files of its own beside the first run's.
		$this->assertSame( 0, $this->run_script( array( 'single' ), '20010101T000002Z' )['code'] );
		$this->assertContains( 'single-' . $sha . '-20010101T000002Z.txt', $this->names() );
		$this->assertContains( 'single-' . $stamp . '.txt', $this->names() );

		// The clock's own moment has the same shape.
		$this->assertSame( 0, $this->run_script( array( 'single' ), '' )['code'] );
		$this->assertCount( 3, preg_grep( '/\Asingle-' . $sha . '-\d{8}T\d{6}Z\.txt\z/', $this->names() ) );

		// Tracked files changed since the commit: said in the names.
		file_put_contents( $this->repo . '/tracked.txt', "changed\n" );
		$dirty = $this->run_script( array( 'single' ), '20010101T000003Z' );
		$this->assertSame( 0, $dirty['code'], $dirty['stderr'] );
		$this->assertContains( 'single-' . $sha . '-dirty-20010101T000003Z.txt', $this->names(), 'tracked files that differ from the commit are said in the name' );
		// Another commit: its SHA in the names.
		$this->git( 'commit -q -a -m next' );
		$next = $this->git( 'rev-parse --short HEAD' );
		$this->assertNotSame( $sha, $next, 'the control' );
		$this->assertSame( 0, $this->run_script( array( 'single' ), '20010101T000003Z' )['code'] );
		$this->assertContains( 'single-' . $next . '-20010101T000003Z.txt', $this->names() );
	}

	public function test_a_step_that_fails_is_said_and_the_others_still_run(): void {
		file_put_contents( $this->sandbox . '/plan', "0\n70\n0\n1\n" );
		$run = $this->run_script();
		$this->assertSame( 1, $run['code'] );
		$this->assertCount( 4, $this->asked() );
		$this->assertStringContainsString( "single status=0\nms status=70\ncli-2.12.0 status=0\ncli-3.0.1 status=1\nall done\n", $run['stdout'] );
	}

	public function test_what_is_neither_a_step_nor_the_switch_is_refused_before_anything_runs(): void {
		foreach ( array( 'multisite', '--without-old', 'cli-2.7.1', '' ) as $arg ) {
			$run = $this->run_script( array( 'single', $arg ) );
			$this->assertSame( 2, $run['code'], $arg );
			$this->assertStringContainsString( 'Not a step or an option of bin/full-run.sh', $run['stderr'] );
		}
		$this->assertSame( array(), $this->asked(), 'nothing ran' );
		$this->assertSame( array(), $this->names(), 'nothing written' );
		$bad = $this->run_script( array( 'single' ), '2026-12-22 10:15' );
		$this->assertSame( 1, $bad['code'] );
		$this->assertSame( array(), $this->asked() );
		$this->assertSame( 0, $this->run_script( array( 'single' ) )['code'], 'the control: as asked, it runs' );
		$this->assertCount( 1, $this->asked() );
	}
}
