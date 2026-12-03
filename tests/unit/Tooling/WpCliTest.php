<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;
use WPCheckpoint\Tests\Fixtures\WpCli;

/**
 * What a test that needs a WP-CLI process to have its --path as spelled does with what the process had
 * (Tests\Fixtures\WpCli): it goes on when the spelling was kept, is skipped only with a WP-CLI known to resolve the
 * path (version 3 and later), and fails with any other; and which integration tests are in the group "wp-cli", the
 * ones that run with a pinned WP-CLI: every file that starts wp, and no other.
 */
final class WpCliTest extends TestCase {

	public function test_the_version_is_read_from_what_wp_says(): void {
		$this->assertSame( '3.0.1', WpCli::parse_version( "WP-CLI 3.0.1\n" ) );
		$this->assertSame( '2.12.0', WpCli::parse_version( "Deprecated: something in a phar\nWP-CLI 2.12.0\n" ) );
		$this->assertSame( '2.7', WpCli::parse_version( 'WP-CLI 2.7' ) );
		$this->assertSame( '', WpCli::parse_version( 'Error: YIKES! It looks like you\'re running this as root.' ) );
		$this->assertSame( '', WpCli::parse_version( 'my WP-CLI 3.0.1' ) );
		$this->assertSame( '', WpCli::parse_version( '' ) );
	}

	public function test_a_spelling_that_was_kept_goes_on_with_any_version(): void {
		foreach ( array( '2.7.1', '2.12.0', '3.0.1', '' ) as $version ) {
			$this->assertSame( WpCli::KEPT, WpCli::verdict( $version, '/var/www/./html/', '/var/www/./html/' ), $version );
		}
	}

	public function test_a_spelling_that_was_not_kept_is_skipped_from_version_3_on_and_fails_before(): void {
		$given = '/var/www/./html/';
		$seen  = '/var/www/html/';
		$this->assertSame( WpCli::SKIP, WpCli::verdict( '3.0.0', $given, $seen ) );
		$this->assertSame( WpCli::SKIP, WpCli::verdict( '3.0.1', $given, $seen ) );
		$this->assertSame( WpCli::SKIP, WpCli::verdict( '4.1', $given, $seen ) );
		$this->assertSame( WpCli::SKIP, WpCli::verdict( '10.0.0', $given, $seen ), 'compared as a version, not as text' );
		$this->assertSame( WpCli::SKIP, WpCli::verdict( '3.0.1', '/var/./www/././html/', $seen ), 'every "." segment' );
		// Version 3 is excused that difference alone: a ".." segment it keeps, and whatever else came back, fails.
		$this->assertSame( WpCli::FAIL, WpCli::verdict( '3.0.1', '/var/www/html/wp-includes/../', $seen ) );
		$this->assertSame( WpCli::FAIL, WpCli::verdict( '3.0.1', $given, '/var/www/' ) );
		$this->assertSame( WpCli::FAIL, WpCli::verdict( '3.0.1', $given, "Notice: something\n/var/www/html/" ) );
		$this->assertSame( WpCli::FAIL, WpCli::verdict( '3.0.1', $given, '' ) );
		// The versions that keep it: one that does not is a failure, never a skip.
		$this->assertSame( WpCli::FAIL, WpCli::verdict( '2.12.0', $given, $seen ) );
		$this->assertSame( WpCli::FAIL, WpCli::verdict( '2.7.1', $given, $seen ) );
		$this->assertSame( WpCli::FAIL, WpCli::verdict( '', $given, $seen ), 'a WP-CLI that does not say its version is not excused' );
	}

	/**
	 * Whether a test file starts WP-CLI: a string of its code (comments apart) looks wp up on the PATH or is a
	 * command line that begins with it, or the code calls the fixture (WpCli::), which starts it.
	 *
	 * @param string $source The file's content.
	 */
	private static function starts_wp( string $source ): bool {
		$tokens = token_get_all( $source );
		foreach ( $tokens as $at => $token ) {
			// The fixture's own way to it: WpCli::command(), WpCli::needs_spelling(), any call of the class.
			if ( is_array( $token ) && T_STRING === $token[0] && 'WpCli' === $token[1] && isset( $tokens[ $at + 1 ] ) && is_array( $tokens[ $at + 1 ] ) && T_DOUBLE_COLON === $tokens[ $at + 1 ][0] ) {
				return true;
			}
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ), true ) ) {
				continue;
			}
			if ( false !== strpos( $token[1], 'command -v wp' ) || 1 === preg_match( '/(?:^[\'"]?|&&\s*|;\s*)wp --[a-z]/', $token[1] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the file's class is in the group.
	 *
	 * @param string $source The file's content.
	 */
	private static function in_group( string $source ): bool {
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && T_DOC_COMMENT === $token[0] && 1 === preg_match( '/^\s*\*\s*@group\s+wp-cli\s*$/m', $token[1] ) ) {
				return true;
			}
		}
		return false;
	}

	public function test_the_scan_finds_what_starts_wp_and_what_is_in_the_group(): void {
		$this->assertTrue( self::starts_wp( '<?php $wp = trim( (string) shell_exec( \'command -v wp\' ) );' ) );
		$this->assertTrue( self::starts_wp( '<?php exec( \'cd \' . $dir . \' && wp --allow-root eval \' . $code );' ) );
		$this->assertTrue( self::starts_wp( '<?php exec( "cd {$dir} && wp --allow-root eval x" );' ) );
		$this->assertTrue( self::starts_wp( '<?php exec( \'wp --path=\' . $dir );' ) );
		$this->assertTrue( self::starts_wp( '<?php $wp = WpCli::command(); proc_open( array( $wp, $x ), $d, $p );' ) );
		$this->assertTrue( self::starts_wp( '<?php WpCli::needs_spelling( $this, $path );' ) );
		$this->assertFalse( self::starts_wp( '<?php use WPCheckpoint\\Tests\\Fixtures\\WpCli; // WpCli::command()' ), 'the import alone starts nothing' );
		$this->assertFalse( self::starts_wp( '<?php // exec( \'command -v wp\' );' ), 'a comment starts nothing' );
		$this->assertFalse( self::starts_wp( '<?php $say = \'run wp wpcheckpoint job list\'; $x = \'with wp --path it\';' ), 'a message that names a command' );
		$this->assertTrue( self::in_group( "<?php\n/**\n * A test.\n *\n * @group wp-cli\n */\nfinal class A {}" ) );
		$this->assertFalse( self::in_group( "<?php\n/**\n * A test.\n *\n * @group wp-cli-other\n */\nfinal class A {}" ) );
		$this->assertFalse( self::in_group( "<?php\n// @group wp-cli\nfinal class A {}" ) );
	}

	public function test_the_integration_tests_that_start_wp_are_the_group_wp_cli(): void {
		$start = array();
		$group = array();
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/integration/*.php' ) as $file ) {
			$source = (string) file_get_contents( (string) $file );
			if ( self::starts_wp( $source ) ) {
				$start[] = basename( (string) $file );
			}
			if ( self::in_group( $source ) ) {
				$group[] = basename( (string) $file );
			}
		}
		$this->assertContains( 'CliHeldGuardTest.php', $start, 'the control: the scan read the tests and found one that starts wp' );
		$this->assertSame( $start, $group, 'every integration test that starts wp is in the group "wp-cli" (the tests run with the pinned WP-CLI), and no other is' );
	}

	public function test_the_ci_job_with_the_pinned_wp_cli_runs_that_group_with_a_version_the_script_pins(): void {
		$ci = (string) file_get_contents( dirname( __DIR__, 3 ) . '/.github/workflows/ci.yml' );
		$this->assertSame( 1, preg_match( '/WPCHECKPOINT_TEST_WP_CLI=([0-9.]+) [^\n]*sh bin\/test-integration\.sh --group wp-cli\b/', $ci, $found ), 'the job runs the group with a pinned version' );
		$this->assertSame( 1, preg_match( '/^\s*- run: sh bin\/wp-cli-pinned\.sh ' . preg_quote( $found[1], '/' ) . '\r?$/m', $ci ), 'and fetches that version before' );
		$pinned = (string) file_get_contents( dirname( __DIR__, 3 ) . '/bin/wp-cli-pinned.sh' );
		$this->assertSame( 1, preg_match( '/^(?:PINS=")?' . preg_quote( $found[1], '/' ) . ' [0-9a-f]{128}"?\r?$/m', $pinned ), 'a version the script pins' );
		$this->assertStringStartsWith( '2.', $found[1], 'a WP-CLI 2: the jobs of the whole suite have the container\'s own' );
	}
}
