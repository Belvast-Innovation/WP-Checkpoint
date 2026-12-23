<?php
/**
 * What the swap assumes of a RENAME TABLE whose connection was lost while it ran, checked on a real server (CI runs
 * it on every supported one), each observation against the value written here:
 *
 * - a connection whose read times out gets a lost-connection error (2006 or 2013) while the server still has the
 *   statement, and a listing made then shows the tables as they were before it;
 * - a user without the PROCESS privilege sees that statement in the process list from another connection
 *   (EarlierRename::running()), and waiting it out gives up while it is there (EarlierRename::wait_out());
 * - once what held the statement up is gone, the statement ends on its own, wait_out() returns, and the listing made
 *   after it stays as it is (what the statement did, or did not do, is in it);
 * - a RENAME in another database is not waited for, and is seen from a connection in that database;
 * - the connection's own statements and connections at other statements are not taken for one.
 *
 * Usage: php earlier-rename.php <host> <port> <user> <password>
 *
 * @package WPCheckpoint
 */

'cli' === PHP_SAPI || exit;

define( 'ABSPATH', __DIR__ . '/' );
spl_autoload_register(
	static function ( string $class ): void {
		if ( 0 === strpos( $class, 'WPCheckpoint\\' ) ) {
			$file = dirname( __DIR__, 3 ) . '/src/' . str_replace( '\\', '/', substr( $class, 13 ) ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	}
);

use WPCheckpoint\Jobs\TransientFailure;
use WPCheckpoint\Restore\EarlierRename;
use WPCheckpoint\Restore\Queries;

mysqli_report( MYSQLI_REPORT_OFF );

const ERN_DB    = 'wpc_earlier_rename';
const ERN_OTHER = 'wpc_earlier_other';
const ERN_USER  = 'wpc_plain';
const ERN_PASS  = 'plain-Pass-1';

/**
 * A connection.
 *
 * @param array<int, string> $argv     Arguments.
 * @param string             $database Database to use ('' for none).
 * @param bool               $plain    As the user without privileges beyond the test databases.
 * @param int                $read     Seconds a read may take (0: no limit).
 * @return mysqli
 */
function ern_connect( array $argv, string $database, bool $plain = true, int $read = 0 ): mysqli {
	$db = mysqli_init();
	if ( $db && $read > 0 ) {
		mysqli_options( $db, MYSQLI_OPT_READ_TIMEOUT, $read );
	}
	if ( ! $db || ! mysqli_real_connect( $db, $argv[1] ?? '127.0.0.1', $plain ? ERN_USER : ( $argv[3] ?? 'root' ), $plain ? ERN_PASS : ( $argv[4] ?? '' ), '', (int) ( $argv[2] ?? 3306 ) ) ) {
		fwrite( STDERR, 'Cannot connect (' . mysqli_connect_errno() . ' ' . mysqli_connect_error() . ")\n" );
		exit( 2 );
	}
	if ( '' !== $database ) {
		mysqli_select_db( $db, $database );
	}
	return $db;
}

/**
 * The connection as the swap uses one.
 *
 * @param mysqli $db Connection.
 * @return Queries
 */
function ern_queries( mysqli $db ): Queries {
	return new class( $db ) implements Queries {
		/** @var mysqli */
		private $db;
		public function __construct( mysqli $db ) {
			$this->db = $db;
		}
		public function run( string $sql ): int {
			if ( ! mysqli_query( $this->db, $sql ) ) {
				throw new \RuntimeException( 'Statement failed (' . mysqli_errno( $this->db ) . ').' );
			}
			return (int) mysqli_affected_rows( $this->db );
		}
		public function rows( string $sql, array $params = array() ): array {
			$result = mysqli_query( $this->db, $sql );
			if ( ! $result instanceof mysqli_result ) {
				throw new \RuntimeException( 'Query failed (' . mysqli_errno( $this->db ) . ').' );
			}
			return mysqli_fetch_all( $result );
		}
		public function write( string $sql, array $params ): int {
			return $this->run( $sql );
		}
	};
}

/**
 * The tables of a database, sorted.
 *
 * @param mysqli $db       Connection.
 * @param string $database Database.
 * @return string[]
 */
function ern_tables( mysqli $db, string $database ): array {
	$out    = array();
	$result = mysqli_query( $db, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$database}'" );
	foreach ( $result ? mysqli_fetch_all( $result ) : array() as $row ) {
		$out[] = (string) $row[0];
	}
	sort( $out );
	return $out;
}

/**
 * Start a database over with these tables.
 *
 * @param mysqli   $root     Connection.
 * @param string   $database Database.
 * @param string[] $tables   Tables.
 * @return void
 */
function ern_tables_are( mysqli $root, string $database, array $tables ): void {
	mysqli_query( $root, "DROP DATABASE IF EXISTS `{$database}`" );
	mysqli_query( $root, "CREATE DATABASE `{$database}`" );
	foreach ( $tables as $table ) {
		mysqli_query( $root, "CREATE TABLE `{$database}`.`{$table}` (id INT PRIMARY KEY) ENGINE=InnoDB" );
	}
}

/**
 * Hold a table (read in a transaction left open), then send a RENAME of it on a connection whose read gives up after
 * a second: the client's error.
 *
 * @param array<int, string> $argv     Arguments.
 * @param string             $database Database.
 * @return array{0: mysqli, 1: int} The holder, and the error the lost connection had.
 */
function ern_stall( array $argv, string $database ): array {
	$holder = ern_connect( $argv, $database );
	mysqli_query( $holder, 'SET autocommit = 0' );
	mysqli_query( $holder, 'SELECT * FROM `wp_options`' );
	$lost = ern_connect( $argv, $database, true, 1 );
	mysqli_query( $lost, 'SET SESSION lock_wait_timeout = 60' );
	mysqli_query( $lost, 'RENAME TABLE `wp_options` TO `wcpold_options`, `wcptmp_options` TO `wp_options`' );
	$errno = (int) mysqli_errno( $lost );
	@mysqli_close( $lost );
	return array( $holder, $errno );
}

$root    = ern_connect( $argv, '', false );
$version = (string) mysqli_fetch_row( mysqli_query( $root, 'SELECT VERSION()' ) )[0];
$seen    = array();
$before  = array( 'wcptmp_options', 'wp_options' );

ern_tables_are( $root, ERN_DB, $before );
ern_tables_are( $root, ERN_OTHER, $before );
mysqli_query( $root, "DROP USER IF EXISTS '" . ERN_USER . "'@'%'" );
mysqli_query( $root, "CREATE USER '" . ERN_USER . "'@'%' IDENTIFIED BY '" . ERN_PASS . "'" );
mysqli_query( $root, 'GRANT ALL PRIVILEGES ON `' . ERN_DB . "`.* TO '" . ERN_USER . "'@'%'" );
mysqli_query( $root, 'GRANT ALL PRIVILEGES ON `' . ERN_OTHER . "`.* TO '" . ERN_USER . "'@'%'" );

$look  = ern_connect( $argv, ERN_DB );
$db    = ern_queries( $look );
$slept = array();
$sleep = static function ( int $seconds ) use ( &$slept ): void {
	$slept[] = $seconds;
	usleep( 100000 );
};

// The controls: nothing is at a RENAME; the connection's own statement and a connection at another are not one.
$seen['none_running']    = EarlierRename::running( $db );
$other                   = ern_connect( $argv, ERN_DB );
mysqli_query( $other, 'SELECT SLEEP(3)', MYSQLI_ASYNC );
usleep( 300000 );
$seen['a_select_is_not'] = EarlierRename::running( $db );
$grants                  = mysqli_fetch_all( mysqli_query( $look, 'SHOW GRANTS' ) );
$seen['has_process']     = false !== stripos( implode( "\n", array_column( $grants, 0 ) ), 'PROCESS' ) || false !== stripos( implode( "\n", array_column( $grants, 0 ) ), 'ALL PRIVILEGES ON *.*' );

// A RENAME whose connection is lost while it waits: the server still has it, and the listing is as before it.
list( $holder, $errno )       = ern_stall( $argv, ERN_DB );
$seen['lost_errno']           = in_array( $errno, array( 2006, 2013 ), true ) ? 'lost' : $errno;
$running                      = EarlierRename::running( $db );
$seen['running_while_there']  = count( $running );
$seen['listing_while_there']  = ern_tables( $look, ERN_DB ) === $before;
try {
	EarlierRename::wait_out( $db, $sleep );
	$seen['gave_up'] = false;
} catch ( TransientFailure $e ) {
	$seen['gave_up'] = false !== strpos( $e->getMessage(), '(connection ' . implode( ', ', $running ) . ')' );
}
$seen['waits'] = $slept === EarlierRename::WAITS;

// What held it up goes away: the statement ends on its own, the wait returns, and the listing then stays.
mysqli_query( $holder, 'COMMIT' );
$ended = false;
for ( $i = 0; $i < 20 && ! $ended; $i++ ) {
	try {
		EarlierRename::wait_out( $db, $sleep );
		$ended = true;
	} catch ( TransientFailure $e ) {
		usleep( 200000 );
	}
}
$seen['ended_on_its_own']  = $ended;
$after                     = ern_tables( $look, ERN_DB );
$seen['renamed_after_all'] = array( 'wcpold_options', 'wp_options' ) === $after ? 'renamed' : ( $before === $after ? 'not renamed' : implode( ',', $after ) );
sleep( 2 );
$seen['listing_stays']     = ern_tables( $look, ERN_DB ) === $after;
$seen['none_after']        = EarlierRename::running( $db );

// A RENAME in another database is not this database's, and is seen from a connection in that one.
list( $holder2 )            = ern_stall( $argv, ERN_OTHER );
$seen['other_database']     = EarlierRename::running( $db );
$there                      = ern_connect( $argv, ERN_OTHER );
$seen['seen_in_its_own']    = count( EarlierRename::running( ern_queries( $there ) ) );
$nowhere                    = ern_connect( $argv, '' );
$seen['seen_without_a_database'] = count( EarlierRename::running( ern_queries( $nowhere ) ) );
mysqli_query( $holder2, 'COMMIT' );

$expected = array(
	'none_running'            => array(),
	'a_select_is_not'         => array(),
	'has_process'             => false,
	'lost_errno'              => 'lost',
	'running_while_there'     => 1,
	'listing_while_there'     => true,
	'gave_up'                 => true,
	'waits'                   => true,
	'ended_on_its_own'        => true,
	'renamed_after_all'       => 'renamed',
	'listing_stays'           => true,
	'none_after'              => array(),
	'other_database'          => array(),
	'seen_in_its_own'         => 1,
	'seen_without_a_database' => 1,
);

usleep( 500000 );
mysqli_query( $root, 'DROP DATABASE IF EXISTS `' . ERN_DB . '`' );
mysqli_query( $root, 'DROP DATABASE IF EXISTS `' . ERN_OTHER . '`' );
mysqli_query( $root, "DROP USER IF EXISTS '" . ERN_USER . "'@'%'" );

$failed = array();
foreach ( $expected as $key => $value ) {
	if ( $seen[ $key ] !== $value ) {
		$failed[] = $key . ': expected ' . json_encode( $value ) . ', saw ' . json_encode( $seen[ $key ] );
	}
}
if ( array() !== $failed ) {
	fwrite( STDERR, $version . ": FAILED\n  " . implode( "\n  ", $failed ) . "\n" );
	exit( 1 );
}
echo $version . ': a RENAME whose connection was lost is seen until it ends (' . $seen['renamed_after_all'] . " in the end), and the listing after it stays\n";
