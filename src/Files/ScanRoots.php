<?php
/**
 * Where the content groups of a site live on disk.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Files;

use WPCheckpoint\Archive\Completeness;
use WPCheckpoint\Support\HostFunctions;
use WPCheckpoint\Support\Listing;
use WPCheckpoint\Support\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * The WordPress side of the scanner: turns the manifest's content groups
 * (plugins, themes, uploads, mu-plugins, other-content) into roots for
 * FileScanner. The archive path "p" is canonical (prefix()): a named
 * group's files under "wp-content/<group>" and the rest of the content
 * directory under "wp-content", wherever the site has the directories and
 * whatever it calls them, so a restore puts each path into its group by
 * the path alone.
 */
final class ScanRoots {

	const GROUPS = array( 'plugins', 'themes', 'uploads', 'mu-plugins', 'other-content' );

	/**
	 * Roots for the requested groups, in scan order.
	 *
	 * @param string[]              $groups      Content groups (subset of GROUPS).
	 * @param string                $storage_dir The plugin's storage directory, never scanned.
	 * @param array<string, string> $overrides   Group => absolute directory (tests); defaults come from WordPress.
	 * @return array{roots: array<int, array{group: string, path: string, prefix: string, skip: string[], also_skip: string[], collide: string[], hold: string[], refuse: string, own?: string[], mark?: array{state: string, reason: string, record: bool}}>, warnings: string[], states: array<string, string>, sources: array<string, string>}
	 */
	public static function resolve( array $groups, string $storage_dir = '', array $overrides = array() ): array {
		return self::resolve_dirs( array_merge( self::wordpress_directories(), $overrides ), $groups, $storage_dir );
	}

	/**
	 * The roots of resolve() with every directory given (abspath, content and each of GROUPS), not asked of
	 * WordPress: the generated layouts of the tests call it without WordPress.
	 *
	 * @param array<string, string> $dirs        Directories.
	 * @param string[]              $groups      Content groups (subset of GROUPS).
	 * @param string                $storage_dir The plugin's storage directory, never scanned.
	 * @return array{roots: array<int, array{group: string, path: string, prefix: string, skip: string[], also_skip: string[], collide: string[], hold: string[], refuse: string, own?: string[], mark?: array{state: string, reason: string, record: bool}}>, warnings: string[], states: array<string, string>, sources: array<string, string>}
	 */
	public static function resolve_dirs( array $dirs, array $groups, string $storage_dir = '' ): array {
		$warnings = array();
		$chosen   = array();
		$others   = array();
		$states   = array();
		$sources  = array();
		$marks    = array();
		foreach ( self::GROUPS as $group ) {
			$path = rtrim( Paths::normalize( (string) $dirs[ $group ] ), '/' );
			if ( ! in_array( $group, $groups, true ) ) {
				if ( 'other-content' !== $group && '' !== $path ) {
					$others[] = $path; // Not chosen: no root backs it up (skipped wherever it lies).
				}
				continue;
			}
			if ( '' !== $path ) {
				$sources[ $group ] = $path; // Where this site has the group, whether or not it is there now.
			}
			if ( '' === $path || ! is_dir( $path ) ) {
				// Not a directory to scan: what is at its path, judged once (judge_path()), goes with a mark root.
				$judged           = '' === $path ? self::judged( self::UNREAD, Completeness::REASON_NOT_A_DIRECTORY ) : self::judge_path( $path );
				$states[ $group ] = $judged['state'];
				$marks[ $group ]  = $judged;
				$warnings[]       = self::judged_text( $group, $judged );
				continue;
			}
			$chosen[ $group ] = $path;
		}
		$storage = '' === $storage_dir ? array() : array( rtrim( Paths::normalize( $storage_dir ), '/' ) );
		$content = rtrim( Paths::normalize( (string) $dirs['content'] ), '/' );
		$abspath = (string) $dirs['abspath'];

		// 1. The scan's judgement of each group directory (Links::root_verdict()): neither a group directory nor
		// where a link leads may be or hold the WordPress directory or (for a group) the content directory, be the
		// root of the file system, or lie in the storage.
		// A refused group stays a root (the scan reports it) but adds nothing below: its place is not skipped by
		// any other root, and it takes no directory from another group.
		$real    = array();
		$refused = array();
		$links   = array();
		foreach ( $chosen as $group => $path ) {
			$real[ $group ] = self::place( $path ); // As Links::key(); a path not there by its nearest ancestor that is.
			$verdict        = Links::root_verdict( $path, $abspath, $storage, null, 'other-content' === $group ? array() : array( $content ) );
			if ( '' !== $verdict['refusal'] ) {
				$refused[ $group ] = true;
			}
			if ( $verdict['link'] ) {
				$links[ $group ] = true;
			}
		}

		// 2. One directory, one root: a group whose directory is the same as another's (by real path) is backed
		// up as part of that one: the content directory first, then a group whose directory is not a link (it is
		// where the files are), then the earlier group. Nothing is left out.
		$keepers = array_keys( $chosen );
		usort(
			$keepers,
			static function ( string $a, string $b ) use ( $links, $chosen ): int {
				$rank  = static function ( string $group ) use ( $links ): int {
					return 'other-content' === $group ? 0 : ( isset( $links[ $group ] ) ? 2 : 1 );
				};
				$order = array_flip( array_keys( $chosen ) );
				return array( $rank( $a ), $order[ $a ] ) <=> array( $rank( $b ), $order[ $b ] );
			}
		);
		$kept = array();
		foreach ( $keepers as $group ) {
			// Also for a group that would be refused on its own (a group set to the content directory, which the
			// content directory's root backs up): its files are backed up, so nothing needs asking about.
			foreach ( $kept as $other => $unused ) {
				if ( ! isset( $refused[ $other ] ) && $real[ $other ] === $real[ $group ] ) {
					$warnings[] = 'The "' . $group . '" directory is the same directory as the "' . $other . '" directory and is backed up as part of it.';
					// Its files are in the backup as the other group's: nothing was read as this group's.
					$states[ $group ] = self::UNREAD;
					$marks[ $group ]  = self::judged( self::UNREAD, Completeness::REASON_MERGED );
					continue 2;
				}
			}
			$kept[ $group ] = self::prefix( $group );
		}

		// 3. Roots in scan order. Each skips the plugin's storage, the groups not chosen, and the directories of
		// the other roots (those roots back them up under their own paths), all by real path. A named group's
		// files are archived under "wp-content/<group>" wherever its directory is and whatever it is called
		// (prefix()), so a directory of the content directory that has a group's name without being that group's
		// directory would give the same archive paths: it is left out ('collide'; the scan lists it as a finding of its
		// own and says so when it meets one, FileScanner::GROUP_PATHS); whether or not that group is backed up (a restore reads the
		// path as the group's all the same). No two roots have one archive path: each group has its own.
		$roots = array();
		foreach ( $chosen as $group => $path ) {
			if ( ! isset( $kept[ $group ] ) ) {
				continue;
			}
			$prefix = $kept[ $group ];
			$root   = array(
				'group'     => $group,
				'path'      => $path,
				'prefix'    => $prefix,
				'skip'      => $storage,
				'also_skip' => $others,
				'collide'   => array(),
				'hold'      => 'other-content' === $group ? array() : array( $content ),
				'refuse'    => '',
			);
			foreach ( array_keys( $kept ) as $other ) {
				if ( $other === $group ) {
					continue;
				}
				if ( ! isset( $refused[ $other ] ) ) {
					$root['also_skip'][] = $chosen[ $other ];
				}
			}
			if ( 'other-content' === $group ) {
				// Each named group's own path, whatever is there and whatever became of the group (scanned, a mark,
				// refused, not chosen): what was done with it is that group's to say, never the content directory's
				// (a link there is not a link of the content directory, a file there not one of its files).
				$root['own'] = array();
				foreach ( self::GROUPS as $named ) {
					$own = 'other-content' === $named ? '' : rtrim( Paths::normalize( (string) $dirs[ $named ] ), '/' );
					if ( '' !== $own ) {
						$root['own'][] = $own;
					}
				}
				// By place(), not by Links::key(): a path that is not there would be compared as written, and one site
				// given in two spellings (a web request, WP-CLI) would have this entry in one resolution and not the other.
				$apart = array_map( array( self::class, 'place' ), array_map( 'strval', array_merge( $root['skip'], $root['also_skip'] ) ) );
				foreach ( self::GROUPS as $named ) {
					if ( 'other-content' === $named ) {
						continue;
					}
					$there = $path . '/' . $named;
					$own   = rtrim( Paths::normalize( (string) $dirs[ $named ] ), '/' );
					if ( '' !== $own && self::place( $there ) === self::place( $own ) ) {
						continue; // The group's own directory.
					}
					if ( in_array( self::place( $there ), $apart, true ) ) {
						continue; // Another group's directory under this name: skipped as that, and nothing of it is at this path.
					}
					$root['collide'][] = $there;
				}
			}
			$roots[] = $root;
		}
		// 4. Every chosen group without a root to scan gets a mark root, after all the others (so the roots that are
		// scanned keep their places in a scan begun before the marks were): the scan comes to it, enters nothing, and
		// records what the mark says (FileScanner::root_usable()), whoever builds the scanner from these roots.
		foreach ( self::GROUPS as $group ) {
			if ( ! isset( $marks[ $group ] ) ) {
				continue;
			}
			$roots[] = self::mark_root( $group, (string) $dirs[ $group ], $marks[ $group ] );
		}
		return array(
			'roots'    => $roots,
			'states'   => $states,
			'sources'  => $sources,
			'warnings' => $warnings,
		);
	}

	/**
	 * The root of a group with no directory to scan: the scan comes to it, enters nothing, and records its conclusion.
	 *
	 * @param string                                             $group  Group.
	 * @param string                                             $path   The group's path as given.
	 * @param array{state: string, reason: string, record: bool} $judged Its conclusion.
	 * @return array{group: string, path: string, prefix: string, skip: string[], also_skip: string[], collide: string[], hold: string[], refuse: string, mark: array{state: string, reason: string, record: bool}}
	 */
	private static function mark_root( string $group, string $path, array $judged ): array {
		return array(
			'group'     => $group,
			'path'      => rtrim( Paths::normalize( $path ), '/' ),
			'prefix'    => self::prefix( $group ),
			'skip'      => array(),
			'also_skip' => array(),
			'collide'   => array(),
			'hold'      => array(),
			'refuse'    => '',
			'mark'      => $judged,
		);
	}

	/**
	 * The roots of resolve_dirs() with some chosen groups held out of the scan as kept changing (a scan that started
	 * over MAX_RESCANS times, Jobs\FileScanStep): each is resolved as a group not chosen, at the path recorded for it
	 * (whatever its path is now: what it is there no longer moves the other roots), and gets a mark root that records
	 * it as not read, for REASON_KEPT_CHANGING, its prefix among the entries that could not be read.
	 *
	 * @param array<string, string> $dirs        Directories (as resolve_dirs()).
	 * @param string[]              $groups      Content groups chosen.
	 * @param string                $storage_dir The plugin's storage directory.
	 * @param array<string, string> $held        Group => the path recorded for it.
	 * @return array{roots: array<int, array<string, mixed>>, warnings: string[], states: array<string, string>, sources: array<string, string>}
	 */
	public static function resolve_held( array $dirs, array $groups, string $storage_dir, array $held ): array {
		$held = array_intersect_key( $held, array_flip( $groups ) );
		foreach ( $held as $group => $path ) {
			$dirs[ $group ] = $path;
		}
		$resolved = self::resolve_dirs( $dirs, array_values( array_diff( $groups, array_keys( $held ) ) ), $storage_dir );
		foreach ( self::GROUPS as $group ) {
			if ( ! isset( $held[ $group ] ) ) {
				continue;
			}
			$judged                       = self::judged( self::UNREAD, Completeness::REASON_KEPT_CHANGING );
			$resolved['roots'][]          = self::mark_root( $group, $held[ $group ], $judged );
			$resolved['states'][ $group ] = self::UNREAD;
			$resolved['warnings'][]       = self::judged_text( $group, $judged );
			$path                         = rtrim( Paths::normalize( $held[ $group ] ), '/' );
			if ( '' !== $path ) {
				$resolved['sources'][ $group ] = $path;
			}
		}
		return $resolved;
	}

	/**
	 * What a resolution is made of, to tell whether the next one is the same (Jobs\FileScanStep compares them on every
	 * tick of a scan). Every path is compared by where it is (place()), not by how it is spelled. 'groups': each chosen
	 * group's own: the place of its path, where that path finally leads (Links::fingerprint()), whether the path given
	 * is a link, its directory's identity (node()), and the conclusion of its mark root if it has one; a group held out
	 * (resolve_held()) by its recorded path alone, as written: it is not listed, so where that path leads now changes
	 * nothing of the scan (what it changes of the other roots is in their own resolution, below). 'context': the
	 * content, WordPress and storage directories by place and identity (not whether the path given is a link: the
	 * WordPress directory is a "current" link in one spelling only), the groups chosen and the paths of the ones not.
	 * 'whole': all of it with every root as resolved, its paths by place: two resolutions with one 'whole' give the
	 * same roots.
	 *
	 * @param array{roots: array<int, array<string, mixed>>} $resolved    A resolution.
	 * @param array<string, string>                          $dirs        The directories it was made from.
	 * @param string[]                                       $groups      The groups chosen.
	 * @param string                                         $storage_dir The storage directory.
	 * @param array<string, string>                          $held        The groups held out (group => recorded path).
	 * @return array{groups: array<string, string>, context: string, whole: string}
	 */
	public static function signature( array $resolved, array $dirs, array $groups, string $storage_dir, array $held = array() ): array {
		clearstatcache( true ); // A link pointed elsewhere in this process is seen (the realpath cache would not).
		// Every path by its place(): one directory spelled two ways (a web request and WP-CLI) is not a change.
		$at       = static function ( string $path ): array {
			$path = rtrim( Paths::normalize( $path ), '/' );
			return array( self::place( $path ), '' === $path ? '' : Links::fingerprint( $path ), '' !== $path && is_link( $path ), self::node( $path ) );
		};
		$own      = array();
		$roots    = array();
		$recorded = array();
		foreach ( $held as $path ) {
			$recorded[] = rtrim( Paths::normalize( (string) $path ), '/' );
		}
		foreach ( $resolved['roots'] as $root ) {
			$group = (string) $root['group'];
			$kept  = isset( $held[ $group ] ) && isset( $root['mark'] );
			// A held group's mark root: by its path, not by what is there now.
			$here    = $kept ? array( rtrim( Paths::normalize( (string) $root['path'] ), '/' ) ) : $at( (string) $root['path'] );
			$roots[] = array( self::placed( $root, $recorded ), $here );
			if ( in_array( $group, $groups, true ) ) {
				$own[ $group ] = self::digest( array( $kept ? array( rtrim( Paths::normalize( (string) $held[ $group ] ), '/' ) ) : $at( (string) ( $dirs[ $group ] ?? '' ) ), $root['mark'] ?? null ) );
			}
		}
		ksort( $own ); // Every chosen group has a root: one to scan, or a mark root (merged, absent, held, not read).
		$others = array();
		foreach ( self::GROUPS as $group ) {
			if ( ! in_array( $group, $groups, true ) ) {
				$others[ $group ] = $at( (string) ( $dirs[ $group ] ?? '' ) );
			}
		}
		// The content, WordPress and storage directories by where they are and which directory is there; whether the
		// path given is a link is not compared (the WordPress directory is a "current" link in one spelling only).
		$where   = static function ( string $path ): array {
			return array( self::place( $path ), self::node( rtrim( Paths::normalize( $path ), '/' ) ) );
		};
		$context = self::digest( array( $where( (string) ( $dirs['content'] ?? '' ) ), $where( (string) ( $dirs['abspath'] ?? '' ) ), $where( $storage_dir ), array_values( $groups ), $others ) );
		return array(
			'groups'  => $own,
			'context' => $context,
			'whole'   => self::digest( array( $roots, $context ) ),
		);
	}

	/**
	 * Where a path is, whatever way it is spelled: its real path (Links::key()); for a path that does not resolve (a
	 * group directory that is not there), the real path of its nearest ancestor that does, with the rest as written;
	 * as written when none does (then two spellings differ: the direction of "changed"); '' stays ''. The WordPress
	 * directory is given resolved in a web request (__DIR__) and as written in WP-CLI (--path, through a "current"
	 * link), so one site gives one directory two spellings; compared as written, a scan would start over at every
	 * switch between the two.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function place( string $path ): string {
		$path = rtrim( Paths::normalize( $path ), '/' );
		if ( '' === $path ) {
			return '';
		}
		if ( 1 === preg_match( '/\A[A-Za-z]:\z/', $path ) ) {
			$path .= '/'; // A drive's root: "C:" alone is the drive's current directory.
		}
		$rest = '';
		$at   = $path;
		while ( false === Paths::real( '' === $at ? '/' : $at ) ) {
			$cut = strrpos( $at, '/' );
			// No ancestor resolves: the root of the file system, of a drive, or of a network share (//host, //host/share).
			if ( false === $cut || $cut <= 1 || ':' === substr( $at, $cut - 1, 1 ) || 1 === preg_match( '#\A//[^/]+(?:/[^/]+)?\z#', $at ) ) {
				return Links::key( $path, false );
			}
			$rest = substr( $at, $cut ) . $rest;
			$at   = substr( $at, 0, $cut );
		}
		$key = Links::key( '' === $at ? '/' : $at ) . $rest;
		return Paths::is_windows() ? strtolower( $key ) : $key;
	}

	/**
	 * A resolved root with every path in it given as its place(), for the signature; the recorded path of a group held
	 * out (in another root's paths to skip) as it is written: what is there now is not listed, so where it leads does
	 * not start the scan over.
	 *
	 * @param array<string, mixed> $root Root.
	 * @param string[]             $held The recorded paths of the groups held out, normalized.
	 * @return array<string, mixed>
	 */
	private static function placed( array $root, array $held ): array {
		$place = static function ( string $path ) use ( $held ): string {
			$written = rtrim( Paths::normalize( $path ), '/' );
			return in_array( $written, $held, true ) ? $written : self::place( $path );
		};
		foreach ( array( 'path', 'skip', 'also_skip', 'collide', 'hold', 'own' ) as $key ) {
			if ( ! isset( $root[ $key ] ) ) {
				continue;
			}
			$root[ $key ] = is_array( $root[ $key ] ) ? array_map( $place, array_map( 'strval', $root[ $key ] ) ) : $place( (string) $root[ $key ] );
		}
		return $root;
	}

	/**
	 * Which directory (or file) a path leads to, by identity: the device and inode stat() gives through it ('' when it
	 * cannot be looked at, or the platform gives no inode). A directory replaced by another at the same path (moved
	 * aside, a new one made in its place) has the same real path and another node.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function node( string $path ): string {
		if ( '' === $path ) {
			return '';
		}
		clearstatcache( true, $path );
		$stat = @stat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would put the path into the error log.
		return false === $stat || 0 === (int) $stat['ino'] ? '' : (int) $stat['dev'] . ':' . (int) $stat['ino'];
	}

	/**
	 * A hash of a value of strings, integers, booleans, null and arrays of them, by their exact bytes (a path that is
	 * not valid UTF-8 included, which JSON would refuse or replace): each value tagged with its type, each string and
	 * each array with its length, each key with its own.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function digest( $value ): string {
		$encode = static function ( $value ) use ( &$encode ): string {
			if ( is_array( $value ) ) {
				$out = 'a' . count( $value ) . '{';
				foreach ( $value as $key => $item ) {
					$out .= $encode( $key ) . $encode( $item );
				}
				return $out . '}';
			}
			if ( is_string( $value ) ) {
				return 's' . strlen( $value ) . ':' . $value;
			}
			if ( is_int( $value ) ) {
				return 'i' . $value . ';';
			}
			if ( is_bool( $value ) ) {
				return $value ? 't' : 'f';
			}
			return 'n';
		};
		return hash( 'sha256', $encode( $value ) );
	}

	/**
	 * The site's directories as WordPress reports them (abspath, content and each of GROUPS): what resolve() resolves.
	 *
	 * @return array<string, string>
	 */
	public static function directories(): array {
		return self::wordpress_directories();
	}

	/**
	 * A group's conclusion when its directory is not scanned: its state, why (a Completeness reason code; '' for a
	 * group positively not there), and whether its path goes into the list of entries that could not be read.
	 *
	 * @param string $state  ABSENT or UNREAD.
	 * @param string $reason Completeness::REASON_* ('' with ABSENT).
	 * @return array{state: string, reason: string, record: bool}
	 */
	public static function judged( string $state, string $reason = '' ): array {
		return array(
			'state'  => $state,
			'reason' => $reason,
			'record' => Completeness::REASON_CANNOT_BE_READ === $reason || Completeness::REASON_KEPT_CHANGING === $reason,
		);
	}

	/**
	 * The one judgement of what is at a group's path when it is not a directory the scan can enter, at the
	 * resolution and again at the scan (the path may change in between): positively not there (also a link whose
	 * last target is positively not there): ABSENT; something else than a directory (a file, a special file, a link
	 * to one): NOT_A_DIRECTORY; anything that cannot be looked at (also a link that leads there, a loop of links, or
	 * readlink() not available to follow one): CANNOT_BE_READ. By positive evidence only (Listing::kind()).
	 *
	 * @param string $path The group's path as given.
	 * @return array{state: string, reason: string, record: bool}
	 */
	public static function judge_path( string $path ): array {
		$listings = array();
		for ( $hops = 0; $hops <= self::MAX_LINK_HOPS; $hops++ ) {
			$kind = Listing::kind( $path, $listings );
			if ( Listing::GONE === $kind ) {
				return self::judged( self::ABSENT );
			}
			if ( Listing::REGULAR === $kind || Listing::OTHER === $kind ) {
				return self::judged( self::UNREAD, Completeness::REASON_NOT_A_DIRECTORY );
			}
			if ( Listing::LINK !== $kind ) {
				// UNKNOWN; or a directory by its own entry that stat() through the path does not reach.
				break;
			}
			clearstatcache( true, $path );
			$through = @stat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would put the path into the error log.
			if ( false !== $through ) {
				// It leads somewhere that can be looked at (readlink() not needed): no directory, or one that was not
				// reached when the caller looked (changed since: not read).
				if ( 0040000 === ( (int) $through['mode'] & 0170000 ) ) {
					break;
				}
				return self::judged( self::UNREAD, Completeness::REASON_NOT_A_DIRECTORY );
			}
			$target = HostFunctions::readlink( $path );
			if ( false === $target || '' === $target ) {
				break;
			}
			$target   = Paths::normalize( $target );
			$absolute = 0 === strpos( $target, '/' ) || 1 === preg_match( '#\A[A-Za-z]:/#', $target );
			$path     = $absolute ? $target : rtrim( Paths::normalize( dirname( $path ) ), '/' ) . '/' . $target;
		}
		return self::judged( self::UNREAD, Completeness::REASON_CANNOT_BE_READ );
	}

	/**
	 * The most links judge_path() follows (Linux's own limit is 40).
	 */
	const MAX_LINK_HOPS = 40;

	/**
	 * The reason code of a refusal of Links::root_verdict(), one for each: NOT_A_DIRECTORY is not one (where the root
	 * leads is judged by judge_path()).
	 */
	const REFUSALS = array(
		Links::FILESYSTEM_ROOT => Completeness::REASON_REFUSED_ROOT,
		Links::HOLDS_SITE      => Completeness::REASON_REFUSED_SITE,
		Links::SITE_UNKNOWN    => Completeness::REASON_REFUSED_SITE_UNKNOWN,
		Links::INTO_SKIPPED    => Completeness::REASON_REFUSED_STORAGE,
		Links::HOLDS_GROUP     => Completeness::REASON_REFUSED_CONTENT,
	);

	/**
	 * What the resolution says of a group it gives a mark root.
	 *
	 * @param string                                             $group  Group.
	 * @param array{state: string, reason: string, record: bool} $judged Its conclusion.
	 * @return string
	 */
	private static function judged_text( string $group, array $judged ): string {
		switch ( $judged['reason'] ) {
			case Completeness::REASON_CANNOT_BE_READ:
				return 'The directory of the "' . $group . '" group (or where it leads) cannot be looked at and was not backed up.';
			case Completeness::REASON_NOT_A_DIRECTORY:
				return 'The path of the "' . $group . '" group is not a directory (a file, or a link to something that is not a directory) and was not backed up.';
			case Completeness::REASON_KEPT_CHANGING:
				return 'The directory of the "' . $group . '" group (or where it leads) kept changing while the backup listed the files, and was not backed up.';
			default:
				return 'The directory of the "' . $group . '" group does not exist and was not backed up.';
		}
	}

	/**
	 * What a backup knows of a content group it was to hold (the manifest's files.groups.<group>.state): its
	 * directory was read (LISTED: the files counted for it are the files it had; with none counted, the directory
	 * had no entry at all); it was not there, by positive evidence (ABSENT); or the backup does not say what it
	 * held (UNREAD: refused, not listable, backed up as part of another group, or whether it was there could not be
	 * told). Only LISTED says what the group held.
	 */
	const LISTED = 'listed';
	const ABSENT = 'absent';
	const UNREAD = 'unread';
	/**
	 * Its directory was read and had entries, and the archive has no file of it (left out by a pattern or in the
	 * review, not readable, directories only): said by the manifest step, which knows what was archived.
	 */
	const NOT_ARCHIVED = 'not-archived';
	const STATES       = array( self::LISTED, self::ABSENT, self::UNREAD, self::NOT_ARCHIVED );

	/**
	 * The prefix an archive path is under: the longest of the prefixes that is the path or holds it ('' when none
	 * does). The one rule by which a path of the files index belongs to a root, and so to a content group: the
	 * pack step finds the directory a line is read from by it, and the manifest step counts each group's files by
	 * it.
	 *
	 * @param string[] $prefixes Root prefixes (no trailing slash).
	 * @param string   $p        Archive path.
	 * @return string
	 */
	public static function prefix_of( array $prefixes, string $p ): string {
		$best = '';
		foreach ( $prefixes as $candidate ) {
			$candidate = (string) $candidate;
			if ( ( $p === $candidate || 0 === strpos( $p, $candidate . '/' ) ) && strlen( $candidate ) > strlen( $best ) ) {
				$best = $candidate;
			}
		}
		return $best;
	}

	/**
	 * The layout of the archive paths prefix() gives (the manifest's files.layout).
	 */
	const LAYOUT = 'canonical';

	/**
	 * The archive path prefix of a group: the canonical one, whatever the group's directory is called on this site
	 * and wherever it is. A named group's files are under "wp-content/<group>", the rest of the content directory
	 * under "wp-content".
	 *
	 * @param string $group Group.
	 * @return string
	 */
	public static function prefix( string $group ): string {
		return 'other-content' === $group ? 'wp-content' : 'wp-content/' . $group;
	}

	/**
	 * Each content group's live directory on this site (other-content: the content directory itself), as
	 * WordPress reports them, resolved and normalised: a directory reached through a link is named by where
	 * it is (the swap renames that directory, and staging goes next to it), a missing one by its resolved
	 * parent and its name. On a multisite network, uploads is the main site's upload directory whichever site
	 * the request runs for: another site's ("uploads/sites/N") is inside it.
	 *
	 * @return array<string, string>
	 */
	public static function site_directories(): array {
		return array_map( array( self::class, 'resolved' ), self::site_directories_as_given() );
	}

	/**
	 * Each content group's live directory as WordPress reports it, normalised but not resolved: a directory that is
	 * a link is named by the link (the restore judges each by where it finally is, LinkedTargets).
	 * On a multisite network they are the main site's, whichever site the request runs for (wordpress_directories()).
	 *
	 * @return array<string, string>
	 */
	public static function site_directories_as_given(): array {
		$dirs = self::wordpress_directories();
		$out  = array();
		foreach ( self::GROUPS as $group ) {
			$out[ $group ] = rtrim( $dirs[ $group ], '/' );
		}
		return $out;
	}

	/**
	 * A directory where it is: realpath(), or its parent's with its name when it does not exist; as given when
	 * neither resolves.
	 *
	 * @param string $dir Directory.
	 * @return string
	 */
	public static function resolved( string $dir ): string {
		$real = realpath( $dir );
		if ( false === $real ) {
			$parent = realpath( dirname( $dir ) );
			$real   = false === $parent ? false : rtrim( $parent, '/\\' ) . '/' . basename( $dir );
		}
		return false === $real ? $dir : rtrim( Paths::normalize( $real ), '/' );
	}

	/**
	 * The site's directories as WordPress reports them.
	 *
	 * @return array<string, string>
	 */
	private static function wordpress_directories(): array {
		// The network's directories, whichever of its sites the request runs for: WordPress answers for the current
		// site (another site's uploads are "uploads/sites/N", inside the main site's; a site's own theme root
		// setting or filter), and a backup, like a restore, is of the network. Asked as the main site.
		$switched = function_exists( 'is_multisite' ) && is_multisite() && ! is_main_site();
		if ( $switched ) {
			switch_to_blog( get_main_site_id() );
		}
		try {
			$uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : array();
			$themes  = function_exists( 'get_theme_root' ) ? Paths::normalize( get_theme_root() ) : Paths::normalize( WP_CONTENT_DIR ) . '/themes';
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
		return array(
			'abspath'       => Paths::normalize( ABSPATH ),
			'content'       => Paths::normalize( WP_CONTENT_DIR ),
			'plugins'       => defined( 'WP_PLUGIN_DIR' ) ? Paths::normalize( WP_PLUGIN_DIR ) : Paths::normalize( WP_CONTENT_DIR ) . '/plugins',
			'mu-plugins'    => defined( 'WPMU_PLUGIN_DIR' ) ? Paths::normalize( WPMU_PLUGIN_DIR ) : Paths::normalize( WP_CONTENT_DIR ) . '/mu-plugins',
			'themes'        => $themes,
			'uploads'       => isset( $uploads['basedir'] ) ? Paths::normalize( (string) $uploads['basedir'] ) : Paths::normalize( WP_CONTENT_DIR ) . '/uploads',
			'other-content' => Paths::normalize( WP_CONTENT_DIR ),
		);
	}
}
