<?php
/**
 * PHPUnit bootstrap.
 *
 * Two suites share this file, selected by the WPCHECKPOINT_TEST_SUITE
 * environment variable (set by the Composer scripts):
 *
 * - unit: pure PHP, WordPress is never loaded.
 * - integration: loads the WordPress core test library (inside wp-env, or
 *   from wp-phpunit/wp-phpunit when WP_TESTS_DIR is not set) and the plugin.
 *
 * @package WPCheckpoint
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// What the process that started the tests had of git's environment is not the tests': started from a hook, they
// would inherit GIT_DIR, and a git command of a test would act on the hook's repository (SandboxGit).
\WPCheckpoint\Tests\Fixtures\SandboxGit::forget_inherited();

$wpcheckpoint_suite = getenv( 'WPCHECKPOINT_TEST_SUITE' ) ?: 'unit';

if ( 'integration' === $wpcheckpoint_suite ) {
	wpcheckpoint_bootstrap_integration();
	return;
}

if ( ! defined( 'ABSPATH' ) ) {
	// Inside the repository, never under the temporary directory: the Deleter refuses ABSPATH and every directory that
	// holds it, so the repository itself can never be deleted by a unit test, and the temporary directory the tests
	// work in can be registered.
	define( 'ABSPATH', dirname( __DIR__ ) . '/build/unit-abspath/' );
	if ( ! is_dir( ABSPATH ) ) {
		mkdir( ABSPATH, 0755, true );
	}
}

// The tests delete what they make under the temporary directory: the one directory registered for them, for what is
// inside it only (it is shared: the directory itself is never deleted nor emptied).
\WPCheckpoint\Support\Deleter::allow( sys_get_temp_dir(), false );

if ( ! function_exists( '__' ) ) {
	/**
	 * Translation stand-in for the unit suite: steps label their progress
	 * with translatable strings and are otherwise pure PHP. Each text it is
	 * given is counted in $GLOBALS['wpcheckpoint_test_translated'], so that
	 * a test can tell a text that went through __() from one that did not
	 * (a run made without WordPress must not call it).
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain (ignored).
	 * @return string
	 */
	function __( string $text, string $domain = 'default' ): string { // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText,Universal.Files.SeparateFunctionsFromOO.Mixed -- test stand-in.
		unset( $domain );
		$GLOBALS['wpcheckpoint_test_translated'][ $text ] = ( $GLOBALS['wpcheckpoint_test_translated'][ $text ] ?? 0 ) + 1;
		return $text;
	}

	/**
	 * Plural translation stand-in for the unit suite (English rule).
	 *
	 * @param string $single Singular.
	 * @param string $plural Plural.
	 * @param int    $number Number.
	 * @param string $domain Text domain (ignored).
	 * @return string
	 */
	function _n( string $single, string $plural, int $number, string $domain = 'default' ): string { // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralSingle,WordPress.WP.I18n.NonSingularStringLiteralPlural,Universal.Files.SeparateFunctionsFromOO.Mixed -- test stand-in.
		unset( $domain );
		return 1 === $number ? $single : $plural;
	}

	/**
	 * Number formatting stand-in for the unit suite (English separators).
	 *
	 * @param float|int $number   Number.
	 * @param int       $decimals Decimals.
	 * @return string
	 */
	function number_format_i18n( $number, int $decimals = 0 ): string { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- test stand-in.
		return number_format( (float) $number, $decimals );
	}
}

/**
 * Load the WordPress core test library and the plugin.
 *
 * wp-env exports WP_TESTS_DIR (core test suite matching the installed
 * WordPress) and WP_PHPUNIT__TESTS_CONFIG (the tests config file). Outside
 * wp-env, wp-phpunit/wp-phpunit exports WP_PHPUNIT__DIR and the config file
 * must be provided through WP_PHPUNIT__TESTS_CONFIG.
 *
 * @return void
 */
function wpcheckpoint_bootstrap_integration() {
	$tests_dir = getenv( 'WP_TESTS_DIR' );
	if ( ! $tests_dir ) {
		$tests_dir = getenv( 'WP_PHPUNIT__DIR' );
	}

	if ( ! $tests_dir || ! is_readable( $tests_dir . '/includes/functions.php' ) ) {
		fwrite( STDERR, "WordPress test library not found. Set WP_TESTS_DIR or run the suite through wp-env: npm run test:integration\n" );
		exit( 1 );
	}

	if ( ! getenv( 'WP_PHPUNIT__TESTS_CONFIG' ) && is_readable( $tests_dir . '/wp-tests-config.php' ) ) {
		putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . $tests_dir . '/wp-tests-config.php' );
	}

	// The core test library reads the WP_TESTS_MULTISITE constant; allow enabling it from the environment.
	if ( '1' === getenv( 'WP_TESTS_MULTISITE' ) && ! defined( 'WP_TESTS_MULTISITE' ) ) {
		define( 'WP_TESTS_MULTISITE', true );
	}

	require_once $tests_dir . '/includes/functions.php';

	tests_add_filter(
		'muplugins_loaded',
		static function () {
			require dirname( __DIR__ ) . '/wp-checkpoint.php';
			// phpunit is neither an admin request, cron nor WP-CLI: without this, no test could create the job
			// table. Tests of the other requests say so (SchemaColumnsTest).
			\WPCheckpoint\Support\Schema::set_upgrade_context( true );
		}
	);

	require $tests_dir . '/includes/bootstrap.php';

	// The tests delete what they make under the temporary directory: the one directory registered for them (a test
	// that works under the site's own directories registers what it made there).
	\WPCheckpoint\Support\Deleter::allow( sys_get_temp_dir(), false );
	if ( function_exists( 'get_temp_dir' ) && rtrim( get_temp_dir(), '/' ) !== rtrim( sys_get_temp_dir(), '/' ) ) {
		\WPCheckpoint\Support\Deleter::allow( get_temp_dir(), false );
	}

	// The restores the tests run read a small stand-in for the running plugin, not the mounted working copy.
	\WPCheckpoint\Tests\Fixtures\Restore\PluginStandIn::install();

	// A run killed with SIGKILL could not remove its probe directory; bin/test-integration.sh names that run as it
	// takes the lock over, and the directory goes now.
	$stale = \WPCheckpoint\Tests\Fixtures\ProbeDir::remove_stale( WP_CONTENT_DIR, (string) getenv( 'WPCHECKPOINT_TEST_STALE_RUN_ID' ) );
	if ( '' !== $stale ) {
		fwrite( STDERR, $stale . "\n" );
	}

	// The plugin's storage directory and its stored state, there and committed before the first test class: the
	// core test library (WordPress 7.2 on) takes the options table as the first class finds it and puts it back to
	// that after every class, deleting the rows that were not there. A state first written by a test would go with
	// the first class, its directory stay, and every class after it make another (StorageDirs::settle()).
	\WPCheckpoint\Tests\Fixtures\StorageDirs::before_the_run();
}
