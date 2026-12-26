<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\RestoreFilesPreflightStep;
use WPCheckpoint\Jobs\SwapCheckStep;
use WPCheckpoint\Restore\StagingLayout;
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

	public function test_the_files_preflight_counts_no_drop_in_as_missing_in_any_capitals(): void {
		$layout = new StagingLayout(
			array(
				'plugins'       => '/site/wp-content/plugins',
				'themes'        => '/site/wp-content/themes',
				'uploads'       => '/site/wp-content/uploads',
				'mu-plugins'    => '/site/wp-content/mu-plugins',
				'other-content' => '/site/wp-content',
			),
			'a1b2c3d4e5f6',
			7,
			str_repeat( 'a', 32 )
		);
		$this->assertSame( StagingLayout::GROUPS, array( 'plugins', 'themes', 'uploads', 'mu-plugins', 'other-content' ), 'the control: every group has its directory above' );
		$where = new \ReflectionMethod( RestoreFilesPreflightStep::class, 'missing_group' );
		$where->setAccessible( true );
		$staging = array(
			'staged' => array( StagingLayout::OTHER ),
			'kept'   => array(),
		);
		$tops    = array(
			'notes.txt'        => true,
			'object-cache.php' => true,
			'Object-Cache.php' => true,
			'DB.PHP'           => true,
		);
		$this->assertSame(
			array(
				'group' => StagingLayout::OTHER,
				'live'  => '/site/wp-content/notes.txt',
			),
			$where->invoke( null, $layout, $staging, $tops, 'wp-content/notes.txt' ),
			'the control: an entry the backup restores is where a path can go missing'
		);
		foreach ( array( 'object-cache.php', 'Object-Cache.php', 'DB.PHP' ) as $name ) {
			$this->assertNull( $where->invoke( null, $layout, $staging, $tops, 'wp-content/' . $name ), $name );
		}
	}
}
