<?php

namespace WPCheckpoint\Tests\Unit\Cli;

use WPCheckpoint\Cli\ExportCommand;
use WPCheckpoint\Jobs\ExportOptions;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class ExportCommandOptionsTest extends TestCase {

	public function test_no_flags_leave_every_default_and_ask(): void {
		$this->assertSame( array(), ExportCommand::options( array() ) );
		$this->assertSame( ExportOptions::normalize( array() ), ExportOptions::normalize( ExportCommand::options( array() ) ) );
	}

	public function test_flags_map_to_options(): void {
		$options = ExportCommand::options(
			array(
				'database-only' => true,
				'exclude'       => 'cache/*, *.log,,',
				'exclude-table' => 'wp_big',
				'include-table' => ' wp_old_extra ,wp_old_more',
				'yes'           => true,
			)
		);
		$this->assertSame(
			array(
				'contents'       => array( 'files' => array() ),
				'exclusions'     => array( 'cache/*', '*.log' ),
				'exclude_tables' => array( 'wp_big' ),
				'include_tables' => array( 'wp_old_extra', 'wp_old_more' ),
				'policy'         => ExportOptions::UNATTENDED,
			),
			$options
		);
		$this->assertSame( array( 'wp_old_extra', 'wp_old_more' ), ExportOptions::normalize( $options )['include_tables'] );
		$this->assertSame( array( 'contents' => array( 'database' => false ) ), ExportCommand::options( array( 'files-only' => true ) ) );
	}

	public function test_the_flag_for_entries_at_a_group_path_decides_that_question_alone_with_or_without_yes(): void {
		$this->assertSame( 'fail', ExportOptions::normalize( ExportCommand::options( array( 'yes' => true ) ) )['policy']['group_paths'], 'the control: a run nobody attends stops at one' );
		$this->assertSame(
			array_merge( ExportOptions::UNATTENDED, array( 'group_paths' => 'continue' ) ),
			ExportOptions::normalize( ExportCommand::options( array( 'yes' => true, 'skip-at-group-paths' => true ) ) )['policy']
		);
		$this->assertSame(
			array(
				'unreadable'   => 'ask',
				'oversize'     => 'ask',
				'large_dirs'   => 'ask',
				'group_paths'  => 'continue',
				'unread_roots' => 'ask',
			),
			ExportOptions::normalize( ExportCommand::options( array( 'skip-at-group-paths' => true ) ) )['policy'],
			'the other questions are still asked'
		);
	}

	public function test_a_content_group_is_left_out_by_name_and_a_run_nobody_attends_stops_at_one_it_cannot_read(): void {
		$this->assertSame( 'fail', ExportOptions::normalize( ExportCommand::options( array( 'yes' => true ) ) )['policy']['unread_roots'] );
		$this->assertSame( 'ask', ExportOptions::normalize( ExportCommand::options( array() ) )['policy']['unread_roots'], 'the control: asked when attended' );

		$options = ExportOptions::normalize( ExportCommand::options( array( 'exclude-group' => ' plugins, themes ,' ) ) );
		$this->assertSame( array( 'uploads', 'mu-plugins', 'other-content' ), $options['contents']['files'] );
		$this->assertTrue( $options['contents']['database'], 'the database is still backed up' );
		$options = ExportOptions::normalize( ExportCommand::options( array( 'exclude-group' => 'uploads', 'files-only' => true ) ) );
		$this->assertSame( array( 'plugins', 'themes', 'mu-plugins', 'other-content' ), $options['contents']['files'] );
		$this->assertFalse( $options['contents']['database'] );

		foreach ( array(
			'not a group'     => array( array( 'exclude-group' => 'plugins,cache' ), '--exclude-group takes content groups: plugins, themes, uploads, mu-plugins, other-content.' ),
			'none named'      => array( array( 'exclude-group' => ' , ' ), '--exclude-group takes content groups' ),
			'no files at all' => array( array( 'exclude-group' => 'plugins', 'database-only' => true ), '--database-only has none' ),
		) as $label => $case ) {
			try {
				ExportCommand::options( $case[0] );
				$this->fail( $label );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertStringContainsString( $case[1], $e->getMessage(), $label );
			}
		}
		try {
			ExportOptions::normalize( ExportCommand::options( array( 'exclude-group' => implode( ',', \WPCheckpoint\Files\ScanRoots::GROUPS ), 'files-only' => true ) ) );
			$this->fail( 'every group left out of a backup of the files only' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertStringContainsString( 'Nothing to back up', $e->getMessage() );
		}
	}

	public function test_database_only_and_files_only_together_are_refused(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Choose either --database-only or --files-only, not both.' );
		ExportCommand::options( array( 'database-only' => true, 'files-only' => true ) );
	}
}
