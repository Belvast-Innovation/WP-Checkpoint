<?php

namespace WPCheckpoint\Tests\Unit\Restore;

use PHPUnit\Framework\TestCase;
use WPCheckpoint\Jobs\TransientFailure;
use WPCheckpoint\Restore\EarlierRename;
use WPCheckpoint\Restore\Queries;

/**
 * EarlierRename: which connections are at a RENAME TABLE, read from the process list as the servers give it
 * (tests/Fixtures/Restore/earlier-rename.php runs it on each of them), and the wait for them to end.
 */
final class EarlierRenameTest extends TestCase {

	/**
	 * A connection (id 7, database "site") whose process list is each of the given ones in turn, the last one again
	 * afterwards.
	 *
	 * @param array<int, array<int, array<int, string|null>>|\Throwable> $lists The process lists.
	 * @param string[]                                                   $asked The statements, as asked.
	 * @param array<int, string|null>|null                               $own   What the connection says of itself.
	 */
	private static function connection( array $lists, array &$asked, $own = array( '7', 'site' ) ): Queries {
		return new class( $lists, $asked, $own ) implements Queries {
			private $lists;
			private $asked;
			private $own;
			public function __construct( array $lists, array &$asked, $own ) {
				$this->lists = $lists;
				$this->asked = &$asked;
				$this->own   = $own;
			}
			public function run( string $sql ): int {
				throw new \LogicException( 'Nothing is run, and nothing killed: ' . $sql );
			}
			public function rows( string $sql, array $params = array() ): array {
				$this->asked[] = $sql;
				if ( 'SELECT CONNECTION_ID(), DATABASE()' === $sql ) {
					return null === $this->own ? array() : array( $this->own );
				}
				if ( 'SHOW FULL PROCESSLIST' !== $sql ) {
					throw new \LogicException( 'Not asked for: ' . $sql );
				}
				$list = count( $this->lists ) > 1 ? array_shift( $this->lists ) : $this->lists[0];
				if ( $list instanceof \Throwable ) {
					throw $list;
				}
				return $list;
			}
			public function write( string $sql, array $params ): int {
				throw new \LogicException( 'Nothing is written: ' . $sql );
			}
		};
	}

	/**
	 * A row of the process list: Id, User, Host, db, Command, Time, State, Info (and MariaDB's Progress).
	 *
	 * @param string      $id   Id.
	 * @param string|null $db   Database.
	 * @param string|null $info Statement.
	 * @return array<int, string|null>
	 */
	private static function row( string $id, $db, $info ): array {
		return array( $id, 'wp', 'localhost:1', $db, null === $info ? 'Sleep' : 'Query', '3', '', $info, '0.000' );
	}

	/**
	 * @dataProvider rows
	 *
	 * @param array<int, string|null> $row     A row of the process list.
	 * @param bool                    $running Whether it is a RENAME to wait for.
	 */
	public function test_it_takes_for_one_a_rename_of_another_connection_in_this_database( array $row, bool $running ): void {
		$asked = array();
		$list  = array( self::row( '7', 'site', 'SHOW FULL PROCESSLIST' ), $row, self::row( '8', 'site', null ) );
		$this->assertSame( $running ? array( (int) $row[0] ) : array(), EarlierRename::running( self::connection( array( $list ), $asked ) ) );
		$this->assertSame( array( 'SELECT CONNECTION_ID(), DATABASE()', 'SHOW FULL PROCESSLIST' ), $asked );
	}

	/**
	 * @return array<string, array{0: array<int, string|null>, 1: bool}>
	 */
	public static function rows(): array {
		return array(
			'a rename'                           => array( self::row( '9', 'site', 'RENAME TABLE `wp_options` TO `wcpold_options`' ), true ),
			'in lower case, after a line break'  => array( self::row( '9', 'site', "\n  rename   table a to b" ), true ),
			'RENAME TABLES'                      => array( self::row( '9', 'site', 'RENAME TABLES a TO b' ), true ),
			'with no database of its own'        => array( self::row( '9', null, 'RENAME TABLE site.a TO site.b' ), true ),
			'one whose text is not valid UTF-8'  => array( self::row( '9', 'site', "RENAME TABLE `a\xff` TO b" ), true ),
			'in another database'                => array( self::row( '9', 'other', 'RENAME TABLE a TO b' ), false ),
			'this connection itself'             => array( self::row( '7', 'site', 'RENAME TABLE a TO b' ), false ),
			'at no statement'                    => array( self::row( '9', 'site', null ), false ),
			'another statement'                  => array( self::row( '9', 'site', 'SELECT 1 /* RENAME TABLE a TO b */' ), false ),
			'a statement that only starts so'    => array( self::row( '9', 'site', 'RENAME TABLESPACE a TO b' ), false ),
			'RENAME USER'                        => array( self::row( '9', 'site', 'RENAME USER a TO b' ), false ),
			'ALTER TABLE'                        => array( self::row( '9', 'site', 'ALTER TABLE a RENAME TO b' ), false ),
			'a row without the statement column' => array( array( '9', 'wp', 'localhost:1', 'site' ), false ),
		);
	}

	/**
	 * With no database selected on this connection, a RENAME in any database is one to wait for.
	 */
	public function test_without_a_database_of_its_own_every_rename_is_one(): void {
		$asked = array();
		$list  = array( self::row( '9', 'other', 'RENAME TABLE a TO b' ), self::row( '10', 'site', 'RENAME TABLE a TO b' ) );
		$this->assertSame( array( 9, 10 ), EarlierRename::running( self::connection( array( $list ), $asked, array( '7', null ) ) ) );
		$this->assertSame( array( 10 ), EarlierRename::running( self::connection( array( $list ), $asked ) ), 'the control: with one, only its own' );
	}

	/**
	 * A connection that does not say which one it is cannot tell its own statement from another's: nothing is judged.
	 *
	 * @dataProvider selves
	 *
	 * @param array<int, string|null>|null $own What the connection says of itself.
	 */
	public function test_a_connection_that_does_not_say_which_it_is_judges_nothing( $own ): void {
		$asked = array();
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'did not say which one it is' );
		EarlierRename::running( self::connection( array( array() ), $asked, $own ) );
	}

	/**
	 * @return array<string, array{0: array<int, string|null>|null}>
	 */
	public static function selves(): array {
		return array(
			'no row'       => array( null ),
			'null'         => array( array( null, 'site' ) ),
			'not a number' => array( array( 'seven', 'site' ) ),
			'empty'        => array( array( '', 'site' ) ),
		);
	}

	public function test_the_wait_returns_at_once_when_nothing_is_renaming_and_once_it_has_ended(): void {
		$slept = array();
		$sleep = static function ( int $seconds ) use ( &$slept ): void {
			$slept[] = $seconds;
		};
		$asked = array();
		EarlierRename::wait_out( self::connection( array( array( self::row( '8', 'site', 'SELECT 1' ) ) ), $asked ), $sleep );
		$this->assertSame( array(), $slept );
		$this->assertCount( 2, $asked, 'one look' );

		$rename = array( self::row( '9', 'site', 'RENAME TABLE a TO b' ) );
		$asked  = array();
		EarlierRename::wait_out( self::connection( array( $rename, $rename, array() ), $asked ), $sleep );
		$this->assertSame( array_slice( EarlierRename::WAITS, 0, 2 ), $slept, 'it waited while the statement was there, and no longer' );
		$this->assertCount( 6, $asked, 'three looks' );
	}

	public function test_the_wait_gives_up_after_its_waits_and_names_the_connection(): void {
		$slept  = array();
		$sleep  = static function ( int $seconds ) use ( &$slept ): void {
			$slept[] = $seconds;
		};
		$asked  = array();
		$rename = array( self::row( '9', 'site', 'RENAME TABLE a TO b' ), self::row( '12', 'site', 'RENAME TABLE c TO d' ) );
		try {
			EarlierRename::wait_out( self::connection( array( $rename ), $asked ), $sleep );
			$this->fail( 'the wait returned' );
		} catch ( TransientFailure $e ) {
			$this->assertSame( 'A statement sent earlier is still renaming tables on the database server (connection 9, 12). The restore goes on once it has ended.', $e->getMessage() );
		}
		$this->assertSame( EarlierRename::WAITS, $slept );
		$this->assertLessThanOrEqual( 5, array_sum( EarlierRename::WAITS ), 'within a run made without WordPress' );

		// One that ends during the last wait is not given up on.
		$slept = array();
		$lists = array_merge( array_fill( 0, count( EarlierRename::WAITS ), $rename ), array( array() ) );
		EarlierRename::wait_out( self::connection( $lists, $asked ), $sleep );
		$this->assertSame( EarlierRename::WAITS, $slept );
	}

	public function test_a_process_list_that_cannot_be_read_is_not_taken_for_an_empty_one(): void {
		$asked = array();
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'the list is not to be had' );
		EarlierRename::wait_out(
			self::connection( array( new \RuntimeException( 'the list is not to be had' ) ), $asked ),
			static function (): void {
			}
		);
	}
}
