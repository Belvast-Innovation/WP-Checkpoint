<?php

namespace WPCheckpoint\Tests\Unit\Restore;

use WPCheckpoint\Restore\HeldCron;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Whether WordPress may find an event due in what it reads, the only time the hold is judged (HeldCron::ready()): a time
 * at or before now, or a key that is not a time; nothing for an empty array or one of times still to come.
 */
final class HeldCronTest extends TestCase {

	public function test_an_event_is_due_at_or_before_now_and_not_after(): void {
		$now = 1800000000.5;
		$this->assertFalse( HeldCron::due( null, $now ), 'what WordPress reads when there is no cron option' );
		$this->assertFalse( HeldCron::due( array(), $now ) );
		$this->assertFalse( HeldCron::due( array( 1800000001 => array( 'a' => array() ) ), $now ), 'still to come' );
		$this->assertTrue( HeldCron::due( array( 1800000000 => array( 'a' => array() ) ), $now ), 'before now' );
		$this->assertTrue( HeldCron::due( array( '1800000000.5' => array( 'a' => array() ) ), $now ), 'at now' );
		$this->assertTrue( HeldCron::due( array( 1900000000 => array(), 1700000000 => array() ), $now ), 'one due among them, not first' );
	}

	public function test_what_is_not_a_time_is_taken_as_due(): void {
		$now = 1800000000.0;
		$this->assertTrue( HeldCron::due( array( 'later' => array( 'a' => array() ) ), $now ), 'a key WordPress compares as it is' );
		$this->assertTrue( HeldCron::due( 'not an array', $now ), 'what another filter gave in place of the array' );
	}
}
