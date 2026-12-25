<?php
/**
 * What the swap assumes of a RENAME TABLE that another connection is at, checked on a real server (CI runs it on
 * every supported one), each observation against the value written here:
 *
 * - a user without the PROCESS privilege sees a RENAME that waits for a lock in the process list from another
 *   connection (EarlierRename::running()), a listing made then shows the tables as they were before it, and waiting
 *   it out gives up while it is there (EarlierRename::wait_out());
 * - once what held the statement up is gone, the statement ends on its own, wait_out() returns, and the listing made
 *   after it stays as it is;
 * - a RENAME whose client went away is still seen right after that, with the tables as they were before it. What
 *   becomes of it differs by server, and both are written here: MySQL keeps it until the lock is free and then
 *   renames; MariaDB looks once a second (counted from the statement's start) whether the client of a statement
 *   that waits for a lock is still there, and ends the statement without renaming when it is not. Either way the
 *   statement is gone in the end and the listing made after it stays as it is;
 * - a connection whose read times out gets a lost-connection error (2006 or 2013), and its statement ends as above;
 * - a RENAME in another database is not waited for, and is seen from a connection in that database and from one
 *   in no database;
 * - the connection's own statements and connections at other statements are not taken for one.
 *
 * Nothing here depends on which side of one of MariaDB's looks a moment falls: the statement whose client goes away
 * is left well before the first look and judged well after the second. (The read that times out does so at the
 * moment of the first look, so nothing is asked of that statement until two seconds later.)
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

const ERN_RENAME = 'RENAME TABLE `wp_options` TO `wcpold_options`, `wcptmp_options` TO `wp_options`';

/**
 * Hold a table: a read in a transaction left open. A RENAME of it waits until that connection commits.
 *
 * @param array<int, string> $argv     Arguments.
 * @param string             $database Database.
 * @return mysqli The holder.
 */
function ern_hold( array $argv, string $database ): mysqli {
	$holder = ern_connect( $argv, $database );
	mysqli_query( $holder, 'SET autocommit = 0' );
	mysqli_query( $holder, 'SELECT * FROM `wp_options`' );
	return $holder;
}

/**
 * Send the RENAME of a held table on a connection of its own, without waiting for its answer.
 *
 * @param array<int, string> $argv     Arguments.
 * @param string             $database Database.
 * @return mysqli The connection that is at it.
 */
function ern_send( array $argv, string $database ): mysqli {
	$sender = ern_connect( $argv, $database );
	mysqli_query( $sender, 'SET SESSION lock_wait_timeout = 60' );
	mysqli_query( $sender, ERN_RENAME, MYSQLI_ASYNC );
	return $sender;
}

/**
 * The connections at a RENAME as this connection sees them, looked for until one is there or half a second is over
 * (the statement was sent without waiting for an answer, so the server may not have it yet).
 *
 * @param Queries $db Connection.
 * @return int[]
 */
function ern_seen( Queries $db ): array {
	for ( $i = 0; $i < 10; $i++ ) {
		$ids = EarlierRename::running( $db );
		if ( array() !== $ids ) {
			return $ids;
		}
		usleep( 50000 );
	}
	return array();
}

/**
 * Look until no connection is at a RENAME, or five seconds are over.
 *
 * @param Queries $db Connection.
 * @return bool Whether none is.
 */
function ern_ended( Queries $db ): bool {
	for ( $i = 0; $i < 50; $i++ ) {
		if ( array() === EarlierRename::running( $db ) ) {
			return true;
		}
		usleep( 100000 );
	}
	return false;
}

/**
 * What the statement did, from a listing.
 *
 * @param string[] $tables Tables now.
 * @param string[] $before Tables before the statement.
 * @return string
 */
function ern_outcome( array $tables, array $before ): string {
	return array( 'wcpold_options', 'wp_options' ) === $tables ? 'renamed' : ( $before === $tables ? 'not renamed' : implode( ',', $tables ) );
}

$root    = ern_connect( $argv, '', false );
$version = (string) mysqli_fetch_row( mysqli_query( $root, 'SELECT VERSION()' ) )[0];
$maria   = false !== stripos( $version, 'mariadb' );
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

// A RENAME that waits for a lock, its connection alive: it is seen, the listing is as before it, the wait gives up.
$holder                       = ern_hold( $argv, ERN_DB );
$sender                       = ern_send( $argv, ERN_DB );
$running                      = ern_seen( $db );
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
$seen['renamed_after_all'] = ern_outcome( $after, $before );
sleep( 2 );
$seen['listing_stays']     = ern_tables( $look, ERN_DB ) === $after;
$seen['none_after']        = EarlierRename::running( $db );
mysqli_close( $holder );
@mysqli_close( $sender );

// A RENAME whose client goes away while it waits (well before a second of it is over): it is still seen right
// after, with the listing as before it. Judged again well after two seconds, the table still held: there on MySQL,
// gone on MariaDB. Then what held it up goes away, and the listing made once no statement is left stays.
ern_tables_are( $root, ERN_DB, $before );
$holder                       = ern_hold( $argv, ERN_DB );
$sent                         = microtime( true );
$sender                       = ern_send( $argv, ERN_DB );
usleep( 150000 );
mysqli_close( $sender );
$seen['gone_client_seen']     = count( ern_seen( $db ) );
$seen['gone_client_listing']  = ern_tables( $look, ERN_DB ) === $before;
usleep( (int) max( 0, 1000000 * ( 2.6 - ( microtime( true ) - $sent ) ) ) );
$seen['gone_client_held']     = count( EarlierRename::running( $db ) );
$seen['gone_client_held_listing'] = ern_tables( $look, ERN_DB ) === $before;
mysqli_query( $holder, 'COMMIT' );
$seen['gone_client_ended']    = ern_ended( $db );
$after                        = ern_tables( $look, ERN_DB );
$seen['gone_client_outcome']  = ern_outcome( $after, $before );
sleep( 2 );
$seen['gone_client_stays']    = ern_tables( $look, ERN_DB ) === $after;
mysqli_close( $holder );

// A connection whose read times out after a second gets a lost-connection error. That is the moment MariaDB first
// looks for the client, so the statement is asked about only well after its second look.
ern_tables_are( $root, ERN_DB, $before );
$holder = ern_hold( $argv, ERN_DB );
$lost   = ern_connect( $argv, ERN_DB, true, 1 );
mysqli_query( $lost, 'SET SESSION lock_wait_timeout = 60' );
$sent   = microtime( true );
mysqli_query( $lost, ERN_RENAME );
$errno  = (int) mysqli_errno( $lost );
@mysqli_close( $lost );
$seen['lost_errno']           = in_array( $errno, array( 2006, 2013 ), true ) ? 'lost' : $errno;
usleep( (int) max( 0, 1000000 * ( 2.6 - ( microtime( true ) - $sent ) ) ) );
$seen['lost_held']            = count( EarlierRename::running( $db ) );
$seen['lost_held_listing']    = ern_tables( $look, ERN_DB ) === $before;
mysqli_query( $holder, 'COMMIT' );
$seen['lost_ended']           = ern_ended( $db );
$seen['lost_outcome']         = ern_outcome( ern_tables( $look, ERN_DB ), $before );
mysqli_close( $holder );

// A RENAME in another database is not this database's, and is seen from a connection in that one and in none.
$holder                          = ern_hold( $argv, ERN_OTHER );
$sender                          = ern_send( $argv, ERN_OTHER );
$there                           = ern_connect( $argv, ERN_OTHER );
$seen['seen_in_its_own']         = count( ern_seen( ern_queries( $there ) ) );
$nowhere                         = ern_connect( $argv, '' );
$seen['seen_without_a_database'] = count( EarlierRename::running( ern_queries( $nowhere ) ) );
$seen['other_database']          = EarlierRename::running( $db );
mysqli_query( $holder, 'COMMIT' );
$seen['other_ended']             = ern_ended( ern_queries( $there ) );
@mysqli_close( $sender );

$expected = array(
	'none_running'             => array(),
	'a_select_is_not'          => array(),
	'has_process'              => false,
	'running_while_there'      => 1,
	'listing_while_there'      => true,
	'gave_up'                  => true,
	'waits'                    => true,
	'ended_on_its_own'         => true,
	'renamed_after_all'        => 'renamed',
	'listing_stays'            => true,
	'none_after'               => array(),
	'gone_client_seen'         => 1,
	'gone_client_listing'      => true,
	'gone_client_held'         => $maria ? 0 : 1,
	'gone_client_held_listing' => true,
	'gone_client_ended'        => true,
	'gone_client_outcome'      => $maria ? 'not renamed' : 'renamed',
	'gone_client_stays'        => true,
	'lost_errno'               => 'lost',
	'lost_held'                => $maria ? 0 : 1,
	'lost_held_listing'        => true,
	'lost_ended'               => true,
	'lost_outcome'             => $maria ? 'not renamed' : 'renamed',
	'seen_in_its_own'          => 1,
	'seen_without_a_database'  => 1,
	'other_database'           => array(),
	'other_ended'              => true,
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
echo $version . ': a RENAME another connection is at is seen until it ends; one whose client went away ends too (' . $seen['gone_client_outcome'] . "), and the listing after it stays\n";
