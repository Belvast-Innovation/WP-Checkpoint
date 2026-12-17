<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\RestoreFilesPreflightStep;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The invariants of RestoreFilesPreflightStep::judge_page() (P1–P4, in its docblock) on generated trees: directories
 * of 0 to 12 entries, some that cannot be opened (not on Windows, where permissions do not do that), and lists of
 * paths of every kind the missing phase meets: there; not there in a directory that can be listed whole, in one that
 * cannot (too large, or not to be opened); not there under one to six directories that are not there either, the
 * chains shared between paths; a name as the export shows it in files.left_out and the same spelling in another
 * list; of no place; unnamed. Each case is judged page by page from its first path to its last, with random bounds.
 * What each path should give, and what each look costs, is known from the construction (and, for a directory made
 * not to be opened, from opening it here, since a privileged user opens it all the same), not from the code under
 * test.
 *
 * The cost of a directory given up is known only within two: when it gives up, it may or may not have read "." and
 * ".." yet (readdir() returns them in no set order). The checks are one-sided accordingly.
 *
 * Fixed seeds, CASES cases. Each kind, and each way a page ends, is counted as a control.
 */
final class MissingPagesTest extends TestCase {

	const CASES = 150;

	/** @var string */
	private $root = '';

	/** @var string[] Directories made not to be opened, given their permissions back before the sandbox is removed. */
	private $locked = array();

	protected function set_up(): void {
		parent::set_up();
		$this->root = Sandbox::make( 'missing-pages' );
	}

	protected function tear_down(): void {
		foreach ( $this->locked as $dir ) {
			chmod( $dir, 0755 );
		}
		if ( '' !== $this->root ) {
			Sandbox::remove( $this->root );
		}
		parent::tear_down();
	}

	public function test_every_page_keeps_the_invariants(): void {
		$seen = array();
		for ( $seed = 1; $seed <= self::CASES; $seed++ ) {
			$this->one_case( $seed, $seen );
		}
		ksort( $seen );
		$kinds = array( 'there', 'gone listed', 'gone too large', 'gone deeper', 'a chain climbed twice in a page', 'shown left out', 'shown elsewhere', 'no place', 'unnamed', 'unnamed, not held', 'counted, not held', 'ended by page', 'ended by cap', 'ended at the end' );
		// Not on Windows, and not for a user whom permissions do not stop (root opens them all the same: the oracle
		// knows, but there is no such case to count).
		if ( '\\' !== DIRECTORY_SEPARATOR && 0 === ( $seen['locked, and opened all the same'] ?? 0 ) ) {
			$kinds[] = 'under a directory not to be opened';
		}
		foreach ( $kinds as $kind ) {
			$this->assertGreaterThan( 10, $seen[ $kind ] ?? 0, 'the control: generated often enough: ' . $kind . ' ' . json_encode( $seen ) );
		}
	}

	/**
	 * One generated case, judged page by page.
	 *
	 * @param int                $seed Seed.
	 * @param array<string, int> $seen Kinds and page ends seen (updated).
	 */
	private function one_case( int $seed, array &$seen ): void {
		mt_srand( $seed );
		$base = $this->root . '/case-' . $seed;
		mkdir( $base );
		$most = mt_rand( 1, 12 );
		// Directories, how many entries each holds, and whether it can be opened.
		$dirs = array();
		$open = array();
		for ( $d = 0, $count = mt_rand( 1, 5 ); $d < $count; $d++ ) {
			$dir = $base . '/d' . $d;
			mkdir( $dir );
			$dirs[ $dir ] = mt_rand( 0, 12 );
			for ( $e = 0; $e < $dirs[ $dir ]; $e++ ) {
				touch( $dir . '/e' . $e );
			}
			// Drawn on every platform, so that a seed makes the same case everywhere (on Windows the draw does not lock it).
			$lock = 0 === mt_rand( 0, 4 );
			if ( $lock && '\\' !== DIRECTORY_SEPARATOR ) {
				chmod( $dir, 0311 ); // Its entries can be looked at by name; it cannot be listed.
				$this->locked[] = $dir;
			}
			$handle       = @opendir( $dir );
			$open[ $dir ] = false !== $handle;
			if ( false !== $handle ) {
				closedir( $handle );
				if ( in_array( $dir, $this->locked, true ) ) {
					$seen['locked, and opened all the same'] = ( $seen['locked, and opened all the same'] ?? 0 ) + 1;
				}
			}
		}
		$paths  = array();
		$froms  = array(); // p => its list.
		$places = array(); // p => the place where() gives.
		$expect = array(); // p => counted, unnamed, or neither ('').
		$climbs = array(); // p => array( directories not there it climbs past, the directory there it looks at ('' for none), the chain ).
		for ( $i = 0, $count = mt_rand( 1, 25 ); $i < $count; $i++ ) {
			$dir   = array_rand( $dirs );
			$kinds = array( 'there', 'gone', 'gone deeper', 'shown left out', 'shown elsewhere', 'no place', 'unnamed' );
			$kind  = $kinds[ mt_rand( 0, count( $kinds ) - 1 ) ];
			if ( 'there' === $kind && 0 === $dirs[ $dir ] ) {
				$kind = 'gone';
			}
			$from  = 'shown left out' === $kind ? 'left_out' : ( mt_rand( 0, 1 ) ? 'unread' : 'not_held' );
			$live  = $dir . '/e' . mt_rand( 0, max( 0, $dirs[ $dir ] - 1 ) );
			$climb = array( 0, '' );
			if ( 'gone' === $kind ) {
				$live  = $dir . '/gone-' . $i;
				$climb = array( 0, $dir );
				$kind  = $dirs[ $dir ] > $most ? 'gone too large' : 'gone listed';
			} elseif ( 'gone deeper' === $kind ) {
				// One to six directories that are not there, under a chain another path may have taken already.
				$chain = $dir . '/m' . mt_rand( 0, 1 );
				$depth = mt_rand( 1, 6 );
				$live  = $chain . str_repeat( '/l', $depth - 1 ) . '/gone-' . $i;
				$climb = array( $depth, $dir, $chain );
			} elseif ( 0 === strpos( $kind, 'shown' ) ) {
				$live  = $dir . '/gone?' . $i;
				$climb = array( 0, $dir );
			}
			if ( ! $open[ $dir ] && '' !== $climb[1] ) {
				$seen['under a directory not to be opened'] = ( $seen['under a directory not to be opened'] ?? 0 ) + 1;
			}
			// The manifest's spelling, which as_shown() reads: the shown kinds with the "?" a shown name has.
			$p             = 'p' . $i . '-' . $kind . ( 0 === strpos( $kind, 'shown' ) ? '?' : '' );
			$seen[ $kind ] = ( $seen[ $kind ] ?? 0 ) + 1;
			$paths[]       = array(
				'p'    => $p,
				'from' => $from,
			);
			$froms[ $p ]   = $from;
			$places[ $p ]  = 'no place' === $kind ? null : array(
				'group' => 'unnamed' === $kind ? RestoreFilesPreflightStep::UNNAMED : 'uploads',
				'live'  => 'unnamed' === $kind ? '' : $live,
			);
			$climbs[ $p ]  = 'no place' === $kind || 'unnamed' === $kind ? array( 0, '' ) : $climb;
			if ( 'unnamed' === $kind ) {
				$expect[ $p ] = 'unnamed';
			} elseif ( 'no place' === $kind ) {
				$expect[ $p ] = '';
			} else {
				// Counted: there; where it would be cannot be listed whole (too large, or not to be opened); a name shown
				// in place of another.
				$untold       = '' !== $climb[1] && ( ! $open[ $climb[1] ] || $dirs[ $climb[1] ] > $most );
				$expect[ $p ] = 'there' === $kind || $untold || 'shown left out' === $kind ? 'counted' : '';
			}
		}
		$where   = static function ( string $p ) use ( $places ) {
			return $places[ $p ];
		};
		$page    = mt_rand( 1, 10 );
		$cap     = mt_rand( 1, 40 );
		$at      = 0;
		$counted  = array();
		$unnamed  = 0;
		$not_held = 0;
		$why     = 'seed ' . $seed . ' (most ' . $most . ', cap ' . $cap . ', page ' . $page . ')';
		while ( $at < count( $paths ) ) {
			$out    = RestoreFilesPreflightStep::judge_page( $paths, $at, $page, $most, $cap, $where );
			$judged = array_slice( $paths, $at, $out['at'] - $at );
			// P2 progress.
			$this->assertGreaterThan( $at, $out['at'], $why . ': a page with a path left judges one' );
			$this->assertLessThanOrEqual( $page, count( $judged ), $why );
			// What the judged paths' looks cost: a look for each directory not there climbed past (never kept, so again
			// for every path); the directory there once a page: a look, and its entries read when it opens (all of them
			// and the two dots when it has at most $most, else $most + 1 names and maybe the dots).
			$low   = 0;
			$high  = 0;
			$first = null; // The same, of every path but the last.
			$done  = array();
			$taken = array(); // Chains of directories not there climbed in this page: climbed again, they cost again.
			foreach ( $judged as $n => $entry ) {
				if ( count( $judged ) - 1 === $n ) {
					$first = array( $low, $high );
				}
				list( $missing, $dir ) = $climbs[ $entry['p'] ];
				$chain                 = (string) ( $climbs[ $entry['p'] ][2] ?? '' );
				if ( '' !== $chain && isset( $taken[ $chain ] ) ) {
					$seen['a chain climbed twice in a page'] = ( $seen['a chain climbed twice in a page'] ?? 0 ) + 1;
				}
				$taken[ $chain ] = true;
				$low                  += $missing;
				$high                 += $missing;
				if ( '' !== $dir && ! isset( $done[ $dir ] ) ) {
					$done[ $dir ] = true;
					$whole        = $dirs[ $dir ] <= $most;
					$low         += 1 + ( ! $open[ $dir ] ? 0 : ( $whole ? $dirs[ $dir ] + 2 : $most + 1 ) );
					$high        += 1 + ( ! $open[ $dir ] ? 0 : ( $whole ? $dirs[ $dir ] + 2 : $most + 3 ) );
				}
			}
			$this->assertGreaterThanOrEqual( $low, $out['read'], $why . ': costs what the looks cost' );
			$this->assertLessThanOrEqual( $high, $out['read'], $why . ': costs what the looks cost' );
			// P1 bounded: below the cap before the last path, which costs at most its climb and one directory.
			$this->assertLessThan( $cap, $first[0], $why . ': no path judged once the cap was reached' );
			$this->assertLessThan( $cap + 6 + 1 + $most + 3, $out['read'], $why );
			// P3 it ends early only once the cap is reached.
			if ( $out['at'] < count( $paths ) && count( $judged ) < $page ) {
				$this->assertGreaterThanOrEqual( $cap, $high, $why . ': ended early before the cap was reached' );
				$end = 'ended by cap';
			} elseif ( $out['at'] < count( $paths ) ) {
				$end = 'ended by page';
			} else {
				$end = 'ended at the end';
			}
			$seen[ $end ] = ( $seen[ $end ] ?? 0 ) + 1;
			foreach ( $out['counted'] as $entry ) {
				$counted[] = $entry['p'];
				$this->assertSame( 'uploads', $entry['group'], $why );
				$this->assertSame( $froms[ $entry['p'] ], $entry['from'], $why . ': a path counted keeps its list' );
			}
			$unnamed  += $out['unnamed'];
			$not_held += $out['unnamed_not_held'];
			$at        = $out['at'];
		}
		// Of the unnamed, those of files.not_held, as known from the construction.
		$expected = 0;
		foreach ( $expect as $p => $e ) {
			if ( 'not_held' === $froms[ $p ] && '' !== $e ) {
				$seen[ $e . ', not held' ] = ( $seen[ $e . ', not held' ] ?? 0 ) + 1;
			}
			$expected += 'unnamed' === $e && 'not_held' === $froms[ $p ] ? 1 : 0;
		}
		$this->assertSame( $expected, $not_held, $why );
		// P4 the same answer however split: as known from the construction.
		$this->assertSame( array_keys( array_filter( $expect, static function ( $e ) { return 'counted' === $e; } ) ), $counted, $why );
		$this->assertSame( count( array_filter( $expect, static function ( $e ) { return 'unnamed' === $e; } ) ), $unnamed, $why );
	}
}
