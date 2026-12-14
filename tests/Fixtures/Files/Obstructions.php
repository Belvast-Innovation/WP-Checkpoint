<?php
/**
 * Generated site layouts with obstructions for the export's scan (ScanObstructionsTest).
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Tests\Fixtures\Files;

use WPCheckpoint\Archive\Completeness;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Support\Utf8;
use WPCheckpoint\Tests\Fixtures\Sandbox;

// phpcs:disable -- a test fixture.

/**
 * Builds a site per seed in a sandbox: each named group in one of FORMS (a directory, a link to one, a directory that
 * cannot be entered or listed, one under a parent that cannot be entered, links to where nothing can be looked at,
 * to a file, to nothing, a file, nothing, the same directory as another group, the refusals), with obstructions of
 * INSIDE in what it holds and in the content directory (a subdirectory that cannot be entered or listed, a file that
 * cannot be read, a link, a FIFO, a name an archive cannot hold, an excluded directory), and entries of the content
 * directory at a group's archive path while the group's directory is elsewhere. The model of what the export must
 * find (expected()) is computed from the layout as built, never from the code under test.
 *
 * Invariants checked (check()), on what the export's own scan step wrote (FileScanStep::from_plan_in(), its summary,
 * ManifestStep::entry_lists()):
 * - U1: every readable file of a chosen group is in the files index exactly once, and nothing else is;
 * - U2 + U3: the entries recorded as not read, left out and not held are exactly the model's (every missing entry
 *   is explained, and nothing that could be read or held is recorded);
 * - U4: every chosen group's state and reason are the model's;
 * - U5: the backup is incomplete exactly when the model says something it should hold is not in it, and the groups
 *   named as not read (the review's rule for a run nobody attends) are exactly the model's.
 */
final class Obstructions {

	const NAMED = array( 'plugins', 'themes', 'uploads', 'mu-plugins' );

	const FORMS = array( 'dir', 'link-dir', 'root-0644', 'root-0311', 'hidden-dir', 'link-hidden', 'link-file', 'file', 'link-nothing', 'missing', 'merged', 'refused-site', 'refused-content', 'refused-storage' );

	const INSIDE = array( 'sub-0644', 'sub-0311', 'file-000', 'link-in', 'fifo', 'bad-name', 'excluded', 'collide' );

	/** @var string */
	private $sandbox;

	/** @var array<string, int> Path => mode to put back before removing. */
	private $modes = array();

	public function __construct() {
		$this->sandbox = Sandbox::make( 'scan-obstructions' );
	}

	/**
	 * Put every mode back, then remove the sandbox, whatever the test did and wherever it stopped (the modes are
	 * recorded before each change, so a build that stopped half way puts back what it changed). The removal runs even
	 * when a mode could not be put back, and fails the test when anything is left (Sandbox::remove()).
	 */
	public function remove(): void {
		try {
			$this->restore();
		} finally {
			Sandbox::remove( $this->sandbox );
		}
	}

	/**
	 * Put every mode changed back, a directory before what is in it (a directory that cannot be entered keeps its
	 * entries' modes from being changed), so that the sandbox can be removed. Throws when one cannot be put back: the
	 * sandbox is then left for a person to see, never half removed.
	 *
	 * @throws \RuntimeException When a mode cannot be put back.
	 */
	public function restore(): void {
		$paths = array_keys( $this->modes );
		sort( $paths, SORT_STRING );
		$failed = array();
		foreach ( $paths as $path ) {
			if ( ! @chmod( $path, $this->modes[ $path ] ) ) {
				$failed[] = $path;
			}
		}
		$this->modes = array();
		clearstatcache();
		if ( array() !== $failed ) {
			throw new \RuntimeException( 'The modes of these could not be put back: ' . implode( ', ', $failed ) );
		}
	}

	/**
	 * The directory a case's files are under.
	 *
	 * @return string
	 */
	public function sandbox(): string {
		return $this->sandbox;
	}

	private function chmod( string $path, int $mode, int $back ): void {
		$this->modes[ $path ] = $back;
		chmod( $path, $mode );
	}

	private static function put( string $path, string $text = 'x' ): void {
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0700, true );
		}
		file_put_contents( $path, $text );
	}

	/**
	 * A tree of files with obstructions, recorded as the model's entries: archive path => 'file' | 'unread' |
	 * 'not_held' | 'left_out' (entries excluded or inside an obstruction are not recorded: nothing is expected of them).
	 *
	 * @param string               $abs     Directory (made).
	 * @param string               $prefix  Its archive path.
	 * @param array<string, string> $entries Entries (updated).
	 * @param string[]             $exclusions Exclusion patterns (updated).
	 * @param array<string, int>   $kinds   Obstruction kinds made (updated).
	 * @param string               $outside A directory outside the site.
	 */
	private function tree( string $abs, string $prefix, array &$entries, array &$exclusions, array &$kinds, string $outside ): void {
		foreach ( array( 'a.txt', 'sub/b.txt', 'sub/deep/c.txt' ) as $rel ) {
			self::put( $abs . '/' . $rel );
			$entries[ $prefix . '/' . $rel ] = 'file';
		}
		foreach ( self::INSIDE as $kind ) {
			if ( 'collide' === $kind || mt_rand( 0, 2 ) > 0 ) {
				continue;
			}
			switch ( $kind ) {
				case 'sub-0644':
					self::put( $abs . '/blocked-r/x.txt' );
					$this->chmod( $abs . '/blocked-r', 0644, 0700 );
					$entries[ $prefix . '/blocked-r' ] = 'unread';
					break;
				case 'sub-0311':
					self::put( $abs . '/blocked-x/x.txt' );
					$this->chmod( $abs . '/blocked-x', 0311, 0700 );
					$entries[ $prefix . '/blocked-x' ] = 'unread';
					break;
				case 'file-000':
					self::put( $abs . '/locked.txt' );
					$this->chmod( $abs . '/locked.txt', 0000, 0600 );
					$entries[ $prefix . '/locked.txt' ] = 'unread';
					break;
				case 'link-in':
					self::put( $outside . '/target.txt' );
					symlink( $outside . '/target.txt', $abs . '/link-in' );
					$entries[ $prefix . '/link-in' ] = 'not_held';
					break;
				case 'fifo':
					if ( ! function_exists( 'posix_mkfifo' ) || ! posix_mkfifo( $abs . '/pipe', 0600 ) ) {
						continue 2;
					}
					$entries[ $prefix . '/pipe' ] = 'not_held';
					break;
				case 'bad-name':
					self::put( $abs . "/bad\xff.txt" );
					$entries[ Utf8::scrub( $prefix . "/bad\xff.txt" ) ] = 'left_out';
					break;
				case 'excluded':
					self::put( $abs . '/skipme/x.txt' );
					$this->chmod( $abs . '/skipme', 0311, 0700 ); // Excluded: never looked into, so never not read.
					$exclusions[] = $prefix . '/skipme';
					break;
			}
			$kinds[ $kind ] = ( $kinds[ $kind ] ?? 0 ) + 1;
		}
	}

	/**
	 * Build the layout of a seed.
	 *
	 * @param int $seed Seed.
	 * @return array<string, mixed> case (for the child: storage, dirs, groups, exclusions), forms, chosen, entries
	 *                              (group => archive path => kind), readlink, kinds.
	 */
	public function build( int $seed ): array {
		mt_srand( $seed );
		$base    = $this->sandbox . '/case-' . $seed;
		$site    = $base . '/site';
		$content = $site . '/wp-content';
		$outside = $base . '/outside';
		$storage = $content . '/wp-checkpoint-store';
		mkdir( $storage . '/tmp', 0700, true );
		mkdir( $outside, 0700, true );
		self::put( $site . '/wp-config.php' );
		self::put( $storage . '/kept-out.txt' );

		$forms = array();
		foreach ( self::NAMED as $group ) {
			do {
				// The plugins' a directory more often: a group the same directory as it is "merged".
				$form = 0 === mt_rand( 0, 'plugins' === $group ? 1 : 3 ) ? 'dir' : self::FORMS[ mt_rand( 0, count( self::FORMS ) - 1 ) ];
			} while ( 'merged' === $form && ( 'plugins' === $group || 'dir' !== $forms['plugins'] ) );
			$forms[ $group ] = $form;
		}
		$chosen = array();
		foreach ( array_merge( self::NAMED, array( 'other-content' ) ) as $group ) {
			if ( mt_rand( 0, 9 ) < 8 ) {
				$chosen[] = $group;
			}
		}
		if ( in_array( 'merged', array_intersect_key( $forms, array_flip( $chosen ) ), true ) && ! in_array( 'plugins', $chosen, true ) ) {
			array_unshift( $chosen, 'plugins' ); // A group the same directory as the plugins' is merged into a chosen one.
		}
		if ( array() === $chosen ) {
			$chosen = array( 'uploads' );
		}
		$chosen = array_values( array_intersect( ScanRoots::GROUPS, $chosen ) );

		$dirs       = array(
			'abspath'       => $site . '/',
			'content'       => $content,
			'other-content' => $content,
		);
		$entries    = array();
		$exclusions = array();
		$kinds      = array();
		foreach ( self::NAMED as $group ) {
			$prefix             = ScanRoots::prefix( $group );
			$here               = $content . '/' . $group;
			$entries[ $group ]  = array();
			$dirs[ $group ]     = $here;
			switch ( $forms[ $group ] ) {
				case 'dir':
				case 'root-0644':
				case 'root-0311':
					mkdir( $here, 0700, true );
					$this->tree( $here, $prefix, $entries[ $group ], $exclusions, $kinds, $outside );
					if ( 'dir' !== $forms[ $group ] ) {
						$this->chmod( $here, 'root-0644' === $forms[ $group ] ? 0644 : 0311, 0700 );
					}
					break;
				case 'link-dir':
					mkdir( $outside . '/' . $group . '-target', 0700, true );
					$this->tree( $outside . '/' . $group . '-target', $prefix, $entries[ $group ], $exclusions, $kinds, $outside );
					symlink( $outside . '/' . $group . '-target', $here );
					break;
				case 'hidden-dir':
				case 'link-hidden':
					mkdir( $outside . '/hid-' . $group . '/' . $group, 0700, true );
					self::put( $outside . '/hid-' . $group . '/' . $group . '/x.txt' );
					$this->chmod( $outside . '/hid-' . $group, 0644, 0700 );
					if ( 'link-hidden' === $forms[ $group ] ) {
						symlink( $outside . '/hid-' . $group . '/' . $group, $here );
					} else {
						$dirs[ $group ] = $outside . '/hid-' . $group . '/' . $group;
						if ( mt_rand( 0, 1 ) ) {
							// The content directory has an entry at the group's archive path, and the group's directory is elsewhere.
							self::put( $here . '/x.txt' );
							$entries['other-content'][ $prefix ] = 'left_out';
							$kinds['collide']                    = ( $kinds['collide'] ?? 0 ) + 1;
						}
					}
					break;
				case 'link-file':
					self::put( $outside . '/' . $group . '.file' );
					symlink( $outside . '/' . $group . '.file', $here );
					break;
				case 'file':
					self::put( $here );
					break;
				case 'link-nothing':
					symlink( $outside . '/none-' . $group, $here );
					break;
				case 'missing':
					break;
				case 'merged':
					symlink( $content . '/plugins', $here );
					break;
				case 'refused-site':
					symlink( $site, $here );
					break;
				case 'refused-content':
					symlink( $content, $here );
					break;
				case 'refused-storage':
					if ( ! is_dir( $storage . '/inside' ) ) {
						mkdir( $storage . '/inside', 0700 );
					}
					symlink( $storage . '/inside', $here );
					break;
			}
		}
		self::put( $content . '/index.php' );
		$entries['other-content']['wp-content/index.php'] = 'file';
		mkdir( $content . '/misc', 0700 );
		$this->tree( $content . '/misc', 'wp-content/misc', $entries['other-content'], $exclusions, $kinds, $outside );

		return array(
			'case'     => array(
				'storage'    => $storage,
				'dirs'       => $dirs,
				'groups'     => $chosen,
				'exclusions' => $exclusions,
			),
			'forms'    => $forms,
			'chosen'   => $chosen,
			'entries'  => $entries,
			'readlink' => 0 === $seed % 2,
			'kinds'    => $kinds,
		);
	}

	/**
	 * What the export must find, from the layout as built.
	 *
	 * @param array<string, mixed> $layout build().
	 * @return array{files: string[], unread: string[], left_out: string[], not_held: string[], groups: array<string, array{state: string, reason: string}>, unread_roots: string[], incomplete: bool}
	 */
	public static function expected( array $layout ): array {
		$chosen = (array) $layout['chosen'];
		$oc     = in_array( 'other-content', $chosen, true );
		$out    = array(
			'files'        => array(),
			'unread'       => array(),
			'left_out'     => array(),
			'not_held'     => array(),
			'groups'       => array(),
			'unread_roots' => array(),
		);
		$listed = array();
		foreach ( self::NAMED as $group ) {
			if ( ! in_array( $group, $chosen, true ) ) {
				continue;
			}
			switch ( $layout['forms'][ $group ] ) {
				case 'dir':
				case 'link-dir':
					$judged   = array( 'listed', '' );
					$listed[] = $group;
					break;
				case 'root-0644':
				case 'root-0311':
				case 'hidden-dir':
				case 'link-hidden':
					$judged = array( 'unread', Completeness::REASON_CANNOT_BE_READ );
					break;
				case 'link-file':
				case 'file':
					$judged = array( 'unread', Completeness::REASON_NOT_A_DIRECTORY );
					break;
				case 'link-nothing':
					// Without readlink() where the link leads cannot be told: not read, never "not there".
					$judged = $layout['readlink'] ? array( 'absent', '' ) : array( 'unread', Completeness::REASON_CANNOT_BE_READ );
					break;
				case 'missing':
					$judged = array( 'absent', '' );
					break;
				case 'merged':
					$judged = array( 'unread', Completeness::REASON_MERGED );
					break;
				case 'refused-site':
					$judged = array( 'unread', Completeness::REASON_REFUSED_SITE );
					break;
				case 'refused-content':
					$judged = $oc ? array( 'unread', Completeness::REASON_MERGED ) : array( 'unread', Completeness::REASON_REFUSED_CONTENT );
					break;
				case 'refused-storage':
				default:
					$judged = array( 'unread', Completeness::REASON_REFUSED_STORAGE );
					break;
			}
			$out['groups'][ $group ] = array(
				'state'  => $judged[0],
				'reason' => $judged[1],
			);
			if ( Completeness::REASON_CANNOT_BE_READ === $judged[1] ) {
				$out['unread'][]       = ScanRoots::prefix( $group );
				$out['unread_roots'][] = $group;
			}
		}
		if ( $oc ) {
			$out['groups']['other-content'] = array(
				'state'  => 'listed',
				'reason' => '',
			);
			$listed[] = 'other-content';
		}
		foreach ( $listed as $group ) {
			foreach ( (array) ( $layout['entries'][ $group ] ?? array() ) as $p => $kind ) {
				$out[ 'file' === $kind ? 'files' : $kind ][] = (string) $p;
			}
		}
		foreach ( array( 'files', 'unread', 'left_out', 'not_held', 'unread_roots' ) as $key ) {
			sort( $out[ $key ] );
		}
		$incomplete = array() !== $out['unread'] || array() !== $out['left_out'];
		foreach ( $out['groups'] as $group ) {
			$incomplete = $incomplete || ( 'unread' === $group['state'] && Completeness::counts( $group['reason'] ) );
		}
		$out['incomplete'] = $incomplete;
		return $out;
	}

	/**
	 * The violations of a layout's result.
	 *
	 * @param array<string, mixed> $layout build().
	 * @param array<string, mixed> $result What the child gave: lines, states, reasons, unread_roots, lists.
	 * @return string[]
	 */
	public static function check( array $layout, array $result ): array {
		$want = self::expected( $layout );
		$out  = array();
		$diff = static function ( string $what, array $expected, array $actual ) use ( &$out ): void {
			sort( $actual );
			foreach ( array_diff( $expected, $actual ) as $p ) {
				$out[] = $what . ': missing ' . $p;
			}
			foreach ( array_diff( $actual, $expected ) as $p ) {
				$out[] = $what . ': not expected ' . $p;
			}
		};
		// U1.
		$lines = array_map( 'strval', (array) $result['lines'] );
		if ( count( $lines ) !== count( array_unique( $lines ) ) ) {
			$out[] = 'U1: a path listed twice';
		}
		$diff( 'U1 files', $want['files'], $lines );
		// U2 + U3: each list, whole (the layouts stay under the caps).
		foreach ( array( 'unread', 'left_out', 'not_held' ) as $list ) {
			$got = (array) ( $result['lists'][ $list ] ?? array( 'paths' => array(), 'count' => -1 ) );
			if ( count( (array) $got['paths'] ) !== (int) $got['count'] ) {
				$out[] = 'U2 ' . $list . ': the count is not the paths listed';
			}
			$diff( 'U2/U3 ' . $list, $want[ $list ], array_map( 'strval', (array) $got['paths'] ) );
		}
		// U4.
		foreach ( $want['groups'] as $group => $judged ) {
			$state  = (string) ( $result['states'][ $group ] ?? '(none)' );
			$reason = (string) ( $result['reasons'][ $group ] ?? '' );
			if ( $state !== $judged['state'] || $reason !== $judged['reason'] ) {
				$out[] = sprintf( 'U4 %s (%s): %s/%s, expected %s/%s', $group, $layout['forms'][ $group ] ?? 'content', $state, $reason, $judged['state'], $judged['reason'] );
			}
		}
		// U5.
		$incomplete = (int) ( $result['lists']['unread']['count'] ?? 0 ) > 0 || (int) ( $result['lists']['left_out']['count'] ?? 0 ) > 0;
		foreach ( (array) $layout['chosen'] as $group ) {
			if ( 'unread' === ( $result['states'][ $group ] ?? '' ) && Completeness::counts( (string) ( $result['reasons'][ $group ] ?? '' ) ) ) {
				$incomplete = true;
			}
		}
		if ( $incomplete !== $want['incomplete'] ) {
			$out[] = 'U5: incomplete ' . var_export( $incomplete, true ) . ', expected ' . var_export( $want['incomplete'], true );
		}
		$roots = array_map( 'strval', (array) $result['unread_roots'] );
		sort( $roots );
		if ( $roots !== $want['unread_roots'] ) {
			$out[] = 'U5: groups not read ' . implode( ',', $roots ) . ', expected ' . implode( ',', $want['unread_roots'] );
		}
		return $out;
	}
}
