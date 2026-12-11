<?php
/**
 * WP-CLI refuses to run commands while a restore holds the site.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Cli;

use WPCheckpoint\Restore\Maintenance;
use WPCheckpoint\Support\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI does not stop for a maintenance file (it answers enable_maintenance_mode with false): another process's
 * "wp cron event run" (a system cron), "wp action-scheduler run" or an administrator's own command would run on a site
 * whose tables and directories a restore has half swapped. While a restore holds the site, as the two files in the
 * WordPress directory tell (Restore\Maintenance::held_evidence(): the file system, not the database, which may be the
 * one half swapped; a held data file is enough, whether .maintenance is still there or not; what cannot be told of
 * either file counts as held), every command is refused here but this plugin's own ("wpcheckpoint", which finishes
 * or puts back the restore, or takes its files down) and those that touch no site data ("help", "cli"). enforce()
 * runs when the plugin's file is loaded, before any other plugin's init or wp_loaded hooks and before WordPress's own
 * cron in this process; in the process of a command that is let through, it keeps WordPress from starting that cron
 * (without_cron()).
 *
 * Known limits: a command run with --skip-plugins (or with this plugin not active in the tables WordPress loads) does
 * not load this check; what plugins loaded before this one do while they load is not stopped. Cron is kept from a
 * process that finds the site held when it loads: one that loaded before the hold, be it another command or the
 * restore itself, which takes hold of the site when it comes to its swap, has WordPress's cron at its end like any
 * other; and a plugin or theme that starts cron from elsewhere later is not stopped. On Windows, a WordPress
 * directory given with ".." after a link, a junction or a short name in its path cannot be told (Paths::
 * positively_gone()) and so counts as held with neither file there: the refusal says so (dotted()) and that the path
 * without ".." is told.
 */
final class HeldGuard {

	/**
	 * The first words of the commands that run while the site is held.
	 */
	const ALLOWED = array( 'wpcheckpoint', 'help', 'cli' );

	/**
	 * Why a command is refused, or '' when it runs.
	 *
	 * @param string[]|null               $args     The command's words (WP-CLI's runner arguments), null when they cannot be read.
	 * @param array{0: string, 1: string} $evidence Whether a restore holds the site (Maintenance::held_evidence()).
	 * @param string                      $dotted   What dotted() says of the WordPress directory: added where it cannot be told.
	 * @return string
	 */
	public static function refusal( $args, array $evidence, string $dotted = '' ): string {
		if ( Maintenance::NONE === $evidence[0] ) {
			return '';
		}
		$first = null === $args ? null : strtolower( (string) ( $args[0] ?? '' ) );
		if ( null !== $first && ( '' === $first || in_array( $first, self::ALLOWED, true ) ) ) {
			return '';
		}
		// Not translated: this runs while the plugin's file loads, before WordPress may load translations.
		$until = ' Until the restore ends, WP-CLI runs no command here but wp wpcheckpoint (and wp help): wp wpcheckpoint job list shows the restore and what finishes it or puts the site back.';
		switch ( $evidence[1] ) {
			case Maintenance::BY_DATA:
				return 'A restore holds this site: its data file says so and does not lapse (.wpcheckpoint-maintenance.php in the WordPress directory, whether .maintenance is still there or not), and the site\'s tables and directories may be half swapped.' . $until . ' If no restore holds the site, remove .wpcheckpoint-maintenance.php (and .maintenance, when it is this plugin\'s) from the WordPress directory.';
			case Maintenance::BY_CODE:
				return 'A restore holds this site: this plugin\'s maintenance code is up with no data file next to it, and nothing lets it lapse (.maintenance in the WordPress directory); the site\'s tables and directories may be half swapped.' . $until . ' If no restore holds the site, remove .maintenance from the WordPress directory.';
			case Maintenance::UNTOLD_DATA:
				return 'Whether a restore holds this site cannot be told, and it is taken as held: .wpcheckpoint-maintenance.php in the WordPress directory cannot be read by the user running WP-CLI, or is a link. WP-CLI runs no command here but wp wpcheckpoint (and wp help) until it can be told: make the file readable to this user, or run WP-CLI as the user the site\'s files belong to. wp wpcheckpoint job list shows whether a restore holds the site; if none does, remove the file.' . $dotted;
			case Maintenance::UNTOLD_FILE:
				return 'Whether a restore holds this site cannot be told, and it is taken as held: .maintenance in the WordPress directory cannot be read by the user running WP-CLI, or is a link, and may be a restore\'s. WP-CLI runs no command here but wp wpcheckpoint (and wp help) until it can be told: make the file readable to this user, or run WP-CLI as the user the site\'s files belong to. wp wpcheckpoint job list shows whether a restore holds the site; if none does and the file is not wanted, remove it.' . $dotted;
		}
		return 'A restore holds this site: its maintenance file is up and does not lapse (.maintenance in the WordPress directory), and the site\'s tables and directories may be half swapped.' . $until . ' If no restore holds the site, remove .maintenance and .wpcheckpoint-maintenance.php from the WordPress directory.';
	}

	/**
	 * What a refusal for "cannot be told" adds when the WordPress directory is spelled with ".." on Windows, or ''.
	 * There the files may both be readable, or absent: Windows takes ".." off the spelling before it looks at links
	 * while PHP resolves the link first, so after a link, a junction or a short name the two name different
	 * directories, and which one is read is not told (Paths::positively_gone()). Whether that is the case here is
	 * not looked into: the words say what may be, and what settles it.
	 *
	 * @param string $dir     The WordPress directory, as this process has it.
	 * @param bool   $windows Whether this is Windows.
	 * @return string
	 */
	public static function dotted( string $dir, bool $windows ): string {
		if ( ! $windows || 1 !== preg_match( '#(^|[\\\\/])\.\.([\\\\/]|$)#', $dir ) ) {
			return '';
		}
		// Not translated, as the refusal it is added to.
		return ' The file may also be neither unreadable nor a link: the WordPress directory reached WP-CLI with ".." in its path (--path, or path in wp-cli.yml), and on Windows, where ".." comes after a link, a junction or a short name, which directory is read cannot be determined, so that nothing can be told of a file there, present or not. With the path written without ".." it is told.';
	}

	/**
	 * Keep WordPress from starting its cron in this process. When an event is due, WordPress, loaded by any command,
	 * ends the process with a lock in the options table (doing_cron) and a request to wp-cron.php: on a held site the
	 * table may be either of the two being swapped, and the request is a visitor's. What WordPress hooks to init for
	 * this, wp_cron(), is taken off. Not by defining DISABLE_WP_CRON, which is the site's own setting ("wp cron test"
	 * reads it as that).
	 *
	 * Not hooked there, WordPress starts no cron either where the site's settings keep it from it: DISABLE_WP_CRON, or
	 * ALTERNATE_WP_CRON, with which WP-CLI itself takes the hook off when the must-use plugins are loaded (a network's
	 * own plugins, this one too, load before that: there it is still hooked). Otherwise whether cron starts is not known.
	 *
	 * @return bool Whether WordPress starts no cron in this process. False: not known.
	 */
	public static function without_cron(): bool {
		$hooked   = false;
		$priority = has_action( 'init', 'wp_cron' );
		while ( is_int( $priority ) ) {
			remove_action( 'init', 'wp_cron', $priority );
			$hooked   = true;
			$priority = has_action( 'init', 'wp_cron' );
		}
		return $hooked
			|| ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON )
			|| ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON && did_action( 'muplugins_loaded' ) > 0 );
	}

	/**
	 * While the site is held, refuse the command WP-CLI is about to run (WP_CLI::error(): the process exits), or let
	 * it run with WordPress's cron kept from it. A command that is let through runs even when cron cannot be kept from
	 * it, with a warning: it may be the one that ends the restore.
	 *
	 * @return void
	 */
	public static function enforce(): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}
		$evidence = Maintenance::held_evidence( (string) ABSPATH );
		if ( Maintenance::NONE === $evidence[0] ) {
			return;
		}
		try {
			$args = (array) \WP_CLI::get_runner()->arguments;
		} catch ( \Throwable $e ) {
			$args = null; // Not read: refused, as any command would be.
		}
		$why = self::refusal( $args, $evidence, self::dotted( (string) ABSPATH, Paths::is_windows() ) );
		if ( '' !== $why ) {
			\WP_CLI::error( $why );
		}
		if ( ! self::without_cron() ) {
			// Not translated, as the refusals are not.
			\WP_CLI::warning( 'A restore may hold this site, and this command may start WordPress\'s cron (its scheduled events) as it ends: what starts it was not found where this plugin takes it away. The command itself runs as usual.' );
		}
	}
}
