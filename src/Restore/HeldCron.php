<?php
/**
 * WordPress's cron does not start while a restore holds the site.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Restore;

use WPCheckpoint\Support\Paths;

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
 * Held is as Maintenance::held_evidence() tells, what cannot be told included, with one exception for this rule only
 * (held()): neither file is there as lstat() sees it, and the WordPress directory only cannot be listed. What that
 * leaves standing is said where it can be seen: a held site answers every request with the maintenance page, and where
 * the site is up while held() says held, every admin page says that no scheduled event runs (Admin\Notices::everywhere()),
 * as does every wp wpcheckpoint command (Plugin::half_swapped_warnings()).
 *
 * What it costs: Maintenance and Support\Paths are loaded in every process that loads the plugin (register()). Then,
 * each time it is asked (in _wp_cron(), again in spawn_cron() once that gets past the lock, in a request of wp-cron.php,
 * with ALTERNATE_WP_CRON once more in the wp-cron.php spawn_cron() runs in the same request, and whenever a plugin asks):
 * whether an event is due, from the cron option, which WordPress loads with the autoloaded options (no query); only
 * then whether the site is held (Maintenance::held_evidence(): no query; the two files in the WordPress directory looked
 * at, and the directory listed once for each that is not there, to tell that it positively is not; where that cannot be
 * told, held() looks at the directory and the two files once more and lists it once). _wp_cron() asks
 * before it looks at the lock, so while an event stays due (a site whose request of wp-cron.php fails) that is paid in
 * every request. Not kept for the process: the site may be taken hold of after it is first asked.
 *
 * Known limit: a process that took its due events before the site was held (a run of wp-cron.php, a request with
 * ALTERNATE_WP_CRON) goes on running them while it is held.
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
		return __( 'WordPress\'s scheduled events (WP-Cron) do not run on this site while a restore holds it, or while whether one does cannot be told (a file of it in the WordPress directory cannot be read or is a link, or the directory cannot be listed while one of its files is there). They run again once the restore ends, or once that can be told. wp wpcheckpoint job list shows whether a restore holds the site.', 'wp-checkpoint' );
	}

	/**
	 * The admin notice while the rule keeps cron from starting (held()), or array() when it does not. Not to be
	 * dismissed: it goes as soon as the rule lets cron start. Seen only where the admin is up while held() says held: a held site answers with the maintenance page (and a .maintenance that cannot be read is a fatal error in
	 * WordPress's own check of it), but a .maintenance that is a link to something else, or a data file that is held
	 * or cannot be read with no .maintenance and no loader next to it, leaves it up, with no event run.
	 *
	 * @return array<string, mixed>
	 */
	public static function notice(): array {
		return defined( 'ABSPATH' ) ? self::notice_in( (string) ABSPATH ) : array();
	}

	/**
	 * What notice() gives, for a WordPress directory.
	 *
	 * @param string $dir The WordPress directory.
	 * @return array<string, mixed>
	 */
	public static function notice_in( string $dir ): array {
		if ( ! self::held( $dir ) ) {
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
	 * Hook the rule last, so that no filter at a lower priority answers past it (one added later at PHP_INT_MAX
	 * would, and gets array() in place of null when nothing is due: ready()). And load what it judges with now: it is
	 * asked as a process ends, and by then a swap may have moved this plugin's directory aside, where a class not yet
	 * loaded would not be found.
	 *
	 * @return void
	 */
	public static function register(): void {
		class_exists( Maintenance::class );
		class_exists( Paths::class );
		add_filter( 'pre_get_ready_cron_jobs', array( self::class, 'ready' ), PHP_INT_MAX );
	}

	/**
	 * No ready event while the site is held; otherwise what was given. Where no other filter gave anything (null) and
	 * nothing is due when it looks, WordPress is given that (no events), not left to read the cron option again a
	 * moment later: an event that came due in between would start with the hold not judged. What another filter gives
	 * is passed on as it is when nothing in it is due yet, and WordPress does not judge it by time again before it
	 * uses it (wp-cron.php asks once): an event of it that comes due in that moment runs with the hold not judged.
	 *
	 * @param mixed $pre What pre_get_ready_cron_jobs was given (null: WordPress reads the cron option).
	 * @return mixed
	 */
	public static function ready( $pre ) {
		return defined( 'ABSPATH' ) ? self::ready_in( $pre, (string) ABSPATH ) : $pre;
	}

	/**
	 * What ready() gives, for a WordPress directory.
	 *
	 * @param mixed  $pre What pre_get_ready_cron_jobs was given.
	 * @param string $dir The WordPress directory.
	 * @return mixed
	 */
	public static function ready_in( $pre, string $dir ) {
		if ( ! self::due( null === $pre ? _get_cron_array() : $pre, microtime( true ) ) ) {
			return null === $pre ? array() : $pre;
		}
		return self::held( $dir ) ? array() : $pre;
	}

	/**
	 * Whether the rule keeps cron from starting for a WordPress directory: what Maintenance::held_evidence() tells
	 * (given, or read here), what cannot be told counted as held, except where neither file is there as lstat() sees
	 * it and only the directory cannot be listed (not_there()). The exception is this rule's alone: the swap, the WP-CLI
	 * guard and the warnings still need the directory listed without the file (Paths::positively_gone()).
	 *
	 * @param string                           $dir      The WordPress directory (ABSPATH).
	 * @param array{0: string, 1: string}|null $evidence Maintenance::held_evidence() of it, when already read.
	 * @return bool
	 */
	public static function held( string $dir, ?array $evidence = null ): bool {
		$evidence = $evidence ?? Maintenance::held_evidence( $dir );
		if ( Maintenance::NONE === $evidence[0] ) {
			return false;
		}
		return Maintenance::UNKNOWN !== $evidence[0] || ! self::not_there( $dir );
	}

	/**
	 * Whether neither file is in a directory that can be searched but not listed. This plugin runs in the WordPress
	 * directory, so the directory can be entered: WordPress's own files were opened through it. Where it can be
	 * entered, lstat() of a name in it that finds nothing finds nothing because nothing is there, not because the file
	 * may not be looked at; a host that lets the directory be entered but not listed (mode 0711 for a user who is not
	 * its owner) would otherwise keep cron from starting for good. That the directory can be entered is not taken from
	 * where the plugin runs: it is looked at now, by is_executable() of the directory (access(), which asks for the
	 * right to enter it; on Windows it is false for a directory, so there is no exception there: a failed lstat() can
	 * be a denied one) and by lstat() of its ".". The listing is looked at last: this is only for a directory that
	 * cannot be listed (where it can be, the listing already told). A file that is there, as lstat() sees it, is judged
	 * as Maintenance tells (held, or not to be told); a link is there. Known limit: under open_basedir, lstat() of a
	 * link to a place outside it finds nothing, so a link there is taken as nothing (the swap writes no links).
	 *
	 * @param string $dir Directory.
	 * @return bool
	 */
	private static function not_there( string $dir ): bool {
		$dir = rtrim( $dir, '/\\' );
		if ( '' === $dir ) {
			return false;
		}
		clearstatcache( true, $dir );
		if ( ! @is_executable( $dir ) || false === @lstat( $dir . DIRECTORY_SEPARATOR . '.' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would name the path.
			return false;
		}
		foreach ( array( Maintenance::DATA, Maintenance::FILE ) as $name ) {
			clearstatcache( true, $dir . DIRECTORY_SEPARATOR . $name );
			if ( false !== @lstat( $dir . DIRECTORY_SEPARATOR . $name ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
				return false;
			}
		}
		return ! is_array( @scandir( $dir ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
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
