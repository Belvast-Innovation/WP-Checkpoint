<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use WPCheckpoint\Tests\Fixtures\Sandbox;
use WPCheckpoint\Tests\Fixtures\WindowsOnly;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The tests only Windows runs are checked as run by the Windows job: the list (WindowsOnly::TESTS) is the one the
 * test files give, the check reads each listed test's result and reports one that is not there or is a skip, and the
 * workflow writes the results of every part, hands them to the job main requires and runs the check there.
 */
final class WindowsOnlyTest extends TestCase {

	private const A = 'WPCheckpoint\Tests\Unit\A\ATest';

	/** @var string The sandbox; '' before a test made it. */
	private $sandbox = '';

	protected function tear_down(): void {
		if ( '' !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tear_down();
	}

	private static function root(): string {
		return dirname( __DIR__, 3 );
	}

	/**
	 * A results file as PHPUnit writes it.
	 *
	 * @param array<int, array{0: string, 1: string, 2?: string}> $cases Class, name and what is inside the element
	 *                                                                    ('<skipped/>', a failure; '' when it passed).
	 */
	private static function junit( array $cases ): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n<testsuites>\n  <testsuite name=\"unit\">\n";
		foreach ( $cases as $case ) {
			$inside = $case[2] ?? '';
			$open   = '    <testcase name="' . htmlspecialchars( $case[1], ENT_QUOTES ) . '" class="' . $case[0] . '" classname="' . str_replace( '\\', '.', $case[0] ) . '" assertions="1" time="0.001"';
			$xml   .= '' === $inside ? $open . "/>\n" : $open . ">\n      " . $inside . "\n    </testcase>\n";
		}
		return $xml . "  </testsuite>\n</testsuites>\n";
	}

	public function test_a_listed_test_with_a_result_that_is_not_a_skip_ran(): void {
		$tests = array( self::A => array( 'test_one', 'test_two with data set "b"' ) );
		$ran   = self::junit(
			array(
				array( self::A, 'test_one' ),
				array( self::A, 'test_two with data set "a"', '<skipped/>' ),
				array( self::A, 'test_two with data set "b"' ),
				array( self::A, 'test_other', '<skipped/>' ),
			)
		);
		$this->assertSame( array(), WindowsOnly::problems( array( $ran ), $tests ), 'skips of tests not listed, and of another data set, are not its matter' );
		$failed = self::junit( array( array( self::A, 'test_one', '<failure type="x">no</failure>' ), array( self::A, 'test_two with data set "b"' ) ) );
		$this->assertSame( array(), WindowsOnly::problems( array( $failed ), $tests ), 'a failure is a result: the part that ran it fails for it' );
	}

	public function test_a_listed_test_that_was_skipped_or_has_no_result_is_reported(): void {
		$tests = array( self::A => array( 'test_one' ) );
		$this->assertSame(
			array( self::A . '::test_one: skipped (test_one).' ),
			WindowsOnly::problems( array( self::junit( array( array( self::A, 'test_one', '<skipped/>' ) ) ) ), $tests )
		);
		$this->assertSame(
			array( self::A . '::test_one: no result; it did not run.' ),
			WindowsOnly::problems( array( self::junit( array( array( self::A, 'test_one_more' ), array( self::A . 'Other', 'test_one' ) ) ) ), $tests ),
			'a longer name, and the same name in another class, are other tests'
		);
		$this->assertSame( array( self::A . '::test_one: no result; it did not run.' ), WindowsOnly::problems( array(), $tests ) );
		// Every data set of a method counts.
		$sets = self::junit( array( array( self::A, 'test_one with data set #0' ), array( self::A, 'test_one with data set #1', '<skipped/>' ) ) );
		$this->assertSame( array( self::A . '::test_one: skipped (test_one with data set #1).' ), WindowsOnly::problems( array( $sets ), $tests ) );
		// One data set named: the others are not looked at, that one is.
		$named = array( self::A => array( 'test_one with data set "b"' ) );
		$this->assertSame( array(), WindowsOnly::problems( array( self::junit( array( array( self::A, 'test_one with data set "a"', '<skipped/>' ), array( self::A, 'test_one with data set "b"' ) ) ) ), $named ), 'the control' );
		$this->assertCount( 1, WindowsOnly::problems( array( self::junit( array( array( self::A, 'test_one with data set "a"' ), array( self::A, 'test_one with data set "b"', '<skipped/>' ) ) ) ), $named ) );
		$this->assertCount( 1, WindowsOnly::problems( array( self::junit( array( array( self::A, 'test_one with data set "a"' ) ) ) ), $named ) );
	}

	public function test_a_class_listed_as_a_whole_has_results_and_none_skipped(): void {
		$tests = array( self::A => array( '*' ) );
		$this->assertSame( array(), WindowsOnly::problems( array( self::junit( array( array( self::A, 'test_one' ), array( self::A, 'test_two' ) ) ) ), $tests ), 'the control' );
		$this->assertSame(
			array( self::A . ' (the class): skipped (test_two).' ),
			WindowsOnly::problems( array( self::junit( array( array( self::A, 'test_one' ), array( self::A, 'test_two', '<skipped/>' ) ) ) ), $tests )
		);
		$this->assertSame(
			array( self::A . ' (the class): no result; it did not run.' ),
			WindowsOnly::problems( array( self::junit( array( array( self::A . 'Other', 'test_one' ) ) ) ), $tests )
		);
	}

	public function test_the_parts_of_a_run_are_read_together_and_a_file_that_is_not_xml_is_reported(): void {
		$tests = array( self::A => array( 'test_one', 'test_two' ) );
		$one   = self::junit( array( array( self::A, 'test_one' ) ) );
		$two   = self::junit( array( array( self::A, 'test_two' ) ) );
		$this->assertSame( array(), WindowsOnly::problems( array( $one, $two ), $tests ) );
		$this->assertSame( array( self::A . '::test_two: no result; it did not run.' ), WindowsOnly::problems( array( $one ), $tests ), 'the control: one part alone does not show it' );
		$this->assertSame( array( 'Results file 2 cannot be read as XML.' ), WindowsOnly::problems( array( $one, '<testsuites><testsuite>', $two ), $tests ), 'said, and the files that can be read are' );
		$this->assertSame( array( 'Results file 1 cannot be read as XML.' ), WindowsOnly::problems( array( '' ), array() ) );
	}

	public function test_a_skip_that_every_system_but_windows_takes_is_found(): void {
		$file = static function ( string $body ): string {
			return "<?php\n\nnamespace N\\S;\n\nfinal class SomeTest extends TestCase {\n" . $body . "}\n";
		};
		$skip = "\t\t\t\$this->markTestSkipped( 'Windows only.' );\n\t\t}\n\t}\n";
		foreach ( array(
			"'Windows' !== PHP_OS_FAMILY",
			"PHP_OS_FAMILY !== 'Windows'",
			"'Windows' != PHP_OS_FAMILY",
			"'\\\\' !== DIRECTORY_SEPARATOR",
			"DIRECTORY_SEPARATOR !== '\\\\'",
			'! Paths::is_windows()',
			"\$windows && 'Windows' !== PHP_OS_FAMILY",
		) as $condition ) {
			$found = WindowsOnly::found( $file( "\tpublic function test_first(): void {\n\t}\n\n\tpublic function test_it(): void {\n\t\tif ( " . $condition . " ) {\n" . $skip ) );
			$this->assertSame(
				array(
					array(
						'class'  => 'N\S\SomeTest',
						'method' => 'test_it',
					),
				),
				$found,
				$condition
			);
		}
		$in_set_up = WindowsOnly::found( $file( "\tprotected function set_up(): void {\n\t\tparent::set_up();\n\t\tif ( 'Windows' !== PHP_OS_FAMILY ) {\n" . $skip ) );
		$this->assertSame( 'set_up', $in_set_up[0]['method'] );
		// Not such a skip: the one Windows takes, a branch without a skip, a condition of something else.
		foreach ( array(
			"\t\tif ( 'Windows' === PHP_OS_FAMILY ) {\n" . $skip,
			"\t\tif ( '\\\\' === DIRECTORY_SEPARATOR ) {\n" . $skip,
			"\t\tif ( Paths::is_windows() ) {\n" . $skip,
			"\t\tif ( 'Windows' !== PHP_OS_FAMILY ) {\n\t\t\treturn;\n\t\t}\n\t}\n",
			"\t\tif ( ! function_exists( 'symlink' ) ) {\n" . $skip,
		) as $body ) {
			$this->assertSame( array(), WindowsOnly::found( $file( "\tpublic function test_it(): void {\n" . $body ) ), $body );
		}
	}

	/**
	 * What the list must hold for the skips found: the class for one in set_up(), the test for one in a test, or the
	 * part of it WindowsOnly::PARTS names.
	 *
	 * @param array<int, array{class: string, method: string}> $found As WindowsOnly::found() gives them.
	 * @return array<string, string[]> Class => names, sorted.
	 */
	private static function listed( array $found ): array {
		$tests = array();
		foreach ( $found as $skip ) {
			$key = $skip['class'] . '::' . $skip['method'];
			if ( 'set_up' === $skip['method'] ) {
				$name = '*';
			} elseif ( isset( WindowsOnly::PARTS[ $key ] ) ) {
				$name = WindowsOnly::PARTS[ $key ];
			} elseif ( 0 === strpos( $skip['method'], 'test_' ) ) {
				$name = $skip['method'];
			} else {
				$name = 'not a test: ' . $skip['method'];
			}
			$tests[ $skip['class'] ][] = $name;
		}
		foreach ( $tests as $class => $names ) {
			$names = array_values( array_unique( $names ) );
			sort( $names );
			$tests[ $class ] = $names;
		}
		ksort( $tests );
		return $tests;
	}

	public function test_the_list_is_the_one_the_test_files_give(): void {
		$found   = array();
		$sources = array();
		$files   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::root() . '/tests/unit', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() || $file->getPathname() === __FILE__ ) {
				continue;
			}
			$source = (string) file_get_contents( $file->getPathname() );
			foreach ( WindowsOnly::found( $source ) as $skip ) {
				$found[]                   = $skip;
				$sources[ $skip['class'] ] = $source;
			}
		}
		$this->assertGreaterThanOrEqual( 9, count( $found ), 'the control: the scan reads the test files and finds such skips' );
		$listed = WindowsOnly::TESTS;
		foreach ( $listed as $class => $names ) {
			sort( $names );
			$listed[ $class ] = $names;
		}
		ksort( $listed );
		$this->assertSame( self::listed( $found ), $listed, 'a test only Windows runs is listed in WindowsOnly::TESTS (and one that is no longer such a test is taken off)' );
		foreach ( WindowsOnly::PARTS as $key => $name ) {
			list( $class, $method ) = explode( '::', $key );
			$this->assertContains( $name, WindowsOnly::TESTS[ $class ] ?? array(), $key );
			$this->assertSame( 0, strpos( $name, $method . ' with data set "' ), $key . ': a data set of that test' );
			$this->assertStringContainsString( "'" . substr( $name, strlen( $method . ' with data set "' ), -1 ) . "'", $sources[ $class ], $key . ': the data set is one the file names' );
		}
		$this->assertSame( WindowsOnly::count(), count( $found ), 'one entry for each skip found' );
	}

	public function test_the_check_as_the_workflow_runs_it_reads_every_file_under_a_directory(): void {
		$this->sandbox = Sandbox::make( 'windows-only' );
		$script        = self::root() . '/tests/Fixtures/windows-only-check.php';
		$cases         = array();
		foreach ( WindowsOnly::TESTS as $class => $names ) {
			foreach ( $names as $name ) {
				$cases[] = array( $class, '*' === $name ? 'test_any' : $name );
			}
		}
		$half = (int) ( count( $cases ) / 2 );
		mkdir( $this->sandbox . '/all/junit-unit-windows-1', 0700, true );
		mkdir( $this->sandbox . '/all/junit-unit-windows-2', 0700, true );
		mkdir( $this->sandbox . '/empty', 0700 );
		file_put_contents( $this->sandbox . '/all/junit-unit-windows-1/junit-unit-windows-1.xml', self::junit( array_slice( $cases, 0, $half ) ) );
		file_put_contents( $this->sandbox . '/all/junit-unit-windows-2/junit-unit-windows-2.xml', self::junit( array_slice( $cases, $half ) ) );
		$run = function ( string $argument ): array {
			$process = proc_open( array( PHP_BINARY, self::root() . '/tests/Fixtures/windows-only-check.php', $argument ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
			$this->assertIsResource( $process );
			$out = (string) stream_get_contents( $pipes[1] );
			$err = (string) stream_get_contents( $pipes[2] );
			return array( proc_close( $process ), $out, $err );
		};
		$this->assertFileExists( $script );
		list( $code, $out, $err ) = $run( $this->sandbox . '/all' );
		$this->assertSame( 0, $code, $out . $err );
		$this->assertStringContainsString( 'Each of the ' . count( $cases ) . ' tests only Windows runs has a result that is not a skip (2 results files read).', $out );
		list( $code, $out, $err ) = $run( $this->sandbox . '/all/junit-unit-windows-1' );
		$this->assertSame( 1, $code, 'one part alone: the tests of the other have no result' );
		$this->assertStringContainsString( 'no result; it did not run.', $err );
		list( $code, , $err ) = $run( $this->sandbox . '/empty' );
		$this->assertSame( 1, $code );
		$this->assertStringContainsString( 'No results file was given or found', $err );
		$skipped    = $cases;
		$skipped[0] = array( $cases[0][0], $cases[0][1], '<skipped/>' );
		file_put_contents( $this->sandbox . '/all/junit-unit-windows-1/junit-unit-windows-1.xml', self::junit( array_slice( $skipped, 0, $half ) ) );
		list( $code, , $err ) = $run( $this->sandbox . '/all' );
		$this->assertSame( 1, $code );
		$this->assertStringContainsString( ': skipped (' . $cases[0][1] . ').', $err );
	}

	public function test_the_windows_job_writes_each_tests_result_and_the_required_job_runs_the_check_on_all_parts(): void {
		$text = str_replace( "\r\n", "\n", (string) file_get_contents( self::root() . '/.github/workflows/ci.yml' ) );
		$this->assertSame( 1, preg_match( '/\n  unit-windows-part:\n(.*?)\n  unit-windows:\n(.*?)\n  [a-z-]+:\n/s', $text, $jobs ), 'the control: the two jobs are read' );
		list( , $part, $required ) = $jobs;
		$file                      = '${{ runner.temp }}/junit-unit-windows-${{ matrix.part }}.xml';
		$this->assertStringContainsString( "\n      - run: php vendor/bin/phpunit --testsuite unit-windows-\${{ matrix.part }} --log-junit " . $file . "\n", $part, 'every part writes each test\'s result' );
		$this->assertSame( 1, preg_match( '/\n      - uses: actions\/upload-artifact@[0-9a-f]{40} # v\d+\n        if: always\(\)\n        with:\n          name: junit-unit-windows-\$\{\{ matrix\.part \}\}\n          path: ' . preg_quote( $file, '/' ) . '\n/', $part ), 'and hands it on under the name the check downloads' );
		$this->assertSame( 1, preg_match( '/\n      - uses: actions\/download-artifact@[0-9a-f]{40} # v\d+\n        with:\n          pattern: junit-unit-windows-\*\n          path: ([^\n]+)\n/', $required, $got ), 'the required job takes the results of every part' );
		$check = "\n        run: php tests/Fixtures/windows-only-check.php \"" . $got[1] . "\"\n";
		$this->assertStringContainsString( $check, $required, 'and runs the check on them' );
		$this->assertLessThan( strpos( $required, $check ), strpos( $required, 'actions/download-artifact@' ) );
		$this->assertLessThan( strpos( $required, $check ), strpos( $required, 'actions/checkout@' ), 'the check is a file of the repository' );
		$this->assertStringContainsString( "\n    needs: unit-windows-part\n", $required );
		foreach ( array( $part, $required ) as $job ) {
			$this->assertStringNotContainsString( 'continue-on-error', $job );
		}
		$step = substr( $required, (int) strpos( $required, 'The tests only Windows runs did run' ) );
		$this->assertStringNotContainsString( "\n        if:", $step, 'the check has no condition of its own' );
	}
}
