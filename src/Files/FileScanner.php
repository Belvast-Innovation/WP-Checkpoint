<?php
/**
 * Walks the directories a backup covers and lists every file, one bounded unit at a time.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Files;

use WPCheckpoint\Archive\EntryPath;
use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Archive\Packer;
use WPCheckpoint\Support\Listing;
use WPCheckpoint\Support\Paths;
use WPCheckpoint\Support\Utf8;

/**
 * Pure PHP: the roots (absolute directory, the archive path prefix its
 * files get, subtrees to skip) and the exclusions are injected. One
 * scan_unit() call handles at most UNIT_ENTRIES directory entries and
 * returns a state that fully describes where to continue: the current
 * root, and for every open directory its path and the last entry name
 * already handled. Continuing lists that directory again and goes on
 * after that name, which works because every listing is sorted the same
 * way (see sorted_names()).
 *
 * The walk is iterative with an explicit stack, so a deeply nested tree
 * costs stack entries, not call frames. A content root that is a link is
 * followed within the limits of Links::root_refusal() and reported; links
 * below a root are never followed and are counted as skipped; a directory
 * that cannot be told apart from a link (Links::state() "unknown") is
 * entered only where it resolves to exactly where it is listed, and counted
 * as a link otherwise (in_place()); special files (fifo, socket,
 * device) are skipped; an unreadable file or directory is recorded (the
 * pre-flight asks the user to confirm before backing up without it) and
 * the walk goes on.
 * Directories are not listed in the index: the archive holds files, and
 * an empty directory is not part of a backup.
 *
 * Every file line carries the archive path "p", the size "b" and the
 * modification time "m"; no hash. Hashing happens while the packer reads
 * the file anyway, and the manifest step refuses an index whose lines
 * lack hashes (see T032), so a scan is never mistaken for a hashed index.
 *
 * Sibling names that collide under PathKey (case, Unicode form) are
 * reported once per directory: on Windows and macOS they extract onto one
 * file. The check is per directory because that is the only place such
 * collisions can occur; a whole-site set would not fit in memory.
 */
final class FileScanner {

	const UNIT_ENTRIES = 1000;

	/**
	 * Why an entry is skipped (skipped()): a directory not to back up here, or one whose archive paths are
	 * another group's (left out and listed as unreadable).
	 */
	const SKIP    = 'skip';
	const COLLIDE = 'collide';

	/**
	 * The finding (a counter and a list of the summary) for the entries left out as COLLIDE: an entry of the content
	 * directory at the archive path of a content group whose directory it is not.
	 */
	const GROUP_PATHS = 'group_paths';

	const MAX_LISTED = 50;

	/**
	 * Directory names whose subtree is summed up (lists.heavy) so the
	 * pre-flight can offer to leave them out: build and version-control
	 * trees that are never needed to restore a site. Nested ones count
	 * towards the outermost. Nothing is excluded by this list; the user
	 * decides.
	 */
	const HEAVY_NAMES = array( 'node_modules', '.git', '.svn', '.hg' );

	/**
	 * Roots: group, path (absolute), prefix (archive path, no trailing slash), skip (absolute paths not to enter,
	 * nor to lead into), also (absolute paths not to enter only), collide (not to enter, listed as GROUP_PATHS),
	 * hold (what a root that is a link must not lead to or above: Links::root_verdict()), refuse (why the root is
	 * not scanned at all, '' when it is): see ScanRoots::resolve().
	 *
	 * @var array<int, array{group: string, path: string, prefix: string, skip: string[], also: string[], hold: string[], collide: string[], refuse: string}>
	 */
	private $roots;

	/**
	 * Exclusions.
	 *
	 * @var Exclusions
	 */
	private $exclusions;

	/**
	 * Largest file a backup can hold here and which limit applies (Packer::max_file_bytes()).
	 *
	 * @var array{bytes: int, limited_by: string}
	 */
	private $max_file;

	/**
	 * The WordPress directory (ABSPATH): a root that is a link must not lead to it or above it.
	 *
	 * @var string
	 */
	private $abspath;

	/**
	 * Shows where a root that is a link leads, for the warning (JobPresenter::clean() in production).
	 *
	 * @var callable
	 */
	private $mask;

	/**
	 * Link test: function( string $path ): string, one of the Links constants (Links::state(); tests inject).
	 *
	 * @var callable
	 */
	private $link_state;

	/**
	 * Whether a "link" answer can only have come from probing a directory's entries (Links::only_probed(); tests inject).
	 *
	 * @var callable
	 */
	private $probed;

	/**
	 * What entries are compared with (in_place(), skipped()): function( string $root ): string, the root's real path
	 * as a comparison key (Links::key()). Tests put the link's own spelling in its place to show what that would lose.
	 *
	 * @var callable
	 */
	private $root_base;

	/**
	 * Where each path recorded as unreadable goes, besides the first MAX_LISTED in the state (all of them, in order:
	 * the step writes them to a work file the manifest takes them from).
	 *
	 * @var callable|null
	 */
	private $unread;

	/**
	 * Listings of directories already made in this unit for Listing::kind() (of a name it cannot look at, whose
	 * directory it lists to see whether the name is gone): each directory once per unit, however many such names.
	 *
	 * @var array<string, array<int, string>|null>
	 */
	private $listings = array();

	/**
	 * Per root: the skipped directories by comparison key. 'skip' and 'also' as SKIP, by Links::key() (the real
	 * path, or the spelling when it does not resolve); 'collide' as COLLIDE, by the real path of the directory the
	 * entry is in and the entry's own name (never where a link of that name leads).
	 *
	 * @var array<int, array<string, string>>
	 */
	private $skip_keys = array();

	/**
	 * Per root, once known this request: its real path as a comparison key ('' when it does not resolve).
	 *
	 * @var array<int, string>
	 */
	private $real_roots = array();

	/**
	 * Constructor.
	 *
	 * @param array<int, array{group: string, path: string, prefix: string, skip?: string[], also_skip?: string[], hold?: string[], collide?: string[], refuse?: string}> $roots Roots in scan order (ScanRoots::resolve()).
	 * @param Exclusions                                                                                                                                                  $exclusions Exclusions.
	 * @param int                                                                                                                                                         $int_size   PHP_INT_SIZE of the platform.
	 * @param int                                                                                                                                                         $chunk_bytes Content chunk size (bounds the largest indexable file).
	 * @param array{abspath?: string, mask?: callable, link_state?: callable, probed?: callable, root_base?: callable, unread?: callable}                                 $options    'unread': function( string $p ): void, called with every path recorded as unreadable;
	 *                                                                                                                                                                                'abspath': the WordPress directory ('' refuses every root that is a link);
	 *                                                                                                                                       'mask': function( string $path ): string for the target of a followed root (without it the
	 *                                                                                                                                       target is not shown); 'link_state': the link test (Links::state()); 'probed': whether a link
	 *                                                                                                                                       answer can only have come from probing the entries (Links::only_probed()); 'root_base': what entries are
	 *                                                                                                                                                          compared with (the root's real path, Links::key()).
	 */
	public function __construct( array $roots, Exclusions $exclusions, int $int_size = PHP_INT_SIZE, int $chunk_bytes = Manifest::DEFAULT_CHUNK, array $options = array() ) {
		$this->roots = array();
		foreach ( $roots as $root ) {
			$this->roots[] = array(
				'group'   => (string) $root['group'],
				'path'    => rtrim( (string) $root['path'], '/\\' ),
				'prefix'  => trim( (string) $root['prefix'], '/' ),
				'skip'    => array_map(
					static function ( $path ): string {
						return rtrim( (string) $path, '/\\' );
					},
					isset( $root['skip'] ) ? (array) $root['skip'] : array()
				),
				// Only skipped, never a reason to refuse the root (ScanRoots: the other roots, the groups not chosen).
				'also'    => isset( $root['also_skip'] ) ? array_map( 'strval', (array) $root['also_skip'] ) : array(),
				'hold'    => isset( $root['hold'] ) ? array_map( 'strval', (array) $root['hold'] ) : array(),
				'refuse'  => isset( $root['refuse'] ) ? (string) $root['refuse'] : '',
				// Left out, and listed as GROUP_PATHS (ScanRoots: an entry at another group's path).
				'collide' => isset( $root['collide'] ) ? array_map( 'strval', (array) $root['collide'] ) : array(),
			);
		}
		foreach ( $this->roots as $i => $root ) {
			// By real path (the spelling when it does not resolve yet): a root reached through a link lists its
			// entries under the link's spelling, and the skipped directories may be configured either way.
			$this->skip_keys[ $i ] = array();
			foreach ( array_merge( $root['skip'], $root['also'] ) as $dir ) {
				$this->skip_keys[ $i ][ Links::key( $dir ) ] = self::SKIP;
			}
			foreach ( $root['collide'] as $dir ) {
				// The entry of that name itself, not where a link of that name leads (a link is never entered, and
				// the directory it leads to is not at the group's path): its directory's real path and its name.
				$key = Links::key( Links::key( dirname( $dir ) ) . '/' . basename( $dir ), false );
				if ( ! isset( $this->skip_keys[ $i ][ $key ] ) ) {
					$this->skip_keys[ $i ][ $key ] = self::COLLIDE;
				}
			}
		}
		$this->exclusions = $exclusions;
		$this->max_file   = Packer::max_file_bytes( $chunk_bytes, $int_size );
		$this->abspath    = isset( $options['abspath'] ) ? (string) $options['abspath'] : '';
		$this->mask       = isset( $options['mask'] ) && is_callable( $options['mask'] ) ? $options['mask'] : static function (): string {
			return '(not shown)';
		};
		$this->link_state = isset( $options['link_state'] ) && is_callable( $options['link_state'] ) ? $options['link_state'] : array( Links::class, 'state' );
		$this->probed     = isset( $options['probed'] ) && is_callable( $options['probed'] ) ? $options['probed'] : array( Links::class, 'only_probed' );
		$this->root_base  = isset( $options['root_base'] ) && is_callable( $options['root_base'] ) ? $options['root_base'] : array( Links::class, 'key' );
		$this->unread     = isset( $options['unread'] ) && is_callable( $options['unread'] ) ? $options['unread'] : null;
	}

	/**
	 * The state a scan starts from.
	 *
	 * @return array<string, mixed>
	 */
	public static function initial_state(): array {
		return array(
			'root'         => 0,
			'stack'        => array(),
			'done'         => false,
			'counts'       => array(
				'files'            => 0,
				'bytes'            => 0,
				'directories'      => 0,
				'excluded'         => 0,
				'links'            => 0,
				'special'          => 0,
				'unreadable'       => 0,
				'bad_names'        => 0,
				'collisions'       => 0,
				'too_large'        => 0,
				'over_volume'      => 0,
				'invalid_patterns' => 0,
				'heavy'            => 0,
				'undecided'        => 0,
				self::GROUP_PATHS  => 0,
			),
			'lists'        => array(
				'unreadable'      => array(),
				self::GROUP_PATHS => array(),
				'too_large'       => array(),
				'over_volume'     => array(),
				'heavy'           => array(),
			),
			'warnings'     => array(),
			'limits'       => array(),
			// Every path recorded as unreadable, counted (the lists keep MAX_LISTED of them).
			'unread_paths' => 0,
			// The groups whose own directory could not be read: listed, entered, or looked at.
			'unread_roots' => array(),
		);
	}

	/**
	 * Handle up to UNIT_ENTRIES entries and return where to continue.
	 *
	 * @param array<string, mixed> $state State from initial_state() or a previous call.
	 * @param callable             $emit  function( array{p: string, b: int, m: int} $line ): void.
	 * @return array<string, mixed>
	 */
	public function scan_unit( array $state, callable $emit ): array {
		// The threshold this scanner judges with, for the summary: the review reads it from there, never recomputes it.
		$state['limits'] = array(
			'max_file_bytes' => $this->max_file['bytes'],
			'max_file_limit' => $this->max_file['limited_by'],
			'volume_bytes'   => Packer::VOLUME_BYTES,
		);
		if ( ! empty( $state['done'] ) ) {
			return $state;
		}
		if ( array() === $state['stack'] && 0 === (int) $state['root'] && 0 === (int) $state['counts']['directories'] ) {
			foreach ( $this->exclusions->invalid() as $glob ) {
				$this->warn( $state, 'invalid_patterns', 'An exclusion pattern could not be used: ' . $glob );
			}
		}
		$handled        = 0;
		$this->listings = array(); // A unit's own: a listing made in an earlier unit may be out of date.
		while ( $handled < self::UNIT_ENTRIES ) {
			if ( array() === $state['stack'] ) {
				if ( (int) $state['root'] >= count( $this->roots ) ) {
					$state['done'] = true;
					return $state;
				}
				$root = $this->roots[ (int) $state['root'] ];
				if ( ! $this->root_usable( $state, $root ) ) {
					++$state['root'];
					continue;
				}
				$state['stack'] = array(
					array(
						'dir'   => '',
						'after' => '',
					),
				);
			}
			$frame = $state['stack'][ count( $state['stack'] ) - 1 ];
			$root  = $this->roots[ (int) $state['root'] ];
			$abs   = '' === $frame['dir'] ? $root['path'] : $root['path'] . '/' . $frame['dir'];
			$names = $this->sorted_names( $abs );
			// A directory that lists but cannot be entered holds what its names say, and none of it can be looked at
			// (every look fails as if it were gone): one unreadable entry, as one that does not list. One that lists
			// nothing has nothing missing, entered or not.
			if ( null === $names || ( array() !== $names && ! Listing::enterable( $abs ) ) ) {
				$this->record( $state, 'unreadable', $this->archive_path( $root, $frame['dir'] ) );
				if ( '' === $frame['dir'] ) {
					// Its group's directory: not listed (with no file, that would say the group was empty).
					$this->unread_root( $state, $root['group'] );
				}
				array_pop( $state['stack'] );
				$this->leave( $state );
				continue;
			}
			if ( '' === $frame['dir'] ) {
				// The root's own directory was listed, and the most entries a listing of it had (it is listed again
				// each time the scan comes back to it): with none in any listing, the group was empty. A directory
				// that lost its entries while it was scanned did not have none.
				$state['group_states'][ $root['group'] ] = ScanRoots::LISTED;
				$state['root_entries'][ $root['group'] ] = max( count( $names ), (int) ( $state['root_entries'][ $root['group'] ] ?? 0 ) );
			}
			if ( '' === $frame['after'] ) {
				++$state['counts']['directories'];
				foreach ( PathKey::collisions( $names ) as $group ) {
					++$state['counts']['collisions'];
					$this->warn( $state, 'collisions', 'These names differ only in case or Unicode form and would overwrite each other when restored on Windows or macOS: ' . $this->archive_path( $root, $frame['dir'] ) . ' [' . implode( ', ', $group ) . ']' );
				}
			}
			$entered = false;
			foreach ( $names as $name ) {
				if ( '' !== $frame['after'] && strcmp( $name, $frame['after'] ) <= 0 ) {
					continue;
				}
				++$handled;
				$frame['after']                                 = $name;
				$state['stack'][ count( $state['stack'] ) - 1 ] = $frame;
				$rel = '' === $frame['dir'] ? $name : $frame['dir'] . '/' . $name;
				$sub = $this->enter( $state, $root, $rel, $abs . '/' . $name, $emit, isset( $frame['heavy'] ) ? (string) $frame['heavy'] : '' );
				if ( null !== $sub ) {
					$state['stack'][] = $sub;
					$entered          = true;
					break;
				}
				if ( $handled >= self::UNIT_ENTRIES ) {
					return $state;
				}
			}
			if ( ! $entered ) {
				array_pop( $state['stack'] );
				$this->leave( $state );
			}
		}
		return $state;
	}

	/**
	 * Whether a content root is scanned; a root that is not is reported (and counted as unreadable, so the
	 * pre-flight asks before backing up without it). A root that is a link is followed when Links::root_refusal()
	 * allows it, and the report says so and where it leads (masked).
	 *
	 * @param array<string, mixed>                                                                                                                  $state State (updated).
	 * @param array{group: string, path: string, prefix: string, skip: string[], also: string[], hold: string[], collide: string[], refuse: string} $root  Root.
	 * @return bool
	 */
	private function root_usable( array &$state, array $root ): bool {
		if ( '' !== $root['refuse'] ) {
			$this->warn( $state, 'unreadable', sprintf( 'The "%1$s" content directory was not scanned: %2$s (%3$s).', $root['group'], $root['refuse'], $root['prefix'] ), true );
			$state['group_states'][ $root['group'] ] = ScanRoots::UNREAD;
			return false;
		}
		$verdict = Links::root_verdict( $root['path'], $this->abspath, $root['skip'], $this->link_state, $root['hold'] );
		if ( $verdict['unknown'] ) {
			$this->undecided( $state );
		}
		if ( '' !== $verdict['refusal'] ) {
			$this->warn( $state, 'unreadable', sprintf( $verdict['link'] ? 'The "%1$s" content directory is a link and was not scanned: %2$s (%3$s).' : 'The "%1$s" content directory was not scanned: %2$s (%3$s).', $root['group'], Links::refusal_text( $verdict['refusal'], $verdict['link'] ), $root['prefix'] ), true );
			$state['group_states'][ $root['group'] ] = ScanRoots::UNREAD;
			return false;
		}
		if ( ! $verdict['link'] && ! is_dir( $root['path'] ) ) {
			$this->warn( $state, 'unreadable', 'A content directory is missing and was not scanned: ' . $root['prefix'], true );
			$kind                                    = Listing::kind( $root['path'] );
			$state['group_states'][ $root['group'] ] = Listing::GONE === $kind ? ScanRoots::ABSENT : ScanRoots::UNREAD;
			if ( Listing::UNKNOWN === $kind ) {
				// Not something else at its path (a file): it cannot be looked at.
				$this->unread_root( $state, $root['group'] );
			}
			return false;
		}
		if ( $verdict['link'] ) {
			$target = Paths::real( $root['path'] );
			$this->warn( $state, 'links', sprintf( 'The "%1$s" content directory is a link; the directory it leads to was backed up (%2$s -> %3$s).', $root['group'], $root['prefix'], (string) call_user_func( $this->mask, false === $target ? '' : $target ) ), true );
		}
		// Where the root leads, for the pack step to see whether it still leads there (a hash, not a path).
		$state['root_ids'][ $root['prefix'] ] = Links::fingerprint( $root['path'] );
		// The group whose files are listed under this prefix, for the manifest step to count each group's files.
		$state['root_groups'][ $root['prefix'] ] = $root['group'];
		// Not read yet: listed when its own directory has been (scan_unit()).
		$state['group_states'][ $root['group'] ] = ScanRoots::UNREAD;
		return true;
	}

	/**
	 * Whether an entry is one of the directories its root skips, and why (SKIP, COLLIDE; '' when not): by the keys
	 * of the constructor. Links below a root are never followed, so the root's real path and the entry's relative
	 * path are the entry's real path.
	 *
	 * @param array<string, mixed>                                                                                                                  $state State.
	 * @param array{group: string, path: string, prefix: string, skip: string[], also: string[], hold: string[], collide: string[], refuse: string} $root  Root.
	 * @param string                                                                                                                                $rel   Path relative to the root.
	 * @param string                                                                                                                                $abs   Absolute path as listed.
	 * @return string
	 */
	private function skipped( array $state, array $root, string $rel, string $abs ): string {
		$index = (int) $state['root'];
		$keys  = isset( $this->skip_keys[ $index ] ) ? $this->skip_keys[ $index ] : array();
		if ( array() === $keys ) {
			return '';
		}
		$key = Links::key( $abs, false );
		if ( isset( $keys[ $key ] ) ) {
			return $keys[ $key ];
		}
		$real = $this->real_root( $index, $root );
		$key  = Links::key( $real . '/' . $rel, false );
		return '' !== $real && isset( $keys[ $key ] ) ? $keys[ $key ] : '';
	}

	/**
	 * A root's real path as a comparison key, once per request ('' when it does not resolve).
	 *
	 * @param int                  $index Root index.
	 * @param array<string, mixed> $root  Root.
	 * @return string
	 */
	private function real_root( int $index, array $root ): string {
		if ( ! isset( $this->real_roots[ $index ] ) ) {
			$this->real_roots[ $index ] = false === Paths::real( (string) $root['path'] ) ? '' : (string) call_user_func( $this->root_base, (string) $root['path'] );
		}
		return $this->real_roots[ $index ];
	}

	/**
	 * Whether an entry resolves to exactly where it is listed: the root's real path and its relative path.
	 *
	 * @param array<string, mixed> $state State.
	 * @param array<string, mixed> $root  Root.
	 * @param string               $rel   Path relative to the root.
	 * @param string               $abs   Absolute path as listed.
	 * @return bool
	 */
	private function in_place( array $state, array $root, string $rel, string $abs ): bool {
		$real = $this->real_root( (int) $state['root'], $root );
		return '' !== $real && false !== Paths::real( $abs ) && Links::key( $abs ) === Links::key( $real . '/' . $rel, false );
	}

	/**
	 * Count a directory whose link state could not be told, and say once what was done instead.
	 *
	 * @param array<string, mixed> $state State (updated).
	 * @return void
	 */
	private function undecided( array &$state ): void {
		$state['counts']['undecided'] = ( isset( $state['counts']['undecided'] ) ? (int) $state['counts']['undecided'] : 0 ) + 1;
		if ( 1 === $state['counts']['undecided'] ) {
			$this->warn( $state, 'undecided', 'This server does not let PHP tell every link apart; link detection fell back to a containment check: directories were scanned where they resolve to exactly where they are listed, and left out otherwise.', true );
		}
	}

	/**
	 * Handle one entry. Returns a new stack frame when it is a directory to enter.
	 *
	 * @param array<string, mixed>                                                                                                                  $state State (updated).
	 * @param array{group: string, path: string, prefix: string, skip: string[], also: string[], hold: string[], collide: string[], refuse: string} $root  Root.
	 * @param string                                                                                                                                $rel   Path relative to the root.
	 * @param string                                                                                                                                $abs   Absolute path.
	 * @param callable                                                                                                                              $emit  Line sink.
	 * @param string                                                                                                                                $heavy The heavy directory this entry is under ('' when none).
	 * @return array{dir: string, after: string, heavy?: string}|null
	 * @throws \RuntimeException When the byte total exceeds what the platform can count.
	 */
	private function enter( array &$state, array $root, string $rel, string $abs, callable $emit, string $heavy = '' ) {
		$p = $root['prefix'] . '/' . $rel;
		if ( Utf8::scrub( $p ) !== $p || null !== EntryPath::problem( $p ) ) {
			++$state['counts']['bad_names'];
			$this->warn( $state, 'bad_names', 'A file or directory was skipped because its name cannot be stored in an archive: ' . $root['prefix'] . '/' . Utf8::scrub( $rel ) );
			return null;
		}
		// A symbolic link, or on Windows a directory junction, which is_link() does not report (right after is_link(),
		// is_dir() and is_file() are both false for a junction too, observed on the Windows CI runner: without this
		// it was counted as a special file and stayed out only because is_dir() was false).
		$link = (string) call_user_func( $this->link_state, $abs );
		if ( Links::LINK === $link && (bool) call_user_func( $this->probed, $abs ) && $this->in_place( $state, $root, $rel, $abs ) ) {
			// Judged a link only through what is inside it (Windows without readlink(): a junction as its first entry
			// makes a plain directory look redirected), yet it resolves exactly where it is listed, which such a link
			// never does: a plain directory, not to be left out with everything in it. Only then: where is_link() or
			// readlink() said so, it stays a link (realpath() does not resolve a volume mount point, which would
			// look in place).
			$link = Links::PLAIN;
		}
		if ( Links::LINK === $link ) {
			++$state['counts']['links'];
			return null;
		}
		if ( Links::UNKNOWN === $link && false === Paths::real( $abs ) ) {
			// Not resolvable at all (gone since the listing, or the host refuses): no evidence of a link, so the
			// pre-flight asks, as for anything unreadable.
			$this->undecided( $state );
			$this->record( $state, 'unreadable', $p );
			return null;
		}
		if ( Links::UNKNOWN === $link ) {
			// Whether it is a link cannot be told here (a Windows host without readlink()). What not entering links
			// guards against is taking the backup outside the root, or into a loop, or backing a directory up twice;
			// the positive evidence against all three is that the entry resolves to exactly where it is listed (no
			// link below a root is entered, so the root's real path and the relative path are where it should be).
			// Such an entry is handled like any other; one that resolves anywhere else is left out like a link and
			// reported. The fallback itself is reported once, however many directories it checks.
			$this->undecided( $state );
			if ( ! $this->in_place( $state, $root, $rel, $abs ) ) {
				++$state['counts']['links'];
				$this->warn( $state, 'links', 'A directory that resolves to another place than where it is listed was left out: ' . $p );
				return null;
			}
		}
		$skipped = $this->skipped( $state, $root, $rel, $abs );
		if ( self::COLLIDE === $skipped ) {
			// A finding of its own, with what it is: nothing here could not be read.
			$this->record( $state, self::GROUP_PATHS, $p );
			$this->warn( $state, self::GROUP_PATHS, sprintf( '%1$s in the content directory is not in the backup: in a backup that path is the "%2$s" group\'s, and this site has that group\'s directory in another place.', $p, strtolower( basename( $p ) ) ), true );
			return null;
		}
		if ( '' !== $skipped || $this->exclusions->excludes( $p ) ) {
			++$state['counts']['excluded'];
			return null;
		}
		if ( is_dir( $abs ) ) {
			$frame = array(
				'dir'   => $rel,
				'after' => '',
			);
			if ( '' !== $heavy ) {
				$frame['heavy'] = $heavy;
			} elseif ( in_array( basename( $rel ), self::HEAVY_NAMES, true ) ) {
				++$state['counts']['heavy'];
				if ( count( $state['lists']['heavy'] ) < self::MAX_LISTED ) {
					$state['lists']['heavy'][ $p ] = 0;
					$frame['heavy']                = $p;
				}
			}
			return $frame;
		}
		$kind = Listing::kind( $abs, $this->listings );
		if ( Listing::REGULAR !== $kind ) {
			if ( Listing::UNKNOWN === $kind ) {
				// Listed, and not to be looked at: not one that went away since the listing.
				$this->record( $state, 'unreadable', $p );
			} elseif ( Listing::GONE !== $kind ) {
				++$state['counts']['special'];
			}
			return null;
		}
		if ( ! is_readable( $abs ) ) {
			$this->record( $state, 'unreadable', $p );
			return null;
		}
		$stat = @stat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
		if ( false === $stat ) {
			$this->record( $state, 'unreadable', $p );
			return null;
		}
		$size = (int) $stat['size'];
		if ( $size > $this->max_file['bytes'] ) {
			$this->record( $state, 'too_large', $p );
		} elseif ( $size > Packer::VOLUME_BYTES ) {
			$this->record( $state, 'over_volume', $p );
		}
		$emit(
			array(
				'p' => $p,
				'b' => $size,
				'm' => (int) $stat['mtime'],
			)
		);
		++$state['counts']['files'];
		if ( $size > PHP_INT_MAX - (int) $state['counts']['bytes'] ) {
			// The manifest records the total as an integer; a total this platform cannot count would fail the
			// export at the very end. Stop at the scan, with the reason (32-bit PHP counts to 2 GB).
			throw new \RuntimeException( sprintf( 'The files to back up add up to more than this server\'s %d-bit PHP can count; run the backup on 64-bit PHP or exclude directories.', PHP_INT_SIZE * 8 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a number.
		}
		$state['counts']['bytes'] += $size;
		if ( '' !== $heavy && isset( $state['lists']['heavy'][ $heavy ] ) ) {
			$state['lists']['heavy'][ $heavy ] = min( PHP_INT_MAX - $size, (int) $state['lists']['heavy'][ $heavy ] ) + $size;
		}
		return null;
	}

	/**
	 * After a directory is popped: an empty stack moves to the next root.
	 *
	 * @param array<string, mixed> $state State (updated).
	 * @return void
	 */
	private function leave( array &$state ): void {
		if ( array() === $state['stack'] ) {
			++$state['root'];
		}
	}

	/**
	 * Entry names of a directory in a stable order, or null when it cannot be listed.
	 *
	 * The order must be identical on every listing, on every PHP version and
	 * locale, because a resumed scan relies on "everything after the last
	 * handled name". sort() without a flag would compare numeric-looking
	 * names as numbers; SORT_STRING compares bytes.
	 *
	 * @param string $dir Directory.
	 * @return string[]|null
	 */
	private function sorted_names( string $dir ) {
		$listing = Listing::of( $dir );
		if ( ! $listing->listable() ) {
			return null; // Recorded by the caller.
		}
		$names = $listing->names();
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * Name a group whose own directory could not be read (once).
	 *
	 * @param array<string, mixed> $state State (updated).
	 * @param string               $group Group.
	 * @return void
	 */
	private function unread_root( array &$state, string $group ): void {
		// A scan a version before this began has no place for it in its state yet.
		$roots = isset( $state['unread_roots'] ) && is_array( $state['unread_roots'] ) ? $state['unread_roots'] : array();
		if ( ! in_array( $group, $roots, true ) ) {
			$roots[] = $group;
		}
		$state['unread_roots']           = $roots;
		$state['group_states'][ $group ] = ScanRoots::UNREAD;
	}

	/**
	 * Archive path of a directory relative to a root.
	 *
	 * @param array{group: string, path: string, prefix: string, skip: string[], also: string[], hold: string[], collide: string[], refuse: string} $root Root.
	 * @param string                                                                                                                                $rel  Relative directory ('' for the root).
	 * @return string
	 */
	private function archive_path( array $root, string $rel ): string {
		return '' === $rel ? $root['prefix'] : $root['prefix'] . '/' . $rel;
	}

	/**
	 * Name the groups whose own directory could not be looked at when the roots were resolved (ScanRoots's "unseen":
	 * they get no root, so the scan never comes to them): each is a group whose directory could not be read, and its
	 * path is not in the backup. Called once, as the scan starts.
	 *
	 * @param array<string, mixed> $state  State (updated).
	 * @param string[]             $groups Groups.
	 * @return void
	 */
	public function unseen_roots( array &$state, array $groups ): void {
		foreach ( $groups as $group ) {
			$this->record( $state, 'unreadable', ScanRoots::prefix( (string) $group ) );
			$this->unread_root( $state, (string) $group );
		}
	}

	/**
	 * Count a listed finding and keep the first MAX_LISTED paths.
	 *
	 * @param array<string, mixed> $state State (updated).
	 * @param string               $kind  'unreadable', 'too_large', 'over_volume' or GROUP_PATHS.
	 * @param string               $p     Archive path.
	 * @return void
	 */
	private function record( array &$state, string $kind, string $p ): void {
		// A scan a version before this finding began has no place for it in its state yet.
		$state['counts'][ $kind ] = (int) ( $state['counts'][ $kind ] ?? 0 ) + 1;
		$state['lists'][ $kind ]  = isset( $state['lists'][ $kind ] ) && is_array( $state['lists'][ $kind ] ) ? $state['lists'][ $kind ] : array();
		if ( count( $state['lists'][ $kind ] ) < self::MAX_LISTED ) {
			$state['lists'][ $kind ][] = $p;
		}
		if ( 'unreadable' === $kind ) {
			$state['unread_paths'] = (int) ( $state['unread_paths'] ?? 0 ) + 1;
			if ( null !== $this->unread ) {
				call_user_func( $this->unread, $p );
			}
		}
	}

	/**
	 * Count a warning and keep the first MAX_LISTED texts (a root's always).
	 *
	 * @param array<string, mixed> $state   State (updated).
	 * @param string               $counter Counter to increment (already incremented by some callers: see collisions).
	 * @param string               $text    Warning text (relative paths only; a followed root's target through the mask).
	 * @param bool                 $always  Keep it past MAX_LISTED (what happened to a whole root).
	 * @return void
	 */
	private function warn( array &$state, string $counter, string $text, bool $always = false ): void {
		if ( 'invalid_patterns' === $counter || 'unreadable' === $counter ) {
			++$state['counts'][ $counter ];
		}
		// What happened to a whole root (at most one text per root) is never crowded out by per-entry warnings.
		if ( $always || count( $state['warnings'] ) < self::MAX_LISTED ) {
			$state['warnings'][] = $text;
		}
	}
}
