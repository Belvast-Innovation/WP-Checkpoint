<?php

namespace WPCheckpoint\Tests\Unit\Database;

use WPCheckpoint\Database\SqlWriter;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class SqlWriterTest extends TestCase {

	public function test_column_kinds_from_show_columns_types(): void {
		foreach ( array( 'bigint(20) unsigned', 'int(11)', 'tinyint(1)', 'smallint', 'mediumint(9)', 'decimal(10,2)', 'numeric(5)', 'float', 'double', 'real', 'year(4)', 'boolean' ) as $t ) {
			$this->assertSame( 'numeric', SqlWriter::kind( $t ), $t );
		}
		foreach ( array( 'blob', 'tinyblob', 'mediumblob', 'longblob', 'binary(16)', 'varbinary(255)' ) as $t ) {
			$this->assertSame( 'binary', SqlWriter::kind( $t ), $t );
		}
		foreach ( array( 'bit(1)', 'bit(64)', 'BIT(8)', 'bit' ) as $t ) {
			$this->assertSame( 'bit', SqlWriter::kind( $t ), $t );
		}
		$this->assertSame( 'text', SqlWriter::kind( 'bitmap_like_name' ) );
	}

	public function test_a_bit_column_is_asked_for_as_a_number_and_written_as_one(): void {
		$this->assertSame( '(`flag`+0)', SqlWriter::select_term( 'flag', 'bit' ) );
		$this->assertSame( '(`a``b`+0)', SqlWriter::select_term( 'a`b', 'bit' ) );
		foreach ( array( 'binary', 'numeric', 'text' ) as $kind ) {
			$this->assertSame( '`flag`', SqlWriter::select_term( 'flag', $kind ), $kind );
		}
		foreach ( array( new SqlWriter( 'utf8mb4' ), new SqlWriter( 'gbk' ) ) as $w ) {
			$this->assertSame( '0', $w->value( '0', 'bit' ), 'false stays false: not the byte of the character "0"' );
			$this->assertSame( '1', $w->value( '1', 'bit' ) );
			$this->assertSame( '18446744073709551615', $w->value( '18446744073709551615', 'bit' ), 'BIT(64), every bit set' );
			$this->assertSame( 'NULL', $w->value( null, 'bit' ) );
		}
		$this->assertSame( "X'30'", ( new SqlWriter( 'utf8mb4' ) )->value( '0', 'binary' ), 'the control: what the same text is as bytes' );
		foreach ( array( "\x00", "\x01", '', '-1', '1.0', 'A', '184467440737095516150' ) as $bytes ) {
			try {
				( new SqlWriter( 'utf8mb4' ) )->value( $bytes, 'bit' );
				$this->fail( 'written: ' . bin2hex( $bytes ) );
			} catch ( \UnexpectedValueException $e ) {
				$this->assertStringContainsString( 'did not arrive as a number', $e->getMessage() );
			}
		}
		foreach ( array( 'varchar(255)', 'text', 'longtext', 'datetime', 'timestamp', 'date', 'enum(\'a\',\'b\')', 'json', 'char(36)', 'integer_like_name', 'interval' ) as $t ) {
			$this->assertSame( 'text', SqlWriter::kind( $t ), $t );
		}
	}

	public function test_values_are_quoted_hexed_or_left_bare_by_kind(): void {
		$w = new SqlWriter( 'utf8mb4' );
		$this->assertFalse( $w->hex_all() );
		$this->assertSame( 'NULL', $w->value( null, 'text' ) );
		$this->assertSame( 'NULL', $w->value( null, 'numeric' ) );
		$this->assertSame( '42', $w->value( '42', 'numeric' ) );
		$this->assertSame( '-7', $w->value( '-7', 'numeric' ) );
		$this->assertSame( '3.25', $w->value( '3.25', 'numeric' ) );
		$this->assertSame( '1e10', $w->value( '1e10', 'numeric' ) );
		$this->assertSame( '18446744073709551615', $w->value( '18446744073709551615', 'numeric' ), 'a big unsigned value stays as the driver gave it' );
		$this->assertSame( "'42'", $w->value( '42', 'text' ), 'a numeric-looking text value is still text' );
		$this->assertSame( "'0000-00-00 00:00:00'", $w->value( '0000-00-00 00:00:00', 'text' ) );
		$this->assertSame( "'abc'", $w->value( 'abc', 'numeric' ), 'a non-numeric value in a numeric column is quoted, never emitted bare' );
		$this->assertSame( "X'0001ff'", $w->value( "\x00\x01\xff", 'binary' ) );
		$this->assertSame( "''", $w->value( '', 'binary' ) );
		$this->assertSame( "''", $w->value( '', 'text' ) );
		$this->assertSame( "'it\\'s a \\\\ path\\nline\\r\\0nul\\Zsub'", $w->value( "it's a \\ path\nline\r\0nul\x1asub", 'text' ) );
		$this->assertSame( "'😀 表 ü'", $w->value( '😀 表 ü', 'text' ), 'multibyte text is kept as is' );
		$this->assertSame( "'a\"b'", $w->value( 'a"b', 'text' ), 'double quotes need no escaping in single-quoted strings' );
	}

	public function test_a_charset_where_backslash_escaping_is_unsafe_writes_all_strings_as_hex(): void {
		$w = new SqlWriter( 'gbk' );
		$this->assertTrue( $w->hex_all() );
		$this->assertSame( "X'616263'", $w->value( 'abc', 'text' ) );
		$this->assertSame( '42', $w->value( '42', 'numeric' ), 'numbers stay numbers' );
		$this->assertSame( 'NULL', $w->value( null, 'text' ) );
		foreach ( array( 'utf8', 'utf8mb3', 'utf8mb4', 'latin1', 'binary', 'UTF8MB4' ) as $safe ) {
			$this->assertTrue( SqlWriter::backslash_safe( $safe ), $safe );
		}
		foreach ( array( 'gbk', 'big5', 'sjis', 'cp932', 'gb2312', '' ) as $unsafe ) {
			$this->assertFalse( SqlWriter::backslash_safe( $unsafe ), $unsafe );
		}
	}

	public function test_under_such_a_charset_the_empty_string_is_hex_too(): void {
		$w = new SqlWriter( 'gbk' );
		$this->assertSame( "X''", $w->value( '', 'text' ), 'not a quoted string, which the import refuses under gbk' );
		$this->assertSame( "X''", $w->value( '', 'binary' ) );
		$this->assertSame( "''", ( new SqlWriter( 'utf8mb4' ) )->value( '', 'text' ), 'the control: as it always was elsewhere' );
	}

	public function test_a_text_column_whose_character_set_the_connection_does_not_carry_is_a_kind_of_its_own(): void {
		// What SHOW FULL COLUMNS says of a column, to its character set.
		$this->assertSame( 'utf8mb4', SqlWriter::column_charset( 'varchar(20)', 'utf8mb4_unicode_520_ci' ) );
		$this->assertSame( 'utf8mb3', SqlWriter::column_charset( 'text', 'utf8_general_ci' ), 'two names of one set' );
		$this->assertSame( 'utf8mb3', SqlWriter::column_charset( 'text', 'utf8mb3_bin' ) );
		$this->assertSame( 'latin1', SqlWriter::column_charset( "enum('a','b')", 'LATIN1_SWEDISH_CI' ) );
		$this->assertSame( 'utf8mb4', SqlWriter::column_charset( 'json', null ), 'the JSON type of MySQL: no collation, utf8mb4 text' );
		$this->assertSame( 'utf8mb4', SqlWriter::column_charset( 'longtext', 'utf8mb4_bin' ), 'JSON as MariaDB has it' );
		$this->assertSame( '', SqlWriter::column_charset( 'datetime', null ) );
		$this->assertSame( '', SqlWriter::column_charset( 'int(11)', '' ) );
		$this->assertSame( '', SqlWriter::column_charset( 'varbinary(8)', 'binary' ) );
		$this->assertSame( '', SqlWriter::column_charset( 'text', 'not a name_ci' ) );

		// Carried: the same set, and the sets whose every character has the same bytes in the connection's.
		$carried = array( array( 'utf8mb4', 'utf8mb4' ), array( 'utf8', 'utf8mb3' ), array( 'utf8mb3', 'utf8' ), array( 'gbk', 'gbk' ), array( 'UTF8MB4', 'utf8mb4' ), array( 'utf8mb4', 'utf8mb3' ), array( 'utf8mb4', 'utf8' ), array( 'utf8mb4', 'ascii' ), array( 'utf8', 'ascii' ), array( 'latin1', 'ascii' ), array( 'utf8mb4', 'latin1' ), array( 'utf8', 'latin1' ) );
		foreach ( $carried as $pair ) {
			$this->assertTrue( SqlWriter::carries( $pair[0], $pair[1] ), implode( ' carries ', $pair ) );
			$this->assertSame( 'text', SqlWriter::text_kind( $pair[0], $pair[1] ) );
		}
		$not = array( array( 'utf8mb4', 'latin2' ), array( 'utf8mb4', 'cp1252' ), array( 'utf8mb4', 'gbk' ), array( 'gbk', 'latin1' ), array( 'ascii', 'latin1' ), array( 'utf8mb3', 'utf8mb4' ), array( 'latin1', 'utf8mb4' ), array( 'gbk', 'utf8mb4' ), array( 'gbk', 'ascii' ), array( 'gbk', 'latin1' ), array( '', 'utf8mb4' ), array( '', 'ascii' ), array( 'not a name', 'utf8mb4' ) );
		foreach ( $not as $pair ) {
			$this->assertFalse( SqlWriter::carries( $pair[0], $pair[1] ), implode( ' does not carry ', $pair ) );
			$this->assertSame( 'as:' . SqlWriter::charset_name( $pair[1] ), SqlWriter::text_kind( $pair[0], $pair[1] ) );
		}
		$this->assertSame( 'text', SqlWriter::text_kind( 'gbk', '' ), 'a column without a character set (a date) stays text' );

		// The kind: selected as the column's own bytes, written as a literal of the column's set.
		$this->assertSame( 'latin1', SqlWriter::kind_charset( 'as:latin1' ) );
		foreach ( array( 'text', 'binary', 'numeric', 'bit', 'as:', 'as:two words', 'has:latin1' ) as $other ) {
			$this->assertSame( '', SqlWriter::kind_charset( $other ), $other );
		}
		$this->assertSame( 'CAST(`a``b` AS BINARY)', SqlWriter::select_term( 'a`b', 'as:latin1' ) );
		$this->assertSame( '`a`', SqlWriter::select_term( 'a', 'text' ), 'the control' );
		foreach ( array( 'utf8mb4', 'gbk', '' ) as $connection ) {
			$w = new SqlWriter( $connection );
			$this->assertSame( "_latin1 X'c3a927'", $w->value( "\xc3\xa9'", 'as:latin1' ), $connection );
			$this->assertSame( "_utf8mb4 X''", $w->value( '', 'as:utf8mb4' ), $connection );
			$this->assertSame( 'NULL', $w->value( null, 'as:utf8mb4' ), $connection );
			$this->assertSame( "_gbk X'3432'", $w->value( '42', 'as:gbk' ), 'text that looks like a number is still text' );
		}
		$this->expectException( \UnexpectedValueException::class );
		SqlWriter::hex_as( 'x', "latin1 X'00', (SELECT 1)" );
	}

	public function test_identifiers_and_statement_heads(): void {
		$this->assertSame( '`wp_posts`', SqlWriter::identifier( 'wp_posts' ) );
		$this->assertSame( '`weird``name`', SqlWriter::identifier( 'weird`name' ) );
		$this->assertSame( 'INSERT INTO `t` (`a`, `b c`) VALUES ', SqlWriter::insert_head( 't', array( 'a', 'b c' ) ) );
		$w = new SqlWriter( 'utf8mb4' );
		$this->assertSame( "(1,'x',NULL,X'00')", $w->tuple( array( '1', 'x', null, "\x00" ), array( 'numeric', 'text', 'text', 'binary' ) ) );
	}
}
