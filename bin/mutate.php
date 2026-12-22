<?php
/**
 * Mutation checks: each mutation changes one place of the code, the tests that should catch it are run, and the file
 * is written back exactly as it was.
 *
 *   php bin/mutate.php <spec.json> [name ...]
 *
 * Run from the repository (any directory in it). The spec:
 *
 *   {
 *     "command": "a shell command that runs the tests; {junit} is replaced by the JUnit log it must write (or {junit_name}, see below)",
 *     "mutations": [ { "name": "short-name", "file": "src/…", "old": "text found exactly once", "new": "its replacement" } ]
 *   }
 *
 * The command runs from the repository's top directory with MUTATION set to the mutation's name. Its outputs go to the
 * test output directory, outside the repository (whose entries a restore copies): WPCHECKPOINT_TEST_OUTPUT, by default
 * wp-checkpoint-test-output beside the repository, which .wp-env.json maps into the test containers (made when it is
 * not there). No run writes over another's: every file carries the run's stamp, "<short SHA>-<YYYYMMDD>T<HHMMSS>Z" (the
 * commit the mutations are measured against and the moment the tool started, UTC; said as it starts), and a mutation
 * whose log is there already is not run. {junit} is junit-mut-<name>-<stamp>.xml there, as an absolute path (a command
 * run here). For a command that runs the integration suite in wp-env, whose bin/test-integration.sh puts a relative
 * output in the same directory as the containers see it and the stamp it is handed in the name: {junit_name} is
 * junit-mut-<name>.xml and {stamp} the stamp, to be handed as WPCHECKPOINT_TEST_STAMP={stamp}. Without "command", the
 * integration suite is run that way through wp-env (bin/wp-env-run.sh, which tries again when wp-env did not start)
 * with "filter" (a PHPUnit --filter), the ports from WP_ENV_PORT and WP_ENV_TESTS_PORT. Names after the spec run only
 * those mutations. (WPCHECKPOINT_MUTATE_TIME names the moment, for this tool's own test.)
 *
 * Refuses to start unless the working tree is clean (git status --porcelain prints nothing): commit the code first, so
 * that what each mutation is measured against is a commit, and so that nothing but the mutation is ever written. A
 * mutated file is restored by writing back the content read before the mutation, and compared byte for byte; never
 * from git, which would throw away whatever the file held that was not committed. A mutation whose text is not found
 * exactly once, or whose file does not pass php -l, is not run. The tree must be clean again at the end.
 *
 * The command's standard output and standard error are kept apart in mutate-<name>-<stamp>.stdout.txt and
 * mutate-<name>-<stamp>.stderr.txt in the test output directory; for every result but caught (no log, survived) its exit status and both outputs,
 * whole, are printed right after it ran, so that no result is left without its cause.
 *
 * Exit status: 0 when every mutation was caught (a failure or error in the log); 1 when one survived, was not run, or
 * left no log; 2 when it refused to start; 3 when a file could not be restored (the run stops there).
 *
 * @package WPCheckpoint
 */

'cli' === PHP_SAPI || exit( 2 );

/**
 * Print a line.
 *
 * @param string $text Text.
 * @return void
 */
function wcpm_say( string $text ): void {
	fwrite( STDOUT, $text . "\n" );
}

/**
 * Stop with a message.
 *
 * @param string $text   Text.
 * @param int    $status Exit status.
 * @return void
 */
function wcpm_stop( string $text, int $status ): void {
	fwrite( STDERR, $text . "\n" );
	exit( $status );
}

/**
 * Run a command; its output and exit status.
 *
 * @param string $command Command.
 * @return array{0: string, 1: int}
 */
function wcpm_run( string $command ): array {
	$output = array();
	$status = 0;
	exec( $command . ' 2>&1', $output, $status );
	return array( implode( "\n", $output ), $status );
}

/**
 * Run a command with its standard output and standard error written to two files, apart; its exit status, or null
 * when it could not be started.
 *
 * @param string $command Command (run by the shell: every part of it writes to the files).
 * @param string $out     File for standard output.
 * @param string $err     File for standard error.
 * @return int|null
 */
function wcpm_run_apart( string $command, string $out, string $err ) {
	$pipes   = array();
	$process = proc_open(
		$command,
		array(
			1 => array( 'file', $out, 'w' ),
			2 => array( 'file', $err, 'w' ),
		),
		$pipes
	);
	return is_resource( $process ) ? proc_close( $process ) : null;
}

/**
 * Print a command's exit status and its two outputs, whole, under its mutation's name.
 *
 * @param string   $name   Mutation.
 * @param int|null $status Exit status (null: not started).
 * @param string   $out    Standard output file, relative to the repository.
 * @param string   $err    Standard error file, relative to the repository.
 * @return void
 */
function wcpm_show( string $name, $status, string $out, string $err ): void {
	wcpm_say( '-- ' . $name . ': exit status ' . ( null === $status ? 'none (the command could not be started)' : (string) $status ) );
	foreach ( array(
		'standard output' => $out,
		'standard error'  => $err,
	) as $label => $path ) {
		$text = is_file( $path ) ? (string) file_get_contents( $path ) : '(no file)';
		fwrite( STDOUT, '-- ' . $name . ': ' . $label . ' (' . $path . "):\n" . $text . ( '' === $text || "\n" === substr( $text, -1 ) ? '' : "\n" ) );
	}
	wcpm_say( '-- ' . $name . ': end of the output' );
}

/**
 * The working tree's changes (git status --porcelain), or null when git cannot tell.
 *
 * @return string|null
 */
function wcpm_dirty() {
	list( $out, $status ) = wcpm_run( 'git status --porcelain' );
	return 0 === $status ? trim( $out ) : null;
}

/**
 * The failures and errors in a JUnit log: "test: first line of the message"; null when there is no log to read.
 *
 * @param string $path Log.
 * @return string[]|null
 */
function wcpm_failures( string $path ) {
	clearstatcache( true, $path );
	if ( ! is_file( $path ) || 0 === filesize( $path ) ) {
		return null;
	}
	$xml = @simplexml_load_file( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- reported as no log.
	if ( false === $xml ) {
		return null;
	}
	$out = array();
	foreach ( $xml->xpath( '//testcase[failure or error]' ) ?: array() as $case ) {
		$text  = trim( (string) ( $case->failure ?? '' ) . (string) ( $case->error ?? '' ) );
		$lines = array_values( array_filter( array_map( 'trim', explode( "\n", $text ) ) ) );
		$out[] = (string) $case['name'] . ': ' . ( $lines[1] ?? ( $lines[0] ?? '' ) );
	}
	return $out;
}

$args = array_slice( $argv, 1 );
if ( array() === $args ) {
	wcpm_stop( 'Usage: php bin/mutate.php <spec.json> [name ...]', 2 );
}
$spec_path = (string) array_shift( $args );
$spec_text = is_file( $spec_path ) ? (string) file_get_contents( $spec_path ) : '';
list( $top, $status ) = wcpm_run( 'git rev-parse --show-toplevel' );
if ( 0 !== $status ) {
	wcpm_stop( 'Not in a git repository: the tool measures mutations against a commit.', 2 );
}
$top = trim( $top );
$spec = json_decode( $spec_text, true );
if ( ! is_array( $spec ) || ! isset( $spec['mutations'] ) || ! is_array( $spec['mutations'] ) ) {
	wcpm_stop( 'The spec could not be read: ' . $spec_path . ' (JSON with "mutations").', 2 );
}
if ( ! chdir( $top ) ) {
	wcpm_stop( 'Could not change to ' . $top . '.', 2 );
}
$dirty = wcpm_dirty();
if ( null === $dirty ) {
	wcpm_stop( 'git status failed: whether the working tree is clean cannot be told.', 2 );
}
if ( '' !== $dirty ) {
	wcpm_stop( "The working tree is not clean; commit (or set aside) these first, so that mutations are measured against a commit and nothing but the mutation is written:\n" . $dirty, 2 );
}
$command = isset( $spec['command'] ) ? (string) $spec['command'] : sprintf(
	"WP_ENV_PORT=%s WP_ENV_TESTS_PORT=%s bin/wp-env-run.sh tests-cli --env-cwd=wp-content/plugins/wp-checkpoint sh -c %s",
	escapeshellarg( (string) ( getenv( 'WP_ENV_PORT' ) ?: '8888' ) ),
	escapeshellarg( (string) ( getenv( 'WP_ENV_TESTS_PORT' ) ?: '8889' ) ),
	escapeshellarg( 'WPCHECKPOINT_TEST_STAMP={stamp} WPCHECKPOINT_TEST_LOOPBACK_HOST=http://tests-wordpress sh bin/test-integration.sh --log-junit {junit_name} --filter ' . escapeshellarg( (string) ( $spec['filter'] ?? '' ) ) )
);
if ( false === strpos( $command, '{junit}' ) && false === strpos( $command, '{junit_name}' ) ) {
	wcpm_stop( 'The command must write a JUnit log where {junit} (or {junit_name}) says.', 2 );
}
$output = (string) ( getenv( 'WPCHECKPOINT_TEST_OUTPUT' ) ?: dirname( $top ) . '/wp-checkpoint-test-output' );
if ( ! is_dir( $output ) && ! mkdir( $output, 0755, true ) && ! is_dir( $output ) ) {
	wcpm_stop( 'The test output directory ' . $output . ' could not be made.', 2 );
}
$output = (string) realpath( $output );
if ( false !== strpos( $command, '{junit_name}' ) && false === strpos( $command, '{stamp}' ) ) {
	wcpm_stop( 'A command that names its log by {junit_name} must hand bin/test-integration.sh the run\'s stamp, WPCHECKPOINT_TEST_STAMP={stamp}: the log is looked for under the name with it.', 2 );
}
list( $commit, $status ) = wcpm_run( 'git rev-parse --short HEAD' );
$stamp                   = trim( $commit ) . '-' . (string) ( getenv( 'WPCHECKPOINT_MUTATE_TIME' ) ?: gmdate( 'Ymd\THis\Z' ) );
if ( 0 !== $status || 1 !== preg_match( '/\A[0-9a-f]{4,64}-[0-9]{8}T[0-9]{6}Z\z/', $stamp ) ) {
	wcpm_stop( 'The stamp of this run\'s result files could not be made (the commit checked out and the moment): ' . $stamp, 2 );
}
wcpm_say( 'Result files of this run: ' . $stamp . ' in their names, in ' . $output . '.' );

// The one file mutated at a time, and its content before: written back on any way out (an exit, a fatal error, a
// signal where pcntl is there).
$pending = null;
register_shutdown_function(
	static function () use ( &$pending ): void {
		if ( null !== $pending ) {
			file_put_contents( $pending[0], $pending[1] );
			fwrite( STDERR, 'Restored ' . $pending[0] . " on the way out.\n" );
		}
	}
);
if ( function_exists( 'pcntl_async_signals' ) ) {
	pcntl_async_signals( true );
	foreach ( array( SIGINT, SIGTERM ) as $signal ) {
		pcntl_signal(
			$signal,
			static function () {
				exit( 130 );
			}
		);
	}
}

$only    = $args;
$results = array();
$worst   = 0;
foreach ( $spec['mutations'] as $mutation ) {
	$name = (string) ( $mutation['name'] ?? '' );
	if ( '' === $name || 1 !== preg_match( '/\A[a-z0-9][a-z0-9-]*\z/', $name ) ) {
		wcpm_stop( 'A mutation needs a name of lowercase letters, digits and "-": ' . json_encode( $mutation ), 2 );
	}
	if ( array() !== $only && ! in_array( $name, $only, true ) ) {
		continue;
	}
	$file = $top . '/' . ltrim( (string) ( $mutation['file'] ?? '' ), '/' );
	$old  = (string) ( $mutation['old'] ?? '' );
	$new  = (string) ( $mutation['new'] ?? '' );
	if ( ! is_file( $file ) ) {
		$results[ $name ] = 'not run: no file ' . (string) ( $mutation['file'] ?? '' );
		$worst            = max( $worst, 1 );
		continue;
	}
	$before = (string) file_get_contents( $file );
	$found  = '' === $old ? 0 : substr_count( $before, $old );
	if ( 1 !== $found ) {
		$results[ $name ] = 'not run: its text is found ' . $found . ' times, not once';
		$worst            = max( $worst, 1 );
		continue;
	}
	$pending = array( $file, $before );
	file_put_contents( $file, str_replace( $old, $new, $before ) );
	try {
		if ( '.php' === substr( $file, -4 ) ) {
			list( $lint, $lint_status ) = wcpm_run( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $file ) );
			if ( 0 !== $lint_status ) {
				$results[ $name ] = 'not run: php -l fails: ' . trim( $lint );
				$worst            = max( $worst, 1 );
				continue;
			}
		}
		$junit_name = 'junit-mut-' . $name . '.xml';
		$junit      = $output . '/junit-mut-' . $name . '-' . $stamp . '.xml';
		$out        = $output . '/mutate-' . $name . '-' . $stamp . '.stdout.txt';
		$err        = $output . '/mutate-' . $name . '-' . $stamp . '.stderr.txt';
		foreach ( array( $junit, $out, $err ) as $taken ) {
			clearstatcache( true, $taken );
			if ( file_exists( $taken ) ) {
				// An earlier run's file is not this one's result, and is not written over (a name given twice in one spec).
				$results[ $name ] = 'not run: ' . $taken . ' is there already';
				$worst            = max( $worst, 1 );
				continue 2;
			}
		}
		wcpm_say( '== ' . $name . ' (' . (string) $mutation['file'] . ')' );
		$run_status = wcpm_run_apart( 'MUTATION=' . escapeshellarg( $name ) . ' ' . str_replace( array( '{junit_name}', '{junit}', '{stamp}' ), array( $junit_name, $junit, $stamp ), $command ), $out, $err );
		$failures   = null === $run_status ? null : wcpm_failures( $junit );
		$kept       = '; its output is printed above and kept in ' . $out . ' and ' . $err;
		if ( null === $run_status ) {
			$results[ $name ] = 'no result: the command could not be started' . $kept;
		} elseif ( null === $failures ) {
			$results[ $name ] = 'no result: the command left no JUnit log (exit ' . $run_status . ')' . $kept;
		} elseif ( array() === $failures ) {
			$results[ $name ] = 'SURVIVED: no test failed' . $kept;
		} else {
			$results[ $name ] = "caught:\n    " . implode( "\n    ", $failures );
		}
		if ( null === $failures || array() === $failures ) {
			$worst = max( $worst, 1 );
			wcpm_show( $name, $run_status, $out, $err );
		}
	} finally {
		file_put_contents( $file, $before );
		clearstatcache( true, $file );
		$pending = null;
		if ( (string) file_get_contents( $file ) !== $before ) {
			wcpm_stop( 'Could not restore ' . $file . ' to its content before the mutation; stopping.', 3 );
		}
	}
}

foreach ( $results as $name => $result ) {
	wcpm_say( $name . ': ' . $result );
}
$after = wcpm_dirty();
if ( '' !== $after ) {
	wcpm_stop( "The working tree is not as it was at the start:\n" . (string) $after, 3 );
}
wcpm_say( 'The working tree is as it was at the start.' );
exit( $worst );
