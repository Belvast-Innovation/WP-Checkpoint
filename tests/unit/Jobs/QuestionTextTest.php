<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\QuestionText;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Question texts come from a work file: a damaged one gives the generic
 * line, never a PHP error.
 */
final class QuestionTextTest extends TestCase {

	public function test_findings_of_the_wrong_shape_give_the_generic_line(): void {
		$findings = array(
			'heavy'      => array( array( 'bytes' => 5 ), array( 'p' => array( 'x' ), 'bytes' => 5 ) ),
			'oversize'   => array( array( 'table' => 'wp_posts' ), array( 'limit' => 3, 'count' => 1 ) ),
			'unreadable' => array( 'listed' => array( array( 'a' ), 'b.txt' ) ),
		);
		$this->assertSame( 'A decision is needed (large_dir).', QuestionText::describe( 'large_dir_0', array( 'kind' => 'large_dir' ), $findings ) );
		$this->assertSame( 'A decision is needed (large_dir).', QuestionText::describe( 'large_dir_1', array( 'kind' => 'large_dir' ), $findings ) );
		$this->assertSame( 'A decision is needed (oversize).', QuestionText::describe( 'oversize_0', array( 'kind' => 'oversize' ), $findings ) );
		$this->assertSame( 'A decision is needed (oversize).', QuestionText::describe( 'oversize_1', array( 'kind' => 'oversize' ), $findings ) );
		$this->assertSame( '2 files or directories cannot be read and would not be in the backup (a directory with all it holds): for example b.txt. Continue without them (the backup is then marked incomplete and names them), or stop?', QuestionText::describe( 'unreadable', array( 'count' => 2 ), $findings ) );
	}

	public function test_well_formed_findings_are_described(): void {
		$findings = array(
			'heavy'    => array( array( 'p' => 'wp-content/node_modules', 'bytes' => 300 * 1048576 ) ),
			'oversize' => array( array( 'table' => 'wp_posts', 'count' => null, 'limit' => 1024 ) ),
		);
		$this->assertStringStartsWith( 'Directory wp-content/node_modules holds 300 MB', QuestionText::describe( 'large_dir_0', array(), $findings ) );
		$this->assertStringStartsWith( 'Table wp_posts may have rows larger than the single-row limit of 1024 bytes.', QuestionText::describe( 'oversize_0', array(), $findings ) );
	}

	public function test_an_entry_at_a_group_path_is_described_as_what_it_is(): void {
		$findings = array(
			'group_paths' => array(
				'count'  => 1,
				'listed' => array( 'wp-content/uploads' ),
			),
		);
		$this->assertSame(
			'One entry of the content directory has the name of a content group whose directory is in another place on this site (wp-content/uploads). A backup keeps that path for the group\'s files, so the entry and everything in it would not be in the backup. Continue without, or stop?',
			QuestionText::describe( 'group_paths', array( 'count' => 1 ), $findings )
		);
		$two = QuestionText::describe( 'group_paths', array( 'count' => 2 ), array( 'group_paths' => array( 'listed' => array( 'wp-content/uploads', 'wp-content/themes' ) ) ) );
		$this->assertStringStartsWith( '2 entries of the content directory have the names of content groups whose directories are in another place on this site (wp-content/uploads, wp-content/themes).', $two );
		$this->assertStringNotContainsString( 'cannot be read', $two );
		// Findings gone or of another shape: the sentence without the names.
		$this->assertStringStartsWith( 'One entry of the content directory has the name of a content group whose directory is in another place on this site. A backup', QuestionText::describe( 'group_paths', array( 'count' => 1 ), array( 'group_paths' => 'x' ) ) );
	}

	/**
	 * A group held out because its directory kept changing is among the entries not read (its prefix, once): said as
	 * what it is, and not counted or named as an entry that cannot be read. (A review finding.)
	 */
	public function test_a_group_held_out_is_said_as_such_and_not_as_an_entry_that_cannot_be_read(): void {
		$cause = 'The directory of the uploads content group kept changing while the backup listed the files (it was moved, replaced or pointed elsewhere again and again), so the backup would hold none of its files.';
		$alone = array(
			'unreadable' => array(
				'count'  => 1,
				'listed' => array( 'wp-content/uploads' ),
			),
			'changing'   => array( 'uploads' ),
		);
		$this->assertSame( $cause . ' Continue without it (the backup is then marked incomplete and says why), or stop?', QuestionText::describe( 'unreadable', array( 'count' => 1 ), $alone ) );
		$more = array(
			'unreadable' => array(
				'count'  => 3,
				'listed' => array( 'wp-content/plugins/x', 'wp-content/uploads', 'wp-content/y' ),
			),
			'changing'   => array( 'uploads' ),
		);
		$this->assertSame( $cause . ' Besides, 2 other files or directories cannot be read and would not be in the backup (a directory with all it holds): for example wp-content/plugins/x, wp-content/y. Continue without all of them (the backup is then marked incomplete and names them), or stop?', QuestionText::describe( 'unreadable', array( 'count' => 3 ), $more ) );
	}

	/**
	 * Every group held out: the backup would hold the database alone, or, where the database is not backed up, nothing.
	 * (A review finding: "only the database" was said of a backup of files alone.)
	 */
	public function test_every_group_held_out_says_what_the_backup_would_then_hold(): void {
		$findings = array(
			'unreadable'    => array(
				'count'  => 1,
				'listed' => array( 'wp-content/uploads' ),
			),
			'changing'      => array( 'uploads' ),
			'all_held'      => true,
			'with_database' => true,
		);
		$this->assertStringStartsWith( 'None of the file groups would be in this backup, only the database: the directory of the uploads', QuestionText::describe( 'unreadable', array( 'count' => 1 ), $findings ) );
		$this->assertStringEndsWith( 'Continue with a backup of the database alone (it is then marked incomplete and says why), or stop?', QuestionText::describe( 'unreadable', array( 'count' => 1 ), $findings ) );
		$findings['with_database'] = false;
		$files = QuestionText::describe( 'unreadable', array( 'count' => 1 ), $findings );
		$this->assertStringStartsWith( 'None of the file groups would be in this backup, and it holds no database: it would hold nothing. The directory of the uploads', $files );
		$this->assertStringNotContainsString( 'database alone', $files );
		$this->assertStringEndsWith( 'Continue anyway (the backup is then marked incomplete and says why), or stop?', $files );
	}
}
