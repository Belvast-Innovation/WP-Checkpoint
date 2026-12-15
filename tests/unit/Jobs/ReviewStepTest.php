<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\Budget;
use WPCheckpoint\Jobs\ExportOptions;
use WPCheckpoint\Jobs\ExportPlan;
use WPCheckpoint\Jobs\FileScanStep;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\JobContext;
use WPCheckpoint\Jobs\ReviewStep;
use WPCheckpoint\Jobs\StepResult;
use WPCheckpoint\Jobs\Stopped;
use WPCheckpoint\Support\Logger;
use WPCheckpoint\Support\Redactor;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The review over fixture files: what it asks, what a policy decides,
 * and that running it twice from the same inputs writes the same file.
 */
final class ReviewStepTest extends TestCase {

	/** @var string */
	private $root;

	/** @var string */
	private $work;

	protected function set_up(): void {
		parent::set_up();
		$this->root = sys_get_temp_dir() . '/wpcheckpoint-review-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->root . '/tmp', 0700, true );
		$this->work = $this->root . '/tmp/job-5';
		mkdir( $this->work, 0700 );
	}

	protected function tear_down(): void {
		exec( 'rm -rf ' . escapeshellarg( $this->root ) );
	}

	/**
	 * @param array<string, mixed> $options Job options.
	 */
	private function context( array $options ): JobContext {
		$job               = new Job();
		$job->id           = 5;
		$job->storage_path = $this->root;
		$job->options      = $options;
		return new JobContext(
			$job,
			array(),
			new Budget( 10, 33554432, false ),
			new Logger( $this->root . '/job.log', \WPCheckpoint\Support\TextMask::redact_only( new Redactor() ) ),
			static function (): float {
				return microtime( true );
			},
			static function (): int {
				return memory_get_usage( true );
			},
			microtime( true ),
			-1,
			static function (): void {}
		);
	}

	private function inputs( array $oversize = array(), array $scan_lists = array(), array $scan_counts = array(), int $int_size = 8, array $limits = array(
		'max_file_bytes' => 261469110272,
		'max_file_limit' => 'index',
	) ): void {
		ExportPlan::write(
			$this->work,
			ExportPlan::PREFLIGHT,
			array(
				'checks'   => array(
					'int_size'        => $int_size,
					'max_entry_bytes' => 8 === $int_size ? 4398046511104 : 2147483647,
				),
				'findings' => array( 'oversize' => $oversize ),
				'warnings' => array(),
			)
		);
		$lists = array_merge(
			array(
				'unreadable'  => array(),
				'too_large'   => array(),
				'over_volume' => array(),
				'heavy'       => array(),
			),
			$scan_lists
		);
		file_put_contents(
			$this->work . '/' . FileScanStep::SUMMARY,
			json_encode(
				array(
					'counts' => array_merge(
						array(
							'unreadable'  => count( $lists['unreadable'] ),
							'too_large'   => count( $lists['too_large'] ),
							'over_volume' => 0,
							'heavy'       => count( $lists['heavy'] ),
						),
						$scan_counts
					),
					'lists'  => $lists,
					'limits' => $limits,
				)
			)
		);
	}

	private function review(): string {
		return (string) file_get_contents( $this->work . '/' . ExportPlan::REVIEW );
	}

	public function test_nothing_to_decide_finishes_with_empty_decisions(): void {
		$this->inputs();
		$result = ( new ReviewStep() )->run( $this->context( array() ) );
		$this->assertSame( StepResult::DONE, $result->kind );
		$review = json_decode( $this->review(), true );
		$this->assertSame(
			array(
				'exclude_tables'   => array(),
				'exclude_oversize' => array(),
				'exclude_paths'    => array(),
				'notes'            => array(),
			),
			$review['decisions']
		);
		$this->assertFalse( $review['asked'] );
	}

	public function test_the_review_stops_when_the_whole_backup_would_not_fit(): void {
		$this->inputs(
			array(),
			array(),
			array(
				'files' => 100,
				'bytes' => 50 * 1048576,
			)
		);
		$preflight                       = ExportPlan::read( $this->work, ExportPlan::PREFLIGHT );
		$preflight['checks']['db_bytes'] = 20 * 1048576;
		ExportPlan::write( $this->work, ExportPlan::PREFLIGHT, $preflight );
		// 50 MB of files, the database estimated at 30 MB (1.5 x 20 MB), written twice before the export.
		$needed = ExportPlan::required_bytes( 50 * 1048576, 100, 30 * 1048576, false );
		try {
			( new ReviewStep(
				static function () use ( $needed ): float {
					return $needed - 1;
				}
			) )->run( $this->context( array() ) );
			$this->fail( 'one byte short must stop the backup' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'Not enough free disk space for this backup: ', $e->getMessage() );
			$this->assertStringContainsString( sprintf( 'about %d MB needed', (int) ceil( $needed / 1048576 ) ), $e->getMessage() );
			$this->assertStringContainsString( '(50 MB of files, about 30 MB of database)', $e->getMessage() );
			$this->assertStringContainsString( 'Failed backup jobs keep their work files for 7 days so that they can be retried; they take space too until then.', $e->getMessage() );
			$this->assertFalse( is_file( $this->work . '/' . ExportPlan::REVIEW ), 'nothing decided: a retry after freeing space reviews again' );
		}
		$this->assertSame(
			StepResult::DONE,
			( new ReviewStep(
				static function () use ( $needed ): float {
					return $needed;
				}
			) )->run( $this->context( array() ) )->kind
		);
		$this->assertSame(
			StepResult::DONE,
			( new ReviewStep(
				static function () {
					return false; // Unknown: the packer checks before every volume.
				}
			) )->run( $this->context( array() ) )->kind
		);
	}

	public function test_files_larger_than_a_volume_are_a_note_with_the_size_the_scan_used(): void {
		$this->inputs(
			array(),
			array( 'over_volume' => array( 'wp-content/uploads/video one.mp4', 'wp-content/uploads/b.iso', 'wp-content/uploads/c.bin', 'wp-content/uploads/d.bin' ) ),
			array( 'over_volume' => 4 ),
			8,
			array( 'max_file_bytes' => 261469110272, 'max_file_limit' => 'index', 'volume_bytes' => 1073741824 )
		);
		$result = ( new ReviewStep() )->run( $this->context( array() ) );
		$this->assertSame( StepResult::DONE, $result->kind, 'nothing to decide' );
		$this->assertSame(
			array( '4 files are larger than the volume size of 1024 MB (for example wp-content/uploads/video one.mp4, wp-content/uploads/b.iso, wp-content/uploads/c.bin). A volume never splits a file, so each of them is written into a volume at least that large; check that wherever the backup is stored or sent accepts files of that size.' ),
			json_decode( $this->review(), true )['decisions']['notes']
		);
	}

	public function test_another_installation_is_a_note_not_a_question(): void {
		$this->inputs();
		$preflight                        = ExportPlan::read( $this->work, ExportPlan::PREFLIGHT );
		$preflight['findings']['foreign'] = array(
			array(
				'prefix'      => 'wp_old_',
				'count'       => 12,
				'listed'      => array( 'wp_old_commentmeta', 'wp_old_comments', 'wp_old_links', 'wp_old_options' ),
				'kept'        => 2,
				'kept_listed' => array( 'wp_old_yoast', 'wp_old_zz' ),
			),
			array(
				'prefix'      => 'wp_n_',
				'count'       => 0,
				'listed'      => array(),
				'kept'        => 1,
				'kept_listed' => array( 'wp_n_x' ),
			), // Its core was named back.
		);
		ExportPlan::write( $this->work, ExportPlan::PREFLIGHT, $preflight );
		$result = ( new ReviewStep() )->run( $this->context( array() ) );
		$this->assertSame( StepResult::DONE, $result->kind, 'left out by rule: nothing to ask, even without a policy' );
		$review = json_decode( $this->review(), true );
		$this->assertSame(
			array(
				'12 tables with the prefix wp_old_ are the core tables of another WordPress installation in the same database and are not in the backup (for example wp_old_commentmeta, wp_old_comments, wp_old_links). If they belong to this site, include them by name (wp wpcheckpoint export --include-table=...).',
				'2 other tables with the prefix wp_old_ are in the backup although they may belong to that installation (for example wp_old_yoast, wp_old_zz). If they do, leave them out by name (wp wpcheckpoint export --exclude-table=...).',
				'1 other tables with the prefix wp_n_ are in the backup although they may belong to that installation (for example wp_n_x). If they do, leave them out by name (wp wpcheckpoint export --exclude-table=...).',
			),
			$review['decisions']['notes']
		);
		$this->assertSame( array(), $review['decisions']['exclude_tables'], 'the plan already left them out; the review only reports it' );
	}

	public function test_findings_become_pointer_questions_and_the_review_file_holds_the_details(): void {
		$heavy = array();
		for ( $i = 0; $i < 12; $i++ ) {
			$heavy[ 'wp-content/plugins/p' . $i . '/node_modules' ] = ( 60 + $i ) * 1048576;
		}
		$heavy['wp-content/plugins/small/node_modules'] = 10 * 1048576;
		$this->inputs(
			array(
				array(
					'table' => 'wp_options',
					'exact' => true,
					'count' => 3,
					'limit' => 4194304,
				),
				array(
					'table' => 'wp_postmeta',
					'exact' => false,
					'count' => null,
					'limit' => 4194304,
				),
			),
			array(
				'unreadable' => array( 'wp-content/uploads/a.jpg', 'wp-content/uploads/b.jpg' ),
				'heavy'      => $heavy,
			),
			array( 'unreadable' => 7 )
		);
		$result = ( new ReviewStep() )->run( $this->context( array() ) );
		$this->assertSame( StepResult::ASK, $result->kind );
		$ids = array_column( $result->questions, 'id' );
		$this->assertSame( 'unreadable', $ids[0] );
		$this->assertSame(
			array(
				'id'      => 'unreadable',
				'kind'    => 'unreadable',
				'count'   => 7,
				'file'    => 'review.json',
				'choices' => array( 'continue', 'stop' ),
			),
			$result->questions[0],
			'the count is the scan count, the paths stay in the file'
		);
		$this->assertSame( 10, count( preg_grep( '/\Alarge_dir_\d+\z/', $ids ) ), 'ten listed heavy directories' );
		$this->assertContains( 'large_dirs_more', $ids );
		$this->assertSame( 'oversize_0', $ids[ count( $ids ) - 2 ] );
		$this->assertSame( 'oversize_1', $ids[ count( $ids ) - 1 ] );
		$oversize = $result->questions[ count( $ids ) - 2 ];
		$this->assertSame(
			array(
				'id'      => 'oversize_0',
				'kind'    => 'oversize',
				'file'    => 'review.json',
				'choices' => array( 'exclude', 'stop' ),
				'count'   => 3,
			),
			$oversize
		);
		$this->assertSame( 'oversize_possible', $result->questions[ count( $ids ) - 1 ]['kind'] );
		$this->assertArrayNotHasKey( 'count', $result->questions[ count( $ids ) - 1 ], 'a sampled table has no count' );
		foreach ( $result->questions as $question ) {
			foreach ( array_keys( $question ) as $key ) {
				$this->assertContains( $key, array( 'id', 'kind', 'count', 'bytes', 'file', 'choices' ), 'questions are pointers only' );
			}
		}
		$review = json_decode( $this->review(), true );
		$this->assertArrayNotHasKey( 'decisions', $review, 'open questions: no decisions yet' );
		$this->assertSame( array( 'wp-content/uploads/a.jpg', 'wp-content/uploads/b.jpg' ), $review['findings']['unreadable']['listed'] );
		$this->assertSame( 12, count( $review['findings']['heavy'] ), 'the 10 MB one is below the threshold' );
		$this->assertSame( 'wp-content/plugins/p11/node_modules', $review['findings']['heavy'][0]['p'], 'largest first' );
		$this->assertSame( 'wp_options', $review['findings']['oversize'][0]['table'] );
		$first = $this->review();

		// Asked again before any answer (a tick that died after writing): the same file, the same questions.
		$again = ( new ReviewStep() )->run( $this->context( array() ) );
		$this->assertSame( $first, $this->review() );
		$this->assertSame( $result->questions, $again->questions );

		// Answered: decisions derived from the same inputs plus the answers; a second run writes an identical file.
		$answers = array(
			'unreadable'      => 'continue',
			'large_dir_0'     => 'exclude',
			'large_dir_1'     => 'include',
			'large_dirs_more' => 'exclude',
			'oversize_0'      => 'exclude',
			'oversize_1'      => 'exclude',
		);
		for ( $i = 2; $i < 10; $i++ ) {
			$answers[ 'large_dir_' . $i ] = 'include';
		}
		$done = ( new ReviewStep() )->run( $this->context( array( 'answers' => $answers ) ) );
		$this->assertSame( StepResult::DONE, $done->kind );
		$decided = $this->review();
		$review  = json_decode( $decided, true );
		$this->assertTrue( $review['asked'] );
		$this->assertSame( array( 'wp-content/plugins/p11/node_modules', 'wp-content/plugins/p1/node_modules', 'wp-content/plugins/p0/node_modules' ), $review['decisions']['exclude_paths'], 'the largest, and the two beyond the listed ten' );
		$this->assertSame( array( 'wp_options', 'wp_postmeta' ), $review['decisions']['exclude_oversize'] );
		$this->assertSame( array(), $review['decisions']['exclude_tables'] );
		$this->assertCount( 1 + 3 + 2, $review['decisions']['notes'] );
		( new ReviewStep() )->run( $this->context( array( 'answers' => $answers ) ) );
		$this->assertSame( $decided, $this->review(), 'running twice writes the same bytes: nothing is appended' );
	}

	public function test_every_stop_is_named_at_once_so_the_failure_can_forget_them_all(): void {
		$this->inputs(
			array(
				array(
					'table' => 'wp_options',
					'exact' => true,
					'count' => 2,
					'limit' => 4194304,
				),
			),
			array( 'unreadable' => array( 'wp-content/uploads/a.jpg' ) )
		);
		$stopped  = array();
		$messages = array();
		foreach (
			array(
				array( 'unreadable' => 'stop' ),
				array(
					'unreadable' => 'continue',
					'oversize_0' => 'stop',
				),
				array(
					'unreadable' => 'stop',
					'oversize_0' => 'stop',
				),
			) as $answers
		) {
			try {
				( new ReviewStep() )->run( $this->context( array( 'answers' => $answers ) ) );
				$this->fail( 'stopped' );
			} catch ( Stopped $e ) {
				$stopped[]  = $e->questions();
				$messages[] = $e->getMessage();
			}
		}
		$this->assertSame( array( array( 'unreadable' ), array( 'oversize_0' ), array( 'unreadable', 'oversize_0' ) ), $stopped );
		$this->assertStringStartsWith( 'The backup was stopped as chosen: 1 files or directories cannot be read', $messages[0] );
		$this->assertStringContainsString( 'cannot be read and the backup would not contain them (for example wp-content/uploads/a.jpg). table wp_options has rows larger', $messages[2], 'both reasons' );
		$this->assertStringNotContainsString( 'more question', $messages[2] );
	}

	public function test_more_stops_than_listed_are_counted_in_the_message(): void {
		$tails = array();
		foreach ( array( 3, 4 ) as $tables ) {
			$oversize = array();
			$answers  = array( 'unreadable' => 'stop' );
			for ( $i = 0; $i < $tables; $i++ ) {
				$oversize[]                  = array(
					'table' => 'wp_t' . $i,
					'exact' => true,
					'count' => 1,
					'limit' => 4194304,
				);
				$answers[ 'oversize_' . $i ] = 'stop';
			}
			$this->inputs( $oversize, array( 'unreadable' => array( 'wp-content/uploads/a.jpg' ) ) );
			try {
				( new ReviewStep() )->run( $this->context( array( 'answers' => $answers ) ) );
				$this->fail( 'stopped' );
			} catch ( Stopped $e ) {
				$this->assertCount( $tables + 1, $e->questions() );
				$this->assertStringContainsString( 'table wp_t1 has rows', $e->getMessage(), 'the first three reasons are named' );
				$this->assertStringNotContainsString( 'table wp_t2 has rows', $e->getMessage() );
				$tails[] = substr( $e->getMessage(), (int) strrpos( $e->getMessage(), '.', -2 ) + 2 );
			}
		}
		$this->assertSame( array( 'One more question was decided the same way.', '2 more questions were decided the same way.' ), $tails );
	}

	public function test_a_policy_decides_without_asking_and_fail_stops_with_the_reason(): void {
		$this->inputs(
			array(
				array(
					'table' => 'wp_options',
					'exact' => true,
					'count' => 2,
					'limit' => 4194304,
				),
			),
			array(
				'unreadable' => array( 'wp-content/uploads/a.jpg' ),
				'heavy'      => array( 'wp-content/plugins/x/node_modules' => 200 * 1048576 ),
			)
		);
		$result = ( new ReviewStep() )->run(
			$this->context(
				array(
					'policy' => array(
						'unreadable' => 'continue',
						'oversize'   => 'exclude',
						'large_dirs' => 'include',
					),
				)
			)
		);
		$this->assertSame( StepResult::DONE, $result->kind );
		$review = json_decode( $this->review(), true );
		$this->assertSame( array( 'wp_options' ), $review['decisions']['exclude_oversize'] );
		$this->assertSame( array(), $review['decisions']['exclude_paths'] );
		$this->assertFalse( $review['asked'] );

		try {
			( new ReviewStep() )->run(
				$this->context(
					array(
						'policy' => array(
							'unreadable' => 'continue',
							'oversize'   => 'fail',
							'large_dirs' => 'include',
						),
					)
				)
			);
			$this->fail();
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'table wp_options has rows larger than the single-row limit of 4194304 bytes (as SQL) (2 rows)', $e->getMessage() );
		}
		try {
			( new ReviewStep() )->run(
				$this->context(
					array(
						'policy' => array(
							'unreadable' => 'fail',
							'oversize'   => 'exclude',
							'large_dirs' => 'include',
						),
					)
				)
			);
			$this->fail();
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( '1 files or directories cannot be read', $e->getMessage() );
		}
		// A partial policy asks only what it does not cover.
		$result = ( new ReviewStep() )->run(
			$this->context(
				array(
					'policy' => array(
						'unreadable' => 'continue',
						'oversize'   => 'exclude',
					),
				)
			)
		);
		$this->assertSame( StepResult::ASK, $result->kind );
		$this->assertSame( array( 'large_dir_0' ), array_column( $result->questions, 'id' ) );
		// An answer of "stop" stops as well.
		try {
			( new ReviewStep() )->run( $this->context( array( 'answers' => array( 'unreadable' => 'stop' ) ) ) );
			$this->fail();
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'cannot be read', $e->getMessage() );
		}
	}

	public function test_files_too_large_stop_the_export_before_any_question_and_name_the_threshold_the_scan_used(): void {
		// 32-bit PHP: the container limit is the lower one; the scan recorded it, the message repeats it.
		$this->inputs(
			array(),
			array( 'too_large' => array( 'wp-content/uploads/huge.iso' ) ),
			array(),
			4,
			array(
				'max_file_bytes' => 2147483647,
				'max_file_limit' => 'int_size',
			)
		);
		try {
			( new ReviewStep() )->run(
				$this->context(
					array(
						'policy' => array(
							'unreadable' => 'continue',
							'oversize'   => 'exclude',
							'large_dirs' => 'include',
						),
					)
				)
			);
			$this->fail();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( '1 files are larger than 2047 MB, the largest file a backup made by this server\'s 32-bit PHP can hold: wp-content/uploads/huge.iso. Move them out of the site or exclude them, or run the backup on 64-bit PHP.', $e->getMessage() );
		}
		$this->assertFileDoesNotExist( $this->work . '/' . ExportPlan::REVIEW );
		// 64-bit PHP: the index line is the lower one; the message names the format, not the platform.
		$this->inputs(
			array(),
			array( 'too_large' => array( 'wp-content/uploads/huge.iso' ) ),
			array(),
			8,
			array(
				'max_file_bytes' => 261469110272,
				'max_file_limit' => 'index',
			)
		);
		try {
			( new ReviewStep() )->run(
				$this->context(
					array(
						'policy' => array(
							'unreadable' => 'continue',
							'oversize'   => 'exclude',
							'large_dirs' => 'include',
						),
					)
				)
			);
			$this->fail();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( '1 files are larger than 249356 MB, the largest file the backup format can describe: wp-content/uploads/huge.iso. Move them out of the site or exclude them.', $e->getMessage() );
		}
	}

	public function test_without_a_scan_summary_only_the_database_findings_are_reviewed(): void {
		ExportPlan::write(
			$this->work,
			ExportPlan::PREFLIGHT,
			array(
				'checks'   => array(),
				'findings' => array( 'oversize' => array() ),
				'warnings' => array(),
			)
		);
		$result = ( new ReviewStep() )->run( $this->context( array( 'contents' => array( 'files' => array() ) ) ) );
		$this->assertSame( StepResult::DONE, $result->kind );
	}

	/**
	 * An entry of the content directory at a content group's archive path (FileScanner::GROUP_PATHS): a finding of
	 * its own with a question of its own, never counted with the files that could not be read.
	 */
	public function test_an_entry_at_a_group_path_is_asked_about_on_its_own_and_not_as_unreadable(): void {
		$this->inputs( array(), array( 'group_paths' => array( 'wp-content/uploads' ) ) );
		$result = ( new ReviewStep() )->run( $this->context( array() ) );
		$this->assertSame( StepResult::ASK, $result->kind );
		$this->assertSame(
			array(
				array(
					'id'      => 'group_paths',
					'kind'    => 'group_paths',
					'count'   => 1,
					'file'    => ExportPlan::REVIEW,
					'choices' => array( 'continue', 'stop' ),
				),
			),
			$result->questions
		);
		$review = json_decode( $this->review(), true );
		$this->assertSame( array( 'wp-content/uploads' ), $review['findings']['group_paths']['listed'] );
		$this->assertSame( 0, $review['findings']['unreadable']['count'], 'nothing could not be read' );

		// The control: a file that cannot be read beside it is the other question, and counts itself only.
		$this->inputs(
			array(),
			array(
				'group_paths' => array( 'wp-content/uploads' ),
				'unreadable'  => array( 'wp-content/secret.txt' ),
			)
		);
		$both = ( new ReviewStep() )->run( $this->context( array() ) );
		$this->assertSame( array( 'unreadable', 'group_paths' ), array_column( $both->questions, 'id' ) );
		$this->assertSame( array( 1, 1 ), array_column( $both->questions, 'count' ) );
	}

	/**
	 * The scan summary as inputs() wrote it, with the groups whose own directory could not be read.
	 *
	 * @param string[] $groups Groups.
	 */
	private function with_unread_roots( array $groups ): void {
		$summary                 = json_decode( (string) file_get_contents( $this->work . '/' . FileScanStep::SUMMARY ), true );
		$summary['unread_roots'] = $groups;
		file_put_contents( $this->work . '/' . FileScanStep::SUMMARY, json_encode( $summary ) );
	}

	public function test_a_run_nobody_attends_stops_at_a_group_whose_directory_cannot_be_read_and_says_both_ways_on(): void {
		$this->inputs( array(), array( 'unreadable' => array( 'wp-content/plugins', 'wp-content/uploads/x.jpg' ) ) );
		$this->with_unread_roots( array( 'plugins' ) );
		try {
			( new ReviewStep() )->run( $this->context( array( 'policy' => ExportOptions::UNATTENDED ) ) );
			$this->fail( 'the backup went on without a whole group' );
		} catch ( Stopped $e ) {
			$this->assertSame( array( 'unread_roots' ), $e->questions() );
			$this->assertStringContainsString( 'The directory of the plugins content group cannot be read (it cannot be listed, or what it holds cannot be looked at)', $e->getMessage(), 'which and why' );
			$this->assertStringContainsString( 'Let the user the site runs as read that directory and back up again', $e->getMessage(), 'the first way on' );
			$this->assertStringContainsString( 'leave the group out on purpose: wp wpcheckpoint export --exclude-group=plugins.', $e->getMessage(), 'the second' );
		}

		// Two groups: both named, and one command for both.
		$this->with_unread_roots( array( 'plugins', 'themes' ) );
		try {
			( new ReviewStep() )->run( $this->context( array( 'policy' => ExportOptions::UNATTENDED ) ) );
			$this->fail( 'the backup went on without two whole groups' );
		} catch ( Stopped $e ) {
			$this->assertStringContainsString( 'The directories of the content groups plugins, themes cannot be read', $e->getMessage() );
			$this->assertStringContainsString( '--exclude-group=plugins,themes.', $e->getMessage() );
		}

		// The control: without a group's directory among them, the same run goes on and says the backup is incomplete.
		$this->with_unread_roots( array() );
		$this->assertSame( StepResult::DONE, ( new ReviewStep() )->run( $this->context( array( 'policy' => ExportOptions::UNATTENDED ) ) )->kind );
		$this->assertSame( array( '2 files or directories could not be read and are not in the backup; it is marked incomplete and names them.' ), json_decode( $this->review(), true )['decisions']['notes'] );

		// Attended, a group's directory is asked about with the rest: never stopped unasked.
		$this->with_unread_roots( array( 'plugins' ) );
		$result = ( new ReviewStep() )->run( $this->context( array() ) );
		$this->assertSame( StepResult::ASK, $result->kind );
		$this->assertSame( array( 'unreadable' ), array_column( $result->questions, 'id' ) );
	}

	public function test_a_run_nobody_attends_stops_at_an_entry_at_a_group_path_and_says_which_why_and_what_to_do(): void {
		$this->inputs( array(), array( 'group_paths' => array( 'wp-content/uploads' ) ) );
		try {
			( new ReviewStep() )->run( $this->context( array( 'policy' => ExportOptions::UNATTENDED ) ) );
			$this->fail( 'the backup went on without the entry' );
		} catch ( Stopped $e ) {
			$this->assertSame( array( 'group_paths' ), $e->questions() );
			$this->assertStringContainsString( '(wp-content/uploads)', $e->getMessage(), 'which' );
			$this->assertStringContainsString( 'has the name of a content group whose directory is in another place on this site', $e->getMessage(), 'why' );
			$this->assertStringContainsString( 'would not be in the backup', $e->getMessage() );
			$this->assertStringContainsString( 'Move or rename it', $e->getMessage(), 'what to do' );
			$this->assertStringContainsString( '--skip-at-group-paths', $e->getMessage() );
			$this->assertStringNotContainsString( 'cannot be read', $e->getMessage() );
		}

		// The control: the same run goes on without a file that cannot be read, as it always did.
		$this->inputs( array(), array( 'unreadable' => array( 'wp-content/secret.txt' ) ) );
		$this->assertSame( StepResult::DONE, ( new ReviewStep() )->run( $this->context( array( 'policy' => ExportOptions::UNATTENDED ) ) )->kind );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function data_ways_to_go_on_without_the_entry(): array {
		return array(
			'answered continue'                  => array( array( 'answers' => array( 'group_paths' => 'continue' ) ) ),
			'the policy given for it'            => array( array( 'policy' => array( 'group_paths' => 'continue' ) ) ),
			'that policy in an unattended run'   => array( array( 'policy' => array_merge( ExportOptions::UNATTENDED, array( 'group_paths' => 'continue' ) ) ) ),
			'the answer over the policy to fail' => array(
				array(
					'policy'  => ExportOptions::UNATTENDED,
					'answers' => array( 'group_paths' => 'continue' ),
				),
			),
		);
	}

	/**
	 * @dataProvider data_ways_to_go_on_without_the_entry
	 *
	 * @param array<string, mixed> $options Job options.
	 */
	public function test_told_to_go_on_the_backup_goes_on_and_no_note_calls_the_entry_a_file_that_could_not_be_read( array $options ): void {
		$this->inputs( array(), array( 'group_paths' => array( 'wp-content/uploads' ) ) );
		$this->assertSame( StepResult::DONE, ( new ReviewStep() )->run( $this->context( $options ) )->kind );
		$review = json_decode( $this->review(), true );
		$this->assertSame( array(), $review['decisions']['notes'], 'the scan said what it is; the review adds nothing of its own' );

		// The control: the note of files that could not be read is given for those, and counts those only.
		$this->inputs(
			array(),
			array(
				'group_paths' => array( 'wp-content/uploads' ),
				'unreadable'  => array( 'wp-content/secret.txt' ),
			)
		);
		$options['policy']['unreadable'] = 'continue';
		( new ReviewStep() )->run( $this->context( $options ) );
		$this->assertSame( array( '1 files or directories could not be read and are not in the backup; it is marked incomplete and names them.' ), json_decode( $this->review(), true )['decisions']['notes'] );
	}

	public function test_answered_stop_the_backup_stops_at_the_entry_at_a_group_path(): void {
		$this->inputs( array(), array( 'group_paths' => array( 'wp-content/uploads', 'wp-content/plugins' ) ) );
		try {
			( new ReviewStep() )->run( $this->context( array( 'answers' => array( 'group_paths' => 'stop' ) ) ) );
			$this->fail( 'the backup went on' );
		} catch ( Stopped $e ) {
			$this->assertStringStartsWith( 'The backup was stopped as chosen: 2 entries of the content directory have the names of content groups whose directories are in another place on this site (wp-content/uploads, wp-content/plugins).', $e->getMessage() );
		}
	}

	/**
	 * The review records whether the backup holds the database, for the question about a backup with every file group
	 * held out (QuestionText): with it by default, without it when the export leaves the database out.
	 */
	public function test_the_findings_say_whether_the_backup_holds_the_database(): void {
		$this->inputs( array(), array( 'unreadable' => array( 'wp-content/x' ) ) );
		( new ReviewStep() )->run( $this->context( array() ) );
		$this->assertTrue( json_decode( $this->review(), true )['findings']['with_database'] );
		( new ReviewStep() )->run( $this->context( array( 'contents' => array( 'database' => false ) ) ) );
		$this->assertFalse( json_decode( $this->review(), true )['findings']['with_database'] );
	}
}
