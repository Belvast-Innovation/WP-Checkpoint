<?php
/**
 * Removes plugin data when the plugin is deleted.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Support;

use WPCheckpoint\Jobs\FenceLost;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Jobs\LockFile;
use WPCheckpoint\Jobs\Residue;
use WPCheckpoint\Restore\Maintenance;
use WPCheckpoint\Jobs\UninstallFence;

defined( 'ABSPATH' ) || exit;

/**
 * Called from uninstall.php after the plugin has been deactivated.
 *
 * Backups are user data. They, the settings and the tables are only removed
 * when the user opted in beforehand on the Settings tab; otherwise only
 * transient state is cleared so a reinstall picks up where it left off.
 */
final class Uninstaller {

	/**
	 * What expect() leaves in wpdb's last_error until a query runs.
	 */
	const NOT_RUN = 'WP Checkpoint: the query did not run.';

	/**
	 * Option holding the user's choice (boolean, default false).
	 */
	const OPTION_DELETE_DATA = StoredNames::DELETE_DATA;

	/**
	 * Option holding the installed plugin version.
	 */
	const OPTION_VERSION = StoredNames::VERSION;

	/**
	 * Every option the plugin owns. Keep in sync when adding options.
	 *
	 * @var string[]
	 */
	const OPTIONS = array(
		self::OPTION_VERSION,
		self::OPTION_DELETE_DATA,
		Directories::OPTION,
		\WPCheckpoint\Backups\Estimate::OPTION,
		\WPCheckpoint\Backups\Estimate::RATE_OPTION,
		\WPCheckpoint\Backups\ExportResults::OPTION,
		AutoUpdateHold::OPTION,
	);

	/**
	 * User meta keys the plugin owns.
	 *
	 * @var string[]
	 */
	const USER_META = array( 'wpcheckpoint_dismissed_notices' );

	/**
	 * Whether the user asked for a full clean-up.
	 *
	 * @return bool
	 */
	public static function should_delete_data(): bool {
		return UninstallSetting::enabled();
	}

	/**
	 * What run() answers when another uninstall held the fence: nothing was removed, and one run again once that
	 * uninstall is over (or five minutes after its last heartbeat) removes what this one would have.
	 *
	 * @var string
	 */
	const TURNED_AWAY = 'turned-away';

	/**
	 * The uninstall as WordPress runs it (uninstall.php, included by uninstall_plugin() before the plugin's files are
	 * deleted). One turned away by the fence ends the request with what to do: WordPress then deletes nothing, so the
	 * plugin is still there to be deleted again, and that uninstall removes what this one left. Without this the
	 * files went and the tables, settings and storage stayed, with nothing left to remove them.
	 *
	 * Only that case. The other uninstalls that remove nothing return as before, and WordPress deletes the files:
	 * a restore that holds the site may do so for good, and ending there would keep the plugin from being deleted.
	 * Two of them could pass on a second try and are left as they were all the same (whether a job holds the site
	 * could not be read; the fence could not be closed): what they leave is said in PHP's error log only.
	 *
	 * @return void
	 * @throws \Throwable What run() throws.
	 */
	public static function from_wordpress(): void {
		if ( self::TURNED_AWAY !== self::run() ) {
			return;
		}
		wp_die(
			esc_html( self::turned_away() ),
			esc_html__( 'WP Checkpoint was not deleted', 'wp-checkpoint' ),
			array(
				'response'  => 409,
				'back_link' => true,
			)
		);
	}

	/**
	 * What an uninstall turned away by the fence says to the one who asked for it.
	 *
	 * @return string
	 */
	public static function turned_away(): string {
		return __( 'WP Checkpoint was not deleted, and its backups, tables and settings were left as they are: another uninstall of it is under way (on this site or on one that shares its database), or one stopped less than five minutes ago. Try again in five minutes.', 'wp-checkpoint' );
	}

	/**
	 * Run the uninstall routine.
	 *
	 * @return string TURNED_AWAY when another uninstall held the fence and nothing was removed; '' otherwise.
	 * @throws \Throwable What a step that removes something threw, once a fence this uninstall closed is open again.
	 */
	public static function run(): string {
		self::clear_transient_state();
		self::at( 'check' );
		$held = self::holding();
		if ( ! self::clear( $held ) ) {
			// A restore holds the site changed (its swap under way, or the site as it was kept for an undo), or was
			// abandoned, or an undo keeps the restored site it replaced: no job is cancelled, and its staging roots, old
			// tables, job row and storage stay, whatever the user chose; the reason is logged. A count that cannot be
			// read keeps them too.
			error_log( self::held_back( $held ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- uninstall has no screen to say it on.
			return '';
		}
		// The fence first (UninstallFence): from here no swap enters the site. Its close waits for one entering now,
		// and the read after it sees that one; a schema older than the fence has no swap that could use it. A fence
		// left closed by an uninstall that did not finish is opened first, so that one closed now is a live uninstall's.
		if ( ! UninstallFence::upgrade() && ! UninstallFence::absent() ) {
			// The table is there without the columns of schema version 13 (the database refused to add them, or they
			// cannot be read): it cannot be closed with an owner.
			error_log( 'WP Checkpoint was uninstalled, but its uninstall fence table lacks columns this version adds and the database did not let them be added (or they could not be read); nothing was removed. Make sure the database user may alter WP Checkpoint\'s tables, then uninstall it again.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- uninstall has no screen to say it on.
			return '';
		}
		UninstallFence::heal();
		$run   = bin2hex( random_bytes( 16 ) ); // This uninstall's own mark on the fence (closed_by).
		$fence = UninstallFence::close( $run );
		self::at( 'closed:' . $fence );
		if ( UninstallFence::FAILED === $fence ) {
			error_log( 'WP Checkpoint was uninstalled, but the fence that keeps a restore from starting to change the site meanwhile could not be closed; nothing was removed. Reinstall WP Checkpoint and uninstall it again.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- uninstall has no screen to say it on.
			return '';
		}
		if ( UninstallFence::HELD === $fence ) {
			// Another uninstall, on a site sharing this database, holds the fence and opens it when it is done: what
			// this one removed after that would have nothing but the reads in between. The caller is told, so that
			// the one WordPress runs can keep the plugin there to be uninstalled again (from_wordpress()).
			error_log( 'WP Checkpoint was to be uninstalled while it was being uninstalled on a site that shares this database (or such an uninstall stopped less than five minutes ago); nothing was removed. Uninstall it again once that is over.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- uninstall has no screen to say it on.
			return self::TURNED_AWAY;
		}
		// Beaten and opened again only by the uninstall that closed it ('': no fence, a schema older than it).
		$by = UninstallFence::DONE === $fence ? $run : '';
		try {
			self::remove( $by );
		} catch ( \Throwable $e ) {
			// Whatever failed, a fence this uninstall closed does not stay closed (restores on a site sharing this
			// database would be refused until it is healed); a process killed outright leaves that to heal().
			if ( '' !== $by ) {
				UninstallFence::open( $by );
			}
			throw $e;
		}
		return '';
	}

	/**
	 * The steps that remove something, each right after a read of whether a job holds the site: after the fence's
	 * close, and as a second line for a swap of an older version on a database this site shares (it does not know
	 * the fence).
	 *
	 * @param string $by This uninstall's run, when it closed the fence (it beats it before each step, and opens it again
	 *                   when it stops or keeps the data); '' for none.
	 * @return void
	 */
	private static function remove( string $by ): void {
		$removed = array();
		if ( self::held_meanwhile( $by, $removed ) ) {
			return;
		}
		self::at( 'unit:cancel' );
		if ( null === self::cancel_jobs() ) {
			// Which jobs changed the site cannot be read: none was cancelled, and nothing is removed.
			if ( '' !== $by ) {
				UninstallFence::open( $by );
			}
			error_log( self::held_back( null, $removed ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- uninstall has no screen to say it on.
			return;
		}
		$removed[] = 'cancelled the jobs that had not changed the site';
		if ( self::held_meanwhile( $by, $removed ) ) {
			return;
		}
		self::at( 'unit:staging' );
		try {
			self::delete_site_residue( self::beating( $by ) ); // Without a bound, as the storage step below.
		} catch ( FenceLost $e ) {
			self::lost( $by, array_merge( $removed, array( 'begun to remove its staging next to the site' ) ) );
			return;
		}
		$removed[] = 'removed its staging next to the site';

		if ( ! self::should_delete_data() ) {
			if ( '' !== $by ) {
				UninstallFence::open( $by ); // The plugin's files go next; a site sharing this database still restores.
			}
			return;
		}

		if ( self::held_meanwhile( $by, $removed ) ) {
			return;
		}
		self::at( 'unit:storage' );
		try {
			// A step without a bound: it beats while it deletes, and stops before the next deletion once the fence is
			// no longer its own.
			self::delete_storage( self::beating( $by ) );
		} catch ( FenceLost $e ) {
			self::lost( $by, array_merge( $removed, array( 'begun to remove its storage directory' ) ) );
			return;
		}
		$removed[] = 'removed its storage directory';
		if ( self::held_meanwhile( $by, $removed ) ) {
			return;
		}
		self::at( 'unit:temporary' );
		Schema::drop_temporary();
		$removed[] = 'dropped its temporary tables';
		if ( self::held_meanwhile( $by, $removed ) ) {
			return;
		}
		self::at( 'unit:tables' );
		Schema::drop_tables();
		self::delete_options();
		self::delete_user_meta();
	}

	/**
	 * The confirmation delete_site_residue() and delete_storage() call before each deletion (Deleter): a heartbeat once
	 * BEAT_SECONDS have passed since the last, FenceLost when the fence is no longer this uninstall's. Null without a
	 * fence.
	 *
	 * @param string $by This uninstall's run ('' for none).
	 * @return callable|null
	 */
	private static function beating( string $by ) {
		if ( '' === $by ) {
			return null;
		}
		$last = hrtime( true ); // The beat right before this step; a monotonic clock, which a change of the time does not move.
		return static function () use ( $by, &$last ): void {
			$now = hrtime( true );
			if ( $now - $last >= ( self::$beat_seconds ?? UninstallFence::BEAT_SECONDS ) * 1000000000 ) {
				self::at( 'beat' );
				if ( ! UninstallFence::beat( $by ) ) {
					throw new FenceLost( 'The uninstall fence is no longer this uninstall\'s.' );
				}
				$last = $now;
			}
			self::at( 'delete' );
		};
	}

	/**
	 * How often the staging and storage deletions beat, in seconds, in tests (null: UninstallFence::BEAT_SECONDS).
	 *
	 * @var int|null
	 */
	private static $beat_seconds = null; // @phpstan-ignore property.unusedType (set by tests only, through reflection)

	/**
	 * The uninstall stops: its heartbeat did not find the fence its own. The fence is opened again if it still is (the
	 * heartbeat failed on the database, not on the row: restores on a site sharing the database are not refused until
	 * it is healed), never when another uninstall closed it since; the reason is logged.
	 *
	 * @param string   $by      This uninstall's run.
	 * @param string[] $removed What it had done, in order.
	 * @return void
	 */
	private static function lost( string $by, array $removed ): void {
		UninstallFence::open( $by );
		error_log( self::fence_lost( $removed ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- uninstall has no screen to say it on.
	}

	/**
	 * Why the uninstall stopped when the fence it closed was no longer its own, or that could not be confirmed, and
	 * what it had done.
	 *
	 * @param string[] $removed What it had done, in order.
	 * @return string
	 */
	public static function fence_lost( array $removed ): string {
		$why = 'the fence it had closed could not be confirmed to be still its own (it was opened after more than five minutes without a heartbeat, or by hand, or closed by another uninstall, or the database refused the heartbeat)';
		if ( array() === $removed ) {
			return sprintf( 'WP Checkpoint was being uninstalled when %s, before it had removed anything; nothing was removed. Reinstall WP Checkpoint and uninstall it again.', $why );
		}
		return sprintf( 'WP Checkpoint was being uninstalled when %1$s, after it had %2$s; it stopped there and left %3$s in place. Reinstall WP Checkpoint and uninstall it again.', $why, implode( ', ', $removed ), implode( ', ', self::left( $removed ) ) );
	}

	/**
	 * A test seam: function( string $point ), called before each read of whether a job holds the site ("check"),
	 * after the fence's close ("closed:" and what close() found), and before each step that removes something
	 * ("unit:" and its name), before each heartbeat ("beat"), and before each deletion of the staging or the storage
	 * directory ("delete"). Null outside tests.
	 *
	 * @var callable|null
	 */
	private static $at = null; // @phpstan-ignore property.unusedType (set by tests only, through reflection)

	/**
	 * Call the test seam.
	 *
	 * @param string $point Where run() is.
	 * @return void
	 */
	private static function at( string $point ): void {
		if ( null !== self::$at ) {
			call_user_func( self::$at, $point );
		}
	}

	/**
	 * Whether the uninstall stops before its next step: a job holds the site changed now, or that cannot be read
	 * (holding()), and then the fence is opened again (when this uninstall closed it); or, after that read, the
	 * heartbeat finds the fence no longer this uninstall's (UninstallFence::beat(): opened, healed as stale, or closed
	 * by another), and a swap may have entered since. The reason is logged, with what was already done.
	 *
	 * The beat comes after the read: a swap that entered after the read did so through a fence opened before it,
	 * which the beat finds; and the beat makes closed_at now, so the fence is not healed before the step ends, as long as
	 * the step goes no longer than UninstallFence::STALE_SECONDS without a beat (the deletions beat as they go; the
	 * others are a few statements, or bounded).
	 *
	 * @phpstan-impure It reads the database each time.
	 * @param string   $by      This uninstall's run, when it closed the fence; '' for none.
	 * @param string[] $removed What was done so far, in order.
	 * @return bool
	 */
	private static function held_meanwhile( string $by, array $removed ): bool {
		self::at( 'check' );
		$held = self::holding();
		if ( self::clear( $held ) ) {
			if ( '' === $by ) {
				return false;
			}
			self::at( 'beat' );
			if ( UninstallFence::beat( $by ) ) {
				return false;
			}
			self::lost( $by, $removed );
			return true;
		}
		if ( '' !== $by ) {
			UninstallFence::open( $by );
		}
		error_log( self::held_back( $held, $removed ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- uninstall has no screen to say it on.
		return true;
	}

	/**
	 * Whether nothing in holding() keeps the uninstall from going on: it could be read, no job holds the site changed,
	 * and no undo keeps the restored site it replaced.
	 *
	 * @param array{all: int, abandoned: int, kept: int[], undo: array<int, array{id: int, until: int, how: string}>}|null $held holding().
	 * @return bool
	 */
	private static function clear( $held ): bool {
		return null !== $held && 0 === $held['all'] && array() === $held['undo'];
	}

	/**
	 * How many jobs hold the site changed (Job::$site_state), or null when that cannot be read (holding()).
	 *
	 * @return int|null
	 */
	public static function jobs_holding_the_site() {
		$held = self::holding();
		return null === $held ? null : $held['all'];
	}

	/**
	 * Why the uninstall stopped (logged: uninstall has no screen), from holding(), and what it had done before it
	 * found that (nothing, when it found it at the start): only what was left is said to be left.
	 *
	 * @param array{all: int, abandoned: int, kept?: int[], undo?: array<int, array{id: int, until: int, how: string}>}|null $held    holding().
	 * @param string[]                                                                                                       $removed What it had done, in order (run()).
	 * @return string
	 */
	public static function held_back( $held, array $removed = array() ): string {
		$then = 'Reinstall WP Checkpoint to finish or undo the restore.';
		$so   = 'so the site can still be put back';
		if ( null !== $held && 0 === $held['all'] && array() !== ( $held['undo'] ?? array() ) ) {
			// Only undos keep it: the restored site each replaced is site data (what visitors wrote on it while it was
			// live), kept for WORK_RETENTION_SECONDS after the undo ended; deleting it is the cleanup's, after that.
			$why  = implode( '; ', array_map( array( self::class, 'undo_kept' ), $held['undo'] ) );
			$so   = 'so what visitors wrote on the restored site is not deleted';
			$then = 'To remove everything, reinstall WP Checkpoint and uninstall it again once that time has passed: WP Checkpoint\'s cleanup removes the restored site then.';
		} elseif ( null === $held ) {
			$why = 'it could not tell whether a restore holds the site changed';
		} elseif ( $held['abandoned'] > 0 ) {
			$why  = sprintf( 'a restore was abandoned (%d of the %d that hold a site changed): an abandoned restore keeps its tables, which the site it was started on may need to be put back if this database is shared with it', $held['abandoned'], $held['all'] );
			$then = 'They stay until the site the restore was started on takes it over; nothing cleans an abandoned restore up yet.';
		} else {
			$why = 'a restore holds the site changed';
			if ( array() !== ( $held['kept'] ?? array() ) ) {
				$then = sprintf( 'Reinstall WP Checkpoint, then finish the restore with: wp wpcheckpoint job run %s (its restored site was kept; only its last steps are left).', implode( ', then wp wpcheckpoint job run ', array_map( 'intval', $held['kept'] ) ) );
			}
		}
		if ( array() === $removed ) {
			return sprintf( 'WP Checkpoint was uninstalled while %1$s; its staging next to the site, its tables and its storage directory were left in place %2$s. %3$s', $why, $so, $then );
		}
		/* The uninstall found it only after it had begun: what it had done, and what it left. */
		return sprintf( 'WP Checkpoint was being uninstalled when %1$s, after it had %2$s; it stopped there and left %3$s in place. %4$s', $why, implode( ', ', $removed ), implode( ', ', self::left( $removed ) ), $then );
	}

	/**
	 * Why one undo keeps the uninstall from going on (held_back()), with the time its restored site is kept until.
	 *
	 * @param array{id: int, until: int, how: string} $undo An entry of holding()'s "undo".
	 * @return string
	 */
	private static function undo_kept( array $undo ): string {
		$until = $undo['until'] > 0 ? gmdate( 'Y-m-d H:i', $undo['until'] ) . ' UTC' : ( 'kept' === $undo['how'] ? '7 days after the put-back ends' : '7 days after the undo ends' );
		switch ( $undo['how'] ) {
			case 'undone':
				$what = sprintf( 'restore job %d was undone', $undo['id'] );
				break;
			case 'failed':
				$what = sprintf( 'an undo of restore job %d stopped with an error after it put the site back', $undo['id'] );
				break;
			case 'unknown':
				$what = sprintf( 'restore job %d may be an undo that put the site back (its position cannot be read)', $undo['id'] );
				break;
			case 'redoing':
				$what = sprintf( 'restore job %d was undone and is being swapped back in (wp wpcheckpoint job redo), or asks how to go on', $undo['id'] );
				break;
			case 'kept':
				$what = sprintf( 'restore job %d was put back, or is being put back, after its position could not be read, so it may have been a redo of an undone restore', $undo['id'] );
				break;
			default:
				$what = sprintf( 'an undo of restore job %d put the site back and has not ended', $undo['id'] );
		}
		$said = sprintf( '%1$s, and the restored site it replaced, with what visitors wrote on it while it was live, is kept until %2$s', $what, $until );
		if ( 'unknown' === $undo['how'] ) {
			// No time to wait for: what it is has to be looked at.
			return $said . sprintf( ' (after a reinstall, wp wpcheckpoint job status %d shows what it is)', $undo['id'] );
		}
		if ( 0 === $undo['until'] ) {
			// Nothing moves it on while WP Checkpoint is not active.
			return $said . sprintf( ' (it goes on only when it runs: after a reinstall, wp wpcheckpoint job run %d)', $undo['id'] );
		}
		return $said;
	}

	/**
	 * What an uninstall that stopped after $removed left in place.
	 *
	 * @param string[] $removed What it had done, in order.
	 * @return string[]
	 */
	private static function left( array $removed ): array {
		$left = array();
		foreach ( array(
			'removed its staging next to the site' => 'its staging next to the site',
			'removed its storage directory'        => 'its storage directory',
			'dropped its temporary tables'         => 'its temporary tables',
		) as $done => $what ) {
			if ( ! in_array( $done, $removed, true ) ) {
				$begun  = 'begun to remove ' . $what;
				$left[] = in_array( $begun, $removed, true ) ? 'the rest of ' . $what : $what;
			}
		}
		$left[] = 'its jobs table, swap plan and uninstall fence, and its settings';
		return $left;
	}

	/**
	 * How many jobs hold the site changed (Job::$site_state), and how many of them were abandoned; null when that
	 * cannot be read. A table without the column (made before it existed) holds none. Every abandoned job counts,
	 * whoever gave it up: which installation this is cannot be told here (uninstall runs without the plugin, and the
	 * stored state may have been written by another installation sharing this database), and one abandoned from
	 * elsewhere may have left this site half swapped, its staging what the site was.
	 *
	 * Undos that put the site back keep the restored site they replaced (site data: what visitors wrote on it while it
	 * was live) as long as a completed restore keeps the site it replaced: they are listed in "undo" (site state
	 * untouched, so not in "all"), each with the time it is kept until: an undone one or a failed one until its work
	 * expires (JobRepository::expire_work(), WORK_RETENTION_SECONDS after it ended), one still going on with none yet
	 * (0), a redo of one (it swaps that restored site back in, or asks how to go on) likewise, and a swap whose
	 * position cannot be read, which may be one of them, likewise; and a put-back that keeps its restored copy (its
	 * position could not be read, so it may have been a redo: SwapStep::keeps_work()): cancelled or failed, until its
	 * work expires; still going on, with no time yet.
	 *
	 * None of them appears during an uninstall but one way: they come from jobs that held the site changed, which keep
	 * the uninstall from starting, and no swap enters the site through the closed fence. The way: a failed undo past
	 * its time, its work not reclaimed yet (no cleanup ran since), is not listed; retried meanwhile (by an installation
	 * sharing this database: here WP Checkpoint is not active), it goes on with no time, and the read before the next
	 * step (held_meanwhile()) stops the uninstall, or, past the last read, its restored site was past its time anyway.
	 *
	 * @return array{all: int, abandoned: int, kept: int[], undo: array<int, array{id: int, until: int, how: string}>}|null
	 *         kept: restores whose restored site was kept, their last steps left; undo: how ("undone", "undoing",
	 *         "failed", "redoing", "unknown" or "kept").
	 */
	public static function holding() {
		global $wpdb;
		$table = $wpdb->base_prefix . Schema::JOBS_TABLE;
		// Each answer read with its error: a query that failed answers like "nothing" in wpdb, and nothing is not
		// evidence that no job holds the site.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table name from the prefix.
		self::expect();
		$there = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( self::failed() ) {
			return null;
		}
		if ( $table !== $there ) {
			return array(
				'all'       => 0,
				'abandoned' => 0,
				'kept'      => array(),
				'undo'      => array(),
			);
		}
		self::expect();
		$column = $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE 'site_state'", ARRAY_A );
		if ( self::failed() || ! is_array( $column ) ) {
			return null;
		}
		if ( array() === $column ) {
			return array(
				'all'       => 0,
				'abandoned' => 0,
				'kept'      => array(),
				'undo'      => array(),
			);
		}
		self::expect();
		$rows = $wpdb->get_results( "SELECT failure_kind, finished_at, id, status, questions_json, options_json, cursor_json FROM {$table} WHERE site_state <> 0", ARRAY_N );
		if ( self::failed() || ! is_array( $rows ) ) {
			return null;
		}
		self::expect();
		$swaps = $wpdb->get_results( $wpdb->prepare( "SELECT id, status, finished_at, cursor_json FROM {$table} WHERE site_state = 0 AND step = %s AND ((status IN (%s, %s, %s) AND work_expired_at = 0) OR status IN (%s, %s, %s))", \WPCheckpoint\Jobs\SwapStep::ID, Job::UNDONE, Job::FAILED, Job::CANCELLED, Job::QUEUED, Job::RUNNING, Job::PAUSED ), ARRAY_N );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( self::failed() || ! is_array( $swaps ) ) {
			return null;
		}
		$undo = array();
		$now  = time();
		foreach ( $swaps as $swap ) {
			$cursor = json_decode( (string) $swap[3], true );
			$keeps  = is_array( $cursor ) && \WPCheckpoint\Jobs\SwapStep::putting_back( $cursor ) && true === ( $cursor['keep_work'] ?? null );
			if ( $keeps ) {
				$how = 'kept'; // Cancelled or about to be (SwapStep::keeps_work()): its restored copy is kept as an undone one's.
			} elseif ( Job::CANCELLED === (string) $swap[1] ) {
				continue; // Cancelled: its work went at its cancel.
			} elseif ( Job::UNDONE === (string) $swap[1] ) {
				$how = 'undone';
			} elseif ( ! is_array( $cursor ) ) {
				$how = 'unknown'; // It may be an undo: kept, the safe direction.
			} elseif ( \WPCheckpoint\Jobs\SwapStep::undoing( $cursor ) ) {
				$how = Job::FAILED === (string) $swap[1] ? 'failed' : 'undoing';
			} elseif ( \WPCheckpoint\Jobs\SwapStep::redo_at( $cursor ) > 0 ) {
				$how = 'redoing'; // A redo put back, or before it changed the site: the restored copy is what it swaps in.
			} else {
				continue; // A swap rolled back: its staging is a copy of the backup, not what visitors wrote.
			}
			// Ended (undone, failed): kept until its work expires, which reclaims the restored site; going on: until 7
			// days after it ends. Past that time the uninstall goes on as for any job that ended.
			$until = in_array( (string) $swap[1], array( Job::UNDONE, Job::FAILED, Job::CANCELLED ), true ) ? (int) $swap[2] + \WPCheckpoint\Jobs\JobRepository::WORK_RETENTION_SECONDS : 0;
			if ( 0 === $until || $now < $until ) {
				$undo[] = array(
					'id'    => (int) $swap[0],
					'until' => $until,
					'how'   => $how,
				);
			}
		}
		$abandoned = 0;
		$kept      = array();
		foreach ( $rows as $row ) {
			if ( Job::REASON_ABANDONED === Job::read_failure_reason( (string) $row[0], (int) $row[1] ) ) {
				++$abandoned;
			}
			// A restore whose restored site, which could not be checked, was kept (answered, or after 7 days without
			// an answer): only its last steps are left, which WP-CLI runs. Answered as the step reads it: "keep" given
			// to the asking its cursor records (SwapStep::answered()); an answer left from an earlier asking is none,
			// the step asks again, and the job is not listed as one whose site was kept.
			$options = json_decode( (string) $row[5], true );
			$cursor  = json_decode( (string) $row[6], true );
			$answer  = \WPCheckpoint\Jobs\SwapStep::answered( is_array( $options ) ? $options : array(), is_array( $cursor ) ? $cursor : array(), \WPCheckpoint\Jobs\SwapStep::UNVERIFIED_QUESTION );
			if ( Job::PAUSED === (string) $row[3] && in_array( (string) $row[4], array( '', '[]' ), true ) && \WPCheckpoint\Jobs\RestoreJob::KEEP === $answer ) {
				$kept[] = (int) $row[2];
			}
		}
		return array(
			'all'       => count( $rows ),
			'abandoned' => $abandoned,
			'kept'      => $kept,
			'undo'      => $undo,
		);
	}

	/**
	 * Mark wpdb's error before a query: wpdb clears it only when it runs one, so a query refused before that (a
	 * query filter that returns nothing, a connection not ready) keeps the mark and reads as failed, not as
	 * "nothing".
	 *
	 * @return void
	 */
	private static function expect(): void {
		global $wpdb;
		$wpdb->last_error = self::NOT_RUN;
	}

	/**
	 * Whether the last query failed or never ran (expect()). wpdb sets its error at every query it runs, and returns
	 * "nothing" for a failure.
	 *
	 * @phpstan-impure
	 * @return bool
	 */
	private static function failed(): bool {
		global $wpdb;
		$failed = '' !== (string) $wpdb->last_error;
		if ( self::NOT_RUN === $wpdb->last_error ) {
			$wpdb->last_error = ''; // The mark is not an error of anyone else's to find.
		}
		return $failed;
	}

	/**
	 * Cancel every queued, running or paused job that has not changed the site,
	 * and remove the lock file of each it cancelled: nothing can continue once
	 * the plugin is gone, and a driver still holding a lock must stop before
	 * the directory or the table disappears. A job that changed the site
	 * meanwhile is left alone (run() reads again after this and stops); a
	 * table without the site_state column (made before it existed) has no such
	 * job. Runs whether or not data is deleted, so a reinstall does not find
	 * jobs that look alive.
	 *
	 * @return int|null Jobs cancelled; null when which jobs changed the site cannot be read (none was cancelled).
	 */
	public static function cancel_jobs() {
		global $wpdb;
		$table = $wpdb->base_prefix . Schema::JOBS_TABLE;
		self::expect();
		$there = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( self::failed() ) {
			return null; // Whether there are jobs cannot be read: none was cancelled.
		}
		if ( $table !== $there ) {
			return 0;
		}
		$state = Directories::load_state();
		$path  = is_string( $state['path'] ) ? rtrim( $state['path'], '/\\' ) : '';
		$live  = array( Job::QUEUED, Job::RUNNING, Job::PAUSED );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table name from the prefix.
		self::expect();
		$column = $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE 'site_state'", ARRAY_A );
		if ( self::failed() || ! is_array( $column ) ) {
			return null; // Which jobs changed the site cannot be told: none is cancelled, and run() stops.
		}
		$untouched = array() === $column ? '' : ' AND site_state = ' . Job::SITE_UNTOUCHED;
		$now       = time();
		$affected  = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, finished_at = %d, updated_at = %d, lock_token = '', locked_until = 0 WHERE status IN (%s, %s, %s){$untouched}", Job::CANCELLED, $now, $now, $live[0], $live[1], $live[2] ) );
		// The lock files of the jobs this cancelled (one cancelled otherwise in the same second too: it is cancelled).
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, storage_path FROM {$table} WHERE status = %s AND finished_at = %d AND updated_at = %d", Job::CANCELLED, $now, $now ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			// Only the current directory's files: another directory is another installation's.
			if ( '' !== $path && Paths::same_location( (string) $row['storage_path'], $path ) ) {
				LockFile::remove( $path, (int) $row['id'] );
			}
		}
		return false === $affected ? null : max( 0, (int) $affected );
	}

	/**
	 * Delete this installation's staging roots and probes next to the site's directories (under any of its
	 * tokens), whatever the user chose: they are a cancelled restore's working copies, not user data, and
	 * nothing reaps them once the plugin is gone. Runs after cancel_jobs(), so no run holds them any more.
	 *
	 * Only when the stored state is demonstrably this installation's (no clone detected, and the storage
	 * directory's owner marker names this installation at this ABSPATH): a copied site that never resolved its
	 * storage carries the original's tokens, and the directories may be shared. Otherwise nothing is removed.
	 * Not bounded, as delete_storage() is not: an uninstall that runs out of time is run again, and what was
	 * removed stays removed. With $confirm (the uninstall's heartbeat, beating()), it is called right before each
	 * deletion; what it throws stops the deletion before that one.
	 *
	 * @param callable|null $confirm function(): void, right before each deletion; may throw.
	 * @param string|null   $mu_dir  The must-use plugins directory (tests); the site's when null.
	 * @return array{deleted: int, failed: string[]}
	 */
	public static function delete_site_residue( $confirm = null, $mu_dir = null ): array {
		$result = array(
			'deleted' => 0,
			'failed'  => array(),
		);
		$state  = Directories::load_state();
		if ( ! empty( $state['clone_detected'] ) || '' === self::owned_storage( $state ) ) {
			return $result;
		}
		foreach ( Residue::scan_site( Residue::site_dirs( ScanRoots::site_directories() ), Directories::own_tokens( $state ) ) as $entry ) {
			if ( Residue::STAGE_DIR === $entry['kind'] && Residue::keeps_stray( $entry['path'] ) ) {
				continue; // What a swap's rollback moved out of the way is someone's data, not the plugin's.
			}
			$part               = self::delete_tree( $entry['parent'], $entry['path'], $confirm );
			$result['deleted'] += $part['deleted'];
			$result['failed']   = array_merge( $result['failed'], $part['failed'] );
		}
		// The staging of jobs another installation started and this one took over, by the names they made (only those:
		// JobRepository::reclaim_scope(); a job given up keeps its files, which are at the original site's paths).
		$taken = \WPCheckpoint\Jobs\JobRepository::taken_over( Directories::own_tokens( $state ) );
		foreach ( null === $taken ? array() : $taken as $job ) {
			if ( \WPCheckpoint\Jobs\JobRepository::RECLAIM_ALL !== \WPCheckpoint\Jobs\JobRepository::reclaim_scope( $job, Directories::own_tokens( $state ) ) ) {
				continue;
			}
			foreach ( Residue::scan_site( Residue::site_dirs( ScanRoots::site_directories() ), array( $job->storage_token ) ) as $entry ) {
				if ( $entry['id'] !== $job->id || ( Residue::STAGE_DIR === $entry['kind'] && Residue::keeps_stray( $entry['path'] ) ) ) {
					continue;
				}
				$part               = self::delete_tree( $entry['parent'], $entry['path'], $confirm );
				$result['deleted'] += $part['deleted'];
				$result['failed']   = array_merge( $result['failed'], $part['failed'] );
			}
		}
		// A swap that died before its rename left a temporary maintenance file, or a data file nothing reads; never the
		// maintenance file itself, which a swap only leaves while it holds the site (and then nothing is uninstalled),
		// nor a data file it reads.
		foreach ( Residue::scan_maintenance( Residue::maintenance_dir() ) as $entry ) {
			if ( in_array( $entry['kind'], array( Residue::MAINTENANCE_DATA, Residue::MAINTENANCE_WEB ), true ) && false !== Maintenance::code_in( Residue::maintenance_dir() ) ) {
				continue; // Read while a code of the plugin's is in .maintenance (the runtime and the visitor file by it too).
			}
			try {
				if ( Deleter::delete_maintenance_file( Residue::maintenance_dir(), basename( $entry['path'] ), $confirm ) ) {
					++$result['deleted'];
				} else {
					$result['failed'][] = $entry['path'];
				}
			} catch ( DeletionRefused $e ) {
				$result['failed'][] = $entry['path'];
			}
		}
		// The swap's must-use plugin, when a run that died left it (nothing is uninstalled while a job holds the site): by
		// its contents only; another file under its name is not the plugin's, and stays. Not while a maintenance code of
		// the plugin's or a data file naming a restore is there (Loader::needed(), the reaper's rule).
		if ( ! \WPCheckpoint\Restore\Loader::needed( Residue::maintenance_dir() ) ) {
			foreach ( Residue::scan_loader( null === $mu_dir ? (string) ( ScanRoots::site_directories()['mu-plugins'] ?? '' ) : $mu_dir ) as $entry ) {
				try {
					if ( Deleter::delete_loader_file( dirname( $entry['path'] ), basename( $entry['path'] ), \WPCheckpoint\Restore\Loader::digests(), $confirm ) ) {
						++$result['deleted'];
					} else {
						$result['failed'][] = $entry['path'];
					}
				} catch ( DeletionRefused $e ) {
					continue; // Someone else's file under the name: kept, not a failure of the uninstall.
				}
			}
		}
		return $result;
	}

	/**
	 * Delete the storage directory, but only when it demonstrably belongs to
	 * this installation.
	 *
	 * A custom directory (WPCHECKPOINT_STORAGE_DIR) is emptied of the plugin's
	 * own sub-directories and files; the directory itself is left alone.
	 * What the Deleter refuses (a custom directory that is a WordPress
	 * directory or holds one, which Directories no longer takes) is counted
	 * as failed and left in place.
	 *
	 * With $confirm (the uninstall's heartbeat, beating()), it is called right before each deletion, the directory's
	 * own included; what it throws stops the deletion before that one.
	 *
	 * @param callable|null $confirm function(): void, right before each deletion; may throw.
	 * @return array{deleted: int, failed: string[]}
	 */
	public static function delete_storage( $confirm = null ): array {
		$none  = array(
			'deleted' => 0,
			'failed'  => array(),
		);
		$state = Directories::load_state();
		$path  = self::owned_storage( $state );
		if ( '' === $path ) {
			return $none;
		}

		if ( Directories::SOURCE_CUSTOM === $state['source'] ) {
			$result = $none;
			foreach ( Directories::SUBDIRS as $sub ) {
				if ( is_dir( $path . DIRECTORY_SEPARATOR . $sub ) ) {
					$part               = self::delete_tree( $path, $path . DIRECTORY_SEPARATOR . $sub, $confirm );
					$result['deleted'] += $part['deleted'];
					$result['failed']   = array_merge( $result['failed'], $part['failed'] );
				}
			}
			foreach ( array( 'index.php', '.htaccess', OwnerMarker::FILENAME ) as $file ) {
				if ( is_file( $path . DIRECTORY_SEPARATOR . $file ) ) {
					$part               = self::delete_tree( $path, $path . DIRECTORY_SEPARATOR . $file, $confirm );
					$result['deleted'] += $part['deleted'];
					$result['failed']   = array_merge( $result['failed'], $part['failed'] );
				}
			}
			return $result;
		}

		if ( basename( $path ) !== Directories::DIR_PREFIX . $state['token'] ) {
			return $none;
		}
		// Everything else first; then what keeps requests out of the directory, and last what says the directory is this
		// installation's (owned_storage()): an uninstall that stops part of the way and is run again still finds the
		// directory its own, and what is left in it is still closed to requests.
		$last    = array( 'index.php', '.htaccess', OwnerMarker::FILENAME );
		$entries = @scandir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a directory that cannot be listed is a failure below.
		if ( false === $entries ) {
			return array(
				'deleted' => 0,
				'failed'  => array( $path ),
			);
		}
		$result = $none;
		foreach ( array_merge( array_values( array_diff( $entries, array( '.', '..' ), $last ) ), $last ) as $entry ) {
			$target = $path . DIRECTORY_SEPARATOR . $entry;
			if ( array() !== $result['failed'] && in_array( $entry, $last, true ) ) {
				break; // Something stays: so do its protection and the marker.
			}
			// Only one of the last three may be passed over as not there: any other entry was listed, and one that
			// cannot be looked at is a deletion that fails below, so that the protection and the marker stay.
			if ( in_array( $entry, $last, true ) && false === @lstat( $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- one of the last three that is not there.
				continue;
			}
			$part               = self::delete_tree( $path, $target, $confirm );
			$result['deleted'] += $part['deleted'];
			$result['failed']   = array_merge( $result['failed'], $part['failed'] );
		}
		if ( array() === $result['failed'] ) {
			if ( null !== $confirm ) {
				$confirm();
			}
			if ( @rmdir( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- failure is reported below.
				++$result['deleted'];
			} else {
				$result['failed'][] = $path;
			}
		}
		return $result;
	}

	/**
	 * Deleter::delete_tree(), with a refused path logged and counted as a failure (nothing was deleted).
	 *
	 * @param string        $base    Base.
	 * @param string        $target  Target.
	 * @param callable|null $confirm Deleter's confirmation; what it throws passes through.
	 * @return array{deleted: int, failed: string[], remaining: bool}
	 */
	private static function delete_tree( string $base, string $target, $confirm = null ): array {
		try {
			return Deleter::delete_tree( $base, $target, 0, $confirm );
		} catch ( DeletionRefused $e ) {
			error_log( 'WP Checkpoint: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- uninstall has no screen to say it on.
			return array(
				'deleted'   => 0,
				'failed'    => array( $target ),
				'remaining' => false,
			);
		}
	}

	/**
	 * The stored storage directory, when it demonstrably belongs to this installation: a real directory (not a
	 * link) whose owner marker names this installation at this ABSPATH. '' otherwise.
	 *
	 * @param array<string, mixed> $state Stored state (Directories::load_state()).
	 * @return string
	 */
	private static function owned_storage( array $state ): string {
		$path = is_string( $state['path'] ) ? rtrim( $state['path'], '/\\' ) : '';
		if ( '' === $path || ! is_dir( $path ) || Deleter::is_reparse( $path ) ) {
			return '';
		}
		$marker = $path . DIRECTORY_SEPARATOR . OwnerMarker::FILENAME;
		if ( ! @is_file( $marker ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would name the path.
			return '';
		}
		$contents = @file_get_contents( $marker ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- as above; a tiny local file.
		return is_string( $contents ) && OwnerMarker::matches( $contents, (string) $state['install_id'], ABSPATH ) ? $path : '';
	}

	/**
	 * Delete the plugin's user meta for every user.
	 *
	 * @return void
	 */
	public static function delete_user_meta(): void {
		foreach ( self::USER_META as $key ) {
			delete_metadata( 'user', 0, $key, '', true );
		}
	}

	/**
	 * Remove state that has no value after deletion, whatever the user chose.
	 *
	 * @return void
	 */
	public static function clear_transient_state(): void {
		\WPCheckpoint\Jobs\Loopback::unschedule_all();
		delete_site_transient( StoredNames::JOBS_REAPED );
		delete_site_transient( StoredNames::JOBS_PURGED );
		delete_site_transient( StoredNames::JOBS_SWEPT );
		delete_site_transient( StoredNames::FOREIGN_TABLES );
		delete_site_transient( Environment::CACHE );
	}

	/**
	 * Delete every option the plugin owns.
	 *
	 * @return void
	 */
	public static function delete_options(): void {
		foreach ( self::OPTIONS as $option ) {
			Options::delete( $option );
		}
		UninstallSetting::delete_everywhere();
	}
}
