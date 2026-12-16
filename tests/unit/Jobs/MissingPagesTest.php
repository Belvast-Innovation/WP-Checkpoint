<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\RestoreFilesPreflightStep;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The invariants of RestoreFilesPreflightStep::judge_page() (P1–P4, in its docblock) on generated trees: directories
 * of 0 to 12 entries, and lists of paths of every kind the missing phase meets (there, not there in a directory that
 * can be listed whole, not there in one that cannot, not there under a directory that is not there either, a name as
 * the export shows it in files.left_out and the same spelling in another list, of no place, unnamed). Each case is
 * judged page by page from its first path to its last, with random bounds; what each path should give, and how many
 * entries listing its directory reads, is known from the construction, not from the code under test.
 *
 * Fixed seeds, CASES cases. Each kind, and each way a page ends, is counted as a control.
 */
final class MissingPagesTest extends TestCase {

	const CASES = 150;

	/** @var string */
	private $root = '';

	protected function set_up(): void {
		parent::set_up();
		$this->root = Sandbox::make( 'missing-pages' );
	}

	protected function tear_down(): void {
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
		foreach ( array( 'there', 'gone listed', 'gone too large', 'gone deeper', 'shown left out', 'shown elsewhere', 'no place', 'unnamed', 'ended by page', 'ended by cap', 'ended at the end' ) as $kind ) {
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
		// Directories and how many entries each holds.
		$dirs = array();
		for ( $d = 0, $count = mt_rand( 1, 5 ); $d < $count; $d++ ) {
			$dir = $base . '/d' . $d;
			mkdir( $dir );
			$dirs[ $dir ] = mt_rand( 0, 12 );
			for ( $e = 0; $e < $dirs[ $dir ]; $e++ ) {
				touch( $dir . '/e' . $e );
			}
		}
		$paths  = array();
		$places = array(); // p => the place where() gives.
		$expect = array(); // p => counted, unnamed, or neither ('').
		$lists  = array(); // p => the directory listing it reads ('' for none).
		for ( $i = 0, $count = mt_rand( 1, 25 ); $i < $count; $i++ ) {
			$dir   = array_rand( $dirs );
			$kinds = array( 'there', 'gone', 'gone deeper', 'shown left out', 'shown elsewhere', 'no place', 'unnamed' );
			$kind  = $kinds[ mt_rand( 0, count( $kinds ) - 1 ) ];
			if ( 'there' === $kind && 0 === $dirs[ $dir ] ) {
				$kind = 'gone';
			}
			$from   = 'shown left out' === $kind ? 'left_out' : ( mt_rand( 0, 1 ) ? 'unread' : 'not_held' );
			$live   = $dir . '/e' . mt_rand( 0, max( 0, $dirs[ $dir ] - 1 ) );
			$listed = '';
			if ( 'gone' === $kind || 'gone deeper' === $kind ) {
				$live   = 'gone' === $kind ? $dir . '/gone-' . $i : $dir . '/no-such-' . $i . '/gone';
				$listed = $dir;
				$kind   = 'gone deeper' === $kind ? $kind : ( $dirs[ $dir ] > $most ? 'gone too large' : 'gone listed' );
			}
			if ( 'shown left out' === $kind || 'shown elsewhere' === $kind ) {
				$live   = $dir . '/gone?' . $i;
				$listed = $dir;
			}
			// The manifest's spelling, which as_shown() reads: the shown kinds with the "?" a shown name has.
			$p             = 'p' . $i . '-' . $kind . ( 0 === strpos( $kind, 'shown' ) ? '?' : '' );
			$seen[ $kind ] = ( $seen[ $kind ] ?? 0 ) + 1;
			$paths[]      = array(
				'p'    => $p,
				'from' => $from,
			);
			$lists[ $p ]  = $listed;
			$places[ $p ] = 'no place' === $kind ? null : array(
				'group' => 'unnamed' === $kind ? RestoreFilesPreflightStep::UNNAMED : 'uploads',
				'live'  => 'unnamed' === $kind ? '' : $live,
			);
			if ( 'unnamed' === $kind ) {
				$lists[ $p ]  = '';
				$expect[ $p ] = 'unnamed';
			} elseif ( 'no place' === $kind ) {
				$lists[ $p ]  = '';
				$expect[ $p ] = '';
			} else {
				// Counted: there; where it would be cannot be listed whole; a name shown in place of another.
				$too_large    = '' !== $listed && $dirs[ $listed ] > $most;
				$expect[ $p ] = 'there' === $kind || $too_large || 'shown left out' === $kind ? 'counted' : '';
			}
		}
		$where = static function ( string $p ) use ( $places ) {
			return $places[ $p ];
		};
		$page    = mt_rand( 1, 10 );
		$cap     = mt_rand( 1, 40 );
		$at      = 0;
		$counted = array();
		$unnamed = 0;
		$why     = 'seed ' . $seed . ' (most ' . $most . ', cap ' . $cap . ', page ' . $page . ')';
		while ( $at < count( $paths ) ) {
			$out    = RestoreFilesPreflightStep::judge_page( $paths, $at, $page, $most, $cap, $where );
			$judged = array_slice( $paths, $at, $out['at'] - $at );
			// P2 progress.
			$this->assertGreaterThan( $at, $out['at'], $why . ': a page with a path left judges one' );
			$this->assertLessThanOrEqual( $page, count( $judged ), $why );
			// What listing the directories of the judged paths reads: each directory once a page; one of at most $most
			// entries whole ("." and ".." too); a larger one $most + 1 names and up to both dots, then given up.
			$low   = 0;
			$high  = 0;
			$first = array(); // The same, of every path but the last.
			$done  = array();
			foreach ( $judged as $n => $entry ) {
				$dir = $lists[ $entry['p'] ];
				if ( '' !== $dir && ! isset( $done[ $dir ] ) ) {
					$done[ $dir ] = true;
					$whole        = $dirs[ $dir ] <= $most;
					$low         += $whole ? $dirs[ $dir ] + 2 : $most + 1;
					$high        += $whole ? $dirs[ $dir ] + 2 : $most + 3;
				}
				if ( count( $judged ) - 2 === $n ) {
					$first = array( $low, $high );
				}
			}
			$this->assertGreaterThanOrEqual( $low, $out['read'], $why . ': reads what the listings read' );
			$this->assertLessThanOrEqual( $high, $out['read'], $why . ': reads what the listings read' );
			// P1 bounded: below the cap before the last path.
			if ( array() !== $first ) {
				$this->assertLessThan( $cap, $first[0], $why . ': no path judged once the cap was read' );
			}
			$this->assertLessThan( $cap + $most + 3, $out['read'], $why );
			// P3 it ends early only once it read the cap.
			if ( $out['at'] < count( $paths ) && count( $judged ) < $page ) {
				$this->assertGreaterThanOrEqual( $cap, $high, $why . ': ended early without reading the cap' );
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
			}
			$unnamed += $out['unnamed'];
			$at       = $out['at'];
		}
		// P4 the same answer however split: as known from the construction.
		$this->assertSame( array_keys( array_filter( $expect, static function ( $e ) { return 'counted' === $e; } ) ), $counted, $why );
		$this->assertSame( count( array_filter( $expect, static function ( $e ) { return 'unnamed' === $e; } ) ), $unnamed, $why );
	}
}
