<?php
/**
 * The WordPress versions the integration suite runs on, worked out from what api.wordpress.org says at the time of
 * the run: nothing here names a version.
 *
 *   php bin/wp-versions.php [--from <file or address>] list
 *   php bin/wp-versions.php [--from <file or address>] env <n|n-1|n-2> [--php <X.Y>]
 *   php bin/wp-versions.php [--from <file or address>] requires <file>...
 *
 * The rule: N is the branch (X.Y) of the version the answer offers as the upgrade; N-1 and N-2 are the two branches
 * before it, counted as WordPress numbers them (the one before 7.0 is 6.9); of each branch, the newest version the
 * answer offers. A branch whose second number has two digits is one this counting does not know, and is refused.
 *
 * "list" prints one line for each of the three: position, branch, version, the PHP that version asks for.
 * "env" prints the lines a job appends to GITHUB_ENV: WP_ENV_CORE (the address of that version's package, which
 * wp-env installs in place of the newest WordPress), WPCHECKPOINT_WP_VERSION and WPCHECKPOINT_WP_BRANCH. With --php,
 * a version that asks for a newer PHP than the one named is refused: the job would start a WordPress that does not
 * run there.
 * "requires" reads "Requires at least" from each file and compares it with the branch N-2, the oldest the suite runs
 * on: one line for each file.
 *
 * --from names the answer: a file, or an address (the default, SOURCE). An address is asked up to three times.
 *
 * Exit status: 0; 1 when "requires" found a file that says another version; 2 for a call it does not understand; 3
 * when the answer could not be had or understood, or what was asked for cannot be told from it (the reason on
 * standard error, nothing on standard output). No version stands in for one that could not be worked out.
 */

const SOURCE   = 'https://api.wordpress.org/core/version-check/1.7/';
const PACKAGE  = 'https://wordpress.org/wordpress-%s.zip';
const RELEASE  = '/^(\d+)\.(\d+)(?:\.(\d+))?$/D';
const ATTEMPTS = 3;

/**
 * Ends the script: the reason on standard error.
 *
 * @param int    $status Exit status.
 * @param string $reason Why.
 * @return void
 */
function stop( int $status, string $reason ): void {
	fwrite( STDERR, $reason . "\n" );
	exit( $status );
}

/**
 * The answer's text.
 *
 * @param string $from A file or an address.
 * @return string
 */
function answer( string $from ): string {
	if ( 1 !== preg_match( '#^https?://#', $from ) ) {
		$text = is_file( $from ) ? @file_get_contents( $from ) : false;
		if ( false === $text ) {
			stop( 3, "The answer about WordPress's versions could not be read from $from." );
		}
		return $text;
	}
	$why = '';
	for ( $attempt = 1; $attempt <= ATTEMPTS; $attempt++ ) {
		$context = stream_context_create( array( 'http' => array( 'timeout' => 30, 'user_agent' => 'wp-versions' ) ) );
		$text    = @file_get_contents( $from, false, $context );
		if ( false !== $text ) {
			return $text;
		}
		$error = error_get_last();
		$why   = null === $error ? 'no reason given' : $error['message'];
		if ( $attempt < ATTEMPTS ) {
			sleep( 5 );
		}
	}
	stop( 3, "$from did not answer in " . ATTEMPTS . " attempts ($why): the WordPress versions to run on cannot be worked out, and none is assumed." );
	return '';
}

/**
 * The branch before one, as WordPress numbers them.
 *
 * @param string $branch X.Y.
 * @return string
 */
function before( string $branch ): string {
	list( $major, $minor ) = array_map( 'intval', explode( '.', $branch ) );
	if ( $minor > 9 || ( 0 === $major && 0 === $minor ) ) {
		stop( 3, "The branch before WordPress $branch cannot be told: branches are counted X.0 to X.9, and this one is not one of them." );
	}
	return 0 === $minor ? ( $major - 1 ) . '.9' : $major . '.' . ( $minor - 1 );
}

/**
 * The three versions, from the answer.
 *
 * @param string $text The answer.
 * @param string $from Where it came from, for the reasons.
 * @return array<string, array{branch: string, version: string, php: string}> By position.
 */
function versions( string $text, string $from ): array {
	$answer = json_decode( $text, true );
	if ( ! is_array( $answer ) || ! isset( $answer['offers'] ) || ! is_array( $answer['offers'] ) ) {
		stop( 3, "What $from answered is not a list of WordPress's offers." );
	}
	$newest  = array(); // Branch => the offer of its newest version.
	$upgrade = array();
	foreach ( $answer['offers'] as $offer ) {
		if ( ! is_array( $offer ) || ! isset( $offer['version'] ) || ! is_string( $offer['version'] ) ) {
			continue;
		}
		$is_upgrade = isset( $offer['response'] ) && 'upgrade' === $offer['response'];
		if ( 1 !== preg_match( RELEASE, $offer['version'], $parts ) ) {
			if ( $is_upgrade ) {
				stop( 3, "The version $from offers as the upgrade is not a release's (X.Y or X.Y.Z)." );
			}
			continue;
		}
		$branch = (int) $parts[1] . '.' . (int) $parts[2];
		if ( $is_upgrade ) {
			$upgrade[ $branch ] = true;
		}
		if ( ! isset( $newest[ $branch ] ) || version_compare( $offer['version'], $newest[ $branch ]['version'], '>' ) ) {
			$newest[ $branch ] = $offer;
		}
	}
	if ( 1 !== count( $upgrade ) ) {
		stop( 3, 0 === count( $upgrade ) ? "$from offers no version as the upgrade: the newest WordPress cannot be told." : "$from offers versions of more than one branch as the upgrade: the newest WordPress cannot be told." );
	}
	$branch = (string) key( $upgrade );
	$found  = array();
	foreach ( array( 'n', 'n-1', 'n-2' ) as $position ) {
		if ( 'n' !== $position ) {
			$branch = before( $branch );
		}
		if ( ! isset( $newest[ $branch ] ) ) {
			stop( 3, "$from offers no version of WordPress $branch ($position)." );
		}
		$php                = isset( $newest[ $branch ]['php_version'] ) && is_string( $newest[ $branch ]['php_version'] ) ? $newest[ $branch ]['php_version'] : '';
		$found[ $position ] = array(
			'branch'  => $branch,
			'version' => $newest[ $branch ]['version'],
			'php'     => 1 === preg_match( '/^\d+(\.\d+){1,2}$/D', $php ) ? $php : '',
		);
	}
	return $found;
}

$args = array_slice( $argv, 1 );
$from = SOURCE;
if ( isset( $args[0] ) && '--from' === $args[0] ) {
	if ( ! isset( $args[1] ) || '' === $args[1] ) {
		stop( 2, '--from takes a file or an address.' );
	}
	$from = $args[1];
	$args = array_slice( $args, 2 );
}
$command = (string) array_shift( $args );

if ( 'list' === $command && array() === $args ) {
	$out = '';
	foreach ( versions( answer( $from ), $from ) as $position => $found ) {
		$out .= $position . ' ' . $found['branch'] . ' ' . $found['version'] . ' PHP ' . ( '' === $found['php'] ? 'not said' : $found['php'] ) . "\n";
	}
	echo $out;
	exit( 0 );
}

if ( 'env' === $command ) {
	$position = (string) array_shift( $args );
	$php      = '';
	if ( array() !== $args ) {
		if ( 2 !== count( $args ) || '--php' !== $args[0] || 1 !== preg_match( '/^\d+\.\d+$/D', $args[1] ) ) {
			stop( 2, 'env takes a position (n, n-1 or n-2) and, after it, --php X.Y.' );
		}
		$php = $args[1];
	}
	if ( ! in_array( $position, array( 'n', 'n-1', 'n-2' ), true ) ) {
		stop( 2, 'env takes a position: n, n-1 or n-2.' );
	}
	$found = versions( answer( $from ), $from )[ $position ];
	if ( '' !== $php ) {
		if ( '' === $found['php'] ) {
			stop( 3, "$from does not say which PHP WordPress {$found['version']} asks for: it cannot be told whether it runs on PHP $php." );
		}
		// "7.4" asked for and "7.4.0" to run on are the same; a patch version asked for ("7.2.24") is one any X.Y has.
		if ( version_compare( implode( '.', array_slice( explode( '.', $found['php'] ), 0, 2 ) ), $php, '>' ) ) {
			stop( 3, "WordPress {$found['version']} ($position) asks for PHP {$found['php']}, and this is to run on PHP $php." );
		}
	}
	echo 'WP_ENV_CORE=' . sprintf( PACKAGE, $found['version'] ) . "\n"
		. 'WPCHECKPOINT_WP_VERSION=' . $found['version'] . "\n"
		. 'WPCHECKPOINT_WP_BRANCH=' . $found['branch'] . "\n";
	exit( 0 );
}

if ( 'requires' === $command && array() !== $args ) {
	$oldest = versions( answer( $from ), $from )['n-2']['branch'];
	$out    = '';
	$status = 0;
	foreach ( $args as $file ) {
		$text = is_file( $file ) ? @file_get_contents( $file ) : false;
		if ( false === $text || 1 !== preg_match( '/^[ \t*#\/]*Requires at least:[ \t]*(\S+)[ \t]*\r?$/m', $text, $said ) ) {
			stop( 3, "\"Requires at least\" could not be read from $file." );
		}
		$same = $said[1] === $oldest;
		$out .= basename( $file ) . ': Requires at least ' . $said[1] . ( $same ? ', the oldest WordPress the suite runs on.' : ', and the oldest WordPress the suite runs on (N-2) is ' . $oldest . '.' ) . "\n";
		if ( ! $same ) {
			$status = 1;
		}
	}
	echo $out;
	exit( $status );
}

stop( 2, 'Usage: php bin/wp-versions.php [--from <file or address>] list | env <n|n-1|n-2> [--php <X.Y>] | requires <file>...' );
