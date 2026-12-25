<?php
/**
 * The swap: the restored directories and tables take the site's place, or the site is put back as it was.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Database\SqlWriter;
use WPCheckpoint\Database\WpdbConnection;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Restore\DeadlineQueries;
use WPCheckpoint\Restore\EarlierRename;
use WPCheckpoint\Restore\ImportSession;
use WPCheckpoint\Restore\IncomingTables;
use WPCheckpoint\Restore\Ledger;
use WPCheckpoint\Restore\Loader;
use WPCheckpoint\Restore\Maintenance;
use WPCheckpoint\Restore\SelfCheck;
use WPCheckpoint\Restore\Queries;
use WPCheckpoint\Restore\NotReadBack;
use WPCheckpoint\Restore\SameData;
use WPCheckpoint\Restore\OtherEntries;
use WPCheckpoint\Restore\RestoreFiles;
use WPCheckpoint\Restore\SiteChanged;
use WPCheckpoint\Restore\SiteCheck;
use WPCheckpoint\Restore\SiteTables;
use WPCheckpoint\Restore\StagingLayout;
use WPCheckpoint\Restore\StateCarry;
use WPCheckpoint\Restore\SwapPlan;
use WPCheckpoint\Restore\SwapRules;
use WPCheckpoint\Standalone\Credentials;
use WPCheckpoint\Standalone\Failure;
use WPCheckpoint\Support\HostFunctions;
use WPCheckpoint\Support\Paths;
use WPCheckpoint\Support\StoredNames;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job errors with paths and table names; the presenter cleans them.
// phpcs:disable WordPress.WP.AlternativeFunctions -- renames of the site's directories and the staging roots.
// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would put a path into the error log; failures are reported.

/**
 * Runs after the final check (SwapCheckStep), in WP-CLI only (CliOnly):
 * the swap must not be cut off by a web server's time limit, and while it
 * runs the site is changing under the requests that would drive it. It
 * reads the plan the check wrote (SwapPlan, the attempt in the work file
 * RestoreFiles::SWAP_PLAN) and nothing it decides comes from anywhere else.
 *
 * Before the site is changed (Job::SITE_UNTOUCHED): the temporary tables
 * without transactions are counted once more (TempTableCount; a mismatch
 * is FINAL), then the swap gets ready: no time limit for this process (or
 * it does not start), the site's directories still where the staging
 * layout has them (or a retry starts over at the final check), no
 * maintenance file of anyone else (or it waits).
 *
 * The swap (Job::SITE_CHANGING), in one tick and never stopped for the
 * budget: "enter" is recorded, the maintenance file (Restore\Maintenance)
 * put up; each directory unit in plan order, the live one moved to its old
 * path and the staged one into its place, each rename right after a lease
 * check and recorded; this plugin's own state carried into the restored
 * options (StateCarry, when the backup replaces them); then the tables, in
 * batches (SwapRules::batches()), each recorded before it is sent, the first
 * one only when this plugin stays active (StateCarry::guard()), each
 * retried after a lock wait of LOCK_WAIT seconds at most RETRIES times. From
 * the first change of the site the maintenance file is held (it never lapses).
 * The swap is made when a listing shows every table entry swapped
 * (SwapRules::committed()): that is recorded ("committed", Job::SITE_SWAPPED)
 * while the file is still held, and from then on the swap only goes forward
 * and nothing is renamed again.
 *
 * Anything that stops the swap before that, in the same tick (an exception)
 * or seen by the next one (a run that died: "enter", "dirs", "carry", or
 * "rename" without every table swapped), rolls it back: the tables, then the
 * directories, in reverse plan order, each by what is there and not by where
 * the cursor stopped (SwapRules::table_back(), dir_back()); what is found in
 * a place the old site's table or directory must go back to (someone made it
 * meanwhile) is moved out of the way and logged, never deleted (the
 * maintenance file held before the first rename); the site is recorded as
 * put back ("restored") while the file is still held, and from then on
 * nothing is renamed again; the file is let go, the site recorded as
 * untouched ("reverted"), the file taken down; the job fails with the
 * reason, a retry starting over at the final check, or is cancelled when
 * that was asked for. What cannot be told (a
 * listing or an lstat that fails) is waited out (TransientFailure), never
 * guessed.
 *
 * After the swap is made: caches flushed (behind the held file), the
 * self-check row written and the restored site checked through the web
 * server (Restore\SiteCheck, behind the held file that lets the checks'
 * requests through; checked again after waits when it could not be told),
 * the self-check row deleted; a site that failed is swapped back out with
 * nothing of it served, one that could not be checked is kept or undone as
 * the policy or the answer to a question says (asked once it is let out);
 * then the file let go, the restored rewrite rules removed (WordPress builds
 * them again), a mark left in the restored options for the plugin to set its
 * fallback events again on its next request (Plugin), the cache flushed
 * again, the end recorded ("done"), the file taken down: each a step of its
 * own, with plain SQL on the restored tables (the process still holds the
 * old site's plugins); of WordPress's API only the cache flush, the HTTP
 * requests of the checks, and the options WP_HOME and WP_SITEURL stand for
 * when wp-config.php defines them. The empty cursor of the
 * ended step, on a job still recorded as holding the site (a run that died
 * between the Runner's two last writes), ends the step without touching
 * anything.
 *
 * The reverse: a swap that was made can be swapped back out (reverse():
 * the restored site failed its checks; there is no undo yet, 4c-C adds
 * it). The direction is
 * recorded first ("reverse", with the reason), the maintenance file held
 * before the first rename, then the site is put back exactly as the
 * rollback does it, from what is there (every table entry is in its swapped
 * state, which table_back() and dir_back() put back), recorded as put back
 * ("restored") while the file is held, let go, recorded "reverted", the
 * file taken down; the job ends failed with the reason, a retry starting
 * over at the final check. A run that dies anywhere in it reads "reverse"
 * and goes on putting the site back: once the direction is recorded, no run
 * goes forward again. Nothing but reverse() renames after "committed".
 *
 * The redo: an undone restore swapped back in by the plan its swap was made
 * by (redo_cursor(): "redo", with the time of the undo, kept on every cursor
 * of it). Before it changes anything it checks again what can change while
 * it waits (Redo::again()) and gets ready as a swap does (ready()), skipping
 * what only holds for a copy just imported (the counts, the judgement);
 * then "enter" (recorded only with no cancel requested), the maintenance
 * file, where the plan's entries are and the tables made since checked once
 * more with the file up (Redo::still_in_place(): when that does not hold, the
 * file comes down and the redo is given up, "redo_stopped"), this plugin's
 * state carried into the restored copy before anything is renamed
 * (carry_in(): a failure of the moment is tried again in the same run, then
 * rolled back; any other failure takes the file down and asks, "redo_ask"),
 * the directories and the tables as a swap, and from "committed" on a swap's
 * end; a check that fails swaps it back out. A redo that does not stand ends
 * undone again as of the undo it set out from (Undone::back()): given up
 * before "enter" (or at "redo_stopped"), reversed after its check, rolled
 * back after it stopped, or put back (wp wpcheckpoint job put-back) while it
 * was half made. An undo whose site as put back fails its
 * check, or cannot be checked, asks with the site open whether to keep it
 * or swap the restored copy back in ("undone_ask", ask_after_undo()).
 */
final class SwapStep implements Step, HoldsSite, MarksSite, CliOnly {

	const ID = 'restore_swap';

	/**
	 * Seconds a rename waits for a lock (the session's lock_wait_timeout), and the waits between tries.
	 */
	const LOCK_WAIT = 5;
	const RETRIES   = array( 1, 3, 6 );

	/**
	 * The waits between the tries of a redo's carry that failed for a moment (carry_in()), all in one run: after the
	 * last, the redo is rolled back (2026-11-02: it does not wait across runs with the site in maintenance mode).
	 */
	const CARRY_RETRIES = array( 1, 3 );

	/**
	 * Names per listing statement, plan entries per read.
	 */
	const PAGE = 500;

	/**
	 * Why a swap was rolled back, as its cursor keeps it (a code: the cursor holds identifiers and positions, not
	 * texts with paths), and what the job's error says of it in a later tick.
	 */
	const INTERRUPTED     = 'interrupted';
	const INCOMPLETE      = 'incomplete';
	const STOPPED         = 'stopped';
	const BUSY            = 'busy';
	const REVERSED        = 'reversed';
	const UNDONE          = 'undone';
	const ASKED           = 'asked';
	const PUT_BACK_REASON = 'putback';
	const ABANDONED       = 'abandoned';

	/**
	 * Under the job's recorded facts (JobContext::record()): the network's id, recorded when the swap starts on a
	 * network.
	 */
	const NETWORK_RECORD = 'network_id';

	/**
	 * Recorded on the job (JobContext::record()) while the swap's must-use plugin (Restore\Loader) could not be put up:
	 * why (Loader::MISSING, UNWRITABLE, TAKEN, UNKNOWN), '' once it could. Without it, a request cannot stand in for a
	 * maintenance file that was deleted, and none is let through to flush the object cache after a put-back.
	 */
	const FALLBACK_RECORD = 'no_loader';

	/**
	 * Recorded on the job while the user WP-CLI runs as is not the owner of the WordPress directory (true; false once
	 * it is): the maintenance file's code runs the runtime only as the visitor file's owner, so no visitor's request
	 * puts the site back. Never the users' names: the terminal alone is told those (SwapHost::say()).
	 */
	const OWNER_RECORD = 'owner_differs';

	/**
	 * In a rollback's cursor: nothing was swapped when it was turned back (decided only then; roll_back()).
	 */
	const NOTHING_SWAPPED = 'nothing_swapped';

	/**
	 * Kinds of its units, for JobContext::may_start_unit(): a unit of the recount before the swap, a unit of a rollback
	 * (one entry's renames), a try of a rollback's carry back in a run made without WordPress (carry_back_here()).
	 */
	const UNIT_RECOUNT = 'restore_swap.recount';
	const UNIT_BACK    = 'restore_swap.back';
	const UNIT_CARRY   = 'restore_swap.carry_back';

	/**
	 * In a rollback's cursor, "busy_for" when the tries counted are the carry back's (a plan entry's sequence number is
	 * never negative).
	 */
	const CARRY_SEQ = -1;

	/**
	 * How a put-back ends, recorded in its cursor ("ends") by the claim's own write (put_back_cursor()) and kept to its
	 * end: cancelled, or undone. Once recorded, whether it ends cancelled is read from it and from nothing else
	 * (put_back_cancels(), the first thing ended() asks); one that ends undone does so as the undo or the redo it put
	 * back ("out", or the time of the undo a redo set out from), as its claim wrote it.
	 */
	const PUT_BACK_ENDS_CANCELLED = 'cancelled';

	/**
	 * See PUT_BACK_ENDS_CANCELLED.
	 */
	const PUT_BACK_ENDS_UNDONE = 'undone';
	const REASONS              = array(
		self::INTERRUPTED     => 'The swap was interrupted before it was complete.',
		self::INCOMPLETE      => 'After the renames, not every table of the plan was in its place.',
		self::STOPPED         => 'The swap stopped (the job log says why).',
		self::BUSY            => 'The database is busy: the tables stayed locked by other work through every try.',
		self::REVERSED        => 'A check of the restored site found it broken: the site was put back as it was before the restore.',
		self::UNDONE          => 'The restored site could not be checked, and the swap was undone as chosen: the site was put back as it was before the restore.',
		self::ASKED           => 'The restore was undone as asked (wp wpcheckpoint job undo): the site was put back as it was before the restore.',
		self::PUT_BACK_REASON => 'The site was put back as it was before the restore, as asked (wp wpcheckpoint job put-back).',
		self::ABANDONED       => 'No WP-CLI run went on with the swap for ten minutes: a visitor\'s request put the site back as it was before the restore.',
	);

	/**
	 * Checks of the restored site that could not tell made at most, and the waits between them (each try in a tick
	 * of its own, with a new pass key and one-time value).
	 */
	const CHECK_TRIES = 4;
	const CHECK_WAITS = array( 15, 60, 120 );

	/**
	 * The question asked when the restored site could not be checked: keep it, or undo the swap (RestoreJob::UNVERIFIED
	 * says it up front).
	 */
	const UNVERIFIED_QUESTION = 'unverified';
	const UNVERIFIED_KIND     = 'restored_site_unchecked';

	/**
	 * The same question asked again after it was answered "undo" and the restore's own connection did not read what
	 * WordPress had written (Restore\SameData): the undo could not be made, the answer does not stand (unread()).
	 */
	const UNVERIFIED_UNREAD_KIND = 'restored_site_unchecked_undo_unread';

	/**
	 * The question asked when this plugin's own state could not be carried back on an undo after the restored site was
	 * let out (carry_back()), before anything was put back: put the site back without it (PUT_BACK: the rows listed in
	 * RestoreFiles::CARRY_BACK are lost), or keep the restored site and give the undo up (RestoreJob::KEEP). No
	 * default: nothing answers it but the administrator.
	 */
	const CARRY_QUESTION = 'carry_back';
	const CARRY_KIND     = 'carry_back_failed';
	const PUT_BACK       = 'put_back';

	/**
	 * The same question asked again after it was answered "put back" and the restore's own connection did not read
	 * what WordPress had written (Restore\SameData): the site could not be put back, the answer does not stand.
	 */
	const CARRY_UNREAD_KIND = 'carry_back_failed_put_back_unread';

	/**
	 * A question asked again after its answer could not be acted on (unread()) => the question it is asked again for.
	 */
	const UNREAD_KINDS = array(
		self::UNVERIFIED_UNREAD_KIND => self::UNVERIFIED_KIND,
		self::CARRY_UNREAD_KIND      => self::CARRY_KIND,
	);

	/**
	 * The question asked when this plugin's own state could not be carried into the restored copy on a redo (wp
	 * wpcheckpoint job redo), before anything was renamed: swap the restored copy back in without it (REDO: the rows
	 * listed in RestoreFiles::REDO_CARRY are lost), or give the redo up (RestoreJob::KEEP: the site stays as the undo
	 * left it). No default. The answer to swap it back in counts only while the rows that would be lost are the ones
	 * listed: the list is read again right before it is acted on (carry_in()).
	 */
	const REDO_CARRY_QUESTION = 'redo_carry';
	const REDO_CARRY_KIND     = 'redo_carry_failed';
	const REDO                = 'redo';

	/**
	 * The question asked when the site an undo put back failed its check or could not be checked (not after a
	 * put-back): keep it (RestoreJob::KEEP), or swap the restored copy back in (REDO, the redo's own way, every check of
	 * it made). Asked with the site open and the maintenance file down (RestoreFiles::AFTER_UNDO says what was found).
	 */
	const AFTER_UNDO_QUESTION = 'after_undo';
	const AFTER_UNDO_KIND     = 'undone_site_failed';

	/**
	 * The answers a redo asks anew: what the swap, its undo and an earlier redo were answered.
	 */
	const REDO_FORGETS = array( self::UNVERIFIED_QUESTION, self::CARRY_QUESTION, self::REDO_CARRY_QUESTION, self::AFTER_UNDO_QUESTION );

	/**
	 * How a redo that did not stand ended (redo_outcome()): given up before it changed the site, swapped back out after
	 * its check, or rolled back after it stopped.
	 */
	const REDO_GIVEN_UP    = 'given_up';
	const REDO_REVERSED    = 'reversed';
	const REDO_ROLLED_BACK = 'rolled_back';

	/**
	 * The positions of a redo where the site is untouched (before_redo()).
	 */
	const BEFORE_REDO = array( 'redo', 'redo_ask', 'redo_stopped', 'undone_ask' );

	/**
	 * What the cursor of a restore cancelled by a put-back that keeps its restored copy holds (keeps_work()), as its
	 * stored JSON spells it: the jobs table finds such rows by it (JobRepository::expire_work()).
	 */
	const KEEP_WORK_SQL = '"keep_work":true';

	/**
	 * The checks of the restored site a failed verdict names (the cursor keeps the id): what 4c-B checks, and what
	 * the job's error says of each. "unknown" is what a verdict without a known id is kept as.
	 */
	const CHECKS = array(
		'home'        => 'the home page did not answer as a WordPress site',
		'login'       => 'the login page did not answer as a WordPress site',
		'self'        => 'the plugin\'s self-check did not answer from the restored tables',
		'home_fatal'  => 'the home page answered with WordPress\'s fatal error page (HTTP 500), twice, 15 seconds apart',
		'login_fatal' => 'wp-login.php answered with WordPress\'s fatal error page (HTTP 500), twice, 15 seconds apart',
		'self_wrong'  => 'the plugin\'s self-check answered from another options table than the one the restore swapped in',
		'unknown'     => 'the check is not named',
	);

	/**
	 * Why the swap did not go on when the backup's tables are judged otherwise than at the preflight (judge(), and
	 * once more before the first rename), and what it did then in the second case.
	 */
	const REJUDGED   = 'The backup\'s tables are judged otherwise than at the preflight of this restore: another installation\'s tables or users appeared in this database, or went, since then (the job log says what changed). A retry starts the restore over at its preflight, which asks about them again.';
	const STOOD_DOWN = 'The swap stopped before it renamed anything, and took its maintenance file down: the site is as it was.';

	/**
	 * Said when the maintenance file was taken down beside what is no data file (Maintenance::left_unknown()).
	 */
	const LEFT_UNKNOWN = 'What stands in place of the maintenance file\'s data file is not a data file of this plugin: it was left as it is, and the maintenance file was taken down.';

	/**
	 * Phases in which the site is being changed (or put back), and in which it is swapped.
	 */
	const CHANGING = array( 'enter', 'dirs', 'carry', 'rename', 'rollback', 'reverse', 'restored' );
	const SWAPPED  = array( 'committed', 'done', 'carry_ask', 'undo' );

	/**
	 * Returns the connection: function(): Queries.
	 *
	 * @var callable
	 */
	private $connect;

	/**
	 * Injected parts (tests): "at" function( string $point ): void (a crash seam), "abspath" (the directory of the
	 * maintenance file), "sleep" function( int $seconds ): void, "pause_ms" function( int
	 * $milliseconds ): void (between the reads of SameData::prove()), "packet" (max_allowed_packet in place of the
	 * server's), "now" function(): int, "flush" function(): void (in place of the cache flush), "plugin" (this
	 * plugin's file relative to the plugins directory), "rows" (rows counted per unit), "site_dirs" function():
	 * array (group => directory), "random" function(): string (hex for the names of what is moved out of the
	 * way), "limit" function(): string (in place of reading max_execution_time back), "batch" (bytes of a batch
	 * of renames, in place of SwapRules::limit()), "remove" function( Maintenance $file, callable $confirm ): bool
	 * (in place of taking the maintenance file down), "verify" function( JobContext, array{key: string, nonce:
	 * string} ): true|string|array (in place of the checks, given the run's pass key and the one-time value of the
	 * self-check row: true passed; a string, the id of the check that failed (CHECKS), reverses the swap; an array
	 * is SiteCheck's result), "http" function( string $url, array $headers ): array (in place of http(), each request
	 * of the checks), "urls" function(): array (in place of check_urls(), where the checks go), "config_addresses" function():
	 * array{0: string|null, 1: string|null} (in place of what wp-config.php's WP_HOME and WP_SITEURL give
	 * check_urls(); null: not defined), "left" function(
	 * string $dir, callable $lease ): array (in place of JobActions::release_left()), "mu_dir" (the must-use plugins
	 * directory, in place of the site's; with "abspath" given and no "mu_dir", there is none: a stand-in for the
	 * WordPress directory never has the real site's must-use plugins written to), "users" function(): array{0:
	 * int|null, 1: int|null, 2: string, 3: string} (the user the process runs as and the WordPress directory's owner,
	 * then their names, in place of asking the system), "say" function( string $text ): void (in place of the
	 * terminal).
	 *
	 * @var array<string, mixed>
	 */
	private $parts;

	/**
	 * What the swap takes from the site it runs on (SwapHost): WordPress's by default.
	 *
	 * @var SwapHost
	 */
	private $host;

	/**
	 * Constructor.
	 *
	 * @param callable|null        $connect function(): Queries (tests); the site's own settings by default.
	 * @param array<string, mixed> $parts   See $parts.
	 * @param SwapHost|null        $host    What the swap takes from the site (a run made without WordPress gives its own).
	 */
	public function __construct( $connect = null, array $parts = array(), $host = null ) {
		$this->parts   = $parts;
		$this->host    = $host instanceof SwapHost ? $host : SwapHost::of_wordpress();
		$this->connect = is_callable( $connect ) ? $connect : static function (): Queries {
			try {
				$credentials = Credentials::from_wordpress();
			} catch ( Failure $e ) {
				throw new \RuntimeException( 'The database settings of this site cannot be read: ' . $e->getMessage() );
			}
			return ImportSession::open( $credentials );
		};
	}

	/**
	 * Step id.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * The maintenance file's mark a cursor carries (MarksSite): from the cursor start() returns, checkpointed before
	 * the file is first put up, on every cursor after it.
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return string|null
	 */
	public static function site_mark( array $cursor ) {
		$mark = (string) ( $cursor['mark'] ?? '' );
		return '' === $mark ? null : $mark;
	}

	/**
	 * The cursor an undone restore is swapped back in from (wp wpcheckpoint job redo, JobActions::redo(); or an answer
	 * to swap it back in, undone_asked()): "redo", a position of the untouched site, with the time of the undo it sets
	 * out from. That time stays on every cursor of the redo until it ends (redo_at()): a redo that does not stand ends
	 * undone as of that time (Undone::back()). Its JSON begins with the phase (JobRepository::cancel_redo() finds a redo
	 * that has not started by it).
	 *
	 * @param int    $attempt   The plan's attempt the swap was made by.
	 * @param string $mark      The job's maintenance file mark (Job::$site_mark).
	 * @param int    $undone_at The time of the undo.
	 * @return array<string, mixed>
	 */
	public static function redo_cursor( int $attempt, string $mark, int $undone_at ): array {
		return array(
			'phase'     => 'redo',
			'attempt'   => $attempt,
			'mark'      => $mark,
			'undone_at' => $undone_at,
		);
	}

	/**
	 * The time of the undo a redo's cursor sets out from, or 0 when the cursor is not a redo's (an undo's question
	 * about the site it put back holds the time of that undo, and is not a redo yet).
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return int
	 */
	public static function redo_at( array $cursor ): int {
		if ( 'undone_ask' === ( $cursor['phase'] ?? '' ) ) {
			return 0;
		}
		return isset( $cursor['undone_at'] ) && is_int( $cursor['undone_at'] ) ? max( 0, $cursor['undone_at'] ) : 0;
	}

	/**
	 * Whether a cursor is a redo before it changed the site ("redo", "redo_ask"), one given up after its maintenance
	 * file was up ("redo_stopped": the file down again), or an undo's question about the site it put back
	 * ("undone_ask"): the site is untouched there, and the job, queued, running, paused or failed, ends undone, never
	 * failed for good, once the time a redo can be made in runs out (JobRepository::reap()).
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return bool
	 */
	public static function before_redo( array $cursor ): bool {
		return in_array( (string) ( $cursor['phase'] ?? '' ), self::BEFORE_REDO, true ) && (int) ( $cursor['undone_at'] ?? 0 ) > 0;
	}

	/**
	 * How a restore that is undone again after a redo ended, by its cursor at the end: REDO_GIVEN_UP (before it changed
	 * the site, or with only its maintenance file up), REDO_REVERSED (swapped back out after its check found the site
	 * broken, or could not tell and the restore's policy said undo), REDO_ROLLED_BACK (stopped or interrupted, put
	 * back); '' for any other job, and for a redo put back as asked (wp wpcheckpoint job put-back: it ends as a
	 * put-back does).
	 *
	 * @param Job $job Job, as it ended.
	 * @return string
	 */
	public static function redo_outcome( Job $job ): string {
		if ( self::ID !== $job->step || Job::UNDONE !== $job->status || self::redo_at( $job->cursor ) <= 0 || self::putting_back( $job->cursor ) ) {
			return '';
		}
		if ( in_array( (string) ( $job->cursor['phase'] ?? '' ), array( 'redo', 'redo_ask', 'redo_stopped' ), true ) ) {
			return self::REDO_GIVEN_UP;
		}
		return in_array( (string) ( $job->cursor['reason'] ?? '' ), array( self::REVERSED, self::UNDONE ), true ) ? self::REDO_REVERSED : self::REDO_ROLLED_BACK;
	}

	/**
	 * The redo's keys of a cursor, to keep on the next one: the time of the undo it sets out from.
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return array<string, int>
	 */
	private static function redo_keys( array $cursor ): array {
		$at = self::redo_at( $cursor );
		return $at > 0 ? array( 'undone_at' => $at ) : array();
	}

	/**
	 * The site state a cursor stands for.
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return int|null
	 */
	public static function site_state( array $cursor ) {
		if ( ! isset( $cursor['phase'] ) ) {
			return null; // The empty cursor of a step that is done: the stored state stays.
		}
		if ( in_array( $cursor['phase'], self::CHANGING, true ) ) {
			return Job::SITE_CHANGING;
		}
		return in_array( $cursor['phase'], self::SWAPPED, true ) ? Job::SITE_SWAPPED : Job::SITE_UNTOUCHED;
	}

	/**
	 * Run.
	 *
	 * @param JobContext $context Context.
	 * @return StepResult
	 * @throws WorkLost When the temporary tables are not what the import left.
	 * @throws RetryFrom When the plan is not complete, or the site's directories moved (a retry checks again).
	 * @throws Cancelled When the swap was rolled back after a cancel was asked for.
	 */
	public function run( JobContext $context ): StepResult {
		$cursor = $context->cursor();
		if ( array() === $cursor && Job::SITE_UNTOUCHED !== $context->job()->site_state ) {
			// The empty cursor of a step that ended (the Runner writes it, then completes the job in a second write) on a
			// job that holds the site: the swap is over. Starting it again would find the site swapped and put it back.
			if ( Job::SITE_SWAPPED === $context->job()->site_state ) {
				return $this->completed( $context );
			}
			throw new \RuntimeException( 'The swap has no position recorded while the site is recorded as being changed; nothing was changed. The job row was changed: look at the site before you go on.' );
		}
		$db = call_user_func( $this->connect );
		try {
			$phase = (string) ( $cursor['phase'] ?? 'start' );
			if ( 'start' === $phase ) {
				$cursor = $this->start( $context, $db );
				if ( $this->host->multisite() ) {
					// For a run made without WordPress, which cannot tell the network (StateCarry's): kept in the options,
					// which outlive every cursor of the swap and a retry. Recorded before the checkpoint that moves on to
					// judge: a run that dies between the two starts again and records the same value again.
					$context->record( self::NETWORK_RECORD, $this->host->network_id() );
				}
				$context->checkpoint( $cursor, 3, __( 'Judging the backup\'s tables once more before the swap', 'wp-checkpoint' ) );
				$phase = 'judge';
			}
			if ( 'judge' === $phase ) {
				$cursor = $this->judge( $context, $cursor );
				if ( 'judge' === $cursor['phase'] ) {
					return StepResult::progress( $cursor, 4, __( 'Judging the backup\'s tables once more before the swap', 'wp-checkpoint' ) );
				}
				$context->checkpoint( $cursor, 5, __( 'Counting the restored tables once more before the swap', 'wp-checkpoint' ) );
				$phase = 'recount';
			}
			if ( 'recount' === $phase ) {
				$cursor = $this->recount( $context, $db, $cursor );
				if ( 'recount' === $cursor['phase'] ) {
					return StepResult::progress( $cursor, 10, __( 'Counting the restored tables once more before the swap', 'wp-checkpoint' ) );
				}
				$context->checkpoint( $cursor, 15, __( 'Getting ready for the swap', 'wp-checkpoint' ) );
				$phase = 'ready';
			}
			if ( 'ready' === $phase ) {
				$waiting = $this->ready( $context, $db, $cursor );
				if ( null !== $waiting ) {
					return $waiting;
				}
				return $this->swap( $context, $db, $cursor );
			}
			// From here to "reverse": a swap half made, or a direction recorded, is put back or gone on with without the
			// proof (SameData). A failure of it here would leave the site half swapped and held.
			if ( in_array( $phase, array( 'enter', 'dirs', 'carry' ), true ) ) {
				throw $this->roll_back( $context, $db, $cursor, self::INTERRUPTED );
			}
			if ( 'rename' === $phase ) {
				$entries = $this->entries( $context, $db, $cursor );
				if ( SwapRules::committed( $entries['tables'], $this->there( $db, $entries['tables'] ) ) ) {
					return $this->commit( $context, $db, $cursor );
				}
				throw $this->roll_back( $context, $db, $cursor, self::INTERRUPTED );
			}
			if ( 'rollback' === $phase ) {
				throw $this->roll_back( $context, $db, $cursor, (string) ( $cursor['reason'] ?? '' ) );
			}
			if ( 'reverse' === $phase ) {
				// Recorded as being swapped back out: the direction holds, whatever this run finds.
				throw $this->roll_back( $context, $db, $cursor, (string) ( $cursor['reason'] ?? self::REVERSED ) );
			}
			if ( 'rejudged' === $phase ) {
				// Recorded as untouched after the second judgement differed: the file comes down (again, if a run died
				// before), and the restore starts over at its preflight.
				$this->take_down( $context, $cursor );
				throw new RetryFrom( self::REJUDGED . ' ' . self::STOOD_DOWN, RestorePreflightStep::ID );
			}
			if ( 'undo' === $phase ) {
				return $this->start_undo( $context, $db, $cursor );
			}
			if ( 'redo' === $phase ) {
				return $this->redo( $context, $db, $cursor );
			}
			if ( 'redo_ask' === $phase ) {
				return $this->redo_asked( $context, $db, $cursor );
			}
			if ( 'redo_stopped' === $phase ) {
				// Given up with its maintenance file up (stop_redo()), recorded as untouched once the file was down: taking
				// it down again finds it gone (or this job's file put back by hand), and the job ends as given up.
				$this->take_down( $context, $cursor );
				throw $this->give_up_redo( $context, $cursor, __( 'Where the restore\'s tables and directories are, or the tables made since the undo, did not hold once the maintenance file was up.', 'wp-checkpoint' ) );
			}
			if ( 'undone_ask' === $phase ) {
				return $this->undone_asked( $context, $db, $cursor );
			}
			if ( 'carry_ask' === $phase ) {
				return $this->carry_asked( $context, $db, $cursor );
			}
			if ( 'restored' === $phase ) {
				// Recorded as put back while the file was held: only the end is left, nothing is renamed any more.
				throw $this->end_back( $context, $db, $cursor, '' );
			}
			if ( 'reverted' === $phase ) {
				// Recorded as untouched; the maintenance file comes down last (again, if a run died before).
				throw $this->end_back( $context, $db, $cursor, '' );
			}
			if ( 'committed' === $phase ) {
				return $this->after( $context, $db, $cursor );
			}
			if ( 'done' === $phase ) {
				// Recorded as swapped; the maintenance file comes down last (again, if a run died before).
				$this->loader_out( $context, $db, $cursor );
				$this->take_down( $context, $cursor );
				return $this->completed( $context );
			}
			throw new \RuntimeException( 'The position of the swap is not one this version wrote; the job row was changed. Nothing was changed by this run: look at the site before you go on.' ); // Not FINAL: the job may hold the site.
		} catch ( SwapPause $question ) {
			return $question->result();
		} finally {
			if ( $db instanceof ImportSession ) {
				$db->close();
			}
		}
	}

	/**
	 * The swap where a run is made without WordPress (WebSwapStep): only putting the site back, for what
	 * RollbackEligibility takes on, from where the cursor stands, as run() does it; anything else is left to WP-CLI.
	 * The decision to put the site back, and its reason, is written before anything is renamed (roll_back(),
	 * reverse()): a WP-CLI run that comes after goes on putting it back, not forward.
	 *
	 * @param JobContext $context Context.
	 * @return StepResult
	 * @throws \RuntimeException What ends the job (RetryFrom, Cancelled), as from run().
	 */
	public function put_back_here( JobContext $context ): StepResult {
		$cursor              = $context->cursor();
		list( $do, $reason ) = RollbackEligibility::judge( $cursor, $this->unverified_choice( $context, false ) );
		if ( RollbackEligibility::LEAVE === $do || ! $this->host->web() ) {
			return StepResult::leave( 'Only WP-CLI goes on with this swap.' );
		}
		$db = call_user_func( $this->connect );
		try {
			if ( RollbackEligibility::ROLL_BACK === $do ) {
				if ( '' === $reason ) {
					// From rename: every rename gone through is not a commit until it is recorded; a swap left there
					// for the grace period was abandoned, and is put back as one.
					$entries = $this->entries( $context, $db, $cursor );
					$reason  = SwapRules::committed( $entries['tables'], $this->there( $db, $entries['tables'] ) ) ? self::ABANDONED : self::INTERRUPTED;
				}
				throw $this->roll_back( $context, $db, $cursor, $reason );
			}
			if ( RollbackEligibility::REVERSE === $do ) {
				throw $this->reverse( $context, $db, $cursor, $reason, self::REVERSED === $reason ? (string) ( $cursor['check'] ?? '' ) : '' );
			}
			if ( RollbackEligibility::GO_ON === $do ) {
				throw $this->roll_back( $context, $db, $cursor, (string) ( $cursor['reason'] ?? '' ) );
			}
			throw $this->end_back( $context, $db, $cursor, '' );
		} catch ( SwapPause $question ) {
			return $question->result();
		} finally {
			if ( $db instanceof ImportSession ) {
				$db->close();
			}
		}
	}

	/**
	 * Whether the units of a rollback would rename nothing: every table and directory entry where the swap found it
	 * (SwapRules::table_back() and dir_back() empty for each, the units' own rules).
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  The cursor being turned back.
	 * @return bool
	 */
	private function nothing_to_put_back( JobContext $context, Queries $db, array $cursor ): bool {
		$entries = $this->entries( $context, $db, $cursor );
		$there   = $this->there( $db, $entries['tables'] );
		foreach ( $entries['tables'] as $entry ) {
			if ( array() !== SwapRules::table_back( $entry, $there, $this->stray_table( $context, $entry['live'] ) ) ) {
				return false;
			}
		}
		foreach ( $entries['dirs'] as $entry ) {
			if ( array() !== SwapRules::dir_back( $entry, $this->exists( $entry['live'] ), $this->exists( $entry['stage'] ), $this->exists( $entry['old'] ), $this->stray_dir( $entry ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A unit of a rollback found something to rename while the cursor says nothing was swapped: the record and what is
	 * there disagree, so the record goes (checkpointed at once, said in the log); the flush is not skipped.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  The rollback's cursor (by reference).
	 * @return void
	 */
	private function contradicts_nothing_swapped( JobContext $context, array &$cursor ): void {
		if ( empty( $cursor[ self::NOTHING_SWAPPED ] ) ) {
			return;
		}
		unset( $cursor[ self::NOTHING_SWAPPED ] );
		$context->checkpoint( $cursor, 90, $this->host->putting_back() );
		$context->logger()->warning( 'The rollback was recorded as having nothing to put back, but a unit found something to rename: the record is dropped, and the object cache will be flushed' );
	}

	/**
	 * This restore's maintenance file, when a cancel finds it: a job is cancelled only while the site is untouched
	 * (what the swap changed is put back by its own rollback, never by a cleanup), but a run that died between
	 * recording the site as untouched and taking the file down leaves it (let go: it lapses, but it is still there).
	 * Only the file with this job's mark goes; nothing else is released here (the plan's rows go with the job).
	 * Never throws.
	 *
	 * @param JobContext $context Context.
	 * @return void
	 * @throws NotHere When a run without WordPress cannot go on here (rethrown unchanged).
	 */
	public function cleanup( JobContext $context ): void {
		$cursor = $context->job()->cursor;
		if ( ! isset( $cursor['mark'] ) || ! is_string( $cursor['mark'] ) || '' === $cursor['mark'] ) {
			return;
		}
		try {
			$file = $this->maintenance( $cursor );
			// This restore's file only: a bare one (no data file names its restore) is the holder's to take down, and
			// this job's once it was recorded as untouched after it held the site (its file put up, then let go).
			$own = in_array( (string) ( $cursor['phase'] ?? '' ), array( 'reverted', 'rejudged' ), true );
			$this->loader_down( $context, $this->mu_dir(), null );
			if ( ( $own || ! $file->unnamed() ) && ! $file->remove( null, $this->log_merge( $context ) ) ) {
				$context->logger()->warning( 'The restore\'s maintenance file could not be taken down' );
			}
			if ( $file->left_unknown() ) {
				$context->logger()->warning( self::LEFT_UNKNOWN );
			}
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \Throwable $e ) {
			$context->logger()->warning( 'The restore\'s maintenance file could not be taken down', array( 'error' => $e->getMessage() ) );
		}
	}

	/**
	 * The first unit: the plan the check wrote, complete.
	 *
	 * @param JobContext $context Context.
	 * @param Queries    $db      Connection.
	 * @return array<string, mixed>
	 * @throws RetryFrom When the plan is not there whole (the check writes it again).
	 */
	private function start( JobContext $context, Queries $db ): array {
		$this->cli_only( 'start' );
		// Once more where the swap starts (the platform check proved it before anything was made): the swap renames over
		// this connection, and the row that says so is written through $wpdb. Here it stops a swap before the work of its
		// judging and counting; the proof that counts is the one right before the first change of the site (swap()), in
		// the tick that enters it, which may be a later one (a wait for someone else's maintenance file, a retry).
		SameData::prove( $db, $context->fence(), array( $context, 'confirm_lease' ), $this->parts['pause_ms'] ?? null );
		$work = $context->work_path();
		try {
			$file = ExportPlan::read( $work, RestoreFiles::SWAP_PLAN );
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \RuntimeException $e ) {
			throw new RetryFrom( 'The swap\'s plan is not in the work directory; the final check writes it again.', SwapCheckStep::ID );
		}
		$attempt = (int) ( $file['attempt'] ?? 0 );
		$count   = (int) ( $file['entries'] ?? -1 );
		$plan    = new SwapPlan( $db, $this->base_prefix() . SwapPlan::TABLE );
		if ( $attempt < 1 || $plan->complete_count( $context->job()->id, $attempt ) !== $count ) {
			throw new RetryFrom( 'The swap\'s plan is not complete as the final check recorded it; the final check writes it again.', SwapCheckStep::ID );
		}
		// One mark for the job, whatever the attempt: a held file of an earlier attempt somewhere else (a copy of the
		// site) carries it, and the row must keep saying it (Job::$site_mark) or nothing could tell that file again.
		$mark = (string) $context->job()->site_mark;
		return array(
			'phase'   => 'judge',
			'attempt' => $attempt,
			'mark'    => '' !== $mark ? $mark : Maintenance::new_mark(),
		);
	}

	/**
	 * Judge the backup's tables once more before anything is changed (the site is untouched): the usermeta table is
	 * walked again within the budget, the live tables listed, and the judgement compared with the one the preflight
	 * recorded. Another installation's tables or users that appeared or went since then would make the plan act on
	 * tables nobody was asked about.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor ("judge", with the walk's state when a tick before stopped in it).
	 * @return array<string, mixed> The cursor: still "judge" when the budget ran out, "recount" when it is the same.
	 * @throws RetryFrom When the judgement differs, or the preflight recorded none (the restore starts over there).
	 */
	private function judge( JobContext $context, array $cursor ): array {
		$this->cli_only( 'judge' );
		$work     = $context->work_path();
		$recorded = RestorePreflightStep::judged( $work );
		if ( null === $recorded ) {
			throw new RetryFrom( 'The preflight of this restore recorded no judgement of the backup\'s tables to compare with (its plan was written by another version); the swap was not started, and the site is as it was. A retry starts the restore over at its preflight.', RestorePreflightStep::ID );
		}
		$loaded  = RestorePreflightStep::load_plan( $work );
		$message = __( 'Judging the backup\'s tables once more before the swap', 'wp-checkpoint' );
		$walk    = RestorePreflightStep::search_usermeta(
			$context,
			isset( $cursor['meta'] ) && is_array( $cursor['meta'] ) ? $cursor['meta'] : null,
			$loaded['multisite'],
			static function ( array $meta ) use ( $context, $cursor, $message ): void {
				$cursor['meta'] = $meta;
				$context->checkpoint( $cursor, 4, $message );
			}
		);
		if ( ! $walk['done'] ) {
			$cursor['meta'] = $walk['meta'];
			return $cursor;
		}
		$now = $this->judgement( $loaded, $recorded['finals'], $walk['meta']['found'], $walk['meta']['over'] );
		if ( $now !== $recorded['judgement'] ) {
			$context->logger()->warning(
				'The backup\'s tables are judged otherwise than at the preflight',
				array(
					'then' => $recorded['judgement'],
					'now'  => $now,
				)
			);
			throw new RetryFrom( self::REJUDGED . ' The swap was not started, and the site is as it was.', RestorePreflightStep::ID );
		}
		return array(
			'phase'   => 'recount',
			'attempt' => $cursor['attempt'],
			'mark'    => $cursor['mark'],
			'i'       => 0,
			'key'     => null,
			'sum'     => 0,
		);
	}

	/**
	 * The judgement of the backup's tables now (IncomingTables::judgement()), with the live tables listed now and
	 * the given search of the usermeta table.
	 *
	 * @param array{plan: \WPCheckpoint\Restore\TablePlan, multisite: bool} $loaded   The plan file.
	 * @param string[]                                                      $finals   The final names the preflight judged.
	 * @param string[]                                                      $evidence What the search found, in hex.
	 * @param bool                                                          $over     Whether the search stopped at its limit.
	 * @return array{neighbour: string[], uncertain: string[], shared: string[], evidence: string[], over: bool}
	 */
	private function judgement( array $loaded, array $finals, array $evidence, bool $over ): array {
		$prefix = $loaded['plan']->site_prefix();
		$live   = ( new WpdbConnection() )->tables_with_prefix( $prefix )['tables'];
		return IncomingTables::judgement( $prefix, $loaded['multisite'], $live, $finals, SiteTables::core(), SiteTables::users(), SiteTables::usermeta(), $evidence, $over );
	}

	/**
	 * Count the temporary tables without transactions once more, a unit at a time within the budget (the first
	 * unit of a tick always runs).
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor.
	 * @return array<string, mixed> The cursor: still "recount" when the budget ran out, "ready" when done.
	 * @throws WorkLost When a table holds other rows than the import recorded.
	 */
	private function recount( JobContext $context, Queries $db, array $cursor ): array {
		$this->cli_only( 'recount' );
		$work    = $context->work_path();
		$loaded  = RestorePreflightStep::load_plan( $work );
		$ledger  = new Ledger( $db, TempTables::ledger( $context->job()->storage_token, $context->job()->id, (string) $loaded['random'] ), bin2hex( random_bytes( 16 ) ) );
		$counter = new TempTableCount(
			$db,
			$loaded['plan'],
			$ledger,
			$work,
			(int) ( $this->parts['rows'] ?? SwapCheckStep::SIZES['rows'] ),
			function ( string $point ): void {
				$this->at( 'recount_' . $point );
			},
			StateCarry::counted( $this->base_prefix(), $this->host->network_id() ),
			$context->fence()
		);
		while ( true ) {
			if ( ! $context->may_start_unit( self::UNIT_RECOUNT ) ) {
				return $cursor;
			}
			$started = $context->elapsed();
			$unit    = $counter->unit(
				array(
					'i'   => (int) $cursor['i'],
					'key' => is_array( $cursor['key'] ) ? array_map( 'strval', $cursor['key'] ) : null,
					'sum' => (int) $cursor['sum'],
				),
				false
			);
			$context->unit_took( self::UNIT_RECOUNT, $context->elapsed() - $started );
			if ( $unit['done'] ) {
				return array(
					'phase'   => 'ready',
					'attempt' => $cursor['attempt'],
					'mark'    => $cursor['mark'],
				);
			}
			$cursor['i']   = $unit['position']['i'];
			$cursor['key'] = $unit['position']['key'];
			$cursor['sum'] = $unit['position']['sum'];
			if ( $context->should_checkpoint( 0 ) ) {
				$context->checkpoint( $cursor, 10, __( 'Counting the restored tables once more before the swap', 'wp-checkpoint' ) );
			}
		}
	}

	/**
	 * Ready for the swap: no time limit, the site's directories where they were, no one else's maintenance file.
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor.
	 * @return StepResult|null A wait while someone else's maintenance file is in place; null when ready.
	 * @throws RetryFrom When a directory of the site moved since the files were staged.
	 * @throws TransientFailure When whether a maintenance file is there cannot be told.
	 * @throws \RuntimeException When this process keeps a time limit.
	 */
	private function ready( JobContext $context, Queries $db, array $cursor ): ?StepResult {
		$this->cli_only( 'ready' );
		HostFunctions::set_time_limit( 0 );
		$limit = isset( $this->parts['limit'] ) ? call_user_func( $this->parts['limit'] ) : ini_get( 'max_execution_time' );
		if ( '0' !== (string) $limit ) {
			throw new \RuntimeException( sprintf( 'This host keeps a time limit of %s seconds on WP-CLI that the restore cannot lift, and the swap must never be cut off halfway; it was not started, and the site is as it was. Run it where WP-CLI has no time limit (max_execution_time = 0).', (string) $limit ) );
		}
		$staging = RestoreFilesPreflightStep::staging( $context->work_path() );
		$now     = isset( $this->parts['site_dirs'] ) ? (array) call_user_func( $this->parts['site_dirs'] ) : ScanRoots::site_directories();
		clearstatcache( true );
		foreach ( (array) $staging['staged'] as $group ) {
			$was = (string) ( $staging['groups'][ $group ] ?? '' );
			if ( ! isset( $now[ $group ] ) || ! Paths::same_location( (string) $now[ $group ], $was ) ) {
				throw new RetryFrom( sprintf( 'The %1$s directory of the site moved since the restore staged its files (it was %2$s, it is %3$s now); the swap was not started, and the site is as it was. Put it back and retry, or start the restore again.', $group, $was, (string) ( $now[ $group ] ?? '?' ) ), SwapCheckStep::ID );
			}
		}
		$this->check_plan( $context, $db, $cursor, $staging );
		$file  = $this->maintenance( $cursor );
		$state = $file->state();
		$left  = null;
		if ( Maintenance::OTHER === $state ) {
			$left = $this->release_left( $context );
			if ( JobActions::LEFT_GONE === $left['outcome'] ) {
				$context->logger()->info( sprintf( 'The maintenance file left by restore job %d, which has ended, was taken down', $left['id'] ) );
				$state = $file->state();
			}
		}
		if ( Maintenance::UNKNOWN === $state ) {
			throw new TransientFailure( 'Whether a maintenance file is in place cannot be told; the swap waits.' );
		}
		if ( Maintenance::OTHER === $state ) {
			$context->logger()->info( 'Another maintenance file is in place; the swap waits for it to go' );
			return self::waits_for_file( $context, $cursor, self::other_file( $left ), self::other_file_detail( $left ) );
		}
		if ( Maintenance::BARE === $state ) {
			// This plugin's code with no data file of its form: it names no restore (this one's would, from its first
			// write on), so it is not this restore's to take over or to take down.
			$context->logger()->info( 'A maintenance file of this plugin\'s without its data file is in place; the swap waits for it to go' );
			return self::waits_for_file(
				$context,
				$cursor,
				__( 'A WP Checkpoint maintenance file without its data file is in the WordPress directory; the swap waits until it is gone.', 'wp-checkpoint' ),
				'The data file that names its restore (.wpcheckpoint-maintenance.php) is missing or was changed. If wp wpcheckpoint job list shows no restore that holds this site, remove .maintenance from the WordPress directory.'
			);
		}
		return null;
	}

	/**
	 * Wait for a maintenance file that is not this restore's to go: the job's message says what it waits for in a few
	 * words, and the job log what to do about it, once each time the reason changes (when the message stored is not
	 * already this one).
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor.
	 * @param string               $head    The job's message.
	 * @param string               $detail  What the job log says of it.
	 * @return StepResult
	 */
	private static function waits_for_file( JobContext $context, array $cursor, string $head, string $detail ): StepResult {
		if ( $context->job()->progress_message !== $head ) {
			$context->logger()->info( 'What the swap waits for: ' . $detail );
		}
		return StepResult::wait( 60, $cursor, $head );
	}

	/**
	 * Take down the maintenance file an earlier restore left, when its job has ended (JobActions::release_left()).
	 *
	 * @param JobContext $context Context.
	 * @return array{outcome: string, id: int}
	 */
	private function release_left( JobContext $context ): array {
		$dir   = (string) ( $this->parts['abspath'] ?? ABSPATH );
		$lease = array( $context, 'confirm_lease' );
		return isset( $this->parts['left'] )
			? (array) call_user_func( $this->parts['left'], $dir, $lease )
			: \WPCheckpoint\Plugin::instance()->job_actions()->release_left( $dir, $lease );
	}

	/**
	 * What the swap waits for while another maintenance file is in place.
	 *
	 * @param array{outcome: string, id: int}|null $left What release_left() found (null: not asked).
	 * @return string
	 */
	private static function other_file( ?array $left ): string {
		$outcome = null === $left ? '' : $left['outcome'];
		if ( JobActions::LEFT_NO_JOB === $outcome ) {
			return __( 'A maintenance file of a WP Checkpoint restore no job here recorded is in the WordPress directory; the swap waits until it is gone.', 'wp-checkpoint' );
		}
		if ( JobActions::LEFT_NOT_ENDED === $outcome ) {
			/* translators: %d: job id. */
			return sprintf( __( 'The maintenance file of restore job %d, which has not ended, is in the WordPress directory; the swap waits until it is gone.', 'wp-checkpoint' ), $left['id'] );
		}
		if ( JobActions::LEFT_STAYS === $outcome ) {
			/* translators: %d: job id. */
			return sprintf( __( 'The maintenance file left by restore job %d, which has ended, could not be taken down; the swap tries again.', 'wp-checkpoint' ), $left['id'] );
		}
		return __( 'Another maintenance file is in the WordPress directory (an update, or one that stopped); the swap waits until it is gone.', 'wp-checkpoint' );
	}

	/**
	 * What the job log says of the maintenance file the swap waits for (other_file()): where it is, and what to do.
	 *
	 * @param array{outcome: string, id: int}|null $left What release_left() found (null: not asked).
	 * @return string
	 */
	private static function other_file_detail( ?array $left ): string {
		$outcome = null === $left ? '' : $left['outcome'];
		if ( JobActions::LEFT_NO_JOB === $outcome ) {
			return 'The maintenance file (.maintenance in the WordPress directory) may have been copied from another site. If wp wpcheckpoint job list shows no restore that holds this site, remove that file.';
		}
		if ( JobActions::LEFT_NOT_ENDED === $outcome ) {
			return sprintf( 'Restore job %1$d, whose maintenance file (.maintenance in the WordPress directory) this is, has not ended, still holds the site, or is being run. wp wpcheckpoint job status %1$d says what to do.', $left['id'] );
		}
		if ( JobActions::LEFT_STAYS === $outcome ) {
			return sprintf( 'The maintenance file restore job %d left (.maintenance in the WordPress directory) could not be taken down; it is tried again each time.', $left['id'] );
		}
		return 'Another maintenance file is in the WordPress directory (.maintenance): an update in progress, or one left by an update that stopped. If nothing is being updated, remove that file.';
	}

	/**
	 * The swap, in this tick: the directories, this plugin's state, the tables; rolled back in this tick when
	 * anything stops it before it is made.
	 *
	 * A redo (redo_at(): its cursor holds the time of the undo it sets out from) goes the same way with four
	 * differences: the write that records "enter" requires no cancel requested (JobRepository::save_progress(): a cancel
	 * that landed after the run's start, which redo() checks, gives it up there, RedoCancelled); the backup's tables are
	 * not judged again (the copy was the live site); with the maintenance file up, where the plan's entries are and the
	 * tables made since are checked once more (Redo::still_in_place(); not holding, it is given up: stop_redo()); and
	 * this plugin's state is carried before anything is renamed (carry_in(): a carry that fails leaves nothing to put
	 * back). What stops a redo before "enter" gives it up (give_up_redo()), the site as the undo left it.
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor ("ready", "redo").
	 * @return StepResult
	 * @throws \RuntimeException When the old directories' places cannot be made (nothing changed yet).
	 */
	private function swap( JobContext $context, Queries $db, array $cursor ): StepResult {
		$this->cli_only( 'swap' );
		$redo = self::redo_at( $cursor );
		try {
			$entries = $this->entries( $context, $db, $cursor );
			foreach ( $entries['dirs'] as $entry ) {
				$parent = dirname( $entry['old'] );
				if ( $entry['had_live'] && ! is_dir( $parent ) && ! @mkdir( $parent, 0755, true ) && ! is_dir( $parent ) ) {
					throw new \RuntimeException( sprintf( 'The place for the site\'s own %s in the staging root could not be made; the swap was not started, and the site is as it was.', basename( $entry['live'] ) ) );
				}
			}
			$carry = $this->carry_tables( $entries['tables'] );
		} catch ( LockLost $e ) {
			throw $e;
		} catch ( StaleJob $e ) {
			throw $e;
		} catch ( TransientFailure $e ) {
			throw $e;
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \RuntimeException $e ) {
			if ( $redo <= 0 ) {
				throw $e;
			}
			throw $this->give_up_redo( $context, $cursor, $e->getMessage() );
		}
		$file   = $this->maintenance( $cursor );
		$base   = array(
			'attempt' => $cursor['attempt'],
			'mark'    => $cursor['mark'],
		) + self::redo_keys( $cursor ) + array_intersect_key( $cursor, array( 'carry' => true ) );
		$cursor = array( 'phase' => 'enter' ) + $base;
		// Right before the first change of the site (the write that records it as entered, then the maintenance file):
		// where the swap started (start()), or the redo (redo()), may be a wait or a failure and days ago. Not read fails
		// the job where it is, nothing changed, for a retry that comes back here. The ticks after this one do not prove it
		// again: the site is entered then.
		SameData::prove( $db, $context->fence(), array( $context, 'confirm_lease' ), $this->parts['pause_ms'] ?? null, $redo > 0 ? sprintf( SameData::CANCEL_REDO, $context->job()->id ) : '' );
		try {
			$context->checkpoint( $cursor, 20, __( 'Swapping in the restored site', 'wp-checkpoint' ) );
		} catch ( RedoCancelled $e ) {
			throw $this->give_up_redo( $context, $cursor, __( 'It was cancelled.', 'wp-checkpoint' ) );
		}
		$mark = $cursor['mark'];
		try {
			$guard = null;
			$this->at( 'entered' );
			$file = $this->web_files( $context, $cursor );
			$file->put( $this->now(), array( $context, 'confirm_lease' ) );
			$this->at( 'maintenance' );
			if ( $redo > 0 ) {
				$why = $this->redo_gate()->still_in_place( $context->job(), array_merge( $entries['tables'], $entries['dirs'] ), $db );
				if ( '' !== $why ) {
					throw $this->stop_redo( $context, $cursor, $why );
				}
				$this->at( 'redo_rechecked' );
				$guard = $this->carry_in( $context, $db, $base, $carry, $file );
			} else {
				// Once more before the first rename, the live tables only (the usermeta table was walked in this attempt's
				// judge phase, and that judgement was the preflight's): the site's only change so far is the maintenance file.
				$recorded = RestorePreflightStep::judged( $context->work_path() );
				$loaded   = RestorePreflightStep::load_plan( $context->work_path() );
				if ( null === $recorded || $this->judgement( $loaded, $recorded['finals'], $recorded['judgement']['evidence'], $recorded['judgement']['over'] ) !== $recorded['judgement'] ) {
					throw new IncomingChanged( self::REJUDGED );
				}
			}
			foreach ( $entries['dirs'] as $i => $entry ) {
				$cursor = array( 'phase' => 'dirs' ) + $base + array(
					'i'    => $i,
					'step' => 'a',
				);
				$context->checkpoint( $cursor, 25, __( 'Swapping in the restored files', 'wp-checkpoint' ) );
				$file->hold( array( $context, 'confirm_lease' ) ); // Held from the first change of the site on.
				if ( $entry['had_live'] ) {
					$this->rename( $context, $entry['live'], $entry['old'] );
					$this->at( 'dir_aside' );
					$cursor['step'] = 'b';
					$context->checkpoint( $cursor, 25, __( 'Swapping in the restored files', 'wp-checkpoint' ) );
					$this->at( 'dir_aside_recorded' );
					$file->hold( array( $context, 'confirm_lease' ) );
				}
				if ( $this->exists( $entry['live'] ) ) {
					// Made since the plan (or since its live one moved aside): a rename would replace a file or an
					// empty directory without a word.
					throw new \RuntimeException( sprintf( 'Something is at %s that was not there when the swap planned to put the restored copy there.', $entry['live'] ) );
				}
				$this->rename( $context, $entry['stage'], $entry['live'] );
				$this->at( 'dir_in' );
			}
			if ( $redo <= 0 ) {
				$cursor = array( 'phase' => 'carry' ) + $base;
				$context->checkpoint( $cursor, 50, __( 'Carrying this plugin\'s own settings into the restored site', 'wp-checkpoint' ) );
				$file->hold( array( $context, 'confirm_lease' ) );
				if ( null !== $carry ) {
					$guard = $this->state_carry( $db );
					$guard->carry( $carry['live_options'], $carry['temp_options'], $carry['live_meta'], $carry['temp_meta'], $context->fence() );
				}
				$this->at( 'carried' );
			}
			$cursor = array( 'phase' => 'carry' ) + $base; // Where rename_tables() takes its keys from.
			$this->rename_tables( $context, $db, $cursor, $entries['tables'], $guard, $carry );
		} catch ( LockLost $e ) {
			throw $e; // The run that takes the job over rolls back.
		} catch ( StaleJob $e ) {
			throw $e;
		} catch ( SwapPause $e ) {
			throw $e; // A redo asks how to go on after its carry failed (carry_in()): nothing was renamed.
		} catch ( Undone $e ) {
			throw $e; // A redo given up with its file up (stop_redo()): the file down, the site recorded as untouched.
		} catch ( IncomingChanged $e ) {
			// Nothing renamed, the maintenance file the only change: it comes down first, then the site is recorded as
			// untouched (a run that dies between the two finds the site entering and puts it back; one that dies after
			// takes the file down again), then the restore starts over at its preflight. Never the rollback.
			$context->logger()->warning( 'The backup\'s tables are judged otherwise than at the preflight; the swap stops before it renames anything' );
			$this->take_down( $context, $cursor );
			$this->at( 'judge_file_down' );
			$cursor = array(
				'phase' => 'rejudged',
				'mark'  => $mark,
			);
			$context->checkpoint( $cursor, 20, __( 'The swap stopped before it changed the site', 'wp-checkpoint' ) );
			$this->at( 'judge_recorded' );
			throw new RetryFrom( self::REJUDGED . ' ' . self::STOOD_DOWN, RestorePreflightStep::ID );
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \Throwable $e ) {
			$context->logger()->warning( 'The swap stopped', array( 'error' => $e->getMessage() ) );
			// The reason goes with the rollback's cursor, its words only with this run: a rollback in more than one run
			// (roll_back()) ends with the reason's text, so the tables' lock is a reason of its own.
			throw $this->roll_back( $context, $db, $cursor, $e instanceof TablesBusy ? self::BUSY : self::STOPPED, self::reason( $e ) );
		}
		// Made only by the evidence: a listing that cannot be read is waited out, and the next tick decides from
		// what is there then (the cursor says the renames were under way).
		if ( ! SwapRules::committed( $entries['tables'], $this->there( $db, $entries['tables'] ) ) ) {
			throw $this->roll_back( $context, $db, $cursor, self::INCOMPLETE );
		}
		$context->logger()->info( 'The restored site is in place' );
		return $this->commit( $context, $db, $cursor );
	}

	/**
	 * A redo's carry of this plugin's own state, the maintenance file held and nothing renamed yet ("carry"): the live
	 * options (and a network's sitemeta) carried into the restored copy (StateCarry::carry()), so that the swap back in
	 * keeps what the plugin wrote since the undo. A failure of the moment (TransientFailure) is tried again in this run
	 * after the waits of CARRY_RETRIES, the lease confirmed and the file held before each try; still failing, it is
	 * thrown as a failure that stops the swap (swap() rolls it back: undone again as of the undo, nothing renamed). It
	 * never waits across runs with the site in maintenance mode (2026-11-02). Any other failure asks how to go on
	 * (ask_redo_carry()).
	 *
	 * Answered to go on without it ("carry" is "skip"): nothing is carried, after the rows that would be lost are read
	 * again and found to be the ones the question listed (the file held, they no longer change); other rows, and the
	 * answer is void: asked again with them.
	 *
	 * @param JobContext                                                                                             $context Context.
	 * @param Queries                                                                                                $db      Connection.
	 * @param array<string, mixed>                                                                                   $base    The cursor's attempt, mark, undone_at (and carry).
	 * @param array{live_options: string, temp_options: string, live_meta: string|null, temp_meta: string|null}|null $carry   The tables carried.
	 * @param Maintenance                                                                                            $file    The maintenance file.
	 * @return StateCarry|null The carry, for the first rename (StateCarry::guard()), when the options are replaced.
	 * @throws SwapPause When it asks.
	 * @throws \RuntimeException When the carry still failed for a moment after every try.
	 */
	private function carry_in( JobContext $context, Queries $db, array $base, $carry, Maintenance $file ) {
		$this->cli_only( 'carry_in' );
		$cursor = array( 'phase' => 'carry' ) + $base;
		$context->checkpoint( $cursor, 30, __( 'Carrying this plugin\'s own settings into the restored site', 'wp-checkpoint' ) );
		$file->hold( array( $context, 'confirm_lease' ) );
		if ( null === $carry ) {
			return null;
		}
		$guard = $this->state_carry( $db );
		if ( 'skip' === ( $base['carry'] ?? '' ) ) {
			$names = $this->carried_names( $db, $carry['live_options'], $carry['live_meta'] );
			$asked = $this->redo_carry_names( $context );
			if ( $names !== $asked ) {
				$context->logger()->warning(
					'The rows of WP Checkpoint that the redo would not carry are not the ones it asked about any more: the answer is void, and it asks again',
					array(
						'asked' => $asked,
						'now'   => $names,
					)
				);
				throw new SwapPause( $this->ask_redo_carry( $context, $cursor, __( 'The rows that would be lost changed since the question was asked.', 'wp-checkpoint' ), $names ) );
			}
			$context->logger()->warning( 'This plugin\'s own settings written since the undo were not carried into the restored copy, as chosen', array( 'names' => $names ) );
			return $guard;
		}
		$tries = 0;
		while ( true ) {
			try {
				$guard->carry( $carry['live_options'], $carry['temp_options'], $carry['live_meta'], $carry['temp_meta'], $context->fence() );
				break;
			} catch ( LockLost $e ) {
				throw $e;
			} catch ( StaleJob $e ) {
				throw $e;
			} catch ( TransientFailure $e ) {
				if ( $tries >= count( self::CARRY_RETRIES ) ) {
					$context->logger()->warning( 'This plugin\'s own settings could not be carried into the restored copy, failing for a moment every time', array( 'tries' => $tries + 1 ) );
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the job's error, through the Runner's redaction.
					throw new \RuntimeException( sprintf( 'This plugin\'s own settings could not be carried into the restored copy through %1$d tries: %2$s', $tries + 1, $e->getMessage() ) );
				}
				$this->sleep( self::CARRY_RETRIES[ $tries ] );
				++$tries;
				$this->at( 'redo_carry_retry' );
				$file->hold( array( $context, 'confirm_lease' ) );
			} catch ( NotHere $e ) {
				throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
			} catch ( \Throwable $e ) {
				throw new SwapPause( $this->ask_redo_carry( $context, $cursor, get_class( $e ) . ': ' . $e->getMessage(), $this->carried_names( $db, $carry['live_options'], $carry['live_meta'] ) ) );
			}
		}
		$this->at( 'redo_carried' );
		$context->logger()->info( 'This plugin\'s own settings were carried into the restored copy' );
		return $guard;
	}

	/**
	 * Ask how a redo goes on whose carry failed (or whose list of rows that would be lost changed), before anything was
	 * renamed: why and the rows written to the work directory (RestoreFiles::REDO_CARRY) first, then the maintenance
	 * file taken down, then the position recorded ("redo_ask": the site untouched). The file comes down first: the other
	 * way round, a run that died between the two would leave a held file of a job recorded as untouched; this way it
	 * finds "carry" and puts back what is there (nothing), as for a run that died in it.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor ("carry").
	 * @param string               $why     Why it asks.
	 * @param string[]|null        $names   carried_names().
	 * @return StepResult
	 */
	private function ask_redo_carry( JobContext $context, array $cursor, string $why, $names ): StepResult {
		$this->cli_only( 'ask_redo_carry' );
		ExportPlan::write(
			$context->work_path(),
			RestoreFiles::REDO_CARRY,
			array(
				'reason' => $why,
				'names'  => $names,
			)
		);
		$this->take_down( $context, $cursor );
		$this->at( 'redo_carry_down' );
		$cursor = array(
			'phase'     => 'redo_ask',
			'attempt'   => $cursor['attempt'],
			'mark'      => $cursor['mark'],
			'undone_at' => self::redo_at( $cursor ),
			'ask'       => $this->random(), // This asking: an answer counts only when it was given to it (answered()).
		);
		$context->checkpoint( $cursor, 20, __( 'Waiting for your decision on 1 question', 'wp-checkpoint' ) );
		$this->at( 'redo_ask_recorded' );
		$context->logger()->warning(
			'This plugin\'s own settings could not be carried into the restored copy; the redo asks how to go on, the site open as the undo left it',
			array(
				'reason' => $why,
				'names'  => $names,
			)
		);
		return $this->redo_question( $context, $cursor, $names );
	}

	/**
	 * The question of "redo_ask" (the maintenance file taken down first, again if a run died before).
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor ("redo_ask").
	 * @param string[]|null        $names   The rows that would be lost, or null (cannot be read).
	 * @return StepResult
	 */
	private function redo_question( JobContext $context, array $cursor, $names ): StepResult {
		$this->take_down( $context, $cursor );
		$this->at( 'redo_asked' );
		return RestoreAsk::ask(
			$context,
			$cursor,
			array(
				array(
					'id'      => self::REDO_CARRY_QUESTION,
					'kind'    => self::REDO_CARRY_KIND,
					'count'   => null === $names ? 0 : count( $names ),
					'file'    => RestoreFiles::REDO_CARRY,
					'choices' => array( self::REDO, RestoreJob::KEEP ),
				),
			),
			__( 'Waiting for your decision on 1 question', 'wp-checkpoint' )
		);
	}

	/**
	 * The rows the redo's question listed (RestoreFiles::REDO_CARRY, as carried_names() read them: sorted), or null when
	 * it said they could not be read.
	 *
	 * @param JobContext $context Context.
	 * @return string[]|null
	 * @throws TransientFailure When the file cannot be read now: the answer is acted on only as the question was asked.
	 */
	private function redo_carry_names( JobContext $context ) {
		try {
			$read = ExportPlan::read( $context->work_path(), RestoreFiles::REDO_CARRY );
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \RuntimeException $e ) {
			throw new TransientFailure( 'What the redo\'s question listed cannot be read now: ' . $e->getMessage() );
		}
		return is_array( $read['names'] ?? null ) ? array_map( 'strval', $read['names'] ) : null;
	}

	/**
	 * The swap is made: recorded first, while the maintenance file is still held (from here on nothing is renamed,
	 * whatever is found later), then what follows it: the cache flushed behind the held file, then the file let go.
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor (its attempt and mark).
	 * @return StepResult
	 */
	private function commit( JobContext $context, Queries $db, array $cursor ): StepResult {
		$this->cli_only( 'commit' );
		$cursor = array(
			'phase'   => 'committed',
			'attempt' => $cursor['attempt'],
			'mark'    => $cursor['mark'] ?? '',
			'post'    => 'cache',
		) + self::redo_keys( $cursor );
		$context->checkpoint( $cursor, 85, __( 'The restored site is in place', 'wp-checkpoint' ) );
		$this->at( 'committed' );
		return $this->after( $context, $db, $cursor );
	}

	/**
	 * The tables in batches, each recorded before it is sent; the first only when this plugin stays active.
	 *
	 * @param JobContext                                                                                             $context Context.
	 * @param Queries                                                                                                $db      Connection.
	 * @param array<string, mixed>                                                                                   $cursor  Cursor (updated for each batch).
	 * @param array<int, array{seq: int, kind: string, live: string, stage: string, old: string, had_live: bool}>    $tables  Table entries.
	 * @param StateCarry|null                                                                                        $guard   The carry, when the options are replaced.
	 * @param array{live_options: string, temp_options: string, live_meta: string|null, temp_meta: string|null}|null $carry The tables carried.
	 * @return void
	 */
	private function rename_tables( JobContext $context, Queries $db, array &$cursor, array $tables, $guard, $carry ): void {
		$this->cli_only( 'rename_tables' );
		$db->run( 'SET SESSION lock_wait_timeout = ' . self::LOCK_WAIT );
		$batches = SwapRules::batches( $tables, isset( $this->parts['batch'] ) ? (int) $this->parts['batch'] : SwapRules::limit( $this->packet( $db ) ) );
		$file    = $this->maintenance( $cursor );
		foreach ( $batches as $k => $batch ) {
			$cursor = array(
				'phase'   => 'rename',
				'attempt' => $cursor['attempt'],
				'mark'    => $cursor['mark'],
				'batch'   => $k,
				'batches' => count( $batches ),
			) + self::redo_keys( $cursor );
			$context->checkpoint( $cursor, 60, __( 'Swapping in the restored tables', 'wp-checkpoint' ) );
			$file->hold( array( $context, 'confirm_lease' ) );
			$this->at( 'batch_recorded' );
			$send = function () use ( $context, $db, $batch ): void {
				$this->send( $context, $db, $batch['sql'] );
			};
			if ( 0 === $k && null !== $guard && null !== $carry ) {
				$guard->guard( $carry['temp_options'], $carry['temp_meta'], $send );
			} else {
				$send();
			}
			$this->at( 'batch_sent' );
		}
	}

	/**
	 * Send a RENAME, retried after a lock wait (each try right after a lease check).
	 *
	 * @param JobContext $context Context.
	 * @param Queries    $db      Connection.
	 * @param string     $sql     Statement.
	 * @return void
	 * @throws TablesBusy When the tables stayed locked through every retry.
	 */
	private function send( JobContext $context, Queries $db, string $sql ): void {
		$this->cli_only( 'send' );
		$tries = 0;
		while ( true ) {
			try {
				$context->confirm_lease();
				$db->run( $sql );
				return;
			} catch ( TransientFailure $e ) {
				if ( 1205 !== $e->getCode() ) {
					throw $e;
				}
				if ( $tries >= count( self::RETRIES ) ) {
					throw new TablesBusy( sprintf( 'The database is busy: the tables stayed locked by other work through %d tries.', $tries + 1 ) );
				}
				$this->sleep( self::RETRIES[ $tries ] );
				++$tries;
			}
		}
	}

	/**
	 * Before a unit of a rollback (roll_back()): JobContext::may_start_unit() decides (the first unit of the tick goes;
	 * a later one only while the time left covers the slowest rollback unit, of this tick or the last tick that ran one, with its
	 * margin). Otherwise the run stops here: the cursor counts the units done ("back", so the run is seen to have made progress) and the step
	 * returns progress (SwapPause); the next run takes the rollback up again from what is there. A unit slower than
	 * the whole budget does not fail the job, as it would elsewhere: the site is being put back, and the next run goes
	 * on with the next unit.
	 *
	 * A try of a rollback's RENAME takes at most LOCK_WAIT (send_back()); that is the kind's estimate while it was
	 * never measured (a directory's renames wait for no lock, though nothing bounds them); a wait owed before it ($wait, between two tries)
	 * must fit the time left too.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  The rollback's cursor.
	 * @param array{units: int}    $back    This run's units.
	 * @param float                $wait    Seconds owed before the unit starts.
	 * @param string               $kind    Its kind (UNIT_BACK, UNIT_CARRY), whose estimate before it is measured is
	 *                                      LOCK_WAIT either way.
	 * @return float When the unit started (JobContext::elapsed()).
	 * @throws SwapPause When the run stops before the unit.
	 */
	private function unit_back( JobContext $context, array $cursor, array $back, float $wait = 0.0, string $kind = self::UNIT_BACK ): float {
		if ( ! $context->may_start_unit( $kind, (float) self::LOCK_WAIT, $wait ) ) {
			$cursor['back'] = (int) ( $cursor['back'] ?? 0 ) + $back['units'];
			$this->at( 'back_paused' );
			throw new SwapPause( StepResult::progress( $cursor, 95, $this->host->putting_back() ) );
		}
		return $context->elapsed();
	}

	/**
	 * One entry's RENAME of a rollback, one try a unit (unit_back(): at most LOCK_WAIT, the session's lock wait). A try
	 * that waited out the lock renames nothing; the cursor records the tries ("busy"), the entry they are of
	 * ("busy_for", its plan sequence number) and when the next may start ("busy_after", after the wait of
	 * SwapStep::RETRIES), checkpointed; the next try is a unit of its own, in this tick when the time left covers the
	 * wait and the try, else in a later one. Tries recorded for another entry are not this one's: it starts its own
	 * (so a run killed after an entry went through never hands its count to the next). Tries spent (as many as send()
	 * makes): in WP-CLI they are cleared, checkpointed, and the rollback fails as the database being busy, the site
	 * held, and a retry of the job, or a run that takes it over after the tries were spent, starts its own tries (a run
	 * that takes it over while tries remain goes on from those recorded); in a run without WordPress the job is left
	 * as it is, held up (held_up()), the tries as recorded.
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param string               $rename  The entry's RENAME statement.
	 * @param int                  $seq     The entry's plan sequence number.
	 * @param array<string, mixed> $cursor  The rollback's cursor (its tries, by reference).
	 * @param array{units: int}    $back    This run's units (by reference).
	 * @return void
	 * @throws SwapPause When the run stops before a try.
	 * @throws TablesBusy When the tables stayed locked through every try (WP-CLI; a run without WordPress leaves the job,
	 *                    held up: held_up()).
	 * @throws TransientFailure When the RENAME failed for a moment otherwise (the rollback goes on later).
	 */
	private function send_back( JobContext $context, Queries $db, string $rename, int $seq, array &$cursor, array &$back ): void {
		if ( ! isset( $cursor['busy_for'] ) || $seq !== (int) $cursor['busy_for'] ) {
			unset( $cursor['busy'], $cursor['busy_after'], $cursor['busy_for'] ); // Another entry's tries, or none.
		}
		while ( true ) {
			// What is owed is never more than the longest wait between tries (a clock that went back would make it more).
			$owed = min( max( self::RETRIES ), max( 0, (int) ( $cursor['busy_after'] ?? 0 ) - $this->now() ) );
			$this->unit_back( $context, $cursor, $back, (float) $owed );
			if ( $owed > 0 ) {
				$this->sleep( $owed );
			}
			$started = $context->elapsed(); // The try's own time, not the wait before it (counted apart).
			try {
				$context->confirm_lease();
				$db->run( $rename );
				$this->unit_done( $context, $back, $started );
				unset( $cursor['busy'], $cursor['busy_after'], $cursor['busy_for'] ); // As stored, they name this entry: not the next one's.
				return;
			} catch ( TransientFailure $e ) {
				if ( 1205 !== $e->getCode() ) {
					throw $e;
				}
				$this->unit_done( $context, $back, $started );
				$tries = (int) ( $cursor['busy'] ?? 0 ) + 1;
				if ( $tries > count( self::RETRIES ) ) {
					if ( $this->host->web() ) {
						throw $this->held_up( $context, $seq, $tries );
					}
					// The tries are this run's: a retry of the job starts its own (the cursor is kept for it).
					unset( $cursor['busy'], $cursor['busy_after'], $cursor['busy_for'] );
					$context->checkpoint( $cursor, 95, $this->host->putting_back() );
					throw new TablesBusy( sprintf( 'The database is busy: the tables stayed locked by other work through %d tries.', $tries ) );
				}
				$cursor['busy']       = $tries;
				$cursor['busy_for']   = $seq;
				$cursor['busy_after'] = $this->now() + self::RETRIES[ $tries - 1 ];
				$context->checkpoint( $cursor, 95, $this->host->putting_back() );
				$this->at( 'back_busy' );
			}
		}
	}

	/**
	 * In a run made without WordPress, a rollback's tries spent (a RENAME's, or the carry back's): not failed (a failed
	 * job holds the site until WP-CLI retries it), left to WP-CLI as it is, held up, so that the next such run comes
	 * later (WebPace). Nothing is written: the tries stay as last checkpointed, so each later run makes one more try
	 * (WP-CLI too, which then fails as the database being busy and clears them for its retry); the count is said in the
	 * job's log.
	 *
	 * @param JobContext $context Context.
	 * @param int        $seq     The entry the tries are of ("busy_for"; CARRY_SEQ for the carry back).
	 * @param int        $tries   The tries, this one with them.
	 * @return SwapPause
	 */
	private function held_up( JobContext $context, int $seq, int $tries ): SwapPause {
		$context->logger()->warning(
			'The database is busy: the tables stayed locked through every try; left to WP-CLI, held up',
			array(
				'busy_for' => $seq,
				'tries'    => $tries,
			)
		);
		return new SwapPause( StepResult::held_up( sprintf( 'The database is busy: the locks stayed taken through %d tries.', $tries ) ) );
	}

	/**
	 * After a unit of a rollback: counted for this run, and its time told (JobContext::unit_took()).
	 *
	 * @param JobContext        $context Context.
	 * @param array{units: int} $back    This run's units.
	 * @param float             $started When it started.
	 * @param string            $kind    Its kind.
	 * @return void
	 */
	private function unit_done( JobContext $context, array &$back, float $started, string $kind = self::UNIT_BACK ): void {
		++$back['units'];
		$context->unit_took( $kind, $context->elapsed() - $started );
	}

	/**
	 * Put the site back from what is there: the tables, then the directories, in reverse plan order; the
	 * maintenance file taken down; then the job ends (failed, a retry starting at the final check; or
	 * cancelled). In bounded units (unit_back()): a run whose budget is spent stops between two and returns progress,
	 * and the next run (WP-CLI's: the swap step is CliOnly) goes on from what is there.
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor.
	 * @param string               $reason  Why: one of REASONS (the cursor keeps only that).
	 * @param string               $detail  Why in words, for this tick's error (another tick says the reason's text).
	 * @return \RuntimeException What ends the job, for the caller to throw (ended()).
	 * @throws TransientFailure When what is there cannot be told (the rollback goes on later).
	 * @throws SwapPause When the run stops between two units (the step returns progress).
	 */
	private function roll_back( JobContext $context, Queries $db, array $cursor, string $reason, string $detail = '' ): \RuntimeException {
		if ( ! isset( self::REASONS[ $reason ] ) ) {
			$reason = self::INTERRUPTED;
		}
		if ( ! $this->host->web() ) {
			HostFunctions::set_time_limit( 0 ); // A run without WordPress keeps its request's limits (its budget is its own).
		}
		if ( ! in_array( $cursor['phase'] ?? '', array( 'rollback', 'reverse' ), true ) ) {
			$nothing = $this->host->web() && in_array( $cursor['phase'] ?? '', array( 'enter', 'dirs' ), true ) && $this->nothing_to_put_back( $context, $db, $cursor );
			$cursor  = array(
				'phase'   => 'rollback',
				'attempt' => $cursor['attempt'],
				'mark'    => $cursor['mark'] ?? '',
				'reason'  => $reason,
			) + self::redo_keys( $cursor );
			if ( $nothing ) {
				// Decided here only, with the direction, from what the units would rename: nothing (the swap stopped before
				// its first rename). Never written later: what is there then cannot tell "never swapped" from "put back".
				$cursor[ self::NOTHING_SWAPPED ] = true;
			}
			$context->checkpoint( $cursor, 90, $this->host->putting_back() );
			$context->logger()->warning( 'The swap is rolled back', array( 'reason' => self::REASONS[ $reason ] ) );
		}
		$this->at( 'rollback' );
		$entries = $this->entries( $context, $db, $cursor );
		$file    = $this->maintenance( $cursor );
		$this->hold_for_renames( $context, $file, ! empty( $cursor['out'] ) );
		$db->run( 'SET SESSION lock_wait_timeout = ' . self::LOCK_WAIT );
		$there = $this->there( $db, $entries['tables'] );
		// One unit is one entry's renames (one RENAME statement, or one directory entry's renames), and in a run made
		// without WordPress a try of the carry back: between units, a run whose budget is spent stops (unit_back()); the
		// next goes on from what is there, as after a crash. The first unit of a tick always goes; after it, a unit
		// starts only while the time left covers the slowest one so far with a margin (it may wait out a lock).
		$back = array( 'units' => 0 );
		$this->carry_back( $context, $db, $entries['tables'], $there, $cursor, $back );
		foreach ( array_reverse( $entries['tables'] ) as $entry ) {
			$pairs = SwapRules::table_back( $entry, $there, $this->stray_table( $context, $entry['live'] ) );
			if ( SwapPlan::TABLE_OF === $entry['kind'] && $entry['had_live'] && ! isset( $there[ $entry['stage'] ] ) && isset( $there[ $entry['live'] ] ) && ! isset( $there[ $entry['old'] ] ) ) {
				// Neither the restored table nor the old one where the swap would have them: the table under the final
				// name may be the live one (its temporary table went before the swap). Left alone, and said.
				$context->logger()->warning( 'A table of the plan was left as it is: neither its restored copy nor the moved-aside one is there', array( 'table' => $entry['live'] ) );
			}
			if ( array() === $pairs ) {
				continue;
			}
			$this->contradicts_nothing_swapped( $context, $cursor );
			$this->send_back( $context, $db, SwapRules::rename_sql( $pairs ), (int) $entry['seq'], $cursor, $back );
			foreach ( $pairs as $pair ) {
				unset( $there[ $pair[0] ] );
				$there[ $pair[1] ] = true;
				if ( 0 === strpos( $pair[1], TempTables::STRAY_PREFIX ) ) {
					$context->logger()->warning(
						'A table made while the swap was under way was moved out of the way and kept',
						array(
							'table' => $pair[0],
							'now'   => $pair[1],
						)
					);
				}
			}
			$this->at( 'table_back' );
		}
		foreach ( array_reverse( $entries['dirs'] ) as $entry ) {
			$pairs = SwapRules::dir_back( $entry, $this->exists( $entry['live'] ), $this->exists( $entry['stage'] ), $this->exists( $entry['old'] ), $this->stray_dir( $entry ) );
			if ( array() === $pairs ) {
				continue;
			}
			$this->contradicts_nothing_swapped( $context, $cursor );
			$started = $this->unit_back( $context, $cursor, $back );
			foreach ( $pairs as $pair ) {
				if ( $pair[1] !== $entry['stage'] && $pair[1] !== $entry['live'] ) {
					$parent = dirname( $pair[1] );
					if ( ! is_dir( $parent ) && ! @mkdir( $parent, 0755, true ) && ! is_dir( $parent ) ) {
						throw new TransientFailure( sprintf( 'The place for what is in the way of %s could not be made.', $entry['live'] ) );
					}
					$context->logger()->warning(
						'Something made in the site\'s place while the swap was under way was moved out of the way and kept',
						array(
							'path' => $pair[0],
							'now'  => $pair[1],
						)
					);
				}
				$this->refresh( $context, $file, true, ! empty( $cursor['out'] ) );
				$this->rename_back( $context, $pair[0], $pair[1] );
				$this->at( 'dir_back' );
			}
			$this->unit_done( $context, $back, $started );
		}
		$this->at( 'dirs_back' );
		$this->loader_aside( $context, $entries['dirs'] );
		// What requests cached of the half-swapped site (a persistent cache outlives this process). A cache that
		// cannot be flushed now is waited out: the site is back, and the maintenance file stays held until then.
		if ( ! $this->host->can_flush() && ! isset( $this->parts['flush'] ) ) {
			if ( empty( $cursor[ self::NOTHING_SWAPPED ] ) ) {
				// Here the cache cannot be flushed (a run without WordPress): stopped before the flush, the file held and
				// nothing recorded, for WP-CLI to flush and end it. Whoever made the run is told first (a request's run
				// records it for the maintenance file's code, which then lets a request through to the loader's flush).
				$this->host->await_flush();
				$this->at( 'flush_awaited' );
				throw new SwapPause( StepResult::leave( 'The site is put back, but its object cache cannot be flushed from here: the maintenance file stays until WP-CLI flushes it, or a request let through to the restore\'s must-use plugin does.' ) );
			}
			$context->logger()->info( 'Nothing of the restored site was swapped in: the object cache is not flushed' );
		} else {
			$this->flush( $context );
		}
		// Listed once more, right before it is recorded: every table is where it was before the swap, by a listing made
		// now and not by what this run remembers of its own renames. Otherwise nothing is recorded: the next run puts
		// back what it finds.
		$now = $this->there( $db, $entries['tables'] );
		$own = true;
		foreach ( $entries['tables'] as $entry ) {
			if ( array() !== SwapRules::table_back( $entry, $now, $this->stray_table( $context, $entry['live'] ) ) ) {
				throw new TransientFailure( 'The tables are not all where they were before the swap after they were put back; the restore goes on from what is there.' );
			}
			// The main site's options table, where the check after an undo reads the site's address: this site's own
			// only when the restored copy is seen under its staging name next to it. A table left as it is (above:
			// neither its restored copy nor the moved-aside one is there) may be the backup's.
			if ( $this->base_prefix() . 'options' === $entry['live'] && ! SwapRules::own_in_place( $entry, $now ) ) {
				$own = false;
			}
		}
		// Recorded as put back while the file is still held: from here on nothing is renamed, whatever is found later.
		$out    = ! empty( $cursor['out'] );
		$cursor = array(
			'phase'  => 'restored',
			'mark'   => $cursor['mark'] ?? '',
			'reason' => (string) ( $cursor['reason'] ?? $reason ),
			'check'  => (string) ( $cursor['check'] ?? '' ),
		) + self::redo_keys( $cursor ) + array_intersect_key( $cursor, array_flip( array( 'keep_work', 'ends' ) ) );
		if ( $out ) {
			$cursor['out'] = true; // Kept to the end: an undo after the site was let out ends the job as undone (ended()).
		}
		if ( ! $own ) {
			$cursor['own_unknown'] = true; // The check after the undo makes no request (check_undone()).
		}
		$context->checkpoint( $cursor, 98, $this->host->as_before() );
		$this->at( 'restored' );
		return $this->end_back( $context, $db, $cursor, $detail );
	}

	/**
	 * Before anything is renamed back: this plugin's own state, written since the swap into the options table (and a
	 * network's sitemeta) under its live name, carried into the table the swap moved aside, which is about to come back
	 * (StateCarry::carry_back(), in its fenced transaction). Only while the options table is where the swap left it,
	 * the restored one under the live name, the old one under its moved-aside name and nothing under the staging name
	 * (positive evidence, read just before; with a table under the staging name too, the one under the live name is
	 * not the restored one and is moved out of the way): a run taken up after it was renamed back finds no such pair
	 * and carries nothing, never the other way;
	 * the run that renamed it had carried both before its first rename. The sitemeta pair goes with it when it is
	 * where the swap left it too.
	 *
	 * Putting the site back comes first: a carry that fails for a moment (TransientFailure, as the connection raises
	 * for a lock wait, a deadlock, a row changed since its snapshot or a lost connection) is waited out, the
	 * maintenance file held, and tried again by the next run. One that fails for any other reason: on an undo after
	 * the restored site was let out ($cursor "out"), with nothing put back yet, the undo asks how to go on (SwapPause,
	 * carry_asked(): put the site back without it, or keep the restored site); otherwise (a swap reversed before it was
	 * let out, or a run that finds the site partly put back already) it is said in the job's log with the names of the
	 * rows not carried back, and the site is put back without it. On an old table without transactions the statements
	 * sent before the failure stay, and they never take away a row the old table had under one of this plugin's names
	 * the carry listed in the live table and the live table still has: it stays, or the live one is there, or both (a
	 * sitemeta table) (StateCarry::carry_back()). With the answer to put the site back without it ($cursor "carry" is
	 * "skip"), nothing is carried and that is said.
	 *
	 * @param JobContext                                                                                          $context Context.
	 * @param Queries                                                                                             $db      Connection.
	 * @param array<int, array{seq: int, kind: string, live: string, stage: string, old: string, had_live: bool}> $tables  Table entries.
	 * @param array<string, bool>                                                                                 $there   Which of their names are there.
	 * @param array<string, mixed>                                                                                $cursor  The rollback's cursor (in a run made without WordPress, its tries; by reference).
	 * @param array{units: int}                                                                                   $back    This run's units (by reference).
	 * @return void
	 * @throws SwapPause When the undo asks how to go on, or a run without WordPress stops before a try.
	 * @throws TransientFailure When the carry fails for a moment (the put-back goes on later).
	 * @throws LockLost When the job is no longer this run's.
	 * @throws StaleJob When the job changed meanwhile.
	 */
	private function carry_back( JobContext $context, Queries $db, array $tables, array $there, array &$cursor, array &$back ): void {
		$pairs = array();
		foreach ( $tables as $entry ) {
			if ( SwapPlan::TABLE_OF !== $entry['kind'] || ! $entry['had_live'] || ! isset( $there[ $entry['live'] ], $there[ $entry['old'] ] ) || isset( $there[ $entry['stage'] ] ) ) {
				continue;
			}
			if ( $this->base_prefix() . 'options' === $entry['live'] ) {
				$pairs['options'] = $entry;
			}
			if ( $this->host->multisite() && $this->base_prefix() . 'sitemeta' === $entry['live'] ) {
				$pairs['meta'] = $entry;
			}
		}
		if ( ! isset( $pairs['options'] ) ) {
			return;
		}
		$meta = $pairs['meta'] ?? null;
		if ( 'skip' === ( $cursor['carry'] ?? '' ) ) {
			// Put back without it, as answered (carry_asked()).
			$context->logger()->warning( 'This plugin\'s own settings written since the swap were not carried back, as chosen; the site is put back without them', array( 'names' => $this->carried_names( $db, $pairs['options']['live'], null === $meta ? null : $meta['live'] ) ) );
			return;
		}
		try {
			if ( $this->host->web() ) {
				$this->carry_back_here( $context, $db, $pairs['options'], $meta, $cursor, $back );
			} else {
				$this->state_carry( $db )->carry_back( $pairs['options']['live'], $pairs['options']['old'], null === $meta ? null : $meta['live'], null === $meta ? null : $meta['old'], $context->fence() );
			}
		} catch ( LockLost $e ) {
			throw $e; // The run that takes the job over puts the site back.
		} catch ( StaleJob $e ) {
			throw $e;
		} catch ( SwapPause $e ) {
			throw $e; // A run without WordPress stopped before a try (its budget).
		} catch ( TransientFailure $e ) {
			throw $e; // A problem of the moment: the put-back waits, its file held, and goes on.
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \Throwable $e ) {
			$names = $this->carried_names( $db, $pairs['options']['live'], null === $meta ? null : $meta['live'] );
			if ( ! empty( $cursor['out'] ) && SwapRules::committed( $tables, $there ) ) {
				// An undo after the site was let out, nothing put back yet: someone is there to decide (2026-10-24), and
				// the site can be let out as it is while they do.
				throw new SwapPause( $this->ask_carry( $context, $cursor, $e, $names ) );
			}
			// Swapped back out before it was let out (a failed check): nothing of the restored site was served, and
			// the old site's own state is whole up to the swap; it is put back without the carry, and that is said.
			$context->logger()->warning(
				'This plugin\'s own settings written since the swap were not carried back (or only some of them); the site is put back all the same',
				array(
					'error'  => get_class( $e ),
					'reason' => $e->getMessage(),
					'names'  => $names,
				)
			);
			return;
		}
		$context->logger()->info( 'This plugin\'s own settings were carried back into the site as it was' );
		$this->at( 'carried_back' );
	}

	/**
	 * The carry back in a run made without WordPress: a unit (UNIT_CARRY, estimated at LOCK_WAIT), its statements' lock
	 * waits held to one deadline LOCK_WAIT after the try starts (DeadlineQueries: each statement sent only with a second
	 * left, each of its lock waits bounded by the seconds left when it was sent; a statement that waits more than once
	 * can end past the deadline, and a statement's own work is not bounded, see there), however many it sends; a wait
	 * owed before the try is not in it. A try that times out, or has no second left for a
	 * statement, is rolled back whole (JobFence::within()) and counted as send_back() counts a rename's ("busy",
	 * "busy_after", and "busy_for" CARRY_SEQ), checkpointed (tries recorded for a rename are not the carry's: it counts
	 * from zero and leaves them as they are, until it records a try of its own in their place); the next try is a unit
	 * of its own, now or in a later run;
	 * tries spent, the job is left to WP-CLI as it is, held up (held_up()), the site held. Never put back without the
	 * carry for that. The session's waits are put back after each try (lock_wait_timeout: LOCK_WAIT, as roll_back()
	 * set it). Any other failure is the caller's, as in WP-CLI.
	 *
	 * @param JobContext                            $context Context.
	 * @param Queries                               $db      Connection.
	 * @param array{live: string, old: string}      $options The options table's names.
	 * @param array{live: string, old: string}|null $meta    The sitemeta table's names, or null.
	 * @param array<string, mixed>                  $cursor  The rollback's cursor (its tries, by reference).
	 * @param array{units: int}                     $back    This run's units (by reference).
	 * @return void
	 * @throws SwapPause When the run stops before a try, or leaves the job held up (its tries spent).
	 * @throws TransientFailure When a try failed for a moment otherwise (the caller's, as in WP-CLI).
	 */
	private function carry_back_here( JobContext $context, Queries $db, array $options, $meta, array &$cursor, array &$back ): void {
		// Only the carry's own tries count here; a rename's recorded tries are left as they are (the carry runs again at
		// every run of the rollback, before the units, and must not start a rename's count over each time).
		$wait = (int) ( $db->rows( 'SELECT @@SESSION.innodb_lock_wait_timeout' )[0][0] ?? 0 );
		while ( true ) {
			$own  = isset( $cursor['busy_for'] ) && self::CARRY_SEQ === (int) $cursor['busy_for'];
			$owed = $own ? min( max( self::RETRIES ), max( 0, (int) ( $cursor['busy_after'] ?? 0 ) - $this->now() ) ) : 0;
			$this->unit_back( $context, $cursor, $back, (float) $owed, self::UNIT_CARRY );
			if ( $owed > 0 ) {
				$this->sleep( $owed );
			}
			$started = $context->elapsed();
			$bounded = new DeadlineQueries(
				$db,
				static function () use ( $context ): float {
					return $context->elapsed();
				},
				$started + self::LOCK_WAIT
			);
			try {
				$this->state_carry( $bounded )->carry_back( $options['live'], $options['old'], null === $meta ? null : $meta['live'], null === $meta ? null : $meta['old'], $context->fence() );
				$this->unit_done( $context, $back, $started, self::UNIT_CARRY );
				if ( $own ) {
					unset( $cursor['busy'], $cursor['busy_after'], $cursor['busy_for'] ); // As stored, they name the carry.
				}
				return;
			} catch ( TransientFailure $e ) {
				if ( 1205 !== $e->getCode() ) {
					throw $e;
				}
				$this->unit_done( $context, $back, $started, self::UNIT_CARRY );
				$tries = ( $own ? (int) ( $cursor['busy'] ?? 0 ) : 0 ) + 1; // A rename's count gives way to the carry's.
				if ( $tries > count( self::RETRIES ) ) {
					throw $this->held_up( $context, self::CARRY_SEQ, $tries ); // Only a run without WordPress comes here.
				}
				$cursor['busy']       = $tries;
				$cursor['busy_for']   = self::CARRY_SEQ;
				$cursor['busy_after'] = $this->now() + self::RETRIES[ $tries - 1 ];
				$context->checkpoint( $cursor, 95, $this->host->putting_back() );
				$this->at( 'carry_back_busy' );
			} finally {
				$this->put_waits_back( $context, $db, $wait );
			}
		}
	}

	/**
	 * The session's lock waits as they were before a try of the carry back (lock_wait_timeout: LOCK_WAIT, as roll_back()
	 * set it). A failure to set them is not let out: it would replace the failure of the try, if there was one (a 1205
	 * made into another error would put the site back without the carry), and on a connection that cannot take a SET
	 * the next statement fails all the same.
	 *
	 * @param JobContext $context Context (its log says a setting that could not be put back).
	 * @param Queries    $db      Connection.
	 * @param int        $wait    innodb_lock_wait_timeout before the try (0: unknown, left alone).
	 * @return void
	 * @throws NotHere When a run without WordPress cannot go on here (rethrown unchanged).
	 */
	private function put_waits_back( JobContext $context, Queries $db, int $wait ): void {
		$sets = array( 'lock_wait_timeout' => self::LOCK_WAIT );
		if ( $wait > 0 ) {
			$sets = array( 'innodb_lock_wait_timeout' => $wait ) + $sets;
		}
		foreach ( $sets as $name => $seconds ) {
			try {
				$db->run( 'SET SESSION ' . $name . ' = ' . $seconds );
			} catch ( NotHere $e ) {
				throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
			} catch ( \Throwable $e ) {
				// Not let out (see above); left at the deadline's shorter wait, later statements end sooner, as busy.
				$context->logger()->warning(
					'A lock wait of the session could not be put back after a try of the carry back',
					array(
						'setting' => $name,
						'error'   => get_class( $e ),
					)
				);
			}
		}
	}

	/**
	 * The names of this plugin's own rows in the live options table (and a network's sitemeta table) a carry back
	 * would bring into the old site, but the row that lists the active plugins and the self-check row (neither is
	 * carried back); null when they cannot be read.
	 *
	 * @param Queries     $db      Connection.
	 * @param string      $options The live options table.
	 * @param string|null $meta    The live sitemeta table, or null.
	 * @return string[]|null
	 * @throws NotHere When a run without WordPress cannot go on here (rethrown unchanged).
	 */
	private function carried_names( Queries $db, string $options, $meta ) {
		try {
			$names = array_diff( StateCarry::own_names( $db, $options, false, array() ), array( StateCarry::ACTIVE, StoredNames::SELF_CHECK ) );
			if ( null !== $meta ) {
				$names = array_merge( $names, array_diff( StateCarry::own_names( $db, $meta, true, array( (string) ( $this->host->network_id() ) ) ), array( StateCarry::ACTIVE_NETWORK ) ) );
			}
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \RuntimeException $e ) {
			return null;
		}
		$names = array_values( array_unique( array_map( 'strval', $names ) ) );
		sort( $names );
		return $names;
	}

	/**
	 * Ask how an undo goes on whose carry back failed, before anything was put back: why and the rows that would be lost
	 * written to the work directory (RestoreFiles::CARRY_BACK) first, then the position recorded ("carry_ask": the
	 * restored site is in place, as it was), then the maintenance file taken down (nothing was renamed, so the site
	 * is let out as it was while the question waits).
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor (its attempt, mark, reason).
	 * @param \Throwable           $failure Why the carry failed.
	 * @param string[]|null        $names   carried_names().
	 * @return StepResult
	 */
	private function ask_carry( JobContext $context, array $cursor, \Throwable $failure, $names ): StepResult {
		$this->cli_only( 'ask_carry' );
		ExportPlan::write(
			$context->work_path(),
			RestoreFiles::CARRY_BACK,
			array(
				'reason' => get_class( $failure ) . ': ' . $failure->getMessage(),
				'names'  => $names,
			)
		);
		$cursor = array(
			'phase'   => 'carry_ask',
			'attempt' => $cursor['attempt'],
			'mark'    => $cursor['mark'] ?? '',
			'reason'  => (string) ( $cursor['reason'] ?? self::ASKED ),
			'check'   => (string) ( $cursor['check'] ?? '' ),
			'out'     => true,
			'ask'     => $this->random(), // This asking: an answer counts only when it was given to it (answered()).
		) + array_intersect_key( $cursor, array_flip( array( 'evidence', 'evidence_sum', 'ends' ) ) ); // A put-back's: keep puts the job back from it.

		$context->checkpoint( $cursor, 88, __( 'Waiting for your decision on 1 question', 'wp-checkpoint' ) );
		$this->at( 'carry_ask_recorded' );
		$context->logger()->warning(
			'This plugin\'s own settings written since the swap could not be carried back; the undo asks how to go on, the site open to visitors as it is',
			array(
				'error'  => get_class( $failure ),
				'reason' => $failure->getMessage(),
				'names'  => $names,
			)
		);
		return $this->carry_question( $context, $cursor, $names );
	}

	/**
	 * The question of carry_ask (the maintenance file taken down first, again if a run died before).
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor ("carry_ask").
	 * @param string[]|null        $names   The rows that would be lost, or null (cannot be read).
	 * @return StepResult
	 */
	private function carry_question( JobContext $context, array $cursor, $names ): StepResult {
		$this->take_down( $context, $cursor );
		$this->at( 'carry_asked' );
		return RestoreAsk::ask(
			$context,
			$cursor,
			array(
				self::again(
					$cursor,
					array(
						'id'      => self::CARRY_QUESTION,
						'kind'    => self::CARRY_KIND,
						'count'   => null === $names ? 0 : count( $names ),
						'file'    => RestoreFiles::CARRY_BACK,
						'choices' => array( self::PUT_BACK, RestoreJob::KEEP ),
					),
					array(
						'kind' => self::CARRY_UNREAD_KIND,
					)
				),
			),
			__( 'Waiting for your decision on 1 question', 'wp-checkpoint' )
		);
	}

	/**
	 * An undo that asked how to go on after its carry back failed: asked again until it is answered; put the site back
	 * without the carry (PUT_BACK), or give the undo up and keep the restored site (KEEP: it ends as a restore that
	 * completed, its maintenance file down and its caches flushed, the time it was committed unchanged).
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor ("carry_ask").
	 * @return StepResult
	 * @throws \RuntimeException What ends the job after the site is put back (ended()).
	 * @throws NotHere When a run without WordPress cannot go on here (rethrown unchanged).
	 */
	private function carry_asked( JobContext $context, Queries $db, array $cursor ): StepResult {
		$this->cli_only( 'carry_asked' );
		$cursor = $this->asking( $context, $cursor, 88, 'carry_ask_recorded' );
		$answer = self::answered( $context->options(), $cursor, self::CARRY_QUESTION );
		$at     = $context->job()->committed_at;
		$why    = '';
		if ( self::putting_back( $cursor ) ) {
			// A put-back's question has no deadline: it waits for an answer, the job holding the site meanwhile. Keep is
			// never this restore's completion (nothing after its commit was done for real): the answer itself puts the
			// job back as it was before the put-back (JobRepository::answer()); one that reached the step another way is
			// not acted on, and the question is asked again.
			if ( RestoreJob::KEEP === $answer ) {
				$context->logger()->warning( 'An answer to keep the restored site reached the put-back without putting the job back as it was; the question is asked again' );
				$answer = null;
			}
		} elseif ( ! self::within_window( $at, $this->now() ) ) {
			// The deadline (the end of the time the restore can be undone in) passed: what the undo said it drops was
			// counted before, and it is no longer an undo the plugin makes. The restored site stays, whatever was answered.
			$deadline = array( 'deadline' => gmdate( 'Y-m-d H:i', $at + Undo::WINDOW_SECONDS ) . ' UTC' );
			if ( self::PUT_BACK === $answer ) {
				$context->logger()->warning( 'The answer to put the site back came after the deadline; the undo is given up and the restored site kept, as the deadline passed', $deadline );
			} else {
				$context->logger()->warning( 'The deadline to answer passed; the undo is given up and the restored site kept, as the question said', $deadline );
			}
			$answer = RestoreJob::KEEP;
			$why    = 'deadline';
		}
		if ( self::PUT_BACK === $answer ) {
			// The site is still as the swap left it (the carry comes before the first rename), maybe days after the swap:
			// proved before the direction is recorded. Not read, the answer does not stand and the question is asked
			// again, saying so (unread()): the other answer is the way out.
			try {
				SameData::prove( $db, $context->fence(), array( $context, 'confirm_lease' ), $this->parts['pause_ms'] ?? null );
			} catch ( NotReadBack $e ) {
				$cursor = $this->unread( $context, $cursor, 88, 'carry_unread_recorded' );
				$answer = null;
			}
		}
		if ( self::PUT_BACK === $answer ) {
			$cursor = array(
				'phase'   => 'reverse',
				'attempt' => $cursor['attempt'],
				'mark'    => $cursor['mark'] ?? '',
				'reason'  => (string) ( $cursor['reason'] ?? self::ASKED ),
				'check'   => (string) ( $cursor['check'] ?? '' ),
				'out'     => true,
				'carry'   => 'skip',
			) + array_intersect_key( $cursor, array( 'ends' => true ) );
			$context->checkpoint( $cursor, 88, $this->host->putting_back() );
			throw $this->roll_back( $context, $db, $cursor, (string) $cursor['reason'] );
		}
		if ( RestoreJob::KEEP === $answer ) {
			if ( '' === $why ) {
				$context->logger()->warning( 'The undo was given up as the administrator chose: the restored site stays' );
			}
			$cursor = array(
				'phase'   => 'committed',
				'attempt' => $cursor['attempt'],
				'mark'    => $cursor['mark'] ?? '',
				'post'    => 'exit',
			);
			$context->checkpoint( $cursor, 90, __( 'The restored site is in place', 'wp-checkpoint' ) );
			$this->at( 'undo_given_up' );
			return $this->after( $context, $db, $cursor );
		}
		$names = null;
		try {
			$read  = ExportPlan::read( $context->work_path(), RestoreFiles::CARRY_BACK );
			$names = is_array( $read['names'] ?? null ) ? array_map( 'strval', $read['names'] ) : null;
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \RuntimeException $e ) {
			$names = null; // The question stands without its list.
		}
		return $this->carry_question( $context, $cursor, $names );
	}

	/**
	 * The end of a rollback recorded as put back ("restored"): after an undo the site was let out from (undone()), the
	 * site as it is now checked first, behind the held file (check_undone()); then the maintenance file let go, the
	 * site recorded as untouched, the file taken down as the last step; then what ends the job.
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor ("restored" or "reverted").
	 * @param string               $detail  Why in words, for this tick's error ('' for the reason's text).
	 * @return \RuntimeException What ends the job, for the caller to throw (ended()).
	 * @throws TransientFailure When the file cannot be let go or taken down yet (it is tried again).
	 * @throws SwapPause When the site is checked again after a wait.
	 */
	private function end_back( JobContext $context, Queries $db, array $cursor, string $detail ): \RuntimeException {
		$reason = (string) ( $cursor['reason'] ?? self::INTERRUPTED );
		$undone = self::undone( $cursor );
		if ( 'restored' === ( $cursor['phase'] ?? '' ) ) {
			if ( self::checked_back( $cursor ) ) {
				$cursor = $this->check_undone( $context, $db, $cursor );
			}
			$this->release( $context, $this->maintenance( $cursor ) );
			$this->at( 'unheld' );
			$cursor = array(
				'phase'  => 'reverted',
				'mark'   => $cursor['mark'] ?? '',
				'reason' => $reason,
				'check'  => (string) ( $cursor['check'] ?? '' ),
			) + array_intersect_key( $cursor, array_flip( array( 'out', 'after_undo', 'after_undo_found', 'undone_at', 'keep_work', 'ends' ) ) );
			$context->checkpoint( $cursor, 100, $this->host->as_before() );
			$this->at( 'reverted' );
		}
		$this->take_down( $context, $cursor );
		$this->at( 'maintenance_down' );
		if ( self::asks_after_undo( $cursor ) ) {
			// Open to visitors first, then asked (2026-11-01): keep the site as put back, or swap the restored copy back in.
			throw new SwapPause( $this->ask_after_undo( $context, $cursor ) );
		}
		return $this->ended( $context, '' !== $detail ? $detail : $reason, (string) ( $cursor['check'] ?? '' ), $undone, $cursor );
	}

	/**
	 * Whether a rollback's cursor is an undo after the restored site was let out (an undo answered after the release,
	 * or wp wpcheckpoint job undo): such a job ends undone, and the site is checked after it was put back.
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return bool
	 */
	private static function undone( array $cursor ): bool {
		return in_array( (string) ( $cursor['reason'] ?? '' ), array( self::UNDONE, self::ASKED, self::PUT_BACK_REASON ), true ) && ! empty( $cursor['out'] );
	}

	/**
	 * Whether a rollback's cursor is a put-back (wp wpcheckpoint job put-back, JobActions::put_back()): of a swap that was
	 * committed or of an undo half made ("out": it ends undone, as an undo) or of another that was half made (it ends
	 * cancelled, or undone as of its undo for a redo's).
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return bool
	 */
	public static function putting_back( array $cursor ): bool {
		return self::PUT_BACK_REASON === (string) ( $cursor['reason'] ?? '' );
	}

	/**
	 * Whether a put-back's cursor ends the job cancelled: as its claim recorded it ("ends", put_back_cursor()), or, in
	 * a cursor a claim wrote before that was recorded, one of a swap half made that is neither an undo's ("out") nor a
	 * redo's (redo_at()). The end is decided by this, not by the cancel request: a put-back that ends cancelled says
	 * so to the Runner (Cancelled::by_put_back()), which takes it with no cancel recorded, as after a retry or a
	 * take-over cleared it (JobActions::rebind() refuses --then=continue for it all the same).
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return bool
	 */
	public static function put_back_cancels( array $cursor ): bool {
		if ( ! self::putting_back( $cursor ) ) {
			return false;
		}
		$ends = $cursor['ends'] ?? null;
		if ( self::PUT_BACK_ENDS_CANCELLED === $ends || self::PUT_BACK_ENDS_UNDONE === $ends ) {
			return self::PUT_BACK_ENDS_CANCELLED === $ends;
		}
		return empty( $cursor['out'] ) && self::redo_at( $cursor ) <= 0;
	}

	/**
	 * Whether a restore cancelled by a put-back keeps its restored copy for JobRepository::WORK_RETENTION_SECONDS (from
	 * its end) before it is reclaimed: the cursor the put-back's claim wrote over could not be read, so the swap it put
	 * back may have been a redo's (put_back_cursor(): "keep_work"). Read from the cursor the job ended with; the jobs
	 * table finds such rows by KEEP_WORK_SQL.
	 *
	 * @param Job $job Job.
	 * @return bool
	 */
	public static function keeps_work( Job $job ): bool {
		return self::ID === $job->step && Job::CANCELLED === $job->status && self::putting_back( $job->cursor ) && true === ( $job->cursor['keep_work'] ?? null );
	}

	/**
	 * Whether the site, once put back by this rollback, is checked before it is let out (check_undone()): after an undo
	 * the site was let out from, and after any put-back.
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return bool
	 */
	private static function checked_back( array $cursor ): bool {
		return self::undone( $cursor ) || self::putting_back( $cursor );
	}

	/**
	 * Whether a job ended with the site put back (undone, or cancelled by a put-back) but the site as put back did
	 * not pass its check, or could not be checked: what its cursor at the end holds (check_undone(), end_back()). A
	 * cursor that should hold the verdict and does not counts as not checked.
	 *
	 * @param Job $job Job, as it ended.
	 * @return bool
	 */
	public static function back_unchecked( Job $job ): bool {
		if ( self::ID !== $job->step || ! in_array( $job->status, array( Job::UNDONE, Job::CANCELLED ), true ) ) {
			return false;
		}
		return self::checked_back( $job->cursor ) && SiteCheck::PASSED !== ( $job->cursor['after_undo'] ?? '' );
	}

	/**
	 * After an undo the site was let out from, the site as put back is checked, behind the held file, as a restored
	 * site is (the self-check row in the options table now in place, the maintenance file letting this run's requests
	 * through, Restore\SiteCheck; what could not be told checked again after the waits of CHECK_WAITS, at most
	 * CHECK_TRIES times, each try in a tick of its own). A failure or a check that could not tell does not hold the site
	 * in maintenance mode: the site is let out all the same (it is the site that ran before the restore), and then an
	 * undo asks whether to keep it or swap the restored copy back in (ask_after_undo(), 2026-11-01); a put-back only
	 * says it (2026-10-31). The verdict is recorded before the row goes and the file is let go; a run that dies after it
	 * does not check again. The self-check row goes before the file is let go, again by a run taken up after the
	 * verdict.
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor ("restored").
	 * @return array<string, mixed> The cursor with the verdict ("after_undo": a SiteCheck verdict; "after_undo_found":
	 *                              the failed check's id of CHECKS, or what a check that could not tell found).
	 * @throws SwapPause When the site is checked again after a wait.
	 */
	private function check_undone( JobContext $context, Queries $db, array $cursor ): array {
		$this->cli_only( 'check_undone' );
		$file = $this->maintenance( $cursor );
		if ( ! isset( $cursor['after_undo'] ) ) {
			$key   = SelfCheck::random();
			$nonce = SelfCheck::random();
			$fence = $context->fence();
			SelfCheck::put( $db, $fence, SelfCheck::table( $this->base_prefix() ), SelfCheck::value( $fence['id'], $nonce, hash( 'sha256', $key ) ) );
			$this->let_through( $context, $file, hash( 'sha256', $key ) );
			$this->at( 'undo_check_written' );
			// The rollback is recorded as made ("restored"; its plan may be gone by now): the options table in place
			// is this site's own again, and the address is read from it. Unless the rollback could not tell that
			// of the table it found ("own_unknown"): then no request is made, and that is the finding, at once.
			$unknown = ! empty( $cursor['own_unknown'] );
			$found   = $unknown ? self::no_address() : $this->check_site( $context, $db, $key, $nonce, null );
			$this->at( 'undo_checked' );
			$tries = $unknown ? self::CHECK_TRIES : (int) ( $cursor['tries'] ?? 0 ) + 1;
			if ( SiteCheck::UNKNOWN === $found['verdict'] && $tries < self::CHECK_TRIES ) {
				$cursor['tries'] = $tries;
				$context->checkpoint( $cursor, 99, __( 'Checking the site after the undo', 'wp-checkpoint' ) );
				$wait = self::CHECK_WAITS[ $tries - 1 ];
				$text = self::unchecked_text( self::finding( $found ) );
				$context->logger()->info(
					'The site could not be checked yet after the undo; it is checked again',
					array(
						'try'   => $tries,
						'found' => $text,
						'wait'  => $wait,
					)
				);
				// What was found is in the line above, each try; the message has the few words that fit.
				/* translators: 1: seconds, 2: this try, 3: the most tries */
				throw new SwapPause( StepResult::wait( $wait, $cursor, sprintf( __( 'The site could not be checked yet after the undo; it is checked again in %1$d seconds (try %2$d of %3$d). The job log says why.', 'wp-checkpoint' ), $wait, $tries, self::CHECK_TRIES ) ) );
			}
			unset( $cursor['tries'] );
			$cursor['after_undo']       = $found['verdict'];
			$cursor['after_undo_found'] = SiteCheck::FAILED === $found['verdict'] ? self::check_id( $found ) : ( SiteCheck::UNKNOWN === $found['verdict'] ? self::finding( $found ) : '' );
			$context->checkpoint( $cursor, 99, __( 'Checking the site after the undo', 'wp-checkpoint' ) );
			$this->at( 'undo_verdict_recorded' );
			if ( SiteCheck::PASSED !== $found['verdict'] ) {
				$context->logger()->warning( 'The site as put back did not pass its check; it is let out all the same', array( 'found' => self::after_undo_text( $cursor ) ) );
			}
		}
		$this->refresh( $context, $file, true );
		SelfCheck::remove( $db, $context->fence(), SelfCheck::table( $this->base_prefix() ) );
		$this->at( 'undo_self_check_removed' );
		return $cursor;
	}

	/**
	 * Whether a cursor is where the site put back by an undo is checked (the self-check route answers for it,
	 * Rest\SelfCheckController): "restored", undone, no verdict yet.
	 *
	 * @param array<string, mixed> $cursor The job's cursor.
	 * @return bool
	 */
	public static function checks_undone( array $cursor ): bool {
		return 'restored' === ( $cursor['phase'] ?? '' ) && self::checked_back( $cursor ) && ! isset( $cursor['after_undo'] );
	}

	/**
	 * What the check after an undo found, in words ('' when it passed or was not made).
	 *
	 * @param array<string, mixed> $cursor Cursor (its "after_undo" verdict).
	 * @return string
	 */
	private static function after_undo_text( array $cursor ): string {
		$found = $cursor['after_undo_found'] ?? '';
		if ( SiteCheck::FAILED === ( $cursor['after_undo'] ?? '' ) ) {
			return self::CHECKS[ is_string( $found ) && isset( self::CHECKS[ $found ] ) ? $found : 'unknown' ];
		}
		if ( SiteCheck::UNKNOWN === ( $cursor['after_undo'] ?? '' ) ) {
			return self::unchecked_text( is_array( $found ) ? $found : array() );
		}
		return '';
	}

	/**
	 * Hold this restore's maintenance file before the rollback renames anything: the run that is rolled back held it,
	 * but it may be gone meanwhile (a WordPress update takes a maintenance file down whoever wrote it), or the
	 * rollback may start before the file was first put up (from "enter"). Someone else's file in its place is left
	 * (the site answers with a maintenance page all the same). What cannot be told or written is waited out: nothing
	 * is renamed without the file held.
	 *
	 * A reverse of a site that was let out (an undo answered after the release: $out) waits for someone else's file
	 * instead: the site has been live, and that file may be an update writing into the directories the reverse moves.
	 *
	 * @param JobContext  $context Context.
	 * @param Maintenance $file    The file.
	 * @param bool        $out     Whether the site was let out before this reverse.
	 * @return void
	 * @throws TransientFailure When it cannot be held now.
	 */
	private function hold_for_renames( JobContext $context, Maintenance $file, bool $out = false ): void {
		if ( Maintenance::OTHER === $file->state() ) {
			if ( $out ) {
				throw new TransientFailure( 'Another maintenance file is in place (an update in progress, for example); the undo waits for it to go before it moves anything.' );
			}
			return;
		}
		try {
			$file->hold( array( $context, 'confirm_lease' ) );
		} catch ( LockLost $e ) {
			throw $e;
		} catch ( StaleJob $e ) {
			throw $e;
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \Throwable $e ) {
			throw new TransientFailure( 'The maintenance file could not be held before the rollback: ' . $e->getMessage() );
		}
	}

	/**
	 * The cursor a completed restore is undone from (wp wpcheckpoint job undo, JobActions::undo()): "undo", a position
	 * of the swapped site (nothing changed yet), with what its reverse needs (as reverse() records it after the site
	 * was let out, with the reason ASKED). The next run checks once more before it changes anything (start_undo()),
	 * then holds the maintenance file (waiting out anyone else's), carries this plugin's state back, and puts the site
	 * back by the plan; the job ends undone (ended()). Its JSON begins with the phase (JobRepository::cancel_undo()
	 * finds an undo that has not started by it).
	 *
	 * @param int    $attempt The plan's attempt the swap was made by.
	 * @param string $mark    The job's maintenance file mark (Job::$site_mark).
	 * @return array<string, mixed>
	 */
	public static function undo_cursor( int $attempt, string $mark ): array {
		return array(
			'phase'   => 'undo',
			'attempt' => $attempt,
			'mark'    => $mark,
			'reason'  => self::ASKED,
			'check'   => '',
			'out'     => true,
		);
	}

	/**
	 * The cursor a put-back claims a stuck restore with (wp wpcheckpoint job put-back, JobActions::put_back()), made from
	 * the plan and the job row only: a swap that was committed ($committed) is reversed as an undo after the site was let
	 * out ("reverse", "out": its maintenance file waits for anyone else's, its own state is carried back, it ends
	 * undone); one that was half made is rolled back ("rollback": it ends cancelled, the claim recording the cancel). The
	 * evidence directory (PutBackEvidence) holds what the claim wrote over: an answer to keep the restored site puts the
	 * job back from it.
	 *
	 * Of a swap half made, three more cases (2026-11-02): a redo's (the cursor the claim writes over held the time of the
	 * undo it set out from, $undone_at) ends undone again as of that undo, its restored copy kept as an undone
	 * restore's, and no cancel recorded; one at an undo's position ($undo, undoing(): an undo after the restored site
	 * was let out, or an earlier put-back of a committed swap) is reversed as that undo ("reverse", "out"): it ends
	 * undone as of now, its restored copy kept as an undone restore's, and no cancel recorded; one whose cursor could not be read ($keep: it may have been a redo) ends cancelled with its
	 * restored copy kept for JobRepository::WORK_RETENTION_SECONDS before it is reclaimed ("keep_work", keeps_work()).
	 * How it ends is recorded with it ("ends": PUT_BACK_ENDS_CANCELLED or PUT_BACK_ENDS_UNDONE), in the claim's write,
	 * and kept to its end (put_back_cancels()).
	 *
	 * @param bool   $committed Whether the swap was committed (the row's site state is swapped).
	 * @param int    $attempt   The plan's attempt.
	 * @param string $mark      The job's maintenance file mark (Job::$site_mark).
	 * @param string $evidence  The evidence directory, relative to the storage directory.
	 * @param string $sum       SHA-256 of its manifest.
	 * @param int    $undone_at A half-made redo's time of the undo, or 0.
	 * @param bool   $keep      Whether the half-made swap's cursor could not be read.
	 * @param bool   $undo      Whether the half-made swap is an undo's after the restored site was let out.
	 * @return array<string, mixed>
	 */
	public static function put_back_cursor( bool $committed, int $attempt, string $mark, string $evidence, string $sum, int $undone_at = 0, bool $keep = false, bool $undo = false ): array {
		$cursor = array(
			'phase'        => $committed || ( $undo && $undone_at <= 0 ) ? 'reverse' : 'rollback',
			'attempt'      => $attempt,
			'mark'         => $mark,
			'reason'       => self::PUT_BACK_REASON,
			'check'        => '',
			'evidence'     => $evidence,
			'evidence_sum' => $sum,
		);
		if ( $committed || ( $undo && $undone_at <= 0 ) ) {
			$cursor['out'] = true;
		} elseif ( $undone_at > 0 ) {
			$cursor['undone_at'] = $undone_at;
		} elseif ( $keep ) {
			$cursor['keep_work'] = true;
		}
		$cursor['ends'] = self::put_back_cancels( $cursor ) ? self::PUT_BACK_ENDS_CANCELLED : self::PUT_BACK_ENDS_UNDONE;
		return $cursor;
	}

	/**
	 * Right before an undo first changes the site (its maintenance file not held yet): the time a restore can be undone
	 * in run out (Undo::WINDOW_SECONDS from its commit) gives it up (give_up_undo()); otherwise the reverse is recorded:
	 * the site state becomes changing in a write that requires no cancel requested (JobRepository::save_progress(), the
	 * one place a cancel is weighed against the undo: it and the request meet on the job's row), and a cancel requested
	 * since the claim gives the undo up there (UndoCancelled); then the site is put back (roll_back()).
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor ("undo").
	 * @return StepResult
	 * @throws \RuntimeException What ends the job once the site is put back (ended()).
	 */
	private function start_undo( JobContext $context, Queries $db, array $cursor ): StepResult {
		$this->cli_only( 'start_undo' );
		$job = $context->job();
		if ( ! self::within_window( $job->committed_at, $this->now() ) ) {
			// Before the proof: giving the undo up needs nothing of the restore's own connection.
			return $this->give_up_undo( $context, $cursor, 'The time a restore can be undone in ran out before the undo changed the site: the restored site stays', __( 'The time this restore could be undone in ran out before the undo changed the site: the restored site stays.', 'wp-checkpoint' ) );
		}
		// Before the undo changes anything, as where a swap starts: it renames over this connection, days later maybe.
		// Not read fails the job where it is (the restored site stays), for a retry that comes back here.
		SameData::prove( $db, $context->fence(), array( $context, 'confirm_lease' ), $this->parts['pause_ms'] ?? null, sprintf( SameData::CANCEL_UNDO, $job->id ) );
		$this->at( 'undo_starting' );
		$cursor['phase'] = 'reverse';
		try {
			$context->checkpoint( $cursor, 88, $this->host->putting_back() );
		} catch ( UndoCancelled $e ) {
			$cursor['phase'] = 'undo';
			return $this->give_up_undo( $context, $cursor, 'The undo was cancelled before it changed the site: the restored site stays', __( 'The undo was cancelled before it changed the site: the restored site stays.', 'wp-checkpoint' ) );
		}
		$this->at( 'undo_started' );
		throw $this->roll_back( $context, $db, $cursor, (string) ( $cursor['reason'] ?? self::ASKED ) );
	}

	/**
	 * Give an undo up before it changed the site: recorded as done (the site swapped, as it has been; a cancel request
	 * cleared with it), its maintenance file down if a run left one, and the job completed again.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor ("undo").
	 * @param string               $log     What the log says.
	 * @param string               $text    What the job says at its end.
	 * @return StepResult
	 */
	private function give_up_undo( JobContext $context, array $cursor, string $log, string $text ): StepResult {
		$this->cli_only( 'give_up_undo' );
		$context->logger()->warning( $log );
		$cursor = array(
			'phase'   => 'done',
			'attempt' => $cursor['attempt'],
			'mark'    => $cursor['mark'] ?? '',
		);
		$context->checkpoint( $cursor, 100, $text );
		$this->at( 'undo_not_started' );
		$this->take_down( $context, $cursor );
		return StepResult::done( $text );
	}

	/**
	 * Whether a swap committed at $committed_at may still be undone at $now.
	 *
	 * @param int $committed_at Job::$committed_at.
	 * @param int $now          Unix time.
	 * @return bool
	 */
	public static function within_window( int $committed_at, int $now ): bool {
		return $committed_at > 0 && $now <= $committed_at + Undo::WINDOW_SECONDS;
	}

	/**
	 * Whether a cursor is an undo after the restored site was let out (wp wpcheckpoint job undo, or an undo answered
	 * after the release), at any position: "undo" before it changed the site, or a reverse, a question about its
	 * carry back, or its end. A cancel gives up the first (JobRepository::cancel_undo()) and is refused for the rest.
	 *
	 * @param array<string, mixed> $cursor The job's cursor.
	 * @return bool
	 */
	public static function undoing( array $cursor ): bool {
		return 'undo' === ( $cursor['phase'] ?? '' ) || self::undone( $cursor );
	}

	/**
	 * What ends a job whose swap was rolled back: cancelled when that was asked for; undone (Undone) when it was undone
	 * after the restored site was let out; otherwise failed with a retry starting at the final check.
	 *
	 * @param JobContext           $context Context.
	 * @param string               $reason  Why it was rolled back.
	 * @param string               $check   The check that failed (an id of CHECKS), when it was reversed for one.
	 * @param bool                 $undone  Whether it was undone after the restored site was let out.
	 * @param array<string, mixed> $cursor  The rollback's last cursor (what the check after an undo found).
	 * @return \RuntimeException Cancelled, Undone or RetryFrom.
	 */
	private function ended( JobContext $context, string $reason, string $check = '', bool $undone = false, array $cursor = array() ): \RuntimeException {
		if ( self::put_back_cancels( $cursor ) ) {
			return $this->put_back_ended( $context, $cursor );
		}
		$redo = self::redo_at( $cursor );
		if ( $redo > 0 ) {
			// A redo that did not stand: undone again, as of the undo it set out from (never cancelled: a cancel is refused
			// once a redo changes the site; never failed: a retry would start from the final check, and the restored copy
			// is no longer what the import left).
			return $this->redo_ended( $context, $reason, $check, $redo, $cursor );
		}
		if ( 0 !== $context->job()->cancel_requested && ! $undone ) {
			// An undo's put-back is not stopped by a cancel requested while it runs: it ends as the undo it is.
			return new Cancelled( 'The restore was cancelled; the site is as it was before it.' );
		}
		$text = self::REASONS[ $reason ] ?? $reason;
		if ( $undone ) {
			return $this->undone_ended( $context, $text, $cursor );
		}
		if ( self::REVERSED === $reason || self::UNDONE === $reason ) {
			// The restored copy is kept under its temporary names, next to the site, for a retry (the engine reclaims
			// it with the failed job's work after WORK_RETENTION_SECONDS); the retry checks and swaps again.
			$what = '' !== $check && isset( self::CHECKS[ $check ] ) ? ' What failed: ' . self::CHECKS[ $check ] . '.' : '';
			return new RetryFrom( trim( $text . $what . ' The swap was reversed; the restored copy is kept for a retry, which checks the site again.' . $this->visitor() ), SwapCheckStep::ID );
		}
		return new RetryFrom( trim( $text . ' The swap was rolled back: the site is as it was before the restore.' . $this->visitor() ), SwapCheckStep::ID );
	}

	/**
	 * What ends a put-back that ends cancelled, as its claim recorded (ended()). Only in WordPress: a run made without
	 * it never takes on a put-back (RollbackEligibility).
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  The put-back's last cursor.
	 * @return \RuntimeException
	 * @throws SwapPause With StepResult::leave() in a run made without WordPress.
	 */
	private function put_back_ended( JobContext $context, array $cursor ): \RuntimeException {
		$this->cli_only( 'put_back_ended' );
		$found = self::after_undo_text( $cursor ); // What the check of the site as put back found ('' when it passed).
		// A put-back that ends cancelled (as its claim recorded in the cursor, whatever the cancel request says now);
		// what the check of the site as put back found is said with it. One whose cursor could not be read keeps its
		// restored copy.
		$context->logger()->info( 'The site was put back as asked (wp wpcheckpoint job put-back); the restore is cancelled', array( 'restored copy' => ! empty( $cursor['keep_work'] ) ? 'kept' : 'removed' ) );
		self::log_found( $context, $cursor, $found );
		if ( ! empty( $cursor['keep_work'] ) ) {
			$days = (int) ( JobRepository::WORK_RETENTION_SECONDS / 86400 );
			if ( '' !== $found ) {
				return Cancelled::by_put_back(
					sprintf(
						/* translators: %d: days the restored copy is kept */
						SiteCheck::FAILED === ( $cursor['after_undo'] ?? '' ) ? __( 'The site was put back and the restore cancelled, but its check then failed; the job log says what. Restored copy kept %d days.', 'wp-checkpoint' ) : __( 'The site was put back and the restore cancelled, but it could not be checked; the job log says why. Restored copy kept %d days.', 'wp-checkpoint' ),
						$days
					)
				);
			}
			/* translators: %d: days the restored copy is kept */
			return Cancelled::by_put_back( sprintf( __( 'The site was put back and the restore cancelled. Whether it was a redo could not be told: its restored copy is kept %d days.', 'wp-checkpoint' ), $days ) );
		}
		if ( '' !== $found ) {
			return Cancelled::by_put_back(
				SiteCheck::FAILED === ( $cursor['after_undo'] ?? '' ) ? __( 'The site was put back and the restore cancelled, but the site\'s check then failed; the job log says what.', 'wp-checkpoint' ) : __( 'The site was put back and the restore cancelled, but the site could not be checked; the job log says why.', 'wp-checkpoint' )
			);
		}
		return Cancelled::by_put_back( __( 'The site was put back as it was before the restore, and the restore cancelled.', 'wp-checkpoint' ) );
	}

	/**
	 * What ends an undo after the restored site was let out (ended()). Only in WordPress: a run made without it never
	 * takes on a cursor with "out" (RollbackEligibility).
	 *
	 * @param JobContext           $context Context.
	 * @param string               $text    Why it was rolled back, in words.
	 * @param array<string, mixed> $cursor  The undo's last cursor.
	 * @return \RuntimeException
	 * @throws SwapPause With StepResult::leave() in a run made without WordPress.
	 */
	private function undone_ended( JobContext $context, string $text, array $cursor ): \RuntimeException {
		$this->cli_only( 'undone_ended' );
		$found = self::after_undo_text( $cursor ); // What the check of the site as put back found ('' when it passed).
		// What was written on the restored site since it was let out went with it, so nothing offers it as a retry:
		// a retry from the final check would also fail (the copy is no longer what the import left).
		// The message stays short (the job's progress message holds it); the reason is in the log (reverse()).
		$context->logger()->info( 'The restore was undone', array( 'reason' => $text ) );
		self::log_found( $context, $cursor, $found );
		$days = (int) ( JobRepository::WORK_RETENTION_SECONDS / 86400 );
		if ( self::putting_back( $cursor ) ) {
			if ( '' !== $found ) {
				return new Undone(
					sprintf(
						/* translators: %d: days the restored copy is kept */
						SiteCheck::FAILED === ( $cursor['after_undo'] ?? '' ) ? __( 'The site was put back, but its check then failed; the job log says what. Restored copy kept %d days.', 'wp-checkpoint' ) : __( 'The site was put back, but it could not be checked; the job log says why. Restored copy kept %d days.', 'wp-checkpoint' ),
						$days
					)
				);
			}
			/* translators: %d: days the restored copy is kept */
			return new Undone( sprintf( __( 'The site was put back as it was before the restore. The restored copy is kept for %d days.', 'wp-checkpoint' ), $days ) );
		}
		return new Undone( self::undone_text( $cursor ) );
	}

	/**
	 * What the check of the site as put back found, in the job log next to the end that says "the job log says what"
	 * (check_undone() wrote it when it found it, which may be far above the log's tail); nothing when it passed.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  The last cursor (after_undo).
	 * @param string               $found   after_undo_text().
	 * @return void
	 */
	private static function log_found( JobContext $context, array $cursor, string $found ): void {
		if ( '' === $found ) {
			return;
		}
		$context->logger()->warning(
			SiteCheck::FAILED === ( $cursor['after_undo'] ?? '' ) ? 'The check of the site as put back failed' : 'The site as put back could not be checked',
			array( 'found' => $found )
		);
	}

	/**
	 * The sentence a run made without WordPress adds to how the job ended: a visitor's request put the site back.
	 *
	 * @return string
	 */
	private function visitor(): string {
		return $this->host->web() ? ' A visitor\'s request put the site back, as no WP-CLI run went on with the swap.' : '';
	}

	/**
	 * What an undo after the restored site was let out says at its end (not a put-back's), with what the check of the
	 * site as put back found when it did not pass (Undone's message; JobRepository::settle_undone() writes it when the
	 * site is kept at the question that follows: AFTER_UNDO_QUESTION).
	 *
	 * @param array<string, mixed> $cursor The undo's last cursor.
	 * @return string
	 */
	public static function undone_text( array $cursor ): string {
		$days = (int) ( JobRepository::WORK_RETENTION_SECONDS / 86400 );
		if ( '' !== self::after_undo_text( $cursor ) ) {
			// What was found is in the job log (check_undone() wrote it when it found it); this text is written also
			// without a run (JobRepository::settle_undone()), so it fits the column whole.
			return sprintf(
				/* translators: %d: days the restored copy is kept */
				SiteCheck::FAILED === ( $cursor['after_undo'] ?? '' ) ? __( 'The restore was undone, but the site\'s check then failed; the job log says what. Restored copy kept %d days.', 'wp-checkpoint' ) : __( 'The restore was undone, but the site could not be checked; the job log says why. Restored copy kept %d days.', 'wp-checkpoint' ),
				$days
			);
		}
		/* translators: %d: days the restored copy is kept */
		return sprintf( __( 'The restore was undone: the site is as it was before it. The restored copy is kept for %d days after the undo.', 'wp-checkpoint' ), $days );
	}

	/**
	 * What ends a redo that did not stand, put back as the undo left it: undone as of that undo (Undone::back()).
	 *
	 * @param JobContext           $context Context.
	 * @param string               $reason  Why it was rolled back: one of REASONS, or a text of this tick.
	 * @param string               $check   The check that failed (an id of CHECKS), when it was reversed for one.
	 * @param int                  $at      The time of the undo.
	 * @param array<string, mixed> $cursor  The rollback's last cursor.
	 * @return Undone
	 */
	private function redo_ended( JobContext $context, string $reason, string $check, int $at, array $cursor ): Undone {
		$this->cli_only( 'redo_ended' );
		$why = (string) ( $cursor['reason'] ?? '' );
		if ( self::putting_back( $cursor ) ) {
			// Put back as asked while it was half made: undone again as of the undo, its restored copy kept as before
			// (never cancelled: that would reclaim the copy, the only one of what was written on the restored site).
			$context->logger()->warning( 'The redo was put back as asked (wp wpcheckpoint job put-back): the site is as the undo left it' );
			$found = self::after_undo_text( $cursor );
			self::log_found( $context, $cursor, $found );
			if ( '' !== $found ) {
				return Undone::back(
					SiteCheck::FAILED === ( $cursor['after_undo'] ?? '' ) ? __( 'The redo was put back as the undo left it, but the site\'s check then failed; the job log says what.', 'wp-checkpoint' ) : __( 'The redo was put back as the undo left it, but the site could not be checked; the job log says why.', 'wp-checkpoint' ),
					$at
				);
			}
			return Undone::back( __( 'The redo was put back as asked: the site is as the undo left it, and its restored copy is kept as before.', 'wp-checkpoint' ), $at );
		}
		if ( self::REVERSED === $why ) {
			$what = isset( self::CHECKS[ $check ] ) ? self::CHECKS[ $check ] : self::CHECKS['unknown'];
			$context->logger()->warning( 'The redo was swapped back out: a check of the site after it found it broken', array( 'check' => $what ) );
			return Undone::back( __( 'The redo was reversed: the site\'s check after it failed; the job log says which. The site is as the undo left it.', 'wp-checkpoint' ), $at );
		}
		if ( self::UNDONE === $why ) {
			$context->logger()->warning( 'The redo was swapped back out: the site could not be checked after it, and the restore\'s policy is to undo' );
			return Undone::back( __( 'The redo was reversed: the site could not be checked after it, and the policy is to undo. The site is as the undo left it.', 'wp-checkpoint' ), $at );
		}
		$text = self::REASONS[ $reason ] ?? $reason;
		$context->logger()->warning( 'The redo stopped and was rolled back', array( 'reason' => $text ) );
		return Undone::back( __( 'The redo stopped and was rolled back; the job log says why. The site is as the undo left it.', 'wp-checkpoint' ), $at );
	}

	/**
	 * Whether an undo after the restored site was let out (not a put-back) asks, at its end, whether to keep the site it
	 * put back: its check failed or could not tell (check_undone()).
	 *
	 * @param array<string, mixed> $cursor Cursor ("reverted").
	 * @return bool
	 */
	private static function asks_after_undo( array $cursor ): bool {
		return 'reverted' === ( $cursor['phase'] ?? '' ) && self::undone( $cursor ) && ! self::putting_back( $cursor ) && isset( $cursor['after_undo'] ) && SiteCheck::PASSED !== $cursor['after_undo'];
	}

	/**
	 * Ask whether to keep the site an undo put back, which failed its check or could not be checked: the site is let go
	 * and recorded as untouched, and the maintenance file is down (end_back()), so the site is open while the question
	 * waits: in maintenance mode its back end and every WP-CLI command (Cli\HeldGuard) would be closed, and nobody could
	 * look at the site before they answer. What was found is written to the work directory (RestoreFiles::AFTER_UNDO),
	 * then the position recorded ("undone_ask", with the time of the undo: a redo from here, and the deadline, count
	 * from it).
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor ("reverted").
	 * @return StepResult
	 */
	private function ask_after_undo( JobContext $context, array $cursor ): StepResult {
		$this->cli_only( 'ask_after_undo' );
		$found = self::after_undo_text( $cursor );
		ExportPlan::write(
			$context->work_path(),
			RestoreFiles::AFTER_UNDO,
			array(
				'verdict' => (string) $cursor['after_undo'],
				'found'   => $found,
			)
		);
		$cursor = array(
			'phase'     => 'undone_ask',
			'mark'      => $cursor['mark'] ?? '',
			'reason'    => (string) ( $cursor['reason'] ?? self::ASKED ),
			'check'     => (string) ( $cursor['check'] ?? '' ),
			'undone_at' => $this->now(),
			'ask'       => $this->random(), // This asking: an answer counts only when it was given to it (answered()).
		) + array_intersect_key( $cursor, array_flip( array( 'out', 'after_undo', 'after_undo_found' ) ) );
		$context->checkpoint( $cursor, 100, __( 'Waiting for your decision on 1 question', 'wp-checkpoint' ) );
		$this->at( 'undone_ask_recorded' );
		$context->logger()->warning( 'The site as put back by the undo did not pass its check; it is open, and the undo asks whether to keep it or swap the restored copy back in', array( 'found' => $found ) );
		return $this->after_undo_question( $context, $cursor );
	}

	/**
	 * The question of "undone_ask".
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor ("undone_ask").
	 * @return StepResult
	 */
	private function after_undo_question( JobContext $context, array $cursor ): StepResult {
		return RestoreAsk::ask(
			$context,
			$cursor,
			array(
				array(
					'id'      => self::AFTER_UNDO_QUESTION,
					'kind'    => self::AFTER_UNDO_KIND,
					'file'    => RestoreFiles::AFTER_UNDO,
					'choices' => array( RestoreJob::KEEP, self::REDO ),
				),
			),
			__( 'Waiting for your decision on 1 question', 'wp-checkpoint' )
		);
	}

	/**
	 * An undo that asks whether to keep the site it put back: asked again until it is answered; swapped back in by the
	 * redo's own way (REDO: the answer is its confirmation, every check of the redo is made; "redo" recorded first, so
	 * that a redo given up ends as one); kept (KEEP, ended at the answer itself, JobRepository::answer(); one that
	 * reached the step another way ends here the same).
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor ("undone_ask").
	 * @return StepResult
	 * @throws Undone When the site is kept.
	 */
	private function undone_asked( JobContext $context, Queries $db, array $cursor ): StepResult {
		$this->cli_only( 'undone_asked' );
		$answer = self::answered( $context->options(), $cursor, self::AFTER_UNDO_QUESTION );
		$at     = (int) ( $cursor['undone_at'] ?? 0 );
		if ( RestoreJob::KEEP === $answer ) {
			$context->logger()->warning( 'The site as put back by the undo was kept, as chosen' );
			self::log_found( $context, $cursor, self::after_undo_text( $cursor ) );
			throw Undone::back( self::undone_text( $cursor ), $at );
		}
		if ( self::REDO !== $answer ) {
			$this->take_down( $context, $cursor );
			return $this->after_undo_question( $context, $cursor );
		}
		$context->logger()->warning( 'The restored copy is swapped back in, as answered after the undo' );
		try {
			$attempt = (int) ( ExportPlan::read( $context->work_path(), RestoreFiles::SWAP_PLAN )['attempt'] ?? 0 );
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \RuntimeException $e ) {
			$attempt = 0; // The redo's own check says that the plan cannot be read.
		}
		$cursor = self::redo_cursor( $attempt, (string) ( $cursor['mark'] ?? '' ), $at );
		$context->checkpoint( $cursor, 5, __( 'Getting ready to swap the restored copy back in', 'wp-checkpoint' ) );
		return $this->redo( $context, $db, $cursor );
	}

	/**
	 * A redo before it changed the site ("redo"): the time a redo can be made in (Undo::WINDOW_SECONDS from the undo),
	 * then the checks that can change while it waited (Redo::again(): what is in the way, the plan, where its entries
	 * are, the tables made since, this plugin's copy; the plan's attempt the one the redo was asked for), then the swap
	 * getting ready as a swap does (ready(): no time limit, the site's directories where the staging layout has them,
	 * the plan as the final check writes it, someone else's maintenance file waited out). What does not hold gives the
	 * redo up (give_up_redo()); then the swap (swap()).
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor ("redo").
	 * @return StepResult
	 * @throws Undone When it is given up.
	 */
	private function redo( JobContext $context, Queries $db, array $cursor ): StepResult {
		$this->cli_only( 'redo' );
		if ( 0 !== $context->job()->cancel_requested ) {
			// Asked for while a run held it (JobRepository::cancel_redo()): seen by every run before it changes the site,
			// not only by the write that records "enter" (a run that waits for someone else's maintenance file would
			// otherwise wait on).
			throw $this->give_up_redo( $context, $cursor, __( 'It was cancelled.', 'wp-checkpoint' ) );
		}
		$now = $this->now(); // Read once: the guard and redo_check() must say the same of the window.
		if ( ! Redo::within_window( self::redo_at( $cursor ), $now ) ) {
			// Before the proof: giving the redo up needs nothing of the restore's own connection (redo_check() says why
			// without asking it anything).
			throw $this->give_up_redo( $context, $cursor, $this->redo_check( $context, $db, $cursor, $now ) );
		}
		// Before the redo's own checks read anything over this connection, as where a swap starts, in every tick of a redo
		// that waits (for someone else's maintenance file). Not read fails the job where it is (the site stays as the undo
		// left it), for a retry that comes back here; it does not give the redo up. The proof right before the first
		// change of the site is swap()'s, in the tick that enters it.
		SameData::prove( $db, $context->fence(), array( $context, 'confirm_lease' ), $this->parts['pause_ms'] ?? null, sprintf( SameData::CANCEL_REDO, $context->job()->id ) );
		$why = $this->redo_check( $context, $db, $cursor, $now );
		if ( '' !== $why ) {
			throw $this->give_up_redo( $context, $cursor, $why );
		}
		try {
			$waiting = $this->ready( $context, $db, $cursor );
		} catch ( LockLost $e ) {
			throw $e;
		} catch ( StaleJob $e ) {
			throw $e;
		} catch ( TransientFailure $e ) {
			throw $e;
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \RuntimeException $e ) {
			throw $this->give_up_redo( $context, $cursor, $e->getMessage() );
		}
		if ( null !== $waiting ) {
			return $waiting;
		}
		return $this->swap( $context, $db, $cursor );
	}

	/**
	 * Why a redo does not go on now ('' when it does): the time it can be made in ran out, or Redo::again() says why.
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor ("redo", "redo_ask").
	 * @param int                  $now     The time, as the caller read it.
	 * @return string
	 */
	private function redo_check( JobContext $context, Queries $db, array $cursor, int $now ): string {
		$this->cli_only( 'redo_check' );
		$at = self::redo_at( $cursor );
		if ( ! Redo::within_window( $at, $now ) ) {
			/* translators: 1: days, 2: date and time of the undo (UTC) */
			return sprintf( __( 'a redo can be made for %1$d days after the undo (%2$s UTC), and that time ran out.', 'wp-checkpoint' ), (int) ( Undo::WINDOW_SECONDS / 86400 ), gmdate( 'Y-m-d H:i', $at ) );
		}
		$this->at( 'redo_checking' );
		$seen = $this->redo_gate()->again( $context->job(), $at, $db );
		if ( '' !== $seen['why'] ) {
			return $seen['why'];
		}
		if ( (int) ( $cursor['attempt'] ?? 0 ) !== $seen['attempt'] ) {
			return __( 'The restore\'s plan is not the one the redo was asked for.', 'wp-checkpoint' );
		}
		return '';
	}

	/**
	 * Give a redo up before it changed the site: undone again as of the undo it set out from (Undone::back()), the site
	 * as the undo left it (no maintenance file was put up, or it was taken down before the position said so).
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor (its undone_at).
	 * @param string               $why     Why.
	 * @return Undone
	 */
	private function give_up_redo( JobContext $context, array $cursor, string $why ): Undone {
		$this->cli_only( 'give_up_redo' );
		$context->logger()->warning( 'The redo was given up before it changed the site', array( 'reason' => $why ) );
		return Undone::back( __( 'The redo did not go on; the job log says why. The site stays as the undo left it.', 'wp-checkpoint' ), self::redo_at( $cursor ) );
	}

	/**
	 * Give a redo up after its maintenance file was put up and before anything was renamed, when where the plan's
	 * entries are or the tables made since no longer hold (Redo::still_in_place()): the file taken down first, then the
	 * site recorded as untouched ("redo_stopped"), then the end (give_up_redo()). A run that dies between the two finds
	 * "enter" and rolls back (nothing to put back: it ends as a redo rolled back); one that dies after takes the file
	 * down again and gives up the same (run()).
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor ("enter").
	 * @param string               $why     Why.
	 * @return Undone
	 * @throws TransientFailure When the file cannot be taken down yet (swap() then rolls back).
	 */
	private function stop_redo( JobContext $context, array $cursor, string $why ): Undone {
		$this->cli_only( 'stop_redo' );
		$context->logger()->warning( 'Checked once more with the maintenance file up, the redo no longer holds; it is given up', array( 'reason' => $why ) );
		$this->take_down( $context, $cursor );
		$this->at( 'redo_stop_down' );
		$cursor = array(
			'phase'     => 'redo_stopped',
			'attempt'   => $cursor['attempt'],
			'mark'      => $cursor['mark'],
			'undone_at' => self::redo_at( $cursor ),
		);
		$context->checkpoint( $cursor, 20, __( 'The redo stopped before it changed the site', 'wp-checkpoint' ) );
		$this->at( 'redo_stop_recorded' );
		return $this->give_up_redo( $context, $cursor, $why );
	}

	/**
	 * A redo that asked how to go on after its carry failed ("redo_ask"): asked again until it is answered; given up
	 * (KEEP: ended at the answer itself, JobRepository::answer(); one that reached the step another way ends here the
	 * same); or swapped back in without the carry (REDO), its checks made again, then "redo" recorded with "carry"
	 * "skip", where the rows that would be lost are compared with the ones listed once the file is held (carry_in()).
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor ("redo_ask").
	 * @return StepResult
	 * @throws Undone When it is given up.
	 */
	private function redo_asked( JobContext $context, Queries $db, array $cursor ): StepResult {
		$this->cli_only( 'redo_asked' );
		$answer = self::answered( $context->options(), $cursor, self::REDO_CARRY_QUESTION );
		if ( RestoreJob::KEEP === $answer ) {
			throw $this->give_up_redo( $context, $cursor, __( 'It was given up as chosen.', 'wp-checkpoint' ) );
		}
		if ( self::REDO !== $answer ) {
			return $this->redo_question( $context, $cursor, $this->redo_carry_names( $context ) );
		}
		$cursor          = self::redo_cursor( (int) $cursor['attempt'], (string) $cursor['mark'], self::redo_at( $cursor ) );
		$cursor['carry'] = 'skip';
		$context->checkpoint( $cursor, 5, __( 'Getting ready to swap the restored copy back in', 'wp-checkpoint' ) );
		return $this->redo( $context, $db, $cursor );
	}

	/**
	 * How often the cursor's question was asked again because its answer could not be acted on (unread()).
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return int
	 */
	public static function unread_count( array $cursor ): int {
		return max( 0, (int) ( $cursor['unread'] ?? 0 ) );
	}

	/**
	 * A question as it is asked now: as it is, or, asked again because its answer could not be acted on (unread()), with
	 * what that changes of it (its kind).
	 *
	 * @param array<string, mixed> $cursor   Cursor.
	 * @param array<string, mixed> $question The question.
	 * @param array<string, mixed> $again    What it is asked again with.
	 * @return array<string, mixed>
	 */
	private static function again( array $cursor, array $question, array $again ): array {
		return self::unread_count( $cursor ) > 0 ? array_replace( $question, $again ) : $question;
	}

	/**
	 * An answer to undo, or to put the site back, that could not be acted on: the restore's own connection did not read
	 * what WordPress had written (Restore\SameData), and nothing was changed. The job does not fail and the answer does
	 * not stand: the cursor, where it is, records a new asking ("ask", never the one before: it carries the count) and
	 * that the question is asked again for this ("unread", the count), in one write; the caller then asks the question
	 * again, as its "unread" kind, which says what was seen and that the other answer is the way out.
	 *
	 * A run that dies before the write finds the answer standing and proves it again. One that dies after it, before
	 * the question is written (the Runner's write), finds an asking no answer was given to, and asks.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor ("committed" at "ask", "carry_ask").
	 * @param int                  $percent The progress to record.
	 * @param string               $point   The seam after the write.
	 * @return array<string, mixed> The cursor as recorded.
	 */
	private function unread( JobContext $context, array $cursor, int $percent, string $point ): array {
		$count            = self::unread_count( $cursor ) + 1;
		$cursor['unread'] = $count;
		$cursor['ask']    = $this->random() . '.' . $count;
		$context->checkpoint( $cursor, $percent, __( 'Waiting for your decision on 1 question', 'wp-checkpoint' ) );
		$this->at( $point );
		$context->logger()->warning( 'The answer could not be acted on: the restore\'s own database connection did not read what WordPress had just written for this job. Nothing was changed; the question is asked again', array( 'times' => $count ) );
		return $cursor;
	}

	/**
	 * The answer to one of the swap's questions (of a restored site that could not be checked, of an undo's carry that
	 * failed, of a redo's carry, of the site an undo put back), when it was given to the asking the cursor records
	 * ("ask": every asking records one in the write that records its position, and JobRepository::answer() records which
	 * asking an answer was given to, in its write). An answer left in the options from an earlier asking (an earlier
	 * undo or put-back of the same job, an answer that could not be acted on, unread(), or one voided because the rows
	 * it was about changed) is not taken for a new one, even by a run that finds the position recorded and the question
	 * not written yet (the two are separate writes). A cursor without an asking (written before every asking recorded
	 * one) has no answer: the step records one and asks again. Null when there is none for this asking.
	 *
	 * The one place the answers to these questions are read (AnswerReadsTest).
	 *
	 * @param array<string, mixed> $options The job's options.
	 * @param array<string, mixed> $cursor  Cursor ("committed" at "ask", "carry_ask", "undone_ask", "redo_ask").
	 * @param string               $id      The question.
	 * @return mixed
	 */
	public static function answered( array $options, array $cursor, string $id ) {
		$ask   = (string) ( $cursor['ask'] ?? '' );
		$given = (string) ( $options[ JobRepository::ANSWERED ][ $id ] ?? '' );
		if ( '' === $ask || $given !== $ask ) {
			return null;
		}
		return $options['answers'][ $id ] ?? null;
	}

	/**
	 * A cursor that asks, with the asking it records: as it is, or, when it records none (written before every asking
	 * recorded one), with a new one, written before the question is asked. No answer was given to an asking made here.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor ("committed" at "ask", "carry_ask").
	 * @param int                  $percent The progress to record.
	 * @param string               $point   The seam after the write.
	 * @return array<string, mixed>
	 */
	private function asking( JobContext $context, array $cursor, int $percent, string $point ): array {
		if ( is_string( $cursor['ask'] ?? null ) && '' !== $cursor['ask'] ) {
			return $cursor;
		}
		$cursor['ask'] = $this->random();
		$context->checkpoint( $cursor, $percent, __( 'Waiting for your decision on 1 question', 'wp-checkpoint' ) );
		$this->at( $point );
		return $cursor;
	}

	/**
	 * The checks of a redo (Redo), as JobActions has them (tests give the step its own: the "redo" part).
	 *
	 * @return Redo
	 */
	private function redo_gate(): Redo {
		if ( isset( $this->parts['redo'] ) && $this->parts['redo'] instanceof Redo ) {
			return $this->parts['redo'];
		}
		return \WPCheckpoint\Plugin::instance()->job_actions()->redo_gate();
	}

	/**
	 * Swap a swap that was made back out: the direction recorded first ("reverse", with the reason; from here on no
	 * run goes forward again), then the site put back from what is there exactly as the rollback does it (the
	 * maintenance file held before the first rename, the directories and the tables in reverse plan order, "restored"
	 * recorded while the file is held, "reverted" once it is let go, the file taken down), and the job ended with
	 * the reason. Called from the "forget" post-swap step while the file is still held (nothing of the restored site
	 * was served): after a failed verdict, and after one that could not tell when the policy says undo; and from
	 * the "ask" step when the answer is undo (the site was let out: $out). There is no undo of a job that ended yet
	 * (4c-C).
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor (its attempt and mark).
	 * @param string               $reason  Why: one of REASONS.
	 * @param string               $check   The check that failed (an id of CHECKS), or ''.
	 * @param bool                 $out     Whether the site was let out before (an undo answered after the release):
	 *                                      recorded, so that a run that takes over waits for another maintenance file
	 *                                      too (hold_for_renames()).
	 * @return \RuntimeException What ends the job, for the caller to throw.
	 * @throws TransientFailure When what is there cannot be told (the reverse goes on later).
	 */
	private function reverse( JobContext $context, Queries $db, array $cursor, string $reason, string $check = '', bool $out = false ): \RuntimeException {
		if ( ! isset( self::REASONS[ $reason ] ) ) {
			$reason = self::REVERSED;
		}
		$cursor = array(
			'phase'   => 'reverse',
			'attempt' => $cursor['attempt'],
			'mark'    => $cursor['mark'] ?? '',
			'reason'  => $reason,
			'check'   => isset( self::CHECKS[ $check ] ) ? $check : '',
		) + ( $out ? array() : self::redo_keys( $cursor ) ); // Undone after a redo was let out: an undo of its own.
		if ( $out ) {
			$cursor['out'] = true;
		}
		$context->checkpoint( $cursor, 88, $this->host->putting_back() );
		$context->logger()->warning(
			'The swap is reversed after it was made',
			array(
				'reason' => self::REASONS[ $reason ],
				'check'  => '' === $cursor['check'] ? '' : self::CHECKS[ $cursor['check'] ],
			)
		);
		$this->at( 'reverse_recorded' );
		return $this->roll_back( $context, $db, $cursor, $reason );
	}

	/**
	 * What follows the swap, a step at a time: the caches, the rewrite rules, the mark for the fallback events,
	 * the maintenance file.
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor ("committed").
	 * @return StepResult
	 * @throws TransientFailure When the maintenance file cannot be taken down yet.
	 * @throws \RuntimeException When the position is not one this version wrote (not FINAL: the job holds the site).
	 * @throws NotReadBack When an undo no answer stands behind cannot be proved (a failure that can be retried).
	 */
	private function after( JobContext $context, Queries $db, array $cursor ): StepResult {
		$this->cli_only( 'after' );
		$entries = null;
		while ( true ) {
			switch ( (string) ( $cursor['post'] ?? '' ) ) {
				case 'cache':
					// Before anything reads the site through WordPress (this process holds the old site's options), and
					// before visitors can: the maintenance file is still held, so a flush that has to wait does so behind it.
					$this->flush( $context );
					$this->at( 'flushed' );
					$cursor['post'] = 'verify';
					break;
				case 'verify':
					// Where the restored site is checked before it is let out, behind the held file. Each run that checks
					// writes the self-check row first (Restore\SelfCheck: a new one-time value and the hash of a new pass
					// key, in the options table swapped in, in its fenced transaction), so that the self-check route
					// answers this run and no earlier one, then the hash of the same key into the maintenance file's data
					// file (held as before), so that the file lets this run's requests through and no earlier run's. Then
					// the checks (Restore\SiteCheck, through the web server; a "verify" part in tests). What could not be
					// told is checked again, at most CHECK_TRIES times, after the waits of CHECK_WAITS, each try in a
					// tick of its own. The verdict is made durable before anything acts on it: a run that dies after it
					// is continued by one that reads the verdict, not by one that checks again (the second check may be
					// unable to decide, and a site found broken would stay).
					if ( ! isset( $cursor['verdict'] ) ) {
						$key   = SelfCheck::random();
						$nonce = SelfCheck::random();
						$fence = $context->fence();
						SelfCheck::put( $db, $fence, SelfCheck::table( $this->base_prefix() ), SelfCheck::value( $fence['id'], $nonce, hash( 'sha256', $key ) ) );
						$this->let_through( $context, $this->maintenance( $cursor ), hash( 'sha256', $key ) );
						$this->at( 'self_check_written' );
						$found = $this->check_site( $context, $db, $key, $nonce, $cursor );
						$this->at( 'verified' );
						$tries = (int) ( $cursor['tries'] ?? 0 ) + 1;
						if ( SiteCheck::UNKNOWN === $found['verdict'] && $tries < self::CHECK_TRIES ) {
							$cursor['tries']  = $tries;
							$cursor['unsure'] = self::finding( $found );
							$context->checkpoint( $cursor, 86, __( 'Checking the restored site', 'wp-checkpoint' ) );
							$wait = self::CHECK_WAITS[ $tries - 1 ];
							$text = self::unchecked_text( $cursor['unsure'] );
							$context->logger()->info(
								'The restored site could not be checked yet; it is checked again',
								array(
									'try'   => $tries,
									'found' => $text,
									'wait'  => $wait,
								)
							);
							// What was found is in the line above, each try; the message has the few words that fit.
							/* translators: 1: seconds, 2: this try, 3: the most tries */
							return StepResult::wait( $wait, $cursor, sprintf( __( 'The restored site could not be checked yet; it is checked again in %1$d seconds (try %2$d of %3$d). The job log says why.', 'wp-checkpoint' ), $wait, $tries, self::CHECK_TRIES ) );
						}
						unset( $cursor['tries'], $cursor['unsure'] );
						$cursor['verdict'] = $found['verdict'];
						$cursor['check']   = SiteCheck::PASSED === $found['verdict'] ? '' : self::check_id( $found );
						if ( SiteCheck::UNKNOWN === $found['verdict'] ) {
							$cursor['unverified'] = self::finding( $found );
						}
						$context->checkpoint( $cursor, 86, __( 'Checking the restored site', 'wp-checkpoint' ) );
						$this->at( SiteCheck::FAILED === $found['verdict'] ? 'verify_failed' : 'verdict_recorded' );
					}
					$cursor['post'] = 'forget';
					break;
				case 'forget':
					// The self-check row goes once the verdict is recorded and before anything acts on it (the reverse,
					// the release): a step of its own, done again by a run that takes over after the verdict (none there
					// is done), so that no outcome leaves it in the site's options table. The maintenance file stops
					// letting the checks through first (held, with no pass).
					$this->refresh( $context, $this->maintenance( $cursor ), true );
					SelfCheck::remove( $db, $context->fence(), SelfCheck::table( $this->base_prefix() ) );
					$this->at( 'self_check_removed' );
					if ( SiteCheck::FAILED === ( $cursor['verdict'] ?? '' ) ) {
						throw $this->reverse( $context, $db, $cursor, self::REVERSED, (string) ( $cursor['check'] ?? '' ) );
					}
					if ( SiteCheck::UNKNOWN === ( $cursor['verdict'] ?? '' ) ) {
						$context->logger()->warning( 'The restored site could not be checked', array( 'found' => self::unchecked_text( (array) ( $cursor['unverified'] ?? array() ) ) ) );
						if ( RestoreJob::UNDO === $this->unverified_choice( $context, false ) ) {
							// Said up front (the restore policy): undone behind the held file, nothing of the restored site served.
							throw $this->reverse( $context, $db, $cursor, self::UNDONE );
						}
					}
					unset( $cursor['verdict'], $cursor['check'] );
					$cursor['post'] = 'release';
					break;
				case 'release':
					// The swap is recorded as made and the cache is flushed: the maintenance file lapses again, refreshed
					// step by step from here on.
					$this->release( $context, $this->maintenance( $cursor ) );
					$this->at( 'unheld_commit' );
					$cursor['post'] = 'rewrite';
					break;
				case 'rewrite':
					$entries = $entries ?? $this->entries( $context, $db, $cursor );
					$this->refresh( $context, $this->maintenance( $cursor ), false );
					foreach ( $entries['tables'] as $entry ) {
						if ( SwapPlan::TABLE_OF === $entry['kind'] && $this->is_options( $entry['live'] ) ) {
							$context->confirm_lease();
							$db->write( 'DELETE FROM ' . SqlWriter::identifier( $entry['live'] ) . ' WHERE option_name = ?', array( 'rewrite_rules' ) );
						}
					}
					$this->at( 'rewrite' );
					$cursor['post'] = 'cron';
					break;
				case 'cron':
					// The restored cron option has none of this installation's fallback events: the plugin sets them
					// again on its next request, with the restored site loaded (Plugin::after_swap()).
					$this->refresh( $context, $this->maintenance( $cursor ), false );
					$context->confirm_lease();
					$db->write(
						'INSERT INTO ' . SqlWriter::identifier( $this->base_prefix() . 'options' ) . ' (option_name, option_value, autoload) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)',
						array( StoredNames::AFTER_SWAP, (string) $this->now(), 'yes' )
					);
					$this->at( 'cron' );
					$cursor['post'] = isset( $cursor['unverified'] ) ? 'ask' : 'exit';
					break;
				case 'ask':
					// The restored site could not be checked: it is let out (the file let go, the rewrite rules and the
					// cron mark written, the file taken down), and whether to keep it is asked before the end, unless the
					// policy or an answer says it. Undone after it was let out: what was written on it since is gone (the question says so),
					// and the file is held again before the first rename (reverse()).
					$choice = $this->unverified_choice( $context, true, $cursor );
					if ( RestoreJob::UNDO === $choice && Maintenance::OTHER === $this->maintenance( $cursor )->state() ) {
						// The site is live: someone else's file (an update in progress, or one left by an update that
						// stopped, or by an earlier restore) is waited out before the undo is recorded, so nothing is
						// counted against it and the answer is read again on the next tick.
						$left = $this->release_left( $context );
						if ( JobActions::LEFT_GONE !== $left['outcome'] ) {
							return self::waits_for_file( $context, $cursor, self::other_file( $left ), self::other_file_detail( $left ) );
						}
					}
					if ( RestoreJob::UNDO === $choice ) {
						// The restored site was let out, days ago maybe: proved before the direction is recorded. Not read,
						// an answer does not stand and the question is asked again, saying so (unread()): "keep" is the way
						// out. Not read with no answer behind the choice (a policy; the policy's undo is made before the
						// site is let out, so this is not reached with one): the job fails where it is, for a retry.
						try {
							SameData::prove( $db, $context->fence(), array( $context, 'confirm_lease' ), $this->parts['pause_ms'] ?? null );
						} catch ( NotReadBack $e ) {
							if ( RestoreJob::UNDO !== self::answered( $context->options(), $cursor, self::UNVERIFIED_QUESTION ) ) {
								throw $e;
							}
							$cursor = $this->unread( $context, $cursor, 90, 'unverified_unread_recorded' );
							$choice = 'ask';
						}
					}
					if ( RestoreJob::UNDO === $choice ) {
						$context->logger()->warning( 'The restored site could not be checked; the swap is undone as chosen' );
						throw $this->reverse( $context, $db, $cursor, self::UNDONE, '', true );
					}
					if ( RestoreJob::KEEP !== $choice ) {
						// Open to visitors while it waits for the answer: the file let go would still answer with the
						// maintenance page for up to ten minutes, so it comes down now (again on the way out).
						// The asking is recorded before the question is written: an answer counts only for it (answered()).
						$cursor = $this->asking( $context, $cursor, 90, 'unverified_ask_recorded' );
						$this->flush( $context );
						$this->take_down( $context, $cursor );
						$this->at( 'asked' );
						return RestoreAsk::ask(
							$context,
							$cursor,
							array(
								self::again(
									$cursor,
									array(
										'id'      => self::UNVERIFIED_QUESTION,
										'kind'    => self::UNVERIFIED_KIND,
										'choices' => array( RestoreJob::KEEP, RestoreJob::UNDO ),
									),
									array(
										'kind' => self::UNVERIFIED_UNREAD_KIND,
									)
								),
							),
							__( 'Waiting for your decision on 1 question', 'wp-checkpoint' )
						);
					}
					$context->logger()->warning( 'The restored site could not be checked; it is kept as chosen' );
					unset( $cursor['unverified'], $cursor['ask'], $cursor['unread'] );
					$cursor['post'] = 'exit';
					break;
				case 'exit':
					// Let go first: an undo given up comes here with the file still held when a run died taking it down
					// to ask (carry_question()), and what a run that dies from here on leaves must lapse. Where it was
					// let go before (the "release" above), its time is written anew, as a refresh writes it.
					$this->release( $context, $this->maintenance( $cursor ) );
					// Again: requests that came while a stopped run waited may have cached the restored options before
					// the writes above.
					$this->flush( $context );
					$cursor = array(
						'phase'   => 'done',
						'attempt' => $cursor['attempt'],
						'mark'    => $cursor['mark'],
					);
					$context->checkpoint( $cursor, 100, __( 'The restored site is in place', 'wp-checkpoint' ) );
					$this->at( 'done_recorded' );
					$this->loader_out( $context, $db, $cursor );
					$this->take_down( $context, $cursor );
					$this->at( 'exited' );
					return $this->completed( $context );
				default:
					throw new \RuntimeException( 'The position of the swap is not one this version wrote; the job row was changed. Nothing was changed by this run: look at the site before you go on.' ); // Not FINAL: the job may hold the site.
			}
			$context->checkpoint( $cursor, 90, __( 'The restored site is in place', 'wp-checkpoint' ) );
		}
	}

	/**
	 * Before the swap (the work directory is read here, never later): every entry of the plan is exactly what the
	 * final check builds from the staging layout and the table plan. A directory unit: a staged group's live
	 * directory, staged copy and old path, or an entry of the staged other content (not a drop-in), each as
	 * StagingLayout names it. A table: its temporary name the plan's for its final name, its old name the one
	 * TempTables gives it; a live table moved aside: not a table of the backup, its old name the same way. The
	 * rollback, which must not read the work directory, holds the entries to their shape only (SwapRules::invalid()).
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor (its attempt).
	 * @param array<string, mixed> $staging The staging layout's record (RestoreFilesPreflightStep::staging()).
	 * @return void
	 * @throws RetryFrom When an entry is not one the final check writes (the check writes the plan again).
	 */
	private function check_plan( JobContext $context, Queries $db, array $cursor, array $staging ): void {
		$job     = $context->job();
		$layout  = RestoreFilesPreflightStep::layout_of( $staging, $job );
		$loaded  = RestorePreflightStep::load_plan( $context->work_path() );
		$staged  = (array) $staging['staged'];
		$entries = $this->entries( $context, $db, $cursor );
		$other   = StagingLayout::OTHER;
		// The site the plan was written for is this one: the WordPress directory and the table prefix as they are now.
		$real = Paths::real( (string) ( $this->parts['abspath'] ?? ABSPATH ) );
		$site = $entries['site'][0] ?? null;
		if ( array() === $entries['site'] ) {
			throw new SiteChanged( 'The swap\'s plan was written by an earlier version of WP Checkpoint, which did not record the site it was written for. The swap was refused before it changed anything, and its plan is kept as it was written. Start the restore again.' );
		}
		if ( 1 !== count( $entries['site'] ) || 0 !== ( $site['seq'] ?? -1 ) || false === $real || rtrim( Paths::normalize( (string) $real ), '/' ) !== $site['live'] || $this->base_prefix() !== $site['stage'] ) {
			throw new SiteChanged( 'The swap\'s plan was written for a WordPress directory or table prefix other than this site\'s now. The swap was refused before it changed anything, and its plan is kept as it was written. Start the restore again.' );
		}
		$names = array();
		foreach ( $entries['dirs'] as $entry ) {
			$want = null;
			foreach ( StagingLayout::GROUPS as $group ) {
				if ( $other !== $group && in_array( $group, $staged, true ) && $layout->stage_dir( $group ) === $entry['stage'] ) {
					$want = array( $layout->live_dir( $group ), $layout->root( $group ) . '/old/' . $group );
				}
			}
			// The entry's name by prefix, not basename() / dirname() (locale-dependent): byte for byte what the check built.
			$prefix = $layout->stage_dir( $other ) . '/';
			$name   = 0 === strncmp( $entry['stage'], $prefix, strlen( $prefix ) ) ? (string) substr( $entry['stage'], strlen( $prefix ) ) : '';
			if ( null === $want && in_array( $other, $staged, true ) && '' !== $name && false === strpos( $name, '/' ) && ! in_array( $name, SwapCheckStep::DROP_INS, true ) ) {
				$want    = array( $layout->live_dir( $other ) . '/' . $name, $layout->root( $other ) . '/old/' . $other . '/' . $name );
				$names[] = $name;
			}
			if ( null === $want || $want[0] !== $entry['live'] || $want[1] !== $entry['old'] ) {
				throw new RetryFrom( 'The swap\'s plan holds a directory entry the final check does not write; the swap was not started, and the final check writes the plan again.', SwapCheckStep::ID );
			}
		}
		// The entries of the content directory are where the files preflight saw them (as the final check checked;
		// once more here, right before the swap): the plan's, and the ones recorded (OtherEntries).
		clearstatcache( true );
		$changed = OtherEntries::changed( $layout->live_dir( $other ), (array) ( $staging['entries'] ?? array() ), $names );
		if ( null !== $changed ) {
			throw new SiteChanged( sprintf( 'The entry %1$s of the content directory %2$s is not what it was when the restore read the backup\'s files: a link was put there, taken away or pointed elsewhere since. The swap was refused before it changed anything. Start the restore again.', $changed, $layout->live_dir( $other ) ) );
		}
		$plan   = $loaded['plan'];
		$site   = $plan->site_prefix();
		$finals = array_column( $plan->tables(), 'final', 'temporary' );
		foreach ( $entries['tables'] as $entry ) {
			$old = TempTables::old( $job->storage_token, $job->id, (string) $loaded['random'], self::without( $entry['live'], $site ) );
			$ok  = $old === $entry['old'] && ( SwapPlan::TABLE_OF === $entry['kind'] ? ( $finals[ $entry['stage'] ] ?? null ) === $entry['live'] : ! in_array( $entry['live'], $finals, true ) );
			if ( ! $ok ) {
				throw new RetryFrom( 'The swap\'s plan holds a table entry the final check does not write; the swap was not started, and the final check writes the plan again.', SwapCheckStep::ID );
			}
		}
	}

	/**
	 * A name without a prefix it starts with (as the final check strips it).
	 *
	 * @param string $name   Name.
	 * @param string $prefix Prefix.
	 * @return string
	 */
	private static function without( string $name, string $prefix ): string {
		return '' !== $prefix && 0 === strncmp( $name, $prefix, strlen( $prefix ) ) && strlen( $name ) > strlen( $prefix ) ? (string) substr( $name, strlen( $prefix ) ) : $name;
	}

	/**
	 * The plan's entries of the attempt, in order: the site entry (SwapPlan::SITE), the directory units and the table
	 * entries.
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor (its attempt).
	 * @return array{site: array<int, array{seq: int, kind: string, live: string, stage: string, old: string, had_live: bool}>, dirs: array<int, array{seq: int, kind: string, live: string, stage: string, old: string, had_live: bool}>, tables: array<int, array{seq: int, kind: string, live: string, stage: string, old: string, had_live: bool}>}
	 * @throws \RuntimeException When the plan's rows are gone or are not whole: an ordinary failure, never FINAL (a job
	 *                           that holds the site changed must keep its retry, which goes on putting it back).
	 */
	private function entries( JobContext $context, Queries $db, array $cursor ): array {
		$plan    = new SwapPlan( $db, $this->base_prefix() . SwapPlan::TABLE );
		$job     = $context->job()->id;
		$attempt = (int) ( $cursor['attempt'] ?? 0 );
		$count   = $plan->complete_count( $job, $attempt );
		if ( null === $count ) {
			throw new \RuntimeException( 'The swap\'s plan is gone from the database or no longer whole; what the swap changed cannot be told from it. Retry once the plan\'s rows are back.' );
		}
		$out   = array(
			'site'   => array(),
			'dirs'   => array(),
			'tables' => array(),
		);
		$after = -1;
		while ( true ) {
			$page = $plan->read( $job, $attempt, $after, self::PAGE );
			foreach ( $page as $entry ) {
				$why = SwapRules::invalid( $entry, $context->job()->storage_token, $job );
				if ( '' !== $why ) {
					// Not FINAL: a job that holds the site changed keeps its retry.
					throw new \RuntimeException( sprintf( 'The swap\'s plan in the database holds an entry the final check does not write (%s); nothing more is renamed by it.', $why ) );
				}
				$out[ SwapPlan::SITE === $entry['kind'] ? 'site' : ( SwapPlan::DIR === $entry['kind'] ? 'dirs' : 'tables' ) ][] = $entry;
				$after = $entry['seq'];
			}
			if ( count( $page ) < self::PAGE ) {
				break;
			}
		}
		if ( count( $out['site'] ) + count( $out['dirs'] ) + count( $out['tables'] ) !== $count ) {
			throw new \RuntimeException( 'The swap\'s plan in the database does not hold the entries it says it has. Retry once the plan\'s rows are back.' );
		}
		return $out;
	}

	/**
	 * Which of the table entries' names are there: one complete listing, a page of names per statement.
	 *
	 * @param Queries                                                                   $db      Connection.
	 * @param array<int, array{kind: string, live: string, stage: string, old: string}> $entries Table entries.
	 * @return array<string, bool> Name => true for each name there (compared byte for byte).
	 * @throws TransientFailure When the listing could not be read whole.
	 */
	private function there( Queries $db, array $entries ): array {
		// A RENAME whose connection was lost goes on at the server, and until it ends a listing shows the tables as they
		// were before it (EarlierRename): waited out first, so that what is decided from the listing stays so.
		try {
			EarlierRename::wait_out(
				$db,
				function ( int $seconds ): void {
					$this->sleep( $seconds );
				}
			);
		} catch ( TransientFailure $e ) {
			throw $e;
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \RuntimeException $e ) {
			throw new TransientFailure( 'Whether an earlier statement is still renaming the restore\'s tables cannot be read now: ' . $e->getMessage() );
		}
		$out = array();
		foreach ( array_chunk( SwapRules::names( $entries ), self::PAGE ) as $names ) {
			try {
				$rows = $db->rows( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode( ', ', array_fill( 0, count( $names ), '?' ) ) . ')', $names );
			} catch ( NotHere $e ) {
				throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
			} catch ( \RuntimeException $e ) {
				throw new TransientFailure( 'Which of the restore\'s tables are there cannot be read now: ' . $e->getMessage() );
			}
			$want = array_fill_keys( $names, true );
			foreach ( $rows as $row ) {
				$name = (string) $row[0];
				if ( isset( $want[ $name ] ) ) {
					$out[ $name ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * Whether a path is there (lstat), by positive evidence.
	 *
	 * @param string $path Path.
	 * @return bool
	 * @throws TransientFailure When it cannot be told.
	 */
	private function exists( string $path ): bool {
		clearstatcache( true, $path );
		if ( false !== @lstat( $path ) ) {
			return true;
		}
		if ( Paths::positively_gone( $path ) ) {
			return false;
		}
		throw new TransientFailure( sprintf( 'Whether %s is there cannot be told now.', $path ) );
	}

	/**
	 * Rename a directory of the swap going forward, right after a lease check. A failure stops the swap: the caller
	 * rolls it back in the same tick.
	 *
	 * @param JobContext $context Context.
	 * @param string     $from    From.
	 * @param string     $to      To.
	 * @return void
	 * @throws \RuntimeException When the rename failed.
	 */
	private function rename( JobContext $context, string $from, string $to ): void {
		if ( null !== $this->move( $context, $from, $to ) ) {
			throw new \RuntimeException( sprintf( 'Moving %1$s to %2$s failed.', $from, $to ) );
		}
	}

	/**
	 * Rename a directory of the rollback, right after a lease check. rename() gives no reliable error code (only
	 * PHP's warning, in the words of the system), so every failure here is taken as one of the moment: the Runner
	 * tries again after its back-off, a bounded number of times, then fails the job as one to retry (it still holds
	 * the site, the maintenance file stays held, nothing is recorded as put back). Each try decides again from what
	 * is there (SwapRules::dir_back()), so a rename that was made but reported as failed (as on NFS) is not made a
	 * second time.
	 *
	 * @param JobContext $context Context.
	 * @param string     $from    From.
	 * @param string     $to      To.
	 * @return void
	 * @throws TransientFailure When the rename failed, with PHP's warning.
	 */
	private function rename_back( JobContext $context, string $from, string $to ): void {
		$warning = $this->move( $context, $from, $to );
		if ( null !== $warning ) {
			throw new TransientFailure( sprintf( 'Moving %1$s back to %2$s failed: %3$s', $from, $to, $warning ) );
		}
	}

	/**
	 * Rename right after a lease check, with PHP's warning kept instead of shown.
	 *
	 * @param JobContext $context Context.
	 * @param string     $from    From.
	 * @param string     $to      To.
	 * @return string|null Null when it was renamed; otherwise PHP's warning (or that there was none).
	 */
	private function move( JobContext $context, string $from, string $to ): ?string {
		$move    = $this->parts['rename'] ?? null;
		$warning = '';
		$keep    = static function ( int $number, string $text ) use ( &$warning ): bool {
			$warning = $text;
			return true;
		};
		$context->confirm_lease();
		set_error_handler( $keep ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the warning is kept for the job's error.
		try {
			$moved = is_callable( $move ) ? (bool) call_user_func( $move, $from, $to ) : rename( $from, $to );
		} finally {
			restore_error_handler();
		}
		if ( $moved ) {
			return null;
		}
		return '' !== $warning ? $warning : 'PHP gave no reason';
	}

	/**
	 * Refresh this restore's maintenance file as far as it can be, held (during the rollback, before each directory
	 * rename) or with the time (after the swap is made, between the steps that follow it): someone else's in its
	 * place, or a failed write, does not stop the step (it is logged); with the time, none is made where there is
	 * none.
	 *
	 * @param JobContext  $context Context.
	 * @param Maintenance $file    The file.
	 * @param bool        $held    Whether it is held (the site half swapped) or refreshed with the time.
	 * @param bool        $out     Whether the rollback is a reverse of a site that was let out: someone else's file
	 *                             in its place is waited out then (TransientFailure), not only logged.
	 * @return void
	 * @throws LockLost When the lease is gone (not caught).
	 * @throws StaleJob When the job is no longer this run's (not caught).
	 * @throws TransientFailure When the site was let out and someone else's file is in place.
	 */
	private function refresh( JobContext $context, Maintenance $file, bool $held, bool $out = false ): void {
		if ( ! $held && Maintenance::NONE === $file->state() ) {
			return; // None of ours to refresh: none is made.
		}
		if ( $out && Maintenance::OTHER === $file->state() ) {
			// A reverse of a site that was let out: someone else's file put up meanwhile (an update started) is waited
			// out before the next rename, as before the first one (hold_for_renames()).
			throw new TransientFailure( 'Another maintenance file is in place (an update in progress, for example); the undo waits for it to go before it moves anything more.' );
		}
		try {
			if ( $held ) {
				$file->hold( array( $context, 'confirm_lease' ) );
			} else {
				$file->put( $this->now(), array( $context, 'confirm_lease' ) );
			}
		} catch ( LockLost $e ) {
			throw $e;
		} catch ( StaleJob $e ) {
			throw $e;
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \Throwable $e ) {
			$context->logger()->warning( $held ? 'The maintenance file could not be kept up during the rollback' : 'The maintenance file could not be refreshed after the swap was made', array( 'error' => $e->getMessage() ) );
		}
	}

	/**
	 * Check the restored site (Restore\SiteCheck), or ask the "verify" part (tests: true passed, a check id failed,
	 * or SiteCheck's own result).
	 *
	 * @param JobContext                $context Context.
	 * @param Queries                   $db      Connection.
	 * @param string                    $key     The pass key.
	 * @param string                    $nonce   The one-time value of the self-check row.
	 * @param array<string, mixed>|null $cursor  Cursor (its attempt: where this site's own options table is,
	 *                                           own_options()); null when the site is recorded as put back.
	 * @return array{verdict: string, check: string, why: string, status: int}
	 */
	private function check_site( JobContext $context, Queries $db, string $key, string $nonce, ?array $cursor ): array {
		$this->cli_only( 'check_site' );
		if ( isset( $this->parts['verify'] ) ) {
			$said = call_user_func(
				$this->parts['verify'],
				$context,
				array(
					'key'   => $key,
					'nonce' => $nonce,
				)
			);
			if ( is_array( $said ) ) {
				return array(
					'verdict' => (string) ( $said['verdict'] ?? SiteCheck::UNKNOWN ),
					'check'   => (string) ( $said['check'] ?? '' ),
					'why'     => (string) ( $said['why'] ?? '' ),
					'status'  => (int) ( $said['status'] ?? 0 ),
				);
			}
			return array(
				'verdict' => true === $said ? SiteCheck::PASSED : SiteCheck::FAILED,
				'check'   => true === $said ? '' : ( is_string( $said ) && isset( self::CHECKS[ $said ] ) ? $said : 'unknown' ),
				'why'     => '',
				'status'  => 0,
			);
		}
		$urls = $this->check_urls( $context, $db, $cursor );
		if ( null === $urls ) {
			return self::no_address();
		}
		// The lease is confirmed (and extended) before every request and every wait: a request may take its timeout,
		// and the checks make a few dozen at most.
		$http  = isset( $this->parts['http'] ) ? $this->parts['http'] : array( $this, 'http' );
		$check = new SiteCheck(
			static function ( string $url, array $headers ) use ( $context, $http ): array {
				$context->confirm_lease();
				return (array) call_user_func( $http, $url, $headers );
			},
			function ( int $seconds ) use ( $context ): void {
				$context->confirm_lease();
				$this->sleep( $seconds );
			}
		);
		return $check->check( $urls, $key, $nonce, SelfCheck::random() );
	}

	/**
	 * What a check says that made no request, because the address to ask could not be read or told.
	 *
	 * @return array{verdict: string, check: string, why: string, status: int}
	 */
	private static function no_address(): array {
		return array(
			'verdict' => SiteCheck::UNKNOWN,
			'check'   => 'home',
			'why'     => 'no_address',
			'status'  => 0,
		);
	}

	/**
	 * Where the checks go (addresses()): this site's own address, as it was before the restore, never the one the
	 * backup holds. The requests carry the pass key, and the options table swapped in is the backup's content; the
	 * address is read from this site's own options table (own_options()) unless wp-config.php defines WP_HOME or
	 * WP_SITEURL (WordPress then answers those options with the constants: _config_wp_home()). A backup of another
	 * address (a production site restored onto its staging copy) is so checked where this site answers; when the
	 * restored site redirects from there to its own address, the check cannot tell and says so ("other_host").
	 * Null when the options cannot be read, or where this site's own table is cannot be told.
	 *
	 * @param JobContext                $context Context.
	 * @param Queries                   $db      Connection.
	 * @param array<string, mixed>|null $cursor  Cursor (its attempt); null when the site is recorded as put back.
	 * @return array{home: string, login: string, self: string}|null
	 * @throws NotHere When a run without WordPress cannot go on here (rethrown unchanged).
	 */
	private function check_urls( JobContext $context, Queries $db, ?array $cursor ) {
		if ( isset( $this->parts['urls'] ) ) {
			return (array) call_user_func( $this->parts['urls'] );
		}
		$read = function ( string $name ) use ( $context, $db, $cursor ): string {
			static $table = null;
			$table        = $table ?? SqlWriter::identifier( $this->own_options( $context, $db, $cursor ) );
			$rows         = $db->rows( 'SELECT option_value FROM ' . $table . ' WHERE option_name = ?', array( $name ) );
			return (string) ( $rows[0][0] ?? '' );
		};
		try {
			$given = isset( $this->parts['config_addresses'] ) ? (array) call_user_func( $this->parts['config_addresses'] ) : array( defined( 'WP_HOME' ) ? (string) get_option( 'home' ) : null, defined( 'WP_SITEURL' ) ? (string) get_option( 'siteurl' ) : null );
			return self::addresses( $given[0] ?? null, $given[1] ?? null, $read, substr( SelfCheck::random(), 0, 16 ) );
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( LockLost $e ) {
			throw $e;
		} catch ( StaleJob $e ) {
			throw $e;
		} catch ( TransientFailure $e ) {
			throw $e; // A listing that fails for a moment is tried again by the Runner, not counted as a check.
		} catch ( \RuntimeException $e ) {
			$context->logger()->warning( 'This site\'s address could not be read for the checks', array( 'error' => $e->getMessage() ) );
			return null;
		}
	}

	/**
	 * The options table of this site as it was before the restore (the main site's): the one this attempt's swap
	 * moved aside while it is there (the swap is made: the table in place is the backup's), else the one in place
	 * (the plan does not replace it, or it is not swapped in, or it was put back: the restored copy is under its
	 * staging name again). Told from one listing of the plan entry's three names, by what is there.
	 *
	 * @param JobContext                $context Context.
	 * @param Queries                   $db      Connection.
	 * @param array<string, mixed>|null $cursor  Cursor (its attempt); null when the site is recorded as put back
	 *                                           (the table in place).
	 * @return string Table name.
	 * @throws \RuntimeException When the names there are neither of those (which table is this site's cannot be told).
	 */
	private function own_options( JobContext $context, Queries $db, ?array $cursor ): string {
		$name = $this->base_prefix() . 'options';
		if ( null === $cursor ) {
			return $name;
		}
		$entries = $this->entries( $context, $db, $cursor );
		foreach ( $entries['tables'] as $entry ) {
			if ( $name !== $entry['live'] ) {
				continue;
			}
			$there = $this->there( $db, array( $entry ) );
			if ( ! empty( $entry['had_live'] ) && isset( $there[ $entry['old'] ] ) ) {
				return $entry['old'];
			}
			if ( SwapRules::own_in_place( $entry, $there ) ) {
				return $name;
			}
			throw new \RuntimeException( 'Which options table is this site\'s own cannot be told from the tables there.' );
		}
		return $name;
	}

	/**
	 * The home page and wp-login.php of this site, and the self-check route (?rest_route=, whatever the
	 * permalinks), each with a parameter no cache has seen; the constants' values when they are given (WP_HOME,
	 * WP_SITEURL), else the options read. Null when either is not an http(s) address.
	 *
	 * @param string|null $home  WP_HOME's value, or null when it is not defined.
	 * @param string|null $site  WP_SITEURL's value, or null when it is not defined.
	 * @param callable    $read  function( string $option ): string, from this site's own options table.
	 * @param string      $fresh The cache-busting value.
	 * @return array{home: string, login: string, self: string}|null
	 */
	public static function addresses( $home, $site, callable $read, string $fresh ) {
		$home = null === $home ? (string) call_user_func( $read, 'home' ) : $home;
		$site = null === $site ? (string) call_user_func( $read, 'siteurl' ) : $site;
		if ( 1 !== preg_match( '#\Ahttps?://#i', $home ) || 1 !== preg_match( '#\Ahttps?://#i', $site ) ) {
			return null;
		}
		$fresh = 'wpcheckpoint_check=' . $fresh;
		return array(
			'home'  => rtrim( $home, '/' ) . '/?' . $fresh,
			'login' => rtrim( $site, '/' ) . '/wp-login.php?' . $fresh,
			'self'  => rtrim( $home, '/' ) . '/?rest_route=' . SelfCheck::PATH . '&' . $fresh,
		);
	}

	/**
	 * One request of the checks, redirects not followed (SiteCheck follows those to the same host).
	 *
	 * @param string                $url     URL.
	 * @param array<string, string> $headers Headers.
	 * @return array{status: int, body: string, location: string} status 0 when no answer came.
	 */
	public function http( string $url, array $headers ): array {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 20,
				'redirection'         => 0,
				'headers'             => $headers,
				'sslverify'           => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, as its loopback requests use it.
				'limit_response_size' => 262144,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status'   => 0,
				'body'     => '',
				'location' => '',
			);
		}
		return array(
			'status'   => (int) wp_remote_retrieve_response_code( $response ),
			'body'     => (string) wp_remote_retrieve_body( $response ),
			'location' => (string) wp_remote_retrieve_header( $response, 'location' ),
		);
	}

	/**
	 * What a check found, as the cursor keeps it (ids and a status, nothing of the site's).
	 *
	 * @param array{check: string, why: string, status: int} $found SiteCheck's result.
	 * @return array{check: string, why: string, status: int}
	 */
	private static function finding( array $found ): array {
		return array(
			'check'  => (string) $found['check'],
			'why'    => (string) $found['why'],
			'status' => (int) $found['status'],
		);
	}

	/**
	 * The CHECKS id of a failed check.
	 *
	 * @param array{check: string, why: string} $found SiteCheck's result.
	 * @return string
	 */
	private static function check_id( array $found ): string {
		$id = $found['check'] . '_' . ( 'wrong_answer' === $found['why'] ? 'wrong' : $found['why'] );
		if ( isset( self::CHECKS[ $id ] ) ) {
			return $id;
		}
		return isset( self::CHECKS[ $found['check'] ] ) ? $found['check'] : 'unknown';
	}

	/**
	 * What a check that could not tell found, in words.
	 *
	 * @param array<string, mixed> $found finding().
	 * @return string
	 */
	public static function unchecked_text( array $found ): string {
		$what   = 'self' === ( $found['check'] ?? '' ) ? __( 'the plugin\'s self-check', 'wp-checkpoint' ) : ( 'login' === ( $found['check'] ?? '' ) ? __( 'wp-login.php', 'wp-checkpoint' ) : __( 'the home page', 'wp-checkpoint' ) );
		$status = (int) ( $found['status'] ?? 0 );
		switch ( (string) ( $found['why'] ?? '' ) ) {
			case 'none':
				/* translators: %s: the page checked */
				return sprintf( __( '%s did not answer (no connection, or no answer in time)', 'wp-checkpoint' ), $what );
			case 'other_host':
				/* translators: %s: the page checked */
				return sprintf( __( '%s redirected to another address (another host, or https), where the maintenance page cannot be passed', 'wp-checkpoint' ), $what );
			case 'redirects':
				/* translators: %s: the page checked */
				return sprintf( __( '%s redirected too many times', 'wp-checkpoint' ), $what );
			case 'fatal_once':
				/* translators: %s: the page checked */
				return sprintf( __( '%s answered with WordPress\'s fatal error page once, and otherwise 15 seconds later', 'wp-checkpoint' ), $what );
			case 'no_route':
				return __( 'the plugin\'s self-check was not found (WP Checkpoint not active on the restored site, or a version without it)', 'wp-checkpoint' );
			case 'old_answer':
				return __( 'the plugin\'s self-check gave an answer to an earlier question (a cache in front of the site)', 'wp-checkpoint' );
			case 'no_address':
				return __( 'this site\'s address, as it was before the restore, could not be read (home and siteurl)', 'wp-checkpoint' );
			case 'status':
				/* translators: 1: the page checked, 2: HTTP status */
				return sprintf( __( '%1$s answered HTTP %2$d', 'wp-checkpoint' ), $what, $status );
			default:
				return __( 'the checks could not tell whether the restored site works', 'wp-checkpoint' );
		}
	}

	/**
	 * What to do with a restored site that could not be checked: the answer to the question (when $answers), else the
	 * restore policy ("keep", "undo", or "ask").
	 *
	 * @param JobContext           $context Context.
	 * @param bool                 $answers Whether an answer counts.
	 * @param array<string, mixed> $cursor  Cursor: an answer counts when it was given to the asking it records (answered()).
	 * @return string
	 */
	private function unverified_choice( JobContext $context, bool $answers, array $cursor = array() ): string {
		$options = $context->options();
		$answer  = $answers ? self::answered( $options, $cursor, self::UNVERIFIED_QUESTION ) : null;
		if ( is_string( $answer ) ) {
			return $answer;
		}
		return self::unverified_policy( $options );
	}

	/**
	 * The restore policy for a restored site that could not be checked ("keep", "undo", or "ask"), from the job's
	 * options: what a run made without WordPress judges by (RollbackEligibility::judge()), and what a refusal of an
	 * older WP-CLI reads to say what comes next (Cli\WpCliVersion).
	 *
	 * @param array<string, mixed> $options The job's options.
	 * @return string
	 */
	public static function unverified_policy( array $options ): string {
		try {
			return (string) ( RestoreJob::options( $options )['policy'][ RestoreJob::UNVERIFIED ] ?? 'ask' );
		} catch ( \InvalidArgumentException $e ) {
			return 'ask'; // Validated when the restore started; whatever it says now, the question decides.
		}
	}

	/**
	 * Hold this restore's maintenance file with the hash of this run's pass key, so that it lets the checks' requests
	 * through. A file that cannot be written now (someone else's in its place, or what is there cannot be told) is
	 * logged and left: the checks are then blocked like any visitor and can only say they could not check.
	 *
	 * @param JobContext  $context   Context.
	 * @param Maintenance $file      The file.
	 * @param string      $pass_hash SHA-256 of the pass key.
	 * @return void
	 * @throws LockLost When the lease is gone (and StaleJob).
	 */
	private function let_through( JobContext $context, Maintenance $file, string $pass_hash ): void {
		$this->cli_only( 'let_through' );
		try {
			$file->hold( array( $context, 'confirm_lease' ), $pass_hash );
		} catch ( LockLost $e ) {
			throw $e;
		} catch ( StaleJob $e ) {
			throw $e;
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \Throwable $e ) {
			$context->logger()->warning( 'The maintenance file could not be made to let the checks through', array( 'error' => $e->getMessage() ) );
		}
	}

	/**
	 * Let this restore's maintenance file lapse again once the direction is recorded ("committed" or "restored",
	 * while it was held): it is rewritten with the time, so a run that dies before it takes the file down leaves a
	 * file that lapses after WordPress's ten minutes, not one held for good. Someone else's file in its place is
	 * left, and none is made where there is none; a held data file left without its .maintenance is rewritten alone
	 * (Maintenance::let_go()), so the restore's must-use plugin no longer answers for it: what answers 503 has a
	 * job a run can take behind it, or a time that lapses. What cannot be told (a file that cannot be read now is not
	 * taken for none) or written is said in the job's log and waited out: until then the job is recorded as holding the
	 * site (changing it, or swapped), and every WP-CLI command of the plugin says so.
	 *
	 * @param JobContext  $context Context.
	 * @param Maintenance $file    The file.
	 * @return void
	 * @throws TransientFailure When it could not be rewritten.
	 */
	private function release( JobContext $context, Maintenance $file ): void {
		$state = $file->state();
		if ( Maintenance::OTHER === $state ) {
			$context->logger()->warning( 'Another maintenance file is in place of this restore\'s; it is left as it is' );
		}
		try {
			// None of ours in .maintenance's place: none is made, and its held data file with no code of the plugin's to
			// read it (.maintenance deleted, or someone else's in its place, which its own end deletes) is let go all the
			// same: the restore's must-use plugin answers for it while it is held, and after this point no run without
			// WordPress takes the job to take it down.
			if ( Maintenance::ALONE === $file->let_go( $this->now(), array( $context, 'confirm_lease' ) ) ) {
				$context->logger()->info( 'No maintenance file of this restore\'s was in place; its data file was let go' );
			}
		} catch ( LockLost $e ) {
			throw $e;
		} catch ( StaleJob $e ) {
			throw $e;
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \Throwable $e ) {
			$context->logger()->warning( 'The maintenance file could not be let go yet; the restore waits and tries again', array( 'error' => $e->getMessage() ) );
			throw new TransientFailure( 'The maintenance file could not be let go yet: ' . $e->getMessage() );
		}
	}

	/**
	 * The options (and on a network the sitemeta) tables the swap replaces, when it replaces the options table.
	 *
	 * @param array<int, array{kind: string, live: string, stage: string}> $tables Table entries.
	 * @return array{live_options: string, temp_options: string, live_meta: string|null, temp_meta: string|null}|null
	 * @throws \RuntimeException When the backup replaces the sitemeta table but not the options table.
	 */
	private function carry_tables( array $tables ): ?array {
		$options = null;
		$meta    = null;
		foreach ( $tables as $entry ) {
			if ( SwapPlan::TABLE_OF !== $entry['kind'] ) {
				continue;
			}
			if ( $this->base_prefix() . 'options' === $entry['live'] ) {
				$options = $entry;
			}
			if ( $this->host->multisite() && $this->base_prefix() . 'sitemeta' === $entry['live'] ) {
				$meta = $entry;
			}
		}
		if ( null === $options ) {
			if ( null !== $meta ) {
				throw new \RuntimeException( 'The backup replaces the network\'s settings (sitemeta) but not the main site\'s options; the swap does not carry this plugin\'s state into only one of them. The site is as it was.' );
			}
			return null;
		}
		return array(
			'live_options' => $options['live'],
			'temp_options' => $options['stage'],
			'live_meta'    => null === $meta ? null : $meta['live'],
			'temp_meta'    => null === $meta ? null : $meta['stage'],
		);
	}

	/**
	 * The carry of this plugin's state, on the swap's connection.
	 *
	 * @param Queries $db Connection.
	 * @return StateCarry
	 */
	private function state_carry( Queries $db ): StateCarry {
		$plugin = isset( $this->parts['plugin'] ) ? (string) $this->parts['plugin'] : $this->host->plugin();
		return new StateCarry(
			$db,
			$plugin,
			$this->host->network_id(),
			function ( string $point ): void {
				$this->at( $point );
			}
		);
	}

	/**
	 * This restore's maintenance file, by the mark the cursor holds (the work directory is not read: the rollback
	 * must not depend on the storage directory).
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return Maintenance
	 * @throws \RuntimeException When the cursor has no mark (not FINAL: the job may hold the site).
	 */
	private function maintenance( array $cursor ): Maintenance {
		if ( ! isset( $cursor['mark'] ) || ! is_string( $cursor['mark'] ) || '' === $cursor['mark'] ) {
			throw new \RuntimeException( 'The position of the swap is not one this version wrote; the job row was changed. Nothing was changed by this run: look at the site before you go on.' ); // Not FINAL: the job may hold the site.
		}
		return new Maintenance( (string) ( $this->parts['abspath'] ?? ABSPATH ), $cursor['mark'] );
	}

	/**
	 * The name a table in the way is moved to.
	 *
	 * @param JobContext $context Context.
	 * @param string     $name    The table's name.
	 * @return string
	 */
	private function stray_table( JobContext $context, string $name ): string {
		$job  = $context->job();
		$site = $GLOBALS['wpdb']->prefix ?? '';
		$bare = '' !== $site && 0 === strncmp( $name, $site, strlen( $site ) ) && strlen( $name ) > strlen( $site ) ? substr( $name, strlen( $site ) ) : $name;
		return TempTables::stray( $job->storage_token, $job->id, substr( $this->random(), 0, TempTables::RANDOM_LEN ), $bare );
	}

	/**
	 * Where an entry in the way of a directory unit is moved: the staging root's stray/ directory.
	 *
	 * @param array{live: string, old: string} $entry Entry.
	 * @return string
	 */
	private function stray_dir( array $entry ): string {
		$root = $entry['old'];
		while ( dirname( $root ) !== $root && 'stage' !== ( StagingLayout::parse( basename( $root ) )['kind'] ?? '' ) ) {
			$root = dirname( $root );
		}
		return $root . '/' . Residue::STRAY_DIR . '/' . basename( $entry['live'] ) . '-' . $this->random();
	}

	/**
	 * Whether a table is an options table of this installation (the main site's or a network site's).
	 *
	 * @param string $name Table name.
	 * @return bool
	 */
	private function is_options( string $name ): bool {
		return 1 === preg_match( '/\A' . preg_quote( $this->base_prefix(), '/' ) . '(?:[1-9][0-9]*_)?options\z/', $name );
	}

	/**
	 * The server's max_allowed_packet.
	 *
	 * @param Queries $db Connection.
	 * @return int
	 */
	private function packet( Queries $db ): int {
		if ( isset( $this->parts['packet'] ) ) {
			return (int) $this->parts['packet'];
		}
		$rows = $db->rows( 'SELECT @@max_allowed_packet' );
		return (int) ( $rows[0][0] ?? 0 );
	}

	/**
	 * Flush the object cache (the persistent one too, through its drop-in); a flush that says it failed is logged.
	 *
	 * @param JobContext $context Context.
	 * @return void
	 * @throws TransientFailure When it fails (it is tried again).
	 */
	private function flush( JobContext $context ): void {
		try {
			$flushed = isset( $this->parts['flush'] ) ? call_user_func( $this->parts['flush'] ) : $this->host->flush();
		} catch ( LockLost $e ) {
			throw $e;
		} catch ( StaleJob $e ) {
			throw $e;
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: a run without WordPress leaves the job as it is (Runner).
		} catch ( \Throwable $e ) {
			// The site is whole at every flush; what it may serve from the cache is waited out, not given up on.
			throw new TransientFailure( 'The object cache could not be flushed (the site shows the maintenance page until it is): ' . $e->getMessage() . ' If this goes on, get the object cache (its drop-in or its server) working, then retry the job.' );
		}
		if ( false === $flushed ) {
			$context->logger()->warning( 'The object cache says it could not be flushed' );
		}
	}

	/**
	 * Take this restore's maintenance file down, the last step once the site is recorded as swapped or put back:
	 * the lease is checked right before the file is deleted.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor (its mark).
	 * @return void
	 * @throws TransientFailure When it cannot be taken down yet (it is tried again).
	 */
	private function take_down( JobContext $context, array $cursor ): void {
		$file    = $this->maintenance( $cursor );
		$confirm = function () use ( $context ): void {
			$this->at( 'take_down' ); // Right before each file goes (tests: a run killed between two of them).
			$context->confirm_lease();
		};
		// The loader first: while the maintenance file stands, nothing is missed without it.
		$this->loader_down( $context, $this->mu_dir(), $confirm );
		$removed = isset( $this->parts['remove'] ) ? (bool) call_user_func( $this->parts['remove'], $file, $confirm ) : $file->remove( $confirm, $this->log_merge( $context ) );
		if ( ! $removed ) {
			throw new TransientFailure( 'The maintenance file could not be taken down yet.' );
		}
		if ( $file->left_unknown() ) {
			$context->logger()->warning( self::LEFT_UNKNOWN );
		}
	}

	/**
	 * What adds the log of the runs without WordPress to the job's log before the maintenance file is taken down
	 * (Maintenance::remove()): each line through the job's logger, which masks it again and, when the job's log cannot
	 * be written, puts it in PHP's log (Logger's fallback).
	 *
	 * @param JobContext $context Context.
	 * @return callable function( string[] $lines ): void.
	 */
	private function log_merge( JobContext $context ): callable {
		return static function ( array $lines ) use ( $context ): void {
			foreach ( $lines as $line ) {
				$context->logger()->info( 'A run without WordPress noted', array( 'line' => (string) $line ) );
			}
		};
	}

	/**
	 * Before the maintenance file is first put up: the runtime that puts a half-made swap back from a visitor's request
	 * (WebRuntime), then the visitor file (VisitorFile) and the runtime log (RuntimeLog, empty: runs only append to it),
	 * each a unit of its own with a checkpoint after it that records it in the cursor (its hash; that they are there);
	 * the maintenance file that names the runtime's hash comes after both
	 * (the data file, then CODE). In that order a run that dies between two of them leaves files that nothing runs (CODE
	 * runs the runtime only once the data file names it, and a run without WordPress takes no job without this job's
	 * maintenance file), and the next run, finding the swap at "enter", rolls it back, which takes them down with the
	 * maintenance file (Maintenance::remove(): every file that names this restore).
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  The cursor of the "enter" phase (updated with what was written).
	 * @return Maintenance The maintenance file, naming the runtime's hash.
	 * @throws LockLost When the lease is gone (checked right before each file goes in place).
	 */
	private function web_files( JobContext $context, array &$cursor ): Maintenance {
		$dir               = (string) ( $this->parts['abspath'] ?? ABSPATH );
		$mark              = (string) $cursor['mark'];
		$cursor['runtime'] = WebRuntime::write( $dir, $mark, array( $context, 'confirm_lease' ) );
		$this->at( 'runtime_written' );
		$context->checkpoint( $cursor, 20, __( 'Swapping in the restored site', 'wp-checkpoint' ) );
		$this->at( 'runtime_recorded' );
		VisitorFile::create( $dir, $mark, isset( $this->parts['plugin'] ) ? (string) $this->parts['plugin'] : $this->host->plugin(), array( $context, 'confirm_lease' ) );
		$this->at( 'visitor_written' );
		$cursor['visitor'] = true;
		$context->checkpoint( $cursor, 20, __( 'Swapping in the restored site', 'wp-checkpoint' ) );
		$this->at( 'visitor_recorded' );
		RuntimeLog::create( $dir, $mark, array( $context, 'confirm_lease' ) );
		$this->at( 'log_written' );
		$cursor['log'] = true;
		$context->checkpoint( $cursor, 20, __( 'Swapping in the restored site', 'wp-checkpoint' ) );
		$this->at( 'log_recorded' );
		$why = Loader::put( $this->mu_dir(), array( $context, 'confirm_lease' ) );
		$this->at( 'loader_written' );
		$this->no_fallback( $context, $why );
		$cursor['loader'] = '' === $why;
		$context->checkpoint( $cursor, 20, __( 'Swapping in the restored site', 'wp-checkpoint' ) );
		$this->at( 'loader_recorded' );
		$this->owner_differs( $context, $dir );
		return new Maintenance( $dir, $mark, $cursor['runtime'] );
	}

	/**
	 * The must-use plugins directory the loader goes into ('' for none): the site's (SwapHost), a test's ("mu_dir"),
	 * and none where a test gives a stand-in for the WordPress directory without one.
	 *
	 * @return string
	 */
	private function mu_dir(): string {
		if ( isset( $this->parts['mu_dir'] ) ) {
			return (string) $this->parts['mu_dir'];
		}
		return isset( $this->parts['abspath'] ) ? '' : $this->host->mu_dir();
	}

	/**
	 * Whether the loader could be put up, recorded on the job (FALLBACK_RECORD: job status says it), and, when it could
	 * not, said in the job's log and at the terminal. The swap goes on either way: the preflight had put a file there
	 * (LoaderProbe), so the directory changed since; without the loader only WP-CLI flushes after a put-back, and
	 * nothing stands in for a maintenance file that is deleted.
	 *
	 * @param JobContext $context Context.
	 * @param string     $why     Loader::put()'s answer ('' when the loader is there).
	 * @return void
	 */
	private function no_fallback( JobContext $context, string $why ): void {
		$before = $context->options()['recorded'][ self::FALLBACK_RECORD ] ?? '';
		if ( $before !== $why ) {
			$context->record( self::FALLBACK_RECORD, $why );
		}
		if ( '' === $why ) {
			return;
		}
		$context->logger()->warning( self::no_fallback_text( $why ) );
		$this->say( self::no_fallback_text( $why ) );
	}

	/**
	 * What is said when the loader could not be put up.
	 *
	 * @param string $why Loader::MISSING, UNWRITABLE, TAKEN or UNKNOWN.
	 * @return string
	 */
	public static function no_fallback_text( string $why ): string {
		$reasons = array(
			Loader::MISSING    => 'the must-use plugins directory is no longer there',
			Loader::UNWRITABLE => 'a file can no longer be written into the must-use plugins directory',
			Loader::TAKEN      => 'another file has the name of the restore\'s must-use plugin',
		);
		return sprintf( 'The fallback for visitors\' requests is not available for this restore: %s. The restore goes on. Should it stop half way, only WP-CLI flushes the object cache after the site is put back, and nothing stands in for the maintenance file if it is deleted meanwhile.', $reasons[ $why ] ?? 'what is in the must-use plugins directory cannot be told' );
	}

	/**
	 * Under WP-CLI, whether the user it runs as is the owner of the WordPress directory, where the system tells both:
	 * the maintenance file's code runs the runtime only as the visitor file's owner (this user's), so with another
	 * user's web server no visitor's request puts a half-made swap back. Recorded on the job (OWNER_RECORD) and said in
	 * its log, without the users' names; the terminal alone is told those. The swap goes on.
	 *
	 * @param JobContext $context Context.
	 * @param string     $dir     The WordPress directory.
	 * @return void
	 */
	private function owner_differs( JobContext $context, string $dir ): void {
		if ( ! $context->is_cli() ) {
			return;
		}
		$users   = isset( $this->parts['users'] ) ? (array) call_user_func( $this->parts['users'] ) : HostFunctions::users_of( $dir );
		$differs = is_int( $users[0] ?? null ) && is_int( $users[1] ?? null ) && $users[0] !== $users[1];
		if ( (bool) ( $context->options()['recorded'][ self::OWNER_RECORD ] ?? false ) !== $differs ) {
			$context->record( self::OWNER_RECORD, $differs );
		}
		if ( ! $differs ) {
			return;
		}
		$context->logger()->warning( self::OWNER_TEXT );
		$runs = (string) ( $users[2] ?? '' );
		$owns = (string) ( $users[3] ?? '' );
		$this->say( sprintf( 'WP-CLI runs as %1$s, and the site\'s files belong to %2$s. %3$s', '' === $runs ? 'user ' . $users[0] : $runs, '' === $owns ? 'user ' . $users[1] : $owns, self::OWNER_TEXT ) );
	}

	/**
	 * What the job's log and status say when WP-CLI's user is not the files' owner.
	 */
	const OWNER_TEXT = 'The user running WP-CLI is not the owner of the site\'s files: on this site a visitor\'s request cannot put a half-made restore back (the web server runs it as another user). The restore goes on; should it stop half way, WP-CLI puts the site back.';

	/**
	 * To the person at the terminal only (SwapHost::say(); a test's "say").
	 *
	 * @param string $text Text.
	 * @return void
	 */
	private function say( string $text ): void {
		if ( isset( $this->parts['say'] ) && is_callable( $this->parts['say'] ) ) {
			call_user_func( $this->parts['say'], $text );
			return;
		}
		$this->host->say( $text );
	}

	/**
	 * Remove the loader from a directory (by its contents: Loader::remove()); what was kept or could not be removed is
	 * said in the job's log, and never stops the swap (a loader left does nothing without the restore's files next to
	 * the maintenance file, and the reaper removes it: Residue).
	 *
	 * @param JobContext    $context Context.
	 * @param string        $dir     Directory ('' for none).
	 * @param callable|null $confirm Called right before the file is deleted.
	 * @return void
	 * @throws LockLost When the lease is gone ($confirm).
	 */
	private function loader_down( JobContext $context, string $dir, $confirm ): void {
		if ( '' === $dir ) {
			return;
		}
		Loader::remove(
			$dir,
			$confirm,
			static function ( string $line ) use ( $context, $dir ): void {
				$context->logger()->warning( $line, array( 'directory' => $dir ) );
			}
		);
	}

	/**
	 * A swap that is made and recorded as done: the site's own must-use plugins went aside with the loader in them, and
	 * are kept there for an undo. The loader goes from there now (and from the staged place: loader_aside(); the
	 * directory in place is take_down()'s, right after), so that an undo never puts it back in place. Until here it stayed: a swap reversed before it is
	 * done brings it back in place with the directory, where a request let through can flush after the put-back. A
	 * plan that cannot be read stops nothing: said in the job's log, and the loader left does nothing once the
	 * restore's files next to the maintenance file are gone.
	 *
	 * @param JobContext           $context Context.
	 * @param Queries              $db      Connection.
	 * @param array<string, mixed> $cursor  Cursor (its attempt).
	 * @return void
	 * @throws LockLost When the lease is gone.
	 */
	private function loader_out( JobContext $context, Queries $db, array $cursor ): void {
		try {
			$dirs = $this->entries( $context, $db, $cursor )['dirs'];
		} catch ( LockLost $e ) {
			throw $e;
		} catch ( StaleJob $e ) {
			throw $e;
		} catch ( NotHere $e ) {
			throw $e; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrown unchanged: the Runner's.
		} catch ( \Throwable $e ) {
			$context->logger()->warning( 'The swap\'s plan could not be read to take the restore\'s must-use plugin out of the directory moved aside', array( 'error' => $e->getMessage() ) );
			return;
		}
		$this->loader_aside( $context, $dirs );
	}

	/**
	 * The loader out of where the swap moved the must-use plugins directory: the plan's entry of that directory, its
	 * moved-aside place and its staged one (the directory in place is take_down()'s).
	 *
	 * @param JobContext                                                  $context Context.
	 * @param array<int, array{live: string, stage: string, old: string}> $dirs    The plan's directory entries.
	 * @return void
	 * @throws LockLost When the lease is gone.
	 */
	private function loader_aside( JobContext $context, array $dirs ): void {
		$mu = $this->mu_dir();
		if ( '' === $mu ) {
			return;
		}
		$confirm = array( $context, 'confirm_lease' );
		clearstatcache( true ); // Paths::same_location() resolves: not from what this process resolved before.
		foreach ( $dirs as $entry ) {
			// The must-use plugins group's entry, by how the final check wrote it (its moved-aside place is "old/mu-plugins"
			// in the staging root: SwapCheckStep), which does not need the directory to be in place now; or an entry
			// of another group whose live directory is this process's must-use plugins directory, as written or once
			// both are resolved (the plan has it resolved, the process as WordPress spells it: dot segments of
			// WP-CLI's --path, a link on the way).
			$group = 'mu-plugins' === basename( $entry['old'] ) && 'old' === basename( dirname( $entry['old'] ) );
			if ( ! $group && ! Paths::same_location( $entry['live'], $mu ) ) {
				continue;
			}
			$this->loader_down( $context, $entry['old'], $confirm );
			$this->loader_down( $context, $entry['stage'], $confirm );
		}
	}

	/**
	 * Why the swap stopped, for the job's error.
	 *
	 * @param \Throwable $e What stopped it.
	 * @return string
	 */
	private static function reason( \Throwable $e ): string {
		return 'The swap stopped: ' . $e->getMessage();
	}

	/**
	 * Now (Unix time).
	 *
	 * @return int
	 */
	private function now(): int {
		return isset( $this->parts['now'] ) ? (int) call_user_func( $this->parts['now'] ) : time();
	}

	/**
	 * Eight hex characters.
	 *
	 * @return string
	 */
	private function random(): string {
		return isset( $this->parts['random'] ) ? (string) call_user_func( $this->parts['random'] ) : bin2hex( random_bytes( 4 ) );
	}

	/**
	 * Wait.
	 *
	 * @param int $seconds Seconds.
	 * @return void
	 */
	private function sleep( int $seconds ): void {
		if ( isset( $this->parts['sleep'] ) ) {
			call_user_func( $this->parts['sleep'], $seconds );
			return;
		}
		sleep( $seconds );
	}

	/**
	 * The site's base table prefix.
	 *
	 * @return string
	 */
	private function base_prefix(): string {
		return $this->host->base_prefix();
	}

	/**
	 * The swap's last word, on every way it ends with the restored site in place: the restore's summary
	 * (RestoreSummary, from what its steps recorded on the job), written to the job log in full; the job's message
	 * holds only its headline, recorded as RestoreSummary::RECORD, which is what has every view of the job show the
	 * whole summary in its own words. A swap that put the site back does not come here.
	 *
	 * Each step writes once, and a run that dies between them leaves a state the replay of this tick mends: the log
	 * line written, nothing recorded (the replay logs it again, and records); recorded, the message not yet the
	 * headline (shown as stored until the replay stores it).
	 *
	 * @param JobContext $context Context.
	 * @return StepResult
	 */
	private function completed( JobContext $context ): StepResult {
		$recorded = $context->options()['recorded'] ?? null;
		$context->logger()->info( 'What the restore says at its end: ' . RestoreSummary::text( is_array( $recorded ) ? $recorded : array() ) );
		$headline = RestoreSummary::headline();
		$context->record( RestoreSummary::RECORD, $headline );
		return StepResult::done( $headline );
	}

	/**
	 * In a run made without WordPress (SwapHost::web()), every way into a part of the swap that is not putting the site
	 * back (going forward, an undo, a redo, a question, the checks of the site) leaves the job to WP-CLI here, before it
	 * writes anything: its first statement. In WordPress, nothing.
	 *
	 * @param string $what Which part.
	 * @return void
	 * @throws SwapPause With StepResult::leave() in a run made without WordPress.
	 */
	private function cli_only( string $what ): void {
		if ( $this->host->web() ) {
			throw new SwapPause( StepResult::leave( sprintf( 'Only WP-CLI goes on with this part of the swap (%s).', $what ) ) );
		}
	}

	/**
	 * A crash seam (tests).
	 *
	 * @param string $point Point.
	 * @return void
	 */
	private function at( string $point ): void {
		if ( isset( $this->parts['at'] ) && is_callable( $this->parts['at'] ) ) {
			call_user_func( $this->parts['at'], $point );
		}
	}
}
