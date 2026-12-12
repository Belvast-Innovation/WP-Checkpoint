<?php
/**
 * What a directory listing says, and what a listed name is.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Support;

/**
 * The way the plugin lists a directory. A listing has one of three results:
 * it listed names (LISTED), it listed none (EMPTY), or it could not be made
 * (UNLISTABLE: permissions, open_basedir, a storage error, not a directory).
 * PHP's own functions give an empty array or false for "could not" depending
 * on which one is called (glob() without GLOB_ERR gives an empty array), so
 * that an unlistable directory is read as an empty one; here the two never
 * meet: names() of an unlistable directory is not "no names", it is a
 * question the caller has to answer.
 *
 * A name a listing gave says nothing yet about what it is: in a directory
 * that lists but cannot be entered (read without search), every look at an
 * entry fails as if it were gone. kind() is the one judgement of a listed
 * name, and it only says GONE on positive evidence (Paths::positively_gone():
 * a listing of its directory without it); a name it cannot look at is UNKNOWN,
 * which a caller takes as unreadable, never as nothing.
 *
 * Silenced throughout: a warning would put the path into the error log.
 */
final class Listing {

	const LISTED     = 'listed';
	const EMPTY      = 'empty';
	const UNLISTABLE = 'unlistable';

	const DIR     = 'dir';
	const REGULAR = 'file'; // A regular file.
	const LINK    = 'link';
	const OTHER   = 'other';
	const GONE    = 'gone';
	const UNKNOWN = 'unknown';

	/**
	 * LISTED, EMPTY or UNLISTABLE.
	 *
	 * @var string
	 */
	private $state;

	/**
	 * The names listed, without "." and "..", in the order the file system gave them.
	 *
	 * @var string[]
	 */
	private $names;

	/**
	 * Use of().
	 *
	 * @param string   $state State.
	 * @param string[] $names Names.
	 */
	private function __construct( string $state, array $names ) {
		$this->state = $state;
		$this->names = $names;
	}

	/**
	 * List a directory.
	 *
	 * @param string $dir Directory.
	 * @return Listing
	 */
	public static function of( string $dir ): Listing {
		$entries = '' === $dir ? false : @scandir( $dir, SCANDIR_SORT_NONE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see the class.
		if ( false === $entries ) {
			return new self( self::UNLISTABLE, array() );
		}
		$names = array();
		foreach ( $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$names[] = (string) $entry;
			}
		}
		return new self( array() === $names ? self::EMPTY : self::LISTED, $names );
	}

	/**
	 * LISTED, EMPTY or UNLISTABLE.
	 *
	 * @return string
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * Whether the directory could be listed (with names or without).
	 *
	 * @return bool
	 */
	public function listable(): bool {
		return self::UNLISTABLE !== $this->state;
	}

	/**
	 * The names listed, without "." and "..". Only of a directory that could be listed: asking an unlistable one is a
	 * defect of the caller (its names are not none).
	 *
	 * @return string[]
	 * @throws \LogicException When the directory could not be listed.
	 */
	public function names(): array {
		if ( self::UNLISTABLE === $this->state ) {
			throw new \LogicException( 'The names of a directory that could not be listed were asked for.' );
		}
		return $this->names;
	}

	/**
	 * What a name a listing gave is: DIR, FILE, LINK (not followed), OTHER (a special file), GONE (positively not
	 * there any more) or UNKNOWN (it cannot be looked at, and nothing says it is gone).
	 *
	 * @param string                                 $path     The directory listed and the name.
	 * @param array<string, array<int, string>|null> $listings Listings by directory, reused across calls (Paths::positively_gone()):
	 *                                                         a caller asking of many names of one directory lists it once.
	 * @return string
	 */
	public static function kind( string $path, array &$listings = array() ): string {
		clearstatcache( true, $path );
		$type = @filetype( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see the class.
		if ( 'dir' === $type ) {
			return self::DIR;
		}
		if ( 'file' === $type ) {
			return self::REGULAR;
		}
		if ( 'link' === $type ) {
			return self::LINK;
		}
		if ( false !== $type ) {
			return self::OTHER;
		}
		return Paths::positively_gone( $path, $listings ) ? self::GONE : self::UNKNOWN;
	}

	/**
	 * Whether what a directory holds can be looked at: a path through it resolves (search permission on POSIX).
	 * A directory that lists but cannot be entered gives names whose every look fails. Where a path through it is
	 * resolved without the file system (a thread-safe PHP resolves "." itself), this says yes and kind() says
	 * UNKNOWN of each name: unreadable either way.
	 *
	 * @param string $dir Directory.
	 * @return bool
	 */
	public static function enterable( string $dir ): bool {
		if ( '' === $dir ) {
			return false; // As of(): no directory named is none to enter (not the root of the file system).
		}
		$dot = rtrim( $dir, '/\\' ) . DIRECTORY_SEPARATOR . '.';
		clearstatcache( true, $dot );
		return false !== @stat( $dot ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see the class.
	}
}
