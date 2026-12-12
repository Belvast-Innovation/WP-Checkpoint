<?php
/**
 * Where the content groups of a site live on disk.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Files;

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
	 * @return array{roots: array<int, array{group: string, path: string, prefix: string, skip: string[], also_skip: string[], collide: string[], hold: string[], refuse: string}>, warnings: string[], states: array<string, string>, sources: array<string, string>, unseen: string[]}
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
	 * @return array{roots: array<int, array{group: string, path: string, prefix: string, skip: string[], also_skip: string[], collide: string[], hold: string[], refuse: string}>, warnings: string[], states: array<string, string>, sources: array<string, string>, unseen: string[]}
	 */
	public static function resolve_dirs( array $dirs, array $groups, string $storage_dir = '' ): array {
		$warnings = array();
		$chosen   = array();
		$others   = array();
		$states   = array();
		$sources  = array();
		$unseen   = array();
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
				// Not there by positive evidence, or not read: which of the two the backup's manifest says of the group.
				$kind             = '' === $path ? Listing::OTHER : Listing::kind( $path );
				$states[ $group ] = Listing::GONE === $kind ? self::ABSENT : self::UNREAD;
				if ( Listing::UNKNOWN === $kind ) {
					// Not something else at its path, not gone: it cannot be looked at. The scan names it as a group whose
					// own directory could not be read (FileScanStep, FileScanner::unseen_roots()).
					$unseen[]   = $group;
					$warnings[] = 'The directory of the "' . $group . '" group cannot be looked at and was not backed up.';
				} else {
					$warnings[] = 'The directory of the "' . $group . '" group does not exist and was not backed up.';
				}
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
			$real[ $group ] = Links::key( $path );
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
				$apart = array_map( array( Links::class, 'key' ), array_merge( $root['skip'], $root['also_skip'] ) );
				foreach ( self::GROUPS as $named ) {
					if ( 'other-content' === $named ) {
						continue;
					}
					$there = $path . '/' . $named;
					$own   = rtrim( Paths::normalize( (string) $dirs[ $named ] ), '/' );
					if ( '' !== $own && Links::key( $there ) === Links::key( $own ) ) {
						continue; // The group's own directory.
					}
					if ( in_array( Links::key( $there ), $apart, true ) ) {
						continue; // Another group's directory under this name: skipped as that, and nothing of it is at this path.
					}
					$root['collide'][] = $there;
				}
			}
			$roots[] = $root;
		}
		return array(
			'roots'    => $roots,
			'states'   => $states,
			'sources'  => $sources,
			'warnings' => $warnings,
			'unseen'   => $unseen,
		);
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
