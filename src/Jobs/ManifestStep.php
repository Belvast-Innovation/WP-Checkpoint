<?php
/**
 * The step that closes the archive: indexes, manifest, self-check.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Archive\ArchiveVerifier;
use WPCheckpoint\Archive\ChunkHasher;
use WPCheckpoint\Archive\Completeness;
use WPCheckpoint\Archive\IndexAudit;
use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Archive\Packer;
use WPCheckpoint\Archive\VerificationResult;
use WPCheckpoint\Files\ScanRoots;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages carry line numbers, table names and the verifier's cleaned report; the runner stores them through the redactor and the presenter cleans them before display.

/**
 * Phases, in order, each resumable from the cursor and each made of
 * bounded units (a batch of index lines, one hash chunk, one 4 MiB piece,
 * one container block, one verifier step); nothing here reads a whole
 * index in one unit:
 *
 *  1. audit: every line of the packed files index has a content hash and
 *     the database index is in lockstep with the export summary
 *     (IndexAudit, a batch of lines per unit). Either failing fails the
 *     job before anything is written: an archive without content hashes
 *     would pass verification on sizes alone.
 *  2. hash: the content hashes of both index files, one chunk per unit,
 *     for their manifest entries.
 *  3. prepare: Packer::prepare_finish() decides whether the open volume
 *     takes the summaries or is sealed first (a checkpointed unit of its
 *     own, so the seal has a replay rule of its own).
 *  4. blocks_before: container hashes of what prepare sealed, one block
 *     per unit. Every sealed volume is hashed before the embedded copy is
 *     assembled: it lists exactly the sealed volumes, every volume but
 *     the one that holds it.
 *  5. indexes: the two index files are appended as entries, one piece
 *     per unit, the packer state checkpointed between pieces.
 *  6. finish: the embedded manifest is assembled and Packer::finish()
 *     appends it and seals the last volume (idempotent on replay).
 *  7. blocks_after: container hashes of the last volume.
 *  8. standalone: the full manifest (every volume) as <base>.manifest.json
 *     next to the volumes (temporary file and rename).
 *  9. verify: ArchiveVerifier at structure depth over what was written,
 *     one verifier step per unit. Anything but a clean structure pass
 *     fails the job with the verifier's own report: this is the writer
 *     and the reader disagreeing on the same bytes, a defect in the
 *     writer, and the report names the phase and the volume by number.
 *
 * Site facts (URLs, versions, charset) come in through the constructor so
 * the step is testable without WordPress; the export job supplies them.
 */
final class ManifestStep implements Step {

	const ID         = 'manifest';
	const VERIFY_DIR = 'verify';

	const SELF_CHECK_PREFIX = 'Self-check of the written archive failed. This is a defect in the backup writer, not in your data; please report it with the job log.';

	/**
	 * Fixed part of the room the summaries need beyond the index bytes and
	 * the manifest: three local headers, three central records, the end
	 * record, and a deflate that does not shrink. Plus one percent of the
	 * index bytes (deflate's worst case is well under that).
	 */
	const SUMMARY_MARGIN_BYTES = 8192;

	/**
	 * Site facts for the manifest: the keys Manifest requires under "site".
	 *
	 * @var array<string, mixed>
	 */
	private $site;

	/**
	 * Generator name and version.
	 *
	 * @var array{name: string, version: string}
	 */
	private $generator;

	/**
	 * Packer options (the same the pack step used).
	 *
	 * @var array<string, mixed>
	 */
	private $packer_options;

	/**
	 * Content chunk size.
	 *
	 * @var int
	 */
	private $chunk_bytes;

	/**
	 * Cleans the verifier's report for the error message (JobPresenter::clean in production).
	 *
	 * @var callable
	 */
	private $clean;

	/**
	 * Clock for the manifest's created_at and the summary entries' mtime (time() in production).
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed>                 $site           Site facts (Manifest's "site" keys).
	 * @param array{name: string, version: string} $generator      Generator.
	 * @param array<string, mixed>                 $packer_options Packer options.
	 * @param int                                  $chunk_bytes    Content chunk size.
	 * @param callable|null                        $clean          Report cleaner; identity when null.
	 * @param callable|null                        $now            Clock (tests); time() when null.
	 */
	public function __construct( array $site, array $generator, array $packer_options = array(), int $chunk_bytes = Manifest::DEFAULT_CHUNK, $clean = null, $now = null ) {
		$this->now            = is_callable( $now ) ? $now : 'time';
		$this->site           = $site;
		$this->generator      = $generator;
		$this->packer_options = PackStep::packer_options_for( $packer_options, $chunk_bytes );
		$this->chunk_bytes    = $chunk_bytes;
		$this->clean          = is_callable( $clean ) ? $clean : static function ( string $text ): string {
			return $text;
		};
	}

	/**
	 * The packer options of this run: the lease is confirmed right before
	 * each volume file is created or renamed (Packer's "confirm" option).
	 *
	 * @param JobContext $context Context.
	 * @return array<string, mixed>
	 */
	private function packer_options_with( JobContext $context ): array {
		return array_merge(
			$this->packer_options,
			array(
				'confirm' => static function () use ( $context ): void {
					$context->confirm_lease();
				},
			)
		);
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
	 * Run the units until done.
	 *
	 * @param JobContext $context Context.
	 * @return StepResult
	 * @throws TransientFailure When a file cannot be written.
	 * @throws \RuntimeException When an audit or the self-check fails.
	 */
	public function run( JobContext $context ): StepResult {
		$work    = $context->work_path();
		$cursor  = array_merge(
			array(
				'phase'    => 'audit',
				'audit'    => array(
					'database' => IndexAudit::database_start(),
					// Decided with the first checkpoint: an audit an earlier version began goes on without the counts.
					'files'    => IndexAudit::files_start( null !== self::root_groups( $work ) ),
				),
				'indexes'  => array(),
				'mtime'    => 0,
				'entry'    => 0,
				'verifier' => array(),
			),
			$context->cursor()
		);
		$plan    = ExportPlan::read( $work, ExportPlan::PLAN );
		$base    = (string) $plan['base'];
		$volumes = $work . DIRECTORY_SEPARATOR . PackStep::VOLUMES;

		if ( 'audit' === $cursor['phase'] ) {
			$result = $this->audit( $context, $work, $cursor );
			if ( null !== $result ) {
				return $result;
			}
		}
		if ( 'hash' === $cursor['phase'] ) {
			$result = $this->hash_indexes( $context, $work, $cursor );
			if ( null !== $result ) {
				return $result;
			}
		}
		if ( 'prepare' === $cursor['phase'] ) {
			$packer = Packer::open( $volumes, $base, $this->packer_state( $context ), $this->packer_options_with( $context ) );
			try {
				if ( 0 === (int) $cursor['mtime'] ) {
					throw new \RuntimeException( 'The manifest clock was not fixed before the last volume was decided (a phase ran out of order).' );
				}
				// A volume prepare_finish() sealed in a run that died before its checkpoint was adopted by resume()
				// unhashed; the estimate below needs every sealed volume hashed. One block per unit.
				$more = $packer->has_unhashed_blocks();
				while ( $more ) {
					$packer->hash_next_block();
					$cursor['packer'] = $packer->state();
					$more             = $packer->has_unhashed_blocks();
					$context->checkpoint( $cursor, 30, __( 'Hashing the volumes', 'wp-checkpoint' ) );
					if ( $more && $context->should_stop() ) {
						return StepResult::progress( $cursor, 30, __( 'Hashing the volumes', 'wp-checkpoint' ) );
					}
				}
				$embedded = $this->assemble( $work, $plan, $packer, true, $cursor );
				$total    = $this->index_bytes( $cursor ) + strlen( $embedded );
				$packer->prepare_finish( $total + self::SUMMARY_MARGIN_BYTES + intdiv( $total, 100 ) );
				$cursor['packer'] = $packer->state();
			} finally {
				$packer->close();
			}
			$cursor['phase'] = 'blocks_before';
			$context->checkpoint( $cursor, 30, __( 'Last volume decided', 'wp-checkpoint' ) );
			if ( $context->should_stop() ) {
				return StepResult::progress( $cursor, 30, __( 'Last volume decided', 'wp-checkpoint' ) );
			}
		}
		if ( 'blocks_before' === $cursor['phase'] ) {
			$result = $this->hash_blocks( $context, $volumes, $base, $cursor, 'indexes', 35 );
			if ( null !== $result ) {
				return $result;
			}
		}
		if ( 'indexes' === $cursor['phase'] ) {
			$result = $this->append_indexes( $context, $work, $volumes, $base, $cursor );
			if ( null !== $result ) {
				return $result;
			}
			if ( $context->should_stop() ) {
				// The seal is a unit of its own: it starts a tick, never ends one that is already spent.
				return StepResult::progress( $cursor, 55, __( 'Indexes written', 'wp-checkpoint' ) );
			}
		}
		if ( 'finish' === $cursor['phase'] ) {
			$packer = Packer::open( $volumes, $base, $cursor['packer'], $this->packer_options_with( $context ) );
			try {
				if ( $packer->already_finished() ) {
					// Sealed by a run that died before this checkpoint: nothing to assemble, the copy is in place.
					$packer->finish( array(), '', (int) $cursor['mtime'] );
				} else {
					if ( ! $packer->has_open_volume() ) {
						// No index entries were written (an archive without indexes is refused earlier, but the
						// packer does not create volumes on its own): the summaries' volume, checkpointed first.
						$packer->open_volume();
						$cursor['packer'] = $packer->state();
						$context->checkpoint( $cursor, 58, __( 'Last volume opened', 'wp-checkpoint' ) );
					}
					$packer->finish( array(), $this->assemble( $work, $plan, $packer, true, $cursor ), (int) $cursor['mtime'] );
				}
				$cursor['packer'] = $packer->state();
			} finally {
				$packer->close();
			}
			$cursor['phase'] = 'blocks_after';
			$context->checkpoint( $cursor, 60, __( 'Archive sealed', 'wp-checkpoint' ) );
			if ( $context->should_stop() ) {
				return StepResult::progress( $cursor, 60, __( 'Archive sealed', 'wp-checkpoint' ) );
			}
		}
		if ( 'blocks_after' === $cursor['phase'] ) {
			$result = $this->hash_blocks( $context, $volumes, $base, $cursor, 'standalone', 65 );
			if ( null !== $result ) {
				return $result;
			}
		}
		if ( 'standalone' === $cursor['phase'] ) {
			$packer = Packer::open( $volumes, $base, $cursor['packer'], $this->packer_options_with( $context ) );
			try {
				$standalone = $this->assemble( $work, $plan, $packer, false, $cursor );
			} finally {
				$packer->close();
			}
			$this->write_standalone( $volumes . DIRECTORY_SEPARATOR . $base . '.manifest.json', $standalone );
			$cursor['phase'] = 'verify';
			$context->checkpoint( $cursor, 70, __( 'Manifest written', 'wp-checkpoint' ) );
			if ( $context->should_stop() ) {
				return StepResult::progress( $cursor, 70, __( 'Manifest written', 'wp-checkpoint' ) );
			}
		}
		if ( 'verify' === $cursor['phase'] ) {
			$dir = $work . DIRECTORY_SEPARATOR . self::VERIFY_DIR;
			if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0700 ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a warning would put the path into the error log.
				throw new TransientFailure( 'The self-check directory could not be created.' );
			}
			$verifier = ArchiveVerifier::open( $volumes . DIRECTORY_SEPARATOR . $base . '.manifest.json', $dir, ArchiveVerifier::DEPTH_STRUCTURE, is_array( $cursor['verifier'] ) ? $cursor['verifier'] : array() );
			while ( $verifier->step() ) {
				$cursor['verifier'] = $verifier->state();
				$progress           = $verifier->progress();
				$message            = self::check_message( $progress );
				if ( $progress['slow'] && empty( $cursor['slow_noted'] ) ) {
					// Said once, as soon as the first entries give a measure: a long check that only says
					// "checking" looks stuck.
					$cursor['slow_noted'] = true;
					$context->logger()->info( 'The self-check of the written archive will take a while on this disk', array( 'minutes_left' => (int) ceil( (int) $progress['seconds_left'] / 60 ) ) );
				}
				if ( $context->should_stop() ) {
					return StepResult::progress( $cursor, 85, $message );
				}
				$context->checkpoint( $cursor, 85, $message );
			}
			$this->judge( $verifier->result(), $context );
			$cursor['phase'] = 'done';
		}
		$context->logger()->info( 'Manifest step finished', array( 'volumes' => count( $this->packer_volumes( $cursor ) ) ) );
		return StepResult::done( __( 'Archive checked', 'wp-checkpoint' ) );
	}

	/**
	 * Nothing to do: the self-check directory and the volumes live in the
	 * work directory, which the engine removes; no external resources.
	 *
	 * @param JobContext $context Context.
	 * @return void
	 */
	public function cleanup( JobContext $context ): void {
		unset( $context );
	}

	/**
	 * Phase 1: both audits, a batch of lines per unit.
	 *
	 * @param JobContext           $context Context.
	 * @param string               $work    Work directory.
	 * @param array<string, mixed> $cursor  Cursor (updated).
	 * @return StepResult|null Progress when the budget is spent, null when the phase is done.
	 * @throws \RuntimeException When an audit fails.
	 */
	private function audit( JobContext $context, string $work, array &$cursor ) {
		$summary = ExportPlan::read( $work, DatabaseExportStep::SUMMARY );
		$tables  = isset( $summary['tables'] ) && is_array( $summary['tables'] ) ? $summary['tables'] : array();
		$options = ExportOptions::normalize( array_diff_key( $context->options(), array( 'answers' => true ) ) );
		if ( $options['contents']['database'] && array() === $tables ) {
			// The manifest would say "no database" (contents.database follows the tables) and the backup would look
			// complete: the last line of defence behind the listing and the pre-flight checks.
			throw new \RuntimeException( 'The backup was to contain the database, but no table was exported. It is stopped rather than finished without the database. If the database is meant to be left out, back up the files only (wp wpcheckpoint export --files-only).' );
		}
		$groups = (array) self::root_groups( $work );
		while ( empty( $cursor['audit']['database']['done'] ) || empty( $cursor['audit']['files']['done'] ) ) {
			if ( empty( $cursor['audit']['database']['done'] ) ) {
				$cursor['audit']['database'] = IndexAudit::database_step( $work . DIRECTORY_SEPARATOR . Manifest::DATABASE_INDEX, $tables, $cursor['audit']['database'], $this->chunk_bytes );
			} else {
				$cursor['audit']['files'] = IndexAudit::files_step( $work . DIRECTORY_SEPARATOR . PackStep::PACKED_INDEX, $cursor['audit']['files'], $this->chunk_bytes, $groups );
			}
			$context->checkpoint( $cursor, 10, __( 'Auditing the indexes', 'wp-checkpoint' ) );
			if ( $context->should_stop() ) {
				return StepResult::progress( $cursor, 10, __( 'Auditing the indexes', 'wp-checkpoint' ) );
			}
		}
		$cursor['phase'] = 'hash';
		$context->checkpoint( $cursor, 20, __( 'Indexes audited', 'wp-checkpoint' ) );
		return null;
	}

	/**
	 * The scan's roots, prefix => content group, or null when the scan summary does not record the group of every
	 * root it listed files under (a scan an earlier version made, or began: the roots it entered are in root_ids
	 * without a group), or what it knows of every one of those groups (group_states): the archive is then written
	 * without the count of each group's files. Counting with some of the roots would count a root's files for the
	 * root above it.
	 *
	 * @param string $work Work directory.
	 * @return array<string, string>|null
	 */
	private static function root_groups( string $work ) {
		$scanned = ExportPlan::exists( $work, FileScanStep::SUMMARY ) ? ExportPlan::read( $work, FileScanStep::SUMMARY ) : array();
		if ( ! isset( $scanned['root_groups'], $scanned['root_ids'], $scanned['group_states'] ) || ! is_array( $scanned['root_groups'] ) || ! is_array( $scanned['root_ids'] ) || ! is_array( $scanned['group_states'] ) ) {
			return null;
		}
		$with = array_map( 'strval', array_keys( $scanned['root_groups'] ) );
		$all  = array_map( 'strval', array_keys( $scanned['root_ids'] ) );
		sort( $with );
		sort( $all );
		if ( $with !== $all ) {
			return null;
		}
		// And what the scan knows of every one of those groups (a scan an earlier state of this code began says it
		// only of the roots it listed after that).
		foreach ( $scanned['root_groups'] as $group ) {
			if ( ! isset( $scanned['group_states'][ (string) $group ] ) ) {
				return null;
			}
		}
		return array_map( 'strval', $scanned['root_groups'] );
	}

	/**
	 * The manifest's files.unread, files.left_out and files.not_held (Manifest::ENTRY_LISTS): for each, how many
	 * entries the scan and the pack step put in it (none of them is in the archive), the first of their paths up to
	 * Manifest::MAX_UNREAD_PATHS and MAX_UNREAD_BYTES, and how many are not listed. Each is read a line at a time and no
	 * further than those caps (the work files have no bound): the scan's file first, then the pack step's. Nothing for
	 * a scan a version before this one made, which did not keep the lists: whether that backup is complete is not known.
	 *
	 * @param string $work Work directory.
	 * @return array<string, array{count: int, paths: string[], more: int}> List => …, or an empty array.
	 * @throws WorkLost When a list is shorter than its step recorded (the work directory was changed).
	 * @throws \RuntimeException When a list cannot be read, or a line of it is not a path (fail-closed).
	 */
	public static function entry_lists( string $work ): array {
		$scanned = ExportPlan::exists( $work, FileScanStep::SUMMARY ) ? ExportPlan::read( $work, FileScanStep::SUMMARY ) : array();
		if ( ! self::said( $scanned['unread'] ?? null ) ) {
			return array();
		}
		$packed = ExportPlan::exists( $work, PackStep::SUMMARY ) ? ExportPlan::read( $work, PackStep::SUMMARY ) : array();
		if ( array() !== $packed && ! self::said( $packed['unread'] ?? null ) ) {
			return array(); // A pack step a version before this began: what it left out before is in no list.
		}
		$out = array();
		foreach ( Manifest::ENTRY_LISTS as $list ) {
			// The scan keeps every list; the pack step the ones it can add to.
			$sources = array( FileScanStep::LISTS[ $list ] => $scanned[ $list ] ?? null );
			if ( isset( PackStep::LISTS[ $list ] ) ) {
				$sources[ PackStep::LISTS[ $list ] ] = $packed[ $list ] ?? null;
			}
			$count = 0;
			$paths = array();
			$total = 0;
			$lines = 0;
			foreach ( $sources as $name => $said ) {
				if ( ! self::said( $said ) ) {
					continue; // Not kept by the step that wrote this work directory: none of its entries to count.
				}
				$count += max( 0, (int) $said['count'] );
				self::read_list( $work . DIRECTORY_SEPARATOR . $name, max( 0, (int) $said['count'] ), max( 0, (int) $said['bytes'] ), $paths, $total, $lines );
			}
			$out[ $list ] = array(
				'count' => $count,
				'paths' => $paths,
				'more'  => $count - count( $paths ),
			);
		}
		return $out;
	}

	/**
	 * Whether a step's summary says a list: {count, bytes}, both integers.
	 *
	 * @param mixed $said What the summary has under the list's name.
	 * @return bool
	 */
	private static function said( $said ): bool {
		return is_array( $said ) && isset( $said['count'], $said['bytes'] ) && is_int( $said['count'] ) && is_int( $said['bytes'] );
	}

	/**
	 * Read paths of one work file into a list, until the list's caps (lines read, bytes listed).
	 *
	 * @param string   $path  Work file.
	 * @param int      $count Entries its step recorded.
	 * @param int      $bytes Its length as its step recorded.
	 * @param string[] $paths Paths listed so far (updated).
	 * @param int      $total Their bytes (updated).
	 * @param int      $lines Lines read so far for this list (updated): MAX_UNREAD_PATHS stops the reading.
	 * @return void
	 * @throws WorkLost When the file is missing or shorter than recorded.
	 * @throws \RuntimeException When it cannot be read, or a line of it is not a path (fail-closed).
	 */
	private static function read_list( string $path, int $count, int $bytes, array &$paths, int &$total, int &$lines ): void {
		if ( 0 === $count || $lines >= Manifest::MAX_UNREAD_PATHS ) {
			return;
		}
		clearstatcache( true, $path );
		$size = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would put the path into the error log.
		if ( false === $size ) {
			throw WorkLost::or_unreadable( $path, 'A list of entries not in the backup is missing; the work directory was lost or changed.', 'The size of a list of entries not in the backup could not be read.' );
		}
		if ( $size < $bytes ) {
			throw new WorkLost( 'A list of entries not in the backup is shorter than its step recorded; the work directory was changed.' );
		}
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- see above.
		if ( false === $handle ) {
			throw new \RuntimeException( 'A list of entries not in the backup could not be opened.' );
		}
		try {
			$read = 0;
			// No more lines than paths may be listed, whatever is skipped: the reading is bounded by the caps.
			while ( $read < $bytes && $lines < Manifest::MAX_UNREAD_PATHS ) {
				// A line holds one JSON string of a path; a path longer than any is not listed (it is in "more").
				$line = stream_get_line( $handle, 8 * Manifest::MAX_STRING + 2, "\n" );
				if ( false === $line ) {
					throw new \RuntimeException( 'A list of entries not in the backup could not be read.' );
				}
				++$lines;
				$read += strlen( $line ) + 1;
				$p     = json_decode( $line, true );
				if ( ! is_string( $p ) ) {
					throw new \RuntimeException( 'A line of a list of entries not in the backup is not a path.' );
				}
				if ( strlen( $p ) > Manifest::MAX_STRING || false !== strpos( $p, "\0" ) ) {
					continue;
				}
				// Counted as the manifest writes it: the line is the path's JSON with the manifest's own flags, so its
				// length less the quotes is what the path takes there (a '"' or U+2028 takes more than itself).
				$encoded = strlen( $line ) - 2;
				if ( $total + $encoded > Manifest::MAX_UNREAD_BYTES ) {
					$lines = Manifest::MAX_UNREAD_PATHS; // Full: nothing after it is listed, from this file or the next.
					break;
				}
				$paths[] = $p;
				$total  += $encoded;
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		}
	}

	/**
	 * What the scan knows of each group (ScanRoots::LISTED, ABSENT, UNREAD), from its summary.
	 *
	 * @param string $work Work directory.
	 * @return array<string, string>
	 */
	private static function group_states( string $work ): array {
		$scanned = ExportPlan::exists( $work, FileScanStep::SUMMARY ) ? ExportPlan::read( $work, FileScanStep::SUMMARY ) : array();
		return isset( $scanned['group_states'] ) && is_array( $scanned['group_states'] ) ? array_map( 'strval', $scanned['group_states'] ) : array();
	}

	/**
	 * Why the scan did not read each group it did not (Completeness's codes), from its summary.
	 *
	 * @param string $work Work directory.
	 * @return array<string, string>
	 */
	private static function group_reasons( string $work ): array {
		$scanned = ExportPlan::exists( $work, FileScanStep::SUMMARY ) ? ExportPlan::read( $work, FileScanStep::SUMMARY ) : array();
		return isset( $scanned['group_reasons'] ) && is_array( $scanned['group_reasons'] ) ? array_map( 'strval', $scanned['group_reasons'] ) : array();
	}

	/**
	 * The manifest's files.layout: said when the scan says its paths are canonical (a scan made, from its start, by
	 * a version that writes them so), nothing otherwise.
	 *
	 * @param string $work Work directory.
	 * @return array<string, string> array( 'layout' => … ) or an empty array.
	 */
	private static function layout( string $work ): array {
		$scanned = ExportPlan::exists( $work, FileScanStep::SUMMARY ) ? ExportPlan::read( $work, FileScanStep::SUMMARY ) : array();
		return isset( $scanned['layout'] ) && ScanRoots::LAYOUT === $scanned['layout'] ? array( 'layout' => Manifest::LAYOUT_CANONICAL ) : array();
	}

	/**
	 * Where the site has each group, from the scan's summary, for the ones it can be said of as the manifest takes
	 * it (a canonical absolute path): as the site names it, else where that resolves to, else not said.
	 *
	 * @param string $work Work directory.
	 * @return array<string, string>
	 */
	private static function group_sources( string $work ): array {
		$scanned = ExportPlan::exists( $work, FileScanStep::SUMMARY ) ? ExportPlan::read( $work, FileScanStep::SUMMARY ) : array();
		$out     = array();
		foreach ( isset( $scanned['group_sources'] ) && is_array( $scanned['group_sources'] ) ? $scanned['group_sources'] : array() as $group => $path ) {
			foreach ( array( (string) $path, ScanRoots::resolved( (string) $path ) ) as $candidate ) {
				if ( Manifest::is_canonical_dir( $candidate ) ) {
					$out[ (string) $group ] = $candidate;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * The most entries a listing of each listed group's own directory had during the scan, from its summary.
	 *
	 * @param string $work Work directory.
	 * @return array<string, int>
	 */
	private static function root_entries( string $work ): array {
		$scanned = ExportPlan::exists( $work, FileScanStep::SUMMARY ) ? ExportPlan::read( $work, FileScanStep::SUMMARY ) : array();
		// Only what is a count: anything else is "not said", which is not "no entry".
		return isset( $scanned['root_entries'] ) && is_array( $scanned['root_entries'] ) ? array_filter( $scanned['root_entries'], 'is_int' ) : array();
	}

	/**
	 * The manifest's files.groups: how many files of the archive each backed-up content group has, as the audit
	 * counted them (a group without a file: 0). Nothing when the audit did not count by group, or no group is backed up.
	 *
	 * @param array<string, mixed>  $audit  The files audit's final state.
	 * @param string[]              $groups The content groups backed up (the manifest's contents.files).
	 * @param array<string, string> $states  What the scan knows of each group (the summary's group_states).
	 * @param array<string, int>    $entries The most entries a listing of each listed group's own directory had (root_entries).
	 * @param array<string, string> $sources Where the site has each group, for the ones it is said of (group_sources()).
	 * @param array<string, string> $reasons Why each group not read was not (the summary's group_reasons): said of a
	 *                                       group whose state here is UNREAD, when it is one of Completeness's codes.
	 * @return array<string, array<string, array{count: int, state: string, reason?: string, source?: string}>> array( 'groups' => … ) or an empty array.
	 * @throws \RuntimeException When the audit counted files for a group that is not backed up, or whose directory was not read.
	 */
	private static function group_counts( array $audit, array $groups, array $states, array $entries, array $sources = array(), array $reasons = array() ): array {
		if ( ! isset( $audit['groups'] ) || ! is_array( $audit['groups'] ) ) {
			return array();
		}
		$other = array_diff( array_map( 'strval', array_keys( $audit['groups'] ) ), $groups );
		if ( array() !== $other ) {
			throw new \RuntimeException( sprintf( 'The files index holds files of the "%s" content group, which is not part of this backup; the archive cannot be described.', (string) reset( $other ) ) );
		}
		$out = array();
		foreach ( $groups as $group ) {
			$count = isset( $audit['groups'][ $group ] ) ? (int) $audit['groups'][ $group ] : 0;
			// What the scan knows of the group; nothing known is "not read", never "empty".
			$state = isset( $states[ $group ] ) && in_array( $states[ $group ], ScanRoots::STATES, true ) ? (string) $states[ $group ] : ScanRoots::UNREAD;
			// Read, and no file of it in the archive, although its directory had entries (left out by a pattern or
			// in the review, not readable, gone before they were packed, or directories only): the archive does not
			// say what the group held. "Listed" with no file is said only of a directory that had no entry.
			if ( 0 === $count && ScanRoots::LISTED === $state && 0 !== (int) ( $entries[ $group ] ?? -1 ) ) {
				$state = ScanRoots::NOT_ARCHIVED;
			}
			// What the scan says is said by the manifest step only: read back, it is "not said".
			if ( ScanRoots::NOT_ARCHIVED === $state && ( $count > 0 || ! isset( $states[ $group ] ) || ScanRoots::LISTED !== $states[ $group ] ) ) {
				$state = ScanRoots::UNREAD;
			}
			if ( $count > 0 && ScanRoots::LISTED !== $state ) {
				throw new \RuntimeException( sprintf( 'The files index holds files of the "%s" content group, whose directory the scan did not read; the archive cannot be described.', (string) $group ) );
			}
			$out[ (string) $group ] = array(
				'count' => $count,
				'state' => $state,
			);
			if ( ScanRoots::UNREAD === $state && isset( $reasons[ $group ], Completeness::INCOMPLETE[ $reasons[ $group ] ] ) ) {
				$out[ (string) $group ]['reason'] = (string) $reasons[ $group ];
			}
			if ( isset( $sources[ $group ] ) ) {
				$out[ (string) $group ]['source'] = (string) $sources[ $group ];
			}
		}
		// A backup of no group has nothing to count (and an empty list is not the object the manifest's reader takes).
		return array() === $out ? array() : array( 'groups' => $out );
	}

	/**
	 * Phase 2: the content hashes of both index files, one chunk per unit.
	 *
	 * @param JobContext           $context Context.
	 * @param string               $work    Work directory.
	 * @param array<string, mixed> $cursor  Cursor (updated).
	 * @return StepResult|null Progress when the budget is spent, null when the phase is done.
	 * @throws \RuntimeException When an index cannot be read.
	 * @throws WorkLost When the work directory was lost, changed or damaged.
	 */
	private function hash_indexes( JobContext $context, string $work, array &$cursor ) {
		$sources = array(
			'database' => $work . DIRECTORY_SEPARATOR . Manifest::DATABASE_INDEX,
			'files'    => $work . DIRECTORY_SEPARATOR . PackStep::PACKED_INDEX,
		);
		foreach ( $sources as $which => $path ) {
			if ( ! isset( $cursor['indexes'][ $which ] ) ) {
				clearstatcache( true, $path );
				$size = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- reported below.
				if ( ! is_int( $size ) ) {
					throw WorkLost::or_unreadable( $path, sprintf( 'The index %s is missing; the work directory was lost or changed.', basename( $path ) ), sprintf( 'The size of the index %s could not be read.', basename( $path ) ) );
				}
				$cursor['indexes'][ $which ] = array(
					'bytes'  => $size,
					'chunks' => array(),
				);
			}
			$total = ChunkHasher::chunk_count( (int) $cursor['indexes'][ $which ]['bytes'], $this->chunk_bytes );
			$done  = count( $cursor['indexes'][ $which ]['chunks'] );
			while ( $done < $total ) {
				$cursor['indexes'][ $which ]['chunks'][] = ChunkHasher::hash_chunk( $path, $done, $this->chunk_bytes );
				++$done;
				$context->checkpoint( $cursor, 25, __( 'Hashing the indexes', 'wp-checkpoint' ) );
				if ( $done < $total && $context->should_stop() ) {
					return StepResult::progress( $cursor, 25, __( 'Hashing the indexes', 'wp-checkpoint' ) );
				}
			}
		}
		// Every value that reaches the manifest is fixed in a checkpoint before any byte that depends on it is
		// written: the clock behind created_at and the summary entries' mtime is decided here, once.
		$cursor['mtime'] = (int) call_user_func( $this->now );
		$cursor['phase'] = 'prepare';
		$context->checkpoint( $cursor, 28, __( 'Indexes hashed', 'wp-checkpoint' ) );
		return null;
	}

	/**
	 * Container hashes of the sealed volumes that still lack them, one
	 * block per unit; then on to the next phase.
	 *
	 * @param JobContext           $context Context.
	 * @param string               $volumes Volumes directory.
	 * @param string               $base    Archive base name.
	 * @param array<string, mixed> $cursor  Cursor (updated).
	 * @param string               $next    Phase after this one.
	 * @param int                  $percent Progress to report.
	 * @return StepResult|null Progress when the budget is spent, null when the phase is done.
	 */
	private function hash_blocks( JobContext $context, string $volumes, string $base, array &$cursor, string $next, int $percent ) {
		$packer = Packer::open( $volumes, $base, $cursor['packer'], $this->packer_options_with( $context ) );
		try {
			$more = $packer->has_unhashed_blocks();
			while ( $more ) {
				$packer->hash_next_block();
				$cursor['packer'] = $packer->state();
				$more             = $packer->has_unhashed_blocks();
				$context->checkpoint( $cursor, $percent, __( 'Hashing the volumes', 'wp-checkpoint' ) );
				if ( $more && $context->should_stop() ) {
					return StepResult::progress( $cursor, $percent, __( 'Hashing the volumes', 'wp-checkpoint' ) );
				}
			}
		} finally {
			$packer->close();
		}
		$cursor['phase'] = $next;
		$context->checkpoint( $cursor, $percent, __( 'Volumes hashed', 'wp-checkpoint' ) );
		return null;
	}

	/**
	 * Phase 5: the two index files as entries of the last volume, one piece
	 * per unit. A replay finds the entry in progress in the packer state
	 * and continues it from the committed length; an archive a previous
	 * run already finished (and did not checkpoint) is left alone.
	 *
	 * @param JobContext           $context Context.
	 * @param string               $work    Work directory.
	 * @param string               $volumes Volumes directory.
	 * @param string               $base    Archive base name.
	 * @param array<string, mixed> $cursor  Cursor (updated).
	 * @return StepResult|null Progress when the budget is spent, null when the phase is done.
	 */
	private function append_indexes( JobContext $context, string $work, string $volumes, string $base, array &$cursor ) {
		$entries = array(
			Manifest::DATABASE_INDEX => $work . DIRECTORY_SEPARATOR . Manifest::DATABASE_INDEX,
			Manifest::FILES_INDEX    => $work . DIRECTORY_SEPARATOR . PackStep::PACKED_INDEX,
		);
		$names   = array_keys( $entries );
		$count   = count( $names );
		$packer  = Packer::open( $volumes, $base, $cursor['packer'], $this->packer_options_with( $context ) );
		try {
			if ( $packer->already_finished() ) {
				$cursor['entry'] = $count;
			}
			$since = 0;
			while ( (int) $cursor['entry'] < $count ) {
				$name = $names[ (int) $cursor['entry'] ];
				if ( ! $packer->has_open_volume() ) {
					// prepare_finish() sealed the data volume: the summaries get one of their own, created as a
					// unit of its own and checkpointed before anything is written into it.
					$packer->open_volume( (int) filesize( $entries[ $name ] ) );
					$cursor['packer'] = $packer->state();
					$context->checkpoint( $cursor, 45, __( 'Last volume opened', 'wp-checkpoint' ) );
				}
				if ( ! $packer->has_open_entry() ) {
					$packer->add_entry( $entries[ $name ], $name, (int) $cursor['mtime'] );
				}
				$since += $packer->write_piece();
				if ( ! $packer->has_open_entry() ) {
					++$cursor['entry'];
				}
				$cursor['packer'] = $packer->state();
				if ( $context->should_checkpoint( $since ) || ! $packer->has_open_entry() ) {
					$context->checkpoint( $cursor, 50, __( 'Writing the indexes', 'wp-checkpoint' ) );
					$since = 0;
				}
				if ( (int) $cursor['entry'] < $count && $context->should_stop() ) {
					$context->checkpoint( $cursor, 50, __( 'Writing the indexes', 'wp-checkpoint' ) );
					return StepResult::progress( $cursor, 50, __( 'Writing the indexes', 'wp-checkpoint' ) );
				}
			}
			$cursor['packer'] = $packer->state();
		} finally {
			$packer->close();
		}
		$cursor['phase'] = 'finish';
		$context->checkpoint( $cursor, 55, __( 'Indexes written', 'wp-checkpoint' ) );
		return null;
	}

	/**
	 * The packer state to continue from: this step's own cursor once the
	 * prepare phase ran, before that the state the pack step wrote to
	 * packer.state.json (the cursor is wiped between steps).
	 *
	 * @param JobContext $context Context.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the state is missing.
	 */
	private function packer_state( JobContext $context ): array {
		$cursor = $context->cursor();
		if ( isset( $cursor['packer'] ) && is_array( $cursor['packer'] ) && array() !== $cursor['packer'] ) {
			return $cursor['packer'];
		}
		return ExportPlan::read( $context->work_path(), PackStep::STATE );
	}

	/**
	 * Bytes of both index files (from the hash phase).
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return int
	 */
	private function index_bytes( array $cursor ): int {
		$bytes = 0;
		foreach ( array( 'database', 'files' ) as $which ) {
			$bytes += isset( $cursor['indexes'][ $which ]['bytes'] ) ? (int) $cursor['indexes'][ $which ]['bytes'] : 0;
		}
		return $bytes;
	}

	/**
	 * The sealed volumes recorded in the cursor's packer state (for the log).
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return array<int, mixed>
	 */
	private function packer_volumes( array $cursor ): array {
		return isset( $cursor['packer']['sealed'] ) && is_array( $cursor['packer']['sealed'] ) ? $cursor['packer']['sealed'] : array();
	}

	/**
	 * The manifest as JSON, validated by Manifest itself before it leaves.
	 * The volume list is the packer's sealed volumes: for the embedded
	 * copy (assembled before finish()) that is every volume but the one
	 * about to hold it; for the standalone manifest, every volume.
	 *
	 * @param string               $work     Work directory.
	 * @param array<string, mixed> $plan     plan.json.
	 * @param Packer               $packer   Packer (for the volume entries).
	 * @param bool                 $embedded Embedded copy or standalone.
	 * @param array<string, mixed> $cursor   Cursor (audit totals and index hashes).
	 * @return string
	 * @throws \RuntimeException When the manifest does not validate (a writer defect).
	 */
	private function assemble( string $work, array $plan, Packer $packer, bool $embedded, array $cursor ): string {
		$review   = ExportPlan::read( $work, ExportPlan::REVIEW );
		$active   = ExportPlan::effective( $plan, $review );
		$database = ExportPlan::read( $work, DatabaseExportStep::SUMMARY );
		$warnings = array();
		foreach ( array( ExportPlan::PREFLIGHT, FileScanStep::SUMMARY, DatabaseExportStep::SUMMARY, PackStep::SUMMARY ) as $name ) {
			if ( ExportPlan::exists( $work, $name ) ) {
				$data = ExportPlan::read( $work, $name );
				foreach ( isset( $data['warnings'] ) && is_array( $data['warnings'] ) ? $data['warnings'] : array() as $warning ) {
					$warnings[] = (string) $warning;
				}
			}
		}
		foreach ( isset( $review['decisions']['notes'] ) && is_array( $review['decisions']['notes'] ) ? $review['decisions']['notes'] : array() as $note ) {
			$warnings[] = (string) $note;
		}
		$tables = array();
		foreach ( isset( $database['tables'] ) && is_array( $database['tables'] ) ? $database['tables'] : array() as $table ) {
			$tables[] = array(
				'name'   => (string) $table['name'],
				'rows'   => (int) $table['rows'],
				'bytes'  => (int) $table['bytes'],
				'chunks' => (int) $table['chunks'],
				'sha256' => (string) $table['sha256'],
			);
		}
		$document = array(
			'format'            => 'wpcheckpoint-archive',
			'format_version'    => 1,
			'required_features' => array(),
			'kind'              => 'backup',
			'trigger'           => 'manual',
			'created_at'        => gmdate( 'Y-m-d\TH:i:s\Z', (int) $cursor['mtime'] ),
			'generator'         => $this->generator,
			'site'              => $this->site,
			'hashing'           => array(
				'algorithm'          => 'sha256',
				'chunk_bytes'        => $this->chunk_bytes,
				'volume_chunk_bytes' => isset( $this->packer_options['volume_chunk_bytes'] ) ? (int) $this->packer_options['volume_chunk_bytes'] : Manifest::DEFAULT_VOLUME_CHUNK,
			),
			'contents'          => array(
				'database' => array() !== $tables,
				'files'    => $active['groups'],
			),
			'exclusions'        => array_values( array_merge( $active['exclusions'], $active['exclude_paths'] ) ),
			'database'          => array_merge(
				array( 'index' => $this->content_entry( $cursor, 'database', Manifest::DATABASE_INDEX ) ),
				isset( $database['exported'] ) && is_array( $database['exported'] ) ? array( 'exported' => $database['exported'] ) : array(),
				array( 'tables' => $tables )
			),
			'files'             => array_merge(
				array(
					'count' => (int) $cursor['audit']['files']['count'],
					'bytes' => (int) $cursor['audit']['files']['bytes'],
				),
				self::layout( $work ),
				self::group_counts( $cursor['audit']['files'], $active['groups'], self::group_states( $work ), self::root_entries( $work ), self::group_sources( $work ), self::group_reasons( $work ) ),
				array( 'index' => $this->content_entry( $cursor, 'files', Manifest::FILES_INDEX ) ),
				self::entry_lists( $work )
			),
			'volumes'           => $packer->volume_entries(),
			'embedded'          => $embedded,
			'encryption'        => null,
			'warnings'          => array_values( array_unique( $warnings ) ),
		);
		$json     = json_encode( $document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure PHP class.
		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'The manifest could not be encoded.' );
		}
		try {
			return Manifest::from_json( $json )->to_json(); // The reader's rules, before a byte is written.
		} catch ( \InvalidArgumentException $e ) {
			throw new \RuntimeException( 'The manifest the writer assembled does not pass the reader\'s validation (a defect in the backup writer, please report it): ' . $e->getMessage() );
		}
	}

	/**
	 * A content entry ({path, bytes, chunks?, sha256}) for a side index,
	 * from the hashes the hash phase recorded.
	 *
	 * @param array<string, mixed> $cursor     Cursor.
	 * @param string               $which      'database' or 'files'.
	 * @param string               $entry_path Entry name in the archive.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the hashes are not there (a phase ran out of order).
	 */
	private function content_entry( array $cursor, string $which, string $entry_path ): array {
		if ( ! isset( $cursor['indexes'][ $which ]['bytes'], $cursor['indexes'][ $which ]['chunks'] ) ) {
			throw new \RuntimeException( 'The index hashes are missing from the cursor.' );
		}
		$bytes  = (int) $cursor['indexes'][ $which ]['bytes'];
		$chunks = (array) $cursor['indexes'][ $which ]['chunks'];
		$entry  = array(
			'path'  => $entry_path,
			'bytes' => $bytes,
		);
		if ( $bytes > $this->chunk_bytes ) {
			$entry['chunks'] = array_values( $chunks );
			$entry['sha256'] = ChunkHasher::list_hash( $chunks );
		} else {
			$entry['sha256'] = array() === $chunks ? hash( 'sha256', '' ) : (string) $chunks[0];
		}
		return $entry;
	}

	/**
	 * Write the standalone manifest whole (temporary file and rename).
	 *
	 * The rename is not preceded by a lease confirmation: the content is a
	 * function of the cursor (the clock is fixed there before anything is
	 * written) and the volumes, so a run that outlived its lease and renames
	 * late puts the same bytes in the same place; the rename is idempotent.
	 *
	 * @param string $path Path.
	 * @param string $json Manifest JSON.
	 * @return void
	 * @throws TransientFailure When it cannot be written.
	 */
	private function write_standalone( string $path, string $json ): void {
		$tmp     = $path . '.tmp';
		$written = @file_put_contents( $tmp, $json, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a warning would put the path into the error log; failure is thrown.
		if ( false === $written || strlen( $json ) !== $written || ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- see above.
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- best effort.
			throw new TransientFailure( 'The manifest could not be written.' );
		}
	}

	/**
	 * The progress text of the self-check: entries walked out of all, and
	 * the time left once it can be estimated.
	 *
	 * @param array{phase: string, done: int, total: int, seconds_left: int|null, slow: bool} $progress ArchiveVerifier::progress().
	 * @return string
	 */
	private static function check_message( array $progress ): string {
		if ( ArchiveVerifier::PHASE_CONTENTS !== $progress['phase'] || 0 === $progress['total'] ) {
			return __( 'Checking the written archive', 'wp-checkpoint' );
		}
		if ( null !== $progress['seconds_left'] && $progress['slow'] ) {
			/* translators: 1: entries checked, 2: entries in total, 3: minutes left */
			return sprintf( __( 'Checking the written archive: %1$s of %2$s entries, about %3$s minutes left', 'wp-checkpoint' ), number_format_i18n( (int) $progress['done'] ), number_format_i18n( (int) $progress['total'] ), number_format_i18n( (int) ceil( $progress['seconds_left'] / 60 ) ) );
		}
		/* translators: 1: entries checked, 2: entries in total */
		return sprintf( __( 'Checking the written archive: %1$s of %2$s entries', 'wp-checkpoint' ), number_format_i18n( (int) $progress['done'] ), number_format_i18n( (int) $progress['total'] ) );
	}

	/**
	 * Only a clean structure pass is accepted.
	 *
	 * @param VerificationResult $result  Result.
	 * @param JobContext         $context Context (for the log).
	 * @return void
	 * @throws \RuntimeException Otherwise, with the verifier's cleaned report.
	 */
	private function judge( VerificationResult $result, JobContext $context ): void {
		$clean = $this->clean;
		if ( VerificationResult::PASSED_PARTIAL === $result->outcome() && array( VerificationResult::REASON_STRUCTURE ) === $result->partial_reasons() && 0 === $result->findings_total() ) {
			$context->logger()->info( 'Self-check passed', array( 'outcome' => $result->outcome() ) );
			return;
		}
		$report = $result->to_text( $clean );
		$context->logger()->error( 'Self-check failed', array( 'report' => $report ) );
		throw new \RuntimeException( self::SELF_CHECK_PREFIX . ' ' . str_replace( "\n", ' ', $report ) );
	}
}
