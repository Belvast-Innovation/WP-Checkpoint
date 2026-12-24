<?php

namespace WPCheckpoint\Tests\Fixtures;

/**
 * The unit tests only Windows runs (everywhere else they skip themselves), and the check that the Windows job ran
 * them: read from the results it writes (--log-junit), each one is there and none of its results is a skip. A job
 * that passes says nothing of a test that skipped, and these have no other run.
 *
 * TESTS: class => the tests of it. A name is a method (every data set of it counts, and none may be skipped), a
 * method with one data set as PHPUnit names it (`method with data set "name"`), or '*': the class as a whole (its
 * set_up() skips elsewhere). tests/unit/Tooling/WindowsOnlyTest.php keeps the list in step with what found() reads
 * in the test files: a skip in set_up() is the class, a skip in a test is that test, or the part of it PARTS names.
 *
 * A listed test that skips on Windows for a reason of its own there (mklink failed) is a skip, and is reported as
 * one. Not seen by found(): a test that does something else on Windows without skipping elsewhere (it has a result
 * on every system), a skip more than three lines below its condition, and a condition spelled another way than
 * CONDITION reads (PHP_OS_FAMILY, DIRECTORY_SEPARATOR and Paths::is_windows(), each as "not Windows").
 */
final class WindowsOnly {

	public const TESTS = array(
		'WPCheckpoint\Tests\Unit\Files\FileScannerJunctionRootTest' => array( '*' ),
		'WPCheckpoint\Tests\Unit\Files\FileScannerTest'             => array( 'test_a_skipped_directory_spelled_in_another_case_is_skipped_on_windows' ),
		'WPCheckpoint\Tests\Unit\Files\ScanRootsPlaceTest'          => array( 'test_the_root_of_a_drive_is_that_root_and_not_the_drives_current_directory' ),
		'WPCheckpoint\Tests\Unit\Restore\OtherEntriesTest'          => array( 'test_a_junction_to_a_directory_of_the_site_is_not_a_plain_entry' ),
		'WPCheckpoint\Tests\Unit\Support\DeleterTest'               => array(
			'test_windows_junction_to_an_empty_directory_is_not_plain',
			'test_windows_junction_is_removed_as_link',
		),
		'WPCheckpoint\Tests\Unit\Support\PathsTest'                 => array( 'test_windows_case_and_drive_letter_are_ignored' ),
		'WPCheckpoint\Tests\Unit\Tooling\SandboxLayoutsTest'        => array( 'test_the_layouts_catch_each_rule_withdrawn with data set "an entry judged by the name given (an 8.3 name of it let by)"' ),
		'WPCheckpoint\Tests\Unit\Tooling\SandboxTest'               => array( 'test_a_short_name_is_refused_and_one_on_the_way_is_resolved' ),
	);

	/**
	 * Skips found in a test that Windows runs only in part: class::method => the entry of TESTS that names the part.
	 */
	public const PARTS = array(
		'WPCheckpoint\Tests\Unit\Tooling\SandboxLayoutsTest::test_the_layouts_catch_each_rule_withdrawn' => 'test_the_layouts_catch_each_rule_withdrawn with data set "an entry judged by the name given (an 8.3 name of it let by)"',
	);

	private const CONDITION = '/(?:\'Windows\'\s*!==?\s*PHP_OS_FAMILY|PHP_OS_FAMILY\s*!==?\s*\'Windows\'|\'\\\\\\\\\'\s*!==?\s*DIRECTORY_SEPARATOR|DIRECTORY_SEPARATOR\s*!==?\s*\'\\\\\\\\\'|!\s*Paths::is_windows\(\s*\))/';

	/**
	 * The skips of a test file that every system but Windows takes: a condition that Windows alone does not meet, with
	 * markTestSkipped() on its line or one of the three after it.
	 *
	 * @param string $source The file's text.
	 * @return array<int, array{class: string, method: string}> The class and the method each is in ('' before any).
	 */
	public static function found( string $source ): array {
		$source    = str_replace( "\r\n", "\n", $source );
		$namespace = 1 === preg_match( '/^namespace\s+([^;\s]+)\s*;/m', $source, $named ) ? $named[1] . '\\' : '';
		$class     = 1 === preg_match( '/^(?:final\s+|abstract\s+)*class\s+(\w+)/m', $source, $named ) ? $namespace . $named[1] : '';
		$lines     = explode( "\n", $source );
		$method    = '';
		$found     = array();
		foreach ( $lines as $at => $line ) {
			if ( 1 === preg_match( '/\bfunction\s+(\w+)\s*\(/', $line, $named ) ) {
				$method = $named[1];
			}
			if ( 1 !== preg_match( self::CONDITION, $line ) ) {
				continue;
			}
			if ( false !== strpos( implode( "\n", array_slice( $lines, $at, 4 ) ), 'markTestSkipped' ) ) {
				$found[] = array(
					'class'  => $class,
					'method' => $method,
				);
			}
		}
		return $found;
	}

	/**
	 * What the results do not show of the tests listed.
	 *
	 * @param string[]                $results The contents of the junit files of one run (every part of it).
	 * @param array<string, string[]> $tests   Class => names, as TESTS.
	 * @return string[] One line for each test that is not there or has a skipped result, and for each file that
	 *                  cannot be read; none when every one ran.
	 */
	public static function problems( array $results, array $tests = self::TESTS ): array {
		$problems = array();
		$ran      = array(); // Class => name => whether skipped, for each result.
		foreach ( $results as $at => $xml ) {
			$document = new \DOMDocument();
			if ( '' === $xml || ! @$document->loadXML( $xml ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- reported below.
				$problems[] = 'Results file ' . ( $at + 1 ) . ' cannot be read as XML.';
				continue;
			}
			foreach ( $document->getElementsByTagName( 'testcase' ) as $case ) {
				$ran[ $case->getAttribute( 'class' ) ][] = array(
					'name'    => $case->getAttribute( 'name' ),
					'skipped' => $case->getElementsByTagName( 'skipped' )->length > 0,
				);
			}
		}
		foreach ( $tests as $class => $names ) {
			foreach ( $names as $name ) {
				$results_of = array_filter(
					$ran[ $class ] ?? array(),
					static function ( array $result ) use ( $name ): bool {
						return '*' === $name || $result['name'] === $name || 0 === strpos( $result['name'], $name . ' with data set ' );
					}
				);
				$said       = '*' === $name ? $class . ' (the class)' : $class . '::' . $name;
				if ( array() === $results_of ) {
					$problems[] = $said . ': no result; it did not run.';
					continue;
				}
				foreach ( $results_of as $result ) {
					if ( $result['skipped'] ) {
						$problems[] = $said . ': skipped (' . $result['name'] . ').';
					}
				}
			}
		}
		return $problems;
	}

	/**
	 * How many results the tests listed have, for the line the check says when all is well.
	 *
	 * @param array<string, string[]> $tests Class => names.
	 * @return int The names listed.
	 */
	public static function count( array $tests = self::TESTS ): int {
		return (int) array_sum( array_map( 'count', $tests ) );
	}
}
