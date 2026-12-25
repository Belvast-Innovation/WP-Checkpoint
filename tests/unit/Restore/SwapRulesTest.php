<?php

namespace WPCheckpoint\Tests\Unit\Restore;

use WPCheckpoint\Restore\SwapPlan;
use WPCheckpoint\Restore\SwapRules;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The swap's rules on names alone: batches that never split an entry and move the live tables aside first, the
 * commit only when every entry is swapped, and a rollback from whatever was there that ends with the site's
 * tables where they were, whatever was cut where.
 */
final class SwapRulesTest extends TestCase {

	private static function table( int $seq, string $name, bool $had_live ): array {
		return array(
			'seq'      => $seq,
			'kind'     => SwapPlan::TABLE_OF,
			'live'     => 'wp_' . $name,
			'stage'    => 'wcptmpa1b2c3_7_beef_' . $name,
			'old'      => 'wcpolda1b2c3_7_beef_' . $name,
			'had_live' => $had_live,
		);
	}

	private static function move( int $seq, string $name ): array {
		return array(
			'seq'      => $seq,
			'kind'     => SwapPlan::MOVE,
			'live'     => 'wp_' . $name,
			'stage'    => '',
			'old'      => 'wcpolda1b2c3_7_beef_' . $name,
			'had_live' => true,
		);
	}

	public function test_the_batch_limit_is_half_the_packet_within_bounds(): void {
		$this->assertSame( 4096, SwapRules::limit( 1024 ) );
		$this->assertSame( 32768, SwapRules::limit( 65536 ) );
		$this->assertSame( 1048576, SwapRules::limit( 67108864 ) );
	}

	public function test_one_batch_moves_the_live_tables_aside_before_the_restored_ones_come_in(): void {
		$entries = array( self::table( 0, 'options', true ), self::table( 1, 'shop', false ), self::move( 2, 'old_plugin' ) );
		$batches = SwapRules::batches( $entries, 4096 );
		$this->assertCount( 1, $batches );
		$this->assertSame( array( 0, 1, 2 ), $batches[0]['seqs'] );
		$this->assertSame(
			'RENAME TABLE `wp_options` TO `wcpolda1b2c3_7_beef_options`, `wp_old_plugin` TO `wcpolda1b2c3_7_beef_old_plugin`, `wcptmpa1b2c3_7_beef_options` TO `wp_options`, `wcptmpa1b2c3_7_beef_shop` TO `wp_shop`',
			$batches[0]['sql']
		);
	}

	/**
	 * A batch holds at most MAX_ENTRIES entries however many bytes it may take: a network's tables go in several
	 * statements, every entry in one of them, in plan order.
	 */
	public function test_a_batch_holds_no_more_entries_than_the_most_whatever_the_bytes_allow(): void {
		$entries = array();
		for ( $i = 0; $i < 3 * SwapRules::MAX_ENTRIES + 7; $i++ ) {
			$entries[] = 0 === $i % 5 ? self::move( $i, 't' . $i ) : self::table( $i, 't' . $i, 1 === $i % 2 );
		}
		$whole = SwapRules::batches( $entries, SwapRules::MAX_BATCH, PHP_INT_MAX );
		$this->assertCount( 1, $whole, 'the control: by bytes alone they are one statement' );
		$batches = SwapRules::batches( $entries, SwapRules::MAX_BATCH );
		$this->assertSame( array( SwapRules::MAX_ENTRIES, SwapRules::MAX_ENTRIES, SwapRules::MAX_ENTRIES, 7 ), array_map( static function ( array $batch ): int {
			return count( $batch['seqs'] );
		}, $batches ) );
		$this->assertSame( range( 0, count( $entries ) - 1 ), array_merge( ...array_column( $batches, 'seqs' ) ) );
		$pairs = static function ( array $batches ): array {
			$out = array();
			foreach ( $batches as $batch ) {
				preg_match_all( '/`[^`]+` TO `[^`]+`/', $batch['sql'], $m );
				$out = array_merge( $out, $m[0] );
			}
			sort( $out );
			return $out;
		};
		$this->assertSame( $pairs( $whole ), $pairs( $batches ), 'the same renames, in more statements' );
		// The largest batch the count allows, of names as long as a name can be, is one the smallest packet share takes
		// in more statements and the largest in one: the count is reached, not only the bytes.
		$long = array();
		for ( $i = 0; $i < SwapRules::MAX_ENTRIES; $i++ ) {
			$name   = str_pad( 'wp_' . $i . '_', 64, 'x' );
			$long[] = array(
				'seq'      => $i,
				'kind'     => SwapPlan::TABLE_OF,
				'live'     => $name,
				'stage'    => 'wcptmp' . substr( $name, 6 ),
				'old'      => 'wcpold' . substr( $name, 6 ),
				'had_live' => true,
			);
		}
		$full = SwapRules::batches( $long, SwapRules::MAX_BATCH );
		$this->assertCount( 1, $full );
		$this->assertLessThan( SwapRules::MAX_BATCH, strlen( $full[0]['sql'] ) );
	}

	public function test_batches_stay_within_the_limit_and_never_split_an_entry(): void {
		$entries = array();
		for ( $i = 0; $i < 300; $i++ ) {
			$entries[] = 0 === $i % 3 ? self::move( $i, 't' . $i ) : self::table( $i, 'table_' . $i, 1 === $i % 2 );
		}
		$limit   = 1000;
		$batches = SwapRules::batches( $entries, $limit );
		$this->assertGreaterThan( 5, count( $batches ), 'the control: the limit made several batches' );
		$seen = array();
		foreach ( $batches as $batch ) {
			$this->assertLessThanOrEqual( $limit, strlen( $batch['sql'] ) );
			foreach ( $batch['seqs'] as $seq ) {
				$entry = $entries[ $seq ];
				// Every rename of the entry is in this batch's statement.
				if ( SwapPlan::MOVE === $entry['kind'] || $entry['had_live'] ) {
					$this->assertStringContainsString( '`' . $entry['live'] . '` TO `' . $entry['old'] . '`', $batch['sql'] );
				}
				if ( SwapPlan::TABLE_OF === $entry['kind'] ) {
					$this->assertStringContainsString( '`' . $entry['stage'] . '` TO `' . $entry['live'] . '`', $batch['sql'] );
				}
				$seen[] = $seq;
			}
		}
		$this->assertSame( range( 0, 299 ), $seen, 'every entry once, in plan order' );
	}

	public function test_the_swap_is_made_only_when_every_entry_is_swapped(): void {
		$entries = array( self::table( 0, 'options', true ), self::table( 1, 'shop', false ), self::move( 2, 'old_plugin' ) );
		$before  = self::there( array( 'wp_options', 'wcptmpa1b2c3_7_beef_options', 'wcptmpa1b2c3_7_beef_shop', 'wp_old_plugin' ) );
		$after   = self::there( array( 'wp_options', 'wcpolda1b2c3_7_beef_options', 'wp_shop', 'wcpolda1b2c3_7_beef_old_plugin' ) );
		foreach ( $entries as $entry ) {
			$this->assertSame( SwapRules::BEFORE, SwapRules::table_state( $entry, $before ) );
			$this->assertSame( SwapRules::AFTER, SwapRules::table_state( $entry, $after ) );
		}
		$this->assertFalse( SwapRules::committed( $entries, $before ) );
		$this->assertTrue( SwapRules::committed( $entries, $after ) );
		$part = $after;
		unset( $part['wcpolda1b2c3_7_beef_old_plugin'] );
		$part['wp_old_plugin'] = true;
		$this->assertFalse( SwapRules::committed( $entries, $part ), 'one entry not swapped' );
	}

	/**
	 * Every cut of a batched swap (any prefix of the batches done, the next one done or not, as a server that
	 * renames table by table may leave it) rolls back to the site's names with the rules alone, run in reverse
	 * plan order; and running the rules again changes nothing.
	 */
	public function test_every_cut_of_a_batched_swap_rolls_back_to_the_site_as_it_was(): void {
		mt_srand( 4242 );
		$cuts = 0;
		for ( $run = 0; $run < 300; $run++ ) {
			$entries = array();
			$count   = mt_rand( 1, 12 );
			for ( $i = 0; $i < $count; $i++ ) {
				$entries[] = 0 === mt_rand( 0, 3 ) ? self::move( $i, 'm' . $i ) : self::table( $i, 't' . $i, 0 !== mt_rand( 0, 2 ) );
			}
			$site = array();
			foreach ( $entries as $entry ) {
				if ( SwapPlan::TABLE_OF === $entry['kind'] ) {
					$site[ $entry['stage'] ] = true;
				}
				if ( $entry['had_live'] ) {
					$site[ $entry['live'] ] = true;
				}
			}
			$original = $site;
			// Apply the renames of the batches one by one and cut after a random number of single renames.
			$renames = array();
			foreach ( SwapRules::batches( $entries, mt_rand( 60, 400 ) ) as $batch ) {
				preg_match_all( '/`([^`]+)` TO `([^`]+)`/', $batch['sql'], $m, PREG_SET_ORDER );
				foreach ( $m as $pair ) {
					$renames[] = array( $pair[1], $pair[2] );
				}
			}
			$cut = mt_rand( 0, count( $renames ) );
			for ( $i = 0; $i < $cut; $i++ ) {
				$this->assertArrayHasKey( $renames[ $i ][0], $site );
				$this->assertArrayNotHasKey( $renames[ $i ][1], $site, 'a rename never lands on a name in use' );
				unset( $site[ $renames[ $i ][0] ] );
				$site[ $renames[ $i ][1] ] = true;
			}
			if ( count( $renames ) === $cut ) {
				$this->assertTrue( SwapRules::committed( $entries, $site ), 'all done: made' );
				continue;
			}
			++$cuts;
			$this->assertFalse( SwapRules::committed( $entries, $site ) );
			for ( $pass = 0; $pass < 2; $pass++ ) {
				foreach ( array_reverse( $entries ) as $entry ) {
					foreach ( SwapRules::table_back( $entry, $site, 'wcpstray_x_' . $entry['seq'] ) as $pair ) {
						$this->assertArrayHasKey( $pair[0], $site );
						$this->assertArrayNotHasKey( $pair[1], $site );
						unset( $site[ $pair[0] ] );
						$site[ $pair[1] ] = true;
					}
				}
				ksort( $site );
				ksort( $original );
				$this->assertSame( $original, $site, 'pass ' . $pass . ' of run ' . $run );
			}
		}
		$this->assertGreaterThan( 200, $cuts, 'the control: most runs were cut before the end' );
	}

	public function test_a_table_made_under_a_name_the_old_one_returns_to_is_moved_out_of_the_way(): void {
		$entry = self::table( 0, 'options', true );
		// Swapped, then rolled back halfway: the restored one went back to T, someone made a new wp_options.
		$there = self::there( array( 'wcptmpa1b2c3_7_beef_options', 'wcpolda1b2c3_7_beef_options', 'wp_options' ) );
		$this->assertSame( array( array( 'wp_options', 'stray' ), array( 'wcpolda1b2c3_7_beef_options', 'wp_options' ) ), SwapRules::table_back( $entry, $there, 'stray' ) );
		$move = self::move( 1, 'x' );
		$this->assertSame( array( array( 'wp_x', 'stray' ), array( 'wcpolda1b2c3_7_beef_x', 'wp_x' ) ), SwapRules::table_back( $move, self::there( array( 'wp_x', 'wcpolda1b2c3_7_beef_x' ) ), 'stray' ) );
		$this->assertSame( array(), SwapRules::table_back( $move, self::there( array( 'wp_x' ) ), 'stray' ), 'never moved: nothing' );
	}

	public function test_a_live_table_is_never_taken_for_the_restored_one_without_the_old_one_there(): void {
		$entry = self::table( 0, 'posts', true );
		// T gone before the swap (dropped by someone), nothing renamed: F is the site's own table.
		$this->assertSame( array(), SwapRules::table_back( $entry, self::there( array( 'wp_posts' ) ), 'stray' ) );
		// The control: swapped, the old one in O: the restored one goes back to T, the old one to F.
		$this->assertSame(
			array( array( 'wp_posts', 'wcptmpa1b2c3_7_beef_posts' ), array( 'wcpolda1b2c3_7_beef_posts', 'wp_posts' ) ),
			SwapRules::table_back( $entry, self::there( array( 'wp_posts', 'wcpolda1b2c3_7_beef_posts' ) ), 'stray' )
		);
	}

	public function test_the_table_in_place_is_the_sites_own_only_with_the_restored_copy_seen_next_to_it(): void {
		$entry = self::table( 0, 'options', true );
		$this->assertTrue( SwapRules::own_in_place( $entry, self::there( array( 'wp_options', 'wcptmpa1b2c3_7_beef_options' ) ) ), 'not swapped in, or put back' );
		$this->assertFalse( SwapRules::own_in_place( $entry, self::there( array( 'wp_options', 'wcpolda1b2c3_7_beef_options' ) ) ), 'swapped: the one in place is the backup\'s' );
		$this->assertFalse( SwapRules::own_in_place( $entry, self::there( array( 'wp_options' ) ) ), 'neither there: it may be either (table_back() leaves it alone)' );
		$this->assertSame( array(), SwapRules::table_back( $entry, self::there( array( 'wp_options' ) ), 'stray' ), 'the control: that is the state left alone' );
		$this->assertFalse( SwapRules::own_in_place( $entry, self::there( array( 'wcptmpa1b2c3_7_beef_options' ) ) ), 'nothing in place' );
		$move = self::move( 1, 'x' );
		$this->assertTrue( SwapRules::own_in_place( $move, self::there( array( 'wp_x' ) ) ), 'a live table never moved, or moved back' );
		$this->assertFalse( SwapRules::own_in_place( $move, self::there( array( 'wp_x', 'wcpolda1b2c3_7_beef_x' ) ) ), 'the live one is aside: what is in place is someone else\'s' );
		$this->assertFalse( SwapRules::own_in_place( $move, self::there( array( 'wcpolda1b2c3_7_beef_x' ) ) ) );
	}

	public function test_a_directory_unit_is_put_back_from_what_is_there(): void {
		$had = array(
			'live'     => '/s/uploads',
			'stage'    => '/s/root/uploads',
			'old'      => '/s/root/old/uploads',
			'had_live' => true,
		);
		$new = array( 'had_live' => false ) + $had;
		// Moved aside, staged copy not yet in: the old one comes back.
		$this->assertSame( array( array( '/s/root/old/uploads', '/s/uploads' ) ), SwapRules::dir_back( $had, false, true, true, 'X' ) );
		// Both done: the staged copy goes back to S, the old one to L.
		$this->assertSame( array( array( '/s/uploads', '/s/root/uploads' ), array( '/s/root/old/uploads', '/s/uploads' ) ), SwapRules::dir_back( $had, true, false, true, 'X' ) );
		// Someone made L again while S is still there: L goes out of the way.
		$this->assertSame( array( array( '/s/uploads', 'X' ), array( '/s/root/old/uploads', '/s/uploads' ) ), SwapRules::dir_back( $had, true, true, true, 'X' ) );
		// Not begun: nothing.
		$this->assertSame( array(), SwapRules::dir_back( $had, true, true, false, 'X' ) );
		// No live one: the staged copy goes back; not begun or already back, nothing.
		$this->assertSame( array( array( '/s/uploads', '/s/root/uploads' ) ), SwapRules::dir_back( $new, true, false, false, 'X' ) );
		$this->assertSame( array(), SwapRules::dir_back( $new, false, true, false, 'X' ) );
		$this->assertSame( array(), SwapRules::dir_back( $new, true, true, false, 'X' ), 'L someone else\'s and S still staged: left alone' );
	}

	public function test_only_entries_of_the_shape_the_check_writes_for_this_job_are_taken(): void {
		$token = 'a1b2c3d4e5f6';
		$root  = '/srv/site/wp-content/wp-checkpoint-stage-' . $token . '-7-' . str_repeat( 'ab', 16 );
		$dir   = array(
			'kind'  => SwapPlan::DIR,
			'live'  => '/srv/site/wp-content/uploads',
			'stage' => $root . '/uploads',
			'old'   => $root . '/old/uploads',
		);
		$other = array(
			'live'  => '/srv/site/wp-content/languages',
			'stage' => $root . '/other-content/languages',
			'old'   => $root . '/old/other-content/languages',
		) + $dir;
		$this->assertSame( '', SwapRules::invalid( $dir, $token, 7 ), 'the control: a group' );
		$this->assertSame( '', SwapRules::invalid( $other, $token, 7 ), 'the control: an entry of other content' );
		$bad = array(
			'another job\'s root'      => array( 'stage' => str_replace( '-7-', '-8-', $root ) . '/uploads' ),
			'another token\'s root'    => array( 'stage' => str_replace( $token, 'ffffffffffff', $root ) . '/uploads' ),
			'no root at all'           => array( 'stage' => '/srv/site/wp-content/elsewhere/uploads' ),
			'old outside old/'         => array( 'old' => $root . '/uploads-old' ),
			'old in another root'      => array( 'old' => str_replace( '-7-', '-8-', $root ) . '/old/uploads' ),
			'live elsewhere'           => array( 'live' => '/srv/site/wp-content/mu-plugins/x.php' ),
			'a .. segment'             => array( 'live' => '/srv/site/wp-content/../wp-content/uploads' ),
			'a relative path'          => array( 'live' => 'wp-content/uploads' ),
		);
		foreach ( $bad as $what => $change ) {
			$this->assertNotSame( '', SwapRules::invalid( $change + $dir, $token, 7 ), $what );
		}
		$table = self::table( 0, 'posts', true );
		$move  = self::move( 1, 'gone' );
		foreach ( array( $table, $move ) as $entry ) {
			$entry['stage'] = '' === $entry['stage'] ? '' : 'wcptmpa1b2c3_7_beef_' . substr( $entry['live'], 3 );
			$this->assertSame( '', SwapRules::invalid( $entry, $token, 7 ), 'the control: ' . $entry['kind'] );
		}
		$bad = array(
			'old of another job'       => array( 'old' => 'wcpolda1b2c3_8_beef_posts' ),
			'old not of the grammar'   => array( 'old' => 'wp_posts_old' ),
			'temporary of another job' => array( 'stage' => 'wcptmpa1b2c3_8_beef_posts' ),
			'temporary not a table'    => array( 'stage' => 'wp_users' ),
			'live is the plugin\'s'    => array( 'live' => 'wp_wpcheckpoint_jobs' ),
			'an unknown kind'          => array( 'kind' => 'drop' ),
		);
		foreach ( $bad as $what => $change ) {
			$this->assertNotSame( '', SwapRules::invalid( $change + $table, $token, 7 ), $what );
		}
	}

	public function test_the_site_entry_is_a_resolved_directory_and_a_table_prefix(): void {
		$site = array(
			'kind'  => SwapPlan::SITE,
			'live'  => '/srv/site/releases/7',
			'stage' => 'wp_',
			'old'   => '',
		);
		$this->assertSame( '', SwapRules::invalid( $site, 'a1b2c3d4e5f6', 7 ), 'the control' );
		$this->assertSame( '', SwapRules::invalid( array( 'stage' => '' ) + $site, 'a1b2c3d4e5f6', 7 ), 'a site without a table prefix' );
		$bad = array(
			'a relative directory'   => array( 'live' => 'srv/site' ),
			'no directory'           => array( 'live' => '' ),
			'a .. segment'           => array( 'live' => '/srv/site/../other' ),
			'a prefix of other bytes' => array( 'stage' => 'wp-' ),
			'an old column'          => array( 'old' => '/srv/old' ),
		);
		foreach ( $bad as $what => $change ) {
			$this->assertNotSame( '', SwapRules::invalid( $change + $site, 'a1b2c3d4e5f6', 7 ), $what );
		}
	}

	private static function there( array $names ): array {
		return array_fill_keys( $names, true );
	}
}
