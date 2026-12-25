<?php
/**
 * A RENAME TABLE that another connection is still at.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Restore;

use WPCheckpoint\Jobs\TransientFailure;

defined( 'ABSPATH' ) || exit;

/**
 * A listing of the tables says what is there only while no RENAME TABLE is at work on them. A connection that was
 * lost while its statement ran (a read that timed out, a process that was killed) leaves the statement to the
 * server, which may go on with it: until it ends, a new connection sees the tables as they were before it, and what
 * is decided from that listing is undone if the statement then renames. Observed on every supported server
 * (tests/Fixtures/Restore/earlier-rename.php): MySQL keeps a statement that waits for a lock and renames once the
 * lock is free; MariaDB ends one that waits for a lock, without renaming, within about two seconds of its client
 * going away. Both are seen in the process list until they end.
 *
 * So before the swap lists its tables, it asks the server which connections are at a RENAME TABLE (the process list:
 * a user sees its own connections without any privilege, and the lost connection was made with the same settings)
 * and waits for them to end. A statement of another database is not waited for; one whose database or text cannot
 * be read is. Nothing is killed: the statement ends on its own (its lock wait is bounded, SwapStep::LOCK_WAIT), and
 * what it did is then in the listing.
 */
final class EarlierRename {

	/**
	 * Seconds waited between looks, before it is left to a later run.
	 */
	const WAITS = array( 1, 2, 2 );

	/**
	 * The other connections that are at a RENAME TABLE in this connection's database.
	 *
	 * @param Queries $db Connection.
	 * @return int[] Their ids.
	 * @throws \RuntimeException When the connection does not say which one it is, and what it throws when it cannot be read.
	 */
	public static function running( Queries $db ): array {
		$own = $db->rows( 'SELECT CONNECTION_ID(), DATABASE()' );
		if ( ! isset( $own[0][0] ) || 1 !== preg_match( '/\A[0-9]+\z/', (string) $own[0][0] ) ) {
			throw new \RuntimeException( 'The database connection did not say which one it is.' );
		}
		$id       = (string) $own[0][0];
		$database = isset( $own[0][1] ) ? (string) $own[0][1] : null;
		$out      = array();
		// Id, User, Host, db, Command, Time, State, Info on every supported server (more columns after them on some).
		foreach ( $db->rows( 'SHOW FULL PROCESSLIST' ) as $row ) {
			if ( ! isset( $row[0] ) || (string) $row[0] === $id || ! isset( $row[7] ) ) {
				continue; // This connection, or one that is at no statement.
			}
			if ( 0 === preg_match( '/\A\s*RENAME\s+TABLES?\s/i', (string) $row[7] ) ) {
				continue; // A text that cannot be judged (the match failed) is taken for one.
			}
			if ( null !== $database && isset( $row[3] ) && (string) $row[3] !== $database ) {
				continue; // In another database: not these tables.
			}
			$out[] = (int) $row[0];
		}
		return $out;
	}

	/**
	 * Return once no other connection is at a RENAME TABLE in this database.
	 *
	 * @param Queries  $db    Connection.
	 * @param callable $sleep function( int $seconds ): void.
	 * @return void
	 * @throws TransientFailure When one still is after the waits: nothing is to be decided from a listing now.
	 * @throws \RuntimeException What the connection throws when the process list cannot be read (running()).
	 */
	public static function wait_out( Queries $db, callable $sleep ): void {
		$ids = self::running( $db );
		foreach ( self::WAITS as $seconds ) {
			if ( array() === $ids ) {
				return;
			}
			call_user_func( $sleep, $seconds );
			$ids = self::running( $db );
		}
		if ( array() !== $ids ) {
			throw new TransientFailure( sprintf( 'A statement sent earlier is still renaming tables on the database server (connection %s). The restore goes on once it has ended.', implode( ', ', $ids ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message; integers.
		}
	}
}
