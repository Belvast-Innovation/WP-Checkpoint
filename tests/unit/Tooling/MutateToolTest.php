<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use WPCheckpoint\Tests\Fixtures\ExpectedPath;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use WPCheckpoint\Tests\Fixtures\SandboxGit;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The mutation tool (bin/mutate.php), in a repository of its own in a sandbox, with a stand-in for the tests that
 * records what it saw and fails when it sees the mutated text: it refuses a working tree that is not clean (and leaves
 * it as it is), runs each mutation with its file changed, writes the file back byte for byte, tells caught from
 * survived, and does not run a mutation whose text is not found once or that does not pass php -l. A result other than
 * caught prints the command's exit status and its whole output, standard output and standard error apart.
 */
final class MutateToolTest extends TestCase {

	/** @var string The sandbox; '' before set_up() made it. */
	private $sandbox = '';

	/** @var string The repository in the sandbox. */
	private $repo = '';

	/** The file the mutations change, with no newline at its end and a CRLF inside (written back as it was). */
	const ORIGINAL = "<?php\r\nreturn 1; // one";

	/** The moment the tool is given for its files' names. */
	const TIME = '20010101T000000Z';

	protected function set_up(): void {
		parent::set_up();
		if ( 'Windows' === PHP_OS_FAMILY || ! SandboxGit::available() ) {
			$this->markTestSkipped( 'Needs git and a POSIX shell.' );
		}
		$this->sandbox = Sandbox::make( 'mutate-tool' );
		$this->repo    = $this->sandbox . '/repo';
		mkdir( $this->repo . '/src', 0755, true );
		file_put_contents( $this->repo . '/src/a.php', self::ORIGINAL );
		file_put_contents( $this->repo . '/.gitignore', "/build/\n" );
		// The stand-in for the tests: records what src/a.php held while it ran, fails when it holds "return 2"; writes two
		// lines to each of its outputs, and leaves no log (exit 3) for "nolog".
		file_put_contents(
			$this->repo . '/check.php',
			'<?php
$name = (string) getenv( "MUTATION" );
@mkdir( "build" );
file_put_contents( "build/seen-" . $name . ".txt", file_get_contents( "src/a.php" ) );
fwrite( STDOUT, "stand-in stdout of " . $name . "\nits second stdout line\n" );
fwrite( STDERR, "stand-in stderr of " . $name . "\nits second stderr line\n" );
if ( "nolog" === $name ) { exit( 3 ); }
$fail = false !== strpos( file_get_contents( "src/a.php" ), "return 2" );
file_put_contents( $argv[1], "<?xml version=\"1.0\"?><testsuites><testsuite><testcase name=\"test_a\">" . ( $fail ? "<failure>test_a\nreturns two</failure>" : "" ) . "</testcase></testsuite></testsuites>" );
exit( $fail ? 1 : 0 );
'
		);
		$this->git( 'init -q' );
		$this->git( 'add -A' );
		$this->git( 'commit -q -m start' );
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
	 * Run the tool on a spec of these mutations.
	 *
	 * @param array<int, array<string, string>> $mutations Mutations.
	 * @return array{code: int, out: string}
	 */
	private function mutate( array $mutations, string $time = self::TIME ): array {
		$spec = $this->sandbox . '/spec.json';
		file_put_contents(
			$spec,
			(string) json_encode(
				array(
					'command'   => escapeshellarg( PHP_BINARY ) . ' check.php {junit}',
					'mutations' => $mutations,
				)
			)
		);
		// The tool asks git for the repository it is in: started as git commands of a test are.
		$run = SandboxGit::command( $this->repo . '/src', array( PHP_BINARY, dirname( __DIR__, 3 ) . '/bin/mutate.php', $spec ), '' === $time ? array() : array( 'WPCHECKPOINT_MUTATE_TIME' => $time ) );
		return array(
			'code' => $run['code'],
			'out'  => $run['stdout'] . $run['stderr'],
		);
	}

	/**
	 * The stamp the tool puts in its files' names: the commit checked out and the moment it was given.
	 */
	private function stamp( string $time = self::TIME ): string {
		return $this->git( 'rev-parse --short HEAD' ) . '-' . $time;
	}

	private function seen( string $name ): ?string {
		$path = $this->repo . '/build/seen-' . $name . '.txt';
		return is_file( $path ) ? (string) file_get_contents( $path ) : null;
	}

	public function test_it_runs_each_mutation_on_the_changed_file_tells_caught_from_survived_and_writes_the_file_back(): void {
		$run = $this->mutate(
			array(
				array(
					'name' => 'two',
					'file' => 'src/a.php',
					'old'  => 'return 1;',
					'new'  => 'return 2;',
				),
				array(
					'name' => 'comment',
					'file' => 'src/a.php',
					'old'  => '// one',
					'new'  => '// uno',
				),
			)
		);
		$this->assertSame( 1, $run['code'], $run['out'] );
		$this->assertStringContainsString( "two: caught:\n    test_a: returns two", $run['out'] );
		$this->assertStringContainsString( 'comment: SURVIVED', $run['out'] );
		$this->assertSame( "<?php\r\nreturn 2; // one", $this->seen( 'two' ), 'the tests ran on the mutated file' );
		$this->assertSame( "<?php\r\nreturn 1; // uno", $this->seen( 'comment' ) );
		$this->assertSame( self::ORIGINAL, file_get_contents( $this->repo . '/src/a.php' ), 'written back byte for byte' );
		$this->assertSame( '', $this->git( 'status --porcelain' ) );
		$this->assertStringContainsString( 'The working tree is as it was at the start.', $run['out'] );
	}

	public function test_all_caught_is_a_success(): void {
		$run = $this->mutate(
			array(
				array(
					'name' => 'two',
					'file' => 'src/a.php',
					'old'  => 'return 1;',
					'new'  => 'return 2;',
				),
			)
		);
		$this->assertSame( 0, $run['code'], $run['out'] );
		$this->assertSame( self::ORIGINAL, file_get_contents( $this->repo . '/src/a.php' ) );
	}

	public function test_it_refuses_a_tree_that_is_not_clean_and_leaves_it_as_it_is(): void {
		$uncommitted = "<?php\nreturn 1; // work not committed yet";
		file_put_contents( $this->repo . '/src/a.php', $uncommitted );
		$run = $this->mutate(
			array(
				array(
					'name' => 'two',
					'file' => 'src/a.php',
					'old'  => 'return 1;',
					'new'  => 'return 2;',
				),
			)
		);
		$this->assertSame( 2, $run['code'], $run['out'] );
		$this->assertStringContainsString( 'The working tree is not clean', $run['out'] );
		$this->assertSame( $uncommitted, file_get_contents( $this->repo . '/src/a.php' ), 'the uncommitted work is still there' );
		$this->assertNull( $this->seen( 'two' ), 'nothing ran' );
	}

	public function test_a_mutation_not_found_once_or_failing_php_l_is_not_run_and_one_with_no_log_says_so(): void {
		$run = $this->mutate(
			array(
				array(
					'name' => 'missing',
					'file' => 'src/a.php',
					'old'  => 'return 3;',
					'new'  => 'return 4;',
				),
				array(
					'name' => 'broken',
					'file' => 'src/a.php',
					'old'  => 'return 1;',
					'new'  => 'return 1',
				),
				array(
					'name' => 'nolog',
					'file' => 'src/a.php',
					'old'  => 'return 1;',
					'new'  => 'return 2;',
				),
			)
		);
		$this->assertSame( 1, $run['code'], $run['out'] );
		$this->assertStringContainsString( 'missing: not run: its text is found 0 times, not once', $run['out'] );
		$this->assertStringContainsString( 'broken: not run: php -l fails', $run['out'] );
		$this->assertNull( $this->seen( 'missing' ) );
		$this->assertNull( $this->seen( 'broken' ) );
		$this->assertStringContainsString( 'nolog: no result: the command left no JUnit log (exit 3)', $run['out'] );
		$this->assertNotNull( $this->seen( 'nolog' ), 'the control: the stand-in ran for a mutation that was run' );
		$this->assertSame( self::ORIGINAL, file_get_contents( $this->repo . '/src/a.php' ) );
		$this->assertSame( '', $this->git( 'status --porcelain' ) );
	}

	public function test_a_result_other_than_caught_prints_the_exit_status_and_the_whole_output_each_stream_apart(): void {
		$run = $this->mutate(
			array(
				array(
					'name' => 'nolog',
					'file' => 'src/a.php',
					'old'  => 'return 1;',
					'new'  => 'return 2;',
				),
				array(
					'name' => 'comment',
					'file' => 'src/a.php',
					'old'  => '// one',
					'new'  => '// uno',
				),
				array(
					'name' => 'two',
					'file' => 'src/a.php',
					'old'  => 'return 1;',
					'new'  => 'return 2;',
				),
			)
		);
		$this->assertSame( 1, $run['code'], $run['out'] );
		$out   = $this->sandbox . '/wp-checkpoint-test-output'; // Beside the repository, outside it.
		$stamp = $this->stamp();
		foreach ( array(
			'nolog'   => 3,
			'comment' => 0,
		) as $name => $status ) {
			$stdout = ExpectedPath::slashed( $out, "mutate-{$name}-{$stamp}.stdout.txt" );
			$stderr = ExpectedPath::slashed( $out, "mutate-{$name}-{$stamp}.stderr.txt" );
			$this->assertStringContainsString(
				"-- {$name}: exit status {$status}\n-- {$name}: standard output ({$stdout}):\nstand-in stdout of {$name}\nits second stdout line\n-- {$name}: standard error ({$stderr}):\nstand-in stderr of {$name}\nits second stderr line\n-- {$name}: end of the output\n",
				$run['out'],
				$name . ': the exit status and both outputs whole, apart'
			);
			$this->assertSame( "stand-in stdout of {$name}\nits second stdout line\n", file_get_contents( "{$out}/mutate-{$name}-{$stamp}.stdout.txt" ), $name . ': standard output kept, without standard error' );
			$this->assertSame( "stand-in stderr of {$name}\nits second stderr line\n", file_get_contents( "{$out}/mutate-{$name}-{$stamp}.stderr.txt" ), $name . ': standard error kept, without standard output' );
		}
		$this->assertStringContainsString( 'nolog: no result: the command left no JUnit log (exit 3); its output is printed above and kept in ' . ExpectedPath::slashed( $out, "mutate-nolog-{$stamp}.stdout.txt" ) . ' and ' . ExpectedPath::slashed( $out, "mutate-nolog-{$stamp}.stderr.txt" ), $run['out'] );
		$this->assertStringContainsString( 'comment: SURVIVED: no test failed; its output is printed above and kept in ' . ExpectedPath::slashed( $out, "mutate-comment-{$stamp}.stdout.txt" ) . ' and ' . ExpectedPath::slashed( $out, "mutate-comment-{$stamp}.stderr.txt" ), $run['out'] );
		// A caught mutation's output is kept, not printed: the control is that the same text is in its file.
		$this->assertStringContainsString( 'stand-in stdout of two', (string) file_get_contents( "{$out}/mutate-two-{$stamp}.stdout.txt" ) );
		$this->assertStringNotContainsString( 'stand-in stdout of two', $run['out'] );
		$this->assertStringNotContainsString( '-- two:', $run['out'] );
		$this->assertSame( '', $this->git( 'status --porcelain' ), 'the output files are outside the repository' );
		$this->assertSame( array(), (array) glob( $this->repo . '/build/mutate-*' ), 'none of them in it' );
	}

	public function test_the_files_of_a_run_carry_the_commit_and_the_moment_and_no_run_writes_over_anothers(): void {
		$two   = array(
			array(
				'name' => 'two',
				'file' => 'src/a.php',
				'old'  => 'return 1;',
				'new'  => 'return 2;',
			),
		);
		$out   = $this->sandbox . '/wp-checkpoint-test-output';
		$stamp = $this->stamp();
		$names = static function () use ( $out ): array {
			$names = array_values( array_diff( (array) scandir( $out ), array( '.', '..' ) ) );
			sort( $names );
			return $names;
		};
		$run   = $this->mutate( $two );
		$this->assertSame( 0, $run['code'], $run['out'] );
		$this->assertStringContainsString( 'Result files of this run: ' . $stamp . ' in their names', $run['out'] );
		$this->assertSame( array( "junit-mut-two-{$stamp}.xml", "mutate-two-{$stamp}.stderr.txt", "mutate-two-{$stamp}.stdout.txt" ), $names() );
		$log = (string) file_get_contents( "{$out}/junit-mut-two-{$stamp}.xml" );
		$this->assertStringContainsString( 'returns two', $log, 'the control: the log the result was read from' );

		// The same commit at the same moment: not run, and the first run's files are as they were.
		file_put_contents( $this->repo . '/build/seen-two.txt', 'not seen again' );
		$again = $this->mutate( $two );
		$this->assertSame( 1, $again['code'], $again['out'] );
		$this->assertStringContainsString( 'two: not run: ' . ExpectedPath::slashed( $out, "junit-mut-two-{$stamp}.xml" ) . ' is there already', $again['out'] );
		$this->assertSame( 'not seen again', $this->seen( 'two' ), 'the command did not run' );
		$this->assertSame( $log, file_get_contents( "{$out}/junit-mut-two-{$stamp}.xml" ) );
		$this->assertSame( self::ORIGINAL, file_get_contents( $this->repo . '/src/a.php' ), 'and the file is as it was' );

		// Another moment: files of its own beside them; the clock's own moment has the same shape.
		$this->assertSame( 0, $this->mutate( $two, '20010101T000001Z' )['code'] );
		$this->assertSame( 0, $this->mutate( $two, '' )['code'] );
		$this->assertCount( 9, $names() );
		$this->assertCount( 3, preg_grep( '/\Ajunit-mut-two-' . preg_quote( $this->stamp( '' ), '/' ) . '\d{8}T\d{6}Z\.xml\z/', $names() ) );

		// A command that names its log for bin/test-integration.sh must hand it the stamp.
		$spec = $this->sandbox . '/spec.json';
		file_put_contents(
			$spec,
			(string) json_encode(
				array(
					'command'   => 'sh bin/test-integration.sh --log-junit {junit_name}',
					'mutations' => $two,
				)
			)
		);
		$refused = SandboxGit::command( $this->repo, array( PHP_BINARY, dirname( __DIR__, 3 ) . '/bin/mutate.php', $spec ) );
		$this->assertSame( 2, $refused['code'] );
		$this->assertStringContainsString( 'WPCHECKPOINT_TEST_STAMP={stamp}', $refused['stderr'] );
	}

	public function test_a_command_in_wp_env_is_handed_the_stamp_and_its_log_is_read_under_the_name_with_it(): void {
		// The stand-in for bin/test-integration.sh in a container: writes the log it was named with the stamp it was handed in the name.
		file_put_contents(
			$this->repo . '/named.php',
			'<?php
$stamp = (string) getenv( "WPCHECKPOINT_TEST_STAMP" );
$fail  = false !== strpos( file_get_contents( "src/a.php" ), "return 2" );
file_put_contents( $argv[1] . "/" . str_replace( ".xml", "-" . $stamp . ".xml", $argv[2] ), "<?xml version=\"1.0\"?><testsuites><testsuite><testcase name=\"test_a\">" . ( $fail ? "<failure>test_a\nreturns two</failure>" : "" ) . "</testcase></testsuite></testsuites>" );
exit( $fail ? 1 : 0 );
'
		);
		$this->git( 'add named.php' );
		$this->git( 'commit -q -m named' );
		$out  = $this->sandbox . '/wp-checkpoint-test-output';
		$spec = $this->sandbox . '/spec.json';
		file_put_contents(
			$spec,
			(string) json_encode(
				array(
					'command'   => 'WPCHECKPOINT_TEST_STAMP={stamp} ' . escapeshellarg( PHP_BINARY ) . ' named.php ' . escapeshellarg( $out ) . ' {junit_name}',
					'mutations' => array(
						array(
							'name' => 'two',
							'file' => 'src/a.php',
							'old'  => 'return 1;',
							'new'  => 'return 2;',
						),
					),
				)
			)
		);
		$run = SandboxGit::command( $this->repo, array( PHP_BINARY, dirname( __DIR__, 3 ) . '/bin/mutate.php', $spec ), array( 'WPCHECKPOINT_MUTATE_TIME' => self::TIME ) );
		$this->assertSame( 0, $run['code'], $run['stdout'] . $run['stderr'] );
		$this->assertStringContainsString( "two: caught:\n    test_a: returns two", $run['stdout'] );
		$this->assertFileExists( $out . '/junit-mut-two-' . $this->stamp() . '.xml' );
		$this->assertStringContainsString( "'WPCHECKPOINT_TEST_STAMP={stamp} WPCHECKPOINT_TEST_LOOPBACK_HOST=http://tests-wordpress sh bin/test-integration.sh --log-junit {junit_name} --filter '", (string) file_get_contents( dirname( __DIR__, 3 ) . '/bin/mutate.php' ), 'the tool\'s own command for the integration suite does so' );
	}
}
