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
		// The stamp is handed to bin/test-integration.sh, which puts it in the name of the log: junit-<step>-<stamp>.xml.
		$end = 'WPCHECKPOINT_TEST_LOOPBACK_HOST=http://tests-wordpress WPCHECKPOINT_TEST_STAMP=' . $stamp . ' sh bin/test-integration.sh ';
		$this->assertSame(
			array(
				$start . self::OLD . $end . '--log-junit junit-single.xml',
				$start . 'WP_TESTS_MULTISITE=1 ' . self::OLD . $end . '--log-junit junit-ms.xml',
				$start . 'WPCHECKPOINT_TEST_WP_CLI=2.12.0 ' . self::OLD . $end . '--group wp-cli --log-junit junit-cli-2.12.0.xml',
				$start . 'WPCHECKPOINT_TEST_WP_CLI=3.0.1 ' . self::OLD . $end . '--group wp-cli --log-junit junit-cli-3.0.1.xml',
			),
			$this->asked()
		);
		$this->assertSame( "2.7.1\n2.12.0\n3.0.1\n", file_get_contents( $this->sandbox . '/pinned' ), 'the phars the steps name, fetched first' );
		$first = strtok( $run['stdout'], "\n" );
		$this->assertSame( 'Older WP-CLI handed to every step: 2.7.1, and the test of the refusal must run (WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI=1).', $first );
		$summary = "Summary of the run " . $stamp . ":\n  single: passed\n  ms: passed\n  cli-2.12.0: passed\n  cli-3.0.1: passed\nEvery step passed (4 of 4).\n";
		$this->assertSame(
			$first . "\nhead " . $sha . "; steps: single ms cli-2.12.0 cli-3.0.1\nsingle status=0\nms status=0\ncli-2.12.0 status=0\ncli-3.0.1 status=0\n" . $summary,
			file_get_contents( $this->out . '/full-run-' . $stamp . '.txt' )
		);
		$this->assertStringEndsWith( $summary, $run['stdout'], 'the summary is the last thing said' );
		$this->assertStringNotContainsString( 'WORKING TREE', $run['stdout'], 'nothing is said of a tree that is the commit' );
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

		// Another commit: its SHA in the names.
		file_put_contents( $this->repo . '/tracked.txt', "changed\n" );
		$this->git( 'commit -q -a -m next' );
		$next = $this->git( 'rev-parse --short HEAD' );
		$this->assertNotSame( $sha, $next, 'the control' );
		$this->assertSame( 0, $this->run_script( array( 'single' ), '20010101T000003Z' )['code'] );
		$this->assertContains( 'single-' . $next . '-20010101T000003Z.txt', $this->names() );
	}

	public function test_a_working_tree_that_is_not_the_commit_is_said_in_the_names_and_loudly_at_the_start_and_the_end(): void {
		$sha  = $this->git( 'rev-parse --short HEAD' );
		$loud = 'THE WORKING TREE IS NOT THE COMMIT ' . $sha . ' (-dirty in every name): what ran is not that commit, and this run is NOT evidence of what the commit does.';
		$time = 0;
		foreach ( array(
			'a tracked file changed'  => 'tracked.txt',
			'a file that is not tracked' => 'new.txt',
		) as $case => $file ) {
			file_put_contents( $this->repo . '/' . $file, "changed\n" );
			$stamp = $sha . '-dirty-2001010' . ( ++$time ) . 'T000000Z';
			$run   = $this->run_script( array( 'single', 'ms' ), substr( $stamp, -16 ) );
			$this->assertSame( 0, $run['code'], $case . ': it runs all the same: ' . $run['stderr'] );
			$this->assertSame( array( 'full-run-' . $stamp . '.txt', 'ms-' . $stamp . '.txt', 'single-' . $stamp . '.txt' ), array_values( (array) preg_grep( '/' . preg_quote( $stamp, '/' ) . '/', $this->names() ) ), $case );
			$this->assertStringContainsString( 'WPCHECKPOINT_TEST_STAMP=' . $stamp . ' ', implode( "\n", $this->asked() ), $case . ': and in the name of each log' );
			foreach ( array( 'the output' => $run['stdout'], 'the status file' => (string) file_get_contents( $this->out . '/full-run-' . $stamp . '.txt' ) ) as $where => $said ) {
				$lines = explode( "\n", rtrim( $said, "\n" ) );
				$this->assertContains( $loud, array_slice( $lines, 0, 3 ), $case . ', ' . $where . ': at the start, a line of its own' );
				$this->assertLessThan( strpos( $said, 'single status=' ), strpos( $said, $loud ), $case . ', ' . $where . ': before any step' );
				$this->assertSame( $loud, $lines[ count( $lines ) - 1 ], $case . ', ' . $where . ': and the last line' );
				$this->assertSame( 2, substr_count( $said, $loud ), $case . ', ' . $where );
			}
			$this->git( 'add ' . $file );
			$this->git( 'commit -q -m ' . $file );
			$sha  = $this->git( 'rev-parse --short HEAD' );
			$loud = 'THE WORKING TREE IS NOT THE COMMIT ' . $sha . ' (-dirty in every name): what ran is not that commit, and this run is NOT evidence of what the commit does.';
		}
		// A file git ignores is not a difference.
		file_put_contents( $this->repo . '/.gitignore', "/ignored.txt\n" );
		$this->git( 'add .gitignore' );
		$this->git( 'commit -q -m ignore' );
		file_put_contents( $this->repo . '/ignored.txt', "anything\n" );
		$run = $this->run_script( array( 'single' ), '20010109T000000Z' );
		$this->assertSame( 0, $run['code'] );
		$this->assertStringNotContainsString( 'WORKING TREE', $run['stdout'] );
		$this->assertContains( 'single-' . $this->git( 'rev-parse --short HEAD' ) . '-20010109T000000Z.txt', $this->names() );
	}

	public function test_a_step_that_fails_fails_the_run_and_the_summary_says_each_steps_result(): void {
		$sha = $this->git( 'rev-parse --short HEAD' );
		// Each place a failure can be in: the first step, one in the middle, the last, every one, and none.
		foreach ( array(
			array( array( 9, 0, 0, 0 ), 1 ),
			array( array( 0, 70, 0, 0 ), 1 ),
			array( array( 0, 0, 0, 1 ), 1 ),
			array( array( 0, 70, 0, 1 ), 1 ),
			array( array( 2, 2, 2, 2 ), 1 ),
			array( array( 0, 0, 0, 0 ), 0 ),
		) as $at => $case ) {
			list( $plan, $code ) = $case;
			$calls               = count( $this->asked() );
			file_put_contents( $this->sandbox . '/plan', str_repeat( "0\n", $calls ) . implode( "\n", $plan ) . "\n" );
			$stamp = $sha . '-2001010' . ( $at + 1 ) . 'T000000Z';
			$run   = $this->run_script( array(), substr( $stamp, -16 ) );
			$this->assertSame( $code, $run['code'], implode( ' ', $plan ) );
			$this->assertCount( $calls + 4, $this->asked(), implode( ' ', $plan ) . ': a failure does not stop the steps after it' );
			$steps   = array( 'single', 'ms', 'cli-2.12.0', 'cli-3.0.1' );
			$summary = 'Summary of the run ' . $stamp . ":\n";
			$failed  = array();
			foreach ( $steps as $i => $step ) {
				if ( 0 === $plan[ $i ] ) {
					$summary .= '  ' . $step . ": passed\n";
				} else {
					$summary .= '  ' . $step . ': FAILED (status ' . $plan[ $i ] . '; ' . $step . '-' . $stamp . ".txt)\n";
					$failed[] = $step;
				}
			}
			$summary .= array() === $failed ? "Every step passed (4 of 4).\n" : 'THE RUN FAILED: ' . count( $failed ) . ' of 4 steps failed (' . implode( ' ', $failed ) . ").\n";
			$this->assertStringEndsWith( $summary, $run['stdout'], implode( ' ', $plan ) );
			$this->assertStringEndsWith( $summary, (string) file_get_contents( $this->out . '/full-run-' . $stamp . '.txt' ), implode( ' ', $plan ) . ': in the status file as well' );
		}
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
