<?php

namespace WPCheckpoint\Tests\Fixtures;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;

/**
 * The WP-CLI the integration tests start ("wp" on the PATH), and what a test may expect of it.
 *
 * Some tests look at a WP-CLI process whose --path is spelled with dot segments, because such a process has that
 * spelling in ABSPATH and the plugin must take it for the same directory. WP-CLI 2 hands the path on as given.
 * WP-CLI 3 resolves a "." segment before WordPress loads (and keeps a ".." segment), so with it the case of a "."
 * segment does not arise: the test would run with the plain path under the case's name. needs_spelling() asks the
 * process itself, before the test does anything: kept, the test goes on; with a WP-CLI of version 3 or later that
 * has the path without its "." segments, the test is skipped and says so; anything else (an earlier version, which
 * is known to keep the spelling; any other path than that one) fails the test.
 *
 * The tests that start WP-CLI are in the PHPUnit group "wp-cli" (tests/unit/Tooling/WpCliTest.php holds them to
 * it): the group is what runs with a pinned WP-CLI 2 (bin/wp-cli-pinned.sh, WPCHECKPOINT_TEST_WP_CLI).
 */
final class WpCli {

	const KEPT = 'kept';
	const SKIP = 'skip';
	const FAIL = 'fail';

	/**
	 * The version "wp --version" said, per command path.
	 *
	 * @var array<string, string>
	 */
	private static $versions = array();

	/**
	 * The wp command on the PATH ('' when there is none).
	 */
	public static function command(): string {
		return trim( (string) shell_exec( 'command -v wp' ) );
	}

	/**
	 * The version a "wp --version" answer names ('' when it names none).
	 *
	 * @param string $said The answer.
	 */
	public static function parse_version( string $said ): string {
		return 1 === preg_match( '/^WP-CLI (\d+\.\d+(?:\.\d+)?)\b/m', $said, $found ) ? $found[1] : '';
	}

	/**
	 * The version of the wp command on the PATH ('' when there is none or it does not say).
	 */
	public static function version(): string {
		$wp = self::command();
		if ( '' === $wp ) {
			return '';
		}
		if ( ! isset( self::$versions[ $wp ] ) ) {
			list( , $out )         = self::run( array( $wp, '--version' ) );
			self::$versions[ $wp ] = self::parse_version( $out );
		}
		return self::$versions[ $wp ];
	}

	/**
	 * What a test that needs a process to have the path as spelled does, given what the process had.
	 *
	 * @param string $version The WP-CLI's version ('' when not known).
	 * @param string $path    The --path given.
	 * @param string $seen    ABSPATH in the process.
	 * @return string KEPT, SKIP or FAIL.
	 */
	public static function verdict( string $version, string $path, string $seen ): string {
		if ( $seen === $path ) {
			return self::KEPT;
		}
		// Only what is known is excused: a version that resolves "." segments (3 and later; an unknown one, and one
		// that kept the spelling until now, fail), and only that difference: the path it has is the one given without
		// its "." segments. Any other path (a ".." segment resolved, something else printed) fails.
		$resolved = (string) preg_replace( '#/(?:\./)+#', '/', $path );
		return '' !== $version && version_compare( $version, '3.0.0', '>=' ) && $seen === $resolved ? self::SKIP : self::FAIL;
	}

	/**
	 * Skip the test when the WP-CLI on the PATH does not keep this spelling of --path in ABSPATH (version 3 and
	 * later), fail it when an earlier one does not. Called first in the test: nothing is put up yet, and the process
	 * loads no plugin.
	 *
	 * @param TestCase $test The test.
	 * @param string   $path The WordPress directory, spelled as the test will give it.
	 */
	public static function needs_spelling( TestCase $test, string $path ): void {
		$wp = self::command();
		if ( '' === $wp ) {
			$test::markTestSkipped( 'Needs WP-CLI (wp) on the PATH.' );
		}
		list( $status, $seen, $err ) = self::run( array( $wp, '--path=' . $path, '--skip-plugins', '--skip-themes', 'eval', 'echo ABSPATH;' ) );
		Assert::assertSame( 0, $status, "The process that says its ABSPATH ran.\nstdout: {$seen}\nstderr: {$err}" );
		$version = self::version();
		$verdict = self::verdict( $version, $path, $seen );
		if ( self::SKIP === $verdict ) {
			$test::markTestSkipped( "WP-CLI {$version} does not keep this spelling of --path: given {$path}, the process has ABSPATH {$seen}. The case this test looks at does not arise with it. WP-CLI 2 keeps the spelling: the test runs with the pinned 2.12 (WPCHECKPOINT_TEST_WP_CLI=2.12.0)." );
		}
		Assert::assertSame( self::KEPT, $verdict, 'WP-CLI ' . ( '' === $version ? 'of an unknown version' : $version ) . " kept the spelling of --path in ABSPATH, as every version before 3 does: given {$path}, the process has {$seen}." );
	}

	/**
	 * Run a command: exit status, standard output, standard error (read apart).
	 *
	 * @param string[] $command The command and its arguments.
	 * @return array{0: int, 1: string, 2: string}
	 */
	private static function run( array $command ): array {
		$pipes   = array();
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		Assert::assertIsResource( $process );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		return array( proc_close( $process ), $out, $err );
	}
}
