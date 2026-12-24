<?php
/**
 * Columns whose export depends on what the server says of them, round
 * trip on a real server: a table with a default that is an expression
 * (DEFAULT CURRENT_TIMESTAMP, with and without ON UPDATE, and where the
 * server has them a default in parentheses), generated columns, and BIT
 * columns of 1, 8 and 64 bits is exported by TableExporter, its chunk is
 * read by ChunkReader and run under another name as a restore runs it, and
 * every stored column of every row must be the same in both tables,
 * compared as bytes (HEX). Also compares what SHOW COLUMNS writes in Extra
 * with what TableExporter::is_generated() makes of it: generated exactly
 * for the two generated columns.
 *
 * The control: the export of the same table with BIT columns selected by
 * name, as text, and written as the bytes of that text (what the exporter
 * did before) must not round trip; without it "the same in both tables"
 * could hold for values that survive anything.
 *
 * CI runs it on every supported server.
 *
 * Usage: php column-kinds.php <host> <port> <user> <password>
 *
 * @package WPCheckpoint
 */

'cli' === PHP_SAPI || exit;

define( 'ABSPATH', __DIR__ . '/' );
spl_autoload_register(
	static function ( string $class ): void {
		if ( 'WPCheckpoint\\Tests\\Fixtures\\Sandbox' === $class ) {
			require dirname( __DIR__ ) . '/Sandbox.php';
			return;
		}
		if ( 0 === strpos( $class, 'WPCheckpoint\\' ) ) {
			$file = dirname( __DIR__, 3 ) . '/src/' . str_replace( '\\', '/', substr( $class, 13 ) ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	}
);

use WPCheckpoint\Database\Connection;
use WPCheckpoint\Database\TableExporter;
use WPCheckpoint\Restore\ChunkReader;
use WPCheckpoint\Restore\ConstraintNames;
use WPCheckpoint\Restore\ImportTarget;
use WPCheckpoint\Tests\Fixtures\Sandbox;

mysqli_report( MYSQLI_REPORT_OFF );
$db = mysqli_init();
if ( ! $db || ! mysqli_real_connect( $db, $argv[1] ?? '127.0.0.1', $argv[3] ?? 'root', $argv[4] ?? '', '', (int) ( $argv[2] ?? 3306 ) ) ) {
	fwrite( STDERR, 'Cannot connect (' . mysqli_connect_errno() . ")\n" );
	exit( 2 );
}
mysqli_set_charset( $db, 'utf8mb4' );
$info = (string) mysqli_get_server_info( $db );

/**
 * The exporter's connection, over mysqli.
 */
final class ColumnKindsConnection implements Connection {

	/** @var mysqli */
	private $db;

	public function __construct( mysqli $db ) {
		$this->db = $db;
	}

	public function rows( string $sql, array $args = array() ) {
		$parts = explode( '?', $sql );
		$text  = array_shift( $parts );
		foreach ( $parts as $i => $part ) {
			$text .= "'" . mysqli_real_escape_string( $this->db, (string) $args[ $i ] ) . "'" . $part;
		}
		$result = mysqli_query( $this->db, $text );
		if ( false === $result ) {
			return null;
		}
		return true === $result ? array() : mysqli_fetch_all( $result, MYSQLI_NUM );
	}

	public function last_error(): string {
		return (string) mysqli_error( $this->db );
	}

	public function last_errno(): int {
		return (int) mysqli_errno( $this->db );
	}

	public function charset(): string {
		return 'utf8mb4';
	}

	public function server_info(): string {
		return (string) mysqli_get_server_info( $this->db );
	}
}

/**
 * Run a statement or fail with the server's error.
 *
 * @param mysqli $db  Connection.
 * @param string $sql SQL.
 * @return mysqli_result|bool
 * @throws RuntimeException On an error.
 */
function ck_run( mysqli $db, string $sql ) {
	$result = mysqli_query( $db, $sql );
	if ( false === $result ) {
		throw new RuntimeException( mysqli_errno( $db ) . ' ' . mysqli_error( $db ) . "\n    in: " . substr( $sql, 0, 300 ) );
	}
	return $result;
}

/**
 * Every row of a table, each stored column as HEX of its bytes (BIT columns as HEX of their bits), by id.
 *
 * @param mysqli   $db      Connection.
 * @param string   $table   Table.
 * @param string[] $columns Columns.
 * @return array<int, array<int, string|null>>
 */
function ck_rows( mysqli $db, string $table, array $columns ): array {
	$terms = array();
	foreach ( $columns as $column ) {
		$terms[] = 'HEX(`' . $column . '`)';
	}
	return mysqli_fetch_all( ck_run( $db, 'SELECT ' . implode( ', ', $terms ) . ' FROM `' . $table . '` ORDER BY `id`' ), MYSQLI_NUM );
}

/**
 * Run a chunk under another table name, as the restore's reader hands it over.
 *
 * @param mysqli $db    Connection.
 * @param string $path  Chunk file.
 * @param string $table The table's name in the chunk.
 * @param string $copy  The name to create it under.
 * @return void
 */
function ck_import( mysqli $db, string $path, string $table, string $copy ): void {
	$target = new ImportTarget( $table, $copy, $copy, 0, new ConstraintNames( '1a2b' ), 'strval' );
	$reader = new ChunkReader( $path, 0, $target, 1 );
	try {
		for ( $statement = $reader->next(); null !== $statement; $statement = $reader->next() ) {
			if ( null !== $statement->columns && array() !== $statement->columns ) {
				$target->columns = $statement->columns;
			}
			ck_run( $db, $statement->sql );
		}
	} finally {
		$reader->close();
	}
}

$failures = array();
$schema   = 'wpcck_' . bin2hex( random_bytes( 3 ) );
$dir      = Sandbox::make( 'column-kinds' );
ck_run( $db, 'CREATE DATABASE `' . $schema . '`' );
mysqli_select_db( $db, $schema );
$summary = '';
try {
	ck_run( $db, "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', time_zone = '+00:00'" );
	ck_run(
		$db,
		'CREATE TABLE `wp_kinds` (`id` int NOT NULL, `created` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP, `changed` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, '
		. '`twice` int AS (`id` * 2) VIRTUAL, `thrice` int AS (`id` * 3) STORED, `b1` bit(1) NOT NULL DEFAULT b\'0\', `b8` bit(8) DEFAULT NULL, `b64` bit(64) DEFAULT NULL, `note` varchar(20) DEFAULT NULL, '
		. 'PRIMARY KEY (`id`, `created`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
	);
	// A default in parentheses, where the server has them (MySQL 8.0.13 and later, MariaDB 10.2 and later).
	$expression = false !== mysqli_query( $db, "ALTER TABLE `wp_kinds` ADD COLUMN `label` varchar(10) DEFAULT (concat('a', 'b'))" );
	ck_run( $db, "INSERT INTO `wp_kinds` (`id`, `created`, `changed`, `b1`, `b8`, `b64`, `note`) VALUES (1, '2001-02-03 04:05:06', '2002-03-04 05:06:07', b'0', b'01000001', b'1111111111111111111111111111111111111111111111111111111111111111', 'first'), (2, '2003-04-05 06:07:08', NULL, b'1', b'00110000', 48, 'second'), (3, '2005-06-07 08:09:10', '2006-07-08 09:10:11', b'0', NULL, 0, NULL)" );
	if ( $expression ) {
		ck_run( $db, "UPDATE `wp_kinds` SET `label` = 'kept', `changed` = `changed` WHERE `id` = 2" );
	}

	// What the server says of each column.
	$generated = array();
	foreach ( mysqli_fetch_all( ck_run( $db, 'SHOW COLUMNS FROM `wp_kinds`' ), MYSQLI_NUM ) as $column ) {
		if ( TableExporter::is_generated( (string) $column[5] ) ) {
			$generated[] = (string) $column[0];
		}
	}
	if ( array( 'twice', 'thrice' ) !== $generated ) {
		$failures[] = 'generated, by what SHOW COLUMNS writes: ' . implode( ', ', $generated ) . ' (meant: twice, thrice)';
	}

	$exporter = new TableExporter( new ColumnKindsConnection( $db ), $dir );
	$stored   = $exporter->describe( 'wp_kinds' )['columns'];
	$want     = array_merge( array( 'id', 'created', 'changed', 'b1', 'b8', 'b64', 'note' ), $expression ? array( 'label' ) : array() );
	if ( $want !== $stored ) {
		$failures[] = 'exported columns: ' . implode( ', ', $stored ) . ' (meant: ' . implode( ', ', $want ) . ')';
	}
	if ( array( 'id', 'created' ) !== $exporter->describe( 'wp_kinds' )['pk'] ) {
		$failures[] = 'the primary key is not read as (id, created)';
	}
	$state = TableExporter::initial_state( 'wp_kinds' );
	for ( $units = 0; empty( $state['done'] ) && $units < 100; $units++ ) {
		$state = $exporter->step( $state );
	}
	$chunk = $exporter->chunk_path( 'wp_kinds', 1 );
	ck_import( $db, $chunk, 'wp_kinds', 'wp_kinds_copy' );
	$all    = array_merge( $want, array( 'twice', 'thrice' ) );
	$before = ck_rows( $db, 'wp_kinds', $all );
	$after  = ck_rows( $db, 'wp_kinds_copy', $all );
	if ( 3 !== count( $before ) || $before !== $after ) {
		$failures[] = "the table does not round trip:\n    exported " . json_encode( $before ) . "\n    imported " . json_encode( $after );
	}

	// The control: BIT values taken as the text the driver returns and written as its bytes.
	$text  = (string) file_get_contents( $chunk );
	$wrong = preg_replace_callback(
		'/\((\d+),(\'[^\']*\'),((?:\'[^\']*\'|NULL)),(\d+),(\d+|NULL),(\d+|NULL),/',
		static function ( array $m ): string {
			$hex = static function ( string $value ): string {
				return 'NULL' === $value ? 'NULL' : "X'" . bin2hex( $value ) . "'";
			};
			return '(' . $m[1] . ',' . $m[2] . ',' . $m[3] . ',' . $hex( $m[4] ) . ',' . $hex( $m[5] ) . ',' . $hex( $m[6] ) . ',';
		},
		$text,
		-1,
		$changed
	);
	if ( 3 !== $changed ) {
		$failures[] = 'the control could not be built: ' . (int) $changed . ' rows of the chunk were recognised';
	} else {
		file_put_contents( $dir . '/wrong.sql', $wrong );
		ck_run( $db, "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" ); // Not strict, as the restore's session.
		ck_import( $db, $dir . '/wrong.sql', 'wp_kinds', 'wp_kinds_wrong' );
		if ( ck_rows( $db, 'wp_kinds_wrong', $all ) === $before ) {
			$failures[] = 'the control round trips too: BIT values written as the bytes of their text made the same table';
		}
	}
	$summary = count( $stored ) . ' columns exported' . ( $expression ? '' : ' (no default in parentheses on this server)' ) . ', 3 rows the same after the import, and not the same with BIT values written as text';
} catch ( Throwable $e ) {
	$failures[] = get_class( $e ) . ': ' . $e->getMessage();
} finally {
	mysqli_query( $db, 'DROP DATABASE `' . $schema . '`' );
	Sandbox::remove( $dir );
}

if ( array() !== $failures ) {
	fwrite( STDERR, 'Server ' . $info . ":\n" . implode( "\n", $failures ) . "\n" );
	exit( 1 );
}
echo 'Server ', $info, ': ', $summary, ".\n";
