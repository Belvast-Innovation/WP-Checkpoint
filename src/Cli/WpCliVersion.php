<?php
/**
 * This plugin's WP-CLI commands refuse to run under a WP-CLI older than 2.12.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Cli;

use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\RollbackEligibility;
use WPCheckpoint\Jobs\Runner;
use WPCheckpoint\Jobs\SwapStep;
use WPCheckpoint\Jobs\WebEntry;
use WPCheckpoint\Jobs\WebJobs;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's commands ("wp wpcheckpoint …") are made and tested for WP-CLI 2.12 and newer: under an older WP-CLI
 * they refuse to run, say which version this is and that "wp cli update" (or a newer phar) settles it. No other
 * command is touched: HeldGuard decides about those, as before.
 *
 * While a restore holds the site, such a refusal leaves it held until a newer WP-CLI comes, the restore's own commands
 * included. The refusal then says, from what the jobs table records (read only), what comes next for each job that
 * holds the site (held()): one at work in another process (its lease, on the database's clock); one a visitor's
 * request is to put back, by its row (WebJobs::takes_on(), at the swap step, RollbackEligibility::judge() not leaving
 * it, its swap not recording that WP-CLI's user is not the owner of the site's files, its network recorded as WebRun
 * asks, with "a network" read as the run reads it: WebEntry::multisite()), after the grace period counted from the
 * last write of a run in WordPress; or one that stays held until a newer WP-CLI goes on with it. Nothing of it is said
 * when anything of that cannot be told: the jobs, a row or a column of one cannot be read, a column is missing (the
 * Runner fails such a job, it does not put it back), a job is managed by another installation, or a job a visitor's
 * request would otherwise put back has its takeovers at the limit with the next claim counted (the Runner leaves such
 * a job to WP-CLI unless its position moved since, which the row alone does not tell). No guess.
 *
 * What a visitor's request then does is decided by that request, on the files it finds (WebJobs::here()): the words
 * say what it is to do, and that it looks at the restore's files first.
 *
 * Not translated: this runs on plugins_loaded, before WordPress loads translations (as HeldGuard's refusals).
 *
 * Known limits: when WP-CLI's runner arguments cannot be read, whether the command is the plugin's cannot be told and
 * it runs (no other command may be refused for it). Reading the jobs goes through the storage directories as every
 * command of the plugin's does under a newer WP-CLI (JobRepository::manages(), holding_site()). The leases are judged
 * on JobRepository::now(), which takes the local clock when the database's cannot be read (and says so in the storage
 * log); that the database's clock is the one used is not shown by a test (in wp-env the two clocks are one).
 */
final class WpCliVersion {

	/**
	 * The oldest WP-CLI the plugin's commands run under.
	 */
	const MINIMUM = '2.12.0';

	/**
	 * The first word of the plugin's commands.
	 */
	const COMMAND = 'wpcheckpoint';

	/**
	 * The version this WP-CLI says it is (WP_CLI_VERSION), '' when it says none.
	 *
	 * @return string
	 */
	public static function running(): string {
		return defined( 'WP_CLI_VERSION' ) && is_string( WP_CLI_VERSION ) ? WP_CLI_VERSION : '';
	}

	/**
	 * Whether a WP-CLI of this version is too old for the plugin's commands: older than MINIMUM, or not told.
	 *
	 * @param string $version The version, '' when not told.
	 * @return bool
	 */
	public static function too_old( string $version ): bool {
		return '' === $version || version_compare( $version, self::MINIMUM, '<' );
	}

	/**
	 * Why the command is refused, or '' when it runs: only the plugin's commands, only under a WP-CLI that is too old.
	 *
	 * @param string[]|null $args    The command's words (WP-CLI's runner arguments), null when they cannot be read.
	 * @param string        $version The WP-CLI's version, '' when not told.
	 * @param string        $held    What held() says, added at the end ('' for nothing).
	 * @return string
	 */
	public static function refusal( $args, string $version, string $held = '' ): string {
		if ( null === $args || self::COMMAND !== strtolower( (string) ( $args[0] ?? '' ) ) || ! self::too_old( $version ) ) {
			return '';
		}
		$this_one = '' === $version ? 'the version of this WP-CLI cannot be told' : 'this is WP-CLI ' . $version;
		$why      = 'WP Checkpoint\'s commands need WP-CLI 2.12 or newer, and ' . $this_one . '. Run wp cli update (or put a newer wp-cli.phar in place of this one), then run the command again.';
		return '' === $held ? $why : $why . ' ' . $held;
	}

	/**
	 * What comes next for the jobs that hold the site, from their rows ('' when nothing holds it or something cannot be
	 * told: see the class).
	 *
	 * @param array<int, array{job: Job, here: bool}>|null $jobs      The jobs that hold the site, each with whether this
	 *                                                                installation manages it; null when they could not be read.
	 * @param int                                          $now       Unix time on the database's clock, for the lease.
	 * @param int                                          $grace     Seconds a visitor's request waits after a run in WordPress last wrote the job.
	 * @param bool                                         $multisite Whether the site is a network.
	 * @return string
	 */
	public static function held( $jobs, int $now, int $grace, bool $multisite ): string {
		if ( ! is_array( $jobs ) || array() === $jobs ) {
			return '';
		}
		$lines = array();
		foreach ( $jobs as $entry ) {
			$job = $entry['job'] ?? null;
			if ( ! $job instanceof Job || true !== ( $entry['here'] ?? null ) || array() !== $job->unreadable_columns || array() !== $job->missing_columns ) {
				return '';
			}
			$line = self::next( $job, $now, $grace, $multisite );
			if ( null === $line ) {
				return '';
			}
			$lines[] = $line;
		}
		return 'Meanwhile a restore holds this site, and this WP-CLI cannot run the commands that finish it or put it back. ' . implode( ' ', $lines );
	}

	/**
	 * What comes next for one job that holds the site, from its row; null when it cannot be told (a job a visitor's
	 * request would put back but for its takeovers, at the limit with the next claim counted: the Runner leaves such a
	 * job to WP-CLI unless its position moved since, which the row alone does not tell).
	 *
	 * @param Job  $job       The job.
	 * @param int  $now       Unix time on the database's clock, for the lease.
	 * @param int  $grace     Seconds a visitor's request waits after a run in WordPress last wrote the job.
	 * @param bool $multisite Whether the site is a network, as a run without WordPress reads it.
	 * @return string|null
	 */
	private static function next( Job $job, int $now, int $grace, bool $multisite ) {
		// A lease runs until the second after locked_until: the claim takes only one with locked_until before now.
		$leased = '' !== $job->lock_token && $job->locked_until >= $now;
		if ( $leased ) {
			return sprintf( 'Restore job %d is at work on the site in another process.', $job->id );
		}
		$recorded = is_array( $job->options['recorded'] ?? null ) ? $job->options['recorded'] : array();
		$owner    = true === ( $recorded[ SwapStep::OWNER_RECORD ] ?? false );
		$network  = $recorded[ SwapStep::NETWORK_RECORD ] ?? null;
		// As WebRun asks before it runs the job: on a network, the network the swap recorded; on a single site, none.
		$recorded_as = $multisite ? is_int( $network ) : null === $network;
		if ( ! $owner && $recorded_as && SwapStep::ID === $job->step && WebJobs::takes_on( $job ) ) {
			list( $do ) = RollbackEligibility::judge( $job->cursor, SwapStep::unverified_policy( $job->options ) );
			if ( RollbackEligibility::LEAVE !== $do ) {
				// A run-out lease is counted by the next claim, as JobStore's claim statement counts it.
				if ( $job->takeovers + ( '' !== $job->lock_token ? 1 : 0 ) >= Runner::MAX_TAKEOVERS ) {
					return null;
				}
				$when = $job->wp_run_at > 0 ? sprintf( ' after %1$s UTC (%2$d minutes after a run in WordPress last wrote the job)', gmdate( 'Y-m-d H:i', $job->wp_run_at + $grace ), (int) ( $grace / 60 ) ) : '';
				return sprintf( 'Restore job %1$d: a visitor\'s request%2$s is to put the site back as it was, once it finds the restore\'s files in place; WP-CLI 2.12 or newer can go on with the job before then (wp wpcheckpoint job list says how).', $job->id, $when );
			}
		}
		$why = $owner ? ': the user running WP-CLI is not the owner of the site\'s files, so a visitor\'s request cannot put the site back' : ': from where it stands, no visitor\'s request puts the site back';
		return sprintf( 'Restore job %1$d holds the site until WP-CLI 2.12 or newer goes on with it (wp wpcheckpoint job list says how)%2$s.', $job->id, $why );
	}

	/**
	 * Refuse the command WP-CLI is about to run when it is one of the plugin's and this WP-CLI is too old
	 * (WP_CLI::error(): the process exits). The command's words are read as HeldGuard reads them.
	 *
	 * @param callable $holding function(): array<int, array{job: Job, here: bool}>|null, the jobs that hold the site (held()).
	 * @param callable $clock   function(): int, the database's clock (JobRepository::now()), for the leases.
	 * @return void
	 */
	public static function enforce( callable $holding, callable $clock ): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}
		$version = self::running();
		if ( ! self::too_old( $version ) ) {
			return;
		}
		try {
			$args = (array) \WP_CLI::get_runner()->arguments;
		} catch ( \Throwable $e ) {
			return; // Not read: whether it is one of the plugin's commands cannot be told; WP-CLI goes on with it.
		}
		if ( '' === self::refusal( $args, $version ) ) {
			return;
		}
		try {
			$jobs = call_user_func( $holding );
			$now  = (int) call_user_func( $clock );
		} catch ( \Throwable $e ) {
			$jobs = null;
			$now  = 0;
		}
		\WP_CLI::error( self::refusal( $args, $version, self::held( $jobs, $now, WebJobs::GRACE_SECONDS, WebEntry::multisite() ) ) );
	}
}
