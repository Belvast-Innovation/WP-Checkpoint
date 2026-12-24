<?php
/**
 * Versioned comments on a real server, three things:
 *
 * 1. ServerKind::runs() says what this server does. For each marker the
 *    server is asked "SELECT 1 <marker> +1 *\/": 2 when it runs the content,
 *    1 when it takes it for a comment. Where the two disagree a restored
 *    table would lose or gain an attribute here (not a safety matter:
 *    CreateTable sends no comment at all, see 2).
 * 2. What CreateTable accepts is what the server creates. Statements with
 *    comments that say one thing run and another skipped are read for this
 *    server; each accepted one is sent as rewritten, and the table the
 *    server made (if it made one) must have an engine from
 *    CreateTable::ENGINES and the columns CreateTable read. The control
 *    sends one of them unresolved, as the archive wrote it, and expects
 *    the server to make something CreateTable did not read: without it,
 *    "the server made what was read" could hold for statements that never
 *    differ.
 * 3. A byte outside any string or name that the server reads as a space
 *    under a single-byte character set (0xA0 under latin1), and this
 *    reader as part of a word, is refused; the control sends the same
 *    statements as they are and expects the server to read the space.
 *
 * CI runs it on every supported server.
 *
 * Usage: php versioned-comments.php <host> <port> <user> <password>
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

use WPCheckpoint\Restore\ConstraintNames;
use WPCheckpoint\Restore\CreateTable;
use WPCheckpoint\Restore\Refused;
use WPCheckpoint\Restore\ServerKind;
use WPCheckpoint\Restore\SqlLexer;

mysqli_report( MYSQLI_REPORT_OFF );
$db = mysqli_init();
if ( ! $db || ! mysqli_real_connect( $db, $argv[1] ?? '127.0.0.1', $argv[3] ?? 'root', $argv[4] ?? '', '', (int) ( $argv[2] ?? 3306 ) ) ) {
	fwrite( STDERR, 'Cannot connect (' . mysqli_connect_errno() . ")\n" );
	exit( 2 );
}
$info     = (string) mysqli_get_server_info( $db );
$server   = ServerKind::from_info( $info );
$failures = array();

// 1. The decision.
$decided = 0;
$five    = 0;
foreach ( array( array( false, null ), array( false, 40101 ), array( false, 50100 ), array( false, 50699 ), array( false, 50700 ), array( false, 80023 ), array( false, 99999 ), array( false, 100100 ), array( false, 100301 ), array( false, 130000 ), array( false, 999999 ), array( true, null ), array( true, 50700 ), array( true, 100100 ), array( true, 100301 ), array( true, 999999 ) ) as $marker ) {
	$text   = '/*' . ( $marker[0] ? 'M' : '' ) . '!' . (string) $marker[1];
	$result = mysqli_query( $db, 'SELECT 1 ' . $text . ' +1 */' );
	if ( false === $result ) {
		// MySQL 5.7 and 8.0 read five digits of a six-digit number and run the rest, the sixth digit first: a
		// syntax error. ServerKind drops such a comment there (as MySQL 8.4 does); nothing to compare.
		if ( 1064 === mysqli_errno( $db ) && false === stripos( $info, 'mariadb' ) && null !== $marker[1] && $marker[1] > 99999 && ! $server->runs( $marker[0], $marker[1] ) ) {
			++$five;
			continue;
		}
		$failures[] = $text . ': the server refused the question (' . mysqli_errno( $db ) . ' ' . mysqli_error( $db ) . ')';
		continue;
	}
	$ran = 2 === (int) mysqli_fetch_row( $result )[0];
	if ( $ran !== $server->runs( $marker[0], $marker[1] ) ) {
		$failures[] = $text . ': the server ' . ( $ran ? 'runs' : 'skips' ) . ' it, ServerKind says it ' . ( $ran ? 'skips' : 'runs' ) . ' it';
	}
	++$decided;
}

// 2. What is accepted is what is created.
$schema = 'wpcvc_' . bin2hex( random_bytes( 3 ) );
if ( false === mysqli_query( $db, 'CREATE DATABASE `' . $schema . '`' ) || ! mysqli_select_db( $db, $schema ) ) {
	fwrite( STDERR, 'Cannot create the scratch database (' . mysqli_errno( $db ) . ")\n" );
	exit( 2 );
}

/**
 * The table's engine (lowercase) and columns as the server has them, or null when there is no such table.
 *
 * @param mysqli $db Connection.
 * @return array{engine: string, columns: string[]}|null
 */
function vc_made( mysqli $db ) {
	$row = mysqli_fetch_row( mysqli_query( $db, "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wp_a'" ) );
	if ( null === $row || false === $row ) {
		return null;
	}
	$columns = array();
	$result  = mysqli_query( $db, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wp_a' ORDER BY ORDINAL_POSITION" );
	while ( $column = mysqli_fetch_row( $result ) ) {
		$columns[] = (string) $column[0];
	}
	return array(
		'engine'  => strtolower( (string) $row[0] ),
		'columns' => $columns,
	);
}

$statements = array(
	'CREATE TABLE `wp_a` (`id` int %1$s ( */ ) ENGINE=MRG_MyISAM UNION=(`wp_b`) %1$s ) ENGINE=MyISAM */',
	'CREATE TABLE `wp_a` (`id` int %1$s ( */ ) ENGINE=BLACKHOLE %1$s ) ENGINE=MyISAM */',
	'CREATE TABLE `wp_a` (`id` int) ENGINE=%1$s MyISAM */ MRG_MyISAM',
	'CREATE TABLE `wp_a` (`id` int %1$s , `b` int */ ) ENGINE=MyISAM',
	'CREATE TABLE `wp_a` (`id` int) %1$s COMMENT=\' */ ENGINE=MRG_MyISAM COMMENT=\' */',
	'CREATE TABLE `wp_a` (`id` int, `b` int %1$s INVISIBLE */ ) ENGINE=MyISAM %1$s COMMENT=\'x\' */',
);
$accepted   = 0;
$created    = 0;
$differs    = 0;
try {
	mysqli_query( $db, 'CREATE TABLE `wp_b` (`id` int) ENGINE=MyISAM' );
	foreach ( $statements as $statement ) {
		foreach ( array( '/*!99999', '/*!50100', '/*!100301', '/*M!100100', '/*M!999999', '/*!', '/*M!' ) as $marker ) {
			$text   = sprintf( $statement, $marker );
			$buffer = $text . ';';
			mysqli_query( $db, 'DROP TABLE IF EXISTS `wp_a`' );
			try {
				$create = CreateTable::read( $buffer, SqlLexer::tokens( $buffer, 0, true ), 'wp_a', $server );
			} catch ( Refused $e ) {
				$create = null;
			}
			if ( null !== $create ) {
				++$accepted;
				$sent = $create->rewrite( 'wp_a', 'wp_a', 0, new ConstraintNames( '1a2b' ), 'strval' )['sql'];
				if ( false !== mysqli_query( $db, $sent ) ) {
					++$created;
					$made = vc_made( $db );
					if ( null === $made || ! in_array( $made['engine'], CreateTable::ENGINES, true ) || $made['columns'] !== $create->columns() ) {
						$failures[] = $text . ': accepted, and the server made ' . ( null === $made ? 'nothing it lists' : $made['engine'] . ' (' . implode( ', ', $made['columns'] ) . ')' ) . ' where the columns read were ' . implode( ', ', $create->columns() );
					}
				}
				mysqli_query( $db, 'DROP TABLE IF EXISTS `wp_a`' );
			}
			// The control: the statement as the archive wrote it, comments and all.
			if ( false !== mysqli_query( $db, $text ) ) {
				$made = vc_made( $db );
				if ( null !== $made && ( null === $create || ! in_array( $made['engine'], CreateTable::ENGINES, true ) || $made['columns'] !== $create->columns() ) ) {
					++$differs;
				}
			}
		}
	}
	// 3. A byte the server reads as a space and this reader as part of a word (0xA0 under latin1) is refused. The
	// control: sent as it is, the server does read it as a space (the table is filled from another, a line is
	// commented out); without that, the refusal would be of something no server reads differently.
	$spaced = 0;
	mysqli_query( $db, 'DROP TABLE IF EXISTS `wp_a`' );
	mysqli_query( $db, 'CREATE TABLE `wp_src` (`secret` int) ENGINE=MyISAM' );
	mysqli_query( $db, 'INSERT INTO `wp_src` VALUES (41),(42)' );
	if ( false === mysqli_query( $db, 'SET NAMES latin1' ) ) {
		$failures[] = 'SET NAMES latin1 was refused (' . mysqli_errno( $db ) . ')';
	} else {
		foreach (
			array(
				"CREATE TABLE `wp_a` (`id` int)\xA0SELECT\xA0`secret`\xA0AS\xA0`id`\xA0FROM\xA0`wp_src`" => 'rows',
				"CREATE TABLE `wp_a` (`id` int --\xA0 COMMENT '\n , `b` int --\xA0 '\n ) ENGINE=MyISAM" => 'columns',
			) as $text => $shows
		) {
			$buffer = $text . ';';
			try {
				CreateTable::read( $buffer, SqlLexer::tokens( $buffer, 0, true ), 'wp_a', $server );
				$failures[] = bin2hex( $text ) . ': accepted, with a byte the server may read as a space';
			} catch ( Refused $e ) {
				if ( false === strpos( $e->getMessage(), 'not ASCII outside any string or name' ) ) {
					$failures[] = bin2hex( $text ) . ': refused for another reason (' . $e->getMessage() . ')';
				}
			}
			mysqli_query( $db, 'DROP TABLE IF EXISTS `wp_a`' );
			if ( false === mysqli_query( $db, $text ) ) {
				continue;
			}
			$made = vc_made( $db );
			$rows = (int) mysqli_fetch_row( mysqli_query( $db, 'SELECT COUNT(*) FROM `wp_a`' ) )[0];
			if ( ( 'rows' === $shows && 2 === $rows ) || ( 'columns' === $shows && null !== $made && array( 'id', 'b' ) === $made['columns'] ) ) {
				++$spaced;
			}
			mysqli_query( $db, 'DROP TABLE IF EXISTS `wp_a`' );
		}
		mysqli_query( $db, 'SET NAMES utf8mb4' );
		if ( 2 !== $spaced ) {
			$failures[] = 'the server read the byte 0xA0 as a space in ' . $spaced . ' of 2 statements under latin1: the refusal is not shown to matter here';
		}
	}
} finally {
	mysqli_query( $db, 'DROP DATABASE `' . $schema . '`' );
}
if ( 0 === $created ) {
	$failures[] = 'no accepted statement was created by the server: nothing was compared';
}
if ( 0 === $differs ) {
	$failures[] = 'no statement sent with its comments made anything other than what was read: the statements show no difference on this server';
}

if ( array() !== $failures ) {
	fwrite( STDERR, 'Server ' . $info . ":\n" . implode( "\n", $failures ) . "\n" );
	exit( 1 );
}
echo 'Server ', $info, ': ', $decided, ' markers decided as ServerKind says', $five > 0 ? ' (' . $five . ' six-digit numbers this server reads as five, a syntax error, dropped by ServerKind)' : '', '; ', $accepted, ' statements accepted, ', $created, ' created as read; ', $differs, " made something else when sent with their comments.\n";
