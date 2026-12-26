<?php
/**
 * The step that lists the files a backup covers.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Files\Exclusions;
use WPCheckpoint\Files\FileScanner;
use WPCheckpoint\Files\PathKey;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Support\Paths;

/**
 * Drives FileScanner one unit at a time and appends the lines to
 * files.index.jsonl in the job's work directory. The cursor holds the
 * scanner state and the index length at the last checkpoint; on resume
 * the index is truncated to that length first, so a unit that ran after
 * the last checkpoint and died is replayed without duplicate lines. When
 * the scan is done, scan.summary.json (counts, listed findings, warnings)
 * is written next to the index for the pre-flight and the manifest.
 *
 * The lines carry no hashes: the pack step computes them while it reads
 * each file, and the manifest step refuses an index without them.
 */
final class FileScanStep implements Step {

	const ID      = 'scan';
	const SUMMARY = 'scan.summary.json';

	/**
	 * The kind of its unit (FileScanner::scan_unit()), for JobContext::may_start_unit().
	 */
	const UNIT = 'scan.unit';

	/**
	 * Every entry the scan found not to be in the backup, by list (Manifest::ENTRY_LISTS), one JSON string of its
	 * path a line, in the order recorded: the manifest step takes the first of each into files.<list>. Each is written
	 * and cut back to the checkpoint's length as the index is (the cursor holds each length under the list's name).
	 */
	const UNREAD = 'scan.unread.jsonl';
	const LISTS  = array(
		'unread'   => self::UNREAD,
		'left_out' => 'scan.left_out.jsonl',
		'not_held' => 'scan.not_held.jsonl',
	);

	/**
	 * Roots for the scanner.
	 *
	 * @var array<int, array{group: string, path: string, prefix: string, skip?: string[]}>
	 */
	private $roots;

	/**
	 * Exclusions.
	 *
	 * @var Exclusions
	 */
	private $exclusions;

	/**
	 * Warnings from resolving the roots, reported with the scan's.
	 *
	 * @var string[]
	 */
	private $root_warnings;

	/**
	 * The groups that have no root, group => ScanRoots::ABSENT or ::UNREAD.
	 *
	 * @var array<string, string>
	 */
	private $unscanned = array();

	/**
	 * The site's directories, when given (from_plan_in()); null: asked of WordPress.
	 *
	 * @var callable|null
	 */
	private $directories = null;

	/**
	 * Entries a scanner unit handles at most, when given (from_plan_in()); null: FileScanner::UNIT_ENTRIES.
	 *
	 * @var int|null
	 */
	private $unit_entries = null;

	/**
	 * Where this site has each group to back up, group => directory (ScanRoots::resolve()'s "sources").
	 *
	 * @var array<string, string>
	 */
	private $sources = array();

	/**
	 * Whether roots and exclusions come from plan.json in the work
	 * directory (the export job) instead of the constructor (tests).
	 *
	 * @var bool
	 */
	private $from_plan = false;

	/**
	 * What this scan resolved its roots to (settle()), kept in the cursor under 'roots'; null for roots given to the
	 * constructor.
	 *
	 * @var array<string, mixed>|null
	 */
	private $record = null;

	/**
	 * Whether groups were held out for a change in no group's own signature (the content, WordPress or storage
	 * directory): then every group not held yet was held, and the review says the change was of the whole.
	 *
	 * @var bool
	 */
	private $held_whole = false;

	/**
	 * How many times a scan starts over because its roots resolved differently from one tick to the next. Every pass
	 * lists the whole site again, so this bounds the work a scan can do to MAX_RESCANS + 1 full passes, and one more for
	 * each group held where someone answers (settle(); ExportShiftsTest measures the most passes, 4 + 5, over a site of
	 * many files on the real clock and the smallest tick budget, and the stop after four where nobody answers).
	 * Three: a directory that is moved or pointed elsewhere once (a deployment, an update that renames a directory)
	 * costs one pass, and a second such change in the same backup costs another; a third time in one backup is a
	 * directory that is changing on its own, and listing it a fourth time would not give a listing that holds. After
	 * that, where nobody answers the job stops; where someone does, the groups that still change are held out of the
	 * scan (ScanRoots::resolve_held()) and the review asks about them (settle()).
	 */
	const MAX_RESCANS = 3;

	/**
	 * Content chunk size: bounds the largest indexable file (IndexLine::max_indexable_bytes()).
	 *
	 * @var int
	 */
	private $chunk_bytes;

	/**
	 * Shows where a content root that is a link leads (JobPresenter::clean() in production); null: not shown.
	 *
	 * @var callable|null
	 */
	private $clean;

	/**
	 * Constructor. The job type resolves the roots (ScanRoots) and the
	 * exclusions from the job's options.
	 *
	 * @param array<int, array{group: string, path: string, prefix: string, skip?: string[]}> $roots         Roots.
	 * @param Exclusions                                                                      $exclusions    Exclusions.
	 * @param string[]                                                                        $root_warnings Warnings from ScanRoots::resolve().
	 * @param int                                                                             $chunk_bytes   Content chunk size (bounds the largest indexable file).
	 * @param callable|null                                                                   $clean         Text cleaner for where a root that is a link leads; null: not shown.
	 * @param array<string, string>                                                           $unscanned     The groups ScanRoots::resolve() gave no root, with what is known of each (its "states").
	 * @param array<string, string>                                                           $sources       Where the site has each group (its "sources").
	 */
	public function __construct( array $roots, Exclusions $exclusions, array $root_warnings = array(), int $chunk_bytes = Manifest::DEFAULT_CHUNK, $clean = null, array $unscanned = array(), array $sources = array() ) {
		$this->unscanned     = $unscanned;
		$this->sources       = $sources;
		$this->roots         = $roots;
		$this->exclusions    = $exclusions;
		$this->root_warnings = $root_warnings;
		$this->chunk_bytes   = $chunk_bytes;
		$this->clean         = is_callable( $clean ) ? $clean : null;
	}

	/**
	 * A step that takes its content groups and exclusion patterns from
	 * plan.json (written by PreflightStep) on every tick, resolving the
	 * roots against the job's storage directory.
	 *
	 * @return FileScanStep
	 *
	 * @param int           $chunk_bytes Content chunk size (bounds the largest indexable file).
	 * @param callable|null $clean       Text cleaner for where a root that is a link leads; null: not shown.
	 */
	public static function from_plan( int $chunk_bytes = Manifest::DEFAULT_CHUNK, $clean = null ): FileScanStep {
		$step            = new self( array(), new Exclusions( array(), array() ), array(), $chunk_bytes, $clean );
		$step->from_plan = true;
		return $step;
	}

	/**
	 * The step of from_plan() with the site's directories given instead of asked of WordPress (tests: the generated
	 * layouts run the export's own step on directories of their own; ScanRoots::resolve_dirs()).
	 *
	 * @param callable      $directories  function(): array<string, string>, the directories of ScanRoots::resolve_dirs().
	 * @param int           $chunk_bytes  Content chunk size.
	 * @param callable|null $clean        Text cleaner, as from_plan().
	 * @param int|null      $unit_entries Entries a scanner unit handles at most (FileScanner's 'unit_entries'); null:
	 *                                    the scanner's own.
	 * @return FileScanStep
	 */
	public static function from_plan_in( callable $directories, int $chunk_bytes = Manifest::DEFAULT_CHUNK, $clean = null, ?int $unit_entries = null ): FileScanStep {
		$step               = self::from_plan( $chunk_bytes, $clean );
		$step->directories  = $directories;
		$step->unit_entries = $unit_entries;
		return $step;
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
	 * Scan until the budget is spent or the walk is complete.
	 *
	 * @param JobContext $context Context.
	 * @return StepResult
	 * @throws TransientFailure When the index or the list of unreadable paths cannot be written (disk full, directory gone).
	 * @throws \Throwable What opening the list of unreadable paths throws (WorkLost when it is shorter than recorded),
	 *                    after the index is closed.
	 */
	public function run( JobContext $context ): StepResult {
		$cursor = $context->cursor();
		$groups = array();
		if ( $this->from_plan ) {
			$plan             = ExportPlan::read( $context->work_path(), ExportPlan::PLAN );
			$groups           = isset( $plan['groups'] ) && is_array( $plan['groups'] ) ? array_map( 'strval', $plan['groups'] ) : array();
			$this->exclusions = new Exclusions( isset( $plan['exclusions'] ) && is_array( $plan['exclusions'] ) ? array_map( 'strval', $plan['exclusions'] ) : array() );
			// A scan started here gives its paths the layout of ScanRoots::prefix(), and says so from its first
			// checkpoint on. One a version before that began has lines under that version's paths, and the roots
			// resolved now have other prefixes: it is not gone on with.
			if ( array() !== $groups && isset( $cursor['scan'] ) && is_array( $cursor['scan'] ) ) {
				self::require_layout( $cursor['scan']['layout'] ?? null );
			}
			$cursor = $this->settle( $context, $groups, $cursor );
		}
		$state  = isset( $cursor['scan'] ) && is_array( $cursor['scan'] ) ? $cursor['scan'] : FileScanner::initial_state() + array( 'layout' => ScanRoots::LAYOUT );
		$length = isset( $cursor['bytes'] ) ? (int) $cursor['bytes'] : 0;
		// A scan a version before this began kept no lists of the entries not in the backup: they start empty here and
		// what it read before is not in them, so the summary says nothing of them (null in the cursor, to the end).
		$legacy  = isset( $cursor['scan'] ) && is_array( $cursor['scan'] ) && ( ! array_key_exists( 'unread', $cursor ) || null === $cursor['unread'] );
		$lengths = array();
		foreach ( array_keys( self::LISTS ) as $list ) {
			$lengths[ $list ] = $legacy ? 0 : (int) ( $cursor[ $list ] ?? 0 );
		}
		$path    = $context->work_path() . DIRECTORY_SEPARATOR . Manifest::FILES_INDEX;
		$handle  = $this->open_index( $path, $length );
		$handles = array();
		try {
			foreach ( self::LISTS as $list => $name ) {
				$handles[ $list ] = $this->open_index( $context->work_path() . DIRECTORY_SEPARATOR . $name, $lengths[ $list ], 'A list of entries not in the backup' );
			}
		} catch ( \Throwable $e ) {
			foreach ( array_merge( array( $handle ), $handles ) as $open ) {
				fclose( $open ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream write of the job's own work files.
			}
			throw $e;
		}
		$listed  = array_fill_keys( array_keys( self::LISTS ), 0 );
		$options = array(
			// The WordPress directory the roots were judged against: the one of the directories given, when they are.
			'abspath' => null !== $this->directories && $this->from_plan ? (string) ( ( (array) call_user_func( $this->directories ) )['abspath'] ?? '' ) : ( defined( 'ABSPATH' ) ? (string) ABSPATH : '' ),
			'lists'   => static function ( string $which, string $p ) use ( $handles, &$listed ): void {
				$json = wp_json_encode( $p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				if ( ! is_string( $json ) ) {
					throw new \RuntimeException( 'A path not in the backup could not be encoded.' );
				}
				$bytes = fwrite( $handles[ $which ], $json . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- stream write of the job's own work file.
				if ( false === $bytes || strlen( $json ) + 1 !== $bytes ) {
					throw new TransientFailure( 'A list of entries not in the backup could not be written.' );
				}
				$listed[ $which ] += $bytes;
			},
		);
		if ( null !== $this->clean ) {
			$options['mask'] = $this->clean;
		}
		if ( null !== $this->unit_entries ) {
			$options['unit_entries'] = $this->unit_entries;
		}
		$scanner = new FileScanner( $this->roots, $this->exclusions, PHP_INT_SIZE, $this->chunk_bytes, $options );
		$since   = 0;
		try {
			while ( empty( $state['done'] ) ) {
				// A unit lists a directory whole, and how long that takes is the directory's: one is started only
				// while the time left covers the slowest so far (the tick's first always goes).
				if ( ! $context->may_start_unit( self::UNIT ) ) {
					self::flush( $handle, $handles );
					return StepResult::progress( $cursor, $this->percent( $state ), $this->message( $state ) );
				}
				$started = $context->elapsed();
				$written = 0;
				$state   = $scanner->scan_unit(
					$state,
					static function ( array $line ) use ( $handle, &$written ): void {
						$json = wp_json_encode( $line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
						if ( ! is_string( $json ) ) {
							throw new \RuntimeException( 'A file entry could not be encoded.' );
						}
						$bytes = fwrite( $handle, $json . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- stream write of the job's own index.
						if ( false === $bytes || strlen( $json ) + 1 !== $bytes ) {
							throw new TransientFailure( 'The file index could not be written.' );
						}
						$written += $bytes;
					}
				);
				$context->unit_took( self::UNIT, $context->elapsed() - $started );
				$length += $written;
				$since  += $written;
				foreach ( $listed as $list => $bytes ) {
					$lengths[ $list ] += $bytes;
					$since            += $bytes;
					$listed[ $list ]   = 0;
				}
				$cursor = array(
					'scan'  => $state,
					'bytes' => $length,
				);
				if ( null !== $this->record ) {
					$cursor['roots'] = $this->record;
				}
				foreach ( $lengths as $list => $bytes ) {
					$cursor[ $list ] = $legacy ? null : $bytes;
				}
				// Every length the cursor records is on disk before the cursor is (committed ≤ actual).
				if ( ! empty( $state['done'] ) ) {
					self::flush( $handle, $handles );
					break;
				}
				if ( $context->should_checkpoint( $since ) ) {
					self::flush( $handle, $handles );
					$context->checkpoint( $cursor, $this->percent( $state ), $this->message( $state ) );
					$since = 0;
				}
				if ( $context->should_stop() ) {
					self::flush( $handle, $handles );
					return StepResult::progress( $cursor, $this->percent( $state ), $this->message( $state ) );
				}
			}
		} finally {
			foreach ( array_merge( array( $handle ), $handles ) as $open ) {
				fclose( $open ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream write of the job's own work files.
			}
		}
		if ( $this->from_plan ) {
			// The last unit may have listed from directories that changed after this tick resolved them: the resolution
			// is compared once more before the scan is said done, and a change starts it over as on any tick.
			$again = $this->settle( $context, $groups, $cursor );
			if ( ! isset( $again['scan'] ) ) {
				return StepResult::progress( $again, 0, $this->message( FileScanner::initial_state() ) );
			}
		}
		$this->write_summary( $context->work_path() . DIRECTORY_SEPARATOR . self::SUMMARY, $state, $legacy ? null : $lengths );
		$this->log_summary( $context, $state );
		return StepResult::done( $this->message( $state ) );
	}

	/**
	 * Resolve the roots for this tick and hold the scan to one resolution (I2: a group recorded as listed was listed
	 * whole from one directory). The cursor's 'roots' records what the scan resolved them to when it began: its
	 * 'whole' signature (ScanRoots::signature()), each chosen group's own, the path each group was given, the groups
	 * held out, and how many times the scan started over. A scan that has listed anything ('scan' in the cursor) and
	 * resolves differently now starts over: the cursor loses its scanner state and every committed length (the
	 * work files are cut to nothing when they are opened next, so committed ≤ actual), and that cursor is
	 * checkpointed at once, so the count of passes survives a tick that dies after it. A scan that has not listed
	 * anything yet takes the resolution of now. A scan begun by a version that kept no record starts over too (once,
	 * not counted): nothing says which directories its lines came from.
	 *
	 * After MAX_RESCANS passes, a change does not start a plain pass. Where nobody answers (the policy for unread_roots
	 * is "fail", UNATTENDED) the job stops then (Stopped), with no further pass; first it checkpoints a record begun
	 * afresh (no pass counted) on the directories as they are, the cursor a Retry goes on from. A tick that dies
	 * between that checkpoint and the stop goes on from it as such a retry would: up to MAX_RESCANS + 1 passes more,
	 * once for each tick that dies exactly there. Otherwise the groups whose own
	 * signature changed (all the chosen ones not held yet, when the change is not in any group's own) are held out at
	 * the path recorded for them, and the scan starts over without them, so that what the review asks is about one
	 * listing made from one resolution. A held group is in the signature by its recorded path alone (it is not listed:
	 * where its path leads now does not start the scan over). Each such pass holds at least one more group, and once
	 * every chosen group is held the scan is not compared any more (it lists nothing), so the passes end: at most
	 * MAX_RESCANS + 1 passes before any group is held, then at most one more for each chosen group (4 + 5 with all five
	 * groups chosen), the last of them listing nothing when it comes to that.
	 *
	 * @throws Stopped When the scan would start over a fifth time and nobody answers.
	 *
	 * @param JobContext           $context Context.
	 * @param string[]             $groups  The plan's groups.
	 * @param array<string, mixed> $cursor  Stored cursor.
	 * @return array<string, mixed> The cursor to go on from (a fresh one when the scan started over).
	 */
	private function settle( JobContext $context, array $groups, array $cursor ): array {
		$dirs             = null === $this->directories ? ScanRoots::directories() : (array) call_user_func( $this->directories );
		$storage          = $context->storage_path();
		$record           = isset( $cursor['roots'] ) && is_array( $cursor['roots'] ) ? $cursor['roots'] : null;
		$held             = null === $record ? array() : self::as_bytes( (array) ( $record['held'] ?? array() ) );
		$now              = self::resolution( $dirs, $groups, $storage, $held );
		$started          = isset( $cursor['scan'] ) && is_array( $cursor['scan'] );
		$rescans          = null === $record ? 0 : (int) ( $record['rescans'] ?? 0 );
		$this->held_whole = null !== $record && ! empty( $record['held_whole'] );
		if ( $started && null !== $record && (string) ( $record['whole'] ?? '' ) === $now['signature']['whole'] ) {
			$this->adopt( $now, $held, $rescans );
			return $cursor;
		}
		if ( $started && null !== $record && array() === array_diff( $groups, array_keys( $held ) ) ) {
			// Every chosen group is held out: this pass lists nothing, so no change can make its listing another (and
			// starting over would hold no further group: the passes would not end).
			$this->adopt( $now, $held, $rescans );
			return $cursor;
		}
		if ( $started ) {
			if ( null !== $record ) {
				++$rescans;
			}
			if ( null !== $record && $rescans > self::MAX_RESCANS ) {
				$before  = (array) ( $record['groups'] ?? array() );
				$changed = array();
				foreach ( $now['signature']['groups'] as $group => $sig ) {
					if ( ! isset( $held[ $group ] ) && (string) ( $before[ $group ] ?? '' ) !== $sig ) {
						$changed[] = $group;
					}
				}
				$whole = array() === $changed;
				if ( $whole ) {
					// The change is in no group's own: the content, WordPress or storage directory, or a group not chosen.
					$changed = array_values( array_diff( $groups, array_keys( $held ) ) );
				}
				$policy = isset( $context->options()['policy'] ) && is_array( $context->options()['policy'] ) ? $context->options()['policy'] : array();
				if ( 'fail' === ( $policy['unread_roots'] ?? 'ask' ) ) {
					// Nobody answers (UNATTENDED): no backup leaves out a whole group unasked, so no further pass either.
					// The cursor a retry goes on from is a scan begun afresh on the directories as they are now, with
					// passes of its own ("try again later"): the record of before the last change would count that
					// change once more and stop the retry at once, whatever the site is like by then. A tick that dies
					// between this checkpoint and the stop leaves that same cursor: the next tick is such a retry.
					$this->adopt( $now, $held, 0 );
					$context->checkpoint( array( 'roots' => $this->record ), 0, $this->message( FileScanner::initial_state() ) );
					throw new Stopped( ReviewStep::kept_changing_stop( $changed, $whole ), array( 'unread_roots' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- names content groups only; the runner stores it through the redactor and the presenter cleans it before display.
				}
				$paths = self::as_bytes( (array) ( $record['paths'] ?? array() ) );
				foreach ( $changed as $group ) {
					$held[ $group ] = (string) ( $paths[ $group ] ?? ( $dirs[ $group ] ?? '' ) );
				}
				$this->held_whole = $whole || ! empty( $record['held_whole'] );
				$now              = self::resolution( $dirs, $groups, $storage, $held );
				$context->logger()->warning( 'The directories of these content groups kept changing while the files were listed; they are left out of this backup', array( 'groups' => $changed ) );
			} else {
				$context->logger()->warning(
					null === $record ? 'The listing of the files was begun by an earlier version; it starts over' : 'The content directories changed while the files were listed; the listing starts over',
					array(
						// Not "pass": the redactor takes a key like that for a password and hides its value.
						'listing' => $rescans + 1,
						'of'      => self::MAX_RESCANS + 1,
					)
				);
			}
			$this->adopt( $now, $held, $rescans );
			$cursor = array( 'roots' => $this->record );
			$context->checkpoint( $cursor, 0, $this->message( FileScanner::initial_state() ) );
			return $cursor;
		}
		$this->adopt( $now, $held, $rescans );
		$cursor['roots'] = $this->record;
		return $cursor;
	}

	/**
	 * A resolution of the roots and its signature, with the groups held out at their recorded paths.
	 *
	 * @param array<string, string> $dirs    The site's directories.
	 * @param string[]              $groups  Groups chosen.
	 * @param string                $storage The storage directory.
	 * @param array<string, string> $held    Group => recorded path, for the groups held out.
	 * @return array{resolved: array<string, mixed>, signature: array{groups: array<string, string>, context: string, whole: string}, dirs: array<string, string>}
	 */
	private static function resolution( array $dirs, array $groups, string $storage, array $held ): array {
		clearstatcache( true ); // The roots resolved from where links lead now, as the signature then compares them.
		$resolved = array() === $held ? ScanRoots::resolve_dirs( $dirs, $groups, $storage ) : ScanRoots::resolve_held( $dirs, $groups, $storage, $held );
		foreach ( $held as $group => $path ) {
			$dirs[ $group ] = $path;
		}
		return array(
			'resolved'  => $resolved,
			'signature' => ScanRoots::signature( $resolved, $dirs, $groups, $storage, $held ),
			'dirs'      => $dirs,
		);
	}

	/**
	 * Take a resolution as this tick's roots and as the scan's record.
	 *
	 * @param array{resolved: array<string, mixed>, signature: array{groups: array<string, string>, context: string, whole: string}, dirs: array<string, string>} $now     Resolution.
	 * @param array<string, string>                                                                                                                               $held    Groups held out.
	 * @param int                                                                                                                                                 $rescans Times the scan started over.
	 * @return void
	 */
	private function adopt( array $now, array $held, int $rescans ): void {
		$this->roots         = $now['resolved']['roots'];
		$this->root_warnings = $now['resolved']['warnings'];
		$this->unscanned     = $now['resolved']['states'];
		$this->sources       = $now['resolved']['sources'];
		$paths               = array();
		foreach ( ScanRoots::GROUPS as $group ) {
			$paths[ $group ] = rtrim( Paths::normalize( (string) ( $now['dirs'][ $group ] ?? '' ) ), '/' );
		}
		$this->record = array(
			'whole'      => $now['signature']['whole'],
			'groups'     => $now['signature']['groups'],
			'paths'      => self::as_stored( $paths ),
			'held'       => self::as_stored( $held ),
			'held_whole' => $this->held_whole,
			'rescans'    => $rescans,
		);
	}

	/**
	 * Paths as the record holds them. The cursor is stored as JSON, which holds valid UTF-8 only, and a server path
	 * need not be: one that is not is kept as its bytes in hex ({"hex": …}); one that is, as before.
	 *
	 * @param array<string, string> $paths Group => path.
	 * @return array<string, string|array{hex: string}>
	 */
	private static function as_stored( array $paths ): array {
		$stored = array();
		foreach ( $paths as $group => $path ) {
			$stored[ $group ] = false !== json_encode( (string) $path ) ? (string) $path : array( 'hex' => bin2hex( (string) $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- asks only whether JSON can hold the path as it is.
		}
		return $stored;
	}

	/**
	 * The paths of a record, as they were given to as_stored().
	 *
	 * @param array<string, mixed> $stored Group => path, or its bytes in hex.
	 * @return array<string, string>
	 * @throws \RuntimeException When a path cannot be read back (the scan does not go on with another in its place).
	 */
	private static function as_bytes( array $stored ): array {
		$paths = array();
		foreach ( $stored as $group => $path ) {
			if ( is_string( $path ) ) {
				$paths[ $group ] = $path;
				continue;
			}
			$hex = is_array( $path ) && array( 'hex' ) === array_keys( $path ) ? $path['hex'] : null;
			$raw = is_string( $hex ) && 1 === preg_match( '/\A(?:[0-9a-f]{2})+\z/', $hex ) ? hex2bin( $hex ) : false;
			if ( ! is_string( $raw ) ) {
				throw new \RuntimeException( 'The file scan cannot read back the directory of a content group it recorded.' );
			}
			$paths[ $group ] = $raw;
		}
		return $paths;
	}

	/**
	 * Flush the index and the lists of entries not in the backup.
	 *
	 * @param resource                $handle  The index.
	 * @param array<string, resource> $handles The lists.
	 * @return void
	 * @throws TransientFailure When one cannot be flushed.
	 */
	private static function flush( $handle, array $handles ): void {
		if ( ! fflush( $handle ) ) {
			throw new TransientFailure( 'The file index could not be flushed.' );
		}
		foreach ( $handles as $list ) {
			if ( ! fflush( $list ) ) {
				throw new TransientFailure( 'A list of entries not in the backup could not be flushed.' );
			}
		}
	}

	/**
	 * Stop an export whose scan a version before the canonical paths began: its files index has paths under the
	 * prefixes of that version, which the roots of this one do not have, so a file would be left out or read from
	 * another directory. Called where the roots are resolved now (the scan and the pack step of an export), when
	 * the backup has files to list: one of the database alone has no path to mix.
	 *
	 * @param mixed $layout What the scan's state or summary says of its layout.
	 * @return void
	 * @throws WorkLost When it is not the layout of ScanRoots::prefix(): final, a retry would go on from the same files.
	 */
	public static function require_layout( $layout ): void {
		if ( ScanRoots::LAYOUT !== $layout ) {
			throw new WorkLost( 'This backup was started by an earlier version of WP Checkpoint, which listed the files under other paths than this version reads them by. It cannot be continued: start the backup again.' );
		}
	}

	/**
	 * Nothing to do: the index and summary live in the work directory,
	 * which the engine removes after the cancel (and after retention for a
	 * failed job); the step creates no tables or external resources.
	 *
	 * @param JobContext $context Context.
	 * @return void
	 */
	public function cleanup( JobContext $context ): void {
		unset( $context );
	}

	/**
	 * Open the index for appending at exactly $length bytes: a shorter or
	 * missing file is created, a longer one (a unit ran after the last
	 * checkpoint) is cut back so the replay does not duplicate lines.
	 *
	 * @param string $path   Index path.
	 * @param int    $length Length at the last checkpoint.
	 * @param string $what   What the file is, for the messages.
	 * @return resource
	 * @throws TransientFailure When the file cannot be opened or truncated.
	 */
	private function open_index( string $path, int $length, string $what = 'The file index' ) {
		// Silenced: a warning would put the full path into the error log, bypassing the path masking.
		$handle = @fopen( $path, 'c+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- see above.
		if ( false === $handle ) {
			throw new TransientFailure( $what . ' could not be opened.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $what is one of this class's fixed labels.
		}
		$stat = fstat( $handle );
		$size = is_array( $stat ) ? (int) $stat['size'] : 0;
		if ( $size > $length && ! ftruncate( $handle, $length ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
			throw new TransientFailure( $what . ' could not be truncated.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- as above.
		}
		if ( $size < $length ) {
			// The checkpoint claims more than the file holds: the work directory was tampered with or lost.
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
			throw new WorkLost( $what . ' is shorter than the last checkpoint recorded; the work directory was lost or changed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- as above.
		}
		if ( 0 !== fseek( $handle, $length ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
			throw new TransientFailure( $what . ' could not be positioned.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- as above.
		}
		return $handle;
	}

	/**
	 * Write the summary the pre-flight and the manifest read.
	 *
	 * @param string                  $path          Summary path.
	 * @param array<string, mixed>    $state         Final scanner state.
	 * @param array<string, int>|null $lengths    Length of each of the LISTS files; null for a scan a version before
	 *                                            this one began, whose lists miss what it read before: then nothing is said.
	 * @return void
	 * @throws TransientFailure When the summary cannot be written.
	 */
	private function write_summary( string $path, array $state, ?array $lengths ): void {
		$summary = array(
			// The groups whose own directory could not be read (the review's rule for a run nobody attends).
			'unread_roots'            => isset( $state['unread_roots'] ) && is_array( $state['unread_roots'] ) ? array_values( array_map( 'strval', $state['unread_roots'] ) ) : array(),
			'counts'                  => $state['counts'],
			'lists'                   => $state['lists'],
			'limits'                  => isset( $state['limits'] ) && is_array( $state['limits'] ) ? $state['limits'] : array(),
			'warnings'                => array_merge( $this->root_warnings, $state['warnings'], PathKey::normalization_available() ? array() : array( self::normalization_warning() ) ),
			'normalization_available' => PathKey::normalization_available(),
			'root_ids'                => isset( $state['root_ids'] ) && is_array( $state['root_ids'] ) ? $state['root_ids'] : array(),
			'root_nodes'              => isset( $state['root_nodes'] ) && is_array( $state['root_nodes'] ) ? $state['root_nodes'] : array(),
			'root_groups'             => isset( $state['root_groups'] ) && is_array( $state['root_groups'] ) ? $state['root_groups'] : array(),
			// The most entries a listing of each listed group's own directory had (none: the group was empty).
			'root_entries'            => isset( $state['root_entries'] ) && is_array( $state['root_entries'] ) ? $state['root_entries'] : array(),
			// What is known of each group the backup was to hold: the scanner's word for the ones with a root, the
			// resolver's for the ones without.
			'group_states'            => ( isset( $state['group_states'] ) && is_array( $state['group_states'] ) ? $state['group_states'] : array() ) + $this->unscanned,
			// Why each group not read was not (the scanner records every group the resolution gave a root, mark roots
			// included; a scan a version before them began may lack some).
			'group_reasons'           => isset( $state['group_reasons'] ) && is_array( $state['group_reasons'] ) ? array_map( 'strval', $state['group_reasons'] ) : array(),
			// The layout of the paths, when the whole scan was made with it; where the site has each group.
			'layout'                  => isset( $state['layout'] ) && is_string( $state['layout'] ) ? $state['layout'] : '',
			'group_sources'           => $this->sources,
			// The groups held out because they kept changing were all the groups, for a change in none of their own.
			'held_whole'              => $this->held_whole,
			'exclusions'              => $this->exclusions->globs(),
		);
		foreach ( null === $lengths ? array() : $lengths as $list => $bytes ) {
			// Every entry of the list: how many, and the length of its file.
			$summary[ $list ] = array(
				'count' => (int) ( $state[ $list . '_paths' ] ?? 0 ),
				'bytes' => $bytes,
			);
		}
		$json = wp_json_encode( $summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) || false === @file_put_contents( $path, $json ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- small file in the job's own work directory; failure is thrown.
			throw new TransientFailure( 'The scan summary could not be written.' );
		}
	}

	/**
	 * What a user without the intl extension needs to know.
	 *
	 * @return string
	 */
	public static function normalization_warning(): string {
		return __( 'This server lacks the intl PHP extension, so file names that differ only in Unicode form could not be checked for duplicates; if the site has non-ASCII file names, some files may overwrite each other when restored on Windows or macOS.', 'wp-checkpoint' );
	}

	/**
	 * One log line per finished scan.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $state   Final state.
	 * @return void
	 */
	private function log_summary( JobContext $context, array $state ): void {
		$context->logger()->info( 'Scan finished', $state['counts'] );
		foreach ( array_merge( $this->root_warnings, $state['warnings'] ) as $warning ) {
			$context->logger()->warning( $warning );
		}
	}

	/**
	 * Coarse progress: roots finished over roots total.
	 *
	 * @param array<string, mixed> $state State.
	 * @return int
	 */
	private function percent( array $state ): int {
		$total = max( 1, count( $this->roots ) );
		return (int) min( 100, floor( 100 * (int) $state['root'] / $total ) );
	}

	/**
	 * Progress text (counts only; no paths).
	 *
	 * @param array<string, mixed> $state State.
	 * @return string
	 */
	private function message( array $state ): string {
		return sprintf(
			/* translators: 1: number of files, 2: number of directories */
			__( 'Listed %1$s files in %2$s directories', 'wp-checkpoint' ),
			number_format_i18n( (int) $state['counts']['files'] ),
			number_format_i18n( (int) $state['counts']['directories'] )
		);
	}
}
