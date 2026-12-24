<?php
/**
 * A restore's preflight for files: where they are staged, and whether this site can take them.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Archive\IndexLine;
use WPCheckpoint\Archive\IndexLineError;
use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Files\NotHeldKinds;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Restore\CannotStage;
use WPCheckpoint\Restore\DirectoryProbe;
use WPCheckpoint\Restore\LinkedTargets;
use WPCheckpoint\Restore\LoaderProbe;
use WPCheckpoint\Restore\NameClashes;
use WPCheckpoint\Restore\OtherEntries;
use WPCheckpoint\Restore\RestoreFiles;
use WPCheckpoint\Restore\StagingLayout;
use WPCheckpoint\Restore\StagingSpace;
use WPCheckpoint\Restore\TargetNames;
use WPCheckpoint\Support\HostFunctions;
use WPCheckpoint\Support\Paths;
use WPCheckpoint\Support\Utf8;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job errors with paths; the presenter cleans them.
// phpcs:disable WordPress.WP.AlternativeFunctions -- files in the job's work directory and the site's directories.
// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would put a path into the error log; failures are reported.

/**
 * Nothing of the backup is written here; the restore stops before any file
 * is staged when a check fails (CannotStage: this site as it is set up;
 * WorkLost: the work directory changed). Seven phases:
 *
 * 1. layout: the site's directories, resolved (ScanRoots::site_directories());
 *    the groups the backup holds are staged, each in the parent of its live
 *    directory (StagingLayout). Refused: a parent that is the root of a
 *    file system, a group directory on, inside or around another, a
 *    group's parent inside the content directory but not the content
 *    directory itself, and a storage directory inside a directory the swap
 *    replaces whole. A group whose directory is not positively this site's
 *    (where it finally is: outside the site's zones, inside another
 *    installation, or not to be told; LinkedTargets) is asked about first:
 *    swapped as usual, or left out (its directory stays as it is). The layout, with the staging
 *    roots' random part and the groups left out, goes to RestoreFiles::STAGING
 *    and never changes.
 * 2. probe: one staging parent per unit (DirectoryProbe): create, write,
 *    rename, remove; how names compare there (TargetNames) and which file
 *    system it is on. A group directory on another file system than its
 *    parent cannot be swapped by rename and is refused.
 * 3. loader: a file is put into the must-use plugins directory the way the
 *    loader will be, and removed (LoaderProbe).
 * 4. index: the files index the check extracted and hashed (RestoreVerifyStep::
 *    index_path()), PAGE_LINES lines or PAGE_BYTES bytes per unit: every path
 *    is mapped (a path that belongs to no group is listed in UNMAPPED and not
 *    restored), its staged path must fit StagingLayout::MAX_PATH_BYTES, its
 *    bytes count for its parent's file system, with StagingSpace::ENTRY_BYTES
 *    for the file and for each directory the path before it is not in
 *    (StagingSpace::entries()), a top-level entry of the
 *    content directory must be on the content directory's file system and
 *    must not hold the storage directory, and its name keys go to the KEYS
 *    buckets (NameClashes). Buckets and UNMAPPED are appended under lengths
 *    committed in the cursor after the bytes are written. Of the top-level
 *    entries of the content directory that the manifest's lists of paths not
 *    in the backup are under (missing_lists()), the ones the backup restores
 *    are noted (the cursor's "tops"): only those are swapped.
 * 5. clashes: one bucket per unit; two paths this site's file system would
 *    put on one file refuse the restore, named.
 * 6. missing: MISSING_PAGE of the paths the manifest says are not in the
 *    backup (files.unread, files.left_out, files.not_held) per unit; the
 *    ones in a directory the restore replaces that this site has, or that
 *    cannot be shown to be gone (judge_page(), MissingPaths), are listed in
 *    MISSING, counted by group (missing_group()). A backup whose manifest has
 *    no files.unread (written before it was) has none.
 * 7. space: each file system must have StagingSpace::required() free; when
 *    free space cannot be read, the user is asked (free_space_unknown).
 *    Asked with it: the paths of no group (UNMAPPED_KIND), the groups the
 *    backup lists no file for (EMPTY_KIND), and the paths the missing phase
 *    found, of the groups the restore replaces as they stand by then
 *    (MISSING_KIND: not a group kept, nor one the question about groups
 *    without files is about).
 *    This is the one step that may ask twice, in two phases: what has to fit
 *    depends on the answer about those directories (a group left out is
 *    not staged), so the two questions cannot be asked at once.
 *
 * The probes create and remove their own entries within one unit; a unit
 * that dies in between is replayed with new names, and what it left is a
 * probe the reaper removes.
 *
 * Known limits: a file system is identified by stat()'s device number, which
 * on Windows is the drive letter's, so a volume mounted into an NTFS folder
 * counts as its drive (the swap's rename would then fail on it, before
 * anything live is changed); TargetNames folds case as mb_strtolower() does,
 * which differs from NTFS and APFS in a few letters (see there).
 */
final class RestoreFilesPreflightStep implements Step {

	const ID = 'restore_files_preflight';

	/**
	 * Index lines per unit ...
	 */
	const PAGE_LINES = 2000;

	/**
	 * ... or index bytes per unit, whichever comes first (a line is at most IndexLine::MAX_LINE_BYTES).
	 */
	const PAGE_BYTES = 1048576;

	/**
	 * Unmapped paths named in the log.
	 */
	const MAX_LISTED = 10;

	/**
	 * Files of this plugin counted for the copy staged into plugins; more is not this plugin.
	 */
	const MAX_PLUGIN_ENTRIES = 20000;

	/**
	 * The question about the backup's paths that belong to no content group (its id starts with this and ends
	 * with their count), and its kind.
	 */
	const UNMAPPED_QUESTION = 'unmapped_paths';

	/**
	 * The question of free space that cannot be read: its id ends with a digest of the places it cannot be read for, so
	 * an answer holds for those places and for no others.
	 */
	const FREE_QUESTION = 'free_space';
	const UNMAPPED_KIND = 'unmapped_paths';

	/**
	 * The question about the groups the backup lists no file for while this site's directory holds some (its id
	 * starts with this and ends with a digest of the groups), and its kind.
	 */
	const EMPTY_QUESTION = 'empty_groups';
	const EMPTY_KIND     = 'empty_groups';

	/**
	 * The question about the paths the backup does not hold that the restore would or may leave missing (MissingPaths)
	 * (its id starts with this and ends with a digest of the paths and of how many the manifest does not name), and its
	 * kind.
	 */
	const MISSING_QUESTION = 'missing_paths';
	const MISSING_KIND     = 'missing_paths';

	/**
	 * Paths of the manifest's lists judged per unit of the missing phase: each a stat, and a listing of its directory
	 * when it is not found (Paths::positively_gone(), reused within the unit) ...
	 */
	const MISSING_PAGE = 250;

	/**
	 * ... a directory listed only when it has at most this many entries (one with more counts as one that cannot be
	 * listed: whether a path is gone from it is not told, and the path counts) ...
	 */
	const MISSING_LISTING_ENTRIES = 10000;

	/**
	 * ... and the unit ends once its listings cost this much, as Paths::positively_gone() reports it: one for each
	 * directory looked at, plus the entries read of it (a directory given up counts what was read of it). A unit costs
	 * under this plus one path's: a look for each directory it climbs past, a look at the one it lists, and that one's
	 * MISSING_LISTING_ENTRIES + 3 entries; and keeps no more names than it read (judge_page();
	 * RestoreFilesPreflightBudgetTest, MissingPagesTest).
	 */
	const MISSING_UNIT_ENTRIES = 20000;

	/**
	 * The group a path is counted under when it cannot be told where on this site it is (a spelling no archive path
	 * has): counted with the paths the manifest does not name.
	 */
	const UNNAMED = '';

	/**
	 * What this step records on the job for the restore's last word (JobContext::record()): the groups kept as
	 * they are (their names, joined by commas), how many paths of the backup were not restored, and whether other
	 * content is restored (1 or 0).
	 */
	const RECORD_KEPT    = 'groups_kept';
	const RECORD_SKIPPED = 'paths_not_restored';
	const RECORD_OTHER   = 'other_content_restored';
	/**
	 * The groups whose directory held something and is replaced by an empty one because the backup read the
	 * group's directory and counts no file for it (their names, joined by commas).
	 */
	const RECORD_EMPTIED = 'groups_emptied';
	/**
	 * How many paths the backup does not hold (MissingPaths says what can be told of them), all of a kind a backup does not hold, a restore
	 * nobody attends went on past as RestoreJob::ACCEPT_NOT_HELD lets it (0 when it did not), and how many of them
	 * the manifest does not name.
	 */
	const RECORD_NOT_HELD         = 'not_held_let_go';
	const RECORD_NOT_HELD_UNNAMED = 'not_held_let_go_unnamed';

	/**
	 * Injected parts (tests): "directories" function(): array<string, string> (group => live directory, resolved
	 * here like ScanRoots's), "free" function( string $dir ): ?int, "random" function(): string, "names"
	 * function( string $parent, TargetNames $probed ): TargetNames, "dev" function( string $path ): ?int (the
	 * file system of a live directory, null when it is not there), "page_lines" int, "at" function( string
	 * $point ): void ("appended": the index unit's bytes are written, its cursor is not; "missing_appended": the same of a
	 * unit of the missing phase; "kept": the staging file is written again without the groups kept, the step has not
	 * ended), "missing_page" int (MISSING_PAGE), "listing_entries" int (MISSING_LISTING_ENTRIES), "missing_unit_entries" int
	 * (MISSING_UNIT_ENTRIES), "plugin_dir" string,
	 * "dir_mode" int, "config_dir" function(): string (the directory of the site's wp-config.php, as found). Not a
	 * test part: "trusted_root" function(): string, the trusted deployment root ('' when none; RestoreJob passes it
	 * from the storage directories' state).
	 *
	 * @var array<string, mixed>
	 */
	private $parts;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $parts See $parts.
	 */
	public function __construct( array $parts = array() ) {
		$this->parts = $parts;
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
	 * Run the phases.
	 *
	 * @param JobContext $context Context.
	 * @return StepResult
	 * @throws CannotStage When this site cannot take the staged files.
	 * @throws WorkLost When the work directory changed.
	 * @throws TransientFailure When a work file cannot be written.
	 */
	public function run( JobContext $context ): StepResult {
		$cursor = array_merge( array( 'phase' => 'layout' ), $context->cursor() );
		$work   = $context->work_path();
		$first  = true;
		if ( 'layout' === $cursor['phase'] ) {
			$cursor = $this->layout( $context );
			if ( $cursor instanceof StepResult ) {
				return $cursor; // The question about content directories that are not positively this site's.
			}
			$context->checkpoint( $cursor, 62, __( 'Checking where the files go', 'wp-checkpoint' ) );
			$first = false; // The layout was this tick's first unit.
		}
		if ( 'index' === $cursor['phase'] && isset( $cursor['entries'] ) ) {
			// Before the staging file is read with it: the record of entries as committed, without what a run that
			// died wrote past that (index() cuts its other files back the same way).
			self::truncate_to( RestoreFiles::path( $work, RestoreFiles::OTHER_ENTRIES ), (int) $cursor['entries'] );
		}
		$staging = self::staging( $work, in_array( $cursor['phase'], array( 'clashes', 'missing', 'space' ), true ) );
		$layout  = self::layout_of( $staging, $context->job() );
		while ( 'probe' === $cursor['phase'] ) {
			if ( ! $first && $context->should_stop() ) {
				return StepResult::progress( $cursor, 63, __( 'Checking where the files go', 'wp-checkpoint' ) );
			}
			$first  = false;
			$cursor = $this->probe( $context, $cursor, $staging, $layout );
		}
		if ( 'loader' === $cursor['phase'] ) {
			if ( ! $first && $context->should_stop() ) {
				return StepResult::progress( $cursor, 64, __( 'Checking where the files go', 'wp-checkpoint' ) );
			}
			$first = false;
			LoaderProbe::run( $staging['groups']['mu-plugins'], $layout->probe_name( '.php' ), array( $context, 'confirm_lease' ), (int) ( $this->parts['dir_mode'] ?? ( defined( 'FS_CHMOD_DIR' ) ? FS_CHMOD_DIR : 0755 ) ) );
			$cursor = self::index_start( $cursor, $staging );
			$context->checkpoint( $cursor, 65, __( 'Reading the backup\'s files', 'wp-checkpoint' ) );
		}
		$judged = in_array( $cursor['phase'], array( 'index', 'clashes', 'missing', 'space' ), true );
		if ( $judged && ( ! isset( $cursor['mapped'] ) || ! isset( $cursor[ 'index' === $cursor['phase'] ? 'spelled' : 'counted' ] ) || ! isset( $cursor['tops'] ) || ( 'space' === $cursor['phase'] && ! isset( $cursor['missing'] ) ) ) ) {
			// A cursor an earlier version wrote: it did not count the files of each group, which the last phase
			// decides by, did not compare the counts with the manifest's, or did not note the entries of the content
			// directory the paths not in the backup are under, nor judge those paths. The index is read again from its
			// start.
			$cursor = self::index_start( $cursor, $staging );
			$context->checkpoint( $cursor, 65, __( 'Reading the backup\'s files', 'wp-checkpoint' ) );
		}
		if ( 'index' === $cursor['phase'] ) {
			$result = $this->index( $context, $cursor, $staging, $layout, $first );
			if ( null !== $result ) {
				return $result;
			}
			$first   = false;
			$staging = self::staging( $work ); // With the record of entries as the index phase left it, and held to its length.
		}
		while ( 'clashes' === $cursor['phase'] ) {
			if ( ! $first && $context->should_stop() ) {
				return StepResult::progress( $cursor, 68, __( 'Checking the backup\'s file names', 'wp-checkpoint' ) );
			}
			$first  = false;
			$cursor = $this->clashes( $context, $cursor, $staging );
		}
		while ( 'missing' === $cursor['phase'] ) {
			if ( ! $first && $context->should_stop() ) {
				return StepResult::progress( $cursor, 69, __( 'Checking what the backup does not hold', 'wp-checkpoint' ) );
			}
			$first  = false;
			$cursor = $this->missing( $context, $cursor, $staging );
		}
		if ( ! $first && $context->should_stop() ) {
			return StepResult::progress( $cursor, 69, __( 'Checking the free space', 'wp-checkpoint' ) );
		}
		return $this->space( $context, $cursor, $staging );
	}

	/**
	 * The layout phase: the cursor of the probe phase.
	 *
	 * @param JobContext $context Context.
	 * @return array<string, mixed>|StepResult The cursor of the probe phase, or the question about directories that are not
	 *                                         positively this site's.
	 * @throws CannotStage When the layout cannot be staged and swapped.
	 */
	private function layout( JobContext $context ) {
		$manifest = RestorePreflightStep::manifest( $context->work_path() );
		clearstatcache( true ); // Before anything is resolved: a worker's realpath cache may hold a link as it was.
		$given    = isset( $this->parts['directories'] ) ? array_map( 'strval', (array) call_user_func( $this->parts['directories'] ) ) : ScanRoots::site_directories_as_given();
		$groups   = array_map( array( ScanRoots::class, 'resolved' ), $given );
		$staged   = array_values( array_intersect( StagingLayout::GROUPS, (array) $manifest->to_array()['contents']['files'] ) );
		$left_out = array();
		$linked   = $this->linked( $given, $staged );
		if ( array() !== $linked ) {
			$choice = $this->linked_choice( $context, $linked );
			if ( $choice instanceof StepResult ) {
				return $choice;
			}
			if ( LinkedTargets::EXCLUDE === $choice ) {
				$left_out = array_keys( $linked );
				$staged   = array_values( array_diff( $staged, $left_out ) );
				foreach ( $linked as $group => $why ) {
					$context->logger()->warning(
						'A content group of the backup is not restored: its directory is not positively this site\'s, and the restore was told to leave such groups out; its directory stays as it is',
						array(
							'group'   => $group,
							'target'  => $why['target'],
							'verdict' => $why['verdict'],
						)
					);
				}
			}
		}
		// The storage directory as the job names it and where it is: a swap that moves either breaks the job's
		// way to its own files (a link inside a replaced directory, or a directory reached through a link).
		$real    = realpath( $context->storage_path() );
		$storage = array_values( array_unique( array_filter( array( rtrim( Paths::normalize( $context->storage_path() ), '/' ), false === $real ? '' : rtrim( Paths::normalize( $real ), '/' ) ) ) ) );
		$content = (string) $groups[ StagingLayout::OTHER ];
		$named   = array_diff( StagingLayout::GROUPS, array( StagingLayout::OTHER ) );
		foreach ( $staged as $group ) {
			$live   = (string) $groups[ $group ];
			$parent = StagingLayout::OTHER === $group ? $live : dirname( $live );
			if ( self::is_root( $parent ) ) {
				throw new CannotStage( sprintf( 'The directory %s is at the top of its disk, so the restore has no directory to stage its copy next to. Move it into a directory, then try again.', $live ) );
			}
			if ( StagingLayout::OTHER === $group ) {
				continue;
			}
			if ( self::within( $live, $content ) ) {
				throw new CannotStage( sprintf( 'The directory %1$s is the content directory %2$s or holds it. The restore replaces %1$s whole, which would replace everything else in %2$s with it. Give it a directory of its own, then try again.', $live, $content ) );
			}
			if ( self::within( $content, $parent ) && ! self::within( $parent, $content ) ) {
				throw new CannotStage( sprintf( 'The directory %1$s is inside another directory of %2$s. The restore replaces the entries of %2$s one by one and could not keep that directory apart from the one around it. Move it directly into %2$s (or outside it), then try again.', $live, $content ) );
			}
			foreach ( $named as $other ) {
				if ( $other !== $group && ( self::within( (string) $groups[ $other ], $live ) || self::within( $live, (string) $groups[ $other ] ) ) ) {
					throw new CannotStage( sprintf( 'The directories %1$s and %2$s are one inside the other. The restore replaces each of them whole and cannot do that for nested directories. Move one of them elsewhere, then try again.', $live, (string) $groups[ $other ] ) );
				}
			}
			if ( self::holds( $live, $storage ) ) {
				throw new CannotStage( sprintf( 'The storage directory of WP Checkpoint is inside %s, which the restore replaces whole: the restore\'s own files would be swapped out with it. Set WPCHECKPOINT_STORAGE_DIR to a directory outside it, then start the restore again.', $live ) );
			}
		}
		$random = isset( $this->parts['random'] ) ? (string) call_user_func( $this->parts['random'] ) : StagingLayout::new_random();
		$site   = (array) $manifest->to_array()['site'];
		// A backup whose paths are canonical (the manifest's files.layout) has each group's files under
		// "wp-content/<group>" whatever its site called the directories: nothing of it is read under another name.
		// One written before that is read by its site's name for the content directory, for ever.
		$as_is  = $manifest->canonical_layout();
		$prefix = $as_is ? '' : StagingLayout::content_prefix( (string) ( $site['abspath'] ?? '' ), (string) ( $site['content_dir'] ?? '' ) );
		$apart  = $as_is ? '' : StagingLayout::content_apart( (string) ( $site['abspath'] ?? '' ), (string) ( $site['content_dir'] ?? '' ) );
		$layout = new StagingLayout( $groups, $context->job()->storage_token, $context->job()->id, $random, $storage, $prefix );
		if ( '' !== $apart ) {
			$context->logger()->warning( 'The backup was made where the content directory is under the WordPress directory\'s wp-content; its paths there are not read as a content directory\'s, and the restore asks about them', array( 'name' => $apart ) );
		}
		if ( '' !== $prefix ) {
			$context->logger()->info( 'The backup was made where the content directory is inside the WordPress directory under another name; its paths under that name are read as the content directory\'s', array( 'name' => $prefix ) );
		}
		$parents = array();
		foreach ( $staged as $group ) {
			$parents[ $layout->parent( $group ) ] = true;
		}
		ExportPlan::write(
			$context->work_path(),
			RestoreFiles::STAGING,
			array(
				'groups'   => $groups,
				'staged'   => $staged,
				'parents'  => array_keys( $parents ),
				'storage'  => $storage,
				'random'   => $random,
				'left_out' => $left_out,
				'kept'     => array(),
				'prefix'   => $prefix,
				'apart'    => $apart,
			)
		);
		return array(
			'phase'  => 'probe',
			'parent' => 0,
			'fs'     => array(),
		);
	}

	/**
	 * One parent of the probe phase: the next cursor.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor.
	 * @param array<string, mixed> $staging Staging file.
	 * @param StagingLayout        $layout  Layout.
	 * @return array<string, mixed>
	 * @throws CannotStage When the parent cannot be used.
	 */
	private function probe( JobContext $context, array $cursor, array $staging, StagingLayout $layout ): array {
		$i = (int) $cursor['parent'];
		if ( $i >= count( $staging['parents'] ) ) {
			$cursor['phase'] = 'loader';
			return $cursor;
		}
		$parent = (string) $staging['parents'][ $i ];
		$probed = DirectoryProbe::run( $parent, $layout->probe_name(), array( $context, 'confirm_lease' ) );
		$names  = isset( $this->parts['names'] ) ? call_user_func( $this->parts['names'], $parent, $probed['names'] ) : $probed['names'];
		if ( ! $names instanceof TargetNames ) {
			throw new \LogicException( 'The names part must return TargetNames.' );
		}
		if ( $probed['left'] ) {
			$context->logger()->info( 'A probe directory stayed behind because something else put an entry in it; it is removed later', array( 'directory' => $parent ) );
		}
		if ( $names->approximate() ) {
			$context->logger()->warning( 'The file system of a staging directory treats Unicode forms of a name as one name, and this server has no intl extension to tell them apart: two paths of the backup that differ only in their Unicode form would not be noticed before one overwrites the other', array( 'directory' => $parent ) );
		}
		foreach ( (array) $staging['staged'] as $group ) {
			if ( StagingLayout::OTHER === $group || $layout->parent( (string) $group ) !== $parent ) {
				continue;
			}
			$live = $layout->live_dir( (string) $group );
			$dev  = $this->dev( $live );
			if ( null !== $dev && $dev !== $probed['dev'] ) {
				throw new CannotStage( self::other_disk( $live, $parent ) );
			}
		}
		$cursor['fs'][ $i ] = array(
			'dev'   => $probed['dev'],
			'names' => $names->to_array(),
		);
		$cursor['parent']   = $i + 1;
		return $cursor;
	}

	/**
	 * The index phase: a result to return, or null when it is over (the cursor then holds the clashes phase).
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor (updated).
	 * @param array<string, mixed> $staging Staging file.
	 * @param StagingLayout        $layout  Layout.
	 * @param bool                 $first   Whether no unit ran in this tick yet.
	 * @return StepResult|null
	 * @throws CannotStage When a path cannot be staged here.
	 * @throws WorkLost When the index or a work file is not what was recorded.
	 * @throws TransientFailure When a work file cannot be written.
	 */
	private function index( JobContext $context, array &$cursor, array $staging, StagingLayout $layout, bool $first ) {
		$work     = $context->work_path();
		$manifest = RestorePreflightStep::manifest( $work );
		$spec     = $manifest->files_index();
		$path     = RestoreVerifyStep::index_path( $work, $spec );
		clearstatcache( true, $path );
		if ( 0 === (int) $spec['bytes'] && ! file_exists( $path ) ) {
			$path = 'php://memory'; // An empty index: nothing to read.
		} elseif ( ! is_file( $path ) || (int) filesize( $path ) !== (int) $spec['bytes'] ) {
			throw new WorkLost( 'The files index the check extracted is gone or changed in the work directory.' );
		}
		$keys = RestoreFiles::path( $work, RestoreFiles::KEYS );
		if ( ! is_dir( $keys ) && ! @mkdir( $keys, 0700 ) && ! is_dir( $keys ) ) {
			throw new TransientFailure( 'A work directory of the restore could not be created.' );
		}
		for ( $b = 0; $b < NameClashes::BUCKETS; $b++ ) {
			self::truncate_to( self::bucket( $keys, $b ), (int) $cursor['lengths'][ $b ] );
		}
		$unmapped = RestoreFiles::path( $work, RestoreFiles::UNMAPPED );
		self::truncate_to( $unmapped, (int) $cursor['unmapped'] );
		// The entries judged by where they are, as committed: the layout leaves out the ones recorded so.
		$entries = RestoreFiles::path( $work, RestoreFiles::OTHER_ENTRIES );
		self::truncate_to( $entries, (int) $cursor['entries'] );
		$staging = self::staging( $work, false );
		$layout  = self::layout_of( $staging, $context->job() );
		$seen    = (array) $staging['entries'];
		$wanted  = array_flip( self::wanted_tops( $layout, $manifest ) );
		$content = $layout->live_dir( StagingLayout::OTHER );
		$off     = array_map( 'strval', (array) $staging['storage'] );
		foreach ( array_diff( StagingLayout::GROUPS, array( StagingLayout::OTHER ) ) as $group ) {
			$off[] = $layout->live_dir( $group );
		}
		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			throw new WorkLost( 'The files index the check extracted cannot be read from the work directory.' );
		}
		try {
			$names  = array();
			$parent = array_flip( (array) $staging['parents'] );
			foreach ( (array) $cursor['fs'] as $i => $fs ) {
				$names[ $i ] = TargetNames::from_array( (array) $fs['names'] );
			}
			// The previous line, re-read: its path is where the key records left off, and its top-level entry
			// was checked already. Paths are not kept in the cursor.
			$prev = array(
				'path'   => '',
				'parent' => -1,
				'top'    => '',
				'raw'    => '',
				'any'    => '',
			);
			if ( (int) $cursor['prev'] >= 0 ) {
				$prev = self::position( $layout, $parent, self::line_at( $handle, (int) $cursor['prev'], $manifest ) );
			}
			$since = 0;
			if ( 0 !== fseek( $handle, (int) $cursor['offset'] ) ) {
				throw new WorkLost( 'The files index the check extracted is shorter than recorded.' );
			}
			while ( true ) {
				if ( ! $first && $context->should_stop() ) {
					return StepResult::progress( $cursor, 66, __( 'Reading the backup\'s files', 'wp-checkpoint' ) );
				}
				$first   = false;
				$records = array();
				$lost    = '';
				$found   = '';
				clearstatcache( true ); // Where an entry is is resolved below: not from what this process resolved before.
				$lines = 0;
				$read  = 0;
				$page  = (int) ( $this->parts['page_lines'] ?? self::PAGE_LINES );
				while ( $lines < $page && $read < self::PAGE_BYTES ) {
					$at   = (int) $cursor['offset'] + $read;
					$text = fgets( $handle, IndexLine::MAX_LINE_BYTES + 2 );
					if ( false === $text ) {
						break;
					}
					$read += strlen( $text );
					++$lines;
					$line = self::parse( $text, $manifest );
					// By the backup's spelling alone, for the manifest's count of each group's files ('' for no group).
					$spelled                       = $layout->spelled( $line['p'] );
					$cursor['spelled'][ $spelled ] = (int) ( $cursor['spelled'][ $spelled ] ?? 0 ) + 1;
					$as_read                       = $layout->canonical( $line['p'] );
					$raw                           = self::top_entry( $as_read );
					if ( '' !== $raw && $raw !== $prev['raw'] ) {
						$this->check_storage_entry( $layout, $raw, array_map( 'strval', (array) $staging['storage'] ) );
					}
					$prev['raw'] = $raw;
					$any         = self::other_top( $as_read );
					if ( '' !== $any && $any !== $prev['any'] && ! isset( $seen[ $any ] ) ) {
						// Where the entry is on this site, seen once and recorded: a link to a group's directory
						// is not other content, however it is spelled (OtherEntries).
						$state = OtherEntries::state( $content, $any );
						if ( OtherEntries::recorded( $state ) ) {
							if ( (int) $cursor['records'] >= OtherEntries::MAX_RECORDS ) {
								throw new CannotStage( sprintf( 'More than %1$d entries of the backup\'s content directory are links on this site, or cannot be told to be there or not (the last one looked at: %2$s). The restore records where each of them is, at most %1$d; this is not a content directory it can restore into.', OtherEntries::MAX_RECORDS, $content . '/' . $any ) );
							}
							$out          = OtherEntries::off( $state, $off );
							$found       .= OtherEntries::line( $any, $state, $out );
							$seen[ $any ] = array(
								'state' => $state,
								'off'   => $out,
							);
							++$cursor['records'];
							if ( $out ) {
								$layout->leave_out( $any );
							}
						}
					}
					$prev['any'] = $any;
					$map         = $layout->map( $line['p'] );
					$index       = null === $map ? null : ( $parent[ $layout->parent( $map['group'] ) ] ?? null );
					if ( null !== $map && in_array( $map['group'], (array) ( $staging['left_out'] ?? array() ), true ) ) {
						continue; // A group left out of the restore (the layout logged it): not a path of no group.
					}
					if ( null === $map || null === $index || ! in_array( $map['group'], (array) $staging['staged'], true ) ) {
						$lost .= self::json( array( 'p' => $line['p'] ) ) . "\n";
						++$cursor['count'];
						// A digest of the list so far, in the index's order: the question's id (an answer holds for these paths).
						$cursor['lost'] = hash( 'sha256', (string) ( $cursor['lost'] ?? '' ) . "\n" . $line['p'] );
						continue;
					}
					if ( StagingLayout::OTHER !== $map['group'] ) {
						$group                      = $map['group'];
						$cursor['mapped'][ $group ] = (int) ( $cursor['mapped'][ $group ] ?? 0 ) + 1;
						if ( $layout->reread( $line['p'] ) ) {
							$cursor['reread'][ $group ] = (int) ( $cursor['reread'][ $group ] ?? 0 ) + 1;
						}
						$reread = (int) ( $cursor['reread'][ $group ] ?? 0 );
						if ( $reread > 0 && (int) $cursor['mapped'][ $group ] > $reread ) {
							// Files of one group under two names: as written, and under the backup's own name of the
							// content directory. Nothing says which of the two was the group's directory.
							throw new CannotStage( sprintf( 'The backup holds files for the "%1$s" group under two names: under wp-content/%1$s, and under the name its site had for the content directory. The backup does not record which of the two was the site\'s %1$s directory, so the restore cannot tell which to restore, and stopped before it changed anything. Make a new backup of the original site with this version of WP Checkpoint: it records each directory\'s files under one name, whatever the site calls the directory. Or restore by hand: the backup is a standard zip archive whose files and database (as SQL) can be restored without WP Checkpoint.', $group ) );
						}
					}
					$bad = $names[ $index ]->unstorable( $map['relative'] );
					if ( null !== $bad ) {
						throw new CannotStage( sprintf( 'The backup holds %1$s, and the file system of this site cannot store the name %2$s (a name ending in a dot or a space, the characters < > : " | ? *, or a name like CON, NUL, COM1 or LPT1, depending on the server). Restore onto a server whose file system allows it, or rename it on the original site and make a new backup.', $line['p'], $bad ) );
					}
					if ( strlen( $map['staged'] ) > StagingLayout::MAX_PATH_BYTES ) {
						throw new CannotStage( sprintf( 'The path %1$s of the backup would be %2$d bytes long where the restore stages it, more than the %3$d bytes this server allows in one path. Restore onto a site whose directories are at a shorter path.', $line['p'], strlen( $map['staged'] ), StagingLayout::MAX_PATH_BYTES ) );
					}
					// Floats: the sum passes PHP_INT_MAX on 32-bit PHP (StagingSpace).
					$cursor['bytes'][ $index ] = (float) $cursor['bytes'][ $index ] + (float) $line['b'];
					if ( StagingLayout::OTHER === $map['group'] ) {
						$top = explode( '/', $map['relative'] )[0];
						if ( $top !== $prev['top'] ) {
							$this->check_top( $layout, $top, (int) $cursor['fs'][ $index ]['dev'] );
							// An entry the swap replaces, which a path the backup does not hold is under (missing()).
							if ( isset( $wanted[ $top ] ) && ! in_array( $wanted[ $top ], $cursor['tops'], true ) ) {
								$cursor['tops'][] = $wanted[ $top ];
							}
						}
						$prev['top'] = $top;
					}
					$under = $map['group'] . '/' . $map['relative'];
					// What the file takes whatever its size: an entry for it and for each directory the path before
					// it is not in (StagingSpace). A float as the bytes are.
					$cursor['blocks'][ $index ] = (float) ( $cursor['blocks'][ $index ] ?? 0 ) + StagingSpace::entries( $prev['parent'] === $index ? $prev['path'] : '', $under );
					foreach ( NameClashes::records( $index, $under, $names[ $index ], $at, $prev['parent'] === $index ? $prev['path'] : '' ) as $b => $text_records ) {
						$records[ $b ] = ( $records[ $b ] ?? '' ) . $text_records;
					}
					$prev['path']   = $under;
					$prev['parent'] = $index;
					$cursor['prev'] = $at;
				}
				// The bytes first, then the lengths that commit them (in the cursor this unit returns).
				foreach ( $records as $b => $text_records ) {
					self::append( self::bucket( $keys, $b ), $text_records );
					$cursor['lengths'][ $b ] = (int) $cursor['lengths'][ $b ] + strlen( $text_records );
				}
				if ( '' !== $lost ) {
					self::append( $unmapped, $lost );
					$cursor['unmapped'] = (int) $cursor['unmapped'] + strlen( $lost );
				}
				if ( '' !== $found ) {
					self::append( $entries, $found );
					$cursor['entries'] = (int) $cursor['entries'] + strlen( $found );
				}
				if ( isset( $this->parts['at'] ) ) {
					call_user_func( $this->parts['at'], 'appended' );
				}
				$cursor['offset'] = (int) $cursor['offset'] + $read;
				if ( 0 === $lines ) {
					break;
				}
				$since += $read;
				if ( $context->should_checkpoint( $since ) ) {
					$context->checkpoint( $cursor, 66, __( 'Reading the backup\'s files', 'wp-checkpoint' ) );
					$since = 0;
				}
			}
		} finally {
			fclose( $handle );
		}
		if ( (int) $cursor['offset'] !== (int) $spec['bytes'] ) {
			throw new WorkLost( 'The files index the check extracted ended before its recorded size.' );
		}
		$counted = self::compare_counts( $manifest->group_counts_declared(), (array) $cursor['spelled'] );
		if ( (int) $cursor['count'] > 0 ) {
			$context->logger()->warning(
				'Paths of the backup belong to no content group of this site; the restore asks whether to go on without them',
				array(
					'count'   => (int) $cursor['count'],
					'example' => self::listed( $unmapped ),
				)
			);
		}
		// The record of entries is complete: its length and count go into the staging file, which every later read
		// holds the record to (the cursor of the next phases no longer carries them). Written before the cursor
		// leaves this phase: a run that dies in between reads the index's last unit again and writes the same.
		$stored                  = array_diff_key( $staging, array( 'entries' => true ) );
		$stored['entries_bytes'] = (int) $cursor['entries'];
		$stored['entries_count'] = (int) $cursor['records'];
		try {
			ExportPlan::write( $work, RestoreFiles::STAGING, $stored );
		} catch ( \RuntimeException $e ) {
			throw new TransientFailure( 'A work file of the restore could not be written: ' . $e->getMessage() );
		}
		if ( isset( $this->parts['at'] ) ) {
			call_user_func( $this->parts['at'], 'entries' );
		}
		$cursor = array(
			'phase'   => 'clashes',
			'bucket'  => 0,
			'lengths' => $cursor['lengths'],
			'fs'      => $cursor['fs'],
			'bytes'   => $cursor['bytes'],
			'blocks'  => (array) ( $cursor['blocks'] ?? array() ),
			'count'   => (int) $cursor['count'],
			'lost'    => (string) ( $cursor['lost'] ?? '' ),
			'mapped'  => $cursor['mapped'],
			'counted' => $counted ? 1 : 0,
			'tops'    => $cursor['tops'],
		);
		$context->checkpoint( $cursor, 67, __( 'Checking the backup\'s file names', 'wp-checkpoint' ) );
		return null;
	}

	/**
	 * A top-level entry of the content directory that the backup restores: it is swapped by rename there, so
	 * it must be on the content directory's file system.
	 *
	 * @param StagingLayout $layout Layout.
	 * @param string        $top    Entry name.
	 * @param int           $dev    The content directory's file system.
	 * @return void
	 * @throws CannotStage When it cannot be swapped.
	 */
	private function check_top( StagingLayout $layout, string $top, int $dev ): void {
		$content = $layout->live_dir( StagingLayout::OTHER );
		$live    = $content . '/' . $top;
		$here    = $this->dev( $live );
		if ( null !== $here && $here !== $dev ) {
			throw new CannotStage( self::other_disk( $live, $content ) );
		}
	}

	/**
	 * A top-level entry of the content directory the backup holds must not hold the storage directory (as the
	 * job names it, or where that is): the layout would leave such an entry out (StagingLayout's reserved
	 * directories), silently restoring less than the backup holds, so it is refused with the reason instead.
	 * Entries named like this plugin's own are never restored and are not checked.
	 *
	 * @param StagingLayout $layout  Layout.
	 * @param string        $top     Entry name (top_entry()).
	 * @param string[]      $storage The storage directory as named and as resolved.
	 * @return void
	 * @throws CannotStage When it holds the storage directory.
	 */
	private function check_storage_entry( StagingLayout $layout, string $top, array $storage ): void {
		$live = $layout->live_dir( StagingLayout::OTHER ) . '/' . $top;
		$real = realpath( $live );
		if ( self::holds( $live, $storage ) || ( false !== $real && self::holds( Paths::normalize( $real ), $storage ) ) ) {
			throw new CannotStage( sprintf( 'The storage directory of WP Checkpoint is inside %s, which the restore replaces whole: the restore\'s own files would be swapped out with it. Set WPCHECKPOINT_STORAGE_DIR to a directory outside it, then start the restore again.', $live ) );
		}
	}

	/**
	 * The top-level entry of the content directory a backup path is in, when it is not a group directory or
	 * named like this plugin's own; '' otherwise.
	 *
	 * @param string $path Backup path.
	 * @return string
	 */
	private static function top_entry( string $path ): string {
		$parts = explode( '/', $path );
		if ( count( $parts ) < 3 || StagingLayout::CONTENT !== $parts[0] || in_array( $parts[1], array( 'plugins', 'themes', 'uploads', 'mu-plugins' ), true ) || 0 === stripos( $parts[1], 'wp-checkpoint-' ) ) {
			return '';
		}
		return $parts[1];
	}

	/**
	 * The entry of the content directory a backup path (as the layout reads it) is or is in, when it is not a
	 * group directory or named like this plugin's own; '' otherwise. Unlike top_entry(), a file directly in the
	 * content directory counts.
	 *
	 * @param string $path Backup path (StagingLayout::canonical()).
	 * @return string
	 */
	private static function other_top( string $path ): string {
		$parts = explode( '/', $path );
		if ( count( $parts ) < 2 || StagingLayout::CONTENT !== $parts[0] || '' === $parts[1] || in_array( $parts[1], array( 'plugins', 'themes', 'uploads', 'mu-plugins' ), true ) || 0 === stripos( $parts[1], 'wp-checkpoint-' ) ) {
			return '';
		}
		return $parts[1];
	}

	/**
	 * The cursor the index phase starts with.
	 *
	 * @param array<string, mixed> $cursor  Cursor (its "fs" is kept).
	 * @param array<string, mixed> $staging Staging file.
	 * @return array<string, mixed>
	 */
	private static function index_start( array $cursor, array $staging ): array {
		return array(
			'phase'    => 'index',
			'fs'       => $cursor['fs'] ?? array(),
			'offset'   => 0,
			'prev'     => -1,
			'lengths'  => array_fill( 0, NameClashes::BUCKETS, 0 ),
			'unmapped' => 0,
			'count'    => 0,
			'lost'     => '', // A digest of the unmapped paths so far (the id of their question).
			'entries'  => 0,
			'records'  => 0,
			'mapped'   => array_fill_keys( array_values( array_diff( StagingLayout::GROUPS, array( StagingLayout::OTHER ) ) ), 0 ),
			'reread'   => array(), // Group => how many of its files were under the backup's own name of the content directory.
			'spelled'  => array(), // Group ('' for none) => how many paths the backup spells into it (StagingLayout::spelled()).
			'tops'     => array(), // Of wanted_tops(), the positions of those the backup restores as other content.
			'bytes'    => array_fill( 0, count( $staging['parents'] ), 0.0 ),
			'blocks'   => array_fill( 0, count( $staging['parents'] ), 0.0 ), // Entries (files and their directories), by parent.
		);
	}

	/**
	 * Hold the files the backup spells into each group to the count its manifest declares for the group
	 * (Manifest::group_counts_declared()). The export counts a group's files by the directory it read them from;
	 * the restore puts a path into a group by its spelling. Where the two disagree the restore would put files
	 * into another group than they came from, or leave them out, so it fails here, before anything is staged.
	 * The counts are there to find that, not to find a manifest somebody changed: one without them is restored
	 * as an archive written before they were.
	 *
	 * @param array<string, int>|null $declared The manifest's counts, or null when it has none.
	 * @param array<string, mixed>    $spelled  Group ('' for none) => paths the backup spells into it.
	 * @return bool Whether the manifest declares counts (they agree).
	 * @throws CannotStage When a count differs.
	 */
	private static function compare_counts( $declared, array $spelled ): bool {
		if ( null === $declared ) {
			return false;
		}
		// Every group the manifest counts: its counts add up to the number of files (Manifest), which the check of
		// the archive holds the files index to, so a path spelled into no group, or into one that is not counted,
		// leaves a counted group short.
		foreach ( $declared as $group => $says ) {
			$found = (int) ( $spelled[ $group ] ?? 0 );
			if ( (int) $says !== $found ) {
				throw new CannotStage( sprintf( 'The backup records %1$d files for its "%2$s" content group, and its paths spell %3$d as files of that group. Where the two differ the restore would put files into the wrong directory or leave them out, so it stopped before it changed anything. (The usual reason: a directory of the site the backup was made on is not where this version of the restore reads it from the paths.) Restore by hand: the backup is a standard zip archive whose files and database (as SQL) can be restored without WP Checkpoint.', (int) $says, (string) $group, $found ) );
			}
		}
		return true;
	}

	/**
	 * One bucket of the clashes phase: the next cursor.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor.
	 * @param array<string, mixed> $staging Staging file.
	 * @return array<string, mixed>
	 * @throws CannotStage When two paths would land on one file, or a bucket is too large to check.
	 * @throws WorkLost When a bucket is not what was recorded.
	 */
	private function clashes( JobContext $context, array $cursor, array $staging ): array {
		$b = (int) $cursor['bucket'];
		if ( $b >= NameClashes::BUCKETS ) {
			$cursor = array(
				'phase'            => 'missing',
				'fs'               => $cursor['fs'],
				'bytes'            => $cursor['bytes'],
				'blocks'           => (array) ( $cursor['blocks'] ?? array() ),
				'count'            => (int) $cursor['count'],
				'lost'             => (string) ( $cursor['lost'] ?? '' ),
				'mapped'           => $cursor['mapped'],
				'counted'          => (int) $cursor['counted'],
				'tops'             => $cursor['tops'],
				'at'               => 0, // The next path of missing_lists().
				'missing_bytes'    => 0, // MISSING as committed.
				'missing'          => array(), // Group => array( count, digest, of them files.not_held's ) of the paths listed in MISSING.
				'unnamed'          => 0, // Paths of the lists whose place on this site cannot be told (missing_group()).
				'unnamed_not_held' => 0, // Of them, files.not_held's.
			);
			$context->checkpoint( $cursor, 69, __( 'Checking what the backup does not hold', 'wp-checkpoint' ) );
			return $cursor;
		}
		$work   = $context->work_path();
		$file   = self::bucket( RestoreFiles::path( $work, RestoreFiles::KEYS ), $b );
		$length = (int) $cursor['lengths'][ $b ];
		if ( $length > NameClashes::MAX_BUCKET_BYTES ) {
			throw new CannotStage( sprintf( 'The backup lists too many files to check their names for clashes in one pass (%d bytes of name keys in one of %d parts, at most %d).', $length, NameClashes::BUCKETS, NameClashes::MAX_BUCKET_BYTES ) );
		}
		self::truncate_to( $file, $length );
		$records = 0 === $length ? '' : @file_get_contents( $file, false, null, 0, $length );
		if ( ! is_string( $records ) || strlen( $records ) !== $length ) {
			throw new WorkLost( 'A work file of the restore cannot be read back.' );
		}
		try {
			$clash = NameClashes::first_clash( $records );
		} catch ( \UnexpectedValueException $e ) {
			throw new WorkLost( 'A work file of the restore is damaged: ' . $e->getMessage() );
		}
		if ( null !== $clash ) {
			$manifest = RestorePreflightStep::manifest( $work );
			$handle   = @fopen( RestoreVerifyStep::index_path( $work, $manifest->files_index() ), 'rb' );
			if ( false === $handle ) {
				throw new WorkLost( 'The files index the check extracted cannot be read from the work directory.' );
			}
			try {
				$a = self::line_at( $handle, $clash[0], $manifest )['p'];
				$c = self::line_at( $handle, $clash[1], $manifest )['p'];
			} finally {
				fclose( $handle );
			}
			throw new CannotStage( sprintf( 'The backup holds %1$s and %2$s, which the file system of this site treats as one name: restoring both would put one over the other. This happens when a backup of a server that tells upper and lower case (or Unicode forms) apart is restored onto one that does not. Restore onto a server whose file system tells them apart, or rename one of them on the original site and make a new backup.', $a, $c ) );
		}
		$cursor['bucket'] = $b + 1;
		return $cursor;
	}

	/**
	 * One unit of the missing phase: the next cursor. MISSING_PAGE paths of missing_lists(), each listed in MISSING
	 * when this site has it in a directory the restore replaces (missing_group()), its count and digest under its
	 * group; then the space phase.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor.
	 * @param array<string, mixed> $staging Staging file.
	 * @return array<string, mixed>
	 * @throws WorkLost When MISSING is shorter than committed.
	 * @throws TransientFailure When it cannot be written.
	 */
	private function missing( JobContext $context, array $cursor, array $staging ): array {
		$work     = $context->work_path();
		$manifest = RestorePreflightStep::manifest( $work );
		$lists    = self::missing_lists( $manifest );
		$file     = RestoreFiles::path( $work, RestoreFiles::MISSING );
		// What a run that died wrote past the committed length is cut off; shorter than committed fails (truncate_to()).
		self::truncate_to( $file, (int) $cursor['missing_bytes'] );
		$at = (int) $cursor['at'];
		if ( $at >= count( $lists['paths'] ) ) {
			$cursor = array(
				'phase'            => 'space',
				'fs'               => $cursor['fs'],
				'bytes'            => $cursor['bytes'],
				'blocks'           => (array) ( $cursor['blocks'] ?? array() ),
				'count'            => (int) $cursor['count'],
				'lost'             => (string) ( $cursor['lost'] ?? '' ),
				'mapped'           => $cursor['mapped'],
				'counted'          => (int) $cursor['counted'],
				'tops'             => $cursor['tops'],
				'missing'          => $cursor['missing'],
				// The paths the manifest counts and does not name: where they are cannot be told, so they count.
				'unnamed'          => (int) $cursor['unnamed'] + $lists['more'],
				'unnamed_not_held' => (int) ( $cursor['unnamed_not_held'] ?? 0 ) + $lists['more_not_held'],
			);
			$context->checkpoint( $cursor, 69, __( 'Checking the free space', 'wp-checkpoint' ) );
			return $cursor;
		}
		$layout = self::layout_of( $staging, $context->job() );
		$wanted = self::wanted_tops( $layout, $manifest );
		$tops   = array();
		foreach ( (array) $cursor['tops'] as $i ) {
			if ( isset( $wanted[ (int) $i ] ) ) {
				$tops[ $wanted[ (int) $i ] ] = true;
			}
		}
		clearstatcache( true ); // Whether a path is there is looked at now, not as this process saw it before.
		$judged = self::judge_page(
			$lists['paths'],
			$at,
			(int) ( $this->parts['missing_page'] ?? self::MISSING_PAGE ),
			(int) ( $this->parts['listing_entries'] ?? self::MISSING_LISTING_ENTRIES ),
			(int) ( $this->parts['missing_unit_entries'] ?? self::MISSING_UNIT_ENTRIES ),
			static function ( string $p ) use ( $layout, $staging, $tops ) {
				return self::missing_group( $layout, $staging, $tops, $p );
			}
		);

		$at                         = $judged['at'];
		$cursor['unnamed']         += $judged['unnamed'];
		$cursor['unnamed_not_held'] = (int) ( $cursor['unnamed_not_held'] ?? 0 ) + $judged['unnamed_not_held'];
		$text                       = '';
		foreach ( $judged['counted'] as $entry ) {
			$group  = $entry['group'];
			$before = isset( $cursor['missing'][ $group ] ) ? (array) $cursor['missing'][ $group ] : array( 0, '', 0 );
			// A digest of the group's paths so far, in the manifest's order: the question's id (an answer holds for these
			// paths). And how many of them are files.not_held's (RestoreJob::ACCEPT_NOT_HELD).
			$cursor['missing'][ $group ] = array(
				(int) $before[0] + 1,
				hash( 'sha256', (string) $before[1] . "\n" . $entry['p'] ),
				(int) ( $before[2] ?? 0 ) + ( 'not_held' === $entry['from'] ? 1 : 0 ),
			);
			$text                       .= self::json(
				array(
					'p'    => $entry['p'],
					'g'    => $group,
					'from' => $entry['from'],
				)
			) . "\n";
		}
		// The bytes first, then the length that commits them (in the cursor this unit returns).
		if ( '' !== $text ) {
			self::append( $file, $text );
			$cursor['missing_bytes'] = (int) $cursor['missing_bytes'] + strlen( $text );
		}
		if ( isset( $this->parts['at'] ) ) {
			call_user_func( $this->parts['at'], 'missing_appended' );
		}
		$cursor['at'] = $at;
		return $cursor;
	}

	/**
	 * One unit's judging of paths the backup does not hold, from position $at: which of them count as missing in a
	 * directory the restore replaces (see P4; MissingPaths says it in words). Pure but for looking at the file system (Paths::positively_gone(), its listings
	 * kept for the unit), so that the invariants are checked on generated trees (MissingPagesTest):
	 *
	 * - P1 bounded: at most $page paths; and what the listings cost, as Paths::positively_gone() reports it (one for
	 *   each directory looked at that was not kept from before, plus the entries read of it, "." and ".." too), stays
	 *   below $cap until the last path judged, which costs at most one look for each directory it climbs past (its
	 *   segments) and one directory's $most + 3 entries. What stays is bounded by what was read: the names of the
	 *   directories listed, and a key for each directory that is there (one a path, at most); one that is not there is
	 *   not kept.
	 * - P2 progress: a unit with a path left judges at least one.
	 * - P3 it ends before $page paths and before the end only once it has read $cap.
	 * - P4 the same answer however the paths are split into units: a path counts when this site has it, when where it
	 *   would be cannot be listed whole (more than $most entries, or not listable at all), or when it is a name shown
	 *   in place of one an archive cannot hold (as_shown()); unnamed for a spelling no archive path has. A path counted
	 *   keeps its list; of the unnamed, those of files.not_held are counted apart too (RestoreJob::ACCEPT_NOT_HELD).
	 *
	 * @param array<int, array{p: string, from: string}> $paths Of missing_lists().
	 * @param int                                        $at    The first to judge.
	 * @param int                                        $page  At most this many.
	 * @param int                                        $most  A directory listed only with at most this many entries.
	 * @param int                                        $cap   Ends once the listings cost this much (Paths::positively_gone()'s $read).
	 * @param callable                                   $where function( string $p ): array{group: string, live: string}|null (missing_group()).
	 * @return array{at: int, read: int, unnamed: int, unnamed_not_held: int, counted: array<int, array{p: string, from: string, group: string}>}
	 */
	public static function judge_page( array $paths, int $at, int $page, int $most, int $cap, callable $where ): array {
		// Each bound is at least one: a page always judges a path (P2), and a directory is never listed without a limit (P1).
		$page     = max( 1, $page );
		$most     = max( 1, $most );
		$cap      = max( 1, $cap );
		$out      = array(
			'at'               => $at,
			'read'             => 0,
			'unnamed'          => 0,
			'unnamed_not_held' => 0,
			'counted'          => array(),
		);
		$listings = array(); // The directories listed for this unit's paths.
		$total    = count( $paths );
		for ( $n = 0; $n < $page && $out['at'] < $total && $out['read'] < $cap; $n++ ) {
			$entry = $paths[ $out['at'] ];
			++$out['at'];
			$place = call_user_func( $where, $entry['p'] );
			if ( null === $place ) {
				continue; // Not in a directory the restore replaces: this site keeps it, or never had a place for it.
			}
			if ( self::UNNAMED === $place['group'] ) {
				++$out['unnamed'];
				if ( 'not_held' === $entry['from'] ) {
					++$out['unnamed_not_held'];
				}
				continue;
			}
			$read = 0;
			$gone = Paths::positively_gone( $place['live'], $listings, $most, $read );

			$out['read'] += $read;
			if ( $gone && ! self::as_shown( $entry ) ) {
				continue; // This site does not have it: nothing of it is lost.
			}
			$out['counted'][] = array(
				'p'     => $entry['p'],
				'from'  => $entry['from'],
				'group' => (string) $place['group'],
			);
		}
		return $out;
	}

	/**
	 * Whether a path of the manifest's lists may be a name as the export showed it rather than as it is: a name an
	 * archive cannot hold is listed in files.left_out with what cannot be shown replaced (FileScanner::shown(): bytes
	 * that are not UTF-8 as U+FFFD, control characters as "?"), so not finding it under that spelling does not say the
	 * site lacks it. The other lists name entries as they are.
	 *
	 * @param array{p: string, from: string} $entry Path as the manifest lists it, and its list.
	 * @return bool
	 */
	private static function as_shown( array $entry ): bool {
		return 'left_out' === $entry['from'] && ( false !== strpos( $entry['p'], "\u{FFFD}" ) || false !== strpos( $entry['p'], '?' ) );
	}

	/**
	 * The paths the backup's manifest says are not in the backup, in the order of its lists (files.unread, then
	 * files.left_out, then files.not_held), each with the list it is from, and how many the lists count without naming
	 * them ("more", of which "more_not_held" files.not_held counts). None for a manifest without files.unread (written
	 * before it was): it does not say.
	 *
	 * @param Manifest $manifest Manifest.
	 * @return array{paths: array<int, array{p: string, from: string}>, more: int, more_not_held: int}
	 */
	private static function missing_lists( Manifest $manifest ): array {
		$out = array(
			'paths'         => array(),
			'more'          => 0,
			'more_not_held' => 0,
		);
		if ( null === $manifest->unread() ) {
			return $out;
		}
		foreach ( array(
			'unread'   => $manifest->unread(),
			'left_out' => $manifest->left_out(),
			'not_held' => $manifest->not_held(),
		) as $from => $list ) {
			if ( null === $list ) {
				continue;
			}
			foreach ( $list['paths'] as $p ) {
				$out['paths'][] = array(
					'p'    => (string) $p,
					'from' => $from,
				);
			}
			$out['more'] += (int) $list['more'];
			if ( 'not_held' === $from ) {
				$out['more_not_held'] += (int) $list['more'];
			}
		}
		return $out;
	}

	/**
	 * The top-level entries of the content directory that the paths of missing_lists() are in, as other content
	 * (sorted, each once): the index phase notes which of them the backup restores (the cursor's "tops", by position),
	 * since the swap replaces only those (an entry the backup has nothing of stays as it is).
	 *
	 * @param StagingLayout $layout   Layout.
	 * @param Manifest      $manifest Manifest.
	 * @return string[]
	 */
	private static function wanted_tops( StagingLayout $layout, Manifest $manifest ): array {
		$tops = array();
		foreach ( self::missing_lists( $manifest )['paths'] as $entry ) {
			$top = self::other_top( $layout->canonical( $entry['p'] ) );
			if ( '' !== $top ) {
				$tops[ $top ] = true;
			}
		}
		$out = array_map( 'strval', array_keys( $tops ) );
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Where on this site a path the backup does not hold is, when the restore replaces the directory it is in: its
	 * group and where it is (live). Null when the restore leaves it as it is: of no group of this site, the group's
	 * directory itself (the question about groups without files is about that), a group the restore does not stage
	 * (not in the backup, or left out), or, as other content, under an entry of the content directory the swap does
	 * not replace (one the backup has nothing of, one left out for where it is, a drop-in). UNNAMED for a spelling no
	 * archive path has (an empty, "." or ".." segment, a backslash, a NUL byte): where that is cannot be told.
	 *
	 * Groups kept, or asked about as groups without files, are left out by the space phase, which knows them.
	 *
	 * @param StagingLayout        $layout  Layout.
	 * @param array<string, mixed> $staging Staging file.
	 * @param array<string, bool>  $tops    Entries of the content directory the backup restores, of wanted_tops().
	 * @param string               $p       Path as the manifest lists it.
	 * @return array{group: string, live: string}|null
	 */
	private static function missing_group( StagingLayout $layout, array $staging, array $tops, string $p ) {
		foreach ( explode( '/', $p ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment || false !== strpos( $segment, '\\' ) || false !== strpos( $segment, "\0" ) ) {
				return array(
					'group' => self::UNNAMED,
					'live'  => '',
				);
			}
		}
		$map = $layout->map( $p );
		if ( null === $map || ! in_array( $map['group'], array_merge( (array) $staging['staged'], (array) $staging['kept'] ), true ) ) {
			return null;
		}
		if ( StagingLayout::OTHER === $map['group'] ) {
			$top = explode( '/', $map['relative'] )[0];
			if ( ! isset( $tops[ $top ] ) || in_array( $top, SwapCheckStep::DROP_INS, true ) ) {
				return null;
			}
		}
		return array(
			'group' => (string) $map['group'],
			'live'  => (string) $map['target'],
		);
	}

	/**
	 * The space phase.
	 *
	 * @param JobContext           $context Context.
	 * @param array<string, mixed> $cursor  Cursor.
	 * @param array<string, mixed> $staging Staging file.
	 * @return StepResult
	 * @throws CannotStage When a file system is too full.
	 * @throws Stopped When the user chose to stop.
	 */
	private function space( JobContext $context, array $cursor, array $staging ): StepResult {
		$staged = array();
		$where  = array();
		foreach ( (array) $staging['parents'] as $i => $parent ) {
			// A cursor written before the entries were counted has none: its files are counted by their bytes alone.
			$fs            = (string) $cursor['fs'][ $i ]['dev'];
			$staged[ $fs ] = ( $staged[ $fs ] ?? 0.0 ) + (float) $cursor['bytes'][ $i ] + StagingSpace::ENTRY_BYTES * (float) ( $cursor['blocks'][ $i ] ?? 0 );
			$where[ $fs ]  = $where[ $fs ] ?? (string) $parent;
		}
		if ( in_array( 'plugins', (array) $staging['staged'], true ) ) {
			$index = array_search( dirname( (string) $staging['groups']['plugins'] ), (array) $staging['parents'], true );
			if ( false !== $index ) {
				$fs            = (string) $cursor['fs'][ $index ]['dev'];
				$staged[ $fs ] = $staged[ $fs ] + $this->plugin_bytes();
			}
		}
		$free = array();
		foreach ( $where as $fs => $dir ) {
			$free[ $fs ] = $this->free( $dir );
		}
		$check = StagingSpace::check( $staged, $free );
		foreach ( $check['short'] as $fs => $short ) {
			throw new CannotStage( sprintf( 'There is not enough free space on the disk of %1$s: the restore stages %2$s MB of files and their directory entries there and needs %3$s MB free with a margin, and %4$s MB are free. Free some space (or remove older backups), then try again.', $where[ $fs ], self::mb( ceil( $staged[ $fs ] / 1048576 ) ), self::mb( ceil( $short['need'] / 1048576 ) ), self::mb( floor( $short['free'] / 1048576 ) ) ) );
		}
		// Everything this phase may ask is asked at once: the free space that cannot be read, the backup's paths
		// that belong to no group, and the groups that would be swapped for empty directories.
		$answers = isset( $context->options()['answers'] ) && is_array( $context->options()['answers'] ) ? $context->options()['answers'] : array();
		$ask     = array();
		$stopped = array();
		$why     = array();
		// The places whose free space cannot be read, in the question's id: an answer to go on holds for these places.
		$places = array();
		foreach ( array_keys( $check['unknown'] ) as $fs ) {
			$places[] = (string) ( $where[ $fs ] ?? '' );
		}
		sort( $places, SORT_STRING );
		$space = self::FREE_QUESTION . '_' . substr( hash( 'sha256', implode( "\n", $places ) ), 0, 16 );
		if ( array() !== $check['unknown'] ) {
			$answer = $answers[ $space ] ?? null;
			if ( 'stop' === $answer ) {
				$stopped[] = $space;
				$why[]     = 'The restore was stopped because the free space for its staged files could not be confirmed.';
			} elseif ( 'continue' !== $answer ) {
				$ask[] = array(
					'id'      => $space,
					'kind'    => 'free_space_unknown',
					'bytes'   => self::question_bytes( max( $check['unknown'] ) ),
					'choices' => array( 'continue', 'stop' ),
				);
			}
		}
		$unmapped = (int) ( $cursor['count'] ?? 0 );
		// An answer holds for these paths: the id ends with the digest of their list (a cursor written before the digest
		// was kept has none, and is asked under an id no answer was given to).
		$digest = (string) ( $cursor['lost'] ?? '' );
		$lost   = self::UNMAPPED_QUESTION . '_' . substr( '' === $digest ? hash( 'sha256', 'no digest ' . $unmapped ) : $digest, 0, 16 );
		if ( $unmapped > 0 ) {
			$answer = $answers[ $lost ] ?? null;
			if ( 'stop' === $answer ) {
				$stopped[] = $lost;
				$why[]     = 'The restore was stopped because paths of the backup belong to no content group of this site and would not have been restored.';
			} elseif ( 'skip' !== $answer ) {
				$ask[] = array(
					'id'      => $lost,
					'kind'    => self::UNMAPPED_KIND,
					'count'   => $unmapped,
					'file'    => RestoreFiles::UNMAPPED,
					'choices' => array( 'skip', 'stop' ),
				);
			}
		}
		$empty   = $this->empty_groups( $staging, (array) ( $cursor['mapped'] ?? array() ) );
		$emptied = array();
		$states  = array();
		if ( 1 === (int) ( $cursor['counted'] ?? 0 ) ) {
			// What the backup knows of each group (its manifest): only of one whose directory it read does a count
			// of no file say the group was empty. Such a group is not asked about; it is said when the restore
			// ends. One that was not there, or not read, is asked about as in a backup without the counts.
			$states = (array) RestorePreflightStep::manifest( $context->work_path() )->group_states_declared();
			$all    = $empty;
			foreach ( $all as $group ) {
				if ( Manifest::GROUP_LISTED === ( $states[ $group ] ?? '' ) ) {
					$emptied[] = $group;
				}
			}
			$empty = array_values( array_diff( $all, $emptied ) );
			// Unless an earlier version asked about them all and was told to keep them: that answer stands.
			$asked = self::EMPTY_QUESTION . '_' . substr( hash( 'sha256', implode( ',', $all ) ), 0, 16 );
			if ( array() !== $emptied && 'keep' === ( $answers[ $asked ] ?? null ) ) {
				$empty   = $all;
				$emptied = array();
			}
		}
		$id   = self::EMPTY_QUESTION . '_' . substr( hash( 'sha256', implode( ',', $empty ) ), 0, 16 ); // An answer holds for these groups.
		$keep = array();
		if ( array() !== $empty ) {
			$answer = $answers[ $id ] ?? null;
			if ( 'keep' === $answer ) {
				$keep = $empty;
			} elseif ( 'replace' !== $answer ) {
				try {
					ExportPlan::write(
						$context->work_path(),
						RestoreFiles::EMPTY_GROUPS,
						array(
							'id'       => $id,
							'groups'   => $empty,
							'unmapped' => $unmapped,
							// What the backup's manifest knows of each (none for a backup without the counts).
							'states'   => array_intersect_key( $states, array_flip( $empty ) ),
						)
					);
				} catch ( \RuntimeException $e ) {
					throw new TransientFailure( 'A work file of the restore could not be written: ' . $e->getMessage() );
				}
				$ask[] = array(
					'id'      => $id,
					'kind'    => self::EMPTY_KIND,
					'count'   => count( $empty ),
					'file'    => RestoreFiles::EMPTY_GROUPS,
					'choices' => array( 'keep', 'replace' ),
				);
			}
		}
		// The paths the backup does not hold that are counted as missing (the missing phase), in the groups the restore replaces as
		// they stand now: not a group kept, nor one the question about groups without files is about (whatever it is
		// answered, that question says what becomes of its directory). The paths the manifest does not name count
		// while any group is replaced: where they are cannot be told.
		$replaced = array_values( array_diff( array_intersect( StagingLayout::GROUPS, (array) $staging['staged'] ), $empty ) );
		$missing  = 0;
		$counted  = array();
		$digests  = array();
		foreach ( $replaced as $group ) {
			if ( isset( $cursor['missing'][ $group ] ) && (int) $cursor['missing'][ $group ][0] > 0 ) {
				$missing  += (int) $cursor['missing'][ $group ][0];
				$counted[] = $group;
				$digests[] = $group . ':' . (string) $cursor['missing'][ $group ][1];
			}
		}
		$unnamed = array() === $replaced ? 0 : (int) ( $cursor['unnamed'] ?? 0 );
		// An answer holds for these paths, and for as many the manifest does not name.
		$gone = self::MISSING_QUESTION . '_' . substr( hash( 'sha256', implode( "\n", $digests ) . "\nunnamed " . $unnamed ), 0, 16 );
		// A restore nobody attends, told to (RestoreJob::ACCEPT_NOT_HELD), goes on without the question when every one
		// of them is of a kind a backup does not hold (files.not_held); one of another list, and it fails as without.
		$options = RestoreJob::options( $context->options() );
		$held    = array() === $replaced ? 0 : (int) ( $cursor['unnamed_not_held'] ?? 0 );
		foreach ( $counted as $group ) {
			$held += (int) ( $cursor['missing'][ $group ][2] ?? 0 ); // None said (a cursor without it): none let go.
		}
		$let = $missing + $unnamed > 0 && $options['unattended'] && $options[ RestoreJob::ACCEPT_NOT_HELD ] && $held === $missing + $unnamed;
		if ( $missing + $unnamed > 0 && ! $let ) {
			$answer = $answers[ $gone ] ?? null;
			if ( 'stop' === $answer ) {
				$stopped[] = $gone;
				$why[]     = 'The restore was stopped because paths would or may be missing after it, ' . MissingPaths::ENGLISH_BOTH . ': the backup does not hold them, and the restore replaces the directories they are in.';
			} elseif ( 'continue' !== $answer ) {
				try {
					ExportPlan::write(
						$context->work_path(),
						RestoreFiles::MISSING_ASKED,
						array(
							'id'      => $gone,
							'groups'  => $counted,
							'count'   => $missing,
							'unnamed' => $unnamed,
						)
					);
				} catch ( \RuntimeException $e ) {
					throw new TransientFailure( 'A work file of the restore could not be written: ' . $e->getMessage() );
				}
				$ask[] = array(
					'id'      => $gone,
					'kind'    => self::MISSING_KIND,
					'count'   => $missing + $unnamed,
					'file'    => RestoreFiles::MISSING_ASKED,
					'choices' => array( 'continue', 'stop' ),
				);
			}
		}
		foreach ( array_keys( $answers ) as $other ) {
			foreach ( array(
				self::FREE_QUESTION     => $space,
				self::UNMAPPED_QUESTION => $lost,
				self::EMPTY_QUESTION    => $id,
				self::MISSING_QUESTION  => $gone,
			) as $start => $now ) {
				if ( 0 === strpos( (string) $other, $start . '_' ) && $other !== $now ) {
					// Given for other places, other paths or other groups (the site changed since): it holds for none of these.
					$context->logger()->warning( 'An answer given for other places, paths or content groups than the restore would now ask about is not used', array( 'question' => (string) $other ) );
				}
			}
		}
		if ( array() !== $stopped ) {
			// A retry asks everything of this phase again, not only what was answered "stop": the other answers were
			// given together with it (the one to replace a group's directory with the count of paths it was shown).
			throw new Stopped( implode( ' ', $why ), array_values( array_unique( array_merge( $stopped, array( $space, $lost, $id, $gone ) ) ) ) );
		}
		if ( array() !== $ask ) {
			$context->logger()->info(
				'The restore asks before it stages any file',
				array(
					'questions'    => array_column( $ask, 'kind' ),
					'empty_groups' => $empty,
					'unmapped'     => $unmapped,
					'missing'      => $missing + $unnamed,
				)
			);
			return RestoreAsk::ask(
				$context,
				$cursor,
				$ask,
				sprintf(
					/* translators: %d: number of questions */
					_n( 'Waiting for your decision on %d question', 'Waiting for your decision on %d questions', count( $ask ), 'wp-checkpoint' ),
					count( $ask )
				)
			);
		}
		if ( array() !== $check['unknown'] ) {
			$context->logger()->warning( 'The free space for the staged files could not be read; the restore continues as you chose', array( 'need' => $check['unknown'] ) );
		}
		if ( $unmapped > 0 ) {
			$context->logger()->warning( 'Paths of the backup that belong to no content group are not restored, as chosen', array( 'count' => $unmapped ) );
		}
		if ( $let ) {
			$this->let_not_held( $context, $counted, $missing, $unnamed );
		} elseif ( $missing + $unnamed > 0 ) {
			$context->logger()->warning(
				'Paths the backup does not hold are missing after the restore, as chosen, ' . MissingPaths::ENGLISH_BOTH . ': they are moved aside with the directories the restore replaces',
				array(
					'count'   => $missing,
					'unnamed' => $unnamed,
					'groups'  => $counted,
				)
			);
		}
		// The groups kept as they are leave the staged ones: one write of the whole staging file, the same again
		// when this unit is replayed (the answer is on the job, and the groups are judged from staged and kept).
		$all    = array_merge( (array) $staging['staged'], (array) $staging['kept'] );
		$staged = array_values( array_diff( array_values( array_intersect( StagingLayout::GROUPS, $all ) ), $keep ) );
		// The named groups staged with no file of the backup and not asked about (their directory held nothing): the
		// final check looks at their directories once more (SwapCheckStep).
		$unasked = array();
		foreach ( array_diff( $staged, array( StagingLayout::OTHER ), $empty ) as $group ) {
			// Not a group the backup read and found empty: its directory is replaced whatever it holds.
			if ( 0 === (int) ( $cursor['mapped'][ $group ] ?? 0 ) && Manifest::GROUP_LISTED !== ( $states[ $group ] ?? '' ) ) {
				$unasked[] = $group;
			}
		}
		if ( array_values( (array) $staging['staged'] ) !== $staged || array_values( (array) $staging['kept'] ) !== $keep || $staging['unasked'] !== $unasked ) {
			$stored            = array_diff_key( $staging, array( 'entries' => true ) );
			$stored['staged']  = $staged;
			$stored['kept']    = $keep;
			$stored['unasked'] = $unasked;
			try {
				ExportPlan::write( $context->work_path(), RestoreFiles::STAGING, $stored );
			} catch ( \RuntimeException $e ) {
				throw new TransientFailure( 'A work file of the restore could not be written: ' . $e->getMessage() );
			}
			if ( isset( $this->parts['at'] ) ) {
				call_user_func( $this->parts['at'], 'kept' );
			}
		}
		foreach ( $keep as $group ) {
			$context->logger()->warning( 'A content group of the backup is not restored: the backup lists no file for it while its directory on this site holds some, and the restore was told to keep the directory as it is', array( 'group' => $group ) );
		}
		foreach ( array_diff( $empty, $keep ) as $group ) {
			$context->logger()->warning( 'A content group\'s directory is replaced by an empty one, as chosen: the backup lists no file for it', array( 'group' => $group ) );
		}
		// What the restore says at its end (SwapStep::completed()).
		foreach ( array_intersect( $emptied, $staged ) as $group ) {
			$context->logger()->warning( 'A content group\'s directory is replaced by an empty one: the backup\'s manifest counts no file for it', array( 'group' => $group ) );
		}
		$context->record( self::RECORD_KEPT, implode( ',', $keep ) );
		$context->record( self::RECORD_EMPTIED, implode( ',', array_values( array_intersect( $emptied, $staged ) ) ) );
		$context->record( self::RECORD_SKIPPED, $unmapped );
		$context->record( self::RECORD_OTHER, in_array( StagingLayout::OTHER, $staged, true ) ? 1 : 0 );
		$context->record( self::RECORD_NOT_HELD, $let ? $missing + $unnamed : 0 );
		$context->record( self::RECORD_NOT_HELD_UNNAMED, $let ? $unnamed : 0 );
		return StepResult::done( __( 'The backup\'s files can be staged here', 'wp-checkpoint' ) );
	}

	/**
	 * A restore nobody attends that goes on, as RestoreJob::ACCEPT_NOT_HELD lets it, although paths would or may be
	 * missing after it (MissingPaths), all of them of a kind a backup does not hold: the job log lists each of them that
	 * the manifest names (MISSING's lines in the groups counted; as many as the manifest's list holds, at most), and
	 * how many it does not name.
	 *
	 * @param JobContext $context Context.
	 * @param string[]   $groups  The groups counted (the restore replaces them).
	 * @param int        $named   How many of the paths MISSING lists in them.
	 * @param int        $unnamed How many the manifest does not name.
	 * @return void
	 * @throws WorkLost When MISSING cannot be read, or does not hold as many as recorded.
	 */
	private function let_not_held( JobContext $context, array $groups, int $named, int $unnamed ): void {
		$context->logger()->warning(
			sprintf( 'Paths the backup does not hold are missing after the restore, %1$s: all of them are of a kind a backup does not hold (%2$s), and the restore option "%3$s" lets a restore nobody attends go on past those. They are moved aside with the directories the restore replaces; each one the backup names is listed below', MissingPaths::ENGLISH_BOTH, NotHeldKinds::ENGLISH, RestoreJob::ACCEPT_NOT_HELD ),
			array(
				'count'   => $named,
				'unnamed' => $unnamed,
				'groups'  => $groups,
			)
		);
		if ( 0 === $named ) {
			// The backup only counts them: nothing to list, and MISSING may not be there (missing() writes it only
			// when it counts a path this site has).
			return;
		}
		$in     = array_flip( $groups );
		$listed = 0;
		$handle = @fopen( RestoreFiles::path( $context->work_path(), RestoreFiles::MISSING ), 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a work file; a warning would put its path into the error log.
		if ( false === $handle ) {
			throw new WorkLost( 'A work file of the restore cannot be read back.' );
		}
		try {
			// As many lines as the manifest's lists hold, at most (Manifest::MAX_UNREAD_PATHS each).
			while ( false !== ( $text = fgets( $handle, 65536 ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition,WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- the idiom of fgets().
				$data = json_decode( $text, true );
				if ( ! is_array( $data ) || ! is_string( $data['p'] ?? null ) || ! is_string( $data['g'] ?? null ) || ! isset( $in[ $data['g'] ] ) ) {
					continue;
				}
				if ( 'not_held' !== ( $data['from'] ?? null ) ) {
					throw new WorkLost( 'A work file of the restore is not what was recorded.' );
				}
				++$listed;
				$context->logger()->warning(
					'Missing after the restore (of a kind a backup does not hold)',
					array(
						'path'  => $data['p'],
						'group' => $data['g'],
					)
				);
			}
		} finally {
			fclose( $handle );
		}
		if ( $listed !== $named ) {
			throw new WorkLost( 'A work file of the restore is not what was recorded.' );
		}
	}

	/**
	 * The named groups the swap would replace by an empty directory although there is something to lose: staged
	 * (or kept already, when this is a replay), no file of the backup mapped into it, and its directory on this
	 * site holds an entry (for plugins: one besides this plugin's own directory, which the restore stages a copy
	 * of whatever the backup holds). By positive evidence only: a directory that is there and cannot be listed
	 * counts as holding something, one that is positively not there does not. What is done about them is the
	 * caller's: asked about, or (where the backup read the group's directory and found it without an entry) replaced and said.
	 *
	 * @param array<string, mixed> $staging Staging file.
	 * @param array<string, mixed> $mapped  Group => files of the backup mapped into it.
	 * @return string[] In the groups' order.
	 */
	private function empty_groups( array $staging, array $mapped ): array {
		$out = array();
		$all = array_merge( (array) $staging['staged'], (array) $staging['kept'] );
		$own = basename( rtrim( str_replace( '\\', '/', (string) ( $this->parts['plugin_dir'] ?? WPCHECKPOINT_DIR ) ), '/' ) );
		foreach ( array_diff( StagingLayout::GROUPS, array( StagingLayout::OTHER ) ) as $group ) {
			if ( ! in_array( $group, $all, true ) || (int) ( $mapped[ $group ] ?? 0 ) > 0 ) {
				continue;
			}
			if ( false !== self::holds_entries( (string) $staging['groups'][ $group ], 'plugins' === $group ? $own : '' ) ) {
				$out[] = $group;
			}
		}
		return $out;
	}

	/**
	 * Whether a directory holds an entry (besides one name): true, false (it lists without one, or is positively
	 * not there), or null when that cannot be told. Stops at the first entry found.
	 *
	 * @param string $dir  Directory.
	 * @param string $skip A name that does not count ('' for none).
	 * @return bool|null
	 */
	public static function holds_entries( string $dir, string $skip ) {
		clearstatcache( true, $dir );
		if ( false === @lstat( $dir ) ) {
			return Paths::positively_gone( $dir ) ? false : null;
		}
		$handle = @opendir( $dir );
		if ( false === $handle ) {
			return null;
		}
		$found = false;
		while ( false !== ( $entry = readdir( $handle ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition,WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- the idiom of readdir().
			if ( '.' !== $entry && '..' !== $entry && ( '' === $skip || $entry !== $skip ) ) {
				$found = true;
				break;
			}
		}
		closedir( $handle );
		return $found;
	}

	/**
	 * The staged groups whose directory is not positively this site's, judged by where it finally is
	 * (LinkedTargets::judge()) against this site's zones (LinkedTargets::zones(): its WordPress directory, the trusted
	 * deployment root, and the directory of its wp-config.php when that is a zone and stands).
	 *
	 * @param array<string, string> $given  Group => directory as WordPress names it.
	 * @param string[]              $staged The staged groups.
	 * @return array<string, array{target: string, verdict: string, at: string}> Group => why it is asked about.
	 */
	private function linked( array $given, array $staged ): array {
		$zones = LinkedTargets::zones(
			rtrim( ABSPATH, '/\\' ),
			isset( $this->parts['trusted_root'] ) ? (string) call_user_func( $this->parts['trusted_root'] ) : '',
			isset( $this->parts['config_dir'] ) ? (string) call_user_func( $this->parts['config_dir'] ) : self::config_dir()
		);
		$out   = array();
		foreach ( $staged as $group ) {
			$why = LinkedTargets::judge( (string) ( $given[ $group ] ?? '' ), $zones );
			if ( LinkedTargets::SITE !== $why['verdict'] ) {
				$out[ $group ] = $why;
			}
		}
		return $out;
	}

	/**
	 * The directory of the wp-config.php this site loads, as found (not resolved): under WP-CLI the one WP-CLI loads
	 * (it reads the file rather than including it, and honours WP_CONFIG_PATH), otherwise the one wp-load.php loads
	 * (LinkedTargets::config_file()). '' when there is none.
	 *
	 * @return string
	 */
	private static function config_dir(): string {
		$file = LinkedTargets::config_location( rtrim( ABSPATH, '/\\' ) );
		return '' === $file ? '' : rtrim( Paths::normalize( dirname( $file ) ), '/' );
	}

	/**
	 * What to do with the groups whose directory is not positively this site's: the answer to the question about these
	 * very groups and directories, or the policy; otherwise the question (no default).
	 *
	 * @param JobContext                                                        $context Context.
	 * @param array<string, array{target: string, verdict: string, at: string}> $linked  Group => why it is asked about.
	 * @return string|StepResult LinkedTargets::SWAP or EXCLUDE, or the question.
	 * @throws TransientFailure When the question's file cannot be written.
	 */
	private function linked_choice( JobContext $context, array $linked ) {
		$abspath = Paths::real( rtrim( ABSPATH, '/\\' ) );
		$id      = LinkedTargets::id( $linked );
		$answers = isset( $context->options()['answers'] ) && is_array( $context->options()['answers'] ) ? $context->options()['answers'] : array();
		$policy  = RestoreJob::options( $context->options() )['policy'][ LinkedTargets::POLICY_KEY ];
		foreach ( array_keys( $answers ) as $other ) {
			if ( 0 === strpos( (string) $other, LinkedTargets::POLICY_KEY . '_' ) && $other !== $id ) {
				// Given for other groups or targets (a link pointed elsewhere since): it holds for none of these.
				$context->logger()->warning( 'An answer given for other content directories than the restore would now ask about is not used', array( 'question' => (string) $other ) );
			}
		}
		$answer = $answers[ $id ] ?? null;
		if ( in_array( $answer, LinkedTargets::CHOICES, true ) ) {
			$choice = (string) $answer;
			$from   = 'answer';
		} elseif ( in_array( $policy, LinkedTargets::CHOICES, true ) ) {
			$choice = (string) $policy;
			$from   = 'policy';
		} else {
			$entries = array();
			$hex     = array();
			foreach ( $linked as $group => $why ) {
				$entries[]     = array(
					'group'    => (string) $group,
					'target'   => Utf8::scrub( $why['target'] ),
					'relation' => LinkedTargets::relation( $why['target'], false === $abspath ? '' : (string) $abspath ),
					'verdict'  => $why['verdict'],
					'at'       => Utf8::scrub( $why['at'] ),
				);
				$hex[ $group ] = array(
					'target'  => bin2hex( $why['target'] ),
					'verdict' => $why['verdict'],
					'at'      => bin2hex( $why['at'] ),
				);
			}
			try {
				ExportPlan::write(
					$context->work_path(),
					RestoreFiles::LINKED,
					array(
						'entries' => $entries,
						'hex'     => $hex, // The directories' bytes and why, for the id: the question lists them only for its own id.
					)
				);
			} catch ( \RuntimeException $e ) {
				throw new TransientFailure( 'A work file of the restore could not be written: ' . $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message.
			}
			$context->logger()->info( 'Content directories that are not positively this site\'s; asked what to do with them', array( 'groups' => $linked ) );
			return RestoreAsk::ask(
				$context,
				array( 'phase' => 'layout' ),
				array(
					array(
						'id'      => $id,
						'kind'    => LinkedTargets::KIND,
						'count'   => count( $linked ),
						'file'    => RestoreFiles::LINKED,
						'choices' => LinkedTargets::CHOICES,
					),
				),
				__( 'Waiting for your decision on 1 question', 'wp-checkpoint' )
			);
		}
		$context->logger()->info(
			'Content directories that are not positively this site\'s',
			array(
				'groups' => $linked,
				'choice' => $choice,
				'from'   => $from,
			)
		);
		return $choice;
	}

	/**
	 * The file system of an entry (not followed when it is a link: a link is renamed where it is), or null
	 * when it is not there.
	 *
	 * @param string $path Path.
	 * @return int|null
	 */
	private function dev( string $path ) {
		if ( isset( $this->parts['dev'] ) ) {
			$dev = call_user_func( $this->parts['dev'], $path );
			return null === $dev ? null : (int) $dev;
		}
		clearstatcache( true, $path );
		$stat = @lstat( $path );
		return false === $stat ? null : (int) $stat['dev'];
	}

	/**
	 * Free bytes on the file system of a directory, or null when this server does not say.
	 *
	 * @param string $dir Directory.
	 * @return float|null
	 */
	private function free( string $dir ) {
		if ( isset( $this->parts['free'] ) ) {
			$free = call_user_func( $this->parts['free'], $dir );
			return null === $free ? null : (float) $free;
		}
		$free = HostFunctions::disk_free_space( $dir );
		return false === $free ? null : $free;
	}

	/**
	 * A byte count for a question (an integer, JobRepository::validate_questions()): capped at PHP_INT_MAX, never
	 * cast past it ((float) PHP_INT_MAX is 2^63 on 64-bit PHP, which an integer cast turns negative).
	 *
	 * @param float $bytes Bytes.
	 * @return int
	 */
	public static function question_bytes( float $bytes ): int {
		return $bytes >= (float) PHP_INT_MAX ? PHP_INT_MAX : (int) max( 0.0, $bytes );
	}

	/**
	 * Whole megabytes for a message, without an integer cast that overflows on 32-bit PHP.
	 *
	 * @param float $mb Megabytes, whole.
	 * @return string
	 */
	private static function mb( float $mb ): string {
		return number_format( $mb, 0, '.', '' );
	}

	/**
	 * Bytes of this plugin's files (the copy the restore stages into plugins).
	 *
	 * @return float
	 * @throws CannotStage When the plugin directory holds more than MAX_PLUGIN_ENTRIES entries.
	 */
	private function plugin_bytes(): float {
		$root  = rtrim( (string) ( $this->parts['plugin_dir'] ?? WPCHECKPOINT_DIR ), '/\\' );
		$bytes = 0.0;
		$seen  = 0;
		$dirs  = array( $root );
		while ( array() !== $dirs ) {
			$dir     = array_pop( $dirs );
			$entries = @scandir( $dir );
			foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				if ( ++$seen > self::MAX_PLUGIN_ENTRIES ) {
					throw new CannotStage( sprintf( 'The directory of WP Checkpoint holds more than %d entries; it is not this plugin as released. Reinstall the plugin, then try again.', self::MAX_PLUGIN_ENTRIES ) );
				}
				$path = $dir . '/' . $entry;
				if ( is_link( $path ) ) {
					continue;
				}
				if ( is_dir( $path ) ) {
					$dirs[] = $path;
				} else {
					$bytes += (float) @filesize( $path );
				}
			}
		}
		return $bytes;
	}

	/**
	 * The staging file.
	 *
	 * @param string $work    Work directory.
	 * @param bool   $settled Whether the record of entries is held to the length and count the staging file has for
	 *                        it (false only while the index phase is still writing the record).
	 * @return array<string, mixed>
	 * @throws WorkLost When it is gone or not the staging file, or the record of entries is not as it was left.
	 */
	public static function staging( string $work, bool $settled = true ): array {
		try {
			$data = ExportPlan::read( $work, RestoreFiles::STAGING );
		} catch ( \RuntimeException $e ) {
			throw new WorkLost( 'The restore\'s staging layout is gone from the work directory.' );
		}
		foreach ( array( 'groups', 'staged', 'parents' ) as $key ) {
			if ( ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
				throw new WorkLost( 'The restore\'s staging layout in the work directory is damaged.' );
			}
		}
		if ( ! isset( $data['random'], $data['storage'] ) || ! is_string( $data['random'] ) || ! is_array( $data['storage'] ) ) {
			throw new WorkLost( 'The restore\'s staging layout in the work directory is damaged.' );
		}
		// What a staging file of an earlier version does not have: no group kept, no other name of the content directory.
		$data['kept']    = isset( $data['kept'] ) && is_array( $data['kept'] ) ? array_values( array_map( 'strval', $data['kept'] ) ) : array();
		$data['prefix']  = isset( $data['prefix'] ) && is_string( $data['prefix'] ) ? $data['prefix'] : '';
		$data['apart']   = isset( $data['apart'] ) && is_string( $data['apart'] ) && false === strpos( $data['apart'], '/' ) ? $data['apart'] : '';
		$data['unasked'] = isset( $data['unasked'] ) && is_array( $data['unasked'] ) ? array_values( array_map( 'strval', $data['unasked'] ) ) : array();
		// Not of the staging file: the entries of the content directory judged by where they are, from their own record.
		$record = RestoreFiles::path( $work, RestoreFiles::OTHER_ENTRIES );
		try {
			$data['entries'] = OtherEntries::read( $record );
		} catch ( \UnexpectedValueException $e ) {
			throw new WorkLost( 'A work file of the restore is damaged: ' . $e->getMessage() );
		}
		// Once the index phase has left the record, it is as long as it was then and holds as many entries. A staging
		// file of an earlier version, or of a restore still in that phase, says neither.
		if ( $settled && isset( $data['entries_bytes'], $data['entries_count'] ) ) {
			clearstatcache( true, $record );
			$size = is_file( $record ) ? (int) filesize( $record ) : 0;
			if ( ! is_int( $data['entries_bytes'] ) || ! is_int( $data['entries_count'] ) || $size !== $data['entries_bytes'] || count( $data['entries'] ) !== $data['entries_count'] ) {
				throw new WorkLost( 'A work file of the restore is not as long as recorded; the work directory was changed.' );
			}
		}
		return $data;
	}

	/**
	 * The layout the staging file describes.
	 *
	 * @param array<string, mixed> $staging Staging file.
	 * @param Job                  $job     Job.
	 * @return StagingLayout
	 * @throws WorkLost When it does not describe a layout.
	 */
	public static function layout_of( array $staging, Job $job ): StagingLayout {
		try {
			// The entries of the content directory that are no other content of this restore: the one the backup's
			// manifest places its content directory under (StagingLayout::content_apart()), and the ones left out
			// for where they are on this site.
			$off = '' === (string) ( $staging['apart'] ?? '' ) ? array() : array( (string) $staging['apart'] );
			foreach ( (array) ( $staging['entries'] ?? array() ) as $name => $entry ) {
				if ( ! empty( $entry['off'] ) ) {
					$off[] = (string) $name;
				}
			}
			return new StagingLayout( $staging['groups'], $job->storage_token, $job->id, (string) $staging['random'], array_map( 'strval', $staging['storage'] ), (string) ( $staging['prefix'] ?? '' ), $off );
		} catch ( \InvalidArgumentException $e ) {
			throw new WorkLost( 'The restore\'s staging layout in the work directory is damaged.' );
		}
	}

	/**
	 * Where a line leaves the key records: its path under the staging root, its parent, its top-level entry.
	 *
	 * @param StagingLayout      $layout Layout.
	 * @param array<string, int> $parents Parent => index.
	 * @param array{p: string}   $line    Parsed line.
	 * @return array{path: string, parent: int, top: string, raw: string, any: string}
	 */
	private static function position( StagingLayout $layout, array $parents, array $line ): array {
		$map = $layout->map( $line['p'] );
		if ( null === $map || ! isset( $parents[ $layout->parent( $map['group'] ) ] ) ) {
			return array(
				'path'   => '',
				'parent' => -1,
				'top'    => '',
				'raw'    => self::top_entry( $layout->canonical( $line['p'] ) ),
				'any'    => self::other_top( $layout->canonical( $line['p'] ) ),
			);
		}
		return array(
			'path'   => $map['group'] . '/' . $map['relative'],
			'parent' => $parents[ $layout->parent( $map['group'] ) ],
			'top'    => StagingLayout::OTHER === $map['group'] ? explode( '/', $map['relative'] )[0] : '',
			'raw'    => self::top_entry( $layout->canonical( $line['p'] ) ),
			'any'    => self::other_top( $layout->canonical( $line['p'] ) ),
		);
	}

	/**
	 * The line of the index at an offset.
	 *
	 * @param resource $handle   Index.
	 * @param int      $offset   Offset.
	 * @param Manifest $manifest Manifest.
	 * @return array{p: string, b: int}
	 * @throws WorkLost When there is no line there.
	 */
	private static function line_at( $handle, int $offset, Manifest $manifest ): array {
		if ( 0 !== fseek( $handle, $offset ) ) {
			throw new WorkLost( 'The files index the check extracted is shorter than recorded.' );
		}
		$text = fgets( $handle, IndexLine::MAX_LINE_BYTES + 2 );
		if ( false === $text ) {
			throw new WorkLost( 'The files index the check extracted is shorter than recorded.' );
		}
		return self::parse( $text, $manifest );
	}

	/**
	 * Parse an index line (the check parsed each already: a failure here is a changed work directory).
	 *
	 * @param string   $text     Line.
	 * @param Manifest $manifest Manifest.
	 * @return array{p: string, b: int}
	 * @throws WorkLost When it is not an index line.
	 */
	private static function parse( string $text, Manifest $manifest ): array {
		try {
			$line = IndexLine::files( rtrim( $text, "\n" ), $manifest->chunk_bytes() );
		} catch ( IndexLineError $e ) {
			throw new WorkLost( 'The files index the check extracted changed in the work directory.' );
		}
		return array(
			'p' => $line['p'],
			'b' => $line['b'],
		);
	}

	/**
	 * The first unmapped paths, for the log.
	 *
	 * @param string $file UNMAPPED.
	 * @return string[]
	 */
	private static function listed( string $file ): array {
		$out    = array();
		$handle = @fopen( $file, 'rb' );
		if ( false === $handle ) {
			return $out;
		}
		for ( $read = 0; $read < self::MAX_LISTED; ) {
			$text = fgets( $handle );
			if ( false === $text ) {
				break;
			}
			++$read;
			$data = json_decode( $text, true );
			if ( is_array( $data ) && isset( $data['p'] ) && is_string( $data['p'] ) ) {
				$out[] = $data['p'];
			}
		}
		fclose( $handle );
		return $out;
	}

	/**
	 * JSON of a work record; a failure throws (the record is read back).
	 *
	 * @param array<string, mixed> $data Data.
	 * @return string
	 * @throws TransientFailure When it cannot be encoded.
	 */
	private static function json( array $data ): string {
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			throw new TransientFailure( 'A work record of the restore could not be encoded.' );
		}
		return $json;
	}

	/**
	 * A bucket file.
	 *
	 * @param string $keys KEYS directory.
	 * @param int    $b    Bucket.
	 * @return string
	 */
	private static function bucket( string $keys, int $b ): string {
		return $keys . DIRECTORY_SEPARATOR . sprintf( '%03d', $b );
	}

	/**
	 * Append to a work file.
	 *
	 * @param string $file File.
	 * @param string $text Text.
	 * @return void
	 * @throws TransientFailure When it cannot be written in full.
	 */
	private static function append( string $file, string $text ): void {
		$handle = @fopen( $file, 'ab' );
		if ( false === $handle ) {
			throw new TransientFailure( 'A work file of the restore could not be written.' );
		}
		$written = @fwrite( $handle, $text );
		$closed  = @fclose( $handle );
		if ( strlen( $text ) !== $written || ! $closed ) {
			throw new TransientFailure( 'A work file of the restore could not be written.' );
		}
	}

	/**
	 * Cut an appended work file back to its committed length; fail when it is shorter. A file never
	 * written is length 0.
	 *
	 * @param string $path   File.
	 * @param int    $length Committed length.
	 * @return void
	 * @throws WorkLost When the file is shorter than committed.
	 * @throws TransientFailure When it cannot be cut.
	 */
	private static function truncate_to( string $path, int $length ): void {
		clearstatcache( true, $path );
		$size = is_file( $path ) ? (int) filesize( $path ) : ( 0 === $length ? 0 : -1 );
		if ( $size < $length ) {
			throw new WorkLost( 'A work file of the restore is shorter than recorded; the work directory was changed.' );
		}
		if ( $size > $length ) {
			$handle = @fopen( $path, 'r+b' );
			if ( false === $handle || ! ftruncate( $handle, $length ) ) {
				throw new TransientFailure( 'A work file of the restore could not be cut back to its committed length.' );
			}
			fclose( $handle );
		}
	}

	/**
	 * The message for a directory on another file system than the one it is swapped within.
	 *
	 * @param string $live  Directory.
	 * @param string $where Its parent.
	 * @return string
	 */
	private static function other_disk( string $live, string $where ): string {
		return sprintf( 'The directory %1$s is on another disk than %2$s, where the restore stages its replacement. The restore swaps directories by renaming, which cannot cross disks, so it could not put the old one back if something went wrong. Move %1$s onto the same disk as %2$s, then try again. If it has to stay on its own disk, make your own copy of %1$s and restore by hand instead: the backup is a standard zip archive whose files and database (as SQL) can be restored without WP Checkpoint.', $live, $where );
	}

	/**
	 * Whether a path is the root of a file system.
	 *
	 * @param string $dir Directory.
	 * @return bool
	 */
	public static function is_root( string $dir ): bool {
		$dir = rtrim( str_replace( '\\', '/', $dir ), '/' );
		return '' === $dir || 1 === preg_match( '#\A[A-Za-z]:\z#', $dir ) || 1 === preg_match( '#\A//[^/]+/[^/]+\z#', $dir );
	}

	/**
	 * Whether any of the paths is $dir or inside it.
	 *
	 * @param string   $dir   Directory.
	 * @param string[] $paths Paths.
	 * @return bool
	 */
	private static function holds( string $dir, array $paths ): bool {
		foreach ( $paths as $path ) {
			if ( self::within( $dir, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether $path is $dir or inside it (resolved paths, compared without case: refusing is the safe answer).
	 *
	 * @param string $dir  Directory.
	 * @param string $path Path.
	 * @return bool
	 */
	public static function within( string $dir, string $path ): bool {
		$dir  = strtolower( rtrim( str_replace( '\\', '/', $dir ), '/' ) );
		$path = strtolower( rtrim( str_replace( '\\', '/', $path ), '/' ) );
		return $dir === $path || 0 === strpos( $path . '/', $dir . '/' );
	}

	/**
	 * Nothing to do: the probes remove what they create, and everything else is in the work directory,
	 * which the engine removes.
	 *
	 * @param JobContext $context Context.
	 * @return void
	 */
	public function cleanup( JobContext $context ): void {
		unset( $context );
	}
}
