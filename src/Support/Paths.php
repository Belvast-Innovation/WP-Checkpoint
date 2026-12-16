<?php
/**
 * Filesystem path checks that do not depend on WordPress.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Support;

/**
 * Pure helpers for deciding whether a path may be touched.
 */
final class Paths {

	/**
	 * A path resolved like realpath(), with one addition on Windows: a junction's target comes back as it is
	 * stored, 8.3 short names included ("C:\Users\RUNNER~1\...", seen on the Windows CI runner), where the same
	 * directory reached otherwise has its long names; resolved once more, now without the junction, every name is
	 * the long one, so two spellings of one directory compare equal. Silenced: a warning would put the path into
	 * the error log.
	 *
	 * @param string $path Path.
	 * @return string|false
	 */
	public static function real( string $path ) {
		$real = @realpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
		if ( false === $real || ! self::is_windows() || false === strpos( $real, '~' ) ) {
			return $real;
		}
		$again = @realpath( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
		return false === $again ? $real : $again;
	}

	/**
	 * Whether $target is a real descendant of $base.
	 *
	 * Both paths are resolved with realpath(), so ".." segments and symlinked
	 * parents cannot escape the base. A target that is itself a symlink is
	 * rejected (trailing separators are stripped first, otherwise lstat would
	 * follow the link): callers must remove the link, never what it points to.
	 * The base directory itself is not considered inside. On Windows the
	 * comparison ignores case, matching NTFS; note that realpath() there does
	 * not resolve a symlink given as the final path component, so a symlinked
	 * base makes every target fail the check (fail-closed).
	 *
	 * @param string $base   Directory the plugin created and owns.
	 * @param string $target Path that is about to be deleted or written.
	 * @return bool
	 */
	public static function is_inside( string $base, string $target ): bool {
		$base   = rtrim( $base, '/\\' );
		$target = rtrim( $target, '/\\' );
		if ( '' === $base || '' === $target || is_link( $target ) ) {
			return false;
		}

		$real_base = self::real( $base );
		if ( false === $real_base || ! is_dir( $real_base ) ) {
			return false;
		}

		$real_target = self::real( $target );
		if ( false === $real_target ) {
			return false;
		}

		return self::is_prefix( $real_base, $real_target, self::is_windows() );
	}

	/**
	 * Whether $target is $base itself or a real descendant of it.
	 *
	 * Used for "is this location under the document root" questions where the
	 * root itself counts. Symlinks are resolved on both sides.
	 *
	 * An empty string, or one that is nothing but separators, is refused on
	 * either side: realpath( '' ) is the working directory, so such an input
	 * would answer a question about the wrong root.
	 *
	 * @param string $base   Directory.
	 * @param string $target Path.
	 * @return bool
	 */
	public static function is_same_or_inside( string $base, string $target ): bool {
		$base   = rtrim( $base, '/\\' );
		$target = rtrim( $target, '/\\' );
		if ( '' === $base || '' === $target ) {
			return false;
		}
		$real_base   = self::real( $base );
		$real_target = self::real( $target );
		if ( false === $real_base || false === $real_target ) {
			return false;
		}
		$ci = self::is_windows();
		return self::same( $real_base, $real_target, $ci ) || self::is_prefix( $real_base, $real_target, $ci );
	}

	/**
	 * Whether two resolved paths denote the same location. Two empty (or
	 * separator-only) strings are not "the same location": a job whose
	 * storage path was never set must not pass an ownership check.
	 *
	 * @param string $a                First path.
	 * @param string $b                Second path.
	 * @param bool   $case_insensitive Fold case before comparing (Windows).
	 * @return bool
	 */
	public static function same( string $a, string $b, bool $case_insensitive ): bool {
		$a = rtrim( self::normalize( $a ), '/' );
		$b = rtrim( self::normalize( $b ), '/' );
		if ( '' === $a || '' === $b ) {
			return false;
		}
		if ( $case_insensitive ) {
			$a = strtolower( $a );
			$b = strtolower( $b );
		}
		return $a === $b;
	}

	/**
	 * Whether two paths name the same directory or file: the same as
	 * written, or the same once resolved (realpath(): links, "..", a second
	 * spelling). A path that cannot be resolved (it does not exist, or
	 * open_basedir hides it) is compared as written only, so the answer is
	 * "no" unless the spellings match: callers that refuse on "no" wait
	 * rather than act on a path they cannot see.
	 *
	 * @param string $a First path.
	 * @param string $b Second path.
	 * @return bool
	 */
	public static function same_location( string $a, string $b ): bool {
		$windows = self::is_windows();
		if ( self::same( $a, $b, $windows ) ) {
			return true;
		}
		if ( '' === $a || '' === $b ) {
			return false;
		}
		$ra = self::real( $a );
		$rb = self::real( $b );
		return false !== $ra && false !== $rb && self::same( $ra, $rb, $windows );
	}

	/**
	 * Whether a path is positively gone: it is absolute, the file system
	 * finds nothing under that name (lstat(), which matches case and
	 * Unicode forms the way the file system does), and the nearest ancestor
	 * that exists can be listed and has no entry for the next segment down,
	 * not even one that differs only in case. A path with "." or ".."
	 * segments is answered as its resolved spelling is (resolved_dots()), or not told when it has none; one with a
	 * NUL byte is never gone. Only ancestors that do not
	 * exist are climbed past: one that exists but cannot be listed
	 * (permissions, open_basedir) is no evidence, and neither is reaching
	 * the root of a network share (\\server\share, or //server/share) or
	 * of the file system without a listing, nor a relative path: false.
	 * What a listing cannot show is not covered: a mount that is not
	 * mounted right now (an automount, another mount namespace) looks
	 * like a directory without that entry.
	 *
	 * A caller that must bound what one call costs gives $max_entries: a directory with more entries than that is
	 * not listed whole (it is read no further) and counts as one that cannot be listed, which says nothing. The two are
	 * the same in $listings (null): a cache filled with a limit is not to be used for calls without one; with a limit a
	 * directory that is not there is not kept in it. $read adds up what the call cost: one for each directory looked at
	 * that was not in $listings, and the entries read of it ("." and ".." too); nothing for one taken from $listings.
	 * That is what a caller bounds by.
	 *
	 * @param string                                 $path        Path.
	 * @param array<string, array<int, string>|null> $listings    Listings by directory (null: not listable), reused across calls.
	 * @param int                                    $max_entries At most this many entries listed of a directory (0: no limit).
	 * @param int                                    $read        What the call cost: looks and entries read (added to).
	 * @return bool
	 */
	public static function positively_gone( string $path, array &$listings = array(), int $max_entries = 0, int &$read = 0 ): bool {
		$path     = rtrim( self::normalize( $path ), '/' );
		$drive    = self::is_windows() && 1 === preg_match( '#^[A-Za-z]:/#', $path );
		$absolute = '' !== $path && ( '/' === $path[0] || $drive );
		if ( ! $absolute || false !== strpos( $path, "\0" ) || false !== @lstat( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would put the path into the error log.
			return false;
		}
		// The climb is lexical: through a "." or ".." segment it would list a directory the path does not lie in.
		if ( 1 === preg_match( '#(^|/)\.{1,2}(/|$)#', $path ) ) {
			$path = self::resolved_dots( $path );
			if ( null === $path || false !== @lstat( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
				return false;
			}
		}
		$child  = $path;
		$parent = self::parent_of( $child );
		while ( null !== $parent ) {
			if ( array_key_exists( $parent, $listings ) ) {
				$listed = $listings[ $parent ];
			} else {
				++$read; // The look itself, whatever it finds.
				if ( $max_entries > 0 ) {
					$entries = self::listing_of_at_most( $parent, $max_entries, $read );
				} else {
					$entries = @scandir( $parent ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
					$read   += is_array( $entries ) ? count( $entries ) : 0;
				}
				$listed = is_array( $entries ) ? array_map( 'strtolower', $entries ) : null;
				// With a limit, a directory that is not there is not kept: climbing past it costs its look, counted in
				// $read, and nothing that stays (a path of many missing levels would keep a key for each).
				if ( $max_entries <= 0 || null !== $listed || false !== @lstat( $parent ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
					$listings[ $parent ] = $listed;
				}
			}
			if ( null !== $listed ) {
				return ! in_array( strtolower( basename( $child ) ), $listed, true );
			}
			if ( false !== @lstat( $parent ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
				return false; // There but not listable: nothing above it says anything about $path.
			}
			$child  = $parent;
			$parent = self::parent_of( $child );
		}
		return false;
	}

	/**
	 * The names in a directory when there are at most $max of them (besides "." and ".."); false when it cannot be read
	 * or holds more, which is not read further.
	 *
	 * @param string $dir  Directory.
	 * @param int    $max  At most this many names.
	 * @param int    $read Entries read (added to; "." and ".." included).
	 * @return array<int, string>|false
	 */
	private static function listing_of_at_most( string $dir, int $max, int &$read ) {
		$handle = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would put the path into the error log.
		if ( false === $handle ) {
			return false;
		}
		$names = array();
		while ( false !== ( $name = readdir( $handle ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition,WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- the idiom of readdir().
			++$read;
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			if ( count( $names ) >= $max ) {
				closedir( $handle );
				return false;
			}
			$names[] = $name;
		}
		closedir( $handle );
		return $names;
	}

	/**
	 * A normalised absolute path without its "." and ".." segments, as the file system itself resolves them, or null
	 * when it has no such spelling that can be told. A "." is dropped. A ".." is the parent of what the path before
	 * it resolves to (realpath(), after the cache of resolved paths is cleared): after a link that is the parent of
	 * the link's target, not of the link, so the spelling given back is where the file system would look. Above a
	 * root is the root. Not told (null): what is before a ".." cannot be resolved (it is not there, a directory on
	 * the way cannot be searched, open_basedir hides it) or is not a directory; a network share's path; and on
	 * Windows a ".." after anything that resolves to another spelling (a junction or link, a short name): Windows
	 * takes ".." off the spelling before it looks at links, so neither reading is safe to answer for there.
	 *
	 * Only the part before a ".." is resolved; what comes after the last one stays as written, links included, as
	 * in a path without dots.
	 *
	 * @param string $path Normalised absolute path with dot segments.
	 * @return string|null
	 */
	private static function resolved_dots( string $path ) {
		if ( 0 === strpos( $path, '//' ) ) {
			return null;
		}
		$root    = '/' === $path[0] ? '/' : substr( $path, 0, 3 );
		$built   = $root;
		$cleared = false;
		foreach ( explode( '/', (string) substr( $path, strlen( $root ) ) ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' !== $segment ) {
				$built = rtrim( $built, '/' ) . '/' . $segment;
				continue;
			}
			if ( null === self::parent_of( $built ) ) {
				continue;
			}
			if ( ! $cleared ) {
				clearstatcache( true );
				$cleared = true;
			}
			$real = self::real( $built );
			if ( false === $real || ! @is_dir( $real ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would put the path into the error log.
				return null;
			}
			$real = self::normalize( $real );
			if ( 0 === strpos( $real, '//' ) || ( self::is_windows() && ! self::same( $real, $built, true ) ) ) {
				return null;
			}
			$real   = strlen( $real ) > 3 ? rtrim( $real, '/' ) : $real;
			$parent = self::parent_of( $real );
			$built  = null === $parent ? $real : $parent;
		}
		return $built;
	}

	/**
	 * The parent of a normalised absolute path, or null above which nothing is climbed: the root of the file
	 * system ("/", "C:/") and the root of a network share ("//server/share": its server is not a directory).
	 *
	 * @param string $path Normalised absolute path, without a trailing separator (except a root).
	 * @return string|null
	 */
	private static function parent_of( string $path ) {
		if ( '/' === $path || 1 === preg_match( '#^[A-Za-z]:/?$#', $path ) || 1 === preg_match( '#^//[^/]+(/[^/]+)?$#', $path ) ) {
			return null;
		}
		$slash = strrpos( $path, '/' );
		if ( false === $slash ) {
			return null;
		}
		$parent = substr( $path, 0, $slash );
		if ( '' === $parent ) {
			return '/';
		}
		return 1 === preg_match( '#^[A-Za-z]:$#', $parent ) ? $parent . '/' : $parent;
	}

	/**
	 * Whether $target lies strictly below $base, comparing normalised paths.
	 *
	 * Separated from is_inside() so the comparison rules (separator
	 * normalisation, case folding) can be unit tested on every platform.
	 *
	 * @param string $base             Resolved base directory.
	 * @param string $target           Resolved target path.
	 * @param bool   $case_insensitive Fold case before comparing (Windows).
	 * @return bool
	 */
	public static function is_prefix( string $base, string $target, bool $case_insensitive ): bool {
		$base   = rtrim( self::normalize( $base ), '/' ) . '/';
		$target = self::normalize( $target );

		if ( $case_insensitive ) {
			$base   = strtolower( $base );
			$target = strtolower( $target );
		}

		return strlen( $target ) > strlen( $base ) && 0 === strpos( $target, $base );
	}

	/**
	 * Normalise directory separators the way wp_normalize_path() does.
	 *
	 * Uses core when loaded; otherwise as_wordpress(), which gives the same bytes, so the class stays usable in pure
	 * PHP unit tests, in uninstall.php and in a run made without WordPress (whose paths are compared with those a
	 * WP-CLI run recorded through core).
	 *
	 * @param string $path Path to normalise.
	 * @return string
	 */
	public static function normalize( string $path ): string {
		if ( function_exists( 'wp_normalize_path' ) ) {
			return wp_normalize_path( $path );
		}
		return self::as_wordpress( $path );
	}

	/**
	 * What wp_normalize_path() gives, step for step (as read in WordPress 7.1.4, whose only other step is a cache): a
	 * stream wrapper PHP has registered (wp_is_stream(): the part before "://" among stream_get_wrappers()) is kept
	 * as it is, with its "://"; in the rest, backslashes become slashes, runs of slashes become one except at the very
	 * start (a network share's "//"), and a Windows drive letter is upper-cased. Nothing else: ".." stays, a trailing
	 * slash stays. Integration test PathsNormalizeTest compares it with the core the suite runs on, byte for byte.
	 *
	 * @param string $path Path to normalise.
	 * @return string
	 */
	public static function as_wordpress( string $path ): string {
		$wrapper   = '';
		$separator = strpos( $path, '://' );
		if ( false !== $separator && in_array( substr( $path, 0, $separator ), stream_get_wrappers(), true ) ) {
			list( $wrapper, $path ) = explode( '://', $path, 2 );
			$wrapper               .= '://';
		}
		$path = str_replace( '\\', '/', $path );
		$path = (string) preg_replace( '|(?<=.)/+|', '/', $path ); // As core: a failure gives '' there too.
		if ( ':' === substr( $path, 1, 1 ) ) {
			$path = ucfirst( $path );
		}
		return $wrapper . $path;
	}

	/**
	 * Whether PHP runs on Windows.
	 *
	 * @return bool
	 */
	public static function is_windows(): bool {
		return 'Windows' === PHP_OS_FAMILY;
	}
}
