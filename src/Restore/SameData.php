<?php
/**
 * Whether the restore's own connection reads what WordPress writes.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Restore;

use WPCheckpoint\Jobs\LockLost;
use WPCheckpoint\Jobs\TransientFailure;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fixed job errors; the presenter cleans them.

/**
 * A restore in WordPress uses two connections: the job row is written through $wpdb (which a database drop-in,
 * wp-content/db.php, may send anywhere), and the tables are made, filled and renamed over a connection of the
 * restore's own, made with wp-config.php's settings. prove() is the one deliberate check that the two reach the same
 * data: the run's lock token, random and written through $wpdb when the run took the job, is read over the restore's
 * connection. Read: the same data, as far as this tells (below). Not read, READS times with WAITS_MS between them
 * (a cluster may give a read just after a write a moment late): the lease is confirmed through $wpdb, and when the
 * run still holds the job there, the job fails (NotSameData) with what was seen and what most likely causes it, and
 * nothing is made or changed. Not read in that time is no proof that the data is another: the failure is one the
 * person can retry (never a final one), and a retry comes back to the same place and proves it again. A read that
 * fails for another reason than the table not being there proves nothing either way: a TransientFailure, tried again.
 *
 * Proved before anything is made (RestorePlatformStep), where a swap starts, and where an undo and a redo start
 * (SwapStep); not again by the later ticks of the same swap.
 *
 * What it does not find: a drop-in that sends some tables elsewhere and the jobs table not; and settings in
 * wp-config.php that name a writable replica of the database the drop-in writes to (the token arrives there by
 * replication). The way back (the restore's connection writes, $wpdb confirms with a write) would find the second and
 * is not made.
 *
 * Pure PHP.
 */
final class SameData {

	/**
	 * Milliseconds waited before the second, third, fourth and fifth read: one bounded unit, within a step's smallest
	 * time budget (Thresholds::BUDGET_MIN_SECONDS).
	 */
	const WAITS_MS = array( 200, 500, 1000, 2000 );

	/**
	 * How often the token is read at most.
	 */
	const READS = 5;

	/**
	 * The server's error number of a table that does not exist.
	 */
	const NO_SUCH_TABLE = 1146;

	/**
	 * What the job says when the token was not read: what was seen (the seconds are those of WAITS_MS, rounded up),
	 * the likely causes, what to do. It does not say that the database is another one: that was not seen.
	 */
	const REFUSAL = 'The restore\'s own database connection (made with the settings of wp-config.php) did not read within 4 seconds what WordPress had just written for this job. The most likely causes: a database drop-in (wp-content/db.php) sends WordPress to another database than the one wp-config.php names, or the database\'s replication was behind. Nothing was changed by this step. Retry: if replication was behind, it goes on. If it stops here every time, the drop-in is the likely cause, and this cannot run on the site while WordPress is sent to another database.';

	/**
	 * Prove it, or throw.
	 *
	 * @param Queries                                      $db      The restore's own connection.
	 * @param array{table: string, id: int, token: string} $fence   The job row and the run's token (JobContext::fence()).
	 * @param callable                                     $confirm function(): void, throws LockLost when the run does not
	 *                                                              hold the job any more, asked through $wpdb
	 *                                                              (JobContext::confirm_lease()).
	 * @param callable|null                                $pause   function( int $milliseconds ): void in place of usleep()
	 *                                                              (tests).
	 * @return void
	 * @throws NotSameData When the token is not read and the run still holds the job (a failure that can be retried).
	 * @throws TransientFailure When the read fails for another reason than the table not being there.
	 * @throws LockLost From $confirm, unchanged: the run lost the job, which says nothing of the connections.
	 */
	public static function prove( Queries $db, array $fence, callable $confirm, $pause = null ): void {
		for ( $read = 1; $read <= self::READS; $read++ ) {
			if ( $read > 1 ) {
				$wait = self::WAITS_MS[ $read - 2 ];
				if ( is_callable( $pause ) ) {
					call_user_func( $pause, $wait );
				} elseif ( function_exists( 'usleep' ) ) {
					usleep( $wait * 1000 ); // A host that took usleep() away reads again without the wait.
				}
			}
			try {
				if ( JobFence::holds( $db, (string) $fence['table'], (int) $fence['id'], (string) $fence['token'] ) ) {
					return;
				}
			} catch ( StatementFailed $e ) {
				if ( self::NO_SUCH_TABLE !== (int) $e->getCode() ) {
					throw new TransientFailure( 'Whether the restore\'s connection reads what WordPress writes could not be checked (the job row could not be read over it); the restore is tried again.' );
				}
			}
		}
		// Not read. A run that lost the job meanwhile would not be read either: asked where WordPress writes.
		call_user_func( $confirm );
		throw new NotSameData( self::REFUSAL );
	}
}
