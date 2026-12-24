<?php
/**
 * The step that writes the database chunks and the files into the volumes.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Archive\ArchiveVerifier;
use WPCheckpoint\Archive\ChunkHasher;
use WPCheckpoint\Archive\IndexLine;
use WPCheckpoint\Archive\Limits;
use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Archive\Packer;
use WPCheckpoint\Archive\SealRequired;
use WPCheckpoint\Archive\SourceChanged;
use WPCheckpoint\Archive\SourceGone;
use WPCheckpoint\Archive\SourceMoved;
use WPCheckpoint\Files\Exclusions;
use WPCheckpoint\Files\Links;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Support\Paths;
use WPCheckpoint\Support\HostFunctions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages carry archive paths and numbers; the runner stores them through the redactor and the presenter cleans them before display.

/**
 * Drives Archive\Packer over the two indexes in archive order: every line
 * of database.index.jsonl (the chunk files, verified against the hash in
 * the line as they are copied), then every line of files.index.jsonl (the
 * scan's plan). The plan is never modified; what was actually packed goes
 * to files.index.packed.jsonl, one line per finished file with its size,
 * mtime and hashes as packed, and that file is the files index of the
 * archive. A file that is gone or unreadable when its turn comes is left
 * out and counted (pack.summary.json); a file whose size changed is packed
 * as it is now.
 *
 * One unit of work is one content chunk (CHUNK_BYTES of source, PIECES
 * pieces of the packer) or one small deflated entry; the chunk's hash
 * context lives inside the unit. Between units the step checks the
 * budget with the measured cost of the last chunk (see run()), and the
 * cursor moves three committed lengths together: the offset into the plan
 * index, the packed index, the chunk hashes of the file in progress, plus
 * the packer's own state. On resume the packed index and the chunk hashes
 * are cut back to their committed lengths and the packer cuts its volume;
 * a file shorter than its committed length is damage and fails.
 *
 * A file that changes while it is being packed (size, mtime, device or
 * inode differ from the stat taken when its entry began, checked before
 * every chunk and reported by the packer on a short read) is sent back to
 * its index line and judged again from there, at most MAX_RESTARTS times;
 * after that a file that shrank is left out and one that only changed is
 * finished as declared, both with a warning. Before every chunk, the root
 * and the file's place in it are judged as for a file begun, so an entry
 * kept open across ticks is never read through a root that changed. The abort moves the packer's state back to the entry
 * header without touching the volume; the unit ends there and the next
 * one cuts the volume when it opens the packer, so the committed length
 * never exceeds the file.
 */
final class PackStep implements Step {

	const ID           = 'pack';
	const PACKED_INDEX = 'files.index.packed.jsonl';
	const CHUNKS       = 'pack.chunks.jsonl';
	const SUMMARY      = 'pack.summary.json';
	const STATE        = 'packer.state.json';
	const VOLUMES      = 'volumes';
	const MAX_RESTARTS = 3;
	const MAX_LISTED   = 50;

	/**
	 * The files the scan listed that the pack step leaves out, by list of the manifest (Manifest::ENTRY_LISTS), one
	 * JSON string of the path a line: still there and not readable ('unread'); resolving outside their content
	 * directory, under a content directory that leads elsewhere than at the scan, or changing too often to be packed
	 * ('left_out'). One positively gone since the scan is in neither. Appended under a committed length in the cursor
	 * ("<list>_bytes"), cut back to it when a tick starts; the manifest step reads them after the scan's.
	 */
	const LISTS = array(
		'unread'   => 'pack.unread.jsonl',
		'left_out' => 'pack.left_out.jsonl',
	);

	/**
	 * The work directory of this tick (for the lists).
	 *
	 * @var string
	 */
	private $work = '';

	/**
	 * The kind of its unit (a chunk, a file boundary or a phase switch), for
	 * JobContext::may_start_unit().
	 */
	const UNIT = 'pack.unit';

	/**
	 * The prefixes of the roots the scan listed files under (its root_ids), for this tick; null when the scan
	 * summary has no record of them. A line is packed only under the root the scan listed it under: the roots are
	 * resolved again every tick, and where one is gone a line would fall to a shorter prefix and be read there.
	 *
	 * @var string[]|null
	 */
	private $scanned_prefixes = null;

	/**
	 * Scan roots (prefix => absolute path), or null to resolve them from
	 * plan.json and the storage path (the export job).
	 *
	 * @var array<int, array{group: string, path: string, prefix: string}>|null
	 */
	private $roots;

	/**
	 * Packer options (volume size and the like; tests use small values).
	 *
	 * @var array<string, mixed>
	 */
	private $packer_options;

	/**
	 * Content chunk size (the hashing chunk of the manifest).
	 *
	 * @var int
	 */
	private $chunk_bytes;

	/**
	 * Called after every content chunk with the archive path of the file in
	 * progress (tests change files between chunks of one tick with it).
	 *
	 * @var callable|null
	 */
	private $after_chunk;

	/**
	 * The site's directories, when given (in_directories()); null: asked of WordPress (ScanRoots::directories()).
	 *
	 * @var callable|null
	 */
	private $directories = null;

	/**
	 * Called with the archive path and source of a file once it has been judged (its root, its place inside the
	 * root, its identity) and before the packer opens it (tests change the path in between with it): when its entry
	 * is begun (begin_file()), and before each chunk (chunk(); a packer of a new tick opens the file again there).
	 *
	 * @var callable|null
	 */
	private $after_judge = null;

	/**
	 * Cached export finishing time for database entries (per run).
	 *
	 * @var int|null
	 */
	private $database_mtime;

	/**
	 * Constructor.
	 *
	 * @param array<int, array<string, mixed>>|null $roots          Scan roots; null resolves them from the plan (WordPress).
	 * @param array<string, mixed>                  $packer_options Packer options.
	 * @param int                                   $chunk_bytes    Content chunk size.
	 * @param callable|null                         $after_chunk    Test seam, see $after_chunk.
	 * @throws \InvalidArgumentException When the chunk size is not whole pieces.
	 */
	public function __construct( $roots = null, array $packer_options = array(), int $chunk_bytes = Manifest::DEFAULT_CHUNK, $after_chunk = null ) {
		if ( $chunk_bytes <= 0 || ( $chunk_bytes > Packer::PIECE_BYTES && 0 !== $chunk_bytes % Packer::PIECE_BYTES ) ) {
			// A chunk is read as whole pieces (or as one piece when it is smaller than a piece): any other size
			// would hash piece boundaries while the manifest declares chunk boundaries.
			throw new \InvalidArgumentException( sprintf( 'The content chunk size must be at most %d bytes or a multiple of it.', Packer::PIECE_BYTES ) );
		}
		$this->roots          = $roots;
		$this->packer_options = self::packer_options_for( $packer_options, $chunk_bytes );
		$this->chunk_bytes    = $chunk_bytes;
		$this->after_chunk    = is_callable( $after_chunk ) ? $after_chunk : null;
	}

	/**
	 * The step of the export with the site's directories given instead of asked of WordPress (tests: the generated
	 * changes run the export's own scan and pack steps on directories of their own; ScanRoots::resolve_dirs()).
	 *
	 * @param callable             $directories function(): array<string, string>, as FileScanStep::from_plan_in().
	 * @param array<string, mixed> $packer_options Packer options.
	 * @param int                  $chunk_bytes    Content chunk size.
	 * @param callable|null        $after_chunk    Test seam, see $after_chunk.
	 * @param callable|null        $after_judge    Test seam, see $after_judge.
	 * @return PackStep
	 */
	public static function in_directories( callable $directories, array $packer_options = array(), int $chunk_bytes = Manifest::DEFAULT_CHUNK, $after_chunk = null, $after_judge = null ): PackStep {
		$step              = new self( null, $packer_options, $chunk_bytes, $after_chunk );
		$step->directories = $directories;
		$step->after_judge = is_callable( $after_judge ) ? $after_judge : null;
		return $step;
	}

	/**
	 * The packer options with the deflate cap held to the content chunk:
	 * the packer deflates an entry in one piece (Packer::write_piece()),
	 * and one piece is one content chunk here, so an entry that is
	 * deflated must fit a chunk or its chunk list could not be built, and
	 * never more than a reader inflates (Limits::INFLATE_BYTES).
	 * Larger entries are stored and read piece by piece. ManifestStep
	 * opens the packer with the same options.
	 *
	 * @param array<string, mixed> $options     Packer options.
	 * @param int                  $chunk_bytes Content chunk size.
	 * @return array<string, mixed>
	 */
	public static function packer_options_for( array $options, int $chunk_bytes ): array {
		$cap                          = isset( $options['deflate_max_bytes'] ) ? (int) $options['deflate_max_bytes'] : (int) Packer::DEFLATE_MAX_BYTES;
		$options['deflate_max_bytes'] = min( $cap, $chunk_bytes, Limits::INFLATE_BYTES );
		return $options;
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
	 * Pack until the budget is spent or everything is in the volumes.
	 *
	 * @param JobContext $context Context.
	 * @return StepResult
	 * @throws TransientFailure When a work file cannot be written (InsufficientSpace included).
	 * @throws \RuntimeException When the work directory is damaged or a chunk cannot fit a run.
	 */
	public function run( JobContext $context ): StepResult {
		$work       = $context->work_path();
		$this->work = $work;
		$plan       = ExportPlan::read( $work, ExportPlan::PLAN );
		$review     = ExportPlan::read( $work, ExportPlan::REVIEW );
		$active     = ExportPlan::effective( $plan, $review );
		$stored     = $context->cursor();
		$cursor     = $this->cursor( $stored );
		if ( array() !== $stored && ! array_key_exists( 'unread_bytes', $stored ) ) {
			// Begun by a version that kept no lists: what it left out before is in none, so none is said (the summary).
			$cursor['lists_unknown'] = true;
		}
		$volumes = $work . DIRECTORY_SEPARATOR . self::VOLUMES;
		if ( ! is_dir( $volumes ) && ! @mkdir( $volumes, 0700 ) && ! is_dir( $volumes ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a warning would put the path into the error log.
			throw new TransientFailure( 'The volumes directory could not be created.' );
		}
		$base = isset( $plan['base'] ) ? (string) $plan['base'] : '';
		if ( array() === $cursor['packer'] ) {
			$this->check_space( $work, $volumes, $review );
		}
		$packer = Packer::open( $volumes, $base, $cursor['packer'], $this->packer_options_with( $context ) );
		self::cut( $work . DIRECTORY_SEPARATOR . self::PACKED_INDEX, $cursor['packed_bytes'] );
		self::cut( $work . DIRECTORY_SEPARATOR . self::CHUNKS, $cursor['chunks_bytes'] );
		foreach ( self::LISTS as $list => $name ) {
			self::cut( $work . DIRECTORY_SEPARATOR . $name, (int) $cursor[ $list . '_bytes' ] );
		}
		if ( null === $this->roots && array() !== $active['groups'] ) {
			// The roots are resolved now: the scan must have listed the files under the paths these roots have. An
			// export with files has a scan summary: one that cannot be read stops the step, as any work file.
			$scanned = ExportPlan::read( $work, FileScanStep::SUMMARY );
			FileScanStep::require_layout( $scanned['layout'] ?? null );
		} else {
			$scanned = ExportPlan::exists( $work, FileScanStep::SUMMARY ) ? ExportPlan::read( $work, FileScanStep::SUMMARY ) : array();
		}
		$root_ids = isset( $scanned['root_ids'] ) && is_array( $scanned['root_ids'] ) ? array_map( 'strval', $scanned['root_ids'] ) : null;
		$then     = isset( $scanned['group_sources'] ) && is_array( $scanned['group_sources'] ) ? array_map( 'strval', $scanned['group_sources'] ) : null;
		$abspath  = defined( 'ABSPATH' ) ? (string) ABSPATH : '';
		$found    = $this->roots;
		$now      = null;
		if ( null === $this->roots ) {
			$dirs = null === $this->directories ? ScanRoots::directories() : (array) call_user_func( $this->directories );
			clearstatcache( true ); // The roots resolved from where links lead now, as judged() then compares them.
			$resolved = ScanRoots::resolve_dirs( $dirs, $active['groups'], $context->storage_path() );
			$found    = self::scanned_roots( $resolved['roots'] );
			$now      = $resolved['sources'];
			if ( null !== $this->directories ) {
				$abspath = (string) ( $dirs['abspath'] ?? '' );
			}
		}
		$nodes                  = isset( $scanned['root_nodes'] ) && is_array( $scanned['root_nodes'] ) ? array_map( 'strval', $scanned['root_nodes'] ) : array();
		$roots                  = self::judged( $found, $root_ids, $abspath, $then, $now, array_map( 'strval', (array) $cursor['moved_roots'] ), $nodes );
		$this->scanned_prefixes = null === $root_ids ? null : array_map( 'strval', array_keys( $root_ids ) );
		$exclusions             = new Exclusions( $active['exclusions'], array() );
		$since                  = 0;
		$budget                 = $context->budget()->seconds;

		try {
			while ( 'done' !== $cursor['phase'] ) {
				if ( ! $context->may_start_unit( self::UNIT ) ) {
					// The next chunk would not fit what is left: end the tick here rather than mid-chunk.
					$context->checkpoint( $this->store( $cursor, $packer ), $this->percent( $cursor ), $this->message( $cursor ) );
					return StepResult::progress( $this->store( $cursor, $packer ), $this->percent( $cursor ), $this->message( $cursor ) );
				}
				$started = $context->elapsed();
				$bytes   = $this->unit( $context, $work, $active, $roots, $exclusions, $packer, $cursor );
				$cost    = $context->elapsed() - $started;
				$since  += $bytes;
				// Only a unit that moved bytes, or read a chunk it then restarted, says what the next one will cost: a file
				// boundary, a phase switch, a seal or a new volume is told as costing nothing (so a run of them is not a
				// kind never measured, and none of them raises the measure of a chunk).
				$context->unit_took( self::UNIT, $bytes > 0 || ! empty( $cursor['restarted'] ) ? $cost : 0.0 );
				if ( $bytes > 0 ) {
					if ( $cost > $budget ) {
						throw new \RuntimeException( sprintf( 'Disk throughput is too low for a backup here: one %d MB chunk took %d seconds, more than the %d-second time budget of a single run.', (int) ( $this->chunk_bytes / 1048576 ), (int) ceil( $cost ), $budget ) );
					}
				}
				if ( 'done' === $cursor['phase'] ) {
					break;
				}
				if ( $cursor['restarted'] ) {
					// The packer state points back at the entry header; the volume is cut when the next unit opens it.
					$cursor['restarted'] = false;
					$context->checkpoint( $this->store( $cursor, $packer ), $this->percent( $cursor ), $this->message( $cursor ) );
					return StepResult::progress( $this->store( $cursor, $packer ), $this->percent( $cursor ), $this->message( $cursor ) );
				}
				if ( $context->should_checkpoint( $since ) ) {
					$context->checkpoint( $this->store( $cursor, $packer ), $this->percent( $cursor ), $this->message( $cursor ) );
					$since = 0;
				}
				if ( $context->should_stop() ) {
					return StepResult::progress( $this->store( $cursor, $packer ), $this->percent( $cursor ), $this->message( $cursor ) );
				}
			}
			// The manifest step continues from this packer state (the cursor is wiped between steps).
			ExportPlan::write( $work, self::STATE, $packer->state() );
		} finally {
			$packer->close();
		}
		$this->write_summary( $work, $cursor );
		$context->logger()->info(
			'Pack finished',
			array(
				'files'   => $cursor['files'],
				'skipped' => $cursor['skipped']['count'],
				'changed' => $cursor['changed']['count'],
			)
		);
		return StepResult::done( $this->message( $cursor ) );
	}

	/**
	 * Nothing to do: volumes in progress live in the work directory, which
	 * the engine removes; no tables or external resources.
	 *
	 * @param JobContext $context Context.
	 * @return void
	 */
	public function cleanup( JobContext $context ): void {
		unset( $context );
	}

	/**
	 * One unit: a database chunk file, one content chunk of a file, or one
	 * container block to hash.
	 *
	 * @param JobContext                       $context Context.
	 * @param string                           $work    Work directory.
	 * @param array<string, mixed>             $active  Effective plan.
	 * @param array<int, array<string, mixed>> $roots      Scan roots.
	 * @param Exclusions                       $exclusions Glob exclusions of the plan.
	 * @param Packer                           $packer     Packer.
	 * @param array<string, mixed>             $cursor     Cursor (updated).
	 * @return int Bytes handled.
	 * @throws \RuntimeException When a database chunk is missing or does not hash to its index line.
	 * @throws WorkLost When the work directory was lost, changed or damaged.
	 */
	private function unit( JobContext $context, string $work, array $active, array $roots, Exclusions $exclusions, Packer $packer, array &$cursor ): int {
		if ( 'database' === $cursor['phase'] ) {
			$line = self::line_at( $work . DIRECTORY_SEPARATOR . Manifest::DATABASE_INDEX, $cursor['offset'] );
			if ( null === $line ) {
				$cursor['phase']  = 'files';
				$cursor['offset'] = 0;
				return 0;
			}
			$data   = IndexLine::database( $line['text'], $this->chunk_bytes );
			$source = $work . DIRECTORY_SEPARATOR . DatabaseExportStep::DIR . DIRECTORY_SEPARATOR . basename( $data['p'] );
			clearstatcache( true, $source );
			$size = is_file( $source ) ? @filesize( $source ) : ( WorkLost::absent( $source ) ? -1 : false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- reported below.
			if ( false === $size ) {
				throw new \RuntimeException( sprintf( 'Database chunk %s could not be looked at.', $data['p'] ) );
			}
			if ( $size !== $data['b'] ) {
				throw new WorkLost( sprintf( 'Database chunk %s is missing or not %d bytes; the work directory was lost or changed.', $data['p'], $data['b'] ) );
			}
			if ( $this->make_room( $context, $packer, $cursor, $data['b'] ) ) {
				return 0;
			}
			$packer->add_entry( $source, $data['p'], $this->database_mtime( $work ) );
			$hash = hash_init( 'sha256' );
			while ( $packer->write_piece(
				null,
				static function ( string $bytes ) use ( $hash ): void {
					hash_update( $hash, $bytes );
				}
			) > 0 ) {
				continue;
			}
			if ( hash_final( $hash ) !== $data['h'] ) {
				throw new WorkLost( sprintf( 'Database chunk %s does not hash to what its index line records; the work directory was lost or changed.', $data['p'] ) );
			}
			$cursor['offset'] = $line['next'];
			++$cursor['entries'];
			return $data['b'];
		}

		if ( 'files' === $cursor['phase'] ) {
			if ( null === $cursor['file'] ) {
				return $this->begin_file( $context, $work, $active, $roots, $exclusions, $packer, $cursor );
			}
			return $this->chunk( $context, $work, $roots, $packer, $cursor );
		}

		// blocks: the container hashes of the volumes sealed so far.
		if ( $packer->has_unhashed_blocks() ) {
			$packer->hash_next_block();
			return isset( $this->packer_options['volume_chunk_bytes'] ) ? (int) $this->packer_options['volume_chunk_bytes'] : Manifest::DEFAULT_VOLUME_CHUNK;
		}
		$cursor['phase'] = 'done';
		return 0;
	}

	/**
	 * Take the next plan line, skip what is excluded, gone, unreadable or
	 * resolving outside its root, and open the entry for the rest. Returns
	 * without a unit's worth of work when a line was skipped; the caller loops.
	 *
	 * @param JobContext                       $context    Context (for the log).
	 * @param string                           $work       Work directory.
	 * @param array<string, mixed>             $active     Effective plan.
	 * @param array<int, array<string, mixed>> $roots      Scan roots.
	 * @param Exclusions                       $exclusions Glob exclusions of the plan.
	 * @param Packer                           $packer     Packer.
	 * @param array<string, mixed>             $cursor     Cursor (updated).
	 * @return int
	 */
	private function begin_file( JobContext $context, string $work, array $active, array $roots, Exclusions $exclusions, Packer $packer, array &$cursor ): int {
		$line = self::line_at( $work . DIRECTORY_SEPARATOR . Manifest::FILES_INDEX, $cursor['offset'] );
		if ( null === $line ) {
			$cursor['phase'] = 'blocks';
			return 0;
		}
		$data = IndexLine::files( $line['text'], $this->chunk_bytes );
		$p    = $data['p'];
		// A file sent back to its line by restart() (the volume had no room) keeps its restart count and its
		// "finish as it is" decision: MAX_RESTARTS bounds the file, not each attempt at it.
		$pending = isset( $cursor['pending'] ) && is_array( $cursor['pending'] ) && (int) $cursor['pending']['line'] === (int) $cursor['offset'] ? $cursor['pending'] : null;
		if ( ExportPlan::excluded_by_path( $p, $active['exclude_paths'] ) || $exclusions->excludes( $p ) ) {
			++$cursor['excluded'];
			$cursor['offset']  = $line['next'];
			$cursor['pending'] = null;
			return 0;
		}
		$picked = $this->line_root( $roots, $p );
		$root   = $picked['root'];
		// The root itself is judged again (judged()): by the scan's rule, by whether it still leads where it led, and
		// by whether its group still has the path it had. Before anything is looked up through it: a file not found
		// where a changed root leads now is not gone from the site, it is left out with its root.
		if ( $picked['gone'] || ( null !== $root && ! empty( $root['refused'] ) ) ) {
			$this->left_moved( $context, $cursor, $p );
			$cursor['offset']  = $line['next'];
			$cursor['pending'] = null;
			return 0;
		}
		$source = null === $root ? null : self::source_of( array( $root ), $p );
		$vetted = null === $source ? array( 'kind' => 'skipped' ) : self::vet( $root, $source );
		if ( 'moved' === $vetted['kind'] ) {
			$this->root_moved( $context, $cursor, (string) $root['prefix'], $p );
			$cursor['offset']  = $line['next'];
			$cursor['pending'] = null;
			return 0;
		}
		if ( 'ok' !== $vetted['kind'] ) {
			if ( 'outside' === $vetted['kind'] ) {
				// The scan saw a directory; a link put in its place since would take the backup outside the
				// content directory (another site's files on a shared host). Resolved paths only.
				$context->logger()->warning( 'File left out: it resolves outside its content directory', array( 'p' => $p ) );
			}
			$this->left( $cursor, $vetted['kind'], $p, $source );
			$cursor['offset']  = $line['next'];
			$cursor['pending'] = null;
			return 0;
		}
		$stat = $vetted['stat'];
		if ( $this->make_room( $context, $packer, $cursor, (int) $stat['size'] ) ) {
			return 0; // The line is read again by the next unit.
		}
		if ( null !== $this->after_judge ) {
			call_user_func( $this->after_judge, $p, (string) $source );
		}
		try {
			$this->open_entry( $packer, (string) $source, $p, $stat, $cursor, null === $pending ? 0 : (int) $pending['restarts'], (int) $cursor['offset'] );
			if ( null !== $pending && ! empty( $pending['final'] ) ) {
				$cursor['file']['final'] = true;
			}
		} catch ( SourceGone $e ) {
			// Gone between the stat above and the packer's own look: the same outcome as gone before it.
			$this->left( $cursor, 'skipped', $p, $source );
		} catch ( SourceMoved $e ) {
			// Another file than the one judged. Judged again: the file itself replaced under an unchanged root (a copy
			// renamed over it, as editors and deployments save) is judged again from its line, as a restart of it; a
			// root that changed leaves it out with the rest of the root ('moved'); a directory on the way replaced by a
			// link outside leaves it out ('outside').
			$again = self::vet( $root, (string) $source );
			if ( 'ok' === $again['kind'] ) {
				$restarts = ( null === $pending ? 0 : (int) $pending['restarts'] ) + 1;
				if ( $restarts <= self::MAX_RESTARTS ) {
					$context->logger()->info(
						'File replaced while it was being packed; starting it over',
						array(
							'p'       => $p,
							'restart' => $restarts,
						)
					);
					return self::back_to_line( $cursor, (int) $cursor['offset'], $restarts, null !== $pending && ! empty( $pending['final'] ) );
				}
				$context->logger()->warning( 'File replaced again and again while it was being packed; left out', array( 'p' => $p ) );
				$this->left( $cursor, 'unstable', $p );
			} else {
				$this->left_as( $context, $cursor, $again['kind'], (string) $root['prefix'], $p, $source );
			}
		} catch ( SealRequired $e ) {
			// Grown between the stat above and the packer's own (the platform bound): nothing was written and
			// the line is read again; make_room() seals first then. The counts carried so far stay.
			return 0;
		}
		$cursor['offset']  = $line['next'];
		$cursor['pending'] = null;
		return 0;
	}

	/**
	 * Make the packer ready for an entry of this size, one irreversible
	 * transition per unit, checkpointed on both sides: sealing the open
	 * volume when it has no room (before the seal the cursor knows every
	 * entry of the volume, so a crash after the rename is adopted by
	 * Packer::resume(); after it the seal is recorded), and creating the
	 * next volume when none is open. Neither happens as a side effect of
	 * adding the entry, and neither is measured as chunk time.
	 *
	 * @param JobContext           $context Context.
	 * @param Packer               $packer  Packer.
	 * @param array<string, mixed> $cursor  Cursor.
	 * @param int                  $size    Entry size.
	 * @return bool True when a transition was made (the unit is spent; the caller returns).
	 */
	private function make_room( JobContext $context, Packer $packer, array $cursor, int $size ): bool {
		if ( ! $packer->has_open_volume() ) {
			$packer->open_volume( $size );
			$context->checkpoint( $this->store( $cursor, $packer ), $this->percent( $cursor ), $this->message( $cursor ) );
			return true;
		}
		if ( $packer->has_room( $size ) ) {
			return false;
		}
		$context->checkpoint( $this->store( $cursor, $packer ), $this->percent( $cursor ), $this->message( $cursor ) );
		$packer->seal_volume();
		$context->checkpoint( $this->store( $cursor, $packer ), $this->percent( $cursor ), $this->message( $cursor ) );
		return true;
	}

	/**
	 * Add the entry and record its stat.
	 *
	 * @param Packer               $packer   Packer.
	 * @param string               $source   Absolute path.
	 * @param string               $p        Archive path.
	 * @param array<string, mixed> $stat     stat() result.
	 * @param array<string, mixed> $cursor      Cursor (updated).
	 * @param int                  $restarts    Restarts so far.
	 * @param int                  $line_offset Offset of the file's index line (to begin it again when the volume has no room).
	 * @return void
	 */
	private function open_entry( Packer $packer, string $source, string $p, array $stat, array &$cursor, int $restarts, int $line_offset ): void {
		// The packer holds the entry to the file judged (device and inode), at its own stat and at every open.
		$packer->add_entry(
			$source,
			ArchiveVerifier::FILES_PREFIX . $p,
			IndexLine::time( (int) $stat['mtime'] ),
			array(
				'dev' => (int) $stat['dev'],
				'ino' => (int) $stat['ino'],
			)
		);
		$cursor['file']         = array(
			'p'        => $p,
			'line'     => $line_offset,
			'size'     => (int) $stat['size'],
			'mtime'    => (int) $stat['mtime'],
			'dev'      => (int) $stat['dev'],
			'ino'      => (int) $stat['ino'],
			'chunk'    => 0,
			'restarts' => $restarts,
		);
		$cursor['chunks_bytes'] = 0;
	}

	/**
	 * One content chunk of the file in progress. Its root and its place are judged first, as for a file begun
	 * (begin_file()), on every chunk of every tick: an entry kept open across ticks is read through the root as it is
	 * now, and a root changed since leaves the file out with it ('moved'), a file that now resolves outside its root
	 * leaves it out ('outside'). Then the file is checked against the stat its entry began with; a change starts the
	 * entry over from its index line (restart(), bounded), a short read reported by the packer does the same, and a
	 * file the packer finds not to be the one the entry began with (SourceMoved) is judged again (vet()): under an
	 * unchanged root it is the file that was replaced, and it starts over the same way; else it is left out with its
	 * changed root ('moved') or as outside it.
	 *
	 * @param JobContext                       $context Context.
	 * @param string                           $work    Work directory.
	 * @param array<int, array<string, mixed>> $roots   Scan roots.
	 * @param Packer                           $packer  Packer.
	 * @param array<string, mixed>             $cursor  Cursor (updated).
	 * @return int Bytes handled.
	 */
	private function chunk( JobContext $context, string $work, array $roots, Packer $packer, array &$cursor ): int {
		$file   = $cursor['file'];
		$p      = (string) $file['p'];
		$picked = $this->line_root( $roots, $p );
		$root   = $picked['root'];
		if ( $picked['gone'] || ( null !== $root && ! empty( $root['refused'] ) ) ) {
			$this->drop_entry( $packer, $cursor );
			$this->left_moved( $context, $cursor, $p );
			return 0;
		}
		$source = null === $root ? null : self::source_of( array( $root ), $p );
		$vetted = null === $source ? array( 'kind' => 'skipped' ) : self::vet( $root, $source );
		if ( 'moved' === $vetted['kind'] ) {
			$this->drop_entry( $packer, $cursor );
			$this->root_moved( $context, $cursor, (string) $root['prefix'], $p );
			return 0;
		}
		if ( 'outside' === $vetted['kind'] ) {
			$this->drop_entry( $packer, $cursor );
			$context->logger()->warning( 'File left out: it resolves outside its content directory', array( 'p' => $p ) );
			$this->left( $cursor, 'outside', $p );
			return 0;
		}
		$stat = 'ok' === $vetted['kind'] ? $vetted['stat'] : false;
		if ( false !== $stat && ! self::same_identity( $stat, $file ) ) {
			// Inside its root, and another file than the entry began with (another device or inode): judged again
			// from its line, where the packer holds the new entry to it.
			return $this->restart( $context, $packer, $source, $stat, $cursor, 'replaced before chunk ' . ( (int) $file['chunk'] + 1 ) );
		}
		if ( empty( $file['final'] ) ) {
			// Compared with the stat the entry began with; a file already past MAX_RESTARTS is finished as declared.
			$same = false !== $stat && (int) $stat['size'] === (int) $file['size'] && (int) $stat['mtime'] === (int) $file['mtime'];
			if ( ! $same ) {
				return $this->restart( $context, $packer, $source, $stat, $cursor, 'changed before chunk ' . ( (int) $file['chunk'] + 1 ) );
			}
		}
		if ( null !== $this->after_judge ) {
			call_user_func( $this->after_judge, $p, (string) $source );
		}
		$hash  = hash_init( 'sha256' );
		$bytes = 0;
		try {
			$pieces = max( 1, intdiv( $this->chunk_bytes, (int) Packer::PIECE_BYTES ) );
			for ( $i = 0; $i < $pieces; $i++ ) {
				$piece  = $packer->write_piece(
					(int) min( Packer::PIECE_BYTES, $this->chunk_bytes - $bytes ),
					static function ( string $data ) use ( $hash ): void {
						hash_update( $hash, $data );
					}
				);
				$bytes += $piece;
				if ( 0 === $piece || ! $packer->has_open_entry() ) {
					break;
				}
			}
		} catch ( SourceChanged $e ) {
			return $this->restart( $context, $packer, $source, self::fresh_stat( (string) $source ), $cursor, 'shrank during chunk ' . ( (int) $file['chunk'] + 1 ) );
		} catch ( SourceGone $e ) {
			return $this->restart( $context, $packer, $source, false, $cursor, 'vanished during chunk ' . ( (int) $file['chunk'] + 1 ) );
		} catch ( SourceMoved $e ) {
			// The packer opened another file than the entry began with, after the file was judged here; nothing of it
			// was read. Judged again, as at the start of a file: the file itself replaced under an unchanged root starts
			// over from its line (a restart, bounded); a root that changed, or a path now outside it, leaves it out.
			$again = null === $root ? array( 'kind' => 'moved' ) : self::vet( $root, (string) $source );
			if ( 'ok' === $again['kind'] ) {
				return $this->restart( $context, $packer, $source, $again['stat'], $cursor, 'replaced before chunk ' . ( (int) $file['chunk'] + 1 ) );
			}
			if ( 'skipped' === $again['kind'] ) {
				return $this->restart( $context, $packer, $source, false, $cursor, 'vanished before chunk ' . ( (int) $file['chunk'] + 1 ) );
			}
			$this->drop_entry( $packer, $cursor );
			$this->left_as( $context, $cursor, $again['kind'], null === $root ? '' : (string) $root['prefix'], $p, $source );
			return 0;
		}
		if ( null !== $this->after_chunk ) {
			call_user_func( $this->after_chunk, (string) $file['p'], (int) $file['chunk'] );
		}
		if ( $bytes > 0 || 0 === (int) $file['size'] ) {
			$this->append(
				$work . DIRECTORY_SEPARATOR . self::CHUNKS,
				$cursor,
				'chunks_bytes',
				self::encode_line(
					array(
						'i' => (int) $file['chunk'],
						'h' => hash_final( $hash ),
					)
				)
			);
			++$cursor['file']['chunk'];
		}
		if ( ! $packer->has_open_entry() ) {
			$this->finish_file( $work, $cursor );
		}
		return $bytes;
	}

	/**
	 * Start the entry over from a fresh stat, or give the file up.
	 *
	 * @param JobContext                 $context Context.
	 * @param Packer                     $packer  Packer.
	 * @param string|null                $source  Absolute path.
	 * @param array<string, mixed>|false $stat Fresh stat, false when gone.
	 * @param array<string, mixed>       $cursor  Cursor (updated).
	 * @param string                     $how     What was seen (for the log).
	 * @return int
	 */
	private function restart( JobContext $context, Packer $packer, $source, $stat, array &$cursor, string $how ): int {
		$file = $cursor['file'];
		$p    = (string) $file['p'];
		$packer->abort_entry();
		$cursor['chunks_bytes'] = 0;
		$cursor['file']         = null;
		$cursor['restarted']    = true;
		if ( false === $stat || null === $source || ! is_readable( $source ) ) {
			$context->logger()->warning( 'File vanished while it was being packed', array( 'p' => $p ) );
			$this->left( $cursor, 'skipped', $p, $source );
			return 0;
		}
		$restarts = (int) $file['restarts'] + 1;
		if ( $restarts > self::MAX_RESTARTS ) {
			if ( ! empty( $file['final'] ) ) {
				// Already being finished as declared, and its size moved again: a stored entry cannot follow.
				$context->logger()->warning( 'File changed again while it was being packed as it was; left out', array( 'p' => $p ) );
				$this->left( $cursor, 'unstable', $p );
				return 0;
			}
			if ( (int) $stat['size'] < (int) $file['size'] ) {
				// A stored entry declares its size up front; a file that keeps shrinking cannot be finished.
				$context->logger()->warning( 'File changed repeatedly and shrank; left out', array( 'p' => $p ) );
				$this->left( $cursor, 'unstable', $p );
				return 0;
			}
			// It keeps changing without shrinking: finish it as declared now and say so (counted as "changed"
			// when its entry is complete, in finish_file(), so a file sent back to its line is counted once).
			$context->logger()->warning( 'File changed repeatedly; packed as it is now', array( 'p' => $p ) );
			return self::back_to_line( $cursor, (int) $file['line'], $restarts, true );
		}
		$context->logger()->info(
			'File changed while it was being packed; starting it over',
			array(
				'p'       => $p,
				'seen'    => $how,
				'restart' => $restarts,
			)
		);
		return self::back_to_line( $cursor, (int) $file['line'], $restarts, false );
	}

	/**
	 * Send a restarted file back to its index line, with its restart count and its "finish as it is" decision in
	 * cursor['pending']: begin_file() reads the line again and judges everything again (its root, its place, its
	 * identity, the room in the volume) before an entry is begun, and carries both over, so MAX_RESTARTS bounds the
	 * file. An entry is never begun again here: the root or a directory on the way may have changed with the file.
	 *
	 * @param array<string, mixed> $cursor   Cursor (updated).
	 * @param int                  $line     Offset of the file's index line.
	 * @param int                  $restarts Restarts so far, this one included.
	 * @param bool                 $as_is    Finish as declared, without further stat checks.
	 * @return int
	 */
	private static function back_to_line( array &$cursor, int $line, int $restarts, bool $as_is ): int {
		$cursor['offset']  = $line;
		$cursor['pending'] = array(
			'line'     => $line,
			'restarts' => $restarts,
			'final'    => $as_is,
		);
		return 0;
	}

	/**
	 * Abandon the entry in progress (its bytes are cut when the packer opens next, Packer::abort_entry()); the unit
	 * ends with a checkpoint (run(), 'restarted').
	 *
	 * @param Packer               $packer Packer.
	 * @param array<string, mixed> $cursor Cursor (updated).
	 * @return void
	 */
	private function drop_entry( Packer $packer, array &$cursor ): void {
		$packer->abort_entry();
		$cursor['chunks_bytes'] = 0;
		$cursor['file']         = null;
		$cursor['restarted']    = true;
	}

	/**
	 * A file left out because its root changed after the scan (judged(), or found by the packer).
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor (updated).
	 * @param string               $p       Archive path.
	 * @return void
	 */
	private function left_moved( JobContext $context, array &$cursor, string $p ): void {
		$context->logger()->warning( 'File left out: its content directory changed after the scan', array( 'p' => $p ) );
		$this->left( $cursor, 'moved', $p );
	}

	/**
	 * A root found changed after the scan by judging it again when the packer found another file than the one judged
	 * (SourceMoved, then vet() said 'moved'): it counts as changed for the rest of the pack (cursor 'moved_roots',
	 * judged()), and the file is left out with it.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor (updated).
	 * @param string               $prefix  The root's prefix ('' when none).
	 * @param string               $p       Archive path.
	 * @return void
	 */
	private function root_moved( JobContext $context, array &$cursor, string $prefix, string $p ): void {
		if ( '' !== $prefix && ! in_array( $prefix, (array) $cursor['moved_roots'], true ) ) {
			$cursor['moved_roots'][] = $prefix;
		}
		$this->left_moved( $context, $cursor, $p );
	}

	/**
	 * A file left out by what vet() said of it after the packer found another file than the one judged: 'moved' (its
	 * root changed: the rest of the root with it), 'outside' or 'skipped'.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor (updated).
	 * @param string               $kind    What vet() said.
	 * @param string               $prefix  The root's prefix.
	 * @param string               $p       Archive path.
	 * @param string|null          $source  Absolute path.
	 * @return void
	 */
	private function left_as( JobContext $context, array &$cursor, string $kind, string $prefix, string $p, $source ): void {
		if ( 'moved' === $kind ) {
			$this->root_moved( $context, $cursor, $prefix, $p );
			return;
		}
		if ( 'outside' === $kind ) {
			$context->logger()->warning( 'File left out: it resolves outside its content directory', array( 'p' => $p ) );
		}
		$this->left( $cursor, $kind, $p, $source );
	}

	/**
	 * Where a file is now, judged against its root by positive evidence: 'ok' with its stat when it is a readable
	 * regular file, its root still leads where it led at the scan (judged() is once a tick; a root can change between
	 * two files), and its real path is inside the root's real path; 'moved' when the root leads elsewhere now;
	 * 'outside' when the file resolves outside the root; 'skipped' when it is not there or not readable, and the root
	 * has not changed (a file not found where a changed root leads now is 'moved', not gone). The stat is
	 * taken first: a root pointed elsewhere or a directory on the way replaced after it is seen here, or gives the
	 * packer another device and inode than this stat (Packer::add_entry(), and every open, Packer::open_source()), and
	 * nothing of the other file is read.
	 *
	 * @param array<string, mixed> $root   The root (judged()).
	 * @param string               $source The file's path through it.
	 * @return array{kind: string, stat?: array<int|string, int>}
	 */
	private static function vet( array $root, string $source ): array {
		clearstatcache( true ); // Where a link leads now, not where PHP's realpath cache last saw it lead.
		$stat     = self::fresh_stat( $source );
		$readable = false !== $stat && is_readable( $source );
		$path     = rtrim( (string) $root['path'], '/\\' );
		// The root before the file's own result: a file not found where a changed root leads now is not gone.
		if ( ( isset( $root['id'] ) && Links::fingerprint( $path ) !== (string) $root['id'] ) || ( '' !== (string) ( $root['node'] ?? '' ) && ScanRoots::node( $path ) !== (string) $root['node'] ) ) {
			return array( 'kind' => 'moved' );
		}
		if ( ! $readable ) {
			return array( 'kind' => 'skipped' );
		}
		if ( ! Paths::is_inside( $path, $source ) ) {
			return array( 'kind' => 'outside' );
		}
		return array(
			'kind' => 'ok',
			'stat' => $stat,
		);
	}

	/**
	 * Whether a stat is of the file a cursor's entry (or another stat) names: its device and inode (a platform with no
	 * inode, 0: as before the check was made).
	 *
	 * @param array<int|string, mixed> $stat  stat().
	 * @param array<int|string, mixed> $other The entry in the cursor, or another stat.
	 * @return bool
	 */
	private static function same_identity( array $stat, array $other ): bool {
		if ( 0 === (int) ( $other['ino'] ?? 0 ) || 0 === (int) $stat['ino'] ) {
			return true;
		}
		return (int) $stat['ino'] === (int) $other['ino'] && ( ! isset( $other['dev'] ) || (int) $stat['dev'] === (int) $other['dev'] );
	}

	/**
	 * The file's entry is complete: its line goes to the packed index.
	 *
	 * @param string               $work   Work directory.
	 * @param array<string, mixed> $cursor Cursor (updated).
	 * @return void
	 * @throws \RuntimeException When the line cannot be encoded or does not satisfy the index rule.
	 */
	private function finish_file( string $work, array &$cursor ): void {
		$file   = $cursor['file'];
		$hashes = self::read_chunks( $work . DIRECTORY_SEPARATOR . self::CHUNKS, $cursor['chunks_bytes'] );
		$line   = array(
			'p' => $file['p'],
			'b' => (int) $file['size'],
			'm' => IndexLine::time( (int) $file['mtime'] ), // The cursor keeps what stat() gave, to tell a change by.
		);
		if ( (int) $file['size'] > $this->chunk_bytes ) {
			$line['h']  = ChunkHasher::list_hash( $hashes );
			$line['hc'] = $hashes;
		} else {
			$line['h'] = array() === $hashes ? hash( 'sha256', '' ) : $hashes[0];
		}
		$json = json_encode( $line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure PHP class.
		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'A packed index line could not be encoded.' );
		}
		IndexLine::files( $json, $this->chunk_bytes ); // The line must satisfy the reader's rule before it is written.
		$this->append( $work . DIRECTORY_SEPARATOR . self::PACKED_INDEX, $cursor, 'packed_bytes', $json . "\n" );
		$cursor['file']         = null;
		$cursor['chunks_bytes'] = 0;
		++$cursor['files'];
		$cursor['bytes'] += (int) $file['size'];
		if ( ! empty( $file['final'] ) ) {
			self::note( $cursor, 'changed', (string) $file['p'] );
		}
	}

	/**
	 * Append to a file with a committed length in the cursor: the length
	 * moves only after the write succeeded.
	 *
	 * @param string               $path   File.
	 * @param array<string, mixed> $cursor Cursor (updated).
	 * @param string               $key    Cursor key holding the committed length.
	 * @param string               $text   Text.
	 * @return void
	 * @throws TransientFailure When the write fails.
	 */
	private function append( string $path, array &$cursor, string $key, string $text ): void {
		$handle = @fopen( $path, 'c+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a warning would put the path into the error log.
		if ( false === $handle ) {
			throw new TransientFailure( 'A work file could not be opened.' );
		}
		try {
			if ( 0 !== fseek( $handle, (int) $cursor[ $key ] ) ) {
				throw new TransientFailure( 'A work file could not be positioned.' );
			}
			$written = fwrite( $handle, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- stream write of the job's own file.
			if ( false === $written || strlen( $text ) !== $written || ! fflush( $handle ) ) {
				throw new TransientFailure( 'A work file could not be written.' );
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		}
		$cursor[ $key ] += strlen( $text );
	}

	/**
	 * Cut a work file back to its committed length; shorter is damage.
	 *
	 * @param string $path   File.
	 * @param int    $length Committed length.
	 * @return void
	 * @throws TransientFailure When the file cannot be opened or cut.
	 * @throws \RuntimeException When the file is shorter than recorded.
	 * @throws WorkLost When the work directory was lost, changed or damaged.
	 */
	private static function cut( string $path, int $length ): void {
		$handle = @fopen( $path, 'c+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- see above.
		if ( false === $handle ) {
			throw new TransientFailure( 'A work file could not be opened.' );
		}
		try {
			$stat = fstat( $handle );
			$size = is_array( $stat ) ? (int) $stat['size'] : 0;
			if ( $size < $length ) {
				throw new WorkLost( sprintf( 'The work file %s is shorter than its recorded committed length; the work directory was changed or damaged.', basename( $path ) ) );
			}
			if ( $size > $length && ! ftruncate( $handle, $length ) ) {
				throw new TransientFailure( 'A work file could not be cut back.' );
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		}
	}

	/**
	 * The chunk hashes of the file in progress, in order.
	 *
	 * @param string $path   pack.chunks.jsonl.
	 * @param int    $length Committed length.
	 * @return string[]
	 * @throws \RuntimeException When the file is missing or malformed.
	 * @throws WorkLost When the work directory was lost, changed or damaged.
	 */
	private static function read_chunks( string $path, int $length ): array {
		if ( 0 === $length ) {
			return array();
		}
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- see above.
		if ( false === $handle ) {
			throw WorkLost::or_unreadable( $path, 'The chunk hashes of the file in progress are missing; the work directory was lost or changed.', 'The chunk hashes of the file in progress could not be opened.' );
		}
		$hashes = array();
		try {
			$read = 0;
			$line = fgets( $handle );
			while ( false !== $line && $read < $length ) {
				$read += strlen( $line );
				$data  = json_decode( rtrim( $line, "\n" ), true );
				if ( ! is_array( $data ) || ! isset( $data['i'], $data['h'] ) || count( $hashes ) !== (int) $data['i'] || ! is_string( $data['h'] ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $data['h'] ) ) {
					throw new WorkLost( 'The chunk hashes of the file in progress are malformed; the work directory was changed or damaged.' );
				}
				$hashes[] = $data['h'];
				$line     = fgets( $handle );
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		}
		return $hashes;
	}

	/**
	 * The line starting at a byte offset of an index, and the offset after it.
	 *
	 * @param string $path   Index file.
	 * @param int    $offset Offset.
	 * @return array{text: string, next: int}|null Null at the end.
	 * @throws \RuntimeException When the index cannot be read.
	 * @throws WorkLost When the work directory was lost, changed or damaged.
	 */
	private static function line_at( string $path, int $offset ) {
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- see above.
		if ( false === $handle ) {
			throw WorkLost::or_unreadable( $path, sprintf( 'The index %s is missing; the work directory was lost or changed.', basename( $path ) ), sprintf( 'The index %s could not be opened.', basename( $path ) ) );
		}
		try {
			if ( 0 !== fseek( $handle, $offset ) ) {
				throw new \RuntimeException( 'An index could not be positioned.' );
			}
			$line = fgets( $handle, IndexLine::MAX_LINE_BYTES + 2 );
			while ( is_string( $line ) && '' === trim( $line ) ) {
				$offset += strlen( $line );
				$line    = fgets( $handle, IndexLine::MAX_LINE_BYTES + 2 );
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		}
		if ( ! is_string( $line ) ) {
			return null;
		}
		return array(
			'text' => rtrim( $line, "\r\n" ),
			'next' => $offset + strlen( $line ),
		);
	}

	/**
	 * Before the first volume: the whole archive must fit, now with the
	 * database's exported size instead of the review's estimate (the chunks
	 * are on disk already; their copies in the volumes are not). Unknown free
	 * space does not block; the packer still checks before every volume.
	 *
	 * @param string               $work    Work directory.
	 * @param string               $volumes Volumes directory.
	 * @param array<string, mixed> $review  review.json.
	 * @return void
	 * @throws \RuntimeException When the archive would not fit.
	 */
	private function check_space( string $work, string $volumes, array $review ): void {
		$reader = isset( $this->packer_options['disk_free'] ) && is_callable( $this->packer_options['disk_free'] ) ? $this->packer_options['disk_free'] : array( HostFunctions::class, 'disk_free_space' );
		$free   = call_user_func( $reader, $volumes );
		if ( ! is_int( $free ) && ! is_float( $free ) ) {
			return;
		}
		$scan     = ExportPlan::exists( $work, FileScanStep::SUMMARY ) ? ExportPlan::read( $work, FileScanStep::SUMMARY ) : array();
		$summary  = ExportPlan::exists( $work, DatabaseExportStep::SUMMARY ) ? ExportPlan::read( $work, DatabaseExportStep::SUMMARY ) : array();
		$database = 0.0;
		foreach ( isset( $summary['tables'] ) && is_array( $summary['tables'] ) ? $summary['tables'] : array() as $table ) {
			$database += (float) ( is_array( $table ) ? ( $table['bytes'] ?? 0 ) : 0 );
		}
		$files  = ExportPlan::planned_files( $scan, $review );
		$needed = ExportPlan::required_bytes( $files['bytes'], $files['count'], $database, true );
		if ( (float) $free < $needed ) {
			throw new \RuntimeException( sprintf( 'Not enough free disk space to pack this backup: %1$d MB free in the storage directory, about %2$d MB needed for the archive (%3$d MB of files, %4$d MB of exported database). Free up space, or leave large directories or tables out. Failed backup jobs keep their work files for %5$d days so that they can be retried; they take space too until then.', (int) ( $free / 1048576 ), (int) ceil( $needed / 1048576 ), (int) ( $files['bytes'] / 1048576 ), (int) ceil( $database / 1048576 ), (int) ( JobRepository::WORK_RETENTION_SECONDS / 86400 ) ) );
		}
	}

	/**
	 * The modification time recorded for database chunk entries: the
	 * export's finishing time from database.summary.json, the same on every
	 * replay (a chunk file rewritten by a retried export would carry a new
	 * mtime and change the archive's bytes).
	 *
	 * @param string $work Work directory.
	 * @return int
	 */
	private function database_mtime( string $work ): int {
		if ( null === $this->database_mtime ) {
			$summary              = ExportPlan::exists( $work, DatabaseExportStep::SUMMARY ) ? ExportPlan::read( $work, DatabaseExportStep::SUMMARY ) : array();
			$stamp                = isset( $summary['exported']['finished_at'] ) ? strtotime( (string) $summary['exported']['finished_at'] ) : false;
			$this->database_mtime = false === $stamp ? 0 : $stamp;
		}
		return $this->database_mtime;
	}

	/**
	 * The roots of ScanRoots::resolve() that are scanned: without the mark roots of groups with no directory to scan.
	 *
	 * @param array<int, array<string, mixed>> $roots Roots.
	 * @return array<int, array<string, mixed>>
	 */
	private static function scanned_roots( array $roots ): array {
		return array_values(
			array_filter(
				$roots,
				static function ( array $root ): bool {
					return ! isset( $root['mark'] ); // A group with no directory to scan has no file to pack.
				}
			)
		);
	}

	/**
	 * The roots, each marked 'refused' when it changed after the scan: the scan's judgement of a root
	 * (Files\Links::root_verdict()) no longer lets it be scanned; it no longer leads where it led at the scan (a link
	 * pointed elsewhere since, or a directory replaced by a link); its group is given another path than at the scan
	 * (WordPress reports another directory for it); or the packer found a file under it that was not the one checked
	 * and the root, judged again then (vet()), had changed (cursor 'moved_roots'). Judged once per tick, where the scan
	 * judged once per root; every line of such a root left is left out as 'moved'. Paths are compared by place
	 * (ScanRoots::place()), after the realpath cache is cleared.
	 *
	 * @param array<int, array<string, mixed>> $roots   Roots.
	 * @param array<string, string>|null       $ids     Prefix => Links::fingerprint() at the scan; null when the scan
	 *                                                  summary predates them (no comparison then).
	 * @param string                           $abspath The WordPress directory.
	 * @param array<string, string>|null       $then    Group => the path the scan was given for it (its summary's
	 *                                                  group_sources); null: not compared.
	 * @param array<string, string>|null       $now     Group => the path given now; null: not compared (roots given).
	 * @param string[]                         $moved   Prefixes of roots found changed by the packer this pack.
	 * @param array<string, string>            $nodes   Prefix => ScanRoots::node() at the scan ('' or none: not
	 *                                                  compared), given to each root for vet(): a directory
	 *                                                  replaced by another at the same path.
	 * @return array<int, array<string, mixed>>
	 */
	private static function judged( array $roots, $ids, string $abspath, $then = null, $now = null, array $moved = array(), array $nodes = array() ): array {
		clearstatcache( true ); // Where links lead now, not where the realpath cache of a long-lived process last saw.
		foreach ( $roots as $i => $root ) {
			$path    = rtrim( (string) $root['path'], '/\\' );
			$prefix  = (string) $root['prefix'];
			$group   = (string) ( $root['group'] ?? '' );
			$verdict = Links::root_verdict( $path, $abspath, isset( $root['skip'] ) ? (array) $root['skip'] : array(), null, isset( $root['hold'] ) ? (array) $root['hold'] : array() );
			$changed = null !== $ids && isset( $ids[ $prefix ] ) && Links::fingerprint( $path ) !== (string) $ids[ $prefix ];
			// By place (ScanRoots::place()), not spelling: a pack run from WP-CLI after a scan in a web request.
			if ( null !== $then && null !== $now && isset( $then[ $group ] ) && ScanRoots::place( (string) ( $now[ $group ] ?? '' ) ) !== ScanRoots::place( $then[ $group ] ) ) {
				$changed = true;
			}
			$roots[ $i ]['refused'] = '' !== $verdict['refusal'] || $changed || in_array( $prefix, $moved, true ) || ( isset( $root['refuse'] ) && '' !== (string) $root['refuse'] );
			// Where it led at the scan, and which directory that was, for every file judged under it (vet()): the root
			// can change within a tick. The directory's identity is compared there only: vet() compares it before
			// every file and every chunk, and leaves the file out as 'moved' with the rest of the root.
			$roots[ $i ]['id']   = null !== $ids && isset( $ids[ $prefix ] ) ? (string) $ids[ $prefix ] : null;
			$roots[ $i ]['node'] = (string) ( $nodes[ $prefix ] ?? '' );
		}
		return $roots;
	}

	/**
	 * The root that packs an archive path, the same in every phase of a file: only the root the scan listed it
	 * under (the longest of the scan's prefixes that holds it, when the scan recorded them), and should two roots
	 * be given with that prefix, the one not refused (ScanRoots::resolve() gives each group a prefix of its own). A root
	 * with a shorter prefix never stands in: it is another directory. 'gone': the scan's root is not among the
	 * roots any more.
	 *
	 * @param array<int, array<string, mixed>> $roots Roots (judged()).
	 * @param string                           $p     Archive path.
	 * @return array{root: array<string, mixed>|null, gone: bool}
	 */
	private function line_root( array $roots, string $p ): array {
		$candidates = $roots;
		if ( null !== $this->scanned_prefixes ) {
			$scanned = self::scanned_prefix( $this->scanned_prefixes, $p );
			if ( '' !== $scanned ) {
				$candidates = array_values(
					array_filter(
						$roots,
						static function ( array $root ) use ( $scanned ): bool {
							return (string) $root['prefix'] === $scanned;
						}
					)
				);
				if ( array() === $candidates ) {
					return array(
						'root' => null,
						'gone' => true,
					);
				}
			}
		}
		$root = self::root_of( $candidates, $p );
		if ( null !== $root && ! empty( $root['refused'] ) ) {
			foreach ( $candidates as $other ) {
				if ( (string) $other['prefix'] === (string) $root['prefix'] && empty( $other['refused'] ) ) {
					$root = $other;
					break;
				}
			}
		}
		return array(
			'root' => $root,
			'gone' => false,
		);
	}

	/**
	 * The prefix of the root the scan listed an archive path under: the longest of the scan's prefixes that holds
	 * it ('' when none does). ScanRoots::resolve() makes that root the only one that lists it: every root skips the
	 * directories of the others and, in the content directory, the entry that has a named group's name without being
	 * that group's directory; each group has a prefix of its own; and no root enters a link below it.
	 *
	 * @param string[] $scanned The scan's root prefixes.
	 * @param string   $p       Archive path.
	 * @return string
	 */
	private static function scanned_prefix( array $scanned, string $p ): string {
		return ScanRoots::prefix_of( $scanned, $p );
	}


	/**
	 * The root an archive path belongs to (ScanRoots::prefix_of(); of two roots with one prefix, the first).
	 *
	 * @param array<int, array<string, mixed>> $roots Roots.
	 * @param string                           $p     Archive path.
	 * @return array<string, mixed>|null
	 */
	private static function root_of( array $roots, string $p ) {
		$prefix = ScanRoots::prefix_of( array_column( $roots, 'prefix' ), $p );
		if ( '' === $prefix ) {
			return null;
		}
		foreach ( $roots as $root ) {
			if ( (string) $root['prefix'] === $prefix ) {
				return $root;
			}
		}
		return null;
	}

	/**
	 * The absolute path of an archive path under the roots (the root by root_of()).
	 *
	 * @param array<int, array<string, mixed>> $roots Roots.
	 * @param string                           $p     Archive path.
	 * @return string|null
	 */
	private static function source_of( array $roots, string $p ) {
		$root = self::root_of( $roots, $p );
		if ( null === $root ) {
			return null;
		}
		$prefix = (string) $root['prefix'];
		return rtrim( (string) $root['path'], '/\\' ) . ( $p === $prefix ? '' : '/' . substr( $p, strlen( $prefix ) + 1 ) );
	}

	/**
	 * A stat that bypasses PHP's cache (a change within the same request must be seen).
	 *
	 * @param string $path Path.
	 * @return array<string, mixed>|false
	 */
	private static function fresh_stat( string $path ) {
		clearstatcache( true, $path );
		if ( is_link( $path ) || ! is_file( $path ) ) {
			return false;
		}
		$stat = @stat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a vanished file is reported by the caller.
		return is_array( $stat ) ? $stat : false;
	}

	/**
	 * One warning per kind of left-out or doubtful file, however many
	 * there are: the count, the first MAX_LISTED paths, and how many more.
	 * The manifest caps its warnings (Manifest::MAX_WARNINGS); a busy site
	 * must not fail at the very end for having too many.
	 *
	 * @param array<string, mixed> $cursor Final cursor.
	 * @return string[]
	 */
	private static function warnings( array $cursor ): array {
		$texts = array(
			'skipped'  => '%d files listed by the scan were missing or unreadable when they were packed and are not in the backup: %s',
			'unstable' => '%d files changed repeatedly while they were being packed and are not in the backup: %s',
			'changed'  => '%d files were modified while they were being packed; their content in the backup may be inconsistent: %s',
			'outside'  => '%d files resolve outside their content directory (through a link) and are not in the backup: %s',
			'moved'    => '%d files are not in the backup because their content directory changed after the files were listed (it was moved, pointed elsewhere, given another path, or no longer allowed): %s',
		);
		$out   = array();
		foreach ( $texts as $kind => $text ) {
			$count = (int) $cursor[ $kind ]['count'];
			if ( $count <= 0 ) {
				continue;
			}
			$listed = (array) $cursor[ $kind ]['listed'];
			$more   = $count - count( $listed );
			$out[]  = sprintf( $text, $count, implode( ', ', $listed ) . ( $more > 0 ? sprintf( ' and %d more', $more ) : '' ) );
		}
		return $out;
	}

	/**
	 * A JSONL line that will be read back: encoding failure is thrown, never a partial line.
	 *
	 * @param array<string, mixed> $data Line data.
	 * @return string With its newline.
	 * @throws \RuntimeException When it cannot be encoded.
	 */
	private static function encode_line( array $data ): string {
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure PHP class.
		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'A work file line could not be encoded.' );
		}
		return $json . "\n";
	}

	/**
	 * Count a file under a kind and keep the first MAX_LISTED paths.
	 *
	 * @param array<string, mixed> $cursor Cursor (updated).
	 * @param string               $kind   'skipped' or 'changed'.
	 * @param string               $p      Archive path.
	 * @return void
	 */
	private static function note( array &$cursor, string $kind, string $p ): void {
		++$cursor[ $kind ]['count'];
		if ( count( $cursor[ $kind ]['listed'] ) < self::MAX_LISTED ) {
			$cursor[ $kind ]['listed'][] = $p;
		}
	}

	/**
	 * A file the scan listed and the backup does not hold: noted under its kind (note()), and put in the manifest's
	 * list it belongs to (LISTS): 'outside', 'moved' and 'unstable' are left out; 'skipped' is not readable unless its
	 * source is positively gone (then the site no longer has it: in no list), by positive evidence only.
	 *
	 * @param array<string, mixed> $cursor Cursor (updated).
	 * @param string               $kind   'skipped', 'outside', 'moved' or 'unstable'.
	 * @param string               $p      Archive path.
	 * @param string|null          $source Where it was read from ('skipped'; null when no root has it).
	 * @return void
	 * @throws TransientFailure When the list cannot be written.
	 * @throws \RuntimeException When the path cannot be encoded.
	 */
	private function left( array &$cursor, string $kind, string $p, $source = null ): void {
		self::note( $cursor, $kind, $p );
		if ( 'skipped' === $kind ) {
			$list = null !== $source && Paths::positively_gone( (string) $source ) ? '' : 'unread';
		} else {
			$list = 'left_out';
		}
		if ( '' === $list ) {
			return;
		}
		$json = json_encode( $p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure PHP class.
		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'A path not in the backup could not be encoded.' );
		}
		// The bytes first, then the committed length (append()), then the count: a replay cuts the file back.
		$this->append( $this->work . DIRECTORY_SEPARATOR . self::LISTS[ $list ], $cursor, $list . '_bytes', $json . "\n" );
		++$cursor[ $list . '_count' ];
	}

	/**
	 * The cursor with defaults.
	 *
	 * @param array<string, mixed> $cursor Stored cursor.
	 * @return array<string, mixed>
	 */
	private function cursor( array $cursor ): array {
		return array_merge(
			array(
				'phase'          => 'database',
				'offset'         => 0,
				'packed_bytes'   => 0,
				'chunks_bytes'   => 0,
				'file'           => null,
				'packer'         => array(),
				'entries'        => 0,
				'files'          => 0,
				'bytes'          => 0,
				'excluded'       => 0,
				'skipped'        => array(
					'count'  => 0,
					'listed' => array(),
				),
				'changed'        => array(
					'count'  => 0,
					'listed' => array(),
				),
				'unstable'       => array(
					'count'  => 0,
					'listed' => array(),
				),
				'outside'        => array(
					'count'  => 0,
					'listed' => array(),
				),
				'moved'          => array(
					'count'  => 0,
					'listed' => array(),
				),
				// The prefixes of the roots the packer found a file under that was not the one judged (root_moved()).
				'moved_roots'    => array(),
				'restarted'      => false,
				'pending'        => null,
				// The lists of files left out (LISTS): committed length and count of each.
				'unread_bytes'   => 0,
				'unread_count'   => 0,
				'left_out_bytes' => 0,
				'left_out_count' => 0,
			),
			$cursor
		);
	}

	/**
	 * The cursor to persist: the packer's state included.
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @param Packer               $packer Packer.
	 * @return array<string, mixed>
	 */
	private function store( array $cursor, Packer $packer ): array {
		$cursor['packer'] = $packer->state();
		return $cursor;
	}

	/**
	 * Coarse progress: phase, then files done.
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return int
	 */
	private function percent( array $cursor ): int {
		switch ( $cursor['phase'] ) {
			case 'database':
				return 5;
			case 'files':
				return 10;
			case 'blocks':
				return 95;
			default:
				return 100;
		}
	}

	/**
	 * Progress text: counts only.
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @return string
	 */
	private function message( array $cursor ): string {
		return sprintf(
			/* translators: 1: database chunks packed, 2: files packed */
			__( 'Packed %1$s database chunks and %2$s files', 'wp-checkpoint' ),
			number_format_i18n( (int) $cursor['entries'] ),
			number_format_i18n( (int) $cursor['files'] )
		);
	}

	/**
	 * Write pack.summary.json.
	 *
	 * @param string               $work   Work directory.
	 * @param array<string, mixed> $cursor Final cursor.
	 * @return void
	 */
	private function write_summary( string $work, array $cursor ): void {
		$summary = array(
			'entries'  => (int) $cursor['entries'],
			'files'    => (int) $cursor['files'],
			'bytes'    => (int) $cursor['bytes'],
			'excluded' => (int) $cursor['excluded'],
			'skipped'  => $cursor['skipped'],
			'changed'  => $cursor['changed'],
			'unstable' => $cursor['unstable'],
			'outside'  => $cursor['outside'],
			'moved'    => $cursor['moved'],
			'warnings' => self::warnings( $cursor ),
		);
		if ( empty( $cursor['lists_unknown'] ) ) {
			// Each list of files left out: how many, and the length of its file (the manifest step reads them).
			foreach ( array_keys( self::LISTS ) as $list ) {
				$summary[ $list ] = array(
					'count' => (int) $cursor[ $list . '_count' ],
					'bytes' => (int) $cursor[ $list . '_bytes' ],
				);
			}
		}
		ExportPlan::write( $work, self::SUMMARY, $summary );
	}
}
