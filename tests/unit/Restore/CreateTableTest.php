<?php

namespace WPCheckpoint\Tests\Unit\Restore;

use WPCheckpoint\Restore\ConstraintNames;
use WPCheckpoint\Restore\CreateTable;
use WPCheckpoint\Restore\Refused;
use WPCheckpoint\Restore\ServerKind;
use WPCheckpoint\Restore\SqlLexer;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * CREATE TABLE as the supported servers write it (real SHOW CREATE TABLE
 * output in tests/Fixtures/Restore/show-create/), read and rewritten for the
 * temporary table; and what is refused.
 */
final class CreateTableTest extends TestCase {

	const TEMP_PARENT = 'wcptmpabcdef_7_1a2b_parent';
	const TEMP_CHILD  = 'wcptmpabcdef_7_1a2b_child_x_1c2d3e4';

	/**
	 * A reference callback from a map (names not in it unchanged).
	 *
	 * @param array<string, string> $map Map.
	 */
	private static function map( array $map ): callable {
		return static function ( string $table ) use ( $map ): string {
			return $map[ $table ] ?? $table;
		};
	}

	/**
	 * The servers a statement is resolved for in these tests: name => [MariaDB, version].
	 */
	const SERVERS = array(
		'mysql-5.7'     => array( false, 50744 ),
		'mysql-8.0'     => array( false, 80036 ),
		'mysql-8.4'     => array( false, 80400 ),
		'mariadb-10.6'  => array( true, 100621 ),
		'mariadb-11.4'  => array( true, 110405 ),
		'mariadb-lts'   => array( true, 120304 ),
	);

	private static function server( string $name ): ServerKind {
		return new ServerKind( self::SERVERS[ $name ][0], self::SERVERS[ $name ][1] );
	}

	/**
	 * @param ServerKind|null|false $server The server; false for none at all, null for MySQL 8.4.
	 */
	private static function read( string $sql, string $table, $server = null ): CreateTable {
		$buffer = $sql . ';';
		return CreateTable::read( $buffer, SqlLexer::tokens( $buffer, 0, true ), $table, false === $server ? null : ( $server ?? self::server( 'mysql-8.4' ) ) );
	}

	/**
	 * The statement the server is sent for a table that keeps its name.
	 *
	 * @param ServerKind|null|false $server As for read().
	 */
	private static function sent( string $sql, string $table, $server = null ): string {
		return self::read( $sql, $table, $server )->rewrite( $table, $table, 0, new ConstraintNames( '1a2b' ), self::map( array() ) )['sql'];
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function servers(): array {
		$out = array();
		foreach ( glob( dirname( __DIR__, 2 ) . '/Fixtures/Restore/show-create/*.json' ) as $file ) {
			$out[ basename( $file, '.json' ) ] = array( $file );
		}
		return $out;
	}

	/**
	 * @dataProvider servers
	 */
	public function test_what_each_server_writes_is_read( string $file ): void {
		$shown = json_decode( (string) file_get_contents( $file ), true );
		$child = self::read( $shown['wp_child;x'], 'wp_child;x' );
		$this->assertSame( array( 'id', 'parent_id', 'parent_code', 'qty', 'total', 'total2', 'meta', 'title', 'pt', 'created' ), $child->columns() );
		$this->assertSame( array( 'id', 'parent_id', 'parent_code', 'qty', 'meta', 'title', 'pt', 'created' ), $child->stored_columns(), 'generated columns are not inserted' );
		$this->assertSame( array( 'id' ), $child->primary_key() );
		$this->assertSame( 'InnoDB', $child->engine() );
		$keys = array();
		foreach ( $child->foreign_keys() as $key ) {
			$keys[ $key['name'] ] = array( $key['columns'], $key['references'], $key['referenced_columns'] );
		}
		ksort( $keys );
		$generated = 0 === strpos( basename( $file ), 'mariadb-lts' ) ? '1' : 'wp_child;x_ibfk_1';
		$expected  = array(
			'fk_child_parent' => array( array( 'parent_id' ), 'wp_parent', array( 'id' ) ),
			$generated        => array( array( 'parent_code' ), 'wp_parent', array( 'code' ) ),
		);
		ksort( $expected );
		$this->assertSame( $expected, $keys );

		// Every COLLATE the server wrote, in the order written: a column's, and the table option last when there is one.
		preg_match_all( '/\bCOLLATE(?:=| )([a-z0-9_]+)/', $shown['wp_child;x'], $m );
		$this->assertSame( $m[1], array_column( $child->collations(), 'name' ), 'as this server writes them (MySQL 5.7 writes none)' );
		if ( array() !== $m[1] ) {
			$last = $child->collations()[ count( $m[1] ) - 1 ];
			$this->assertSame( false !== strpos( $shown['wp_child;x'], ' COLLATE=' ) ? CreateTable::AT_TABLE : 'column:meta', $last['at'] );
		}
		$part = self::read( $shown['wp_part'], 'wp_part' );
		$this->assertSame( array( 'id', 'd' ), $part->primary_key(), 'partitioned, in a versioned comment on MySQL' );
		if ( isset( $shown['wp_inv'] ) ) {
			$this->assertSame( array( 'id', 'secret' ), self::read( $shown['wp_inv'], 'wp_inv' )->stored_columns(), 'an invisible column is stored and listed' );
		}
	}

	/**
	 * @dataProvider servers
	 */
	public function test_the_rewrite_changes_names_and_keeps_every_other_byte( string $file ): void {
		$shown   = json_decode( (string) file_get_contents( $file ), true );
		$child   = self::read( $shown['wp_child;x'], 'wp_child;x' );
		$rewrite = $child->rewrite(
			self::TEMP_CHILD,
			'wp_child;x',
			2,
			new ConstraintNames( '1a2b' ),
			self::map(
				array(
					'wp_parent'  => self::TEMP_PARENT,
					'wp_child;x' => self::TEMP_CHILD,
				)
			)
		);
		$sql     = $rewrite['sql'];
		$this->assertStringStartsWith( 'CREATE TABLE `' . self::TEMP_CHILD . '` (', $sql );
		$this->assertStringContainsString( 'FOREIGN KEY (`parent_id`) REFERENCES `' . self::TEMP_PARENT . '` (`id`) ON DELETE CASCADE ON UPDATE SET NULL', $sql );
		$this->assertStringContainsString( 'CONSTRAINT `wcp1a2b_2_fk_child_parent` FOREIGN KEY', $sql, 'a name of its own: the marker in front, the name whole' );
		$this->assertStringContainsString( "COMMENT 'a; b ''c'' REFERENCES `wp_parent`'", $sql, 'text in a string is not a reference' );
		$this->assertStringNotContainsString( 'REFERENCES `wp_parent` (', $sql );

		$by_name = array_column( $rewrite['constraints'], null, 'intended' );
		if ( 0 === strpos( basename( $file ), 'mariadb-lts' ) ) {
			$this->assertSame( 'wcp1a2b_2_1', $by_name['1']['name'], 'MariaDB 12 names keys "1": marker' );
		} else {
			$this->assertSame( self::TEMP_CHILD . '_ibfk_1', $by_name['wp_child;x_ibfk_1']['name'], 'the generated form follows the table' );
		}
		// Every byte outside the replaced names is the original's.
		$names = array_merge( array( self::TEMP_CHILD, self::TEMP_PARENT, 'wp_child;x', 'wp_parent' ), array_column( $rewrite['constraints'], 'name' ), array_column( $rewrite['constraints'], 'intended' ) );
		$strip = static function ( string $text ) use ( $names ): string {
			return preg_replace( '/`(?:[^`]|``)*`/', '``', $text );
		};
		$this->assertSame( $strip( $shown['wp_child;x'] ), $strip( $sql ) );
		$this->assertNotEmpty( $names );
	}

	/**
	 * A statement naming collations everywhere one can stand, and the same words where they are only text.
	 */
	const COLLATED = "CREATE TABLE `wp_c` (\n"
		. "  `id` int NOT NULL,\n"
		. "  `name` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'kept COLLATE utf8mb4_zzz',\n"
		. "  `note` varchar(20) DEFAULT 'COLLATE utf8mb4_zzz',\n"
		. "  `up` varchar(20) GENERATED ALWAYS AS (upper(`name` collate utf8mb4_0900_as_cs)) VIRTUAL,\n"
		. "  `d` varchar(20) DEFAULT (_utf8mb4'x' COLLATE `utf8mb4_general_ci`),\n"
		. "  PRIMARY KEY (`id`),\n"
		. "  KEY `fx` (((`name` COLLATE utf8mb4_0900_ai_ci))),\n"
		. "  CONSTRAINT `c1` CHECK ((`name` COLLATE 'utf8mb4_bin') <> _utf8mb4'x'),\n"
		. "  CHECK ((`note` COLLATE utf8mb4_0900_ai_ci) <> 'y')\n"
		. ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='COLLATE utf8mb4_zzz'";

	public function test_every_collation_is_found_with_where_it_stands_and_text_is_not(): void {
		$create = self::read( self::COLLATED, 'wp_c' );
		$this->assertSame(
			array(
				array( 'name' => 'utf8mb4_bin', 'at' => 'column:name' ),
				array( 'name' => 'utf8mb4_0900_as_cs', 'at' => CreateTable::AT_EXPRESSION ),
				array( 'name' => 'utf8mb4_general_ci', 'at' => CreateTable::AT_EXPRESSION ),
				array( 'name' => 'utf8mb4_0900_ai_ci', 'at' => CreateTable::AT_EXPRESSION ),
				array( 'name' => 'utf8mb4_bin', 'at' => CreateTable::AT_CHECK ),
				array( 'name' => 'utf8mb4_0900_ai_ci', 'at' => CreateTable::AT_CHECK ),
				array( 'name' => 'utf8mb4_0900_ai_ci', 'at' => CreateTable::AT_TABLE ),
			),
			$create->collations(),
			'a column attribute, a generated column, a DEFAULT expression, a functional index, a named and an unnamed CHECK, the table option; never COMMENT or a DEFAULT string'
		);
		$this->assertSame( array(), self::read( 'CREATE TABLE `wp_a` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB', 'wp_a' )->collations(), 'the control: none when none is named' );
	}

	public function test_the_rewrite_renames_only_the_collations_it_is_given_bare_and_in_place(): void {
		$create  = self::read( self::COLLATED, 'wp_c' );
		$rewrite = $create->rewrite(
			'wcptmp_c',
			'wp_c',
			0,
			new ConstraintNames( '0000' ),
			self::map( array() ),
			array(
				'UTF8MB4_0900_AI_CI' => 'utf8mb4_uca1400_nopad_ai_ci', // Any case.
				'utf8mb4_0900_as_cs' => 'utf8mb4_uca1400_nopad_as_cs',
				'utf8mb4_bin'        => 'utf8mb4_bin', // The same name: nothing to write.
			)
		);
		$sql     = $rewrite['sql'];
		$this->assertStringContainsString( 'AS (upper(`name` collate utf8mb4_uca1400_nopad_as_cs))', $sql, 'the generated column' );
		$this->assertStringContainsString( 'KEY `fx` (((`name` COLLATE utf8mb4_uca1400_nopad_ai_ci)))', $sql, 'the functional index' );
		$this->assertStringContainsString( 'CHECK ((`note` COLLATE utf8mb4_uca1400_nopad_ai_ci) <> \'y\')', $sql, 'the unnamed CHECK' );
		$this->assertStringContainsString( 'COLLATE=utf8mb4_uca1400_nopad_ai_ci COMMENT=\'COLLATE utf8mb4_zzz\'', $sql, 'the table option, bare; the comment as it was' );
		$this->assertStringContainsString( "COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'kept COLLATE utf8mb4_zzz'", $sql, 'a name given itself stays as it was' );
		$this->assertStringContainsString( "CHECK ((`name` COLLATE 'utf8mb4_bin') <> _utf8mb4'x')", $sql, 'a name written as a string, not renamed, keeps its quotes' );
		$this->assertStringContainsString( "DEFAULT 'COLLATE utf8mb4_zzz'", $sql, 'a DEFAULT string is text' );
		$this->assertStringNotContainsString( 'utf8mb4_0900_', $sql, 'none of the renamed names is left' );
		// Every byte outside the names is the original's: the renamed names put back give the original.
		$back = str_replace( array( 'utf8mb4_uca1400_nopad_ai_ci', 'utf8mb4_uca1400_nopad_as_cs', '`wcptmp_c`', '`wcp0000_0_c1`' ), array( 'utf8mb4_0900_ai_ci', 'utf8mb4_0900_as_cs', '`wp_c`', '`c1`' ), $sql );
		$this->assertSame( self::COLLATED, $back );
		$quoted = self::read( str_replace( "COLLATE 'utf8mb4_bin') <>", "COLLATE 'utf8mb4_0900_bin') <>", self::COLLATED ), 'wp_c' )->rewrite( 'wcptmp_c', 'wp_c', 0, new ConstraintNames( '0000' ), self::map( array() ), array( 'utf8mb4_0900_bin' => 'utf8mb4_nopad_bin' ) )['sql'];
		$this->assertStringContainsString( 'CHECK ((`name` COLLATE utf8mb4_nopad_bin) <>', $quoted, 'a name written as a string is renamed whole, bare' );
	}

	public function test_collate_without_a_name_is_refused(): void {
		$this->expectException( Refused::class );
		self::read( 'CREATE TABLE `wp_a` (`id` int NOT NULL, `n` varchar(9) COLLATE, PRIMARY KEY (`id`)) ENGINE=InnoDB', 'wp_a' );
	}

	public function test_a_reference_to_a_table_outside_the_restore_keeps_its_name(): void {
		$create = self::read( 'CREATE TABLE `wp_a` (`id` int NOT NULL, `u` bigint, PRIMARY KEY (`id`), CONSTRAINT `fk_u` FOREIGN KEY (`u`) REFERENCES `wp_users` (`ID`), CONSTRAINT `fk_self` FOREIGN KEY (`id`) REFERENCES `wp_a` (`id`)) ENGINE=InnoDB', 'wp_a' );
		$sql    = $create->rewrite( 'wcptmp_a', 'wp_a', 0, new ConstraintNames( '0000' ), self::map( array( 'wp_a' => 'wcptmp_a' ) ) )['sql'];
		$this->assertStringContainsString( 'REFERENCES `wp_users` (`ID`)', $sql, 'not restored: the live table' );
		$moved = $create->rewrite(
			'wcptmp_a',
			'b_a',
			0,
			new ConstraintNames( '0000' ),
			self::map(
				array(
					'wp_a'     => 'wcptmp_a',
					'wp_users' => 'b_users',
				)
			)
		)['sql'];
		$this->assertStringContainsString( 'REFERENCES `b_users` (`ID`)', $moved, 'not restored, on a site with another prefix: its name here' );
		$this->assertStringContainsString( 'REFERENCES `wcptmp_a` (`id`)', $sql, 'itself: the temporary name' );
	}

	public function test_the_auto_increment_option_is_read_as_its_digits(): void {
		$columns = '(`id` bigint unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY (`id`))';
		$this->assertSame( '5000', self::read( 'CREATE TABLE `wp_a` ' . $columns . ' ENGINE=MyISAM AUTO_INCREMENT=5000 DEFAULT CHARSET=utf8mb4', 'wp_a' )->auto_increment() );
		$this->assertSame( '18446744073709551615', self::read( 'CREATE TABLE `wp_a` ' . $columns . ' auto_increment = 18446744073709551615', 'wp_a' )->auto_increment(), 'any case, spaces, beyond PHP_INT_MAX' );
		$this->assertSame( '', self::read( 'CREATE TABLE `wp_a` ' . $columns . ' ENGINE=MyISAM', 'wp_a' )->auto_increment(), 'the column attribute is not the table option' );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function refused(): array {
		$columns = '(`id` int NOT NULL, PRIMARY KEY (`id`))';
		return array(
			'another table'                             => array( 'CREATE TABLE `wp_b` ' . $columns, 'names another table' ),
			'temporary'                                 => array( 'CREATE TEMPORARY TABLE `wp_a` ' . $columns, 'not CREATE TABLE' ),
			'if not exists'                             => array( 'CREATE TABLE IF NOT EXISTS `wp_a` ' . $columns, 'names another table' ),
			'a copy of a query'                         => array( 'CREATE TABLE `wp_a` ' . $columns . ' SELECT * FROM `wp_users`', 'SELECT' ),
			'a copy of a query (as)'                    => array( 'CREATE TABLE `wp_a` ' . $columns . ' AS SELECT 1', 'AS' ),
			'like'                                      => array( 'CREATE TABLE `wp_a` LIKE `wp_users`', 'column list' ),
			'federated'                                 => array( 'CREATE TABLE `wp_a` ' . $columns . ' ENGINE=FEDERATED CONNECTION=\'mysql://x@h/db/t\'', 'engine' ),
			'connection alone'                          => array( 'CREATE TABLE `wp_a` ' . $columns . ' CONNECTION=\'mysql://x@h/db/t\'', 'CONNECTION' ),
			'merge'                                     => array( 'CREATE TABLE `wp_a` ' . $columns . ' ENGINE=MRG_MyISAM', 'engine' ),
			'connect engine'                            => array( 'CREATE TABLE `wp_a` ' . $columns . ' ENGINE=CONNECT', 'engine' ),
			'archive engine'                            => array( 'CREATE TABLE `wp_a` ' . $columns . ' ENGINE=ARCHIVE', 'ARCHIVE engine: its rows cannot be removed' ),
			'archive engine of a partition'             => array( 'CREATE TABLE `wp_a` ' . $columns . ' ENGINE=InnoDB /*!50100 PARTITION BY HASH (`id`) (PARTITION p0 ENGINE = ARCHIVE) */', 'Leave the table out of the restore' ),
			'data directory'                            => array( 'CREATE TABLE `wp_a` ' . $columns . ' ENGINE=InnoDB DATA DIRECTORY=\'/tmp\'', 'DIRECTORY' ),
			'directory in a comment'                    => array( 'CREATE TABLE `wp_a` ' . $columns . ' ENGINE=InnoDB /*!50100 PARTITION BY HASH (`id`) (PARTITION p0 DATA DIRECTORY = \'/tmp\') */', 'DIRECTORY' ),
			'inline references'                         => array( 'CREATE TABLE `wp_a` (`id` int NOT NULL REFERENCES `wp_users` (`ID`), PRIMARY KEY (`id`))', 'inline REFERENCES' ),
			'another database'                          => array( 'CREATE TABLE `wp_a` (`id` int NOT NULL, PRIMARY KEY (`id`), CONSTRAINT `f` FOREIGN KEY (`id`) REFERENCES `other`.`t` (`id`))', 'another database' ),
			'an unnamed foreign key'                    => array( 'CREATE TABLE `wp_a` (`id` int NOT NULL, PRIMARY KEY (`id`), FOREIGN KEY (`id`) REFERENCES `wp_b` (`id`))', 'without a name' ),
			'system versioning items'                   => array( 'CREATE TABLE `wp_a` (`id` int NOT NULL, PERIOD FOR SYSTEM_TIME (`s`, `e`))', 'does not create (PERIOD)' ),
			'two primary keys'                          => array( 'CREATE TABLE `wp_a` (`id` int NOT NULL, PRIMARY KEY (`id`), PRIMARY KEY (`id`))', 'two primary keys' ),
			'a column twice'                            => array( 'CREATE TABLE `wp_a` (`id` int, `id` int)', 'twice' ),
			'a semicolon hidden in a versioned comment' => array( 'CREATE TABLE `wp_a` ' . $columns . ' /*!50100 ; DROP TABLE `wp_users` */', 'semicolon inside a versioned comment' ),
			'an auto_increment that is not a number'    => array( 'CREATE TABLE `wp_a` ' . $columns . ' ENGINE=MyISAM AUTO_INCREMENT=DEFAULT', 'AUTO_INCREMENT option without a number' ),
		);
	}

	/**
	 * @dataProvider refused
	 */
	public function test_definitions_the_restore_does_not_create_are_refused( string $sql, string $reason ): void {
		$this->expectException( Refused::class );
		$this->expectExceptionMessage( $reason );
		self::read( $sql, 'wp_a' );
	}

	/**
	 * Statements that say one thing when a server runs the content of their comments and another when it does
	 * not: each must be refused for every server, whichever way that server decides. The reason is not fixed
	 * (it depends on the way), only that none is accepted.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function two_readings(): array {
		$out   = array();
		$cases = array(
			'a parenthesis only one reading has'      => 'CREATE TABLE `wp_a` (`id` int %1$s ( */ ) ENGINE=FEDERATED CONNECTION=\'mysql://x@h/db/t\' %1$s ) ENGINE=InnoDB */',
			'a merge table over a live one'           => 'CREATE TABLE `wp_a` (`id` int %1$s ( */ ) ENGINE=MRG_MyISAM UNION=(`wp_users`) %1$s ) ENGINE=MyISAM */',
			'a data directory'                        => 'CREATE TABLE `wp_a` (`id` int %1$s ( */ ) ENGINE=MyISAM DATA DIRECTORY=\'/tmp\' %1$s ) ENGINE=InnoDB */',
			'an engine one reading skips'             => 'CREATE TABLE `wp_a` (`id` int) ENGINE=%1$s InnoDB */ FEDERATED',
			'an engine only one reading has'          => 'CREATE TABLE `wp_a` (`id` int) %1$s ENGINE=InnoDB COMMENT= */ ENGINE=SPIDER',
			'a foreign key to another database'       => 'CREATE TABLE `wp_a` (`id` int %1$s ( */ , CONSTRAINT `f` FOREIGN KEY (`id`) REFERENCES `other`.`t` (`id`) %1$s ) */ )',
			'a string that ends the comment early'    => 'CREATE TABLE `wp_a` (`id` int) %1$s COMMENT=\' */ ENGINE=FEDERATED CONNECTION=\'x\' COMMENT=\' */',
			'a copy of a query'                       => 'CREATE TABLE `wp_a` (`id` int %1$s ( */ ) SELECT * FROM `wp_users` %1$s ) */',
		);
		foreach ( $cases as $name => $sql ) {
			// The last one is harmless with its comment dropped (nothing is left of what the comment held, as the
			// lexer read it to its own end, the string included), so it is accepted there, comment-free.
			$out[ $name ] = array( $sql, 'a string that ends the comment early' !== $name );
		}
		return $out;
	}

	/**
	 * With the comments dropped each of these is a statement the restore refuses; with their content kept it
	 * is another statement, with everything after the first parenthesis inside the column list, which the
	 * server reads the same way (and refuses as a syntax error). Either way the server is sent the statement
	 * that was judged.
	 *
	 * @dataProvider two_readings
	 */
	public function test_a_statement_with_two_readings_is_judged_as_the_one_the_server_is_sent( string $sql, bool $refused_when_dropped ): void {
		$refused = 0;
		$same    = 0;
		foreach ( array( array( false, 99999 ), array( false, 50100 ), array( false, 100301 ), array( true, 100100 ), array( true, 999999 ), array( false, null ), array( true, null ) ) as $marker ) {
			$text = sprintf( $sql, '/*' . ( $marker[0] ? 'M' : '' ) . '!' . (string) $marker[1] );
			foreach ( array_keys( self::SERVERS ) as $name ) {
				$server = self::server( $name );
				try {
					$first = self::read( $text, 'wp_a', $server );
				} catch ( Refused $e ) {
					++$refused;
					continue;
				}
				$this->assertTrue( ! $refused_when_dropped || $server->runs( $marker[0], $marker[1] ), $name . ' drops the comments, and what is left must be refused: ' . $text );
				$sent = $first->rewrite( 'wp_a', 'wp_a', 0, new ConstraintNames( '1a2b' ), self::map( array() ) )['sql'];
				$this->assertStringNotContainsString( '/*', $sent, $text );
				$this->assertSame( strlen( $text ), strlen( $sent ), $text );
				$again = self::read( $sent, 'wp_a', false ); // Refuses a comment of any kind: none is left.
				$this->assertSame( array( $first->columns(), $first->engine(), $first->foreign_keys() ), array( $again->columns(), $again->engine(), $again->foreign_keys() ), $text );
				++$same;
			}
		}
		$this->assertGreaterThan( $refused_when_dropped ? 0 : -1, $refused, 'some server drops the comments' );
		$this->assertGreaterThan( 0, $refused + $same );
	}

	public function test_the_same_statements_without_what_they_hide_are_read(): void {
		// The control for the refusals above: the shapes themselves are read, on every server.
		foreach ( array_keys( self::SERVERS ) as $server ) {
			foreach ( array( '/*!99999', '/*!50100', '/*!100301', '/*M!100100', '/*M!999999', '/*!', '/*M!' ) as $marker ) {
				$create = self::read( 'CREATE TABLE `wp_a` (`id` int ' . $marker . ' COMMENT \'x */ y\' */ ) ' . $marker . ' ENGINE=InnoDB */', 'wp_a', self::server( $server ) );
				$this->assertSame( array( 'id' ), $create->columns(), $server . ' ' . $marker );
				$this->assertContains( $create->engine(), array( '', 'InnoDB' ), $server . ' ' . $marker );
			}
		}
	}

	public function test_a_versioned_comment_is_resolved_for_the_server_and_no_comment_is_sent(): void {
		$sql  = "CREATE TABLE `wp_a` (`id` int NOT NULL, `s` int DEFAULT NULL /*!80023 INVISIBLE */, `c` text /*M!100301 COMPRESSED*/, PRIMARY KEY (`id`)) ENGINE=InnoDB /*!50100 PARTITION BY HASH (`id`) PARTITIONS 2 */";
		$want = array(
			'mysql-5.7'    => array( false, false, true ),
			'mysql-8.0'    => array( true, false, true ),
			'mysql-8.4'    => array( true, false, true ),
			'mariadb-10.6' => array( false, true, true ),
			'mariadb-lts'  => array( false, true, true ),
		);
		foreach ( $want as $server => $kept ) {
			$sent = self::sent( $sql, 'wp_a', self::server( $server ) );
			$this->assertSame( strlen( $sql ), strlen( $sent ), $server . ': every byte stays where it was' );
			$this->assertStringNotContainsString( '/*', $sent, $server );
			$this->assertStringNotContainsString( '*/', $sent, $server );
			$this->assertSame( $kept[0], false !== strpos( $sent, ' INVISIBLE ' ), $server . ': a feature of MySQL 8.0.23' );
			$this->assertSame( $kept[1], false !== strpos( $sent, ' COMPRESSED' ), $server . ': MariaDB\'s own form' );
			$this->assertSame( $kept[2], false !== strpos( $sent, ' PARTITION BY HASH (`id`) PARTITIONS 2 ' ), $server . ': what every supported server runs' );
			// What is sent is what was judged: read again, with no server to resolve anything, it says the same.
			$again = self::read( $sent, 'wp_a', false );
			$first = self::read( $sql, 'wp_a', self::server( $server ) );
			$this->assertSame( $first->columns(), $again->columns(), $server );
			$this->assertSame( $first->engine(), $again->engine(), $server );
		}
		$this->assertSame( "CREATE TABLE `wp_a` (`id` int          INVISIBLE    ) ENGINE=InnoDB", self::sent( 'CREATE TABLE `wp_a` (`id` int /*!80023 INVISIBLE */ ) ENGINE=InnoDB', 'wp_a', self::server( 'mysql-8.4' ) ), 'kept: spaces over the markers' );
		$this->assertSame( "CREATE TABLE `wp_a` (`id` int                       ) ENGINE=InnoDB", self::sent( 'CREATE TABLE `wp_a` (`id` int /*!80023 INVISIBLE */ ) ENGINE=InnoDB', 'wp_a', self::server( 'mysql-5.7' ) ), 'dropped: spaces over all of it' );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function comments(): array {
		$columns = '(`id` int NOT NULL, PRIMARY KEY (`id`))';
		return array(
			'a plain comment'                      => array( 'CREATE TABLE `wp_a` ' . $columns . ' /* x */ ENGINE=InnoDB', 'holds a comment' ),
			'a plain comment in a versioned one'   => array( 'CREATE TABLE `wp_a` ' . $columns . ' /*!50100 /* x */ ENGINE=InnoDB */', 'holds a comment' ),
			'a hash comment'                       => array( "CREATE TABLE `wp_a` " . $columns . " # x\n ENGINE=InnoDB", 'holds a comment' ),
			'a dash comment'                       => array( "CREATE TABLE `wp_a` " . $columns . " -- x\n ENGINE=InnoDB", 'holds a comment' ),
			'a dash comment begun with DEL'        => array( "CREATE TABLE `wp_a` " . $columns . " --\x7F ENGINE=FEDERATED\n ENGINE=InnoDB", 'holds a comment' ),
			'a control character'                  => array( "CREATE TABLE `wp_a` " . $columns . " \x01 ENGINE=InnoDB", 'control character' ),
			'DEL'                                  => array( "CREATE TABLE `wp_a` " . $columns . " \x7F ENGINE=InnoDB", 'control character' ),
			// Bytes a single-byte character set makes a space of (0xA0 under latin1), which this reader takes for words.
			'a byte some servers read as a space'  => array( "CREATE TABLE `wp_a` " . $columns . "\xA0SELECT\xA0`user_pass`\xA0AS\xA0`id`\xA0FROM\xA0`wp_users`", 'not ASCII outside any string or name' ),
			'an option split by such a byte'       => array( "CREATE TABLE `wp_a` " . $columns . " ENGINE=InnoDB DATA\xA0DIRECTORY='/x'", 'not ASCII outside any string or name' ),
			'a dash comment begun with such a byte' => array( "CREATE TABLE `wp_a` (`id` int NOT NULL --\xA0 COMMENT '\n , PRIMARY KEY (`id`) --\xA0 ' ) ENGINE=InnoDB", 'not ASCII outside any string or name' ),
			'such a byte alone'                    => array( "CREATE TABLE `wp_a` " . $columns . " \xA0 ENGINE=InnoDB", 'not ASCII outside any string or name' ),
			'a word that is not ASCII'             => array( "CREATE TABLE `wp_a` " . $columns . " ENGINE=InnoDB caf\xC3\xA9", 'not ASCII outside any string or name' ),
			'a version of four digits'             => array( 'CREATE TABLE `wp_a` ' . $columns . ' /*!5010 ENGINE=InnoDB */', 'does not start as SHOW CREATE TABLE writes one' ),
			'a version of seven digits'            => array( 'CREATE TABLE `wp_a` ' . $columns . ' /*!5010012 ENGINE=InnoDB */', 'does not start as SHOW CREATE TABLE writes one' ),
			'no space after the version'           => array( 'CREATE TABLE `wp_a` ' . $columns . ' /*!50100ENGINE=InnoDB */', 'does not start as SHOW CREATE TABLE writes one' ),
			'no space after the mark'              => array( 'CREATE TABLE `wp_a` ' . $columns . ' /*!ENGINE=InnoDB */', 'does not start as SHOW CREATE TABLE writes one' ),
			'a versioned comment in another'       => array( 'CREATE TABLE `wp_a` ' . $columns . ' /*!50100 /*!50100 ENGINE=InnoDB */ */', 'inside another' ),
		);
	}

	/**
	 * @dataProvider comments
	 */
	public function test_comments_show_create_table_does_not_write_are_refused( string $sql, string $reason ): void {
		$this->expectException( Refused::class );
		$this->expectExceptionMessage( $reason );
		self::read( $sql, 'wp_a' );
	}

	public function test_bytes_that_are_not_ascii_are_read_inside_names_and_strings(): void {
		// The control for the refusals above: the same bytes where SHOW CREATE TABLE does write them.
		$create = self::read( "CREATE TABLE `wp_a` (`id\xA0x` int NOT NULL COMMENT 'caf\xC3\xA9\xA0', `caf\xC3\xA9` int, PRIMARY KEY (`id\xA0x`)) ENGINE=InnoDB COMMENT='\xA0'", 'wp_a' );
		$this->assertSame( array( "id\xA0x", "caf\xC3\xA9" ), $create->columns() );
		$this->assertSame( 'InnoDB', $create->engine() );
	}

	public function test_without_a_known_server_a_versioned_comment_is_refused_and_a_statement_without_one_is_read(): void {
		$sql = 'CREATE TABLE `wp_a` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB';
		$this->assertSame( 'InnoDB', self::read( $sql, 'wp_a', false )->engine(), 'the control: no comment, no server needed' );
		$this->assertSame( 'InnoDB', self::read( $sql . ' /*! COMMENT=\'x\' */', 'wp_a', new ServerKind( false, 0 ) )->engine(), 'no number: nothing to compare a version with' );
		foreach ( array( false, new ServerKind( false, 0 ), new ServerKind( true, 0 ) ) as $server ) {
			try {
				self::read( $sql . ' /*!50100 PARTITION BY HASH (`id`) */', 'wp_a', $server );
				$this->fail( 'read' );
			} catch ( Refused $e ) {
				$this->assertStringContainsString( 'versioned comment', $e->getMessage() );
			}
		}
	}

	/**
	 * Statements put together from pieces, with versioned comments anywhere between them, some closing
	 * parentheses or naming engines only one reading has: whatever is not refused is sent without a comment and,
	 * read again with nothing left to resolve, is judged the same. Fixed seed.
	 */
	public function test_whatever_is_accepted_is_sent_as_it_was_judged(): void {
		mt_srand( 20261223 );
		$pieces   = array( '`id` int', '(', ')', ',', '`b` text', 'ENGINE', '=', 'InnoDB', 'FEDERATED', 'MyISAM', 'CONNECTION', "'x'", "' */ '", 'PRIMARY KEY (`id`)', 'COMMENT', 'DEFAULT CHARSET=utf8mb4', 'CONSTRAINT `f` FOREIGN KEY (`id`) REFERENCES `t` (`id`)', '.', '`o`', 'UNION', 'AUTO_INCREMENT=5', 'PARTITION BY HASH (`id`)' );
		$markers  = array( '/*!99999', '/*!50100', '/*!80023', '/*!100301', '/*M!100100', '/*M!999999', '/*!', '/*M!' );
		$accepted = 0;
		$refused  = 0;
		$dropped  = 0;
		$kept     = 0;
		for ( $n = 0; $n < 4000; $n++ ) {
			$sql   = 'CREATE TABLE `wp_a` (`id` int';
			$open  = false;
			$count = mt_rand( 1, 9 );
			for ( $i = 0; $i < $count; $i++ ) {
				$piece  = $pieces[ mt_rand( 0, count( $pieces ) - 1 ) ];
				$marker = $markers[ mt_rand( 0, count( $markers ) - 1 ) ];
				$toggle = mt_rand( 0, 2 );
				if ( 0 === $toggle ) {
					$sql .= $open ? ' */' : ' ' . $marker;
					$open = ! $open;
				}
				$sql .= ' ' . $piece;
			}
			$tail   = mt_rand( 0, 1 );
			$sql   .= $open ? ' */' : '';
			$sql   .= 1 === $tail ? ' ) ENGINE=InnoDB' : '';
			$names  = array_keys( self::SERVERS );
			$server = self::server( $names[ mt_rand( 0, count( $names ) - 1 ) ] );
			try {
				$first = self::read( $sql, 'wp_a', $server );
			} catch ( Refused $e ) {
				++$refused;
				continue;
			}
			++$accepted;
			$sent = $first->rewrite( 'wp_a', 'wp_a', 0, new ConstraintNames( '1a2b' ), self::map( array() ) )['sql'];
			$buffer = $sent . ';';
			foreach ( SqlLexer::tokens( $buffer, 0, true ) as $token ) {
				$this->assertNotContains( $token[0], array( 'vopen', 'vclose' ), 'a comment is sent: ' . $sql );
			}
			$again = self::read( $sent, 'wp_a', false );
			$keys = static function ( CreateTable $create ): array {
				// Without the names: the rewrite gave each constraint its own.
				return array_map(
					static function ( array $key ): array {
						return array( $key['columns'], $key['references'], $key['referenced_columns'] );
					},
					$create->foreign_keys()
				);
			};
			$this->assertSame( array( $first->columns(), $first->stored_columns(), $first->primary_key(), $keys( $first ), $first->engine(), $first->auto_increment(), $first->collations() ), array( $again->columns(), $again->stored_columns(), $again->primary_key(), $keys( $again ), $again->engine(), $again->auto_increment(), $again->collations() ), $sql );
			$this->assertContains( strtolower( $again->engine() ), array_merge( array( '' ), CreateTable::ENGINES ), $sql );
			if ( false !== strpos( $sql, '/*' ) ) {
				strlen( trim( preg_replace( '/\s+/', ' ', $sent ) ) ) < strlen( trim( preg_replace( '/\s+/', ' ', str_replace( array_merge( $markers, array( '*/' ) ), '', $sql ) ) ) ) ? ++$dropped : ++$kept;
			}
		}
		// The generator reaches each outcome: without these the invariants above could hold for no statement at all.
		$this->assertGreaterThan( 200, $accepted, 'accepted' );
		$this->assertGreaterThan( 200, $refused, 'refused' );
		$this->assertGreaterThan( 20, $dropped, 'accepted with the content of a comment dropped' );
		$this->assertGreaterThan( 20, $kept, 'accepted with the content of a comment kept' );
	}

	public function test_constraint_names(): void {
		$names = new ConstraintNames( '1a2b' );
		$this->assertSame(
			array(
				'name'      => 'wcptmp_x_ibfk_3',
				'intended'  => 'wp2_x_ibfk_3',
				'shortened' => false,
			),
			$names->choose( 'wp_x_ibfk_3', 'ibfk', 'wp_x', 'wcptmp_x', 'wp2_x', 0 ),
			'the generated form of the backup\'s table: the temporary table\'s; meant to end as the final table\'s'
		);
		$this->assertSame( 'wcp1a2b_0_wp_y_ibfk_3', $names->choose( 'wp_y_ibfk_3', 'ibfk', 'wp_x', 'wcptmp_x', 'wp_x', 0 )['name'], 'another table\'s generated form is just a name' );
		$this->assertSame( 'wcp1a2b_0_wp_x_ibfk_03', $names->choose( 'wp_x_ibfk_03', 'ibfk', 'wp_x', 'wcptmp_x', 'wp_x', 0 )['name'], 'not the generated form' );
		$this->assertSame( 'wcptmp_x_chk_1', $names->choose( 'wp_x_chk_1', 'chk', 'wp_x', 'wcptmp_x', 'wp_x', 0 )['name'] );
		$this->assertSame( 'wcp1a2b_0_wp_x_chk_1', $names->choose( 'wp_x_chk_1', 'ibfk', 'wp_x', 'wcptmp_x', 'wp_x', 0 )['name'], 'the suffix of the other kind' );

		$long_final = str_repeat( 'f', 58 );
		$this->assertSame( 'wcp1a2b_0_wp_x_ibfk_1', $names->choose( 'wp_x_ibfk_1', 'ibfk', 'wp_x', 'wcptmp_x', $long_final, 0 )['name'], 'the final generated name would not fit 64 bytes: a marker instead' );
		$this->assertSame( 'wcp1a2b_z_1', $names->choose( '1', 'ibfk', 'wp_x', 'wcptmp_x', 'wp_x', 35 )['name'], 'the table number keeps equal names of two tables apart' );

		$woo = 'fk_wp_wc_download_log_permission_id';
		$this->assertStringEndsWith( $woo, $names->choose( $woo, 'ibfk', 'wp_wc_download_log', 'wcptmp_log', 'wp_wc_download_log', 12 )['name'], 'the whole name is still there for strpos()' );

		$long  = str_repeat( 'n', 60 );
		$short = $names->choose( $long, 'ibfk', 'wp_x', 'wcptmp_x', 'wp_x', 0 );
		$this->assertTrue( $short['shortened'] );
		$this->assertSame( 64, strlen( $short['name'] ) );
		$this->assertSame( $long, $short['intended'] );
		$utf8 = $names->choose( str_repeat( 'é', 30 ), 'ibfk', 'wp_x', 'wcptmp_x', 'wp_x', 0 )['name'];
		$this->assertTrue( 1 === preg_match( '//u', $utf8 ), 'no character cut in two' );
		$this->assertLessThanOrEqual( 64, strlen( $utf8 ) );
	}
}
