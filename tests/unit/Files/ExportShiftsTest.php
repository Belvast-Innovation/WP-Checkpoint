<?php

namespace WPCheckpoint\Tests\Unit\Files;

use WPCheckpoint\Archive\Completeness;
use WPCheckpoint\Jobs\FileScanStep;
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
				return array( 'whole', array( array( 'link', $root . '/site/wp-content-' . $n, $root . '/site/wp-content' ), array( 'set', 'content', $root . '/site/wp-content-' . $n ) ) );
		}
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
		if ( 'stopped' === $result['result'] && FileScanStep::MAX_RESCANS !== (int) ( $record['rescans'] ?? -1 ) ) {
			$bad[] = 'passes: stopped after ' . (int) ( $record['rescans'] ?? -1 ) . ' starts over';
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
							? array( array( 'link', $case['root'] . '/site/wp-content-f' . $i, $case['root'] . '/site/wp-content' ), array( 'set', 'content', $case['root'] . '/site/wp-content-f' . $i ) )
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
