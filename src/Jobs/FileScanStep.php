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
	 * @param callable      $directories function(): array<string, string>, the directories of ScanRoots::resolve_dirs().
	 * @param int           $chunk_bytes Content chunk size.
	 * @param callable|null $clean       Text cleaner, as from_plan().
	 * @return FileScanStep
	 */
	public static function from_plan_in( callable $directories, int $chunk_bytes = Manifest::DEFAULT_CHUNK, $clean = null ): FileScanStep {
		$step              = self::from_plan( $chunk_bytes, $clean );
		$step->directories = $directories;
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
		if ( $this->from_plan ) {
			$plan                = ExportPlan::read( $context->work_path(), ExportPlan::PLAN );
			$groups              = isset( $plan['groups'] ) && is_array( $plan['groups'] ) ? array_map( 'strval', $plan['groups'] ) : array();
			$resolved            = null === $this->directories ? ScanRoots::resolve( $groups, $context->storage_path() ) : ScanRoots::resolve_dirs( (array) call_user_func( $this->directories ), $groups, $context->storage_path() );
			$this->roots         = $resolved['roots'];
			$this->root_warnings = $resolved['warnings'];
			$this->unscanned     = $resolved['states'];
			$this->sources       = $resolved['sources'];
			$this->exclusions    = new Exclusions( isset( $plan['exclusions'] ) && is_array( $plan['exclusions'] ) ? array_map( 'strval', $plan['exclusions'] ) : array() );
		}
		$cursor = $context->cursor();
		// A scan started here gives its paths the layout of ScanRoots::prefix(), and says so from its first
		// checkpoint on. One a version before that began has lines under that version's paths, and the roots
		// resolved now have other prefixes: it is not gone on with.
		if ( $this->from_plan && array() !== $this->roots && isset( $cursor['scan'] ) && is_array( $cursor['scan'] ) ) {
			self::require_layout( $cursor['scan']['layout'] ?? null );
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
		$scanner = new FileScanner( $this->roots, $this->exclusions, PHP_INT_SIZE, $this->chunk_bytes, $options );
		$since   = 0;
		try {
			while ( empty( $state['done'] ) ) {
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
		$this->write_summary( $context->work_path() . DIRECTORY_SEPARATOR . self::SUMMARY, $state, $legacy ? null : $lengths );
		$this->log_summary( $context, $state );
		return StepResult::done( $this->message( $state ) );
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
