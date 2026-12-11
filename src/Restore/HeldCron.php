<?php
/**
 * WordPress's cron does not start while a restore holds the site.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * While a restore holds the site, no cron event is ready in a process that loads this plugin. WordPress starts its cron
 * (a lock in the options table, doing_cron, and a request to wp-cron.php; with ALTERNATE_WP_CRON the events in the
 * request itself) only once wp_get_ready_cron_jobs() gives it a due event, and that asks pre_get_ready_cron_jobs first:
 * the hold is judged there, at the moment cron would start, not when the process began. So one rule answers for a
 * WP-CLI command let through on a held site (Cli\HeldGuard), for a "wp wpcheckpoint job run" whose swap takes hold of
 * the site as it runs and that ends while it holds it, and for a request the maintenance file lets through for a
 * restore's checks, which loads WordPress in full (the file's code defines DISABLE_WP_CRON there as well). WordPress
 * 7.0 to 7.2 ask it in _wp_cron(), which wp_cron() hooks to shutdown (with ALTERNATE_WP_CRON to wp_loaded), and again
 * in spawn_cron(). WP-CLI's "wp cron event run --due-now" (2.12 and 3.0) reads the due events through it too; "wp cron
 * event run <hook>" and "--all" read the cron option itself, and are refused by Cli\HeldGuard while the site is held.
 *
 * Held is as Maintenance::held_in() tells, what cannot be told included. What that leaves standing is said where it can
 * be seen: a held site answers every request with the maintenance page, and where a file that cannot be read leaves it
 * up, every admin page says that no scheduled event runs (Admin\Notices::everywhere()), as does every wp wpcheckpoint
 * command (Plugin::half_swapped_warnings()).
 *
 * What it costs, each time WordPress asks (at most twice a process: in _wp_cron(), and in spawn_cron() when that
 * gets past the lock):
 * whether an event is due, from the cron option, which WordPress loads with the autoloaded options (no query); only
 * then whether the site is held (Maintenance::held_evidence(): no query; the two files in the WordPress directory looked
 * at, and where one is not there the directory listed to tell that it positively is not). Not kept for the process:
 * the site may be taken hold of after it is first asked.
 */
final class HeldCron {

	/**
	 * The id of the admin notice (Admin\Notices::everywhere()).
	 */
	const NOTICE = 'cron_held';

	/**
	 * What is said while the rule keeps cron from starting.
	 *
	 * @return string
	 */
	public static function said(): string {
		return __( 'WordPress\'s scheduled events (WP-Cron) do not run on this site while a restore holds it, or while whether one does cannot be told (a file of it in the WordPress directory cannot be read, or is a link). They run again once the restore ends, or once that file can be read or is removed. wp wpcheckpoint job list shows whether a restore holds the site.', 'wp-checkpoint' );
	}

	/**
	 * The admin notice while the rule keeps cron from starting, or array() when it does not. Not to be dismissed: it
	 * goes as soon as the site is not held. Seen only where the admin is up while the site is held: a held site answers
	 * with the maintenance page, but a .maintenance that cannot be read, or a held data file with no .maintenance and
	 * no loader, leaves it up, with no event run.
	 *
	 * @return array<string, mixed>
	 */
	public static function notice(): array {
		if ( ! defined( 'ABSPATH' ) || ! Maintenance::held_in( (string) ABSPATH ) ) {
			return array();
		}
		return array(
			'type'        => 'warning',
			'message'     => self::said(),
			'extra'       => '',
			'dismissible' => false,
		);
	}

	/**
	 * Hook the rule last, so that what it answers is what WordPress gets.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'pre_get_ready_cron_jobs', array( self::class, 'ready' ), PHP_INT_MAX );
	}

	/**
	 * No ready event while the site is held; otherwise what was given.
	 *
	 * @param mixed $pre What pre_get_ready_cron_jobs was given (null: WordPress reads the cron option).
	 * @return mixed
	 */
	public static function ready( $pre ) {
		if ( ! defined( 'ABSPATH' ) || ! self::due( null === $pre ? _get_cron_array() : $pre, microtime( true ) ) ) {
			return $pre;
		}
		return Maintenance::held_in( (string) ABSPATH ) ? array() : $pre;
	}

	/**
	 * Whether WordPress may find an event due in what it reads: a time key at or before now, or a key that is not a
	 * time (WordPress compares it as it is; whether it counts is not worked out here, and the hold is judged).
	 *
	 * @param mixed $crons The cron array (timestamp => hooks), or what a filter gave in its place.
	 * @param float $now   Unix time.
	 * @return bool
	 */
	public static function due( $crons, float $now ): bool {
		if ( empty( $crons ) ) {
			return false;
		}
		if ( ! is_array( $crons ) ) {
			return true;
		}
		foreach ( array_keys( $crons ) as $time ) {
			if ( ! is_numeric( $time ) || (float) $time <= $now ) {
				return true;
			}
		}
		return false;
	}
}
