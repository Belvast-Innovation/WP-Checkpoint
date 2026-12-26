<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\SwapCheckStep;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Which entries of the content directory the swap leaves where they are as drop-ins (SwapCheckStep::is_drop_in()):
 * each name of DROP_INS in any capitals, and no other name.
 */
final class DropInNamesTest extends TestCase {

	public function test_a_drop_in_is_one_in_any_capitals_and_nothing_else_is(): void {
		$this->assertContains( 'object-cache.php', SwapCheckStep::DROP_INS, 'the control: the list holds the names' );
		foreach ( SwapCheckStep::DROP_INS as $name ) {
			$this->assertTrue( SwapCheckStep::is_drop_in( $name ), $name );
			$this->assertTrue( SwapCheckStep::is_drop_in( strtoupper( $name ) ), strtoupper( $name ) );
			$this->assertTrue( SwapCheckStep::is_drop_in( ucfirst( $name ) ), ucfirst( $name ) );
			$this->assertFalse( SwapCheckStep::is_drop_in( $name . '.bak' ), $name . '.bak' );
			$this->assertFalse( SwapCheckStep::is_drop_in( 'my-' . $name ), 'my-' . $name );
		}
		$this->assertTrue( SwapCheckStep::is_drop_in( 'Object-Cache.php' ) );
		foreach ( array( '', 'languages', 'object-cache', 'object_cache.php', 'object-cache.php ', 'index.php' ) as $name ) {
			$this->assertFalse( SwapCheckStep::is_drop_in( $name ), '"' . $name . '"' );
		}
	}
}
