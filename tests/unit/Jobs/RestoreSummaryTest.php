<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Files\NotHeldKinds;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\JobPresenter;
use WPCheckpoint\Jobs\RestoreFilesPreflightStep;
use WPCheckpoint\Jobs\RestoreJob;
use WPCheckpoint\Jobs\RestoreSummary;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * A restore's summary is said from the facts it recorded (RestoreSummary), each time it is shown: whole where a job
 * is shown on its own, its first line and where to see the rest in a list, and only for a completed restore whose
 * message is still the headline its swap recorded; anything else is shown as stored.
 */
final class RestoreSummaryTest extends TestCase {

	/**
	 * A completed restore whose swap recorded the summary, with these facts.
	 *
	 * @param array<string, mixed> $facts Recorded facts.
	 * @return Job
	 */
	private static function restore( array $facts ): Job {
		$job                   = new Job();
		$job->id               = 42;
		$job->type             = RestoreJob::ID;
		$job->status           = Job::COMPLETED;
		$job->progress_message = RestoreSummary::headline();
		$job->options          = array( 'recorded' => array_merge( array( RestoreSummary::RECORD => RestoreSummary::headline() ), $facts ) );
		return $job;
	}

	public function test_the_summary_is_the_headline_then_one_line_for_each_fact_recorded(): void {
		$this->assertSame( RestoreSummary::headline(), RestoreSummary::text( array() ), 'nothing recorded: the headline alone' );
		$text  = RestoreSummary::text(
			array(
				'collations_mapped'                          => 2,
				RestoreFilesPreflightStep::RECORD_KEPT       => 'uploads,nonsense',
				RestoreFilesPreflightStep::RECORD_EMPTIED    => 'themes,plugins',
				RestoreFilesPreflightStep::RECORD_SKIPPED    => 1,
				RestoreFilesPreflightStep::RECORD_OTHER      => 1,
				RestoreFilesPreflightStep::RECORD_NOT_HELD   => 3,
				RestoreFilesPreflightStep::RECORD_NOT_HELD_UNNAMED => 1,
			)
		);
		$lines = explode( "\n", $text );
		$this->assertSame( RestoreSummary::headline(), $lines[0] );
		$this->assertCount( 9, $lines, $text );
		$this->assertStringContainsString( '2 collations', $lines[1] );
		$this->assertStringContainsString( 'as you chose: uploads (', $lines[2], 'only the fixed names of the groups' );
		$this->assertStringContainsString( 'had them empty: themes (', $lines[3] );
		$this->assertStringStartsWith( 'The plugins directory holds WP Checkpoint only', $lines[4] );
		$this->assertStringStartsWith( '1 path of the backup was not restored', $lines[5] );
		$this->assertStringStartsWith( 'In the content directory itself', $lines[6] );
		$this->assertStringStartsWith( '2 files and directories are missing after the restore (this site had them when the restore looked, or they could not be shown to be gone)', $lines[7] );
		$this->assertStringContainsString( 'the job log lists them one by one.', $lines[7] );
		$this->assertStringStartsWith( '1 more of a kind a backup does not hold', $lines[8], 'the ones only counted, on a line of their own' );
	}

	/**
	 * The ones the backup names and the ones it only counts, each said by its own count.
	 *
	 * @return array<string, array{int, int, string[], string[]}>
	 */
	public static function let_go_cases(): array {
		return array(
			'one named'                  => array( 1, 0, array( '1 file or directory is missing after the restore (this site had it when the restore looked, or it could not be shown to be gone)', 'the job log lists it.' ), array( 'may be missing' ) ),
			'two named'                  => array( 2, 0, array( '2 files and directories are missing after the restore (this site had them', 'the job log lists them one by one.' ), array( 'may be missing' ) ),
			'one counted only'           => array( 1, 1, array( '1 file or directory of a kind a backup does not hold', 'may be missing after the restore', 'whether this site had it cannot be told', 'the job log cannot list it.', 'go on without it.' ), array( 'is missing after the restore (', 'lists it.' ) ),
			'three counted only'         => array( 3, 3, array( '3 files and directories of a kind', 'whether this site had them cannot be told', 'cannot list them.' ), array( 'are missing after the restore (' ) ),
			'two named and one counted'  => array( 3, 1, array( '2 files and directories are missing after the restore (this site had them', 'one by one.', '1 more of a kind a backup does not hold', 'may be missing too', 'had it cannot be told' ), array( '3 files' ) ),
			'one named and two counted'  => array( 3, 2, array( '1 file or directory is missing after the restore (this site had it', 'the job log lists it.', '2 more of a kind', 'had them cannot be told' ), array( '3 files', 'lists them' ) ),
			'more counted than in total' => array( 2, 5, array( '2 files and directories of a kind' ), array( 'are missing after the restore (', 'more of a kind' ) ),
		);
	}

	/**
	 * @dataProvider let_go_cases
	 *
	 * @param int      $let_go  RECORD_NOT_HELD.
	 * @param int      $unnamed RECORD_NOT_HELD_UNNAMED.
	 * @param string[] $says    What the summary says.
	 * @param string[] $not     What it does not say.
	 */
	public function test_what_was_let_go_is_said_apart_for_the_ones_named_and_the_ones_only_counted( int $let_go, int $unnamed, array $says, array $not ): void {
		$text = RestoreSummary::text(
			array(
				RestoreFilesPreflightStep::RECORD_NOT_HELD         => $let_go,
				RestoreFilesPreflightStep::RECORD_NOT_HELD_UNNAMED => $unnamed,
			)
		);
		foreach ( $says as $part ) {
			$this->assertStringContainsString( $part, $text );
		}
		foreach ( $not as $part ) {
			$this->assertStringNotContainsString( $part, $text );
		}
		$this->assertStringContainsString( '(' . NotHeldKinds::text() . ')', $text, 'the kinds as everywhere else' );
		$this->assertStringNotContainsString( 'without naming', $text );
	}

	public function test_a_job_shows_the_summary_only_while_it_is_a_completed_restore_whose_message_is_the_recorded_headline(): void {
		$facts = array( RestoreFilesPreflightStep::RECORD_NOT_HELD => 2 );
		$this->assertSame( RestoreSummary::text( self::restore( $facts )->options['recorded'] ), RestoreSummary::for_job( self::restore( $facts ) ) );
		$this->assertSame( RestoreSummary::for_job( self::restore( $facts ) ), JobPresenter::message( self::restore( $facts ) ), 'the presenter\'s message is it' );

		$other = self::restore( $facts );
		$other->progress_message = 'The undo was cancelled before it changed the site: the restored site stays.';
		$this->assertNull( RestoreSummary::for_job( $other ), 'a message written since' );
		$this->assertSame( $other->progress_message, JobPresenter::message( $other ) );

		$old = self::restore( array() );
		$old->progress_message = 'The restored site is in place 2 files and directories this site had are missing after';
		unset( $old->options['recorded'][ RestoreSummary::RECORD ] );
		$this->assertNull( RestoreSummary::for_job( $old ), 'a job from before the record: as stored' );
		$this->assertSame( $old->progress_message, JobPresenter::message( $old ) );

		$undone         = self::restore( $facts );
		$undone->status = Job::UNDONE;
		$this->assertNull( RestoreSummary::for_job( $undone ) );
		$other       = self::restore( $facts );
		$other->type = 'restore_swap_test';
		$this->assertNotNull( RestoreSummary::for_job( $other ), 'the record says it, not the type\'s id (the tests\' restores have types of their own)' );
		$export          = self::restore( $facts );
		$export->type    = 'export';
		$export->options = array( 'recorded' => array( 'collations_mapped' => 2 ) );
		$this->assertNull( RestoreSummary::for_job( $export ), 'no record of a summary' );
		$unread          = self::restore( $facts );
		$unread->options = array();
		$this->assertNull( RestoreSummary::for_job( $unread ), 'options that could not be read' );
	}

	public function test_a_list_shows_the_first_line_and_where_to_see_the_rest(): void {
		$job    = self::restore( array( RestoreFilesPreflightStep::RECORD_NOT_HELD => 2 ) );
		$listed = JobPresenter::message( $job, true );
		$this->assertSame( RestoreSummary::headline() . ' (wp wpcheckpoint job status 42 shows the full summary)', $listed );
		$this->assertStringNotContainsString( "\n", $listed );
		$bare = self::restore( array() );
		$this->assertSame( RestoreSummary::headline(), JobPresenter::message( $bare, true ), 'nothing more to see: no pointer' );
		$other                   = self::restore( array() );
		$other->progress_message = 'Something else';
		$this->assertSame( 'Something else', JobPresenter::message( $other, true ) );
	}
}
