<?php
/**
 * Text whose character set is not the connection's, round trip on a real server: tables in gbk, utf8mb4, latin1
 * and (where the server has the type) with a JSON column, an ENUM and a SET, and a table whose primary key is
 * text, are each exported by TableExporter over a connection in gbk, latin1, utf8mb3, utf8mb4 and in the server's
 * default with the exporter told '' (no character set configured); the chunks are read by ChunkReader and run
 * under another name over the same connection as a restore runs them, and every column of every row must be the
 * same bytes in both tables (HEX, read over a utf8mb4 connection), with no warning from any INSERT.
 *
 * The rows hold what a conversion loses or a literal misreads: characters the connection's set does not have (an
 * emoji and a Thai letter), a GBK character whose second byte is a backslash, a quote and a backslash, UTF-8 bytes
 * stored in a latin1 column, the empty string and NULL. The table with a text key is exported in batches of a
 * row or two, so the key of each batch is compared with the next one's rows.
 *
 * One table holds each of latin1's 256 bytes: over the utf8mb3 and utf8mb4 connections it is written as quoted
 * text (the one conversion the exporter takes to lose nothing), and must come back the same there too.
 *
 * The controls: the chunk of the utf8mb4 table over the gbk connection holds a literal of the column's character
 * set ("_utf8mb4 X'"), and the same table over the utf8mb4 connection holds none (it is written as it always
 * was); the table of latin1's bytes is quoted text over the UTF-8 connections and literals of latin1 over gbk;
 * the tables hold the rows they were given (a comparison of two empty tables would pass).
 *
 * Not covered, and not what the exporter does anything about: the CREATE TABLE statement itself is read through
 * the connection, so an ENUM or SET member, a default or a comment with a character the connection's set does not
 * have is already changed in the statement the backup holds. The members here are characters every connection
 * of this run has.
 *
 * CI runs it on every supported server.
 *
 * Usage: php charset-matrix.php <host> <port> <user> <password>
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

/**
 * A connection in a character set (null: the server's default).
 *
 * @param array<int, string> $argv    Arguments.
 * @param string|null        $charset Character set.
 * @return mysqli
 */
function csm_connect( array $argv, $charset ): mysqli {
	$db = mysqli_init();
	if ( ! $db || ! mysqli_real_connect( $db, $argv[1] ?? '127.0.0.1', $argv[3] ?? 'root', $argv[4] ?? '', '', (int) ( $argv[2] ?? 3306 ) ) ) {
		fwrite( STDERR, 'Cannot connect (' . mysqli_connect_errno() . ")\n" );
		exit( 2 );
	}
	if ( null !== $charset && ! mysqli_set_charset( $db, $charset ) ) {
		fwrite( STDERR, 'Cannot set ' . $charset . "\n" );
		exit( 2 );
	}
	return $db;
}

/**
 * The exporter's connection over mysqli, saying the character set it is told.
 */
final class CsmConnection implements Connection {
	/** @var mysqli */
	private $db;
	/** @var string */
	private $charset;
	public function __construct( mysqli $db, string $charset ) {
		$this->db      = $db;
		$this->charset = $charset;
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
		return $this->charset;
	}
	public function server_info(): string {
		return (string) mysqli_get_server_info( $this->db );
	}
}

/**
 * Run a statement or stop.
 *
 * @param mysqli $db  Connection.
 * @param string $sql Statement.
 * @return mysqli_result|bool
 * @throws RuntimeException When it fails.
 */
function csm_run( mysqli $db, string $sql ) {
	$result = mysqli_query( $db, $sql );
	if ( false === $result ) {
		throw new RuntimeException( mysqli_errno( $db ) . ' ' . mysqli_error( $db ) . ' in: ' . substr( $sql, 0, 200 ) );
	}
	return $result;
}

/**
 * Every row of a table as the HEX of each column's stored bytes ("NULL" for NULL), in the order of those.
 *
 * @param mysqli $utf8  Connection.
 * @param string $table Table.
 * @return string[]
 */
function csm_rows( mysqli $utf8, string $table ): array {
	$terms = array();
	foreach ( mysqli_fetch_all( csm_run( $utf8, 'SHOW COLUMNS FROM `' . $table . '`' ), MYSQLI_NUM ) as $column ) {
		$terms[] = "IFNULL(HEX(`{$column[0]}`), 'NULL')";
	}
	$out = array();
	foreach ( mysqli_fetch_all( csm_run( $utf8, 'SELECT ' . implode( ', ', $terms ) . ' FROM `' . $table . '`' ), MYSQLI_NUM ) as $row ) {
		$out[] = implode( '|', $row );
	}
	sort( $out );
	return $out;
}

/**
 * Export a table over a connection, import its chunks under another name over the same connection.
 *
 * @param mysqli $db      Connection.
 * @param string $charset What the exporter is told of it.
 * @param string $dir     Work directory.
 * @param string $table   Table.
 * @return array{0: string, 1: string} What went wrong ('' when nothing), and the text of the chunks.
 */
function csm_round_trip( mysqli $db, string $charset, string $dir, string $table ): array {
	$text = '';
	try {
		$exporter = new TableExporter( new CsmConnection( $db, $charset ), $dir, 1048576, 96 );
		$state    = TableExporter::initial_state( $table );
		for ( $units = 0; empty( $state['done'] ) && $units < 500; $units++ ) {
			$state = $exporter->step( $state );
		}
		if ( empty( $state['done'] ) ) {
			return array( 'the export did not end', $text );
		}
		$chunks = (int) $state['chunks'];
	} catch ( Throwable $e ) {
		return array( 'export: ' . get_class( $e ) . ': ' . $e->getMessage(), $text );
	}
	$copy = $table . '_copy';
	for ( $chunk = 1; $chunk <= max( 1, $chunks ); $chunk++ ) {
		$path   = $exporter->chunk_path( $table, $chunk );
		$text  .= (string) file_get_contents( $path );
		$target = new ImportTarget( $table, $copy, $copy, 0, new ConstraintNames( '1a2b' ), 'strval' );
		$reader = new ChunkReader( $path, 0, $target, $chunk );
		try {
			for ( $statement = $reader->next(); null !== $statement; $statement = $reader->next() ) {
				if ( null !== $statement->columns && array() !== $statement->columns ) {
					$target->columns = $statement->columns;
				}
				if ( false === mysqli_query( $db, $statement->sql ) ) {
					return array( 'import: ' . mysqli_errno( $db ) . ' ' . mysqli_error( $db ), $text );
				}
				// Of the rows only: DROP TABLE IF EXISTS notes a table that is not there, SET NAMES utf8 its coming change.
				$warned = 0 === strpos( $statement->sql, 'INSERT' ) ? mysqli_query( $db, 'SHOW WARNINGS' ) : false;
				foreach ( $warned ? mysqli_fetch_all( $warned, MYSQLI_NUM ) : array() as $w ) {
					return array( 'import warning: ' . $w[1] . ' ' . substr( (string) $w[2], 0, 120 ), $text );
				}
			}
		} catch ( Throwable $e ) {
			return array( 'import: ' . get_class( $e ) . ': ' . $e->getMessage(), $text );
		} finally {
			$reader->close();
		}
	}
	return array( '', $text );
}

$utf8   = csm_connect( $argv, 'utf8mb4' );
$info   = (string) mysqli_get_server_info( $utf8 );
$schema = 'wpc_charset_matrix';
$dir    = Sandbox::make( 'charset-matrix' );
$failed = array();
$ran    = 0;
csm_run( $utf8, 'DROP DATABASE IF EXISTS `' . $schema . '`' );
csm_run( $utf8, 'CREATE DATABASE `' . $schema . '`' );
mysqli_select_db( $utf8, $schema );

try {
	$text = "(1, 'plain'), (2, '中文'), (3, '乗'), (4, 'it''s a \\\\ 中'), (6, ''), (7, NULL)";
	csm_run( $utf8, 'CREATE TABLE `wp_g` (`id` int NOT NULL, `v` varchar(100) DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=gbk' );
	csm_run( $utf8, 'INSERT INTO `wp_g` VALUES ' . $text );
	csm_run( $utf8, 'CREATE TABLE `wp_u` (`id` int NOT NULL, `v` varchar(100) DEFAULT NULL, `t` longtext, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' );
	csm_run( $utf8, "INSERT INTO `wp_u` (`id`, `v`) VALUES {$text}, (5, '😀 ก')" );
	csm_run( $utf8, 'UPDATE `wp_u` SET `t` = REPEAT(`v`, 40)' );
	csm_run( $utf8, 'CREATE TABLE `wp_l` (`id` int NOT NULL, `v` varchar(100) DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=latin1' );
	csm_run( $utf8, "INSERT INTO `wp_l` VALUES (1, 'plain'), (2, 'café'), (3, _latin1 X'C3A9E4B8ADE69687'), (4, 'it''s a \\\\ é'), (6, ''), (7, NULL)" );
	// Each of latin1's 256 bytes, after a letter: what a UTF-8 connection is taken to carry without loss (SqlWriter::carries()).
	csm_run( $utf8, 'CREATE TABLE `wp_b` (`id` int NOT NULL, `v` varchar(4) DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=latin1' );
	$bytes = array();
	for ( $byte = 0; $byte < 256; $byte++ ) {
		$bytes[] = '(' . $byte . ", _latin1 X'61" . bin2hex( chr( $byte ) ) . "')";
	}
	csm_run( $utf8, 'INSERT INTO `wp_b` VALUES ' . implode( ', ', $bytes ) );
	// The members are characters every connection here has: a member's text is part of the CREATE TABLE statement,
	// which is read through the connection (see "Not covered" above).
	csm_run( $utf8, "CREATE TABLE `wp_e` (`id` int NOT NULL, `e` enum('á','é','plain') DEFAULT NULL, `s` set('á','é','x') DEFAULT NULL, `c` char(6) DEFAULT NULL, `d` datetime DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" );
	csm_run( $utf8, "INSERT INTO `wp_e` VALUES (1, 'á', 'á,é', '中 ', '2026-12-25 01:02:03'), (2, 'é', 'x', '', NULL), (3, NULL, '', NULL, '1999-01-01 00:00:00')" );
	csm_run( $utf8, 'CREATE TABLE `wp_k` (`k` varchar(40) NOT NULL, `n` int NOT NULL, `v` varchar(40) DEFAULT NULL, PRIMARY KEY (`k`, `n`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' );
	csm_run( $utf8, "INSERT INTO `wp_k` VALUES ('', 1, 'empty key'), ('plain', 1, 'a'), ('plain', 2, 'b'), ('中文', 1, 'c'), ('中文', 2, 'd'), ('乗', 1, 'e'), ('😀', 1, 'f'), ('😀', 2, 'g'), ('ก', 1, 'h'), ('it''s \\\\', 1, 'i'), ('é', 1, 'j'), ('è', 1, 'k')" );
	$tables = array(
		'wp_g' => 6,
		'wp_u' => 7,
		'wp_l' => 6,
		'wp_b' => 256,
		'wp_e' => 3,
		'wp_k' => 12,
	);
	if ( false !== mysqli_query( $utf8, 'CREATE TABLE `wp_j` (`id` int NOT NULL, `v` json DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' ) ) {
		csm_run( $utf8, "INSERT INTO `wp_j` VALUES (1, '{\"a\": \"plain\"}'), (2, '{\"a\": \"中文\"}'), (5, '{\"a\": \"😀 ก\"}'), (7, NULL)" );
		$tables['wp_j'] = 4;
	}
	foreach ( $tables as $table => $count ) {
		if ( count( csm_rows( $utf8, $table ) ) !== $count ) {
			$failed[] = $table . ': the table does not hold the ' . $count . ' rows it was given';
		}
	}

	$chunks = array();
	foreach ( array( 'gbk' => 'gbk', 'latin1' => 'latin1', 'utf8' => 'utf8', 'utf8mb4' => 'utf8mb4', '' => null ) as $told => $set ) {
		$db = csm_connect( $argv, $set );
		mysqli_select_db( $db, $schema );
		csm_run( $db, "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', SESSION foreign_key_checks = 0" ); // As the restore's session.
		foreach ( $tables as $table => $count ) {
			$case = $table . ' over ' . ( '' === $told ? 'the default (' . mysqli_character_set_name( $db ) . ', told none)' : $told );
			mysqli_query( $utf8, 'DROP TABLE IF EXISTS `' . $table . '_copy`' );
			foreach ( (array) glob( $dir . '/*' ) as $old ) {
				Sandbox::remove( (string) $old );
			}
			list( $wrong, $chunks[ $told ][ $table ] ) = csm_round_trip( $db, (string) $told, $dir, $table );
			++$ran;
			if ( '' !== $wrong ) {
				$failed[] = $case . ': ' . $wrong;
				continue;
			}
			$before = csm_rows( $utf8, $table );
			$after  = csm_rows( $utf8, $table . '_copy' );
			if ( $before !== $after ) {
				$failed[] = $case . ': ' . count( array_diff( $before, $after ) ) . ' of ' . count( $before ) . ' rows are not the same in the copy (' . implode( ' ; ', array_slice( array_diff( $before, $after ), 0, 2 ) ) . ' became ' . implode( ' ; ', array_slice( array_diff( $after, $before ), 0, 2 ) ) . ')';
			}
		}
		mysqli_close( $db );
	}

	// The controls.
	if ( false === strpos( (string) ( $chunks['gbk']['wp_u'] ?? '' ), "_utf8mb4 X'" ) ) {
		$failed[] = 'control: the utf8mb4 table over the gbk connection holds no literal of the column\'s character set';
	}
	if ( false !== strpos( (string) ( $chunks['utf8mb4']['wp_u'] ?? '' ), '_utf8mb4 ' ) || false === strpos( (string) ( $chunks['utf8mb4']['wp_u'] ?? '' ), "'中文'" ) ) {
		$failed[] = 'control: the utf8mb4 table over the utf8mb4 connection is not written as quoted text';
	}
	foreach ( array( 'utf8', 'utf8mb4' ) as $told ) {
		if ( false !== strpos( (string) ( $chunks[ $told ]['wp_b'] ?? '' ), '_latin1 ' ) || false === strpos( (string) ( $chunks[ $told ]['wp_b'] ?? '' ), "(65,'aA')" ) ) {
			$failed[] = 'control: the latin1 table over the ' . $told . ' connection is not written as quoted text (it is what shows that such a connection loses none of latin1\'s bytes)';
		}
	}
	if ( false === strpos( (string) ( $chunks['gbk']['wp_b'] ?? '' ), "_latin1 X'" ) ) {
		$failed[] = 'control: the latin1 table over the gbk connection holds no literal of the column\'s character set';
	}
	if ( substr_count( (string) ( $chunks['gbk']['wp_k'] ?? '' ), TableExporter::MARKER ) < 6 ) {
		$failed[] = 'control: the table with a text key was not exported in several batches';
	}
} catch ( Throwable $e ) {
	$failed[] = get_class( $e ) . ': ' . $e->getMessage();
} finally {
	mysqli_query( $utf8, 'DROP DATABASE IF EXISTS `' . $schema . '`' );
	Sandbox::remove( $dir );
}

if ( array() !== $failed ) {
	fwrite( STDERR, $info . ": FAILED\n  " . implode( "\n  ", $failed ) . "\n" );
	exit( 1 );
}
echo $info . ': ' . $ran . " exports of text in another character set than the connection's came back the same\n";
