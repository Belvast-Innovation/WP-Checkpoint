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
 * run still holds the job there, the job fails (NotReadBack) with what was seen and what most likely causes it, and
 * nothing is made or changed. Not read in that time is no proof that the data is another: the failure is one the
 * person can retry (never a final one), and a retry comes back to the same place and proves it again. A read that
 * fails for another reason than the table not being there proves nothing either way: a TransientFailure, tried again.
 *
 * Proved before anything is made (RestorePlatformStep), and by every entry that changes the site from a state it
 * can stay in, right before its first change (SwapStep: a swap or a redo in the tick that enters the site, before the
 * write that records it as entered; an undo where it starts; an undo answered after the restored site was let out; a
 * put-back answered after a carry failed; wp wpcheckpoint job put-back of a committed swap proves it its own way
 * before it claims the job, PutBack::read_back()). Where a swap starts and in every tick of a redo before it enters it
 * is proved too, earlier: that stops them before their own checks' work, and is not the proof that counts when the
 * entering tick is a later one. Not by the ticks after the site is entered, and never by a rollback of a swap half
 * made: a failure there would leave the site half swapped and held, which is worse than going on over the connection
 * the swap was made on. The entries and which of the two each is are a table (tests/unit/Jobs/SiteEntriesTest.php).
 *
 * On a host that took usleep() away the reads are made without the waits: a read a moment late is then not waited
 * for, and the seconds the failure names were not waited.
 *
 * What it does not find: a drop-in that sends some tables elsewhere and the jobs table not; and settings in
 * wp-config.php that name a writable replica of the database the drop-in writes to (the token arrives there by
 * replication). The way back (the restore's connection writes, $wpdb confirms with a write) would find the second and
 * is not made. A put-back's own proof (PutBack::read_back()) finds less still: it compares the job's row as it is,
 * which a stale copy of the database holds the same.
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
	 * What an undo's failure says more (%d: the job): the other way out, and what the site is after it.
	 */
	const CANCEL_UNDO = 'To keep the restored site instead, cancel the undo: wp wpcheckpoint job cancel %d (the restore is then completed again, with the restored site in place).';

	/**
	 * What a redo's failure says more (%d: the job).
	 */
	const CANCEL_REDO = 'To give the redo up instead, cancel it: wp wpcheckpoint job cancel %d (the restore then stays undone, with the site as the undo left it).';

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
	 * @param string                                       $more    What the failure says after REFUSAL (another way out
	 *                                                              where there is one: CANCEL_UNDO, CANCEL_REDO), or ''.
	 * @return void
	 * @throws NotReadBack When the token is not read and the run still holds the job (a failure that can be retried).
	 * @throws TransientFailure When the read fails for another reason than the table not being there.
	 * @throws LockLost From $confirm, unchanged: the run lost the job, which says nothing of the connections.
	 */
	public static function prove( Queries $db, array $fence, callable $confirm, $pause = null, string $more = '' ): void {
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
		throw new NotReadBack( self::REFUSAL . ( '' === $more ? '' : ' ' . $more ) );
	}
}
