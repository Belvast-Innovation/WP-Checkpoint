<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use WPCheckpoint\Tests\Fixtures\ExpectedPath;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * bin/test-integration.sh runs the integration suite from a directory made for the run, not from the plugin's
 * directory (which wp-env mounts from the repository), with the configuration named in full; a relative --log-junit
 * still lands in the plugin's directory. PHPUnit is replaced by a script that records how it was called.
 */
final class IntegrationScriptTest extends TestCase {

	/** @var string */
	private $sandbox = '';

	protected function set_up(): void {
		parent::set_up();
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'A POSIX shell script; the integration suite runs in the wp-env container.' );
		}
		if ( '' === trim( (string) shell_exec( 'command -v flock' ) ) ) {
			$this->markTestSkipped( 'No flock here; the script needs it (util-linux, or BusyBox\'s flock in the wp-env container).' );
		}
		$this->sandbox = Sandbox::make( 'it-script' );
		mkdir( $this->sandbox . '/tmp' );
		$this->core( 'core', '7.2' );
		file_put_contents(
			$this->sandbox . '/phpunit',
			'<?php' . "\n"
			. 'if ( getenv( "FAKE_PID" ) ) { file_put_contents( getenv( "FAKE_PID" ), (string) getmypid() ); }' . "\n"
			. 'if ( getenv( "FAKE_WAIT" ) ) { $t = time(); while ( ! file_exists( getenv( "FAKE_WAIT" ) ) && time() - $t < 30 ) { usleep( 20000 ); } }' . "\n"
			. 'if ( getenv( "FAKE_TEMP" ) ) { mkdir( getenv( "TMPDIR" ) . "/wpc-left-in-temp" ); file_put_contents( getenv( "TMPDIR" ) . "/wpc-left-in-temp/x", "x" ); }' . "\n"
			. 'file_put_contents( getenv( "FAKE_RECORD" ), json_encode( array( "cwd" => getcwd(), "argv" => array_slice( $argv, 1 ), "suite" => getenv( "WPCHECKPOINT_TEST_SUITE" ), "tmpdir" => getenv( "TMPDIR" ), "run_tmp" => getenv( "WPCHECKPOINT_TEST_RUN_TMP" ), "left_in_temp" => is_file( getenv( "TMPDIR" ) . "/wpc-left-in-temp/x" ), "run_id" => getenv( "WPCHECKPOINT_TEST_RUN_ID" ), "stale_run_id" => getenv( "WPCHECKPOINT_TEST_STALE_RUN_ID" ), "git" => array_values( array_filter( array_keys( getenv() ), static function ( $name ) { return 0 === strpos( $name, "GIT_" ); } ) ), "kept" => getenv( "WPCHECKPOINT_KEPT" ), "path" => getenv( "PATH" ), "old_wp" => getenv( "WPCHECKPOINT_TEST_OLD_WP" ) ) ) );' . "\n"
			. 'if ( getenv( "FAKE_LEAVE" ) ) { file_put_contents( "left.txt", "x" ); }' . "\n"
			. 'if ( getenv( "FAKE_HIDE" ) ) { chmod( getenv( "FAKE_HIDE" ), 0 ); }' . "\n"
			. 'if ( getenv( "FAKE_CHANGE" ) ) { file_put_contents( getenv( "FAKE_CHANGE" ), "changed during the run" ); }' . "\n"
			. 'exit( (int) getenv( "FAKE_EXIT" ) );' . "\n"
		);
	}

	protected function tear_down(): void {
		if ( '' !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tear_down();
	}

	/**
	 * Run the script from the sandbox with the given arguments.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string,string> $extra Environment.
	 * @return array{code: int, stderr: string, call: array<string, mixed>}
	 */
	private function run_script( array $args, array $extra = array(), bool $relative = false, string $script = '' ): array {
		if ( '' === $script ) {
			$script = $relative ? 'bin/test-integration.sh' : dirname( __DIR__, 3 ) . '/bin/test-integration.sh';
		}
		$env    = array_merge(
			array(
				'PATH'                      => (string) getenv( 'PATH' ),
				'TMPDIR'                    => $this->sandbox . '/tmp',
				'WPCHECKPOINT_TEST_PHPUNIT' => $this->sandbox . '/phpunit',
				'FAKE_RECORD'               => $this->sandbox . '/call.json',
				'FAKE_EXIT'                 => '0',
				'WPCHECKPOINT_TEST_LOCK'    => $this->sandbox . '/run.lock',
				'WPCHECKPOINT_TEST_LIBRARY_TAG' => '7.2.0',
				'WPCHECKPOINT_TEST_LIBRARY_PACKAGE' => '7.2.0',
				'WPCHECKPOINT_TEST_CORE_VERSION_FILE' => $this->sandbox . '/core/version.php',
				'WPCHECKPOINT_TEST_OUTPUT_DIR' => $this->sandbox . '/output',
			),
			$extra
		);
		if ( ! is_dir( $this->sandbox . '/output' ) ) {
			mkdir( $this->sandbox . '/output' );
		}
		$pipes   = array();
		$process = proc_open( array_merge( array( 'sh', $script ), $args ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $relative ? dirname( __DIR__, 3 ) : $this->sandbox, $env );
		$this->assertIsResource( $process );
		stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $process );
		$call = json_decode( (string) file_get_contents( $this->sandbox . '/call.json' ), true );
		$this->assertIsArray( $call, 'PHPUnit was called: ' . $stderr );
		return array(
			'code'   => $code,
			'stderr' => $stderr,
			'call'   => $call,
		);
	}

	/**
	 * The directories the script made for its runs and left.
	 *
	 * @return string[]
	 */
	private function work_dirs(): array {
		return array_values( array_filter( (array) scandir( $this->sandbox . '/tmp' ), static function ( $name ): bool {
			return 0 === strpos( (string) $name, 'wpcheckpoint-it.' );
		} ) );
	}

	public function test_a_relative_output_with_no_test_output_directory_stops_the_run(): void {
		$env     = array(
			'PATH'                         => (string) getenv( 'PATH' ),
			'TMPDIR'                       => $this->sandbox . '/tmp',
			'WPCHECKPOINT_TEST_PHPUNIT'    => $this->sandbox . '/phpunit',
			'FAKE_RECORD'                  => $this->sandbox . '/call.json',
			'FAKE_EXIT'                    => '0',
			'WPCHECKPOINT_TEST_LOCK'       => $this->sandbox . '/run.lock',
			'WPCHECKPOINT_TEST_OUTPUT_DIR' => $this->sandbox . '/not-there',
		);
		$pipes   = array();
		$process = proc_open( array( 'sh', dirname( __DIR__, 3 ) . '/bin/test-integration.sh', '--log-junit', 'junit.xml' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $this->sandbox, $env );
		stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		$this->assertSame( 1, proc_close( $process ), $stderr );
		$this->assertStringContainsString( 'which is not there', $stderr );
		$this->assertFileDoesNotExist( $this->sandbox . '/call.json', 'PHPUnit was not called' );
		$run = $this->run_script( array( '--log-junit', '/abs/junit.xml' ), array( 'WPCHECKPOINT_TEST_OUTPUT_DIR' => $this->sandbox . '/not-there' ) );
		$this->assertSame( 0, $run['code'], 'the control: an absolute output needs no such directory: ' . $run['stderr'] );
	}

	/**
	 * Started from a git hook, the script would hand the hook's GIT_DIR on to the tests, whose git commands would
	 * then act on the hook's repository (tests/Fixtures/SandboxGit.php).
	 */
	public function test_git_s_environment_is_not_handed_on_to_the_suite(): void {
		$run = $this->run_script(
			array(),
			array(
				'GIT_DIR'           => $this->sandbox . '/somewhere/.git',
				'GIT_WORK_TREE'     => $this->sandbox . '/somewhere',
				'GIT_INDEX_FILE'    => $this->sandbox . '/somewhere/.git/index',
				'GIT_AUTHOR_NAME'   => 'Somebody',
				'WPCHECKPOINT_KEPT' => 'kept',
			)
		);
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertSame( array(), $run['call']['git'], 'no GIT_* variable reaches PHPUnit' );
		$this->assertSame( 'kept', $run['call']['kept'], 'the control: another variable given the same way does' );
	}

	public function test_the_suite_runs_from_a_directory_of_its_own_with_the_configuration_in_full(): void {
		$plugin = (string) realpath( dirname( __DIR__, 3 ) );
		$run    = $this->run_script( array( '--log-junit', 'build/junit-integration.xml', '--filter', "a b'c \"d\"", '--log-junit=build/second.xml', '--log-junit=/abs/third.xml', '--testdox-text=build/dox.txt', '--group', 'tests', 'tests/integration', 'no/such/path', '--bootstrap=tests/bootstrap.php', '--whitelist', 'build/not-there' ), array( 'WPCHECKPOINT_TEST_STAMP' => 'abc1234-20010101T000000Z' ) );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$cwd = (string) $run['call']['cwd']; // Gone by now: not resolved.
		$this->assertSame( 'cwd', basename( $cwd ), 'a working directory made for the run' );
		$this->assertSame( ExpectedPath::slashed( $this->sandbox, 'tmp' ), dirname( $cwd, 2 ), 'in the temporary directory' );
		$this->assertStringStartsWith( 'wpcheckpoint-it.', basename( dirname( $cwd ) ) );
		$this->assertSame( ExpectedPath::slashed( dirname( $cwd ), 'tmp' ), $run['call']['tmpdir'], 'and a temporary directory of its own' );
		$this->assertSame( $run['call']['tmpdir'], $run['call']['run_tmp'], 'named for the leftover check' );
		$this->assertSame( 'integration', $run['call']['suite'] );
		$this->assertSame(
			array( '-c', ExpectedPath::slashed( $plugin, 'phpunit.xml.dist' ), '--testsuite', 'integration', '--log-junit', ExpectedPath::slashed( $this->sandbox, 'output/build/junit-integration-abc1234-20010101T000000Z.xml' ), '--filter', "a b'c \"d\"", '--log-junit=' . ExpectedPath::slashed( $this->sandbox, 'output/build/second-abc1234-20010101T000000Z.xml' ), '--log-junit=/abs/third.xml', '--testdox-text=' . ExpectedPath::slashed( $this->sandbox, 'output/build/dox-abc1234-20010101T000000Z.txt' ), '--group', 'tests', ExpectedPath::slashed( $plugin, 'tests/integration' ), 'no/such/path', '--bootstrap=' . ExpectedPath::slashed( $plugin, 'tests/bootstrap.php' ), '--whitelist', ExpectedPath::slashed( $plugin, 'build/not-there' ) ),
			$run['call']['argv'],
			'the configuration in full; output paths from the test output directory with the run\'s stamp in their names (an absolute one as named), inputs and an existing test path from the plugin\'s directory; option values (a group named like a directory) and the rest as given'
		);
		$this->assertSame( array(), $this->work_dirs(), 'the empty directory is removed after the run' );
		$this->assertMatchesRegularExpression( '/The plugin directory holds [0-9]+ entries; a restore takes at most [0-9]+ in its copy of the running plugin\./', $run['stderr'], 'the plugin directory\'s entries counted before the run' );
	}

	public function test_an_entry_an_earlier_run_left_in_the_uploads_directory_stops_the_run_before_phpunit(): void {
		mkdir( $this->sandbox . '/site/wp-content/uploads/someone', 0755, true );
		file_put_contents( $this->sandbox . '/site/wp-settings.php', '<?php' );
		file_put_contents( $this->sandbox . '/wp-tests-config.php', '<?php define( "ABSPATH", ' . var_export( $this->sandbox . '/site/', true ) . ' ); define( "DB_NAME", "x" ); define( "DB_USER", "x" ); define( "DB_PASSWORD", "x" ); define( "DB_HOST", "127.0.0.1:1" );' );
		$env = array(
			'PATH'                      => (string) getenv( 'PATH' ),
			'TMPDIR'                    => $this->sandbox . '/tmp',
			'WPCHECKPOINT_TEST_PHPUNIT' => $this->sandbox . '/phpunit',
			'FAKE_RECORD'               => $this->sandbox . '/call.json',
			'FAKE_EXIT'                 => '0',
			'WPCHECKPOINT_TEST_LOCK'    => $this->sandbox . '/run.lock',
			'WPCHECKPOINT_TEST_LIBRARY_TAG' => '7.2.0',
			'WPCHECKPOINT_TEST_LIBRARY_PACKAGE' => '7.2.0',
			'WPCHECKPOINT_TEST_CORE_VERSION_FILE' => $this->sandbox . '/core/version.php',
			'WP_PHPUNIT__TESTS_CONFIG'  => $this->sandbox . '/wp-tests-config.php',
		);
		$run = function () use ( $env ): array {
			$pipes   = array();
			$process = proc_open( array( 'sh', dirname( __DIR__, 3 ) . '/bin/test-integration.sh' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $this->sandbox, $env );
			$this->assertIsResource( $process );
			stream_get_contents( $pipes[1] );
			$stderr = (string) stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			return array( proc_close( $process ), $stderr );
		};
		list( $code, $stderr ) = $run();
		$this->assertSame( 0, $code, 'the control: an entry no test makes does not stop it: ' . $stderr );
		$this->assertFileExists( $this->sandbox . '/call.json', 'the control: PHPUnit was called' );
		file_put_contents( $this->sandbox . '/call.json', '' ); // Read: called again or not.
		mkdir( $this->sandbox . '/site/wp-content/uploads/wpcreplay-uploads' );
		list( $code, $stderr ) = $run();
		$this->assertSame( 77, $code, $stderr );
		$this->assertStringContainsString( 'wpcreplay-uploads', $stderr );
		$this->assertStringContainsString( 'the run does not start', $stderr );
		$this->assertSame( '', (string) file_get_contents( $this->sandbox . '/call.json' ), 'PHPUnit was not called' );
	}

	public function test_a_maintenance_file_in_the_test_site_stops_the_run_before_phpunit(): void {
		mkdir( $this->sandbox . '/site' );
		file_put_contents( $this->sandbox . '/site/wp-settings.php', '<?php' );
		file_put_contents( $this->sandbox . '/site/.maintenance', \WPCheckpoint\Restore\Maintenance::CODE );
		file_put_contents( $this->sandbox . '/wp-tests-config.php', '<?php define( "ABSPATH", ' . var_export( $this->sandbox . '/site/', true ) . ' ); define( "DB_NAME", "x" ); define( "DB_USER", "x" ); define( "DB_PASSWORD", "x" ); define( "DB_HOST", "127.0.0.1:1" );' );
		$env     = array(
			'PATH'                      => (string) getenv( 'PATH' ),
			'TMPDIR'                    => $this->sandbox . '/tmp',
			'WPCHECKPOINT_TEST_PHPUNIT' => $this->sandbox . '/phpunit',
			'FAKE_RECORD'               => $this->sandbox . '/call.json',
			'FAKE_EXIT'                 => '0',
			'WPCHECKPOINT_TEST_LOCK'    => $this->sandbox . '/run.lock',
			'WPCHECKPOINT_TEST_LIBRARY_TAG' => '7.2.0',
			'WPCHECKPOINT_TEST_LIBRARY_PACKAGE' => '7.2.0',
			'WPCHECKPOINT_TEST_CORE_VERSION_FILE' => $this->sandbox . '/core/version.php',
			'WP_PHPUNIT__TESTS_CONFIG'  => $this->sandbox . '/wp-tests-config.php',
		);
		$pipes   = array();
		$process = proc_open( array( 'sh', dirname( __DIR__, 3 ) . '/bin/test-integration.sh' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $this->sandbox, $env );
		$this->assertIsResource( $process );
		stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$this->assertSame( 76, proc_close( $process ), $stderr );
		$this->assertStringContainsString( 'The run does not start', $stderr );
		$this->assertFileDoesNotExist( $this->sandbox . '/call.json', 'PHPUnit was not called' );
		$this->assertSame( array(), $this->work_dirs(), 'and the run\'s directory went' );

		Sandbox::remove( $this->sandbox . '/site/.maintenance' );
		$run = $this->run_script( array(), array( 'WP_PHPUNIT__TESTS_CONFIG' => $this->sandbox . '/wp-tests-config.php' ) );
		$this->assertSame( 0, $run['code'], 'the control: without it the run starts' );
		$this->assertStringContainsString( 'No maintenance file in the test site\'s WordPress directory', $run['stderr'] );
	}

	/**
	 * A stand-in for wp that says a version, in a directory of the sandbox.
	 *
	 * @param string $dir  The directory, made when it is not there.
	 * @param string $says What it prints.
	 * @return string The SHA-512 of the file.
	 */
	private function fake_wp( string $dir, string $says ): string {
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0755, true );
		}
		file_put_contents( $dir . '/wp', "#!/bin/sh\necho " . escapeshellarg( $says ) . "\n" );
		chmod( $dir . '/wp', 0755 );
		return (string) hash_file( 'sha512', $dir . '/wp' );
	}

	/**
	 * Run the script where it is expected not to start PHPUnit: its status and error output.
	 *
	 * @param array<string, string|null> $extra Environment; null takes a variable out.
	 * @return array{0: int, 1: string}
	 */
	private function not_started( array $extra ): array {
		$env     = $extra + array(
			'PATH'                         => (string) getenv( 'PATH' ),
			'TMPDIR'                       => $this->sandbox . '/tmp',
			'WPCHECKPOINT_TEST_PHPUNIT'    => $this->sandbox . '/phpunit',
			'FAKE_RECORD'                  => $this->sandbox . '/call.json',
			'FAKE_EXIT'                    => '0',
			'WPCHECKPOINT_TEST_LOCK'       => $this->sandbox . '/run.lock',
			'WPCHECKPOINT_TEST_LIBRARY_TAG' => '7.2.0',
			'WPCHECKPOINT_TEST_LIBRARY_PACKAGE' => '7.2.0',
			'WPCHECKPOINT_TEST_CORE_VERSION_FILE' => $this->sandbox . '/core/version.php',
			'WPCHECKPOINT_TEST_OUTPUT_DIR' => $this->sandbox . '/output',
		);
		$env     = array_filter(
			$env,
			static function ( $value ): bool {
				return null !== $value; // A variable the run is not to have.
			}
		);
		$pipes   = array();
		$process = proc_open( array( 'sh', dirname( __DIR__, 3 ) . '/bin/test-integration.sh' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $this->sandbox, $env );
		$this->assertIsResource( $process );
		stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $process );
		$this->assertFileDoesNotExist( $this->sandbox . '/call.json', 'PHPUnit was not called: ' . $stderr );
		$this->assertSame( array(), $this->work_dirs(), 'and the run\'s directory went' );
		return array( $code, $stderr );
	}

	/**
	 * A version.php as WordPress has it, saying a version, in a directory of the sandbox.
	 *
	 * @param string $dir     The directory's name.
	 * @param string $version What it says; '' for a file that names none.
	 * @return string The file.
	 */
	private function core( string $dir, string $version ): string {
		mkdir( $this->sandbox . '/' . $dir );
		$file = $this->sandbox . '/' . $dir . '/version.php';
		file_put_contents( $file, "<?php\n/**\n * The WordPress version string.\n *\n * @global string \$wp_version\n */\n" . ( '' === $version ? '' : "\$wp_version = '" . $version . "';\n" ) . "\n\$wp_db_version = 64486;\n\$tinymce_version = '49110-20250317';\n\$required_php_version = '7.4';\n" );
		return $file;
	}

	/**
	 * What the run is given of the test library and of WordPress, and what it says when it does not start.
	 *
	 * @return array<string, array{0: string|null, 1: string|null, 2: string|null, 3: string}> Tag, package.json's version, WordPress's (null: not given, or no file), the words.
	 */
	public function libraries_refused(): array {
		return array(
			'neither reading given'               => array( null, null, '7.2', 'was not given' ),
			'the tag not given'                   => array( null, '7.2.0', '7.2', 'was not given' ),
			'the package\'s version not given'    => array( '7.2.0', null, '7.2', 'was not given' ),
			'both given empty'                    => array( '', '', '7.2', 'was not given' ),
			'the tag given empty'                 => array( '', '7.2.0', '7.2', 'was not given' ),
			'the readings differ'                 => array( '7.2.0', '7.2.1', '7.2', 'do not agree' ),
			'the readings differ the other way'   => array( '7.2.1', '7.2.0', '7.2', 'do not agree' ),
			'a branch, not a version'             => array( 'trunk', 'trunk', '7.2', 'is not a release\'s version' ),
			'two parts, not three'                => array( '7.2', '7.2', '7.2', 'is not a release\'s version' ),
			'a version with more after it'        => array( '7.2.0-src', '7.2.0-src', '7.2', 'is not a release\'s version' ),
			'the tag not a version'               => array( '7.2', '7.2.0', '7.2', 'is not a release\'s version' ),
			'the package\'s not a version'        => array( '7.2.0', '7.2', '7.2', 'is not a release\'s version' ),
			'an older library'                    => array( '7.1.4', '7.1.4', '7.2', 'The WordPress test library is 7.1.4 and WordPress is 7.2:' ),
			'7.2.1 is not 7.2'                    => array( '7.2.1', '7.2.1', '7.2', 'The WordPress test library is 7.2.1 and WordPress is 7.2:' ),
			'7.2.0 is not 7.2.1'                  => array( '7.2.0', '7.2.0', '7.2.1', 'The WordPress test library is 7.2.0 and WordPress is 7.2.1:' ),
			'a newer library'                     => array( '7.3.0', '7.3.0', '7.2.4', 'The WordPress test library is 7.3.0 and WordPress is 7.2.4:' ),
			'WordPress\'s version file not there' => array( '7.2.0', '7.2.0', null, 'WordPress\'s version could not be read' ),
			'WordPress\'s file names no version'  => array( '7.2.0', '7.2.0', '', 'WordPress\'s version could not be read' ),
			'WordPress before a release'          => array( '7.3.0', '7.3.0', '7.3-alpha-61000', 'WordPress\'s version could not be read' ),
		);
	}

	/**
	 * @dataProvider libraries_refused
	 *
	 * @param string|null $tag      The tag given.
	 * @param string|null $package  The package's version given.
	 * @param string|null $core     What WordPress says.
	 * @param string      $expected Words of the refusal.
	 */
	public function test_a_test_library_that_is_not_shown_to_be_the_one_of_this_wordpress_stops_the_run_before_phpunit( $tag, $package, $core, string $expected ): void {
		list( $code, $stderr ) = $this->not_started(
			array(
				'WPCHECKPOINT_TEST_LIBRARY_TAG'       => $tag,
				'WPCHECKPOINT_TEST_LIBRARY_PACKAGE'   => $package,
				'WPCHECKPOINT_TEST_CORE_VERSION_FILE' => null === $core ? $this->sandbox . '/no-core/version.php' : $this->core( 'other-core', $core ),
			)
		);
		$this->assertSame( 78, $code, $stderr );
		$this->assertStringContainsString( $expected, $stderr );
		$this->assertStringContainsString( 'the run does not start', $stderr );
	}

	public function test_a_library_named_in_place_of_the_one_wp_env_mounts_stops_the_run_whatever_was_read(): void {
		list( $code, $stderr ) = $this->not_started( array( 'WP_TESTS_DIR' => $this->sandbox . '/another-library' ) );
		$this->assertSame( 78, $code, $stderr );
		$this->assertStringContainsString( 'is not the one wp-env mounts (/wordpress-phpunit)', $stderr );

		// The control: the mount named, as wp-env's containers have it, and the same readings: the run starts.
		$run = $this->run_script( array(), array( 'WP_TESTS_DIR' => '/wordpress-phpunit' ) );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
	}

	/**
	 * @return array<string, array{0: string, 1: string}> The library's version (both readings), WordPress's.
	 */
	public function libraries_of_this_wordpress(): array {
		return array(
			'7.2 is 7.2.0'      => array( '7.2.0', '7.2' ),
			'a patch release'   => array( '7.2.1', '7.2.1' ),
			'three parts given' => array( '7.2.0', '7.2.0' ),
			'two digits'        => array( '10.11.12', '10.11.12' ),
		);
	}

	/**
	 * @dataProvider libraries_of_this_wordpress
	 *
	 * @param string $library The library's version.
	 * @param string $core    What WordPress says.
	 */
	public function test_the_run_starts_under_the_library_of_its_wordpress_and_says_both( string $library, string $core ): void {
		$file = $this->core( 'this-core', $core );
		$run  = $this->run_script(
			array(),
			array(
				'WPCHECKPOINT_TEST_LIBRARY_TAG'       => $library,
				'WPCHECKPOINT_TEST_LIBRARY_PACKAGE'   => $library,
				'WPCHECKPOINT_TEST_CORE_VERSION_FILE' => $file,
			)
		);
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertStringContainsString( 'WordPress test library of this run: tag ' . $library . ', package.json ' . $library . '; WordPress ' . $core . ' (' . ExpectedPath::slashed( $file ) . ")\n", $run['stderr'] );
	}

	/**
	 * @return array<string, array{0: string, 1: string}> What WordPress says, the library's package.json.
	 */
	public function wordpress_before_its_release(): array {
		return array(
			'a nightly build'        => array( '7.3-alpha-61234', '7.3.0' ),
			'a beta'                 => array( '7.3-beta2-61500', '7.3.0' ),
			'a release candidate'    => array( '7.3-RC1', '7.3.0' ),
			'numbers of two digits'  => array( '10.11-alpha-70000', '10.11.0' ),
		);
	}

	/**
	 * @dataProvider wordpress_before_its_release
	 *
	 * @param string $core    What WordPress says.
	 * @param string $package The library's package.json.
	 */
	public function test_a_wordpress_before_its_release_is_run_on_only_when_asked_for_by_name_and_the_summary_says_so( string $core, string $package ): void {
		$given = array(
			'WPCHECKPOINT_TEST_LIBRARY_TAG'       => '',
			'WPCHECKPOINT_TEST_LIBRARY_PACKAGE'   => $package,
			'WPCHECKPOINT_TEST_CORE_VERSION_FILE' => $this->core( 'nightly', $core ),
		);

		// Not asked for, or asked for in other words: refused as before.
		foreach ( array( null, '', '0', 'true', 'yes', '11', ' 1' ) as $said ) {
			list( $code, $stderr ) = $this->not_started( $given + array( 'WPCHECKPOINT_TEST_ALLOW_PRERELEASE' => $said ) );
			$this->assertSame( 78, $code, var_export( $said, true ) . ': ' . $stderr );
			$this->assertStringContainsString( 'the run does not start', $stderr );
		}

		$run = $this->run_script( array(), $given + array( 'WPCHECKPOINT_TEST_ALLOW_PRERELEASE' => '1' ) );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertStringContainsString( 'WordPress ' . $core . ' is before its release, and the run was asked for by name', $run['stderr'] );
		$this->assertStringContainsString( 'Integration run summary: on WordPress ' . $core . ', before its release. Not evidence that the code is ready', $run['stderr'] );
		$this->assertStringContainsString( 'Integration run summary: default counts.', $run['stderr'], 'the other summary line stays' );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}> Tag, package.json, WordPress, words of the refusal.
	 */
	public function not_what_goes_with_a_prerelease(): array {
		return array(
			'a release\'s library, by its tag'      => array( '7.3.0', '7.3.0', '7.3-RC1', 'the WordPress test library is at a tag (7.3.0)' ),
			'a tag and no package'                  => array( '7.3.0', '', '7.3-RC1', 'the WordPress test library is at a tag (7.3.0)' ),
			'the library of the version before'     => array( '', '7.2.0', '7.3-alpha-61234', 'package.json says 7.2.0, not 7.3.0' ),
			'the library of the version after'      => array( '', '7.4.0', '7.3-alpha-61234', 'package.json says 7.4.0, not 7.3.0' ),
			'a patch version in the package'        => array( '', '7.3.1', '7.3-alpha-61234', 'package.json says 7.3.1, not 7.3.0' ),
			'no package'                            => array( '', '', '7.3-alpha-61234', 'package.json says nothing, not 7.3.0' ),
			'a branch\'s name for the package'      => array( '', 'trunk', '7.3-alpha-61234', 'package.json says trunk, not 7.3.0' ),
			'a maintenance branch between releases' => array( '', '7.2.0', '7.2.1-alpha-60000', 'was not given' ),
			'another word after the version'        => array( '', '7.3.0', '7.3-dev', 'was not given' ),
			'no number after the dot'               => array( '', '7.3.0', '7.-alpha', 'was not given' ),
			'something before the version'          => array( '', '7.3.0', 'v7.3-alpha-61234', 'was not given' ),
			'a character a version has not'         => array( '', '7.3.0', '7.3-alpha 61234', 'was not given' ),
		);
	}

	/**
	 * @dataProvider not_what_goes_with_a_prerelease
	 *
	 * @param string $tag      The tag given.
	 * @param string $package  The package's version given.
	 * @param string $core     What WordPress says.
	 * @param string $expected Words of the refusal.
	 */
	public function test_the_allowance_for_a_wordpress_before_its_release_takes_no_tag_and_the_package_of_its_branch( string $tag, string $package, string $core, string $expected ): void {
		list( $code, $stderr ) = $this->not_started(
			array(
				'WPCHECKPOINT_TEST_ALLOW_PRERELEASE'  => '1',
				'WPCHECKPOINT_TEST_LIBRARY_TAG'       => $tag,
				'WPCHECKPOINT_TEST_LIBRARY_PACKAGE'   => $package,
				'WPCHECKPOINT_TEST_CORE_VERSION_FILE' => $this->core( 'nightly', $core ),
			)
		);
		$this->assertSame( 78, $code, $stderr );
		$this->assertStringContainsString( $expected, $stderr );
		$this->assertStringContainsString( 'the run does not start', $stderr );
	}

	public function test_a_run_asked_for_on_a_prerelease_is_judged_as_any_other_when_wordpress_is_a_release(): void {
		$asked = array( 'WPCHECKPOINT_TEST_ALLOW_PRERELEASE' => '1' );

		list( $code, $stderr ) = $this->not_started(
			$asked + array(
				'WPCHECKPOINT_TEST_LIBRARY_TAG'     => '7.1.4',
				'WPCHECKPOINT_TEST_LIBRARY_PACKAGE' => '7.1.4',
			)
		);
		$this->assertSame( 78, $code, $stderr );
		$this->assertStringContainsString( 'The WordPress test library is 7.1.4 and WordPress is 7.2:', $stderr );

		list( $code, $stderr ) = $this->not_started( $asked + array( 'WPCHECKPOINT_TEST_LIBRARY_TAG' => '' ) );
		$this->assertSame( 78, $code, $stderr );
		$this->assertStringContainsString( 'was not given', $stderr );

		$run = $this->run_script( array(), $asked );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertStringContainsString( 'Integration run summary: default counts.', $run['stderr'] );
		$this->assertStringNotContainsString( 'before its release', $run['stderr'] );
	}

	public function test_the_run_says_the_wp_cli_its_tests_start(): void {
		$this->fake_wp( $this->sandbox . '/wpbin', 'WP-CLI 7.7.7' );
		$run = $this->run_script( array(), array( 'PATH' => $this->sandbox . '/wpbin:' . getenv( 'PATH' ) ) );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertStringContainsString( 'WP-CLI of this run: WP-CLI 7.7.7 (' . ExpectedPath::slashed( $this->sandbox, 'wpbin', 'wp' ) . ")\n", $run['stderr'] );

		// A notice of PHP's before the version, and words on the error output: the line that names the version is read.
		file_put_contents( $this->sandbox . '/wpbin/wp', "#!/bin/sh\necho 'WP-CLI 0.0.1 on the error output' >&2\necho 'Deprecated: something'\necho 'WP-CLI 7.7.8'\necho 'WP-CLI 0.0.0'\n" );
		$run = $this->run_script( array(), array( 'PATH' => $this->sandbox . '/wpbin:' . getenv( 'PATH' ) ) );
		$this->assertStringContainsString( 'WP-CLI of this run: WP-CLI 7.7.8 (', $run['stderr'] );
		file_put_contents( $this->sandbox . '/wpbin/wp', "#!/bin/sh\necho 'Error: no version here'\nexit 1\n" );
		$run = $this->run_script( array(), array( 'PATH' => $this->sandbox . '/wpbin:' . getenv( 'PATH' ) ) );
		$this->assertStringContainsString( 'WP-CLI of this run: no answer to --version (', $run['stderr'] );

		if ( '' !== trim( (string) shell_exec( 'command -v wp' ) ) ) {
			return; // A wp of this machine's own is said in its place; the line without one cannot be shown here.
		}
		$run = $this->run_script( array() );
		$this->assertSame( 0, $run['code'], 'a run without wp starts all the same: ' . $run['stderr'] );
		$this->assertStringContainsString( "WP-CLI of this run: none (no wp on the PATH).\n", $run['stderr'] );
	}

	public function test_the_run_hands_its_tests_a_wp_cli_older_than_2_12_and_says_which_or_that_there_is_none(): void {
		mkdir( $this->sandbox . '/output' );
		$own = $this->sandbox . '/wpbin';
		$this->fake_wp( $own, 'WP-CLI 2.7.1' );
		$path = array( 'PATH' => $own . ':' . getenv( 'PATH' ) );

		// The container's own wp, when it is older than 2.12.
		$run = $this->run_script( array(), $path );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertStringContainsString( 'Older WP-CLI of this run: WP-CLI 2.7.1 (' . ExpectedPath::slashed( $own, 'wp' ) . ")\n", $run['stderr'] );
		$this->assertSame( ExpectedPath::slashed( $own, 'wp' ), $run['call']['old_wp'] );
		Sandbox::remove( $this->sandbox . '/call.json' );

		// It stays the one handed on when a pinned WP-CLI goes first on the PATH for the run's other tests.
		$pinned = $this->sandbox . '/output/wp-cli/9.9.9';
		$env    = $path + array(
			'WPCHECKPOINT_TEST_WP_CLI' => '9.9.9',
			'WPCHECKPOINT_WP_CLI_PINS' => '9.9.9 ' . $this->fake_wp( $pinned, 'WP-CLI 9.9.9' ),
		);
		$run    = $this->run_script( array(), $env );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertStringContainsString( 'WP-CLI of this run: WP-CLI 9.9.9 (', $run['stderr'] );
		$this->assertSame( ExpectedPath::slashed( $own, 'wp' ), $run['call']['old_wp'] );
		Sandbox::remove( $this->sandbox . '/call.json' );

		// Not older than 2.12: none, and said so.
		foreach ( array( 'WP-CLI 2.12.0', 'WP-CLI 3.0.1', 'Error: no version here' ) as $says ) {
			file_put_contents( $own . '/wp', "#!/bin/sh\necho '{$says}'\n" );
			$run = $this->run_script( array(), $path );
			$this->assertSame( 0, $run['code'], $run['stderr'] );
			$this->assertStringContainsString( "Older WP-CLI of this run: none (the container's own wp is not older than 2.12, and WPCHECKPOINT_TEST_OLD_WP_CLI names none).\n", $run['stderr'], $says );
			$this->assertSame( '', $run['call']['old_wp'], $says );
			Sandbox::remove( $this->sandbox . '/call.json' );
		}

		// A pinned one named: checked, and handed on in place of the container's own.
		$old  = $this->sandbox . '/output/wp-cli/2.0.0';
		$pins = '2.0.0 ' . $this->fake_wp( $old, 'WP-CLI 2.0.0' );
		$run  = $this->run_script(
			array(),
			$path + array(
				'WPCHECKPOINT_TEST_OLD_WP_CLI' => '2.0.0',
				'WPCHECKPOINT_WP_CLI_PINS'     => $pins,
			)
		);
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertStringContainsString( 'Older WP-CLI of this run: WP-CLI 2.0.0 (' . ExpectedPath::slashed( $old, 'wp' ) . ")\n", $run['stderr'] );
		$this->assertSame( ExpectedPath::slashed( $old, 'wp' ), $run['call']['old_wp'] );
		Sandbox::remove( $this->sandbox . '/call.json' );

		// A pinned one that is not older than 2.12, or not the pinned content: the run does not start.
		$new = $this->sandbox . '/output/wp-cli/2.12.0';
		list( $code, $stderr ) = $this->not_started(
			$path + array(
				'WPCHECKPOINT_TEST_OLD_WP_CLI' => '2.12.0',
				'WPCHECKPOINT_WP_CLI_PINS'     => '2.12.0 ' . $this->fake_wp( $new, 'WP-CLI 2.12.0' ),
			)
		);
		$this->assertSame( 1, $code, $stderr );
		$this->assertStringContainsString( 'The pinned WP-CLI 2.12.0 was asked for as one older than 2.12, and it says WP-CLI 2.12.0; the run does not start.', $stderr );
		file_put_contents( $old . '/wp', "#!/bin/sh\necho 'WP-CLI 2.0.0'\n# changed\n" );
		list( $code, $stderr ) = $this->not_started(
			$path + array(
				'WPCHECKPOINT_TEST_OLD_WP_CLI' => '2.0.0',
				'WPCHECKPOINT_WP_CLI_PINS'     => $pins,
			)
		);
		$this->assertSame( 1, $code, $stderr );
		$this->assertStringContainsString( 'is not WP-CLI 2.0.0 as pinned', $stderr );
	}

	public function test_a_pinned_wp_cli_is_checked_and_put_first_on_the_path_or_the_run_does_not_start(): void {
		mkdir( $this->sandbox . '/output' );
		$dir = $this->sandbox . '/output/wp-cli/9.9.9';
		$sum = $this->fake_wp( $dir, 'WP-CLI 9.9.9' );
		$this->fake_wp( $this->sandbox . '/wpbin', 'WP-CLI 7.7.7' );
		$env = array(
			'PATH'                     => $this->sandbox . '/wpbin:' . getenv( 'PATH' ),
			'WPCHECKPOINT_TEST_WP_CLI' => '9.9.9',
			'WPCHECKPOINT_WP_CLI_PINS' => '9.9.9 ' . $sum,
		);
		$run = $this->run_script( array(), $env );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertStringContainsString( 'WP-CLI of this run: WP-CLI 9.9.9 (' . ExpectedPath::slashed( $dir, 'wp' ) . ")\n", $run['stderr'], 'the pinned one, not the one that was on the PATH' );
		$this->assertStringStartsWith( $dir . ':' . ExpectedPath::slashed( $this->sandbox, 'wpbin' ) . ':', (string) $run['call']['path'], 'the tests find it first' );
		Sandbox::remove( $this->sandbox . '/call.json' );

		// The control of the three refusals below: without the variable the same run takes the wp of the PATH.
		$run = $this->run_script( array(), array( 'WPCHECKPOINT_TEST_WP_CLI' => '' ) + $env );
		$this->assertStringContainsString( 'WP-CLI of this run: WP-CLI 7.7.7 (', $run['stderr'] );
		Sandbox::remove( $this->sandbox . '/call.json' );

		// The file says another version than the one asked for (pinned under the wrong name).
		list( $code, $stderr ) = $this->not_started( array( 'WPCHECKPOINT_TEST_WP_CLI' => '9.9.8', 'WPCHECKPOINT_WP_CLI_PINS' => '9.9.8 ' . $this->fake_wp( $this->sandbox . '/output/wp-cli/9.9.8', 'WP-CLI 9.9.9' ) ) + $env );
		$this->assertSame( 1, $code, $stderr );
		$this->assertStringContainsString( 'The pinned WP-CLI 9.9.8 was asked for, and wp says otherwise; the run does not start.', $stderr );

		// Not the pinned content.
		file_put_contents( $dir . '/wp', "#!/bin/sh\necho 'WP-CLI 9.9.9'\n# changed\n" );
		list( $code, $stderr ) = $this->not_started( $env );
		$this->assertSame( 1, $code, $stderr );
		$this->assertStringContainsString( 'is not WP-CLI 9.9.9 as pinned', $stderr );
		$this->assertStringNotContainsString( 'WP-CLI of this run', $stderr, 'it was not run, not even for its version' );

		// Not fetched, and a version that is not pinned.
		Sandbox::remove( $dir );
		list( $code, $stderr ) = $this->not_started( $env );
		$this->assertSame( 1, $code, $stderr );
		$this->assertStringContainsString( 'No pinned WP-CLI 9.9.9 at ', $stderr );
		list( $code, $stderr ) = $this->not_started( array( 'WPCHECKPOINT_TEST_WP_CLI' => '9.9.7' ) + $env );
		$this->assertSame( 1, $code, $stderr );
		$this->assertStringContainsString( 'WP-CLI 9.9.7 is not pinned here', $stderr );
	}

	public function test_the_runs_temporary_directory_goes_with_it_and_fails_nothing(): void {
		$run = $this->run_script( array(), array( 'FAKE_TEMP' => '1' ) );
		$this->assertSame( 0, $run['code'], 'the leftover check, not the script, judges what tests leave there: ' . $run['stderr'] );
		$this->assertTrue( $run['call']['left_in_temp'], 'the control: the suite left an entry in its temporary directory' );
		$this->assertSame( array(), $this->work_dirs(), 'removed, with what was in its temporary directory' );
	}

	public function test_the_plugins_directory_is_found_whatever_cdpath_says(): void {
		// Called as the npm scripts do, by a relative path from the plugin's directory, with a CDPATH under which
		// "bin/.." would be another directory. (Nothing is written from here: the run goes to its own directory.)
		mkdir( $this->sandbox . '/bin' );
		$run = $this->run_script( array(), array( 'CDPATH' => $this->sandbox ), true );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertSame( ExpectedPath::slashed( (string) realpath( dirname( __DIR__, 3 ) ), 'phpunit.xml.dist' ), $run['call']['argv'][1] );
		$this->assertSame( ExpectedPath::slashed( $this->sandbox, 'tmp' ), dirname( (string) $run['call']['cwd'], 2 ) );
	}

	public function test_a_local_phpunit_xml_is_the_configuration_when_there_is_one(): void {
		// A copy of the script in a plugin directory of its own: nothing is written to the repository.
		$script = $this->plugin_copy();
		$this->assertSame( ExpectedPath::slashed( $this->sandbox, 'plugin/phpunit.xml.dist' ), $this->run_script( array(), array(), false, $script )['call']['argv'][1], 'the control: the distributed one' );
		file_put_contents( $this->sandbox . '/plugin/phpunit.xml', '<phpunit/>' );
		$this->assertSame( ExpectedPath::slashed( $this->sandbox, 'plugin/phpunit.xml' ), $this->run_script( array(), array(), false, $script )['call']['argv'][1] );
	}

	/**
	 * Start the script without waiting for it.
	 *
	 * @param array<string,string> $extra Environment.
	 * @return array{0: resource, 1: array<int, resource>, 2: int} The process, its pipes, its ID.
	 */
	private function start_script( array $extra ): array {
		$env     = array_merge(
			array(
				'PATH'                      => (string) getenv( 'PATH' ),
				'TMPDIR'                    => $this->sandbox . '/tmp',
				'WPCHECKPOINT_TEST_PHPUNIT' => $this->sandbox . '/phpunit',
				'FAKE_EXIT'                 => '0',
				'WPCHECKPOINT_TEST_LOCK'    => $this->sandbox . '/run.lock',
				'WPCHECKPOINT_TEST_LIBRARY_TAG' => '7.2.0',
				'WPCHECKPOINT_TEST_LIBRARY_PACKAGE' => '7.2.0',
				'WPCHECKPOINT_TEST_CORE_VERSION_FILE' => $this->sandbox . '/core/version.php',
			),
			$extra
		);
		$pipes   = array();
		$process = proc_open( array( 'sh', dirname( __DIR__, 3 ) . '/bin/test-integration.sh' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $this->sandbox, $env );
		$this->assertIsResource( $process );
		return array( $process, $pipes, (int) proc_get_status( $process )['pid'] );
	}

	/**
	 * Wait for a started script to end.
	 *
	 * @param array{0: resource, 1: array<int, resource>, 2: int} $run From start_script().
	 * @return array{code: int, stderr: string}
	 */
	private static function finish( array $run ): array {
		stream_get_contents( $run[1][1] );
		$stderr = (string) stream_get_contents( $run[1][2] );
		fclose( $run[1][1] );
		fclose( $run[1][2] );
		return array(
			'code'   => proc_close( $run[0] ),
			'stderr' => $stderr,
		);
	}

	public function test_a_second_run_is_refused_while_the_first_is_running_and_the_first_is_named(): void {
		$lock  = $this->sandbox . '/run.lock';
		$go    = $this->sandbox . '/go';
		$first = $this->start_script( array( 'FAKE_WAIT' => $go, 'FAKE_RECORD' => $this->sandbox . '/first.json' ) );
		// Until the run has written its name: the script makes the file as it takes the lock and writes the name into
		// it after, so a file that is there may still be empty.
		for ( $i = 0; $i < 500 && ( ! is_file( $lock ) || 1 !== preg_match( '/\A[0-9]+\n[^\n]+\n[0-9a-f]{16}\n/', (string) file_get_contents( $lock ) ) ); $i++ ) {
			usleep( 20000 );
		}
		try {
			$this->assertFileExists( $lock, 'the first run holds the lock' );
			$this->assertSame( (string) $first[2], trim( (string) strtok( (string) file_get_contents( $lock ), "\n" ) ), 'by its process ID' );
			$named = explode( "\n", (string) file_get_contents( $lock ) );
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/D', $named[2] ?? '', 'and its run ID, of the form' );

			$second = self::finish( $this->start_script( array( 'FAKE_RECORD' => $this->sandbox . '/second.json' ) ) );
			$this->assertSame( 75, $second['code'], $second['stderr'] );
			$this->assertStringContainsString( 'Another integration run is in progress (lock ' . $lock . ', which names process ' . $first[2] . ', started ', $second['stderr'] );
			$this->assertFileDoesNotExist( $this->sandbox . '/second.json', 'the second run never started PHPUnit' );
		} finally {
			touch( $go );
			$done = self::finish( $first );
		}
		$this->assertSame( 0, $done['code'], $done['stderr'] );
		$this->assertFileExists( $this->sandbox . '/first.json', 'the control: a run that starts PHPUnit is seen to' );
		$this->assertSame( $named[2], json_decode( (string) file_get_contents( $this->sandbox . '/first.json' ), true )['run_id'], 'the ID PHPUnit is given is the one in the lock' );
		$this->assertSame( '', (string) file_get_contents( $lock ), 'released when the run ends: its name taken out' );

		$third = $this->run_script( array() );
		$this->assertSame( 0, $third['code'], 'and the next run goes ahead: ' . $third['stderr'] );
	}

	public function test_a_name_left_in_the_lock_is_taken_over_when_no_run_holds_it(): void {
		$lock = $this->sandbox . '/run.lock';
		// What names the holder is the flock, not the name in the file: a name left by a run that was killed, whether
		// that process is gone or its ID now belongs to a live process (this test's), holds nothing.
		$ended = proc_open( array( 'sh', '-c', 'exit 0' ), array(), $pipes );
		$this->assertIsResource( $ended );
		$gone = (int) proc_get_status( $ended )['pid'];
		proc_close( $ended );
		foreach ( array( $gone => 'an ended process', getmypid() => 'a live process' ) as $pid => $what ) {
			file_put_contents( $lock, $pid . "\n2026-01-01 00:00:00 UTC\n" );
			$run = $this->run_script( array() );
			$this->assertSame( 0, $run['code'], $what . ': ' . $run['stderr'] );
			$this->assertStringContainsString( 'Taking over the lock of an integration run that ended without releasing it: process ' . $pid . ', started 2026-01-01 00:00:00 UTC', $run['stderr'], $what );
			$this->assertSame( '', (string) file_get_contents( $lock ), $what . ': released at the end' );
		}
	}

	public function test_a_lock_file_this_run_cannot_write_still_keeps_runs_apart(): void {
		$lock = $this->sandbox . '/run.lock';
		$go   = $this->sandbox . '/go';
		$first = $this->start_script( array( 'FAKE_WAIT' => $go, 'FAKE_RECORD' => $this->sandbox . '/first.json' ) );
		try {
			$this->assertTrue( self::until( static function () use ( $lock ): bool {
				return '' !== (string) @file_get_contents( $lock );
			} ), 'the first run holds the lock' );
			chmod( $lock, 0444 ); // As another user's file would be to this run.
			if ( is_writable( $lock ) ) {
				$this->markTestSkipped( 'A read-only file is still writable here (the tests run as root).' );
			}
			$second = self::finish( $this->start_script( array( 'FAKE_RECORD' => $this->sandbox . '/second.json' ) ) );
			$this->assertSame( 75, $second['code'], 'read-only, the lock is still taken, and refused: ' . $second['stderr'] );
		} finally {
			touch( $go );
			self::finish( $first );
		}
		$named = (string) file_get_contents( $lock ); // The first run could not empty it either.
		$third = $this->run_script( array() );
		$this->assertSame( 0, $third['code'], 'and taken when free: ' . $third['stderr'] );
		$this->assertSame( $named, (string) file_get_contents( $lock ), 'without writing its name into another\'s file' );
		chmod( $lock, 0644 );
	}

	/**
	 * Wait until a condition holds, at most five seconds.
	 */
	private static function until( callable $condition ): bool {
		for ( $i = 0; $i < 250; $i++ ) {
			clearstatcache();
			if ( $condition() ) {
				return true;
			}
			usleep( 20000 );
		}
		return false;
	}

	public function test_a_run_whose_shell_was_killed_keeps_the_lock_while_its_phpunit_runs(): void {
		if ( ! function_exists( 'posix_kill' ) ) {
			$this->markTestSkipped( 'Needs ext-posix to see whether the PHPUnit process lives.' );
		}
		$lock = $this->sandbox . '/run.lock';
		$go   = $this->sandbox . '/go';
		$pid  = $this->sandbox . '/phpunit.pid';
		$run  = $this->start_script( array( 'FAKE_WAIT' => $go, 'FAKE_PID' => $pid, 'FAKE_RECORD' => $this->sandbox . '/first.json' ) );
		try {
			$this->assertTrue( self::until( static function () use ( $pid ): bool {
				return is_file( $pid ) && '' !== (string) file_get_contents( $pid );
			} ), 'its PHPUnit started' );
			proc_terminate( $run[0], 9 ); // The shell only, as a timeout's SIGKILL would: its PHPUnit goes on.
			$this->assertTrue( self::until( static function () use ( $run ): bool {
				return ! proc_get_status( $run[0] )['running'];
			} ), 'the shell is gone' );
			$this->assertTrue( posix_kill( (int) file_get_contents( $pid ), 0 ), 'the control: its PHPUnit still runs' );

			$second = self::finish( $this->start_script( array( 'FAKE_RECORD' => $this->sandbox . '/second.json' ) ) );
			$this->assertSame( 75, $second['code'], 'refused while the PHPUnit runs: ' . $second['stderr'] );
			$this->assertStringContainsString( 'which names process ' . $run[2] . ',', $second['stderr'] );
			$this->assertFileDoesNotExist( $this->sandbox . '/second.json' );
		} finally {
			touch( $go );
			self::finish( $run );
		}
		$this->assertTrue( self::until( static function () use ( $pid ): bool {
			return ! posix_kill( (int) file_get_contents( $pid ), 0 );
		} ), 'its PHPUnit ended' );
		$third = $this->run_script( array() );
		$this->assertSame( 0, $third['code'], $third['stderr'] );
		$this->assertStringContainsString( 'Taking over the lock of an integration run that ended without releasing it: process ' . $run[2] . ',', $third['stderr'], 'the killed run is named' );
	}

	public function test_an_interrupted_run_releases_the_lock_and_cleans_up(): void {
		$lock = $this->sandbox . '/run.lock';
		$go   = $this->sandbox . '/go';
		$pid  = $this->sandbox . '/phpunit.pid';
		$run  = $this->start_script( array( 'FAKE_WAIT' => $go, 'FAKE_PID' => $pid, 'FAKE_RECORD' => $this->sandbox . '/first.json' ) );
		$this->assertTrue( self::until( static function () use ( $pid ): bool {
			return is_file( $pid ) && '' !== (string) file_get_contents( $pid );
		} ), 'its PHPUnit started' );
		$this->assertCount( 1, $this->work_dirs(), 'the control: the run has its directory' );
		proc_terminate( $run[0], 2 ); // SIGINT to the shell: it ends once its PHPUnit has.
		touch( $go );
		$done = self::finish( $run );
		$this->assertSame( 130, $done['code'], $done['stderr'] );
		$this->assertSame( array(), $this->work_dirs(), 'its directory is cleaned up' );
		$this->assertSame( '', (string) file_get_contents( $lock ), 'and the lock released' );
	}

	public function test_the_suites_status_is_the_scripts(): void {
		$run = $this->run_script( array(), array( 'FAKE_EXIT' => '3' ) );
		$this->assertSame( 3, $run['code'] );
		$this->assertSame( array(), $this->work_dirs() );
	}

	public function test_what_the_suite_leaves_in_its_directory_is_kept_and_fails_the_run(): void {
		$run = $this->run_script( array(), array( 'FAKE_LEAVE' => '1' ) );
		$this->assertSame( 1, $run['code'], 'a passing suite that wrote to a relative path fails' );
		$this->assertStringContainsString( 'left files in its working directory', $run['stderr'] );
		$dirs = $this->work_dirs();
		$this->assertCount( 1, $dirs, 'kept to be looked at' );
		$this->assertFileExists( $this->sandbox . '/tmp/' . $dirs[0] . '/cwd/left.txt' );

		$run = $this->run_script( array(), array( 'FAKE_LEAVE' => '1', 'FAKE_EXIT' => '2' ) );
		$this->assertSame( 2, $run['code'], 'a failing suite keeps its own status' );
	}

	/**
	 * The log PHPUnit was told to write, for a run asked for `--log-junit junit.xml`.
	 *
	 * @param array{code: int, stderr: string, call: array<string, mixed>} $run The run.
	 */
	private static function log_of( array $run ): string {
		$argv = (array) $run['call']['argv'];
		return basename( (string) $argv[ (int) array_search( '--log-junit', $argv, true ) + 1 ] );
	}

	public function test_a_relative_output_carries_the_commit_checked_out_and_the_moment_and_none_is_written_over(): void {
		$script = $this->plugin_copy();
		$git    = $this->sandbox . '/plugin/.git';
		$sha    = '0123456789abcdef0123456789abcdef01234567';
		$other  = 'fedcba9876543210fedcba9876543210fedcba98';
		mkdir( $git . '/refs/heads/wip', 0755, true );
		$junit = array( '--log-junit', 'junit.xml' );

		// A commit checked out by itself; a branch, its commit in a file of its own or among the packed ones.
		file_put_contents( $git . '/HEAD', $sha . "\n" );
		$run = $this->run_script( $junit, array(), false, $script );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertMatchesRegularExpression( '/\Ajunit-0123456-\d{8}T\d{6}Z\.xml\z/', self::log_of( $run ) );
		$this->assertStringContainsString( 'Result files of this run: ' . substr( self::log_of( $run ), 6, -4 ) . ' in their names', $run['stderr'], 'said as the run starts' );
		$this->assertLessThan( 120, abs( time() - (int) \DateTime::createFromFormat( 'Ymd\THis\Z', substr( self::log_of( $run ), 14, -4 ), new \DateTimeZone( 'UTC' ) )->getTimestamp() ), 'the moment is this one, in UTC' );
		file_put_contents( $git . '/HEAD', "ref: refs/heads/wip/some-branch\n" );
		file_put_contents( $git . '/refs/heads/wip/some-branch', $other . "\n" );
		$this->assertStringStartsWith( 'junit-fedcba9-', self::log_of( $this->run_script( $junit, array(), false, $script ) ) );
		file_put_contents( $git . '/HEAD', "ref: refs/heads/packed\n" );
		file_put_contents( $git . '/packed-refs', "# pack-refs with: peeled fully-peeled sorted\n" . $other . " refs/heads/packed-other\n" . $sha . " refs/heads/packed\n" );
		$this->assertStringStartsWith( 'junit-0123456-', self::log_of( $this->run_script( $junit, array(), false, $script ) ) );

		// No commit that can be read: said as that, never another's.
		file_put_contents( $git . '/stray', $other . "\n" ); // A commit's name in a file that is no branch.
		foreach ( array( "ref: refs/heads/not-there\n", "gitdir: /somewhere/else\n", "0123456\n", "ref: refs/heads/../../stray\n", "ref: stray\n" . $sha . "\n" ) as $head ) {
			file_put_contents( $git . '/HEAD', $head );
			$this->assertMatchesRegularExpression( '/\Ajunit-nocommit-\d{8}T\d{6}Z\.xml\z/', self::log_of( $this->run_script( $junit, array(), false, $script ) ), $head );
		}

		// The caller's stamp is the one used; a name without an extension gets it at its end.
		$given = array( 'WPCHECKPOINT_TEST_STAMP' => 'abc1234-dirty-20010101T000000Z' );
		$run   = $this->run_script( array( '--log-junit', 'junit.xml', '--coverage-html', 'report.d/coverage' ), $given, false, $script );
		$this->assertSame( 'junit-abc1234-dirty-20010101T000000Z.xml', self::log_of( $run ) );
		$this->assertContains( ExpectedPath::slashed( $this->sandbox, 'output/report.d/coverage-abc1234-dirty-20010101T000000Z' ), $run['call']['argv'] );

		// A name that is there already: the run does not start, and the file is as it was.
		file_put_contents( $this->sandbox . '/output/junit-abc1234-dirty-20010101T000000Z.xml', 'an earlier result' );
		$process = proc_open( array( 'sh', $script, '--log-junit=junit.xml' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $this->sandbox, array( 'PATH' => (string) getenv( 'PATH' ), 'TMPDIR' => $this->sandbox . '/tmp', 'WPCHECKPOINT_TEST_PHPUNIT' => $this->sandbox . '/phpunit', 'FAKE_RECORD' => $this->sandbox . '/refused.json', 'WPCHECKPOINT_TEST_LOCK' => $this->sandbox . '/run.lock', 'WPCHECKPOINT_TEST_OUTPUT_DIR' => $this->sandbox . '/output' ) + $given );
		stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		$this->assertSame( 1, proc_close( $process ), $stderr );
		$this->assertStringContainsString( 'junit-abc1234-dirty-20010101T000000Z.xml is there already; nothing is written over, and the run does not start.', $stderr );
		$this->assertFileDoesNotExist( $this->sandbox . '/refused.json', 'PHPUnit was not called' );
		$this->assertSame( 'an earlier result', file_get_contents( $this->sandbox . '/output/junit-abc1234-dirty-20010101T000000Z.xml' ) );
		$this->assertSame( array(), $this->work_dirs(), 'and it cleans up' );

		// What is not a stamp is not put in a name.
		foreach ( array( 'abc1234', '../x-20010101T000000Z', 'abc1234-20010101T000000', "abc1234-20010101T000000Z\nabc1234-20010101T000000Z" ) as $bad ) {
			$process = proc_open( array( 'sh', $script, '--log-junit=other.xml' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $this->sandbox, array( 'PATH' => (string) getenv( 'PATH' ), 'TMPDIR' => $this->sandbox . '/tmp', 'WPCHECKPOINT_TEST_PHPUNIT' => $this->sandbox . '/phpunit', 'FAKE_RECORD' => $this->sandbox . '/refused.json', 'WPCHECKPOINT_TEST_LOCK' => $this->sandbox . '/run.lock', 'WPCHECKPOINT_TEST_OUTPUT_DIR' => $this->sandbox . '/output', 'WPCHECKPOINT_TEST_STAMP' => $bad ) );
			stream_get_contents( $pipes[1] );
			$stderr = (string) stream_get_contents( $pipes[2] );
			$this->assertSame( 1, proc_close( $process ), $bad );
			$this->assertStringContainsString( 'is not one (<commit>[-dirty]-<YYYYMMDD>T<HHMMSS>Z); the run does not start.', $stderr, $bad );
			$this->assertFileDoesNotExist( $this->sandbox . '/refused.json', 'PHPUnit was not called' );
		}
	}

	/**
	 * A copy of the script in a plugin's layout of its own in the sandbox, with a file under src/ and one under tests/.
	 *
	 * @return string The copy of the script.
	 */
	private function plugin_copy(): string {
		foreach ( array( 'bin', 'src', 'tests', 'build' ) as $dir ) {
			mkdir( $this->sandbox . '/plugin/' . $dir, 0755, true );
		}
		copy( dirname( __DIR__, 3 ) . '/bin/test-integration.sh', $this->sandbox . '/plugin/bin/test-integration.sh' );
		mkdir( $this->sandbox . '/plugin/tests/Fixtures' );
		copy( dirname( __DIR__, 2 ) . '/Fixtures/maintenance-precheck.php', $this->sandbox . '/plugin/tests/Fixtures/maintenance-precheck.php' ); // The check before PHPUnit.
		copy( dirname( __DIR__, 2 ) . '/Fixtures/plugin-entries.php', $this->sandbox . '/plugin/tests/Fixtures/plugin-entries.php' ); // And the count.
		copy( dirname( __DIR__, 2 ) . '/Fixtures/leftovers-precheck.php', $this->sandbox . '/plugin/tests/Fixtures/leftovers-precheck.php' ); // And what an earlier run left.
		copy( dirname( __DIR__, 2 ) . '/Fixtures/jobs-table-precheck.php', $this->sandbox . '/plugin/tests/Fixtures/jobs-table-precheck.php' ); // And the jobs table.
		file_put_contents( $this->sandbox . '/plugin/phpunit.xml.dist', '<phpunit/>' );
		file_put_contents( $this->sandbox . '/plugin/src/Code.php', '<?php // the code' );
		file_put_contents( $this->sandbox . '/plugin/tests/CodeTest.php', '<?php // its test' );
		return $this->sandbox . '/plugin/bin/test-integration.sh';
	}

	public function test_a_run_during_which_the_code_changed_is_not_valid(): void {
		$script = $this->plugin_copy();
		$run    = $this->run_script( array(), array(), false, $script );
		$this->assertSame( 0, $run['code'], 'the control: a run on code that stays as it is is valid: ' . $run['stderr'] );
		$this->assertStringNotContainsString( 'not valid', $run['stderr'] );

		$run = $this->run_script( array(), array( 'FAKE_CHANGE' => $this->sandbox . '/plugin/build/junit.xml' ), false, $script );
		$this->assertSame( 0, $run['code'], 'what the run writes outside src/ and tests/ (its log) changes nothing: ' . $run['stderr'] );

		// The standalone HTTP test's one-time key, written under tests/ while it runs (and left if the run dies there).
		mkdir( $this->sandbox . '/plugin/tests/Fixtures/Standalone/http', 0755, true );
		$run = $this->run_script( array(), array( 'FAKE_CHANGE' => $this->sandbox . '/plugin/tests/Fixtures/Standalone/http/probe.key' ), false, $script );
		$this->assertSame( 0, $run['code'], 'the one-time key the suite writes changes nothing: ' . $run['stderr'] );

		$run = $this->run_script( array(), array( 'FAKE_CHANGE' => $this->sandbox . '/plugin/src/Code.php' ), false, $script );
		$this->assertSame( 70, $run['code'], 'a passing suite on code that changed under it is not valid' );
		$this->assertStringContainsString( 'This run is not valid: files under src/ or tests/ changed while it ran', $run['stderr'] );
		$this->assertSame( array(), $this->work_dirs(), 'and it still cleans up' );

		$run = $this->run_script( array(), array( 'FAKE_CHANGE' => $this->sandbox . '/plugin/tests/NewTest.php' ), false, $script );
		$this->assertSame( 70, $run['code'], 'a file added under tests/ is a change' );

		$run = $this->run_script( array(), array( 'FAKE_CHANGE' => $this->sandbox . '/plugin/tests/CodeTest.php', 'FAKE_EXIT' => '2' ), false, $script );
		$this->assertSame( 70, $run['code'], 'nor is a failing one: its failures may be the change\'s' );
	}

	public function test_code_that_cannot_be_read_is_not_run(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Root reads every file.' );
		}
		$script = $this->plugin_copy();
		$run    = $this->run_script( array(), array(), false, $script );
		$this->assertSame( 0, $run['code'], 'the control: the readable layout runs: ' . $run['stderr'] );
		chmod( $this->sandbox . '/plugin/src/Code.php', 0 );
		try {
			$pipes   = array();
			$process = proc_open( array( 'sh', $script ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $this->sandbox, array(
				'PATH'                      => (string) getenv( 'PATH' ),
				'TMPDIR'                    => $this->sandbox . '/tmp',
				'WPCHECKPOINT_TEST_PHPUNIT' => $this->sandbox . '/phpunit',
				'FAKE_RECORD'               => $this->sandbox . '/unread.json',
				'WPCHECKPOINT_TEST_LOCK'    => $this->sandbox . '/run.lock',
			) );
			$this->assertIsResource( $process );
			stream_get_contents( $pipes[1] );
			$stderr = (string) stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			$code = proc_close( $process );
		} finally {
			chmod( $this->sandbox . '/plugin/src/Code.php', 0644 );
		}
		$this->assertSame( 1, $code, $stderr );
		$this->assertStringContainsString( 'could not all be read', $stderr );
		$this->assertFileDoesNotExist( $this->sandbox . '/unread.json', 'PHPUnit never started' );
		$this->assertSame( array(), $this->work_dirs() );

		try {
			$run = $this->run_script( array(), array( 'FAKE_HIDE' => $this->sandbox . '/plugin/src/Code.php' ), false, $script );
		} finally {
			chmod( $this->sandbox . '/plugin/src/Code.php', 0644 );
		}
		$this->assertSame( 70, $run['code'], 'code that cannot be read again at the end cannot be shown unchanged' );
		$this->assertStringContainsString( 'could not be read again at its end', $run['stderr'] );
	}

	public function test_a_run_at_other_than_the_default_counts_is_called_partial(): void {
		$run = $this->run_script( array() );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertStringContainsString( 'Integration run summary: default counts.', $run['stderr'], 'the control: the summary is there' );
		$this->assertStringNotContainsString( 'PARTIAL', $run['stderr'] );

		$run = $this->run_script( array(), array( 'WPCHECKPOINT_CLONE_SEQUENCES' => '300' ) );
		$this->assertStringContainsString( 'Integration run summary: default counts.', $run['stderr'], 'the default, set explicitly' );

		foreach ( array( array( 'WPCHECKPOINT_CLONE_SEQUENCES', '3000', '300' ), array( 'WPCHECKPOINT_CLONE_SEQUENCES', '50', '300' ), array( 'WPCHECKPOINT_CLONE_SEQUENCES_SEED', '7', '1' ) ) as list( $name, $value, $default ) ) {
			$run = $this->run_script( array(), array( $name => $value ) );
			$this->assertSame( 0, $run['code'], 'the status is the suite\'s' );
			$this->assertStringContainsString( 'Integration run summary: PARTIAL run (' . $name . '=' . $value . ' instead of ' . $default . ')', $run['stderr'], 'larger or smaller' );
			$this->assertStringNotContainsString( 'summary: default counts', $run['stderr'] );
		}
	}

	/**
	 * The generator settings the integration tests read, with their defaults: getenv( 'NAME' ) ?: N.
	 *
	 * @return array<string, string>
	 */
	private static function generator_settings( string $source ): array {
		preg_match_all( "/getenv\\(\\s*'(WPCHECKPOINT_[A-Z0-9_]+)'\\s*\\)\\s*\\?:\\s*(\\d+)/", $source, $found, PREG_SET_ORDER );
		$settings = array();
		foreach ( $found as $match ) {
			$settings[ $match[1] ][] = $match[2];
		}
		return array_map(
			static function ( array $defaults ): string {
				return implode( ' or ', array_unique( $defaults ) ); // Two defaults for one name never match the script's one.
			},
			$settings
		);
	}

	public function test_the_script_knows_every_generator_setting_and_its_default(): void {
		$this->assertSame( array( 'WPCHECKPOINT_X' => '12' ), self::generator_settings( "\$n = (int) ( getenv( 'WPCHECKPOINT_X' ) ?: 12 );" ), 'the control: the scan finds the form' );
		$source = '';
		foreach ( glob( dirname( __DIR__, 2 ) . '/integration/*.php' ) ?: array() as $file ) {
			$source .= (string) file_get_contents( $file );
		}
		$tests = self::generator_settings( $source );
		$this->assertArrayHasKey( 'WPCHECKPOINT_CLONE_SEQUENCES', $tests, 'the control: the scan sees the tests' );
		$this->assertSame( 1, preg_match( '/^COVERAGE="([^"]*)"$/m', (string) file_get_contents( dirname( __DIR__, 3 ) . '/bin/test-integration.sh' ), $line ) );
		$script = array();
		foreach ( preg_split( '/\s+/', trim( $line[1] ) ) ?: array() as $setting ) {
			list( $name, $default ) = explode( '=', $setting, 2 );
			$script[ $name ]        = $default;
		}
		ksort( $tests );
		ksort( $script );
		$this->assertSame( $tests, $script, 'every setting the tests read, with the same default' );
	}

	public function test_taking_over_a_killed_runs_lock_names_its_probe_directory_for_removal(): void {
		$lock = $this->sandbox . '/run.lock';
		file_put_contents( $lock, "1\n2026-01-01 00:00:00 UTC\n0123456789abcdef\n" );
		$run = $this->run_script( array() );
		$this->assertSame( 0, $run['code'], $run['stderr'] );
		$this->assertSame( '0123456789abcdef', $run['call']['stale_run_id'], 'the killed run\'s ID, for its probe directory' );
		$this->assertStringContainsString( 'Its probe directory (wp-content/wpcheckpoint-it-probe.0123456789abcdef) is removed as this run starts.', $run['stderr'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/D', (string) $run['call']['run_id'], 'its own ID, of the form' );
		$this->assertNotSame( '0123456789abcdef', $run['call']['run_id'] );

		foreach ( array( "0123456789ABCDEF", "../3456789abcdef", "0123456789abcde", "0123456789abcdef0" ) as $bad ) {
			file_put_contents( $lock, "1\n2026-01-01 00:00:00 UTC\n" . $bad . "\n" );
			$run = $this->run_script( array() );
			$this->assertSame( 0, $run['code'], $run['stderr'] );
			$this->assertSame( '', $run['call']['stale_run_id'], 'not of the form: no directory named: ' . $bad );
			$this->assertStringContainsString( 'Taking over the lock', $run['stderr'], 'the control: the takeover is seen' );
			$this->assertStringNotContainsString( 'probe directory', $run['stderr'] );
		}

		$run = $this->run_script( array() );
		$this->assertSame( '', $run['call']['stale_run_id'], 'a lock released as it should names no one' );
	}
}
