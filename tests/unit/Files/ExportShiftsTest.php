<?php

namespace WPCheckpoint\Tests\Unit\Files;

use WPCheckpoint\Archive\Completeness;
use WPCheckpoint\Jobs\FileScanStep;
use WPCheckpoint\Tests\Fixtures\ExpectedPath;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The export's own scan and pack steps over generated sites whose content directories change while the export runs
 * (tests/Fixtures/Files/shifts-child.php): a group's directory pointed elsewhere, moved aside, made to appear, given
 * another path by WordPress, a directory on the way to a file replaced by a link after the file was judged and before
 * it is opened; between any two units of either step, and with a step killed at any save. Invariants:
 *
 * I1 every archive path is listed once and packed at most once;
 * I2 a group the scan records as listed has exactly the files of the one directory its record names, as that was when
 *    the scan ended (listed whole, from one directory);
 * I3 every file packed is the file of its group's directory at its path, by content: nothing from elsewhere;
 * I4 every chosen group ends with a state, and a group not read with a reason;
 * I5 a site that does not change while a step is killed gives every file of every group, each packed once;
 * and the passes: no more than MAX_RESCANS starts over unheld, a run nobody attends stops after them and holds no
 * group, a run someone attends holds the groups that kept changing (kept-changing).
 *
 * Size: WPCHECKPOINT_SHIFTS cases from seed WPCHECKPOINT_SHIFTS_SEED (default 160 from 1); a failure names the seed.
 */
final class ExportShiftsTest extends TestCase {

	const GROUPS = array( 'plugins', 'themes', 'uploads' );
	const FILES  = array( 'a.txt', 'b.txt', 'sub/c.txt', 'sub/d.txt', 'sub/deep/e.txt' );

	/** @var string|null */
	private $sandbox;

	protected function set_up(): void {
		parent::set_up();
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'The changes are made of symbolic links.' );
		}
		$this->sandbox = Sandbox::make( 'shifts' );
	}

	protected function tear_down(): void {
		if ( null !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tear_down();
	}

	/**
	 * A site of one case: physical directories D0-D2, the groups as directories of their own or links to one, a
	 * directory outside every group with files of the same names.
	 *
	 * @param int                  $seed Seed.
	 * @param array<string, mixed> $with Fields of the case to set (groups, policy, events, kill, layout).
	 * @return array<string, mixed>
	 */
	private function site( int $seed, array $with = array() ): array {
		$root = $this->sandbox . '/case-' . $seed . '-' . bin2hex( random_bytes( 2 ) );
		mkdir( $root . '/site/wp-content', 0700, true );
		foreach ( array( 'D0', 'D1', 'D2' ) as $dir ) {
			$this->files( $root . '/phys/' . $dir, $dir );
		}
		$this->files( $root . '/outside', 'OUTSIDE' );
		mt_srand( $seed );
		$layout = $with['layout'] ?? array();
		$dirs   = array(
			'abspath'       => $root . '/site/',
			'content'       => $root . '/site/wp-content',
			'other-content' => $root . '/site/wp-content',
		);
		foreach ( self::GROUPS as $group ) {
			$path           = $root . '/site/wp-content/' . $group;
			$dirs[ $group ] = $path;
			$as             = $layout[ $group ] ?? ( mt_rand( 0, 1 ) ? 'own' : 'D' . mt_rand( 0, 2 ) );
			if ( 'own' === $as ) {
				$this->files( $path, $group );
			} else {
				symlink( $root . '/phys/' . $as, $path );
			}
		}
		$dirs['mu-plugins'] = $root . '/site/wp-content/mu-plugins';
		mkdir( $root . '/store', 0700 );
		file_put_contents( $root . '/dirs.json', json_encode( $dirs, JSON_UNESCAPED_SLASHES ) );
		return array(
			'root'         => $root,
			'work'         => $root . '/store/tmp/job-1',
			'storage'      => $root . '/store',
			'dirs_file'    => $root . '/dirs.json',
			'groups'       => $with['groups'] ?? self::GROUPS,
			'policy'       => $with['policy'] ?? 'ask',
			'unit_entries' => $with['unit_entries'] ?? 2,
			'events'       => $with['events'] ?? array(),
			'kill'         => $with['kill'] ?? null,
			'seed'         => $seed,
		);
	}

	/**
	 * The files of a directory, each holding its directory's name and its own path.
	 */
	private function files( string $dir, string $label ): void {
		foreach ( self::FILES as $rel ) {
			if ( ! is_dir( dirname( $dir . '/' . $rel ) ) ) {
				mkdir( dirname( $dir . '/' . $rel ), 0700, true );
			}
			file_put_contents( $dir . '/' . $rel, $label . ':' . $rel );
		}
	}

	/**
	 * A random change of one case's site.
	 *
	 * @param string $root Case root.
	 * @param int    $n    A number, unique in the case.
	 * @return array{0: string, 1: array<int, array<int, string>>}
	 */
	private static function change( string $root, int $n ): array {
		$group = self::GROUPS[ mt_rand( 0, 2 ) ];
		$path  = $root . '/site/wp-content/' . $group;
		switch ( mt_rand( 0, 5 ) ) {
			case 5:
				// Moved aside and another directory made at the same path: the same real path, another directory.
				return array( 'replace', array( array( 'clone', $path, $root . '/phys/D' . mt_rand( 0, 2 ) ) ) );
			case 0:
				return array( 'repoint', array( array( 'link', $path, $root . '/phys/D' . mt_rand( 0, 2 ) ) ) );
			case 1:
				return array( 'aside', array( array( 'aside', $path ) ) );
			case 2:
				// WordPress reports another directory for the group: a link elsewhere to one of the physical ones.
				$alt = $root . '/alt/' . $group . '-' . $n;
				return array( 'set', array( array( 'link', $alt, $root . '/phys/D' . mt_rand( 0, 2 ) ), array( 'set', $group, $alt ) ) );
			case 3:
				// A directory on the way to files replaced by a link outside the group.
				return array( 'sublink', array( array( 'link', $path . '/sub', $root . '/outside/sub' ) ) );
			default:
				return array( 'whole', self::whole( $root, (string) $n, $root . '/outside' ) );
		}
	}

	/**
	 * A change of the whole, in none of the groups' own directories: WordPress given in another directory (a new
	 * release, a copy of $from). Another spelling of the same directory would not be a change (ScanRoots::place()).
	 *
	 * @param string $root Case root.
	 * @param string $tag  A name, unique in the case.
	 * @param string $from A directory to copy.
	 * @return array<int, array<int, string>>
	 */
	private static function whole( string $root, string $tag, string $from ): array {
		return array( array( 'clone', $root . '/release-' . $tag, $from ), array( 'set', 'abspath', $root . '/release-' . $tag . '/' ) );
	}

	/**
	 * Run the child on cases.
	 *
	 * @param array<int, array<string, mixed>> $cases Cases.
	 * @return array<int, array<string, mixed>>
	 */
	private function run_child( array $cases ): array {
		$in      = $this->sandbox . '/cases-' . bin2hex( random_bytes( 3 ) ) . '.json';
		$results = $in . '.out';
		file_put_contents( $in, (string) json_encode( array_values( $cases ), JSON_UNESCAPED_SLASHES ) );
		$process = proc_open( array( PHP_BINARY, dirname( __DIR__, 2 ) . '/Fixtures/Files/shifts-child.php', $in, $results ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $process );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $process );
		$this->assertSame( 0, $code, "exit code {$code}\nstdout: {$stdout}\nstderr: {$stderr}" );
		$out = json_decode( (string) file_get_contents( $results ), true );
		$this->assertIsArray( $out, "stdout: {$stdout}\nstderr: {$stderr}" );
		$this->assertCount( count( $cases ), $out );
		return $out;
	}

	/**
	 * What breaks the invariants in one result ('' when none).
	 *
	 * @param array<string, mixed> $case   Case.
	 * @param array<string, mixed> $result Result.
	 * @return string
	 */
	private static function violations( array $case, array $result ): string {
		$bad = array();
		if ( 'error' === $result['result'] ) {
			return 'error: ' . $result['message'];
		}
		if ( count( $result['lines'] ) !== count( array_unique( $result['lines'] ) ) ) {
			$bad[] = 'I1: a path listed twice';
		}
		$packed = array_column( $result['packed'], 'p' );
		if ( count( $packed ) !== count( array_unique( $packed ) ) ) {
			$bad[] = 'I1: a path packed twice';
		}
		$scan   = (array) $result['scan'];
		$states = (array) ( $scan['group_states'] ?? array() );
		// A directory inside a group replaced while the scan ran is the group's content changing, not its root: the
		// listing is not a snapshot of it. I2 holds the rest.
		$inner = false;
		foreach ( (array) $result['fired'] as $index ) {
			$inner = $inner || ( 'sublink' === $case['events'][ $index ]['kind'] && 'scan' === $case['events'][ $index ]['step'] );
		}
		$keep = static function ( array $paths ) use ( $inner ): array {
			$paths = array_values(
				array_filter(
					$paths,
					static function ( string $rel ) use ( $inner ): bool {
						return ! $inner || 0 !== strpos( $rel, 'sub' ); // "sub/" and the directory moved aside from it.
					}
				)
			);
			sort( $paths, SORT_STRING );
			return $paths;
		};
		foreach ( 'stopped' === $result['result'] ? array() : $case['groups'] as $group ) {
			if ( ! isset( $states[ $group ] ) ) {
				$bad[] = "I4: {$group} has no state";
				continue;
			}
			if ( 'unread' === $states[ $group ] && '' === (string) ( $scan['group_reasons'][ $group ] ?? '' ) ) {
				$bad[] = "I4: {$group} not read without a reason";
			}
			$prefix = 'wp-content/' . $group . '/';
			$listed = array();
			foreach ( $result['lines'] as $p ) {
				if ( 0 === strpos( $p, $prefix ) ) {
					$listed[] = substr( $p, strlen( $prefix ) );
				}
			}
			$listed = $keep( $listed );
			$truth  = $keep( array_map( 'strval', array_keys( (array) ( $result['truth'][ $group ] ?? array() ) ) ) );
			if ( 'listed' === $states[ $group ] && $listed !== $truth ) {
				$bad[] = "I2: {$group} listed " . json_encode( $listed ) . ' but its directory had ' . json_encode( $truth );
			}
			if ( 'listed' !== $states[ $group ] && array() !== $listed ) {
				$bad[] = "I2: {$group} not listed but has lines";
			}
		}
		foreach ( $result['packed'] as $entry ) {
			$p = (string) $entry['p'];
			if ( 1 !== preg_match( '#\Awp-content/([^/]+)/(.+)\z#', $p, $m ) || ! isset( $result['truth'][ $m[1] ][ $m[2] ] ) ) {
				$bad[] = "I3: {$p} packed and not a file of its group's directory";
				continue;
			}
			// One chunk each: the line's hash is the chunk's (PackStep::finish_file()).
			if ( hash( 'sha256', (string) $result['truth'][ $m[1] ][ $m[2] ] ) !== $entry['h'] ) {
				$bad[] = "I3: {$p} packed with other content than its group's file";
			}
		}
		$record = (array) ( $result['record'] ?? array() );
		$held   = (array) ( $record['held'] ?? array() );
		if ( 'fail' === $case['policy'] && array() !== $held ) {
			$bad[] = 'passes: a run nobody attends held a group';
		}
		if ( 'stopped' === $result['result'] && FileScanStep::MAX_RESCANS !== (int) $result['most'] ) {
			$bad[] = 'passes: stopped after ' . (int) $result['most'] . ' starts over';
		}
		if ( 'stopped' === $result['result'] && 0 !== (int) ( $record['rescans'] ?? -1 ) ) {
			$bad[] = 'passes: stopped without a fresh record for a retry';
		}
		if ( 'ask' === $case['policy'] && 'stopped' === $result['result'] ) {
			$bad[] = 'passes: a run someone attends stopped';
		}
		foreach ( $held as $group => $path ) {
			if ( Completeness::REASON_KEPT_CHANGING !== ( $scan['group_reasons'][ $group ] ?? '' ) ) {
				$bad[] = "passes: {$group} held without the reason";
			}
		}
		if ( array() === $held && (int) ( $record['rescans'] ?? 0 ) > FileScanStep::MAX_RESCANS ) {
			$bad[] = 'passes: more than ' . FileScanStep::MAX_RESCANS . ' starts over and no group held';
		}
		if ( array() === $case['events'] && 'done' === $result['result'] ) {
			// I5: nothing changed: every file of every group, packed once.
			$all = 0;
			foreach ( (array) $result['truth'] as $files ) {
				$all += count( (array) $files );
			}
			if ( count( $result['packed'] ) !== $all || 0 === $all ) {
				$bad[] = 'I5: ' . count( $result['packed'] ) . ' files packed of ' . $all;
			}
		}
		return implode( '; ', $bad );
	}

	/**
	 * What the site's content directory holds now, by archive path => content: a file inside the real directory of a
	 * chosen group (as WordPress gives it now) under that group's prefix, every other file under the content directory
	 * under other-content's (wp-content/<path>); but a directory of other-content at a chosen group's archive path (a
	 * group given elsewhere, its old directory still there) is the group's path in a backup: it is not packed, and is
	 * recorded as left out (FileScanner's group_paths list). Links below a directory are not followed (as the scan).
	 *
	 * @param array<string, mixed> $case   Case.
	 * @param string[]             $groups The chosen groups other than other-content.
	 * @return array{0: array<string, string>, 1: string[]} The files, and the directories left out.
	 */
	private static function expected( array $case, array $groups ): array {
		$dirs  = (array) json_decode( (string) file_get_contents( (string) $case['dirs_file'] ), true );
		$homes = array();
		$out   = array();
		$left  = array();
		foreach ( $groups as $group ) {
			$real = realpath( (string) $dirs[ $group ] );
			if ( false !== $real ) {
				$homes[] = $real;
				foreach ( self::tree( $real ) as $rel => $content ) {
					$out[ 'wp-content/' . $group . '/' . $rel ] = $content;
				}
			}
		}
		$content = (string) realpath( (string) $dirs['content'] );
		foreach ( self::tree( $content ) as $rel => $text ) {
			$inside = false;
			foreach ( $homes as $home ) {
				$inside = $inside || 0 === strpos( $content . '/' . $rel, $home . '/' );
			}
			$top = explode( '/', $rel )[0];
			if ( ! $inside && in_array( $top, $groups, true ) ) {
				$left[ 'wp-content/' . $top ] = true;
			} elseif ( ! $inside ) {
				$out[ 'wp-content/' . $rel ] = $text;
			}
		}
		ksort( $out, SORT_STRING );
		ksort( $left, SORT_STRING );
		return array( $out, array_keys( $left ) );
	}

	/**
	 * Every file under a directory, links below it not followed: relative path => content.
	 *
	 * @param string $dir Directory.
	 * @return array<string, string>
	 */
	private static function tree( string $dir ): array {
		$out  = array();
		$walk = static function ( string $abs, string $rel ) use ( &$walk, &$out ): void {
			foreach ( (array) scandir( $abs ) as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$path = $abs . '/' . $name;
				$sub  = '' === $rel ? $name : $rel . '/' . $name;
				if ( is_link( $path ) ) {
					continue;
				}
				if ( is_dir( $path ) ) {
					$walk( $path, $sub );
				} elseif ( is_file( $path ) ) {
					$out[ $sub ] = (string) file_get_contents( $path );
				}
			}
		};
		$walk( $dir, '' );
		return $out;
	}

	/**
	 * other-content is what the content directory holds outside the other groups: when another group's path changes
	 * while the scan runs, other-content is listed again with it, as a whole (the scan starts over). Whatever the moment
	 * of the change, and with the scan killed after it: no file is in other-content and in its own group, and no file is
	 * in neither (every file of the site at the end is packed once, by content; or recorded as left out, with a reason).
	 */
	public function test_other_content_starts_over_with_a_group_whose_path_changed_and_has_each_file_once(): void {
		$groups = array( 'plugins', 'themes', 'uploads' );
		$cases  = array();
		$labels = array();
		$seed   = 0;
		foreach ( array( 'moved inside', 'given outside' ) as $how ) {
			foreach ( array( 4, 12, 20, 30 ) as $clock ) {
				foreach ( array( null, 3, 6 ) as $kill ) {
					$case = $this->site(
						++$seed,
						array(
							'groups' => array_merge( $groups, array( 'other-content' ) ),
							'layout' => array(
								'plugins' => 'own',
								'themes'  => 'own',
								'uploads' => 'own',
							),
						)
					);
					$this->files( $case['root'] . '/site/wp-content/misc', 'OC' );
					file_put_contents( $case['root'] . '/site/wp-content/notes.txt', 'OC:notes.txt' );
					$content = $case['root'] . '/site/wp-content';
					if ( 'moved inside' === $how ) {
						// WordPress's plugins directory becomes another directory under wp-content, the old one stays
						// (moved aside): before the change ext/ is other-content's and plugins/ the group's, after it the
						// other way around.
						$ops = array(
							array( 'clone', $content . '/ext', $content . '/plugins' ),
							array( 'aside', $content . '/plugins' ),
							array( 'set', 'plugins', $content . '/ext' ),
						);
					} else {
						// The plugins directory given outside the content directory: plugins/ (still there) becomes
						// other-content's.
						$ops = array(
							array( 'link', $case['root'] . '/alt/plugins', $case['root'] . '/phys/D1' ),
							array( 'set', 'plugins', $case['root'] . '/alt/plugins' ),
						);
					}
					$case['events'] = array(
						array(
							'step'  => 'scan',
							'clock' => $clock,
							'kind'  => $how,
							'ops'   => $ops,
						),
					);
					if ( null !== $kill ) {
						$case['kill'] = array(
							'step' => 'scan',
							'save' => $kill,
						);
					}
					$cases[]  = $case;
					$labels[] = "{$how} at clock {$clock}" . ( null === $kill ? '' : ", killed at scan save {$kill}" );
				}
			}
		}
		$results = $this->run_child( $cases );
		$started = 0;
		$lefts   = array();
		foreach ( $results as $i => $result ) {
			$case  = $cases[ $i ];
			$label = $labels[ $i ];
			$this->assertSame( 'done', $result['result'], $label . ': ' . $result['message'] );
			$this->assertSame( array( 0 ), $result['fired'], $label . ': the change happened' );
			$this->assertSame( isset( $case['kill'] ), $result['killed'], $label . ': killed where the case says' );
			$record   = (array) $result['record'];
			$started += (int) ( $record['rescans'] ?? 0 ) > 0 ? 1 : 0;
			list( $want, $left ) = self::expected( $case, $groups );
			$lefts[ $case['events'][0]['kind'] ] = ( $lefts[ $case['events'][0]['kind'] ] ?? 0 ) + count( $left );
			// A file of neither: only a directory at a group's archive path, recorded as left out with its reason.
			$this->assertSame( $left, (array) ( $result['scan']['lists']['group_paths'] ?? array() ), $label . ': left out, and recorded' );
			$this->assertSame( count( $left ), (int) $result['scan']['left_out']['count'], $label . ': counted as left out' );
			// The scan's lines: the site's files as they are at the end, each once, under the group or other-content.
			$lines = $result['lines'];
			sort( $lines, SORT_STRING );
			$this->assertSame( array_keys( $want ), $lines, $label . ': listed as the site is at the end, each file once' );
			// What was packed: each file of the site at the end, by its content, once.
			$packed = array();
			foreach ( $result['packed'] as $entry ) {
				$packed[ (string) $entry['p'] ] = (string) $entry['h'];
			}
			ksort( $packed, SORT_STRING );
			$this->assertSame( array_map( static function ( string $text ): string { return hash( 'sha256', $text ); }, $want ), $packed, $label . ': packed: each file once, with its content' );
		}
		$this->assertSame( count( $cases ), $started, 'every change made the scan start over' );
		$this->assertSame( 0, $lefts['moved inside'], 'the control: a group moved inside the content directory leaves nothing at its archive path' );
		$this->assertGreaterThan( 0, $lefts['given outside'], 'the control: a group given elsewhere leaves its old directory at its archive path' );
	}

	/**
	 * A case whose groups are directories of their own, with changes made while the scan runs, each seen by a tick of
	 * its own (a tick reads the clock about twenty times): uploads pointed back and forth, or the content directory
	 * given another path each time ('whole').
	 *
	 * @param int    $seed    Seed.
	 * @param string $kind    'repoint' or 'whole'.
	 * @param int    $changes How many changes.
	 * @param string $policy  'ask' or 'fail'.
	 * @param array  $with    Other fields of the case.
	 * @return array<string, mixed>
	 */
	private function changing( int $seed, string $kind, int $changes, string $policy, array $with = array() ): array {
		$case = $this->site(
			$seed,
			array_merge(
				array(
					'layout' => array(
						'plugins' => 'own',
						'themes'  => 'own',
						'uploads' => 'own',
					),
					'policy' => $policy,
				),
				$with
			)
		);
		// The fields site() does not take.
		foreach ( array( 'steps', 'legacy', 'retry', 'die_after_stop' ) as $key ) {
			if ( isset( $with[ $key ] ) ) {
				$case[ $key ] = $with[ $key ];
			}
		}
		$events = array();
		for ( $i = 0; $i < $changes; $i++ ) {
			$events[] = array(
				'step'  => 'scan',
				'clock' => 3 + $i * 24,
				'kind'  => $kind,
				'ops'   => 'whole' === $kind
					? self::whole( $case['root'], 'f' . $i, $case['root'] . '/outside' )
					: array( array( 'link', $case['root'] . '/site/wp-content/uploads', $case['root'] . '/phys/D' . ( $i % 2 ) ) ),
			);
		}
		$case['events'] = $events;
		return $case;
	}

	/**
	 * The lines of a group (relative to it), sorted.
	 *
	 * @param array<string, mixed> $result Result.
	 * @param string               $group  Group.
	 * @return string[]
	 */
	private static function lines_of( array $result, string $group ): array {
		$out = array();
		foreach ( $result['lines'] as $p ) {
			if ( 0 === strpos( $p, 'wp-content/' . $group . '/' ) ) {
				$out[] = substr( $p, strlen( 'wp-content/' . $group . '/' ) );
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Attended: a group whose directory keeps changing makes the scan start over MAX_RESCANS times, then the group is
	 * held out at the path it had and the scan makes one more pass; the question is built on that pass's listing and
	 * says why. Unattended, the change after MAX_RESCANS starts over stops the backup with the reason, and no extra pass
	 * is made; with no more changes than that, it goes on.
	 */
	public function test_a_group_that_keeps_changing_is_held_out_when_attended_and_stops_the_backup_when_not(): void {
		$cases   = array(
			$this->changing( 1, 'repoint', FileScanStep::MAX_RESCANS + 2, 'ask', array( 'steps' => array( 'scan', 'review' ) ) ),
			$this->changing( 2, 'repoint', FileScanStep::MAX_RESCANS + 2, 'fail' ),
			$this->changing( 3, 'repoint', FileScanStep::MAX_RESCANS, 'fail' ),
			$this->changing( 10, 'repoint', FileScanStep::MAX_RESCANS + 1, 'fail', array( 'retry' => true ) ),
			$this->changing( 13, 'repoint', FileScanStep::MAX_RESCANS + 1, 'fail', array( 'die_after_stop' => true ) ),
		);
		$results = $this->run_child( $cases );

		// The tick dies between the stop's checkpoint and the stop: the next tick goes on from that record, as a retry
		// would, and with nothing changing any more the scan finishes (the replay rule of that intermediate state).
		$died = $results[4];
		$this->assertTrue( $died['killed'], 'the control: it died right after that checkpoint' );
		$this->assertSame( 'done', $died['result'], $died['message'] );
		$this->assertSame( FileScanStep::MAX_RESCANS, $died['most'] );
		$this->assertSame( 0, (int) $died['record']['rescans'] );
		$this->assertSame( self::FILES, self::lines_of( $died, 'uploads' ) );

		// Unattended, retried once nothing changes any more (the last change was the one it stopped at): the retry is
		// a scan of its own, from the directories as they are, and finishes. (A review finding: the cursor kept the
		// record of before the last change, and the retry counted that change again and stopped at once.)
		$retried = $results[3];
		$this->assertSame( \WPCheckpoint\Jobs\ReviewStep::kept_changing_stop( array( 'uploads' ), false ), $retried['stopped'], 'it stopped first' );
		$this->assertSame( 'done', $retried['result'], $retried['message'] );
		$this->assertCount( FileScanStep::MAX_RESCANS + 1, $retried['fired'] );
		$this->assertSame( 0, (int) $retried['record']['rescans'] );
		$this->assertSame( 'listed', $retried['scan']['group_states']['uploads'] );
		$this->assertSame( self::FILES, self::lines_of( $retried, 'uploads' ) );

		// Attended.
		list( $attended, $unattended, $enough ) = $results;
		$this->assertSame( 'done', $attended['result'], $attended['message'] );
		$this->assertCount( FileScanStep::MAX_RESCANS + 2, $attended['fired'], 'every change happened during the scan: the last one while the group was held, which did not start it over' );
		$record = (array) $attended['record'];
		$this->assertSame( FileScanStep::MAX_RESCANS + 1, $record['rescans'] );
		$this->assertSame( array( 'uploads' ), array_keys( (array) $record['held'] ), 'only the group that changed' );
		$this->assertSame( ExpectedPath::slashed( $cases[0]['root'], 'site/wp-content/uploads' ), $record['held']['uploads'], 'at the path it had' );
		$this->assertFalse( $record['held_whole'] );
		$this->assertSame( 'unread', $attended['scan']['group_states']['uploads'] );
		$this->assertSame( 'kept-changing', $attended['scan']['group_reasons']['uploads'] );
		$this->assertSame( array( 'wp-content/uploads' ), $attended['scan']['lists']['unreadable'], 'its prefix among the entries not read (files.unread)' );
		$this->assertSame( array( 'uploads' ), $attended['scan']['unread_roots'] );
		$this->assertSame( array(), self::lines_of( $attended, 'uploads' ), 'none of its lines from any pass' );
		foreach ( array( 'plugins', 'themes' ) as $group ) {
			$this->assertSame( 'listed', $attended['scan']['group_states'][ $group ] );
			$this->assertSame( self::FILES, self::lines_of( $attended, $group ), "{$group} listed whole, once" );
		}
		$this->assertSame( FileScanStep::MAX_RESCANS, substr_count( $attended['log'], 'the listing starts over' ) );
		$this->assertSame( 1, substr_count( $attended['log'], 'kept changing while the files were listed; they are left out' ) );
		$this->assertSame( 'ask', $attended['review']['kind'] );
		$this->assertSame( array( 'unreadable' ), array_column( $attended['review']['questions'], 'id' ), 'asked with the entries that cannot be read' );
		$this->assertStringStartsWith( 'The directory of the uploads content group kept changing while the backup listed the files (it was moved, replaced or pointed elsewhere again and again), so the backup would hold none of its files. ', $attended['review']['questions'][0]['text'] );
		$this->assertSame( 'The directory of the uploads content group kept changing while the backup listed the files (it was moved, replaced or pointed elsewhere again and again), so the backup would hold none of its files. Continue without it (the backup is then marked incomplete and says why), or stop?', $attended['review']['questions'][0]['text'], 'not counted among the entries that cannot be read' );
		$this->assertStringContainsString( '"listing":2,"of":4', $attended['log'], 'the pass in the log, not hidden as a password' );

		// Unattended: stopped at the change after MAX_RESCANS starts over, with nothing held.
		$this->assertSame( 'stopped', $unattended['result'] );
		$this->assertSame( \WPCheckpoint\Jobs\ReviewStep::kept_changing_stop( array( 'uploads' ), false ), $unattended['message'] );
		$this->assertStringContainsString( 'Try again later', $unattended['message'] );
		$this->assertSame( FileScanStep::MAX_RESCANS, $unattended['most'], 'the last pass begun was the fourth' );
		$this->assertSame( 0, (int) $unattended['record']['rescans'], 'the cursor left for a retry is a scan begun afresh' );
		$this->assertSame( array(), (array) $unattended['record']['held'] );
		$this->assertSame( 0, substr_count( $unattended['log'], 'left out' ), 'no pass with the group held' );
		$this->assertNull( $unattended['scan'], 'the scan did not finish' );

		// The control: MAX_RESCANS changes, each seen: unattended, the fourth pass finishes and the backup goes on.
		$this->assertSame( 'done', $enough['result'], $enough['message'] );
		$this->assertCount( FileScanStep::MAX_RESCANS, $enough['fired'] );
		$this->assertSame( FileScanStep::MAX_RESCANS, (int) $enough['record']['rescans'] );
		$this->assertSame( array(), (array) $enough['record']['held'] );
		$this->assertSame( 'listed', $enough['scan']['group_states']['uploads'] );
		$this->assertSame( array( 'a.txt', 'b.txt', 'sub/c.txt', 'sub/d.txt', 'sub/deep/e.txt' ), self::lines_of( $enough, 'uploads' ) );
	}

	/**
	 * Attended, when no single group's own directory changed (the content directory was given another path each time)
	 * every group is held out, held_whole is recorded, and the question says the backup would hold the database alone.
	 */
	public function test_when_the_whole_keeps_changing_every_group_is_held_and_the_question_says_only_the_database(): void {
		$case    = $this->changing( 4, 'whole', FileScanStep::MAX_RESCANS + 2, 'ask', array( 'steps' => array( 'scan', 'review' ) ) );
		$result  = $this->run_child( array( $case ) )[0];
		$this->assertSame( 'done', $result['result'], $result['message'] );
		$record = (array) $result['record'];
		$this->assertTrue( $record['held_whole'] );
		$this->assertSame( array( 'plugins', 'themes', 'uploads' ), array_keys( (array) $record['held'] ) );
		$this->assertTrue( $result['scan']['held_whole'] );
		$this->assertSame( array(), $result['lines'], 'no file of any group' );
		foreach ( array( 'plugins', 'themes', 'uploads' ) as $group ) {
			$this->assertSame( 'kept-changing', $result['scan']['group_reasons'][ $group ] );
		}
		$this->assertSame( array( 'unreadable' ), array_column( $result['review']['questions'], 'id' ) );
		$this->assertSame(
			'None of the file groups would be in this backup, only the database: the content directory, the WordPress directory or the storage directory kept changing while the backup listed the files (moved, replaced or pointed elsewhere again and again), and that changes where every group is, so the backup would hold none of the files of the groups plugins, themes, uploads. Continue with a backup of the database alone (it is then marked incomplete and says why), or stop?',
			$result['review']['questions'][0]['text']
		);

		// The control: one group held, the others listed: the question does not say "only the database".
		$one = $this->run_child( array( $this->changing( 5, 'repoint', FileScanStep::MAX_RESCANS + 2, 'ask', array( 'steps' => array( 'scan', 'review' ) ) ) ) )[0];
		$this->assertStringNotContainsString( 'only the database', $one['review']['questions'][0]['text'] );
	}

	/**
	 * Once every chosen group is held out, a change (here the content directory again) does not start the scan over:
	 * that pass lists nothing, and starting over would hold no further group. Each change is made after a pass listed
	 * all it had to (the comparison before "done" sees it); the last one while the pass with every group held runs.
	 */
	public function test_once_every_group_is_held_a_change_does_not_start_the_scan_over(): void {
		$case   = $this->changing( 8, 'whole', 0, 'ask' );
		$whole  = static function ( string $root, int $i ): array {
			return self::whole( $root, 'g' . $i, $root . '/outside' );
		};
		$events = array();
		for ( $i = 0; $i <= FileScanStep::MAX_RESCANS; $i++ ) {
			$events[] = array( 'step' => 'scan', 'lines' => 3 * count( self::FILES ), 'kind' => 'whole', 'ops' => $whole( $case['root'], $i ) );
		}
		// The pass with every group held: fired when the directories are asked for after its index was cut back.
		$events[]       = array( 'step' => 'scan', 'lines' => 0, 'kind' => 'whole', 'ops' => $whole( $case['root'], 9 ) );
		$case['events'] = $events;
		$result         = $this->run_child( array( $case ) )[0];
		$this->assertSame( 'done', $result['result'], $result['message'] );
		$this->assertCount( count( $events ), $result['fired'], 'every change was made, the last while every group was held' );
		$record = (array) $result['record'];
		$this->assertTrue( $record['held_whole'] );
		$this->assertSame( array( 'plugins', 'themes', 'uploads' ), array_keys( (array) $record['held'] ) );
		$this->assertSame( FileScanStep::MAX_RESCANS + 1, (int) $record['rescans'], 'the last change did not start it over' );
		$this->assertSame( array(), $result['lines'] );
	}

	/**
	 * One site, its directories given in two spellings by turns (resolved in a web request, through the "current" link
	 * as WP-CLI is given it), nothing on disk changing: the scan does not start over and the pack leaves nothing out,
	 * whichever spelling each tick has. (A review finding: the paths were compared as written; three switches held
	 * every group out as kept changing.) The control: the same turns where the link is pointed at another release do
	 * start the scan over.
	 */
	public function test_one_directory_given_in_two_spellings_by_turns_is_not_a_change(): void {
		$cases = array();
		foreach ( array( 'spellings', 'another release', 'missing group' ) as $n => $how ) {
			$case = $this->site(
				11 + $n,
				array(
					'layout' => array(
						'plugins' => 'own',
						'themes'  => 'own',
						'uploads' => 'own',
					),
					'policy' => 'ask',
				)
			);
			$root = $case['root'];
			$fix  = array();
			if ( 'missing group' === $how ) {
				// The uploads directory not there, and given through the link however WordPress is given (an absolute
				// upload_path): only the WordPress and content directories switch spelling. With other-content chosen,
				// what is at uploads' archive path is judged (collide). (Second review: compared as written there.)
				rename( $root . '/site/wp-content/uploads', $root . '/uploads-away' );
				$case['groups'] = array( 'plugins', 'themes', 'uploads', 'other-content' );
				$fix            = array( 'uploads' => $root . '/current/wp-content/uploads' );
				$dirs           = (array) json_decode( (string) file_get_contents( $case['dirs_file'] ), true );
				file_put_contents( $case['dirs_file'], (string) json_encode( array_merge( $dirs, $fix ), JSON_UNESCAPED_SLASHES ) );
			}
			if ( 'another release' === $how ) {
				foreach ( self::GROUPS as $group ) {
					$this->files( $root . '/site2/wp-content/' . $group, $group );
				}
			}
			symlink( $root . '/site', $root . '/current' );
			$dirs  = (array) json_decode( (string) file_get_contents( $case['dirs_file'] ), true );
			$spell = static function ( string $as ) use ( $dirs, $root, $fix ): array {
				$ops = array();
				foreach ( $dirs as $key => $path ) {
					if ( ! isset( $fix[ $key ] ) ) {
						$ops[] = array( 'set', $key, str_replace( $root . '/site', $root . '/' . $as, (string) $path ) );
					}
				}
				return $ops;
			};
			$events = array();
			if ( 'missing group' === $how ) {
				// A small site, listed in a tick or two: switched once while the scan runs, and not back before it is
				// compared (a switch there and back within a tick would not be seen either way).
				$events[] = array(
					'step'  => 'scan',
					'clock' => 3,
					'kind'  => 'spelling',
					'ops'   => $spell( 'current' ),
				);
			}
			for ( $i = 1; $i <= 12; $i++ ) {
				foreach ( 'missing group' === $how ? array( 'pack' ) : array( 'scan', 'pack' ) as $step ) {
					$ops = $spell( 1 === $i % 2 ? 'current' : 'site' );
					if ( 'another release' === $how && 'scan' === $step && $i <= 3 ) {
						// The link pointed at another release, and given through it: the place differs.
						$ops = array_merge( array( array( 'link', $root . '/current', $root . '/site' . ( 1 === $i % 2 ? '2' : '' ) ) ), $spell( 'current' ) );
					}
					$events[] = array(
						'step'  => $step,
						'clock' => $i * 6,
						'kind'  => 'spelling',
						'ops'   => $ops,
					);
				}
			}
			$case['events'] = $events;
			$cases[]        = $case;
		}
		list( $spellings, $release, $missing ) = $this->run_child( $cases );
		$this->assertSame( 'done', $missing['result'], $missing['message'] );
		$this->assertGreaterThanOrEqual( 6, count( $missing['fired'] ) );
		$this->assertSame( 0, $missing['most'], 'a group not there, given in one spelling: never started over' );
		$this->assertNotSame( 'listed', $missing['scan']['group_states']['uploads'] );
		$this->assertSame( self::FILES, self::lines_of( $missing, 'plugins' ) );
		$this->assertSame( 'done', $spellings['result'], $spellings['message'] );
		$this->assertGreaterThanOrEqual( 6, count( $spellings['fired'] ), 'the control: the spelling changed while the steps ran' );
		$this->assertSame( 0, $spellings['most'], 'never started over' );
		$this->assertSame( '', self::violations( $cases[0], $spellings ) );
		$this->assertSame( 15, count( $spellings['packed'] ), 'every file packed' );
		$this->assertSame( 0, (int) $spellings['pack']['moved']['count'] );
		// The control: where the link leads changed, and the scan started over.
		$this->assertGreaterThan( 0, $release['most'] );
	}

	/**
	 * A scan begun by an earlier version (its cursor has no record of the roots) starts over once, not counted as one of
	 * the MAX_RESCANS, and lists every file once.
	 */
	public function test_a_scan_an_earlier_version_began_starts_over_once_uncounted(): void {
		$case = $this->changing( 6, 'repoint', 0, 'fail', array( 'legacy' => 2 ) );
		$base = $this->changing( 7, 'repoint', 0, 'fail' );
		list( $legacy, $plain ) = $this->run_child( array( $case, $base ) );
		$this->assertSame( 'done', $legacy['result'], $legacy['message'] );
		$this->assertSame( 1, substr_count( $legacy['log'], 'begun by an earlier version; it starts over' ), 'started over' );
		$this->assertSame( 0, (int) $legacy['record']['rescans'], 'not counted' );
		$this->assertSame( '', self::violations( $case, $legacy ) );
		foreach ( array( 'plugins', 'themes', 'uploads' ) as $group ) {
			$this->assertSame( self::FILES, self::lines_of( $legacy, $group ), "{$group} once" );
		}
		// The control: the same site without the earlier version's cursor does not start over.
		$this->assertSame( 0, substr_count( $plain['log'], 'starts over' ) );
		$this->assertGreaterThan( $plain['saves']['scan'], $legacy['saves']['scan'], 'the scan began again' );
	}

	/**
	 * The budget of the passes (MAX_RESCANS): a site of many files in all five groups, each pass changed right after it
	 * listed everything (the change is seen by the comparison before "done": the whole pass is wasted, the worst place
	 * for it), on the real clock and the smallest time budget a tick gets (5 seconds). Attended, the most passes a scan
	 * can make: MAX_RESCANS + 1 full ones, then one for each group held (4 + 5), the last listing nothing. Unattended, it
	 * stops after the fourth. Measured: the ticks and the time; held to: no more ticks than the listing needs at the
	 * budget plus one a pass (a change seen before "done" ends its tick), and the whole under two minutes. The numbers
	 * are written out (on the development machine: 9 ticks, under 2 seconds attended; 4 ticks, about 1 unattended).
	 */
	public function test_the_most_passes_a_scan_can_make_over_a_site_of_many_files_stay_within_reason(): void {
		$sizes = array(
			'uploads'       => 12000,
			'plugins'       => 4000,
			'themes'        => 2000,
			'mu-plugins'    => 1000,
			'other-content' => 1000,
		);
		$all   = array_sum( $sizes );
		$base  = $this->sandbox . '/budget';
		foreach ( $sizes as $group => $count ) {
			$dir = 'other-content' === $group ? $base . '/site/wp-content' : $base . '/phys/' . $group;
			for ( $i = 0; $i < $count; $i++ ) {
				if ( 0 === $i % 100 ) {
					mkdir( $dir . '/d' . intdiv( $i, 100 ), 0700, true );
				}
				file_put_contents( $dir . '/d' . intdiv( $i, 100 ) . '/f' . $i . '.txt', 'x' );
			}
		}
		$cases = array();
		foreach ( array( 'ask', 'fail' ) as $policy ) {
			$root = $base . '/' . $policy;
			mkdir( $root . '/store', 0700, true );
			$dirs = array(
				'abspath'       => $base . '/site/',
				'content'       => $base . '/site/wp-content',
				'other-content' => $base . '/site/wp-content',
			);
			foreach ( array( 'plugins', 'themes', 'uploads', 'mu-plugins' ) as $group ) {
				symlink( $base . '/phys/' . $group, $root . '/' . $group . '-0' );
				$dirs[ $group ] = $root . '/' . $group . '-0';
			}
			file_put_contents( $root . '/dirs.json', json_encode( $dirs, JSON_UNESCAPED_SLASHES ) );
			// After each pass listed all, WordPress gives a group as the directory itself where it gave a link to it, or
			// the other way round (odd k: the directory): its signature changes (whether its path is a link), its files
			// do not. Another link to the same directory would be the same place (ScanRoots::place()), not a change.
			$set    = static function ( string $group, int $k ) use ( $root, $base ): array {
				return array( array( 'set', $group, 1 === $k % 2 ? $base . '/phys/' . $group : $root . '/' . $group . '-0' ) );
			};
			$events = array();
			for ( $pass = 0; $pass <= FileScanStep::MAX_RESCANS; $pass++ ) {
				$events[] = array( 'step' => 'scan', 'lines' => $all, 'kind' => 'set', 'ops' => $set( 'mu-plugins', $pass + 1 ) );
			}
			$events[] = array( 'step' => 'scan', 'lines' => $all - 1000, 'kind' => 'set', 'ops' => $set( 'themes', 1 ) );
			$events[] = array( 'step' => 'scan', 'lines' => $all - 3000, 'kind' => 'set', 'ops' => $set( 'plugins', 1 ) );
			$events[] = array( 'step' => 'scan', 'lines' => $all - 7000, 'kind' => 'set', 'ops' => $set( 'uploads', 1 ) );
			// The last group listed, other-content, is held by a change of the content directory (of no group's own).
			$events[] = array(
				'step'  => 'scan',
				'lines' => 1000,
				'kind'  => 'whole',
				'ops'   => self::whole( $root, 'moved', $base . '/phys/mu-plugins/d0' ),
			);
			$cases[] = array(
				'work'       => $root . '/store/tmp/job-1',
				'storage'    => $root . '/store',
				'dirs_file'  => $root . '/dirs.json',
				'groups'     => array_keys( $sizes ),
				'policy'     => $policy,
				'events'     => $events,
				'kill'       => null,
				'steps'      => array( 'scan' ),
				'real_clock' => true,
				'budget'     => 5,
				'light'      => true,
			);
		}
		list( $attended, $unattended ) = $this->run_child( $cases );

		$this->assertSame( 'done', $attended['result'], $attended['message'] );
		$this->assertCount( count( $cases[0]['events'] ), $attended['fired'], 'every pass was changed after it listed everything' );
		$record = (array) $attended['record'];
		$this->assertSame( FileScanStep::MAX_RESCANS + 5, (int) $record['rescans'], '4 + 5 passes' );
		$this->assertEqualsCanonicalizing( array_keys( $sizes ), array_keys( (array) $record['held'] ), 'every group held, one more each pass' );
		$this->assertSame( 0, $attended['count'], 'the last pass lists nothing' );

		$this->assertSame( 'stopped', $unattended['result'] );
		$this->assertCount( FileScanStep::MAX_RESCANS + 1, $unattended['fired'], 'stopped at the change after the fourth pass' );
		$this->assertSame( FileScanStep::MAX_RESCANS, $unattended['most'] );

		// Listed in all: four whole passes, then the site less each group held.
		$listed = ( FileScanStep::MAX_RESCANS + 1 ) * $all + ( $all - 1000 ) + ( $all - 3000 ) + ( $all - 7000 ) + 1000;
		fwrite(
			STDERR,
			sprintf(
				"\nPasses over %d files, a 5-second tick: attended 4 + 5 passes (%d entries listed): %d ticks, %.1f s; unattended 4 passes: %d ticks, %.1f s\n",
				$all,
				$listed,
				$attended['ticks']['scan'],
				$attended['seconds']['scan'],
				$unattended['ticks']['scan'],
				$unattended['seconds']['scan']
			)
		);
		// Within reason: no more ticks than one a pass beyond the ticks the listing itself needs at the budget, and the
		// time in the order of the listing alone (a tick runs to its budget only when there is that much to list).
		$this->assertLessThanOrEqual( (int) ceil( $attended['seconds']['scan'] / 5 ) + FileScanStep::MAX_RESCANS + 5 + 1, $attended['ticks']['scan'], 'ticks' );
		$this->assertLessThan( 120.0, $attended['seconds']['scan'], 'time' );
	}

	public function test_generated_changes_keep_the_invariants(): void {
		$count = max( 2, (int) ( getenv( 'WPCHECKPOINT_SHIFTS' ) ?: 160 ) );
		$first = (int) ( getenv( 'WPCHECKPOINT_SHIFTS_SEED' ) ?: 1 );
		$cases = array();
		for ( $seed = $first; $seed < $first + $count; $seed++ ) {
			$case = $this->site( $seed );
			mt_srand( $seed * 7919 );
			$events = array();
			$kinds  = array();
			$many   = mt_rand( 0, 3 ) ? mt_rand( 0, 3 ) : mt_rand( 4, 7 );
			if ( 0 === mt_rand( 0, 4 ) ) {
				// A directory that keeps changing while the scan runs: pointed back and forth every few units.
				$group = self::GROUPS[ mt_rand( 0, 2 ) ];
				$path  = $case['root'] . '/site/wp-content/' . $group;
				$whole = 0 === mt_rand( 0, 2 );
				for ( $i = 0; $i < 7; $i++ ) {
					$events[] = array(
						'step'  => 'scan',
						// More than a tick apart (a tick reads the clock about twenty times): each change is seen
						// by a tick of its own.
						'clock' => 3 + $i * 24 + mt_rand( 0, 4 ),
						'kind'  => $whole ? 'whole' : 'repoint',
						'ops'   => $whole
							? self::whole( $case['root'], 'f' . $i, $case['root'] . '/outside' )
							: array( array( 'link', $path, $case['root'] . '/phys/D' . ( $i % 2 ) ) ),
					);
				}
				$many = 0;
			}
			for ( $i = 0; $i < $many; $i++ ) {
				list( $kind, $ops ) = self::change( $case['root'], $i );
				$step               = mt_rand( 0, 2 ) ? 'scan' : 'pack';
				$event              = array( 'step' => $step, 'ops' => $ops, 'kind' => $kind );
				if ( 'pack' === $step && mt_rand( 0, 1 ) ) {
					$event['judge'] = mt_rand( 1, 10 );
				} else {
					$event['clock'] = mt_rand( 1, 'scan' === $step ? 40 : 30 );
				}
				$events[] = $event;
				$kinds[]  = $kind;
			}
			$case['events'] = $events;
			$case['policy'] = mt_rand( 0, 3 ) ? 'ask' : 'fail';
			if ( mt_rand( 0, 1 ) ) {
				$case['kill'] = array(
					'step' => mt_rand( 0, 1 ) ? 'scan' : 'pack',
					'save' => mt_rand( 1, 8 ),
				);
			}
			$cases[] = $case;
		}
		$results = $this->run_child( $cases );
		$seen    = array();
		$errors  = array();
		foreach ( $results as $i => $result ) {
			$case = $cases[ $i ];
			$why  = self::violations( $case, $result );
			if ( '' !== $why ) {
				$what = array();
				foreach ( (array) $result['fired'] as $index ) {
					$event  = $case['events'][ $index ];
					$what[] = $event['kind'] . '@' . $event['step'] . ( isset( $event['judge'] ) ? ' judge ' . $event['judge'] : ' clock ' . $event['clock'] );
				}
				$errors[] = 'seed ' . $case['seed'] . ' (' . $case['policy'] . ', fired: ' . implode( ', ', $what ) . ( $result['killed'] ? ', killed ' . json_encode( $case['kill'] ) : '' ) . '): ' . $why;
			}
			foreach ( (array) $result['fired'] as $index ) {
				$event = $case['events'][ $index ];
				$seen[ $event['kind'] . '@' . $event['step'] . ( isset( $event['judge'] ) ? '-judge' : '-clock' ) ] = ( $seen[ $event['kind'] . '@' . $event['step'] . ( isset( $event['judge'] ) ? '-judge' : '-clock' ) ] ?? 0 ) + 1;
			}
			$record = (array) ( $result['record'] ?? array() );
			$tally  = array(
				'started over'           => (int) ( $record['rescans'] ?? 0 ) > 0,
				'groups held'            => array() !== (array) ( $record['held'] ?? array() ),
				'held as a whole'        => ! empty( $record['held_whole'] ),
				'stopped unattended'     => 'stopped' === $result['result'],
				'left out as moved'      => (int) ( $result['pack']['moved']['count'] ?? 0 ) > 0,
				'killed in the scan'     => $result['killed'] && 'scan' === ( $case['kill']['step'] ?? '' ),
				'killed in the pack'     => $result['killed'] && 'pack' === ( $case['kill']['step'] ?? '' ),
				'killed, nothing changed' => $result['killed'] && array() === $case['events'],
			);
			foreach ( $tally as $what => $yes ) {
				$seen[ $what ] = ( $seen[ $what ] ?? 0 ) + ( $yes ? 1 : 0 );
			}
		}
		$this->assertSame( array(), $errors, implode( "\n", array_slice( $errors, 0, 20 ) ) );
		ksort( $seen );
		fwrite( STDERR, "\nExport shifts: " . json_encode( $seen ) . "\n" );
		foreach ( array( 'repoint', 'aside', 'set', 'sublink', 'whole', 'replace' ) as $kind ) {
			$this->assertGreaterThan( 0, $seen[ $kind . '@scan-clock' ] ?? 0, "the control: a {$kind} change happened while the scan ran" );
			$this->assertGreaterThan( 0, $seen[ $kind . '@pack-clock' ] ?? 0, "the control: a {$kind} change happened while the pack ran" );
		}
		$this->assertGreaterThan( 0, $seen['sublink@pack-judge'] ?? 0, 'the control: a directory on the way was replaced between the judgement of a file and its open' );
		foreach ( array( 'started over', 'groups held', 'held as a whole', 'stopped unattended', 'left out as moved', 'killed in the scan', 'killed in the pack', 'killed, nothing changed' ) as $what ) {
			$this->assertGreaterThan( 0, $seen[ $what ], "the control: {$what}" );
		}
	}
}
