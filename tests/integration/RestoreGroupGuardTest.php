<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Cli\JobCommand;
use WPCheckpoint\Cli\RunLoop;
use WPCheckpoint\Files\Exclusions;
use WPCheckpoint\Files\NotHeldKinds;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Jobs\ExportJob;
use WPCheckpoint\Jobs\ExportPlan;
use WPCheckpoint\Jobs\FileScanStep;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\JobContext;
use WPCheckpoint\Jobs\JobRepository;
use WPCheckpoint\Jobs\MissingPaths;
use WPCheckpoint\Jobs\PackStep;
use WPCheckpoint\Jobs\QuestionText;
use WPCheckpoint\Jobs\RestoreFilesPreflightStep;
use WPCheckpoint\Jobs\RestoreJob;
use WPCheckpoint\Jobs\RestorePreflightStep;
use WPCheckpoint\Jobs\RestoreSummary;
use WPCheckpoint\Jobs\RestoreVerifyStep;
use WPCheckpoint\Jobs\StepResult;
use WPCheckpoint\Jobs\SwapCheckStep;
use WPCheckpoint\Jobs\SwapStep;
use WPCheckpoint\Jobs\TickResult;
use WPCheckpoint\Jobs\WorkLost;
use WPCheckpoint\Jobs\ExportOptions;
use WPCheckpoint\Plugin;
use WPCheckpoint\Restore\LinkedTargets;
use WPCheckpoint\Restore\OtherEntries;
use WPCheckpoint\Restore\RestoreFiles;
use WPCheckpoint\Restore\StagingLayout;
use WPCheckpoint\Tests\Fixtures\Jobs\ClosureStep;
use WPCheckpoint\Tests\Fixtures\Restore\SwapTestCase;

/**
 * A restore does not swap a content group for an empty directory, or leave paths of the backup out, without asking.
 *
 * The export records a group's files under where the group's directory is on the site it runs on; the restore puts
 * a path into a group by its spelling. Where the two disagree (a directory under a name of its own, in another
 * place, or reached through a link) the restore used to complete without a word, the group's directory replaced by
 * an empty one. The cases here are that defect's: each exports the sandbox's site with the plugin's own export
 * steps (the directories given in place of WordPress's), writes a file into every group after the export, and
 * restores. The site's directories are the sandbox's, not real WordPress constants.
 */
final class RestoreGroupGuardTest extends SwapTestCase {

	const NAMED = array( 'plugins', 'themes', 'uploads', 'mu-plugins' );

	/**
	 * The WordPress directory the export takes the site to have ('' for the fixture's, which the content directory
	 * is outside of).
	 *
	 * @var string
	 */
	private $export_abspath = '';

	/** @var string[] The manifests in backups/ when the last export was started. */
	private $backups_before = array();

	/** @var array<string, mixed> More parts of the final check. */
	private $check_more = array();

	protected function check_parts( array $more = array() ): array {
		return $this->check_more + parent::check_parts( $more );
	}

	/**
	 * A real export of the sandbox's site as it stands: the plugin's own export steps, the scan and the pack given
	 * the sandbox's directories in place of WordPress's (ScanRoots::resolve_dirs()). Returns the backup's base name.
	 *
	 * @param bool      $counted Whether the manifest counts each group's files, as an export does now. False: the scan
	 *                           summary is left as an earlier version's scan wrote it (without the group of each
	 *                           root), which gives an archive as they were written before the counts.
	 * @param bool|null $before  Whether the paths are as exports wrote them before they were canonical: each group
	 *                           under where its directory was on the site (paths_as_before()), the manifest
	 *                           without files.layout. Null: as the counts (an archive without them was written
	 *                           before the paths were canonical too).
	 */
	private function export_started( bool $counted = true, $before = null, array $policy = array() ): Job {
		$before   = null === $before ? ! $counted : (bool) $before;
		$given    = array_merge(
			$this->dirs,
			array(
				'abspath' => '' === $this->export_abspath ? $this->abspath : $this->export_abspath,
				'content' => $this->dirs['other-content'],
			)
		);
		$resolved = ScanRoots::resolve_dirs( $given, ScanRoots::GROUPS, Plugin::instance()->directories()->base() );
		if ( $before ) {
			$resolved['roots'] = self::paths_as_before( $resolved['roots'], $given );
		}
		$export   = new ExportJob(
			static function () {
				return Plugin::instance()->directories();
			},
			array( Plugin::instance()->job_presenter(), 'clean' )
		);
		$steps    = array();
		foreach ( $export->steps() as $step ) {
			if ( $step instanceof FileScanStep ) {
				$steps[] = new FileScanStep( $resolved['roots'], new Exclusions(), $resolved['warnings'], Manifest::DEFAULT_CHUNK, null, $resolved['states'], $resolved['sources'] );
				if ( ! $counted || $before ) {
					$steps[] = new ClosureStep(
						'scan_as_before',
						static function ( JobContext $context ) use ( $counted, $before ): StepResult {
							$summary = ExportPlan::read( $context->work_path(), FileScanStep::SUMMARY );
							if ( ! $counted ) {
								unset( $summary['root_groups'] );
							}
							if ( $before ) {
								unset( $summary['layout'], $summary['group_sources'] );
							}
							ExportPlan::write( $context->work_path(), FileScanStep::SUMMARY, $summary );
							return StepResult::done( 'The scan summary is as an earlier version wrote it' );
						}
					);
				}
			} elseif ( $step instanceof PackStep ) {
				$steps[] = new PackStep( $resolved['roots'] );
			} else {
				$steps[] = $step;
			}
		}
		$type = 'export_guard_' . bin2hex( random_bytes( 3 ) );
		$this->register( $type, $steps );
		$this->backups_before = (array) glob( Plugin::instance()->directories()->backups() . '/*.manifest.json' );
		$job                  = Plugin::instance()->jobs()->create(
			$type,
			self::$admin_id,
			array(),
			array(
				'policy' => array_merge(
					array(
						'unreadable' => 'continue',
						'oversize'   => 'fail',
						'large_dirs' => 'include',
					),
					$policy
				),
			)
		);
		return $this->export_ticked( $job );
	}

	/**
	 * Tick an export until it stops (paused, failed, completed).
	 */
	private function export_ticked( Job $job ): Job {
		global $wpdb;
		$jobs   = Plugin::instance()->jobs();
		$runner = Plugin::instance()->runner();
		for ( $i = 0; $i < 2000; $i++ ) {
			$this->autocommit(
				static function () use ( $runner, $job ) {
					return $runner->tick( $job->id, microtime( true ) );
				}
			);
			$now = $jobs->find( $job->id );
			if ( ! in_array( $now->status, array( Job::QUEUED, Job::RUNNING ), true ) ) {
				break;
			}
		}
		$wpdb->query( 'COMMIT' );
		return $jobs->find( $job->id );
	}

	/**
	 * The backups made since the last export was started.
	 *
	 * @return string[] Base names.
	 */
	private function backups_made(): array {
		$made = array_values( array_diff( (array) glob( Plugin::instance()->directories()->backups() . '/*.manifest.json' ), $this->backups_before ) );
		return array_map(
			static function ( $path ): string {
				return substr( basename( (string) $path ), 0, -strlen( '.manifest.json' ) );
			},
			$made
		);
	}

	/**
	 * An export of the sandbox's site that completes: the backup it made.
	 *
	 * @param bool      $counted Whether the manifest counts each group's files (false: as before it did).
	 * @param bool|null $before  Whether the paths are as before they were canonical (null: when not counted).
	 */
	private function real_export( bool $counted = true, $before = null ): string {
		$now = $this->export_started( $counted, $before );
		$this->assertSame( Job::COMPLETED, $now->status, 'the export completed: ' . $now->last_error );
		$made = $this->backups_made();
		$this->assertCount( 1, $made, 'one backup was made' );
		return $made[0];
	}

	/**
	 * The roots of an export as they were before the paths were canonical: each group's files under where its
	 * directory was (relative to the WordPress directory when inside it, to the content directory as "wp-content/"
	 * when inside that, else "wp-content/<group>"), and the directory of the content directory left out that would
	 * have given another root's paths. What ScanRoots did then, kept here to make archives of that kind.
	 *
	 * @param array<int, array<string, mixed>> $roots Roots as resolved now.
	 * @param array<string, string>            $dirs  The directories they were resolved from.
	 * @return array<int, array<string, mixed>>
	 */
	private static function paths_as_before( array $roots, array $dirs ): array {
		$abspath = rtrim( \WPCheckpoint\Support\Paths::normalize( (string) $dirs['abspath'] ), '/' );
		$content = rtrim( \WPCheckpoint\Support\Paths::normalize( (string) $dirs['content'] ), '/' );
		foreach ( $roots as $i => $root ) {
			$path = (string) $root['path'];
			if ( 0 === strpos( $path, $abspath . '/' ) ) {
				$prefix = substr( $path, strlen( $abspath ) + 1 );
			} elseif ( 0 === strpos( $path, $content . '/' ) ) {
				$prefix = 'wp-content/' . substr( $path, strlen( $content ) + 1 );
			} elseif ( $path === $content ) {
				$prefix = 'wp-content';
			} else {
				$prefix = 'wp-content/' . $root['group'];
			}
			$roots[ $i ]['prefix']  = $prefix;
			$roots[ $i ]['collide'] = array();
		}
		foreach ( $roots as $i => $root ) {
			foreach ( $roots as $other ) {
				if ( $other['group'] !== $root['group'] && 0 === strpos( (string) $other['prefix'], $root['prefix'] . '/' ) ) {
					$there = $root['path'] . '/' . substr( (string) $other['prefix'], strlen( (string) $root['prefix'] ) + 1 );
					if ( realpath( $there ) !== realpath( (string) $other['path'] ) ) {
						$roots[ $i ]['collide'][] = $there;
					}
				}
			}
		}
		return $roots;
	}

	/**
	 * A backup of the fixture's tables with these files, its manifest's site values changed by $site.
	 *
	 * @param array<string, string>   $files  Archive path => content.
	 * @param callable|null           $site   function( array $site ): array.
	 * @param array<string, int>|null $counts The manifest's count of each group's files (null: a manifest without).
	 * @param array<string, string>   $states What the manifest says it knows of a group, where not "listed".
	 * @param array<string, array>|null $lists The manifest's lists of entries not in the archive (RestoreTestCase::backup()'s
	 *                                         "lists"; null: a manifest without them).
	 */
	private function made_backup( array $files, $site = null, $counts = null, array $states = array(), bool $canonical = false, $lists = null ): string {
		global $wpdb;
		$keep = $wpdb->prefix . 'swt_keep';
		$new  = $wpdb->prefix . 'swt_new';
		$gone = $wpdb->prefix . 'swt_gone';
		$this->create( $new, '(id INT UNSIGNED NOT NULL PRIMARY KEY, v VARCHAR(20) NOT NULL) ENGINE=InnoDB' );
		$wpdb->query( "UPDATE `{$keep}` SET v = 'backup'" );
		$wpdb->query( "INSERT INTO `{$keep}` (id, v) VALUES (3, 'backup')" );
		$wpdb->query( "INSERT INTO `{$new}` (id, v) VALUES (1, 'backup')" );
		$tables = array_values( array_diff( self::live_tables(), array( $gone ) ) );
		// Every group named, as an export of a whole site names them, whether or not it has a file for each.
		$base = $this->backup(
			$tables,
			null,
			$site,
			array(
				'files'  => $files,
				'groups' => StagingLayout::GROUPS,
			) + ( null === $counts ? array() : array(
				'counts' => $counts,
				'states' => $states,
			) ) + ( $canonical ? array( 'layout' => Manifest::LAYOUT_CANONICAL ) : array() ) + ( null === $lists ? array() : array( 'lists' => $lists ) )
		);
		$wpdb->query( "DELETE FROM `{$keep}` WHERE id = 3" );
		$wpdb->query( "UPDATE `{$keep}` SET v = 'live'" );
		$wpdb->query( "DROP TABLE `{$new}`" );
		$wpdb->query( 'COMMIT' );
		return $base;
	}

	/**
	 * Tick a restore until it stops (paused, failed, completed) or stands at the swap, which WP-CLI runs.
	 */
	private function drive( Job $job ): Job {
		global $wpdb;
		$runner = Plugin::instance()->runner();
		for ( $i = 0; $i < 500; $i++ ) {
			$result = $this->autocommit(
				static function () use ( $runner, $job ): TickResult {
					return $runner->tick( $job->id, microtime( true ) );
				}
			);
			$now    = Plugin::instance()->jobs()->find( $job->id );
			if ( TickResult::CLI === $result->status || ! in_array( $now->status, array( Job::QUEUED, Job::RUNNING ), true ) ) {
				break;
			}
		}
		$wpdb->query( 'COMMIT' );
		$now = Plugin::instance()->jobs()->find( $job->id );
		if ( SwapStep::ID === $now->step && in_array( $now->status, array( Job::QUEUED, Job::RUNNING ), true ) ) {
			$this->swap_job = $now;
		}
		return $now;
	}

	/**
	 * A restore of a backup, ticked until it stops or stands at the swap.
	 *
	 * @param string               $base    Backup.
	 * @param array<string, mixed> $options More options.
	 * @param bool                 $drive   Whether to tick it (false: the job as created).
	 */
	private function restore( string $base, array $options = array(), bool $drive = true ): Job {
		global $wpdb;
		$this->swap_parts['mu_dir'] = $this->dirs['mu-plugins'];
		$this->register_type();
		$exclude = array_values( array_diff( self::live_tables(), array_merge( array( $wpdb->prefix . 'swt_keep', $wpdb->prefix . 'swt_gone' ), self::site_tables() ) ) );
		$job     = Plugin::instance()->jobs()->create(
			$this->type,
			self::$admin_id,
			array(),
			array_merge(
				array(
					'base'           => $base,
					'exclude_tables' => $exclude,
				),
				$options
			)
		);
		return $drive ? $this->drive( $job ) : $job;
	}

	/**
	 * Answer a paused restore and tick it on.
	 *
	 * @param Job                   $job     Paused job.
	 * @param array<string, string> $answers Kind => choice.
	 */
	private function answered( Job $job, array $answers ): Job {
		$by_id = array();
		foreach ( $job->questions as $question ) {
			$this->assertArrayHasKey( $question['kind'], $answers, 'an answer for every question asked' );
			$by_id[ $question['id'] ] = $answers[ $question['kind'] ];
		}
		$this->assertNotNull( Plugin::instance()->job_actions()->answer( $job->id, $by_id ) );
		return $this->drive( Plugin::instance()->jobs()->find( $job->id ) );
	}

	/**
	 * The kinds a paused job asks, sorted.
	 *
	 * @return string[]
	 */
	private static function asked( Job $job ): array {
		$kinds = array_column( $job->questions, 'kind' );
		sort( $kinds );
		return $kinds;
	}

	/**
	 * A question of a kind.
	 *
	 * @return array<string, mixed>
	 */
	private function question( Job $job, string $kind ): array {
		foreach ( $job->questions as $question ) {
			if ( $kind === $question['kind'] ) {
				return $question;
			}
		}
		$this->fail( 'no question of kind ' . $kind );
	}

	/**
	 * The question's line as the terminal and the admin page show it.
	 */
	private function words( Job $job, string $kind ): array {
		foreach ( QuestionText::for_job(
			$job,
			Plugin::instance()->directories(),
			static function ( string $text ): string {
				return $text;
			}
		) as $line ) {
			if ( $kind === $line['kind'] ) {
				return $line;
			}
		}
		$this->fail( 'no line for a question of kind ' . $kind );
	}

	/**
	 * Write a file into every group's directory: what the site got after the backup was made.
	 */
	private function after_export(): void {
		foreach ( array_merge( self::NAMED, array( 'other-content' ) ) as $group ) {
			file_put_contents( $this->dirs[ $group ] . '/after-export-' . $group . '.txt', 'written after the export' );
		}
	}

	/**
	 * What the job says as it is shown (JobPresenter::present()): a restore's summary whole, said from what it
	 * recorded (the stored message holds only its headline: RestoreSummary).
	 */
	private static function said( Job $job ): string {
		return (string) Plugin::instance()->job_presenter()->present( $job, false )['message'];
	}

	/**
	 * The job's log.
	 */
	private static function log_of( Job $job ): string {
		return (string) file_get_contents( $job->storage_path . '/' . $job->log_path );
	}

	/**
	 * The paths of the backup the restore found no group for.
	 *
	 * @return string[]
	 */
	private function unmapped( Job $job ): array {
		$out  = array();
		$file = RestoreFiles::path( $this->work( $job ), RestoreFiles::UNMAPPED );
		foreach ( is_file( $file ) ? array_filter( explode( "\n", (string) file_get_contents( $file ) ) ) : array() as $line ) {
			$out[] = (string) json_decode( $line, true )['p'];
		}
		sort( $out );
		return $out;
	}

	/**
	 * The swap run to its end.
	 */
	private function swapped( Job $job ): Job {
		$this->assertSame( SwapStep::ID, $job->step, 'the restore stands at the swap: ' . $job->status . ' ' . $job->last_error . ' ' . wp_json_encode( $job->questions ) );
		$done = $this->cli_run( $job );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		return $done;
	}

	public function test_the_default_layout_is_restored_without_a_question(): void {
		$base = $this->real_export();
		$this->after_export();
		$job = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'the control: nothing to ask about' );
		$done = $this->swapped( $job );
		foreach ( self::NAMED as $group ) {
			$this->assertFileDoesNotExist( $this->dirs[ $group ] . '/after-export-' . $group . '.txt', 'the group is as the backup has it' );
		}
		$this->assertFileExists( $this->dirs['uploads'] . '/live.txt' );
		$this->assertFileExists( $this->dirs['mu-plugins'] . '/live-mu.php' );
		$this->assertFileExists( $this->dirs['plugins'] . '/live-plugin/live.php' );
		$this->assertFileExists( $this->dirs['themes'] . '/live-theme/style.css' );
		// Other content is swapped entry by entry: what the backup does not have stays.
		$this->assertFileExists( $this->dirs['other-content'] . '/after-export-other-content.txt' );
		$this->assertSame( Job::COMPLETED, $done->status );
	}

	/**
	 * What the control's restore says when it ends. Apart from the control, which asserts only what held before
	 * this change as well.
	 */
	public function test_the_default_layout_restore_says_what_it_did_with_other_content_and_names_nothing_left_out(): void {
		$base = $this->real_export();
		$this->after_export();
		$job = $this->restore( $base );
		$this->assertSame( array(), $job->questions );
		$done = $this->swapped( $job );
		$this->assertStringContainsString( 'only what the backup holds was replaced', self::said( $done ) );
		$this->assertStringNotContainsString( 'Not restored', self::said( $done ) );
		$this->assertSame( array(), RestoreFilesPreflightStep::staging( $this->work( $done ) )['kept'] );
	}

	/**
	 * An answer about paths of no group holds for those paths: the question's id ends with a digest of their list, not
	 * with how many they are.
	 */
	public function test_an_answer_about_paths_of_no_group_holds_for_those_paths_and_not_for_as_many_others(): void {
		$content = $this->dirs['other-content'];
		if ( file_exists( $content . '/languages' ) ) {
			rename( $content . '/languages', $this->sandbox . '/languages-as-it-was' );
		}
		symlink( $this->dirs['mu-plugins'], $content . '/languages' );
		$these  = self::backup_files() + array( 'wp-content/languages/second.mo' => 'another' );
		$others = self::backup_files() + array( 'wp-content/languages/third.mo' => 'another' );
		$job    = $this->restore( $this->made_backup( $these, null, self::counted( $these ) ) );
		$this->assertSame( array( RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ), (string) $job->last_error );
		$this->assertSame( array( 'wp-content/languages/restored.mo', 'wp-content/languages/second.mo' ), $this->unmapped( $job ) );
		$id = (string) $this->question( $job, RestoreFilesPreflightStep::UNMAPPED_KIND )['id'];
		$this->assertSame( 1, preg_match( '/\\Aunmapped_paths_[0-9a-f]{16}\\z/', $id ), $id );
		Plugin::instance()->job_actions()->cancel( $job->id );

		// As many other paths, the answer for the first ones left in the options: not taken, and asked under their own id.
		$job = $this->restore( $this->made_backup( $others, null, self::counted( $others ) ), array( 'answers' => array( $id => 'skip' ) ) );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$this->assertSame( array( 'wp-content/languages/restored.mo', 'wp-content/languages/third.mo' ), $this->unmapped( $job ), 'the control: as many, and one of them another' );
		$this->assertSame( 2, $this->question( $job, RestoreFilesPreflightStep::UNMAPPED_KIND )['count'] );
		$this->assertNotSame( $id, $this->question( $job, RestoreFilesPreflightStep::UNMAPPED_KIND )['id'] );
		$this->assertStringContainsString( 'An answer given for other places, paths or content groups than the restore would now ask about is not used {"question":"' . $id . '"}', self::log_of( $job ) );
		Plugin::instance()->job_actions()->cancel( $job->id );

		// As many paths, only the first of them another (the list is taken in whole, not by its end): not taken either.
		$firsts = array_diff_key( self::backup_files(), array( 'wp-content/languages/restored.mo' => true ) ) + array(
			'wp-content/languages/another.mo' => 'another',
			'wp-content/languages/second.mo'  => 'another',
		);
		$job    = $this->restore( $this->made_backup( $firsts, null, self::counted( $firsts ) ), array( 'answers' => array( $id => 'skip' ) ) );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$this->assertSame( array( 'wp-content/languages/another.mo', 'wp-content/languages/second.mo' ), $this->unmapped( $job ), 'the control: as many, the last the same, the first another' );
		$this->assertNotSame( $id, $this->question( $job, RestoreFilesPreflightStep::UNMAPPED_KIND )['id'] );
		$this->assertStringContainsString( 'An answer given for other places, paths or content groups than the restore would now ask about is not used {"question":"' . $id . '"}', self::log_of( $job ) );
		Plugin::instance()->job_actions()->cancel( $job->id );

		// The same paths again: the answer stands, and nothing is asked about them.
		$job = $this->restore( $this->made_backup( $these, null, self::counted( $these ) ), array( 'answers' => array( $id => 'skip' ) ) );
		$this->assertSame( SwapStep::ID, $job->step, 'not asked: ' . wp_json_encode( $job->questions ) . ' ' . $job->last_error );
		$this->assertStringContainsString( 'Paths of the backup that belong to no content group are not restored, as chosen', self::log_of( $job ) );
		Plugin::instance()->job_actions()->cancel( $job->id );
	}

	/**
	 * A group's directory that lists but cannot be entered (read, no search), from the export to the restore: the
	 * export records the group as not read (not "listed" with no file, which says the group was empty) and names the
	 * directory as not in the backup; a run nobody attends stops and says the two ways on. The restore of that backup
	 * asks whether to keep or replace the group's directory, fails when nobody attends, and never empties it unasked.
	 */
	public function test_a_group_whose_directory_cannot_be_entered_is_unread_and_its_restore_asks_and_never_empties_it(): void {
		\WPCheckpoint\Tests\Fixtures\Permissions::require_enforced();
		$uploads = $this->dirs['uploads'];
		chmod( $uploads, 0644 );
		try {
			$nobody = $this->export_started( true, null, ExportOptions::UNATTENDED );
			$base   = $this->real_export();
		} finally {
			chmod( $uploads, 0700 );
		}
		$this->assertSame( Job::FAILED, $nobody->status, 'a run nobody attends does not leave out a whole group' );
		$this->assertStringContainsString( 'The directory of the uploads content group cannot be read (it cannot be listed, or what it holds cannot be looked at)', (string) $nobody->last_error );
		$this->assertStringContainsString( 'Let the user the site runs as read that directory and back up again, or leave the group out on purpose: wp wpcheckpoint export --exclude-group=uploads.', (string) $nobody->last_error );

		$manifest = Manifest::from_json( (string) file_get_contents( Plugin::instance()->directories()->backups() . '/' . $base . '.manifest.json' ) );
		$this->assertSame( Manifest::GROUP_UNREAD, $manifest->group_states_declared()['uploads'], 'not "listed" with no file' );
		$this->assertSame( array( 'uploads' => \WPCheckpoint\Archive\Completeness::REASON_CANNOT_BE_READ ), $manifest->group_reasons_declared() );
		$this->assertSame( 0, $manifest->group_counts_declared()['uploads'] );
		$this->assertSame( Manifest::GROUP_LISTED, $manifest->group_states_declared()['plugins'], 'the control: a group that was read' );
		$this->assertSame(
			array(
				'count' => 1,
				'paths' => array( 'wp-content/uploads' ),
				'more'  => 0,
			),
			$manifest->unread(),
			'the backup says it is incomplete and what is not in it'
		);

		$this->after_export();
		$before = self::tree( $uploads );
		$this->assertArrayHasKey( 'live.txt', $before, 'the control: the site has files there' );

		$refused = $this->restore(
			$base,
			array(
				'unattended' => true,
				'policy'     => array(
					'uncertain_tables'        => 'exclude',
					'shared_tables'           => 'exclude',
					LinkedTargets::POLICY_KEY => 'swap',
					'unverified'              => 'keep',
				),
			)
		);
		$this->assertSame( Job::FAILED, $refused->status, 'nobody answers: ' . $refused->last_error );
		$this->assertStringContainsString( 'whether to keep or replace the content directories the backup lists no file for', (string) $refused->last_error );
		$this->assertSame( $before, self::tree( $uploads ), 'nothing was changed' );

		$job = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND ), self::asked( $job ) );
		$this->assertSame( array( 'uploads' ), $this->words( $job, RestoreFilesPreflightStep::EMPTY_KIND )['listed'] );
		$job  = $this->answered( $job, array( RestoreFilesPreflightStep::EMPTY_KIND => 'keep' ) );
		$done = $this->swapped( $job );
		$this->assertSame( Job::COMPLETED, $done->status );
		$this->assertSame( $before, self::tree( $uploads ), 'kept as it was: not replaced by an empty directory' );
		$this->assertFileDoesNotExist( $this->dirs['plugins'] . '/after-export-plugins.txt', 'the control: the other groups were restored' );
	}

	/**
	 * A group's directory that cannot be looked at at all (the directory it is in lists but cannot be entered), through
	 * the export's own resolution of its roots: a run nobody attends stops; an attended one names it as not in the
	 * backup, which is then incomplete (never complete without having read it).
	 */
	public function test_a_group_whose_directory_cannot_be_looked_at_stops_a_run_nobody_attends_and_makes_the_backup_incomplete(): void {
		\WPCheckpoint\Tests\Fixtures\Permissions::require_enforced();
		$hidden = dirname( $this->dirs['other-content'] ) . '/hidden';
		mkdir( $hidden );
		rename( $this->dirs['uploads'], $hidden . '/uploads' );
		$this->dirs['uploads'] = $hidden . '/uploads';
		chmod( $hidden, 0644 );
		try {
			$this->assertFalse( is_dir( $this->dirs['uploads'] ), 'the control: it cannot be looked at' );
			$nobody = $this->export_started( true, null, ExportOptions::UNATTENDED );
			$base   = $this->real_export();
		} finally {
			chmod( $hidden, 0700 );
		}
		$this->assertSame( Job::FAILED, $nobody->status, 'a run nobody attends does not leave out a whole group' );
		$this->assertStringContainsString( 'The directory of the uploads content group cannot be read', (string) $nobody->last_error );
		$this->assertStringContainsString( '--exclude-group=uploads.', (string) $nobody->last_error );

		$manifest = Manifest::from_json( (string) file_get_contents( Plugin::instance()->directories()->backups() . '/' . $base . '.manifest.json' ) );
		$this->assertSame( Manifest::GROUP_UNREAD, $manifest->group_states_declared()['uploads'] );
		$this->assertSame(
			array(
				'count' => 1,
				'paths' => array( 'wp-content/uploads' ),
				'more'  => 0,
			),
			$manifest->unread(),
			'incomplete, and what is not in it'
		);
	}

	public function test_must_use_plugins_under_a_name_of_their_own_are_asked_about_and_kept(): void {
		$content = $this->dirs['other-content'];
		rename( $content . '/mu-plugins', $content . '/my-mu' );
		$this->dirs['mu-plugins'] = $content . '/my-mu';
		$base                     = $this->real_export( false ); // An archive written before the counts: with them, the restore fails (below).
		$this->after_export();
		$before = self::tree( $content . '/my-mu' );
		$job    = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$this->assertSame( array( 'wp-content/my-mu/live-mu.php' ), $this->unmapped( $job ) );
		$lost = $this->question( $job, RestoreFilesPreflightStep::UNMAPPED_KIND );
		$this->assertSame( 1, $lost['count'] );
		$this->assertSame( array( 'skip', 'stop' ), $lost['choices'] );
		$empty = $this->question( $job, RestoreFilesPreflightStep::EMPTY_KIND );
		$this->assertSame( 1, $empty['count'] );
		$this->assertSame( array( 'keep', 'replace' ), $empty['choices'], 'keep comes first' );
		// The question about the group says that paths found no group: they may be its files.
		$file = json_decode( (string) file_get_contents( RestoreFiles::path( $this->work( $job ), RestoreFiles::EMPTY_GROUPS ) ), true );
		$this->assertSame( array( 'mu-plugins' ), $file['groups'] );
		$this->assertSame( 1, $file['unmapped'] );
		$words = $this->words( $job, RestoreFilesPreflightStep::EMPTY_KIND );
		$this->assertSame( array( 'mu-plugins' ), $words['listed'] );
		$this->assertStringContainsString( '1 path of the backup belongs to no content directory of this site', $words['text'] );
		$this->assertStringContainsString( 'it may be a file of these very directories', $words['text'] );
		$this->assertSame( array( 'wp-content/my-mu/live-mu.php' ), $this->words( $job, RestoreFilesPreflightStep::UNMAPPED_KIND )['listed'] );
		$this->assertSame( $before, self::tree( $content . '/my-mu' ), 'nothing was changed before the answer' );

		$job = $this->answered(
			$job,
			array(
				RestoreFilesPreflightStep::UNMAPPED_KIND => 'skip',
				RestoreFilesPreflightStep::EMPTY_KIND    => 'keep',
			)
		);
		$staging = RestoreFilesPreflightStep::staging( $this->work( $job ) );
		$this->assertSame( array( 'mu-plugins' ), $staging['kept'] );
		$this->assertNotContains( 'mu-plugins', $staging['staged'] );
		$done = $this->swapped( $job );
		$this->assertSame( $before, self::tree( $content . '/my-mu' ), 'the directory is as it was: not replaced by an empty one' );
		$this->assertFileDoesNotExist( $this->dirs['uploads'] . '/after-export-uploads.txt', 'the control: the other groups were restored' );
		$this->assertStringContainsString( 'Not restored, and left as they were, as you chose: mu-plugins', self::said( $done ) );
		$this->assertStringContainsString( '1 path of the backup was not restored', self::said( $done ) );
	}

	public function test_must_use_plugins_from_a_name_of_their_own_into_the_default_layout_are_asked_about(): void {
		$content = $this->dirs['other-content'];
		rename( $content . '/mu-plugins', $content . '/my-mu' );
		$this->dirs['mu-plugins'] = $content . '/my-mu';
		$base                     = $this->real_export( false ); // An archive written before the counts: with them, the restore fails (below).
		// The target site: the default layout.
		rename( $content . '/my-mu', $content . '/mu-plugins' );
		$this->dirs['mu-plugins'] = $content . '/mu-plugins';
		$this->after_export();
		$before = self::tree( $content . '/mu-plugins' );
		$job    = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		// Here the backup's must-use plugins have a place (an entry of the content directory named as on the source
		// site), so no path is without a group; the group itself would still be swapped for an empty directory.
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND ), self::asked( $job ) );
		$this->assertSame( array(), $this->unmapped( $job ) );
		$this->assertStringNotContainsString( 'belongs to no content directory', $this->words( $job, RestoreFilesPreflightStep::EMPTY_KIND )['text'] );
		$done = $this->swapped( $this->answered( $job, array( RestoreFilesPreflightStep::EMPTY_KIND => 'keep' ) ) );
		$this->assertSame( $before, self::tree( $content . '/mu-plugins' ), 'the directory is as it was' );
		$this->assertFileExists( $content . '/my-mu/live-mu.php', 'the backup\'s files are where the backup has them' );
		$this->assertStringContainsString( 'Not restored, and left as they were, as you chose: mu-plugins', self::said( $done ) );
	}

	public function test_plugins_under_a_name_of_their_own_are_asked_about_and_stop_stops_before_anything_changes(): void {
		$content = $this->dirs['other-content'];
		rename( $content . '/plugins', $content . '/my-plugins' );
		$this->dirs['plugins'] = $content . '/my-plugins';
		$base                  = $this->real_export( false ); // An archive written before the counts: with them, the restore fails (below).
		$this->after_export();
		$before = self::tree( $content );
		$job    = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$this->assertSame( array( 'wp-content/my-plugins/live-plugin/live.php' ), $this->unmapped( $job ) );
		$this->assertSame( array( 'plugins' ), $this->words( $job, RestoreFilesPreflightStep::EMPTY_KIND )['listed'] );
		$stopped = $this->answered(
			$job,
			array(
				RestoreFilesPreflightStep::UNMAPPED_KIND => 'stop',
				RestoreFilesPreflightStep::EMPTY_KIND    => 'keep',
			)
		);
		$this->assertSame( Job::FAILED, $stopped->status );
		$this->assertStringContainsString( 'The restore was stopped because paths of the backup belong to no content group of this site and would not have been restored.', (string) $stopped->last_error );
		$this->assertSame( $before, self::tree( $content ), 'nothing of the site was changed' );
		// A retry asks both again: the other answer was given together with the one that stopped it.
		Plugin::instance()->job_actions()->retry( $stopped->id );
		$again = $this->drive( Plugin::instance()->jobs()->find( $stopped->id ) );
		$this->assertSame( Job::PAUSED, $again->status, (string) $again->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $again ) );
		$mine = self::tree( $content . '/my-plugins' );
		$done = $this->swapped(
			$this->answered(
				$again,
				array(
					RestoreFilesPreflightStep::UNMAPPED_KIND => 'skip',
					RestoreFilesPreflightStep::EMPTY_KIND    => 'keep',
				)
			)
		);
		$this->assertSame( $mine, self::tree( $content . '/my-plugins' ), 'the plugins directory is as it was' );
		$this->assertStringContainsString( 'as you chose: plugins', self::said( $done ) );
	}

	public function test_plugins_from_a_name_of_their_own_into_the_default_layout_are_replaced_only_when_told(): void {
		$content = $this->dirs['other-content'];
		rename( $content . '/plugins', $content . '/my-plugins' );
		$this->dirs['plugins'] = $content . '/my-plugins';
		$base                  = $this->real_export( false ); // An archive written before the counts: with them, the restore fails (below).
		rename( $content . '/my-plugins', $content . '/plugins' );
		$this->dirs['plugins'] = $content . '/plugins';
		$this->after_export();
		$job = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND ), self::asked( $job ) );
		$this->assertSame( array( 'plugins' ), $this->words( $job, RestoreFilesPreflightStep::EMPTY_KIND )['listed'] );
		$job = $this->answered( $job, array( RestoreFilesPreflightStep::EMPTY_KIND => 'replace' ) );
		$this->assertContains( 'plugins', RestoreFilesPreflightStep::staging( $this->work( $job ) )['staged'] );
		$done = $this->swapped( $job );
		// As told: the directory holds the running plugin's copy and nothing of what was there.
		$this->assertFileDoesNotExist( $content . '/plugins/live-plugin/live.php' );
		$this->assertFileDoesNotExist( $content . '/plugins/after-export-plugins.txt' );
		$this->assertFileExists( $content . '/my-plugins/live-plugin/live.php', 'the backup\'s plugins are where the backup has them' );
		$this->assertStringNotContainsString( 'Not restored', self::said( $done ) );
		$this->assertStringContainsString( 'replaced by an empty one, as chosen', self::log_of( $done ) );
	}

	public function test_a_content_directory_inside_wordpress_under_another_name_is_asked_about_when_the_manifest_does_not_say_so(): void {
		// The export takes the sandbox for the WordPress directory, so every path starts with "app/". The manifest
		// records the test site's real directories (the export step reads the constants), not the sandbox's: it does
		// not say that "app" is the content directory, and every path is without a group. The next test is the same
		// backup with a manifest that says it.
		$old = $this->dirs['other-content'];
		$new = $this->sandbox . '/app';
		rename( $old, $new );
		foreach ( $this->dirs as $group => $dir ) {
			$this->dirs[ $group ] = $new . substr( $dir, strlen( $old ) );
		}
		$this->export_abspath = $this->sandbox;
		$base                 = $this->real_export( false ); // An archive written before the counts: with them, the restore fails (below).
		$this->after_export();
		$before = self::tree( $new );
		$job    = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$this->assertSame( self::NAMED, $this->words( $job, RestoreFilesPreflightStep::EMPTY_KIND )['listed'] );
		$lost = $this->unmapped( $job );
		$this->assertContains( 'app/plugins/live-plugin/live.php', $lost );
		$this->assertContains( 'app/uploads/live.txt', $lost );
		$this->assertSame( count( $lost ), $this->question( $job, RestoreFilesPreflightStep::UNMAPPED_KIND )['count'] );
		$job = $this->answered(
			$job,
			array(
				RestoreFilesPreflightStep::UNMAPPED_KIND => 'skip',
				RestoreFilesPreflightStep::EMPTY_KIND    => 'keep',
			)
		);
		$this->assertSame( self::NAMED, RestoreFilesPreflightStep::staging( $this->work( $job ) )['kept'] );
		$done = $this->swapped( $job );
		$this->assertSame( $before, array_intersect_key( self::tree( $new ), $before ), 'no group was replaced by an empty directory' );
		$this->assertStringContainsString( 'as you chose: plugins, themes, uploads, mu-plugins', self::said( $done ) );
	}

	public function test_a_backup_whose_manifest_names_its_content_directory_is_read_under_that_name(): void {
		$files = array();
		foreach ( self::backup_files() as $path => $text ) {
			$files[ 'app/' . substr( $path, strlen( 'wp-content/' ) ) ] = $text;
		}
		$base = $this->made_backup(
			$files,
			static function ( array $site ): array {
				$site['abspath']     = '/var/www/html/';
				$site['content_dir'] = '/var/www/html/app';
				return $site;
			}
		);
		$this->after_export();
		$job = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'nothing to ask about: ' . $job->last_error );
		$this->assertSame( 'app', RestoreFilesPreflightStep::staging( $this->work( $job ) )['prefix'] );
		$this->assertSame( array(), $this->unmapped( $job ) );
		$done = $this->swapped( $job );
		$this->assertFileExists( $this->dirs['plugins'] . '/demo/demo.php' );
		$this->assertFileExists( $this->dirs['themes'] . '/restored/style.css' );
		$this->assertFileExists( $this->dirs['uploads'] . '/2026/10/restored.txt' );
		$this->assertFileExists( $this->dirs['mu-plugins'] . '/restored-mu.php' );
		$this->assertFileExists( $this->dirs['other-content'] . '/languages/restored.mo' );
		foreach ( self::NAMED as $group ) {
			$this->assertFileDoesNotExist( $this->dirs[ $group ] . '/after-export-' . $group . '.txt' );
		}
		$this->assertStringNotContainsString( 'Not restored', self::said( $done ) );
		$this->assertStringContainsString( 'under another name', self::log_of( $done ) );
	}

	/**
	 * The backup of a site whose content directory is "app" in its WordPress directory: these files, the manifest
	 * naming the directory.
	 *
	 * @param array<string, string> $files Path => content.
	 */
	private function backup_of_app( array $files ): string {
		return $this->made_backup(
			$files,
			static function ( array $site ): array {
				$site['abspath']     = '/var/www/html/';
				$site['content_dir'] = '/var/www/html/app';
				return $site;
			}
		);
	}

	/**
	 * The files of the fixture's backup under the name "app".
	 *
	 * @return array<string, string>
	 */
	private static function app_files(): array {
		$files = array();
		foreach ( self::backup_files() as $path => $text ) {
			$files[ 'app/' . substr( $path, strlen( 'wp-content/' ) ) ] = $text;
		}
		return $files;
	}

	/**
	 * Where the file written as wp-content/uploads/… is among the backup's files: before the ones under the
	 * backup's own name, or after them.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public function data_as_written_first_or_last(): array {
		return array(
			'the path as written comes first' => array( true ),
			'the path as written comes last'  => array( false ),
		);
	}

	/**
	 * @dataProvider data_as_written_first_or_last
	 */
	public function test_a_group_under_both_names_fails_the_restore_before_anything_changes( bool $first ): void {
		// The uploads of a site whose uploads directory is outside its WordPress directory are written as
		// wp-content/uploads/…; a directory "uploads" left in its content directory as app/uploads/….
		$real  = array( 'wp-content/uploads/real.txt' => 'the uploads directory' );
		$base  = $this->backup_of_app( $first ? $real + self::app_files() : self::app_files() + $real );
		$trees = array();
		foreach ( $this->dirs as $group => $dir ) {
			$trees[ $group ] = self::tree( $dir );
		}
		$job = $this->restore( $base );
		$this->assertSame( Job::FAILED, $job->status, 'it fails: ' . $job->step . ' ' . wp_json_encode( $job->questions ) );
		$this->assertSame( RestoreFilesPreflightStep::ID, $job->step, 'in the files preflight: nothing is staged yet' );
		$this->assertStringContainsString( 'The backup holds files for the "uploads" group under two names', (string) $job->last_error );
		$this->assertStringContainsString( 'Make a new backup of the original site with this version of WP Checkpoint: it records each directory\'s files under one name', (string) $job->last_error );
		$this->assertStringContainsString( 'restore by hand', (string) $job->last_error );
		$this->assertSame( array(), $job->questions );
		foreach ( $this->dirs as $group => $dir ) {
			$this->assertSame( $trees[ $group ], self::tree( $dir ), $group . ' is as it was' );
		}
		// A retry reads the same backup and fails the same way.
		Plugin::instance()->job_actions()->retry( $job->id );
		$again = $this->drive( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::FAILED, $again->status );
		$this->assertStringContainsString( 'under two names', (string) $again->last_error );
	}

	public function test_a_backup_with_every_path_as_written_is_restored_although_its_manifest_names_another_content_directory(): void {
		// The control of the case above, with the test of the backup read under its own name: one spelling only.
		$base = $this->backup_of_app( self::backup_files() );
		$this->after_export();
		$job = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'nothing to ask about: ' . $job->last_error );
		$this->assertSame( 'app', RestoreFilesPreflightStep::staging( $this->work( $job ) )['prefix'], 'the control: the name is read from the manifest' );
		$this->swapped( $job );
		$this->assertFileExists( $this->dirs['uploads'] . '/2026/10/restored.txt' );
		$this->assertFileExists( $this->dirs['plugins'] . '/demo/demo.php' );
	}

	public function test_a_backup_whose_manifest_places_the_content_directory_under_wp_content_is_asked_about(): void {
		// Such a site's export writes every path under wp-content/app/…: as written they would all be other content
		// in an entry "app", the groups' files among them, and nothing would say so.
		$files = array();
		foreach ( self::backup_files() as $path => $text ) {
			$files[ 'wp-content/app/' . substr( $path, strlen( 'wp-content/' ) ) ] = $text;
		}
		$base   = $this->made_backup(
			$files,
			static function ( array $site ): array {
				$site['abspath']     = '/var/www/html/';
				$site['content_dir'] = '/var/www/html/wp-content/app';
				return $site;
			}
		);
		$before = self::tree( $this->dirs['other-content'] );
		$job    = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$staging = RestoreFilesPreflightStep::staging( $this->work( $job ) );
		$this->assertSame( '', $staging['prefix'], 'no path is read under another name' );
		$this->assertSame( 'app', $staging['apart'] );
		$expected = array_keys( $files );
		sort( $expected );
		$this->assertSame( $expected, $this->unmapped( $job ), 'every path is without a group: none is other content under "app"' );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$this->assertSame( $before, self::tree( $this->dirs['other-content'] ) );
		// The control: without the manifest saying so, the same paths are other content of the usual content directory.
		$plain = $this->restore( $this->made_backup( $files ) );
		$this->assertSame( array(), $this->unmapped( $plain ), 'the control: an entry "app" of wp-content is other content' );
	}

	public function test_an_answer_to_replace_is_not_kept_when_the_other_question_is_answered_stop(): void {
		$base = $this->made_backup(
			self::app_files(),
			static function ( array $site ): array {
				$site['abspath']     = '/var/www/html/';
				$site['content_dir'] = '/srv/app'; // Not in the WordPress directory: no path is read under another name.
				return $site;
			}
		);
		$job  = $this->restore( $base );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$stopped = $this->answered(
			$job,
			array(
				RestoreFilesPreflightStep::UNMAPPED_KIND => 'stop',
				RestoreFilesPreflightStep::EMPTY_KIND    => 'replace',
			)
		);
		$this->assertSame( Job::FAILED, $stopped->status );
		$this->assertSame( array(), (array) ( $stopped->options['answers'] ?? array() ), 'neither answer is kept' );
		Plugin::instance()->job_actions()->retry( $stopped->id );
		$again = $this->drive( Plugin::instance()->jobs()->find( $stopped->id ) );
		$this->assertSame( Job::PAUSED, $again->status, (string) $again->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $again ), 'both are asked again' );
	}

	/**
	 * A backup without a must-use plugin, restored into a site whose must-use plugins directory holds nothing: not
	 * asked about. $late is run when the final check starts on the site's directories.
	 *
	 * @param callable|null $late function(): void.
	 */
	private function restore_with_nothing_in_the_must_use_plugins( $late, bool $counted = false ): Job {
		$files = self::backup_files();
		unset( $files['wp-content/mu-plugins/restored-mu.php'] );
		$base = $this->made_backup( $files, null, $counted ? self::counted( $files ) : null );
		rename( $this->dirs['mu-plugins'] . '/live-mu.php', $this->sandbox . '/moved-away.php' );
		$this->check_more = array(
			'site_dirs' => function () use ( $late ): array {
				++$this->dir_reads;
				if ( null !== $late && 1 === $this->dir_reads ) {
					$late();
				}
				return $this->dirs;
			},
		);
		return $this->restore( $base );
	}

	/** @var int How often the final check read the site's directories. */
	private $dir_reads = 0;

	public function test_a_group_without_files_that_holds_something_by_the_final_check_is_not_swapped_and_a_retry_asks(): void {
		$job = $this->restore_with_nothing_in_the_must_use_plugins(
			function (): void {
				file_put_contents( $this->dirs['mu-plugins'] . '/late.php', '<?php // put there after the files preflight' );
			}
		);
		$this->assertGreaterThan( 0, $this->dir_reads, 'the control: the final check read the directories' );
		$this->assertSame( Job::FAILED, $job->status, 'refused: ' . $job->step . ' ' . wp_json_encode( $job->questions ) );
		$this->assertSame( SwapCheckStep::ID, $job->step );
		$this->assertNotSame( Job::FAILURE_FINAL, $job->failure_kind, 'a retry is offered' );
		$this->assertStringContainsString( 'The backup holds no file for the "mu-plugins" group', (string) $job->last_error );
		$this->assertStringContainsString( 'the site is as it was', (string) $job->last_error );
		$this->assertFileExists( $this->dirs['mu-plugins'] . '/late.php', 'nothing was swapped' );
		$this->assertFileExists( $this->dirs['plugins'] . '/live-plugin/live.php' );
		$this->assertFileDoesNotExist( $this->dirs['plugins'] . '/demo/demo.php' );
		// The retry starts the checks again, and the files preflight asks about the directory.
		Plugin::instance()->job_actions()->retry( $job->id );
		$again = $this->drive( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::PAUSED, $again->status, (string) $again->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND ), self::asked( $again ) );
		$this->assertSame( array( 'mu-plugins' ), $this->words( $again, RestoreFilesPreflightStep::EMPTY_KIND )['listed'] );
		$done = $this->swapped( $this->answered( $again, array( RestoreFilesPreflightStep::EMPTY_KIND => 'keep' ) ) );
		$this->assertFileExists( $this->dirs['mu-plugins'] . '/late.php' );
		$this->assertStringContainsString( 'as you chose: mu-plugins', self::said( $done ) );
	}

	public function test_a_group_without_files_whose_directory_cannot_be_listed_by_the_final_check_is_not_swapped(): void {
		// Something that is there and does not list: a file where the directory was (the tests run as root, which a
		// directory's mode does not keep from listing it).
		$job = $this->restore_with_nothing_in_the_must_use_plugins(
			function (): void {
				rename( $this->dirs['mu-plugins'], $this->sandbox . '/mu-plugins-as-it-was' );
				file_put_contents( $this->dirs['mu-plugins'], 'not a directory' );
				clearstatcache( true );
			}
		);
		$this->assertGreaterThan( 0, $this->dir_reads, 'the control: the final check read the directories' );
		$this->assertSame( Job::FAILED, $job->status, 'refused: ' . $job->step . ' ' . wp_json_encode( $job->questions ) );
		$this->assertSame( SwapCheckStep::ID, $job->step );
		$this->assertStringContainsString( 'The backup holds no file for the "mu-plugins" group', (string) $job->last_error );
		$this->assertStringContainsString( 'or cannot be listed', (string) $job->last_error );
		clearstatcache( true );
		$this->assertSame( 'not a directory', file_get_contents( $this->dirs['mu-plugins'] ), 'nothing was swapped' );
		$this->assertFileDoesNotExist( $this->dirs['plugins'] . '/demo/demo.php' );
	}

	public function test_a_group_without_files_that_still_holds_nothing_by_the_final_check_is_swapped(): void {
		$job = $this->restore_with_nothing_in_the_must_use_plugins( null );
		$this->assertGreaterThan( 0, $this->dir_reads, 'the control: the final check read the directories' );
		$this->assertSame( array( 'mu-plugins' ), RestoreFilesPreflightStep::staging( $this->work( $job ) )['unasked'], 'the group is recorded as one that was not asked about' );
		$this->swapped( $job );
	}

	/**
	 * The count of each group's files an export of a site in the default layout records for these files: counted
	 * here by the path as written, apart from the restore's own reading.
	 *
	 * @param array<string, string> $files Archive path => content.
	 * @return array<string, int>
	 */
	private static function counted( array $files ): array {
		$out = array_fill_keys( StagingLayout::GROUPS, 0 );
		foreach ( array_keys( $files ) as $path ) {
			$parts = explode( '/', (string) $path );
			++$out[ 'wp-content' === $parts[0] && count( $parts ) >= 3 && in_array( $parts[1], self::NAMED, true ) ? $parts[1] : 'other-content' ];
		}
		return $out;
	}

	/**
	 * What the manifest counts for each group, and what the restore's reading of the same archive's paths gives
	 * (StagingLayout::spelled() over the files index the restore extracted): the export's count against the
	 * restore's, each by its own code.
	 *
	 * @return array{0: array<string, int>|null, 1: array<string, int>} Declared, spelled ('' for no group).
	 */
	private function both_counts( Job $job ): array {
		$work     = $this->work( $job );
		$manifest = RestorePreflightStep::manifest( $work );
		$staging  = RestoreFilesPreflightStep::staging( $work, false );
		$layout   = new StagingLayout( $staging['groups'], 'a1b2c3d4e5f6', 7, str_repeat( '0', 32 ), array(), (string) $staging['prefix'] );
		$declared = $manifest->group_counts_declared();
		$spelled  = array_fill_keys( array_keys( (array) $declared ), 0 );
		$lines    = 0;
		foreach ( (array) file( RestoreVerifyStep::index_path( $work, $manifest->files_index() ), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
			$group             = $layout->spelled( (string) json_decode( (string) $line, true )['p'] );
			$spelled[ $group ] = ( $spelled[ $group ] ?? 0 ) + 1;
			++$lines;
		}
		$this->assertGreaterThan( 0, $lines, 'the files index was read' );
		$this->assertSame( $manifest->files_summary()['count'], $lines );
		return array( $declared, $spelled );
	}

	/**
	 * The files in a directory, the ones in $skip (entries of it) left out.
	 *
	 * @param string[] $skip Entries.
	 */
	private static function files_in( string $dir, array $skip = array() ): int {
		$count = 0;
		foreach ( self::tree( $dir ) as $relative => $what ) {
			if ( '<dir>' !== $what && ! in_array( explode( '/', str_replace( '\\', '/', (string) $relative ) )[0], $skip, true ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * The round trip in the default layout: the export counts each group's files by the directory it read them
	 * from, the restore reads each path's group from its spelling, and the two agree, group by group.
	 */
	public function test_an_export_counts_each_groups_files_and_the_restore_reads_the_same_counts_from_the_paths(): void {
		$on_disk = array();
		foreach ( self::NAMED as $group ) {
			$on_disk[ $group ] = self::files_in( $this->dirs[ $group ] );
		}
		$on_disk['other-content'] = self::files_in( $this->dirs['other-content'], self::NAMED );
		$base                     = $this->real_export();
		$manifest                 = Manifest::from_json( (string) file_get_contents( Plugin::instance()->directories()->backups() . '/' . $base . '.manifest.json' ) );
		$declared                 = $manifest->group_counts_declared();
		$this->assertNotNull( $declared, 'the manifest counts the groups\' files' );
		$this->assertSame( StagingLayout::GROUPS, array_values( array_intersect( StagingLayout::GROUPS, array_keys( $declared ) ) ), 'every group backed up has a count' );
		ksort( $on_disk );
		$sorted = $declared;
		ksort( $sorted );
		$this->assertSame( $on_disk, $sorted, 'the counts are of the files in each group\'s directory' );
		$this->assertGreaterThan( 0, $declared['mu-plugins'], 'the control: the groups have files' );
		$this->after_export();
		$job = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'nothing to ask about: ' . $job->last_error );
		list( $said, $spelled ) = $this->both_counts( $job );
		$this->assertSame( $declared, $said );
		$this->assertSame( $said, $spelled, 'the restore reads from the paths what the export counted' );
		$this->swapped( $job );
	}

	/**
	 * Layouts in which a group's directory is not at "wp-content/<group>" of the WordPress directory. An export
	 * writes each group's files under that path all the same (canonical paths), so each is a round trip like the
	 * default layout's. An archive of the versions that counted the files and still wrote the paths by where the
	 * directories were fails the restore before it stages anything; one without the counts is asked about (the
	 * tests of each layout above).
	 *
	 * @return array<string, array{0: string}>
	 */
	/**
	 * @return array<string, array{0: string}>
	 */
	public function data_content_directories_an_unmarked_backup_is_read_by(): array {
		return array(
			'inside WordPress under a name of its own' => array( '/var/www/html/app' ),
			'below wp-content'                         => array( '/var/www/html/wp-content/app' ),
		);
	}

	/**
	 * A backup whose manifest says its paths are canonical is read as written, whatever the manifest says the
	 * content directory was called: nothing is read under another name, and no entry is kept apart for it.
	 *
	 * @dataProvider data_content_directories_an_unmarked_backup_is_read_by
	 */
	public function test_a_backup_with_canonical_paths_is_read_as_written_whatever_its_site_called_the_content_directory( string $content_dir ): void {
		$files = self::backup_files() + array( 'wp-content/app/kept.txt' => 'other content in an entry named like the content directory' );
		$site  = static function ( array $site ) use ( $content_dir ): array {
			$site['abspath']     = '/var/www/html/';
			$site['content_dir'] = $content_dir;
			return $site;
		};
		$job   = $this->restore( $this->made_backup( $files, $site, self::counted( $files ), array(), true ) );
		$this->assertSame( array(), $job->questions, 'nothing to ask about: ' . $job->step . ' ' . $job->last_error );
		$staging = RestoreFilesPreflightStep::staging( $this->work( $job ) );
		$this->assertSame( '', $staging['prefix'] );
		$this->assertSame( '', $staging['apart'] );
		$this->assertSame( array(), $this->unmapped( $job ), 'every path has its group, the entry "app" as other content' );

		// The control: the same backup without the word is read by what its site called the content directory.
		$plain   = $this->restore( $this->made_backup( $files, $site ) );
		$reading = RestoreFilesPreflightStep::staging( $this->work( $plain ) );
		$this->assertNotSame( '', $reading['prefix'] . $reading['apart'], 'the control: read under the site\'s name, or with the entry kept apart' );
	}

	public function data_layouts_the_restore_reads_differently(): array {
		return array(
			'must-use plugins under a name of their own'        => array( 'my-mu' ),
			'plugins under a name of their own'                 => array( 'my-plugins' ),
			'the content directory inside WordPress as app'     => array( 'app' ),
			'uploads in the WordPress directory'                => array( 'files' ),
		);
	}

	/**
	 * Put the sandbox's site into one of the layouts of data_layouts_the_restore_reads_differently().
	 */
	private function laid_out( string $layout ): void {
		$content = $this->dirs['other-content'];
		if ( 'my-mu' === $layout ) {
			rename( $content . '/mu-plugins', $content . '/my-mu' );
			$this->dirs['mu-plugins'] = $content . '/my-mu';
		} elseif ( 'my-plugins' === $layout ) {
			rename( $content . '/plugins', $content . '/my-plugins' );
			$this->dirs['plugins'] = $content . '/my-plugins';
		} elseif ( 'app' === $layout ) {
			rename( $content, $this->sandbox . '/app' );
			foreach ( $this->dirs as $group => $dir ) {
				$this->dirs[ $group ] = $this->sandbox . '/app' . substr( $dir, strlen( $content ) );
			}
			$this->export_abspath = $this->sandbox;
		} else {
			rename( $this->dirs['uploads'], $this->sandbox . '/files' );
			$this->dirs['uploads'] = $this->sandbox . '/files';
			$this->export_abspath  = $this->sandbox;
		}
	}

	/**
	 * The round trip in each layout: the export writes every group's files under the group's own path and says so,
	 * the restore reads the same counts from the paths, asks nothing, and every directory is as it was when the
	 * backup was made.
	 *
	 * @dataProvider data_layouts_the_restore_reads_differently
	 */
	public function test_an_export_of_a_layout_of_its_own_is_restored_into_it_without_a_question( string $layout ): void {
		$this->laid_out( $layout );
		$trees = array();
		foreach ( $this->dirs as $group => $dir ) {
			$trees[ $group ] = self::tree( $dir );
		}
		$base     = $this->real_export();
		$manifest = Manifest::from_json( (string) file_get_contents( Plugin::instance()->directories()->backups() . '/' . $base . '.manifest.json' ) );
		$this->assertTrue( $manifest->canonical_layout(), 'the manifest says the paths are canonical' );
		$sources = $manifest->group_sources_declared();
		foreach ( self::NAMED as $group ) {
			$this->assertSame( rtrim( \WPCheckpoint\Support\Paths::normalize( (string) realpath( $this->dirs[ $group ] ) ), '/' ), rtrim( \WPCheckpoint\Support\Paths::normalize( (string) realpath( $sources[ $group ] ) ), '/' ), 'and where the site had ' . $group );
		}
		$this->after_export();
		$job = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'nothing to ask about: ' . $job->step . ' ' . $job->last_error );
		list( $declared, $spelled ) = $this->both_counts( $job );
		$this->assertNotNull( $declared );
		$this->assertSame( $declared, $spelled, 'the restore reads from the paths what the export counted' );
		$this->assertGreaterThan( 0, $declared['mu-plugins'], 'the control: the groups have files' );
		$this->swapped( $job );
		foreach ( self::NAMED as $group ) {
			// But this plugin's own directory, which a restore leaves the running one of in the plugins directory.
			$now = array_filter(
				self::tree( $this->dirs[ $group ] ),
				static function ( $relative ): bool {
					return 'wp-checkpoint' !== explode( '/', str_replace( '\\', '/', (string) $relative ) )[0];
				},
				ARRAY_FILTER_USE_KEY
			);
			$this->assertSame( $trees[ $group ], $now, $group . ' is as it was when the backup was made' );
			$this->assertFileDoesNotExist( $this->dirs[ $group ] . '/after-export-' . $group . '.txt' );
		}
	}

	/**
	 * @dataProvider data_layouts_the_restore_reads_differently
	 */
	public function test_an_archive_that_counts_its_files_with_paths_as_before_fails_the_restore_before_anything_changes( string $layout ): void {
		$this->laid_out( $layout );
		$base = $this->real_export( true, true );
		$this->after_export();
		$trees = array();
		foreach ( $this->dirs as $group => $dir ) {
			$trees[ $group ] = self::tree( $dir );
		}
		$job = $this->restore( $base );
		$this->assertSame( Job::FAILED, $job->status, 'it fails: ' . $job->step . ' ' . wp_json_encode( $job->questions ) );
		$this->assertSame( RestoreFilesPreflightStep::ID, $job->step, 'in the files preflight: nothing is staged yet' );
		$this->assertSame( array(), $job->questions );
		$this->assertStringContainsString( 'The backup records', (string) $job->last_error );
		$this->assertStringContainsString( 'it stopped before it changed anything', (string) $job->last_error );
		$this->assertStringContainsString( 'Restore by hand', (string) $job->last_error );
		foreach ( $this->dirs as $group => $dir ) {
			$this->assertSame( $trees[ $group ], self::tree( $dir ), $group . ' is as it was' );
		}
		// The archive's counts against the restore's reading of its paths: they differ (with canonical paths they
		// agree: the round trip above).
		list( $declared, $spelled ) = $this->both_counts( $job );
		$this->assertNotNull( $declared );
		$this->assertNotSame( $declared, $spelled );
		Plugin::instance()->job_actions()->retry( $job->id );
		$again = $this->drive( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::FAILED, $again->status, 'a retry reads the same backup and fails the same way' );
		$this->assertStringContainsString( 'The backup records', (string) $again->last_error );
	}

	public function test_a_backup_whose_counts_are_what_its_paths_say_is_restored_without_a_question(): void {
		$files = self::backup_files();
		$base  = $this->made_backup( $files, null, self::counted( $files ) );
		$this->after_export();
		$job = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'nothing to ask about: ' . $job->last_error );
		list( $declared, $spelled ) = $this->both_counts( $job );
		$this->assertSame( $declared, $spelled, 'the control: the counts are the paths\'' );
		$done = $this->swapped( $job );
		$this->assertFileExists( $this->dirs['mu-plugins'] . '/restored-mu.php' );
		$this->assertStringNotContainsString( 'Restored empty', self::said( $done ) );
	}

	/**
	 * A count that says something else than the archive's paths: one group's larger and another's smaller by as
	 * much, so that the manifest still adds up (one that does not is not read at all, see the next test).
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function data_counts_that_differ(): array {
		return array(
			'plugins larger, themes smaller'         => array( 'plugins', 'themes', 'The backup records 2 files for its "plugins" content group, and its paths spell 1 as files of that group.' ),
			'mu-plugins smaller, other-content larger' => array( 'other-content', 'mu-plugins', 'The backup records 0 files for its "mu-plugins" content group, and its paths spell 1 as files of that group.' ),
		);
	}

	/**
	 * @dataProvider data_counts_that_differ
	 */
	public function test_a_count_that_differs_from_the_backups_paths_fails_the_restore_before_anything_changes( string $more, string $less, string $says ): void {
		$files  = self::backup_files();
		$counts = self::counted( $files );
		++$counts[ $more ];
		--$counts[ $less ];
		$base = $this->made_backup( $files, null, $counts );
		$this->after_export();
		$trees = array();
		foreach ( $this->dirs as $group => $dir ) {
			$trees[ $group ] = self::tree( $dir );
		}
		$job = $this->restore( $base );
		$this->assertSame( Job::FAILED, $job->status, 'it fails: ' . $job->step . ' ' . wp_json_encode( $job->questions ) );
		$this->assertSame( RestoreFilesPreflightStep::ID, $job->step );
		$this->assertStringContainsString( $says, (string) $job->last_error );
		foreach ( $this->dirs as $group => $dir ) {
			$this->assertSame( $trees[ $group ], self::tree( $dir ), $group . ' is as it was' );
		}
	}

	public function test_a_manifest_whose_counts_do_not_add_up_is_not_restored_from(): void {
		$files  = self::backup_files();
		$counts = self::counted( $files );
		++$counts['uploads'];
		$base   = $this->made_backup( $files, null, $counts );
		$before = self::tree( $this->dirs['other-content'] );
		$job    = $this->restore( $base );
		$this->assertSame( Job::FAILED, $job->status, 'it fails: ' . $job->step . ' ' . wp_json_encode( $job->questions ) );
		$this->assertSame( RestoreVerifyStep::ID, $job->step, 'where a manifest that cannot be read is refused: before anything of the restore' );
		$this->assertStringContainsString( 'This backup cannot be restored', (string) $job->last_error );
		$this->assertStringContainsString( 'files.groups', self::log_of( $job ) . ' ' . $job->last_error, 'the field is named' );
		$this->assertSame( $before, self::tree( $this->dirs['other-content'] ) );
	}

	/**
	 * A group's files written as other content, and the group's directory on this site empty: an archive without
	 * the counts is restored without a word (nothing is there to lose, so nothing is asked). With the counts the
	 * export says the group had a file, the paths say it has none, and the restore fails.
	 */
	public function test_a_groups_files_spelled_as_other_content_fail_the_restore_although_its_directory_is_empty(): void {
		$files = array();
		foreach ( self::backup_files() as $path => $text ) {
			$files[ 0 === strpos( $path, 'wp-content/mu-plugins/' ) ? 'wp-content/my-mu/' . substr( $path, strlen( 'wp-content/mu-plugins/' ) ) : $path ] = $text;
		}
		// As the export of that site counts: the file is of the must-use plugins, whose directory it is in.
		$counts = self::counted( self::backup_files() );
		rename( $this->dirs['mu-plugins'] . '/live-mu.php', $this->sandbox . '/moved-away.php' );
		$plain = $this->restore( $this->made_backup( $files ) );
		$this->assertSame( array(), $plain->questions, 'the control: without the counts nothing is asked' );
		$this->assertSame( SwapStep::ID, $plain->step, 'the control: without the counts the restore goes on: ' . $plain->last_error );
		Plugin::instance()->job_actions()->cancel( $plain->id );
		$this->drive( Plugin::instance()->jobs()->find( $plain->id ) );
		$this->swap_job = null;

		$job = $this->restore( $this->made_backup( $files, null, $counts ) );
		$this->assertSame( Job::FAILED, $job->status, 'it fails: ' . $job->step . ' ' . wp_json_encode( $job->questions ) );
		$this->assertSame( RestoreFilesPreflightStep::ID, $job->step );
		$this->assertStringContainsString( 'The backup records 1 files for its "mu-plugins" content group, and its paths spell 0 as files of that group.', (string) $job->last_error );
		$this->assertSame( array(), self::tree( $this->dirs['mu-plugins'] ), 'nothing was changed' );
		$this->assertFileDoesNotExist( $this->dirs['other-content'] . '/my-mu' );
	}

	/**
	 * A group the manifest counts no file for, while its directory on this site holds some: the backup has the
	 * group empty, the directory is replaced by an empty one without a question, and the restore says so when it
	 * ends. (Without the count it is asked about: the tests above.)
	 */
	public function test_a_group_the_manifest_counts_no_file_for_is_replaced_by_an_empty_directory_and_the_restore_says_so(): void {
		$files = self::backup_files();
		unset( $files['wp-content/mu-plugins/restored-mu.php'] );
		$counts = self::counted( $files );
		$this->assertSame( 0, $counts['mu-plugins'] );
		$base = $this->made_backup( $files, null, $counts );
		$this->after_export();
		$this->assertNotSame( array(), self::tree( $this->dirs['mu-plugins'] ), 'the control: the directory holds something' );
		$job = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'not asked about: ' . $job->last_error );
		$staging = RestoreFilesPreflightStep::staging( $this->work( $job ) );
		$this->assertContains( 'mu-plugins', $staging['staged'] );
		$this->assertSame( array(), $staging['kept'] );
		$this->assertSame( array(), $staging['unasked'], 'not a group the final check looks at again' );
		$done = $this->swapped( $job );
		$this->assertSame( array(), self::tree( $this->dirs['mu-plugins'] ), 'as the backup has it: empty' );
		$this->assertStringContainsString( 'Restored empty, as in the backup, whose site had them empty: mu-plugins (what they held before was replaced).', self::said( $done ) );
		$this->assertStringNotContainsString( 'Not restored', self::said( $done ) );
		$this->assertStringContainsString( 'the backup\'s manifest counts no file for it', self::log_of( $done ) );
	}

	/**
	 * A restore an earlier version paused on the question about such a group, answered "keep" after the update:
	 * this version would not ask, and the answer stands.
	 */
	public function test_an_answer_to_keep_a_group_given_to_an_earlier_versions_question_stands(): void {
		$files = self::backup_files();
		unset( $files['wp-content/mu-plugins/restored-mu.php'] );
		$base   = $this->made_backup( $files, null, self::counted( $files ) );
		$before = self::tree( $this->dirs['mu-plugins'] );
		$this->assertNotSame( array(), $before );
		$id  = RestoreFilesPreflightStep::EMPTY_QUESTION . '_' . substr( hash( 'sha256', 'mu-plugins' ), 0, 16 );
		$job = $this->restore( $base, array( 'answers' => array( $id => 'keep' ) ) );
		$this->assertSame( array(), $job->questions, (string) $job->last_error );
		$staging = RestoreFilesPreflightStep::staging( $this->work( $job ) );
		$this->assertSame( array( 'mu-plugins' ), $staging['kept'] );
		$done = $this->swapped( $job );
		$this->assertSame( $before, self::tree( $this->dirs['mu-plugins'] ), 'the directory is as it was' );
		$this->assertStringContainsString( 'as you chose: mu-plugins', self::said( $done ) );
		$this->assertStringNotContainsString( 'Restored empty', self::said( $done ) );
	}

	/**
	 * A count of no file says the group was empty only where the backup read its directory and found no entry. Of
	 * a directory that was not there, or that the backup does not say it read, the question is asked as for a
	 * backup without the counts: keep first, and an unattended restore fails.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function data_states_that_do_not_say_the_group_was_empty(): array {
		return array(
			'the directory was not there' => array( 'absent', 'The site the backup was made on did not have 1 of them' ),
			'the directory was not read'  => array( 'unread', 'Of 1 of them the backup holds no file and does not say what the directory held when it was made' ),
			'it had entries and none of its files was archived' => array( 'not-archived', 'Of 1 of them the backup holds no file although the directory was read and was not empty when the backup was made' ),
			'a state of a later version'  => array( 'half-read', 'Of 1 of them the backup says something this version of WP Checkpoint does not understand' ),
		);
	}

	/**
	 * @dataProvider data_states_that_do_not_say_the_group_was_empty
	 */
	public function test_a_group_without_files_that_the_backup_does_not_say_was_empty_is_asked_about( string $state, string $says ): void {
		$files = self::backup_files();
		unset( $files['wp-content/mu-plugins/restored-mu.php'] );
		$base = $this->made_backup( $files, null, self::counted( $files ), array( 'mu-plugins' => $state ) );
		$this->after_export();
		$before = self::tree( $this->dirs['mu-plugins'] );
		$job    = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->step . ' ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND ), self::asked( $job ) );
		$this->assertSame( array( 'keep', 'replace' ), $this->question( $job, RestoreFilesPreflightStep::EMPTY_KIND )['choices'], 'keep comes first' );
		$words = $this->words( $job, RestoreFilesPreflightStep::EMPTY_KIND );
		$this->assertSame( array( 'mu-plugins' ), $words['listed'] );
		$this->assertStringContainsString( $says, $words['text'] );
		// What replacing does, said in the question (the question about missing paths does not count this group).
		$this->assertStringContainsString( 'Replace: put an empty directory in its place; what is there now is moved aside, and comes back only if the restore is undone.', $words['text'] );
		$this->assertStringNotContainsString( 'absent' === $state ? 'did not find the directory empty' : 'did not have', $words['text'], 'and not the words of the other state' );
		$this->assertSame( $before, self::tree( $this->dirs['mu-plugins'] ), 'nothing was changed before the answer' );
		$done = $this->swapped( $this->answered( $job, array( RestoreFilesPreflightStep::EMPTY_KIND => 'keep' ) ) );
		$this->assertSame( $before, self::tree( $this->dirs['mu-plugins'] ), 'kept' );
		$this->assertStringContainsString( 'as you chose: mu-plugins', self::said( $done ) );
		$this->assertStringNotContainsString( 'Restored empty', self::said( $done ) );

		// Unattended, nobody would answer: it fails, and nothing is changed.
		$after = self::tree( $this->dirs['other-content'] );
		$alone = $this->restore(
			$base,
			array(
				'unattended' => true,
				'policy'     => array(
					'uncertain_tables'        => 'exclude',
					'shared_tables'           => 'exclude',
					LinkedTargets::POLICY_KEY => 'swap',
					'unverified'              => 'keep',
				),
			)
		);
		$this->assertSame( Job::FAILED, $alone->status, 'nobody would answer' );
		$this->assertStringContainsString( 'whether to keep or replace the content directories', (string) $alone->last_error );
		$this->assertSame( $after, self::tree( $this->dirs['other-content'] ) );
	}

	/**
	 * A group whose directory was empty when the files preflight looked, and of which the backup does not say it
	 * was empty: the final check looks at it again, as for a backup without the counts.
	 */
	public function test_a_group_the_backup_did_not_read_is_looked_at_again_by_the_final_check(): void {
		$files = self::backup_files();
		unset( $files['wp-content/mu-plugins/restored-mu.php'] );
		$base = $this->made_backup( $files, null, self::counted( $files ), array( 'mu-plugins' => 'unread' ) );
		rename( $this->dirs['mu-plugins'] . '/live-mu.php', $this->sandbox . '/moved-away.php' );
		$this->check_more = array(
			'site_dirs' => function (): array {
				if ( 1 === ++$this->dir_reads ) {
					file_put_contents( $this->dirs['mu-plugins'] . '/late.php', '<?php // put there after the files preflight' );
				}
				return $this->dirs;
			},
		);
		$job              = $this->restore( $base );
		$this->assertGreaterThan( 0, $this->dir_reads, 'the control: the final check read the directories' );
		$this->assertSame( Job::FAILED, $job->status, 'refused: ' . $job->step . ' ' . wp_json_encode( $job->questions ) );
		$this->assertSame( SwapCheckStep::ID, $job->step );
		$this->assertFileExists( $this->dirs['mu-plugins'] . '/late.php', 'nothing was swapped' );
	}

	/**
	 * Real exports in which a group gets no file although the site has its files: the backup's count for it is 0,
	 * and it must not say the group was empty. Each is restored onto the site in its default layout, where the
	 * group's directory holds files: the restore asks, and does not put an empty directory there on its own.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string|null}>
	 */
	public function data_exports_that_did_not_read_a_group(): array {
		return array(
			'its directory is a link the scan refuses'      => array( 'refused', 'unread', 'refused-root' ),
			'a file is where its directory should be'       => array( 'file', 'unread', 'not-a-directory' ),
			'its directory is another group\'s directory'   => array( 'merged', 'unread', 'merged' ),
			'its directory holds a directory and no file'   => array( 'dirs-only', 'not-archived', null ),
			'its directory is not there'                    => array( 'gone', 'absent', null ),
		);
	}

	/**
	 * @dataProvider data_exports_that_did_not_read_a_group
	 */
	public function test_an_export_that_did_not_read_a_group_does_not_let_the_restore_empty_it_unasked( string $how, string $state, $reason ): void {
		$content = $this->dirs['other-content'];
		$mu      = $content . '/mu-plugins';
		rename( $mu, $this->sandbox . '/mu-as-it-is' );
		if ( 'refused' === $how ) {
			symlink( '/', $mu ); // The root of the file system: no scan follows it.
		} elseif ( 'file' === $how ) {
			file_put_contents( $mu, 'not a directory' );
		} elseif ( 'merged' === $how ) {
			$this->dirs['mu-plugins'] = $this->dirs['uploads'];
		} elseif ( 'dirs-only' === $how ) {
			mkdir( $mu . '/kept-empty', 0755, true );
		}
		$base     = $this->real_export();
		$manifest = Manifest::from_json( (string) file_get_contents( Plugin::instance()->directories()->backups() . '/' . $base . '.manifest.json' ) );
		$this->assertSame( 0, $manifest->group_counts_declared()['mu-plugins'] ?? null, 'the backup has no file of the group' );
		$this->assertSame( $state, $manifest->group_states_declared()['mu-plugins'] ?? null, 'and says what it knows of it' );
		$this->assertSame( $reason, $manifest->group_reasons_declared()['mu-plugins'] ?? null, 'and why it was not read' );
		$this->assertSame( 'listed', $manifest->group_states_declared()['uploads'] ?? null, 'the control: a group it read' );
		// The site the backup is restored onto: the default layout, the group's directory with its files.
		clearstatcache( true );
		if ( is_link( $mu ) || is_file( $mu ) ) {
			rename( $mu, $this->sandbox . '/in-its-place-at-the-export' );
		} elseif ( is_dir( $mu ) ) {
			rename( $mu, $this->sandbox . '/dir-at-the-export' );
		}
		rename( $this->sandbox . '/mu-as-it-is', $mu );
		$this->dirs['mu-plugins'] = $mu;
		$this->after_export();
		$before = self::tree( $mu );
		$this->assertNotSame( array(), $before, 'the control: the directory holds files' );
		$job = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->step . ' ' . $job->status . ' ' . $job->last_error );
		$this->assertContains( RestoreFilesPreflightStep::EMPTY_KIND, self::asked( $job ) );
		$this->assertSame( array( 'mu-plugins' ), $this->words( $job, RestoreFilesPreflightStep::EMPTY_KIND )['listed'] );
		$this->assertSame( $before, self::tree( $mu ), 'nothing was changed' );
		Plugin::instance()->job_actions()->cancel( $job->id );
		$this->drive( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( $before, self::tree( $mu ) );
	}

	/**
	 * The other side: a group whose directory the export read and found without an entry. The backup says so, and
	 * the restore puts an empty directory there without a question.
	 */
	public function test_an_export_of_a_group_with_an_empty_directory_says_so_and_the_restore_empties_it_unasked(): void {
		$mu = $this->dirs['mu-plugins'];
		rename( $mu . '/live-mu.php', $this->sandbox . '/moved-away.php' );
		$this->assertSame( array(), self::tree( $mu ), 'the control: the directory is empty at the export' );
		$base     = $this->real_export();
		$manifest = Manifest::from_json( (string) file_get_contents( Plugin::instance()->directories()->backups() . '/' . $base . '.manifest.json' ) );
		$this->assertSame( 0, $manifest->group_counts_declared()['mu-plugins'] ?? null );
		$this->assertSame( 'listed', $manifest->group_states_declared()['mu-plugins'] ?? null );
		$this->after_export();
		$job = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'not asked about: ' . $job->last_error );
		$done = $this->swapped( $job );
		$this->assertSame( array(), self::tree( $mu ), 'as the backup has it: empty' );
		$this->assertStringContainsString( 'Restored empty, as in the backup, whose site had them empty: mu-plugins (what they held before was replaced).', self::said( $done ) );
	}

	/**
	 * The plugins directory is not empty after a restore (this plugin's own copy is staged into it), so the
	 * restore does not say it was restored empty.
	 */
	public function test_a_plugins_group_the_backup_found_empty_is_not_called_restored_empty(): void {
		$files = self::backup_files();
		unset( $files['wp-content/plugins/demo/demo.php'] );
		$base = $this->made_backup( $files, null, self::counted( $files ) );
		$job  = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'not asked about: ' . $job->last_error );
		$done = $this->swapped( $job );
		$this->assertFileDoesNotExist( $this->dirs['plugins'] . '/live-plugin/live.php', 'what it held was replaced' );
		$this->assertStringContainsString( 'The plugins directory holds WP Checkpoint only: the backup, whose site had no plugin in it, has no file for it (what it held before was replaced).', self::said( $done ) );
		$this->assertStringNotContainsString( 'Restored empty', self::said( $done ) );
	}

	public function test_a_group_the_manifest_counts_no_file_for_is_swapped_whatever_its_directory_holds_by_the_final_check(): void {
		$job = $this->restore_with_nothing_in_the_must_use_plugins(
			function (): void {
				file_put_contents( $this->dirs['mu-plugins'] . '/late.php', '<?php // put there after the files preflight' );
			},
			true
		);
		$this->assertGreaterThan( 0, $this->dir_reads, 'the control: the final check read the directories' );
		$done = $this->swapped( $job );
		$this->assertFileDoesNotExist( $this->dirs['mu-plugins'] . '/late.php', 'the backup has the group empty' );
		// Its directory held nothing when the files preflight looked: nothing was replaced that the restore could name.
		$this->assertStringNotContainsString( 'Restored empty', self::said( $done ) );
	}

	/**
	 * The counts are compared with the backup's spelling, not with where a path can go on this site: an entry of
	 * the content directory that is a link to a group's directory here is left out and asked about as before.
	 */
	public function test_a_path_left_out_for_what_this_site_is_does_not_count_against_the_manifest(): void {
		$content = $this->dirs['other-content'];
		if ( file_exists( $content . '/languages' ) ) {
			rename( $content . '/languages', $this->sandbox . '/languages-as-it-was' );
		}
		symlink( $this->dirs['mu-plugins'], $content . '/languages' );
		// Two files in the entry: it is left out from its first path on, and both are counted by their spelling.
		$files = self::backup_files() + array( 'wp-content/languages/second.mo' => 'another' );
		$base  = $this->made_backup( $files, null, self::counted( $files ) );
		$job   = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$this->assertSame( array( 'wp-content/languages/restored.mo', 'wp-content/languages/second.mo' ), $this->unmapped( $job ) );
		list( $declared, $spelled ) = $this->both_counts( $job );
		$this->assertSame( $declared, $spelled );
		Plugin::instance()->job_actions()->cancel( $job->id );
		$this->drive( Plugin::instance()->jobs()->find( $job->id ) );
	}

	/**
	 * A restore an earlier version left in the files preflight (its cursor without what this version counts) reads
	 * the index again from its start, and so compares the counts, notes the entries of the content directory the
	 * manifest's lists of paths not held are under, and judges those paths.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function data_cursors_of_an_earlier_version(): array {
		return array(
			'in the index phase, without the counts by spelling' => array( 'spelled', true ),
			'past the index phase, without the comparison'       => array( 'counted', false ),
			'in the index phase, without the entries noted'      => array( 'tops', true ),
			'past the index phase, without the entries noted'    => array( 'tops', false ),
			'at the questions, without the paths not held judged' => array( 'missing', false ),
		);
	}

	/**
	 * @dataProvider data_cursors_of_an_earlier_version
	 *
	 * @param string $key The key the earlier version's cursor does not have.
	 * @param bool   $die Whether the run is stopped in the index phase (else at the questions of the space phase).
	 */
	public function test_a_cursor_an_earlier_version_wrote_reads_the_index_again_and_compares_the_counts( string $key, bool $die ): void {
		global $wpdb;
		$files                       = self::backup_files();
		$ended                       = 0;
		$this->files_preflight_parts = array(
			'at' => static function ( string $point ) use ( &$ended, $die ): void {
				if ( 'entries' === $point && 1 === ++$ended && $die ) {
					throw new \RuntimeException( 'simulated: the run is killed here' );
				}
			},
		);
		if ( ! $die ) {
			// Stopped past the index phase: a question (an entry that is a link to a group's directory here).
			$content = $this->dirs['other-content'];
			if ( file_exists( $content . '/languages' ) ) {
				rename( $content . '/languages', $this->sandbox . '/languages-as-it-was' );
			}
			symlink( $this->dirs['mu-plugins'], $content . '/languages' );
		}
		$job = $this->restore( $this->made_backup( $files, null, self::counted( $files ) ) );
		$this->assertSame( 1, $ended, 'the control: the index phase ended once' );
		$this->assertSame( $die ? 'index' : 'space', $job->cursor['phase'] ?? '', $job->status . ' ' . $job->last_error );
		$this->assertArrayHasKey( $key, $job->cursor, 'the control: this version\'s cursor has it' );
		$cursor = $job->cursor;
		unset( $cursor[ $key ] );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . JobRepository::table() . ' SET cursor_json = %s WHERE id = %d', wp_json_encode( $cursor ), $job->id ) );
		$wpdb->query( 'COMMIT' );
		if ( $die ) {
			Plugin::instance()->job_actions()->retry( $job->id );
			$job = $this->drive( Plugin::instance()->jobs()->find( $job->id ) );
		} else {
			$job = $this->answered( Plugin::instance()->jobs()->find( $job->id ), array( RestoreFilesPreflightStep::UNMAPPED_KIND => 'skip' ) );
		}
		$this->assertSame( SwapStep::ID, $job->step, $job->status . ' ' . $job->last_error . ' ' . wp_json_encode( $job->questions ) );
		$this->assertSame( 2, $ended, 'the index was read again to its end' );
	}

	/**
	 * Manifest values that must not be used to read the backup's paths differently: site.abspath, site.content_dir.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function data_values_not_to_be_used(): array {
		return array(
			'a dot-dot segment in the WordPress directory' => array( '/var/www/other/../html/', '/var/www/html/app' ),
			'a dot-dot segment in the content directory'   => array( '/var/www/html/', '/var/www/html/x/../app' ),
			'a dot segment'                                => array( '/var/www/html/', '/var/www/html/./app' ),
			'neither inside the other'                     => array( '/var/www/html/', '/var/www/shared/app' ),
			'the content directory somewhere else'         => array( '/var/www/html/', '/srv/app' ),
			'the WordPress directory inside the content'   => array( '/var/www/html/app/core/', '/var/www/html/app' ),
			'backslashes'                                  => array( 'C:\\www\\', 'C:\\www\\app' ),
			'a name that starts with wp-content'           => array( '/var/www/html/', '/var/www/html/wp-content/app' ),
			'relative paths'                               => array( 'www/', 'www/app' ),
		);
	}

	/**
	 * @dataProvider data_values_not_to_be_used
	 */
	public function test_manifest_values_that_are_not_canonical_or_not_one_inside_the_other_read_no_path_differently( string $abspath, string $content ): void {
		$files = array();
		foreach ( self::backup_files() as $path => $text ) {
			$files[ 'app/' . substr( $path, strlen( 'wp-content/' ) ) ] = $text;
		}
		$base   = $this->made_backup(
			$files,
			static function ( array $site ) use ( $abspath, $content ): array {
				$site['abspath']     = $abspath;
				$site['content_dir'] = $content;
				return $site;
			}
		);
		$before = self::tree( $this->dirs['other-content'] );
		$job    = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( '', RestoreFilesPreflightStep::staging( $this->work( $job ) )['prefix'] );
		$expected = array_keys( $files );
		sort( $expected );
		$this->assertSame( $expected, $this->unmapped( $job ), 'every path is without a group: none was read under another name' );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$this->assertSame( $before, self::tree( $this->dirs['other-content'] ) );
	}

	public function test_uploads_in_the_wordpress_directory_are_asked_about_and_kept(): void {
		rename( $this->dirs['uploads'], $this->sandbox . '/files' );
		$this->dirs['uploads'] = $this->sandbox . '/files';
		$this->export_abspath  = $this->sandbox;
		$base                  = $this->real_export( false ); // An archive written before the counts: with them, the restore fails (below).
		$this->after_export();
		$before = self::tree( $this->sandbox . '/files' );
		$job    = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$this->assertSame( array( 'files/live.txt' ), $this->unmapped( $job ) );
		$this->assertSame( array( 'uploads' ), $this->words( $job, RestoreFilesPreflightStep::EMPTY_KIND )['listed'] );
		$done = $this->swapped(
			$this->answered(
				$job,
				array(
					RestoreFilesPreflightStep::UNMAPPED_KIND => 'skip',
					RestoreFilesPreflightStep::EMPTY_KIND    => 'keep',
				)
			)
		);
		$this->assertSame( $before, self::tree( $this->sandbox . '/files' ), 'the uploads are as they were' );
		$this->assertStringContainsString( 'as you chose: uploads', self::said( $done ) );
	}

	public function test_an_unattended_restore_fails_on_either_question_and_changes_nothing(): void {
		$content = $this->dirs['other-content'];
		$policy  = array(
			'uncertain_tables'        => 'exclude',
			'shared_tables'           => 'exclude',
			LinkedTargets::POLICY_KEY => 'swap',
			'unverified'              => 'keep',
		);
		// Paths without a group only: the must-use plugins of the backup under a name the site keeps other things under.
		$files = self::backup_files();
		$files['outside-the-content-directory.txt'] = 'x';
		$base                                       = $this->made_backup( $files );
		$before                                     = self::tree( $content );
		$job                                        = $this->restore(
			$base,
			array(
				'unattended' => true,
				'policy'     => $policy,
			)
		);
		$this->assertSame( Job::FAILED, $job->status, 'nobody would answer' );
		$this->assertSame( array(), $job->questions );
		$this->assertStringContainsString( 'This restore runs unattended, and it came to a decision only a person can make: whether to go on without the paths of the backup that belong to none of this site\'s content directories', (string) $job->last_error );
		$this->assertSame( $before, self::tree( $content ) );
		$asked = $this->restore( $base, array( 'policy' => $policy ) );
		$this->assertSame( Job::PAUSED, $asked->status, 'the control: attended under the same policy, it is asked' );
		$this->assertSame( array( RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $asked ) );
		Plugin::instance()->job_actions()->cancel( $asked->id );

		// A group without files only.
		$files = self::backup_files();
		unset( $files['wp-content/mu-plugins/restored-mu.php'] );
		$base = $this->made_backup( $files );
		$job  = $this->restore(
			$base,
			array(
				'unattended' => true,
				'policy'     => $policy,
			)
		);
		$this->assertSame( Job::FAILED, $job->status, 'nobody would answer' );
		$this->assertStringContainsString( 'whether to keep or replace the content directories the backup lists no file for while this site\'s hold files', (string) $job->last_error );
		$this->assertSame( $before, self::tree( $content ) );
	}

	/**
	 * What the restore would leave missing of the paths below: the ones this site has, in a directory the restore
	 * replaces (in the manifest's order: unread, left out, not held).
	 */
	const MISSING = array( 'wp-content/uploads/live.txt', 'wp-content/languages/live.mo', 'wp-content/plugins/live-plugin/live.php' );

	/**
	 * The manifest's lists of entries not in a backup of backup_files(): MISSING, and one of each kind that is not
	 * missing after the restore.
	 *
	 * @return array<string, array>
	 */
	private static function lists_with_missing(): array {
		return array(
			// Not missing: this site does not have it.
			'unread'   => array( array( 'wp-content/uploads/live.txt', 'wp-content/uploads/never-there.txt' ) ),
			// Not missing: the backup has nothing of the entry of the content directory it is, which the swap leaves as it is.
			'left_out' => array( array( 'wp-content/languages/live.mo', 'wp-content/live-only.txt' ) ),
			// Not missing: a drop-in, which the swap never replaces.
			'not_held' => array( array( 'wp-content/object-cache.php', 'wp-content/plugins/live-plugin/live.php' ) ),
		);
	}

	/**
	 * A content directory as tree() gives it, keyed by archive path.
	 *
	 * @return array<string, string>
	 */
	private function archive_tree(): array {
		$out = array();
		foreach ( self::tree( $this->dirs['other-content'] ) as $relative => $content ) {
			$out[ 'wp-content/' . str_replace( '\\', '/', (string) $relative ) ] = $content;
		}
		return $out;
	}

	public function test_files_this_site_has_that_the_backup_does_not_hold_are_asked_about_and_continue_restores_without_them(): void {
		$files = self::backup_files();
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, self::lists_with_missing() );
		$tree  = $this->archive_tree();
		foreach ( self::MISSING as $path ) {
			$this->assertArrayHasKey( $path, $tree, 'the control: this site has it' );
		}
		$job = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->step . ' ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::MISSING_KIND ), self::asked( $job ) );
		$question = $this->question( $job, RestoreFilesPreflightStep::MISSING_KIND );
		$this->assertSame( count( self::MISSING ), $question['count'] );
		$this->assertSame( array( 'continue', 'stop' ), $question['choices'] );
		$words = $this->words( $job, RestoreFilesPreflightStep::MISSING_KIND );
		$this->assertSame( self::MISSING, $words['listed'], 'as the terminal and the admin page show it' );
		$this->assertStringContainsString( '3 files and directories would be missing after the restore (' . MissingPaths::named( 3 ) . ')', $words['text'], 'what can be told of them, as everywhere else' );
		$this->assertStringNotContainsString( 'may be missing', $words['text'], 'the manifest names them all' );
		$this->assertStringContainsString( 'of a kind a backup does not hold (' . NotHeldKinds::text() . ')', $words['text'], 'the kinds as everywhere else' );
		$this->assertStringContainsString( 'Of the 3 the backup names, the first are listed below', $words['text'], 'the control: listed, it says so' );
		$this->assertSame( $tree, $this->archive_tree(), 'nothing of the site was changed before the answer' );

		$done  = $this->swapped( $this->answered( $job, array( RestoreFilesPreflightStep::MISSING_KIND => 'continue' ) ) );
		$after = $this->archive_tree();
		foreach ( self::MISSING as $path ) {
			$this->assertArrayNotHasKey( $path, $after, 'missing after the restore, as it said' );
		}
		$this->assertSame( 'only the live site has this', $after['wp-content/live-only.txt'] ?? null, 'not counted, and still there' );
		$this->assertSame( "<?php\n// live drop-in\n", $after['wp-content/object-cache.php'] ?? null, 'not counted, and still there' );
		$this->assertSame( 'restored upload', $after['wp-content/uploads/2026/10/restored.txt'] ?? null, 'the backup is restored' );
		$this->assertStringContainsString( 'Paths the backup does not hold are missing after the restore, as chosen, ' . MissingPaths::ENGLISH_BOTH . ':', self::log_of( $done ) );
	}

	public function test_files_this_site_has_that_the_backup_does_not_hold_and_stop_stops_before_anything_changes(): void {
		$files = self::backup_files();
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, self::lists_with_missing() );
		$tree  = $this->archive_tree();
		$job   = $this->restore( $base );
		$this->assertSame( array( RestoreFilesPreflightStep::MISSING_KIND ), self::asked( $job ), 'it asks: ' . $job->last_error );
		$this->assertNotSame( array(), $this->words( $job, RestoreFilesPreflightStep::MISSING_KIND )['listed'], 'the control: listed while its work file is there' );
		// The question's work file no longer readable (another run, another storage directory): no list, and none promised.
		file_put_contents( RestoreFiles::path( $this->work( $job ), RestoreFiles::MISSING_ASKED ), 'not what was written' );
		$words = $this->words( $job, RestoreFilesPreflightStep::MISSING_KIND );
		$this->assertSame( array(), $words['listed'] );
		$this->assertStringContainsString( '3 files and directories would be missing after the restore (' . MissingPaths::named( 3 ) . ')', $words['text'] );
		$this->assertStringNotContainsString( 'listed below', $words['text'] );
		$stopped = $this->answered( $job, array( RestoreFilesPreflightStep::MISSING_KIND => 'stop' ) );
		$this->assertSame( Job::FAILED, $stopped->status );
		$this->assertStringContainsString( 'The restore was stopped because paths would or may be missing after it, ' . MissingPaths::ENGLISH_BOTH . ': the backup does not hold them, and the restore replaces the directories they are in.', (string) $stopped->last_error );
		$this->assertSame( $tree, $this->archive_tree(), 'nothing of the site was changed' );
	}

	public function test_an_unattended_restore_fails_where_files_this_site_has_would_be_missing_and_changes_nothing(): void {
		$policy = array(
			'uncertain_tables'        => 'exclude',
			'shared_tables'           => 'exclude',
			LinkedTargets::POLICY_KEY => 'swap',
			'unverified'              => 'keep',
		);
		$files  = self::backup_files();
		$base   = $this->made_backup( $files, null, self::counted( $files ), array(), true, self::lists_with_missing() );
		$tree   = $this->archive_tree();
		$job    = $this->restore(
			$base,
			array(
				'unattended' => true,
				'policy'     => $policy,
			)
		);
		$this->assertSame( Job::FAILED, $job->status, 'nobody would answer' );
		$this->assertSame( array(), $job->questions );
		$this->assertStringContainsString( 'This restore runs unattended, and it came to a decision only a person can make: whether to go on although files and directories would or may be missing after the restore, ' . MissingPaths::ENGLISH_BOTH, (string) $job->last_error );
		$this->assertSame( $tree, $this->archive_tree(), 'nothing of the site was changed' );

		// The control: the same backup, its manifest naming nothing it does not hold, goes on to the swap.
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, array() );
		$whole = $this->restore(
			$base,
			array(
				'unattended' => true,
				'policy'     => $policy,
			)
		);
		$this->assertSame( SwapStep::ID, $whole->step, 'it goes on: ' . $whole->status . ' ' . $whole->last_error );
		$this->assertNotSame( Job::FAILED, $whole->status );
		Plugin::instance()->job_actions()->cancel( $whole->id );
	}

	/**
	 * The options of a restore nobody attends, with or without RestoreJob::ACCEPT_NOT_HELD.
	 *
	 * @return array<string, mixed>
	 */
	private static function unattended( bool $accept ): array {
		$options = array(
			'unattended' => true,
			'policy'     => array(
				'uncertain_tables'        => 'exclude',
				'shared_tables'           => 'exclude',
				LinkedTargets::POLICY_KEY => 'swap',
				'unverified'              => 'keep',
			),
		);
		if ( $accept ) {
			$options[ RestoreJob::ACCEPT_NOT_HELD ] = true;
		}
		return $options;
	}

	/**
	 * What the summary of a restore that let paths not held go says of the two the backup names, which this site had
	 * (in the plural of two, not of the three let go).
	 */
	private const LET_GO = '2 files and directories are missing after the restore (' . MissingPaths::ENGLISH_MANY . '): they are of a kind a backup does not hold (' . NotHeldKinds::ENGLISH . '), and the restore option accept_not_held let this restore go on without them. They were moved aside with the directories the restore replaced; the job log lists them one by one.';

	/**
	 * What it says of the one the backup counts without a name it can be found by here: not that this site had it.
	 */
	private const LET_GO_UNNAMED = '1 more of a kind a backup does not hold (' . NotHeldKinds::ENGLISH . ') may be missing too: the backup counts it without a name it can be found by on this site, so whether this site had it cannot be told, and the job log cannot list it.';

	/**
	 * A backup naming two paths of a kind a backup does not hold, in two groups the restore replaces, and counting one
	 * more without a name; this site has the two.
	 *
	 * @return array{0: string, 1: string[]} The backup, and the paths it names.
	 */
	private function not_held_backup(): array {
		$files = self::backup_files();
		$named = array( 'wp-content/uploads/live.txt', 'wp-content/plugins/live-plugin/live.php' );
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, array( 'not_held' => array( $named, 1 ) ) );
		$tree  = $this->archive_tree();
		foreach ( $named as $path ) {
			$this->assertArrayHasKey( $path, $tree, 'the control: this site has it' );
		}
		return array( $base, $named );
	}

	/**
	 * A restore nobody attends, told to accept paths not held, run through the swap as "wp wpcheckpoint job run" runs
	 * it (RunLoop).
	 *
	 * @param string $base Backup.
	 * @return array{0: Job, 1: string} The job at its end, and what the run printed.
	 */
	private function let_go( string $base ): array {
		$job = $this->restore( $base, self::unattended( true ) );
		$this->assertSame( array(), $job->questions, 'not asked: ' . $job->last_error );
		$this->assertSame( SwapStep::ID, $job->step, 'the restore stands at the swap: ' . $job->status . ' ' . $job->last_error );
		$lines = array();
		$this->assertSame( RunLoop::EXIT_COMPLETED, $this->loop_code( $job, $lines ), implode( "\n", $lines ) );
		$done = Plugin::instance()->jobs()->find( $job->id );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->last_error );
		return array( $done, implode( "\n", $lines ) );
	}

	/**
	 * The summary of a restore is said from what it recorded each time the job is shown (RestoreSummary), no longer
	 * stored cut to 191 characters: the job's message is its headline, which the swap recorded; the admin page (and the
	 * REST API it reads) and "job status" show it whole, the sentences on paths not held among them; the job log has it
	 * once.
	 */
	public function test_the_summary_of_a_restore_is_shown_whole_from_what_it_recorded_and_its_message_is_the_headline(): void {
		list( $base )           = $this->not_held_backup();
		list( $done, $printed ) = $this->let_go( $base );
		$this->assertSame( RestoreSummary::headline(), $done->progress_message, 'stored: the headline alone' );
		$this->assertSame( $done->progress_message, $done->options['recorded'][ RestoreSummary::RECORD ] ?? null, 'recorded as what the message is' );

		$shown = RestoreSummary::text( $done->options['recorded'] );
		$this->assertGreaterThan( 191, mb_strlen( $shown, 'UTF-8' ), 'the control: longer than the column' );
		foreach ( array( self::LET_GO, self::LET_GO_UNNAMED ) as $sentence ) {
			$this->assertStringContainsString( $sentence, $printed, 'the run that ended it' );
			$this->assertStringContainsString( $sentence, Plugin::instance()->job_presenter()->present( $done )['message'], 'the admin page' );
			$this->assertStringContainsString( $sentence, JobCommand::status_layout( Plugin::instance()->job_presenter()->present( $done ), 'table' )['after']['message'] ?? '', 'job status, below its table' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		$response = rest_do_request( new \WP_REST_Request( 'GET', '/wp-checkpoint/v1/jobs/' . $done->id ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( self::LET_GO_UNNAMED, (string) ( $response->get_data()['job']['message'] ?? '' ), 'the REST API, which the page reads' );
		$this->assertSame( RestoreSummary::headline() . ' (wp wpcheckpoint job status ' . $done->id . ' shows the full summary)', Plugin::instance()->job_presenter()->present( $done, false, true )['message'], 'a list: the first line' );

		$log = self::log_of( $done );
		$this->assertSame( 1, substr_count( $log, 'What the restore says at its end: ' ), 'in the job log once' );
		$this->assertStringContainsString( self::LET_GO_UNNAMED, $log );
	}

	/**
	 * After the restore's end, its message can change (an undo given up before it changed the site): the job is then
	 * shown as stored, not with the summary of the restore it no longer is. And a job that ended before the summary was
	 * recorded is shown as stored.
	 */
	public function test_a_restore_whose_message_changed_since_or_that_recorded_no_summary_is_shown_as_stored(): void {
		global $wpdb;
		list( $base ) = $this->not_held_backup();
		list( $done ) = $this->let_go( $base );
		$this->assertStringContainsString( self::LET_GO, Plugin::instance()->job_presenter()->present( $done )['message'], 'the control: shown whole' );
		// The undo given up before it changed the site: JobRepository writes its own message (cancel_undo()).
		$given = 'The undo was cancelled before it changed the site: the restored site stays.';
		$wpdb->update( JobRepository::table(), array( 'progress_message' => $given ), array( 'id' => $done->id ) );
		$changed = Plugin::instance()->jobs()->find( $done->id );
		$this->assertSame( $given, Plugin::instance()->job_presenter()->present( $changed )['message'] );
		$this->assertSame( $given, Plugin::instance()->job_presenter()->present( $changed, false, true )['message'] );
		// From before the record: as stored, cut or not (nothing is guessed from the text).
		$options = $done->options;
		unset( $options['recorded'][ RestoreSummary::RECORD ] );
		$old = 'The restored site is in place 2 files and directories this site had are missing after the restore: they are of a';
		$wpdb->update(
			JobRepository::table(),
			array(
				'progress_message' => $old,
				'options_json'     => (string) wp_json_encode( $options ),
			),
			array( 'id' => $done->id )
		);
		$this->assertSame( $old, Plugin::instance()->job_presenter()->present( Plugin::instance()->jobs()->find( $done->id ) )['message'] );
	}

	/**
	 * Paths this site has, all of a kind a backup does not hold (two named, in two groups the restore replaces, and
	 * one more counted without a name): a restore nobody attends goes on past them only when told to, and lists them.
	 */
	public function test_an_unattended_restore_told_to_accept_paths_of_a_kind_a_backup_does_not_hold_goes_on_and_lists_them(): void {
		list( $base, $named ) = $this->not_held_backup();
		$tree                 = $this->archive_tree();

		// Not told to: it fails, and says which option would have let it go on, and for what only.
		$refused = $this->restore( $base, self::unattended( false ) );
		$this->assertSame( Job::FAILED, $refused->status, 'nobody would answer' );
		$this->assertStringContainsString( 'whether to go on although files and directories would or may be missing after the restore, ' . MissingPaths::ENGLISH_BOTH . ': the backup does not hold them', (string) $refused->last_error, 'what can be told of them, as everywhere else' );
		$this->assertStringContainsString( 'The restore option "accept_not_held" lets a restore nobody attends go on only where all of them are of a kind a backup does not hold (' . NotHeldKinds::ENGLISH . '); it does not cover paths that could not be read or were left out', (string) $refused->last_error );
		$this->assertSame( $tree, $this->archive_tree(), 'nothing of the site was changed' );

		list( $done, $printed ) = $this->let_go( $base );
		$after                  = $this->archive_tree();
		foreach ( $named as $path ) {
			$this->assertArrayNotHasKey( $path, $after, 'missing after the restore' );
		}
		$this->assertSame( 'restored upload', $after['wp-content/uploads/2026/10/restored.txt'] ?? null, 'the backup is restored' );
		// The whole summary, as the run that ended the restore printed it.
		$this->assertStringContainsString( self::LET_GO, $printed );
		$this->assertStringContainsString( self::LET_GO_UNNAMED, $printed );
		$log = self::log_of( $done );
		$this->assertStringContainsString( 'accept_not_held', $log );
		$this->assertStringContainsString( 'lets a restore nobody attends go on past those', $log );
		$this->assertStringContainsString( 'all of them are of a kind a backup does not hold (' . NotHeldKinds::ENGLISH . ')', $log, 'the kinds as everywhere else' );
		$this->assertStringContainsString( 'Paths the backup does not hold are missing after the restore, ' . MissingPaths::ENGLISH_BOTH . ':', $log, 'what can be told of them, as everywhere else' );
		$this->assertSame( 2, substr_count( $log, 'Missing after the restore (of a kind a backup does not hold)' ), 'one line for each path the backup names' );
		foreach ( array( 'live.txt', 'live-plugin' ) as $name ) {
			$this->assertStringContainsString( $name, $log );
		}
	}

	/**
	 * A backup that only counts a path of a kind it does not hold, naming none: no path is listed as missing (the
	 * restore writes no list of them), and a restore nobody attends, told to, goes on all the same and says the log
	 * cannot list it.
	 */
	public function test_an_unattended_restore_told_to_accept_paths_not_held_goes_on_when_the_backup_names_none_of_them(): void {
		$files = self::backup_files();
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, array( 'not_held' => array( array(), 1 ) ) );

		// The control: it is counted, so a restore not told to fails.
		$refused = $this->restore( $base, self::unattended( false ) );
		$this->assertSame( Job::FAILED, $refused->status, 'nobody would answer' );
		$this->assertStringContainsString( 'whether to go on although files and directories would or may be missing after the restore, ' . MissingPaths::ENGLISH_BOTH, (string) $refused->last_error );

		list( $done, $printed ) = $this->let_go( $base );
		$this->assertSame( 'restored upload', $this->archive_tree()['wp-content/uploads/2026/10/restored.txt'] ?? null, 'the backup is restored' );
		// Not "this site had": whether it had it cannot be told.
		$this->assertStringContainsString( '1 file or directory of a kind a backup does not hold (' . NotHeldKinds::ENGLISH . ') may be missing after the restore: the backup counts it without a name it can be found by on this site, so whether this site had it cannot be told, and the job log cannot list it. The restore option accept_not_held let this restore go on without it.', $printed );
		$this->assertStringNotContainsString( MissingPaths::ENGLISH_ONE, $printed, 'none it names' );
		$this->assertStringNotContainsString( 'the job log lists', $printed, 'it lists none' );
		$log = self::log_of( $done );
		$this->assertStringContainsString( 'lets a restore nobody attends go on past those', $log );
		$this->assertSame( 0, substr_count( $log, 'Missing after the restore (of a kind a backup does not hold)' ) );
	}

	/**
	 * Lists other than files.not_held, alone or with it: the option does not let a restore nobody attends go on past them.
	 *
	 * @return array<string, array{0: array<string, array>}>
	 */
	public function data_lists_the_option_does_not_cover(): array {
		$held = array( 'wp-content/plugins/live-plugin/live.php' );
		return array(
			'could not be read'                     => array( array( 'unread' => array( array( 'wp-content/uploads/live.txt' ) ) ) ),
			'left out'                              => array( array( 'left_out' => array( array( 'wp-content/uploads/live.txt' ) ) ) ),
			'could not be read, with one not held'  => array(
				array(
					'unread'   => array( array( 'wp-content/uploads/live.txt' ) ),
					'not_held' => array( $held ),
				),
			),
			'left out, with one not held'           => array(
				array(
					'left_out' => array( array( 'wp-content/uploads/live.txt' ) ),
					'not_held' => array( $held ),
				),
			),
			'one not read counted without its name' => array(
				array(
					'unread'   => array( array(), 1 ),
					'not_held' => array( $held ),
				),
			),
		);
	}

	/**
	 * @dataProvider data_lists_the_option_does_not_cover
	 */
	public function test_an_unattended_restore_fails_past_paths_not_read_or_left_out_whether_or_not_told_to_accept_those_not_held( array $lists ): void {
		$files = self::backup_files();
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, $lists );
		$tree  = $this->archive_tree();
		foreach ( array( false, true ) as $accept ) {
			$job = $this->restore( $base, self::unattended( $accept ) );
			$this->assertSame( Job::FAILED, $job->status, ( $accept ? 'told to accept those not held' : 'not told' ) . ': ' . $job->step . ' ' . $job->last_error );
			$this->assertStringContainsString( 'whether to go on although files and directories would or may be missing after the restore, ' . MissingPaths::ENGLISH_BOTH, (string) $job->last_error );
			$this->assertSame( $tree, $this->archive_tree(), 'nothing of the site was changed' );
		}
	}

	/**
	 * A restore somebody attends is asked as without the option.
	 */
	public function test_an_attended_restore_told_to_accept_paths_not_held_is_asked_as_without(): void {
		$files = self::backup_files();
		$lists = array( 'not_held' => array( array( 'wp-content/plugins/live-plugin/live.php' ) ) );
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, $lists );
		$job   = $this->restore( $base, array( RestoreJob::ACCEPT_NOT_HELD => true ) );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->step . ' ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::MISSING_KIND ), self::asked( $job ) );
		$this->assertSame( 1, $this->question( $job, RestoreFilesPreflightStep::MISSING_KIND )['count'] );
		Plugin::instance()->job_actions()->cancel( $job->id );
	}

	public function test_a_backup_whose_manifest_does_not_say_what_it_left_out_is_not_asked_about(): void {
		$files = self::backup_files();
		// Written before the lists were: whether it lacks anything is not known, and nothing is asked.
		$base = $this->made_backup( $files, null, self::counted( $files ), array(), true );
		$job  = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'not asked: ' . $job->last_error );
		$this->assertSame( SwapStep::ID, $job->step );
		Plugin::instance()->job_actions()->cancel( $job->id );

		$base = $this->made_backup( $files, null, self::counted( $files ), array(), true, self::lists_with_missing() );
		$job  = $this->restore( $base );
		$this->assertSame( array( RestoreFilesPreflightStep::MISSING_KIND ), self::asked( $job ), 'the control: a manifest that names them is asked about' );
		Plugin::instance()->job_actions()->cancel( $job->id );
	}

	public function test_paths_the_manifest_counts_without_naming_them_are_counted_as_missing(): void {
		$files = self::backup_files();
		// Past the manifest's limit of named paths: where the two more are cannot be told, so they count.
		$lists = array( 'unread' => array( array( 'wp-content/uploads/never-there.txt' ), 2 ) );
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, $lists );
		$job   = $this->restore( $base );
		$this->assertSame( array( RestoreFilesPreflightStep::MISSING_KIND ), self::asked( $job ), (string) $job->last_error );
		$this->assertSame( 2, $this->question( $job, RestoreFilesPreflightStep::MISSING_KIND )['count'], 'the two not named; the one named this site does not have' );
		$words = $this->words( $job, RestoreFilesPreflightStep::MISSING_KIND );
		$this->assertSame( array(), $words['listed'] );
		// None this site is known to have: not "this site has", whether it has them cannot be told.
		$this->assertStringContainsString( '2 files and directories may be missing after the restore: the backup counts them without names they can be found by on this site, so whether this site has them cannot be told; they are counted as missing.', $words['text'] );
		$this->assertStringNotContainsString( 'this site has would', $words['text'] );
		$this->assertStringContainsString( 'When the backup was made they could not be read', $words['text'], 'in the plural of the count' );
		$this->assertStringNotContainsString( 'listed below', $words['text'], 'nothing is listed: it does not say so' );
		Plugin::instance()->job_actions()->cancel( $job->id );
	}

	public function test_a_unit_of_the_missing_phase_that_dies_after_writing_is_replayed_from_the_committed_length(): void {
		$files = self::backup_files();
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, self::lists_with_missing() );
		$clean = $this->restore( $base );
		$id    = (string) $this->question( $clean, RestoreFilesPreflightStep::MISSING_KIND )['id'];
		Plugin::instance()->job_actions()->cancel( $clean->id );
		$died                        = 0;
		$this->files_preflight_parts = array(
			'missing_page' => 1, // A unit for each path: the phase goes on across units.
			'at'           => static function ( string $point ) use ( &$died ): void {
				if ( 'missing_appended' === $point && 3 === ++$died ) {
					throw new \RuntimeException( 'simulated: the run is killed here' );
				}
			},
		);
		$job = $this->restore( $base );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'simulated', (string) $job->last_error, 'the control: killed after a unit\'s paths were written' );
		$file = RestoreFiles::path( $this->work( $job ), RestoreFiles::MISSING );
		$this->assertCount( 2, array_filter( explode( "\n", (string) file_get_contents( $file ) ) ), 'the control: the units that ran wrote their paths' );
		file_put_contents( $file, '{"p":"torn', FILE_APPEND ); // A write the death tore.
		Plugin::instance()->job_actions()->retry( $job->id );
		$job = $this->drive( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( array( RestoreFilesPreflightStep::MISSING_KIND ), self::asked( $job ), (string) $job->last_error );
		$this->assertSame( $id, (string) $this->question( $job, RestoreFilesPreflightStep::MISSING_KIND )['id'], 'the same question as a run that did not die' );
		$listed = array();
		foreach ( array_filter( explode( "\n", (string) file_get_contents( $file ) ) ) as $line ) {
			$listed[] = (string) json_decode( $line, true )['p'];
		}
		$this->assertSame( self::MISSING, $listed, 'each path once: what the dead units wrote was cut back' );
		Plugin::instance()->job_actions()->cancel( $job->id );
	}

	public function test_a_name_the_backup_shows_in_place_of_one_it_cannot_hold_counts_although_that_spelling_is_not_found(): void {
		$uploads = $this->dirs['uploads'];
		file_put_contents( $uploads . "/report\n.pdf", 'a control character in its name' );
		file_put_contents( $uploads . "/caf\xE9.txt", 'a name that is not UTF-8' );
		$this->assertFileDoesNotExist( $uploads . '/report?.pdf', 'the control: the name as shown is not there' );
		$files = self::backup_files();
		// As the export lists them (FileScanner::shown()), and one this site positively does not have.
		$shown = array( 'wp-content/uploads/report?.pdf', "wp-content/uploads/caf\u{FFFD}.txt" );
		$lists = array(
			'left_out' => array( array_merge( $shown, array( 'wp-content/uploads/never-there.txt' ) ) ),
			// The other lists name entries as they are: a "?" there is the name's own, and a name this site lacks.
			'unread'   => array( array( 'wp-content/uploads/really?.txt' ) ),
		);
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, $lists );
		$job   = $this->restore( $base );
		$this->assertSame( array( RestoreFilesPreflightStep::MISSING_KIND ), self::asked( $job ), (string) $job->last_error );
		$this->assertSame( 2, $this->question( $job, RestoreFilesPreflightStep::MISSING_KIND )['count'], 'the two shown names; not the one this site does not have' );
		$this->assertSame( $shown, $this->words( $job, RestoreFilesPreflightStep::MISSING_KIND )['listed'] );
		Plugin::instance()->job_actions()->cancel( $job->id );
	}

	public function test_a_path_not_found_in_a_directory_too_large_to_list_counts_as_one_whose_absence_cannot_be_told(): void {
		$big = $this->dirs['uploads'] . '/big';
		mkdir( $big );
		for ( $i = 0; $i < 5; $i++ ) {
			file_put_contents( $big . '/f' . $i . '.txt', (string) $i );
		}
		$files = self::backup_files();
		$lists = array( 'unread' => array( array( 'wp-content/uploads/big/purged.txt' ) ) );
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, $lists );

		$this->files_preflight_parts = array( 'listing_entries' => 4 );
		$job                         = $this->restore( $base );
		$this->assertSame( array( RestoreFilesPreflightStep::MISSING_KIND ), self::asked( $job ), 'more entries than are listed: not told gone, so counted: ' . $job->last_error );
		$this->assertSame( array( 'wp-content/uploads/big/purged.txt' ), $this->words( $job, RestoreFilesPreflightStep::MISSING_KIND )['listed'] );
		Plugin::instance()->job_actions()->cancel( $job->id );

		$this->files_preflight_parts = array( 'listing_entries' => 5 );
		$job                         = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'the control: listed whole, it is positively gone: ' . $job->last_error );
		Plugin::instance()->job_actions()->cancel( $job->id );
	}

	public function test_a_unit_of_the_missing_phase_ends_once_it_has_read_as_many_entries_of_directories_as_it_may(): void {
		file_put_contents( $this->dirs['uploads'] . '/second.txt', 'a second entry of the uploads directory' );
		$files = self::backup_files();
		$base  = $this->made_backup( $files, null, self::counted( $files ), array(), true, self::lists_with_missing() );
		$units = function ( array $more ) use ( $base ): array {
			$count                       = 0;
			$this->files_preflight_parts = $more + array(
				'at' => static function ( string $point ) use ( &$count ): void {
					if ( 'missing_appended' === $point ) {
						++$count;
					}
				},
			);
			$job = $this->restore( $base );
			$this->assertSame( array( RestoreFilesPreflightStep::MISSING_KIND ), self::asked( $job ), (string) $job->last_error );
			$asked = (int) $this->question( $job, RestoreFilesPreflightStep::MISSING_KIND )['count'];
			Plugin::instance()->job_actions()->cancel( $job->id );
			return array( $count, $asked );
		};
		$this->assertSame( array( 1, count( self::MISSING ) ), $units( array() ), 'the control: six paths are one unit' );
		// The second path is not there: its directory is listed, and the unit ends after it; the same paths count.
		$this->assertSame( array( 2, count( self::MISSING ) ), $units( array( 'missing_unit_entries' => 1 ) ) );
		// Its directory has more entries than are listed: given up, it counts as what was read of it, and the unit ends
		// after it all the same (the path, not told gone, counts too).
		$this->assertGreaterThan( 1, count( (array) scandir( $this->dirs['uploads'] ) ) - 2, 'the control: more entries than one' );
		$this->assertSame(
			array( 2, count( self::MISSING ) + 1 ),
			$units(
				array(
					'listing_entries'      => 1,
					'missing_unit_entries' => 2,
				)
			)
		);
	}

	public function test_files_in_a_group_kept_as_it_is_are_not_counted_as_missing(): void {
		$files = self::backup_files();
		unset( $files['wp-content/mu-plugins/restored-mu.php'] );
		$lists = array( 'unread' => array( array( 'wp-content/mu-plugins/live-mu.php', 'wp-content/uploads/live.txt' ) ) );
		$base  = $this->made_backup( $files, null, self::counted( $files ), array( 'mu-plugins' => 'unread' ), true, $lists );
		$mu    = self::tree( $this->dirs['mu-plugins'] );
		$this->assertArrayHasKey( 'live-mu.php', $mu, 'the control: this site has it' );
		$job = $this->restore( $base );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::MISSING_KIND ), self::asked( $job ), (string) $job->last_error );
		// Whatever becomes of the must-use plugins is the other question's: kept, they lose nothing.
		$this->assertSame( 1, $this->question( $job, RestoreFilesPreflightStep::MISSING_KIND )['count'] );
		$this->assertSame( array( 'wp-content/uploads/live.txt' ), $this->words( $job, RestoreFilesPreflightStep::MISSING_KIND )['listed'] );
		$done = $this->swapped(
			$this->answered(
				$job,
				array(
					RestoreFilesPreflightStep::EMPTY_KIND   => 'keep',
					RestoreFilesPreflightStep::MISSING_KIND => 'continue',
				)
			)
		);
		$this->assertSame( $mu, self::tree( $this->dirs['mu-plugins'] ), 'kept as it is' );
		$this->assertArrayNotHasKey( 'wp-content/uploads/live.txt', $this->archive_tree(), 'missing, as counted' );
		$this->assertStringContainsString( 'as you chose: mu-plugins', self::said( $done ) );
	}

	public function test_a_group_the_backup_and_the_site_both_have_nothing_in_is_not_asked_about(): void {
		$files = self::backup_files();
		unset( $files['wp-content/mu-plugins/restored-mu.php'] );
		$base = $this->made_backup( $files );
		rename( $this->dirs['mu-plugins'] . '/live-mu.php', $this->sandbox . '/moved-away.php' );
		$job = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'nothing to lose, nothing to ask: ' . $job->last_error );
		$this->assertContains( 'mu-plugins', RestoreFilesPreflightStep::staging( $this->work( $job ) )['staged'] );
		$this->swapped( $job );
	}

	public function test_a_plugins_directory_that_holds_only_this_plugin_is_not_asked_about(): void {
		$files = self::backup_files();
		unset( $files['wp-content/plugins/demo/demo.php'] );
		$base    = $this->made_backup( $files );
		$plugins = $this->dirs['plugins'];
		// This plugin's own directory there (named as the running plugin's is), and nothing else.
		mkdir( $plugins . '/wp-checkpoint' );
		file_put_contents( $plugins . '/wp-checkpoint/wp-checkpoint.php', '<?php' );
		$asked = $this->restore( $base );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND ), self::asked( $asked ), 'the control: with another plugin there, it is asked about' );
		$this->assertSame( array( 'plugins' ), $this->words( $asked, RestoreFilesPreflightStep::EMPTY_KIND )['listed'] );
		Plugin::instance()->job_actions()->cancel( $asked->id );
		$this->drive( Plugin::instance()->jobs()->find( $asked->id ) );
		rename( $plugins . '/live-plugin', $this->sandbox . '/live-plugin-moved-away' );
		$job = $this->restore( $base );
		$this->assertSame( array(), $job->questions, 'the restore stages this plugin\'s copy whatever the backup holds: nothing is lost' );
		$this->assertSame( SwapStep::ID, $job->step, (string) $job->last_error );
		$this->swapped( $job );
	}

	public function test_an_answer_given_for_groups_that_are_no_longer_asked_about_is_not_used(): void {
		$files = self::backup_files();
		unset( $files['wp-content/mu-plugins/restored-mu.php'] );
		$base = $this->made_backup( $files );
		$job  = $this->restore( $base );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND ), self::asked( $job ) );
		$this->assertStringStartsWith( RestoreFilesPreflightStep::EMPTY_QUESTION . '_', $this->question( $job, RestoreFilesPreflightStep::EMPTY_KIND )['id'], 'the id says which groups' );
		// Between the question and its answer the directory is emptied: there is no group to keep any more.
		rename( $this->dirs['mu-plugins'] . '/live-mu.php', $this->sandbox . '/moved-away.php' );
		$job = $this->answered( $job, array( RestoreFilesPreflightStep::EMPTY_KIND => 'keep' ) );
		$this->assertSame( SwapStep::ID, $job->step, (string) $job->last_error );
		$staging = RestoreFilesPreflightStep::staging( $this->work( $job ) );
		$this->assertSame( array(), $staging['kept'], 'the answer was for a group that is not asked about now' );
		$this->assertContains( 'mu-plugins', $staging['staged'] );
		$this->assertStringContainsString( 'An answer given for other places, paths or content groups than the restore would now ask about is not used', self::log_of( $job ) );
		$this->swapped( $job );
	}

	public function test_a_run_that_dies_after_the_staging_file_is_written_again_goes_on_to_the_same_end(): void {
		$files = self::backup_files();
		unset( $files['wp-content/mu-plugins/restored-mu.php'] );
		$base                        = $this->made_backup( $files );
		$died                        = 0;
		$this->files_preflight_parts = array(
			'at' => static function ( string $point ) use ( &$died ): void {
				if ( 'kept' === $point && 1 === ++$died ) {
					throw new \RuntimeException( 'simulated: the run is killed here' );
				}
			},
		);
		$before                      = self::tree( $this->dirs['mu-plugins'] );
		$job                         = $this->restore( $base );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND ), self::asked( $job ) );
		$job = $this->answered( $job, array( RestoreFilesPreflightStep::EMPTY_KIND => 'keep' ) );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'simulated', (string) $job->last_error, 'the control: killed right after the file was written again' );
		$this->assertSame( array( 'mu-plugins' ), RestoreFilesPreflightStep::staging( $this->work( $job ) )['kept'], 'the file is written, the step has not ended' );
		Plugin::instance()->job_actions()->retry( $job->id );
		$job = $this->drive( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( array(), $job->questions, 'the answer is on the job: not asked again' );
		$staging = RestoreFilesPreflightStep::staging( $this->work( $job ) );
		$this->assertSame( array( 'mu-plugins' ), $staging['kept'] );
		$this->assertNotContains( 'mu-plugins', $staging['staged'] );
		$done = $this->swapped( $job );
		$this->assertSame( $before, self::tree( $this->dirs['mu-plugins'] ) );
		$this->assertStringContainsString( 'as you chose: mu-plugins', self::said( $done ) );
	}

	/**
	 * The must-use plugins directory reached through a link in the content directory.
	 */
	private function link_the_must_use_plugins(): void {
		$content = $this->dirs['other-content'];
		mkdir( $this->sandbox . '/shared' );
		rename( $content . '/mu-plugins', $this->sandbox . '/shared/mu' );
		symlink( $this->sandbox . '/shared/mu', $content . '/mu-link' );
		$this->dirs['mu-plugins'] = $content . '/mu-link';
	}

	public function test_an_entry_that_is_a_link_to_a_groups_directory_is_not_staged_as_other_content(): void {
		$this->link_the_must_use_plugins();
		$content = $this->dirs['other-content'];
		$files   = array();
		foreach ( self::backup_files() as $path => $text ) {
			$files[ 0 === strpos( $path, 'wp-content/mu-plugins/' ) ? 'wp-content/mu-link/' . substr( $path, strlen( 'wp-content/mu-plugins/' ) ) : $path ] = $text;
		}
		$base   = $this->made_backup( $files );
		$before = self::tree( $this->sandbox . '/shared/mu' );
		$job    = $this->restore( $base, array( 'policy' => array( LinkedTargets::POLICY_KEY => LinkedTargets::SWAP ) ) );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$this->assertSame( array( 'wp-content/mu-link/restored-mu.php' ), $this->unmapped( $job ) );
		$records = OtherEntries::read( RestoreFiles::path( $this->work( $job ), RestoreFiles::OTHER_ENTRIES ) );
		$this->assertSame( array( 'mu-link' ), array_keys( $records ) );
		$this->assertTrue( $records['mu-link']['off'] );
		$this->assertSame( (string) realpath( $this->sandbox . '/shared/mu' ), OtherEntries::place( $records['mu-link']['state'] ) );
		$done = $this->swapped(
			$this->answered(
				$job,
				array(
					RestoreFilesPreflightStep::UNMAPPED_KIND => 'skip',
					RestoreFilesPreflightStep::EMPTY_KIND    => 'keep',
				)
			)
		);
		clearstatcache( true );
		$this->assertTrue( is_link( $content . '/mu-link' ), 'the link is a link still' );
		$this->assertSame( $before, self::tree( $this->sandbox . '/shared/mu' ), 'the directory it leads to is as it was' );
		$this->assertStringContainsString( 'as you chose: mu-plugins', self::said( $done ) );
	}

	/**
	 * A backup with an entry "ext" of the content directory, which on this site is a link to a directory elsewhere.
	 */
	private function with_a_link_elsewhere(): string {
		mkdir( $this->sandbox . '/elsewhere' );
		file_put_contents( $this->sandbox . '/elsewhere/kept.txt', 'k' );
		mkdir( $this->sandbox . '/elsewhere-2' );
		symlink( $this->sandbox . '/elsewhere', $this->dirs['other-content'] . '/ext' );
		return $this->made_backup( self::backup_files() + array( 'wp-content/ext/from-the-backup.txt' => 'b' ) );
	}

	public function test_a_link_to_somewhere_else_is_recorded_and_replaced_as_other_content(): void {
		$base = $this->with_a_link_elsewhere();
		$job  = $this->restore( $base );
		$this->assertSame( array(), $job->questions, (string) $job->last_error );
		$records = OtherEntries::read( RestoreFiles::path( $this->work( $job ), RestoreFiles::OTHER_ENTRIES ) );
		$this->assertSame( array( 'ext' ), array_keys( $records ), 'the control: the link was seen and recorded' );
		$this->assertFalse( $records['ext']['off'] );
		$this->swapped( $job );
		clearstatcache( true );
		$this->assertFalse( is_link( $this->dirs['other-content'] . '/ext' ) );
		$this->assertFileExists( $this->dirs['other-content'] . '/ext/from-the-backup.txt' );
		$this->assertFileExists( $this->sandbox . '/elsewhere/kept.txt', 'what the link led to is untouched' );
	}

	public function test_a_recorded_link_pointed_elsewhere_before_the_swap_refuses_it(): void {
		$base = $this->with_a_link_elsewhere();
		$job  = $this->restore( $base );
		$this->assertSame( SwapStep::ID, $job->step, (string) $job->last_error );
		$link = $this->dirs['other-content'] . '/ext';
		rename( $link, $this->sandbox . '/the-link-as-it-was' );
		symlink( $this->sandbox . '/elsewhere-2', $link );
		$before = self::tree( $this->dirs['other-content'] );
		$failed = $this->cli_run( $job );
		$this->assertSame( Job::FAILED, $failed->status );
		$this->assertSame( Job::FAILURE_FINAL, $failed->failure_kind );
		$this->assertStringContainsString( 'is not what it was when the restore read the backup\'s files', (string) $failed->last_error );
		$this->assertSame( $before, self::tree( $this->dirs['other-content'] ), 'the swap changed nothing' );
		$this->assertSame( 0, (int) $failed->site_state );
	}

	public function test_a_directory_that_became_a_link_before_the_final_check_refuses_the_swap(): void {
		$content          = $this->dirs['other-content'];
		$base             = $this->made_backup( self::backup_files() );
		$changed          = 0;
		$this->check_more = array(
			// Called by the final check when it lists the staged other content, right before it looks at the entries.
			'scandir' => function ( string $dir ) use ( &$changed, $content ) {
				if ( 1 === ++$changed ) {
					rename( $content . '/languages', $this->sandbox . '/languages-as-it-was' );
					symlink( $this->dirs['mu-plugins'], $content . '/languages' );
				}
				return scandir( $dir );
			},
		);
		$job              = $this->restore( $base );
		$this->assertGreaterThan( 0, $changed, 'the control: the final check listed the staged other content' );
		$this->assertSame( Job::FAILED, $job->status, 'refused: ' . $job->step );
		$this->assertSame( Job::FAILURE_FINAL, $job->failure_kind );
		$this->assertStringContainsString( 'The entry languages of the content directory', (string) $job->last_error );
		$this->assertStringContainsString( 'is not what it was when the restore read the backup\'s files', (string) $job->last_error );
		clearstatcache( true );
		$this->assertTrue( is_link( $content . '/languages' ), 'nothing was swapped' );
		$this->assertFileExists( $this->dirs['mu-plugins'] . '/live-mu.php' );
	}

	public function test_the_final_check_passes_when_no_entry_changed(): void {
		$base             = $this->made_backup( self::backup_files() );
		$listed           = 0;
		$this->check_more = array(
			'scandir' => static function ( string $dir ) use ( &$listed ) {
				++$listed;
				return scandir( $dir );
			},
		);
		$job              = $this->restore( $base );
		$this->assertGreaterThan( 0, $listed, 'the control: the same seam, nothing changed at it' );
		$this->swapped( $job );
	}

	/**
	 * $count entries of the content directory that are links to directories elsewhere in the sandbox, and a backup
	 * with a file in each (first in the index) besides the fixture's files.
	 *
	 * @return string The backup.
	 */
	private function with_links_elsewhere( int $count ): string {
		$files = array();
		mkdir( $this->sandbox . '/targets' );
		for ( $i = 0; $i < $count; $i++ ) {
			mkdir( $this->sandbox . '/targets/t' . $i );
			symlink( $this->sandbox . '/targets/t' . $i, $this->dirs['other-content'] . '/ext-' . $i );
			$files[ 'wp-content/ext-' . $i . '/f.txt' ] = (string) $i;
		}
		return $this->made_backup( $files + self::backup_files() );
	}

	/**
	 * The lines of the record of entries judged by where they are.
	 *
	 * @return string[]
	 */
	private function record_lines( Job $job ): array {
		$file = RestoreFiles::path( $this->work( $job ), RestoreFiles::OTHER_ENTRIES );
		return is_file( $file ) ? array_values( array_filter( explode( "\n", (string) file_get_contents( $file ) ) ) ) : array();
	}

	public function test_a_unit_that_dies_after_recording_an_entry_is_replayed_from_the_committed_length(): void {
		$base                        = $this->with_links_elsewhere( 3 );
		$died                        = 0;
		$this->files_preflight_parts = array(
			'page_lines' => 1,
			'at'         => static function ( string $point ) use ( &$died ): void {
				if ( 'appended' === $point && 2 === ++$died ) {
					throw new \RuntimeException( 'simulated: the run is killed here' );
				}
			},
		);
		$job                         = $this->restore( $base );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'simulated', (string) $job->last_error );
		$this->assertCount( 2, $this->record_lines( $job ), 'the control: the dead run recorded two entries, and its cursor committed neither' );
		$this->assertSame( 0, (int) ( $job->cursor['entries'] ?? -1 ) );
		// A write the death tore: half a line at the end.
		file_put_contents( RestoreFiles::path( $this->work( $job ), RestoreFiles::OTHER_ENTRIES ), '{"n":"6578', FILE_APPEND );
		Plugin::instance()->job_actions()->retry( $job->id );
		$job = $this->drive( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( SwapStep::ID, $job->step, (string) $job->last_error );
		$this->assertCount( 3, $this->record_lines( $job ), 'each entry once: the dead run\'s bytes were cut back' );
		$this->assertSame( array( 'ext-0', 'ext-1', 'ext-2' ), array_keys( OtherEntries::read( RestoreFiles::path( $this->work( $job ), RestoreFiles::OTHER_ENTRIES ) ) ) );
	}

	public function test_the_record_cut_shorter_than_committed_fails_the_restore_and_is_not_padded(): void {
		$base                        = $this->with_links_elsewhere( 3 );
		$this->files_preflight_parts = array( 'page_lines' => 1 );
		$job                         = $this->restore( $base, array(), false );
		$runner                      = $this->small_runner();
		$cursor                      = array();
		for ( $i = 0; $i < 400; $i++ ) {
			$this->autocommit(
				static function () use ( $runner, $job ): void {
					$runner->tick( $job->id, microtime( true ) );
				}
			);
			$now    = Plugin::instance()->jobs()->find( $job->id );
			$cursor = $now->cursor;
			if ( RestoreFilesPreflightStep::ID === $now->step && 'index' === ( $cursor['phase'] ?? '' ) && (int) ( $cursor['entries'] ?? 0 ) > 0 ) {
				break;
			}
			$this->assertContains( $now->status, array( Job::QUEUED, Job::RUNNING ), (string) $now->last_error );
		}
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$this->assertGreaterThan( 0, (int) ( $cursor['entries'] ?? 0 ), 'the control: stopped inside the index phase, with an entry recorded and committed' );
		$file  = RestoreFiles::path( $this->work( $job ), RestoreFiles::OTHER_ENTRIES );
		$short = (int) $cursor['entries'] - 3;
		$handle = fopen( $file, 'r+b' );
		ftruncate( $handle, $short );
		fclose( $handle );
		$job = $this->drive( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'A work file of the restore is shorter than recorded; the work directory was changed.', (string) $job->last_error );
		clearstatcache();
		$this->assertSame( $short, filesize( $file ), 'not padded' );
	}

	public function test_the_record_cut_at_a_line_or_taken_away_after_it_was_complete_fails_the_restore(): void {
		$base = $this->with_links_elsewhere( 3 );
		$job  = $this->restore( $base );
		$this->assertSame( SwapStep::ID, $job->step, (string) $job->last_error );
		$work = $this->work( $job );
		$file = RestoreFiles::path( $work, RestoreFiles::OTHER_ENTRIES );
		$this->assertCount( 3, RestoreFilesPreflightStep::staging( $work )['entries'], 'the control: the record as the index phase left it is read' );
		$lines = $this->record_lines( $job );
		$whole = (string) file_get_contents( $file );

		// One whole line less: every line left is a record's, and the record is not the one that was left.
		$handle = fopen( $file, 'r+b' );
		ftruncate( $handle, strlen( $whole ) - strlen( $lines[2] ) - 1 );
		fclose( $handle );
		$this->assertCount( 2, OtherEntries::read( $file ), 'the control: what is left reads as a record' );
		try {
			RestoreFilesPreflightStep::staging( $work );
			$this->fail( 'read a record shorter than it was left' );
		} catch ( WorkLost $e ) {
			$this->assertStringContainsString( 'not as long as recorded', $e->getMessage() );
		}

		// As long as it was, with another entry in a line's place.
		file_put_contents( $file, $lines[0] . "\n" . $lines[1] . "\n" . $lines[1] . "\n" );
		$this->assertSame( strlen( $whole ), strlen( (string) file_get_contents( $file ) ), 'the control: the same length' );
		try {
			RestoreFilesPreflightStep::staging( $work );
			$this->fail( 'read a record with fewer entries than it was left with' );
		} catch ( WorkLost $e ) {
			$this->assertStringContainsString( 'not as long as recorded', $e->getMessage() );
		}

		// As many entries as it was left with, one of them at another place: another length.
		file_put_contents( $file, $lines[0] . "\n" . $lines[1] . "\n" . OtherEntries::line( 'ext-2', OtherEntries::AT . bin2hex( '/srv/x' ), false ) );
		$this->assertCount( 3, OtherEntries::read( $file ), 'the control: three entries, read as a record' );
		$this->assertNotSame( strlen( $whole ), strlen( (string) file_get_contents( $file ) ), 'the control: not the same length' );
		try {
			RestoreFilesPreflightStep::staging( $work );
			$this->fail( 'read a record of another length than it was left with' );
		} catch ( WorkLost $e ) {
			$this->assertStringContainsString( 'not as long as recorded', $e->getMessage() );
		}

		// Taken away (moved aside: tests do not delete): no file would read as "nothing was recorded".
		rename( $file, $this->sandbox . '/record-aside' );
		$this->assertSame( array(), OtherEntries::read( $file ) );
		try {
			RestoreFilesPreflightStep::staging( $work );
			$this->fail( 'read no record where one was left' );
		} catch ( WorkLost $e ) {
			$this->assertStringContainsString( 'not as long as recorded', $e->getMessage() );
		}

		// And the restore itself: the swap does not start.
		$before = self::tree( $this->dirs['other-content'] );
		$done   = $this->cli_run( $job );
		$this->assertSame( Job::FAILED, $done->status );
		$this->assertStringContainsString( 'not as long as recorded', (string) $done->last_error );
		$this->assertSame( $before, self::tree( $this->dirs['other-content'] ), 'nothing was swapped' );
		clearstatcache();
		$this->assertFileDoesNotExist( $file, 'not written again' );
	}

	public function test_a_run_that_dies_after_the_records_length_is_written_goes_on_to_the_same_end(): void {
		$base                        = $this->with_links_elsewhere( 3 );
		$died                        = 0;
		$this->files_preflight_parts = array(
			'page_lines' => 1,
			'at'         => static function ( string $point ) use ( &$died ): void {
				if ( 'entries' === $point && 1 === ++$died ) {
					throw new \RuntimeException( 'simulated: the run is killed here' );
				}
			},
		);
		$job                         = $this->restore( $base );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'simulated', (string) $job->last_error, 'the control: killed right after the length was written' );
		$this->assertSame( 'index', $job->cursor['phase'] ?? '', 'the cursor has not left the index phase' );
		Plugin::instance()->job_actions()->retry( $job->id );
		$job = $this->drive( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( SwapStep::ID, $job->step, (string) $job->last_error );
		$this->assertSame( 2, $died, 'the control: the phase ended a second time' );
		$this->assertSame( array( 'ext-0', 'ext-1', 'ext-2' ), array_keys( RestoreFilesPreflightStep::staging( $this->work( $job ) )['entries'] ) );
	}

	public function test_the_most_entries_are_recorded_and_one_more_is_refused(): void {
		$base = $this->with_links_elsewhere( OtherEntries::MAX_RECORDS );
		$job  = $this->restore( $base );
		$this->assertSame( SwapStep::ID, $job->step, 'as many as the limit get through: ' . $job->last_error );
		$this->assertCount( OtherEntries::MAX_RECORDS, RestoreFilesPreflightStep::staging( $this->work( $job ) )['entries'] );
		Plugin::instance()->job_actions()->cancel( $job->id );
		$this->drive( Plugin::instance()->jobs()->find( $job->id ) );
		$this->swap_job = null;
		$this->tear_down_swap();
		$this->set_up_swap();
		$base = $this->with_links_elsewhere( OtherEntries::MAX_RECORDS + 1 );
		$job  = $this->restore( $base );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'More than ' . OtherEntries::MAX_RECORDS . ' entries of the backup\'s content directory are links on this site', (string) $job->last_error );
	}

	/**
	 * Where WordPress itself puts a directory under a setting, as the export reads it: relative to the WordPress
	 * directory, or to the content directory as "wp-content/", when inside one; else as it is. The settings are the
	 * real ones (the option, the filter), read through the functions the export reads; the files of the cases that
	 * follow are in the sandbox, in a layout of the same shape: this is not a round trip on a site set up so.
	 *
	 * @param string $group Group.
	 * @return string Where the site has the group.
	 */
	private static function exported_as( string $group ): string {
		$given   = rtrim( \WPCheckpoint\Support\Paths::normalize( (string) ScanRoots::site_directories_as_given()[ $group ] ), '/' );
		$abspath = rtrim( \WPCheckpoint\Support\Paths::normalize( ABSPATH ), '/' );
		$content = rtrim( \WPCheckpoint\Support\Paths::normalize( WP_CONTENT_DIR ), '/' );
		if ( 0 === strpos( $given, $abspath . '/' ) ) {
			return substr( $given, strlen( $abspath ) + 1 );
		}
		return 0 === strpos( $given, $content . '/' ) ? 'wp-content/' . substr( $given, strlen( $content ) + 1 ) : $given;
	}

	public function test_wordpress_puts_uploads_and_themes_where_the_settings_say_and_the_export_names_them_so(): void {
		// Whatever the settings say, the archive path of a group is its own (the layouts that follow are archives
		// written before that, by where the directory was).
		$this->assertSame( 'wp-content/uploads', ScanRoots::prefix( 'uploads' ) );
		$this->assertSame( 'wp-content/themes', ScanRoots::prefix( 'themes' ) );
		$this->assertSame( 'wp-content/uploads', self::exported_as( 'uploads' ), 'the control: the default' );
		$this->assertSame( 'wp-content/themes', self::exported_as( 'themes' ), 'the control: the default' );
		try {
			update_option( 'upload_path', 'files' );
			wp_upload_dir( null, false, true );
			$this->assertSame( 'files', self::exported_as( 'uploads' ), 'a relative upload_path is in the WordPress directory' );
			update_option( 'upload_path', 'wp-content/media' );
			wp_upload_dir( null, false, true );
			$this->assertSame( 'wp-content/media', self::exported_as( 'uploads' ) );
			update_option( 'upload_path', $this->sandbox . '/outside' );
			wp_upload_dir( null, false, true );
			$this->assertSame( \WPCheckpoint\Support\Paths::normalize( $this->sandbox . '/outside' ), self::exported_as( 'uploads' ), 'outside both' );
			$this->assertSame( \WPCheckpoint\Support\Paths::normalize( $this->sandbox . '/outside' ), ScanRoots::resolve( array( 'uploads' ) )['sources']['uploads'], 'and the export notes where the site has it' );
		} finally {
			delete_option( 'upload_path' );
			wp_upload_dir( null, false, true );
		}
		$root   = '';
		$filter = static function () use ( &$root ): string {
			return $root;
		};
		add_filter( 'theme_root', $filter );
		try {
			$root = WP_CONTENT_DIR . '/my-themes';
			$this->assertSame( 'wp-content/my-themes', self::exported_as( 'themes' ) );
			$root = rtrim( ABSPATH, '/' ) . '/skins';
			$this->assertSame( 'skins', self::exported_as( 'themes' ) );
		} finally {
			remove_filter( 'theme_root', $filter );
		}
	}

	/**
	 * The shapes the settings above give, as sandbox layouts: group, where its directory is (relative to the
	 * sandbox), and the archive prefix of its files.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function data_shapes_of_the_settings(): array {
		return array(
			'upload_path relative: uploads in the WordPress directory' => array( 'uploads', 'files', 'files' ),
			'upload_path in the content directory under another name'  => array( 'uploads', 'wp-content/media', 'wp-content/media' ),
			'theme_root in the content directory under another name'   => array( 'themes', 'wp-content/my-themes', 'wp-content/my-themes' ),
			'theme_root in the WordPress directory'                    => array( 'themes', 'skins', 'skins' ),
		);
	}

	/**
	 * @dataProvider data_shapes_of_the_settings
	 */
	public function test_a_directory_where_such_a_setting_puts_it_is_asked_about_and_kept( string $group, string $where, string $prefix ): void {
		rename( $this->dirs[ $group ], $this->sandbox . '/' . $where );
		$this->dirs[ $group ] = $this->sandbox . '/' . $where;
		$files                = array();
		foreach ( self::backup_files() as $path => $text ) {
			$from = 'wp-content/' . $group . '/';
			$files[ 0 === strpos( $path, $from ) ? $prefix . '/' . substr( $path, strlen( $from ) ) : $path ] = $text;
		}
		$base   = $this->made_backup( $files );
		$before = self::tree( $this->dirs[ $group ] );
		$job    = $this->restore( $base );
		$this->assertSame( Job::PAUSED, $job->status, 'it asks: ' . $job->last_error );
		$this->assertSame( array( RestoreFilesPreflightStep::EMPTY_KIND, RestoreFilesPreflightStep::UNMAPPED_KIND ), self::asked( $job ) );
		$this->assertSame( array( $group ), $this->words( $job, RestoreFilesPreflightStep::EMPTY_KIND )['listed'] );
		$this->assertCount( 1, $this->unmapped( $job ) );
		$this->assertStringStartsWith( $prefix . '/', $this->unmapped( $job )[0] );
		$this->swapped(
			$this->answered(
				$job,
				array(
					RestoreFilesPreflightStep::UNMAPPED_KIND => 'skip',
					RestoreFilesPreflightStep::EMPTY_KIND    => 'keep',
				)
			)
		);
		$this->assertSame( $before, self::tree( $this->dirs[ $group ] ), 'the directory is as it was' );
	}

	/**
	 * Put the plugins under a name of their own and leave a directory with the group's name in the content directory:
	 * its files would be archived at the paths of the plugins group's.
	 */
	private function with_a_directory_at_the_plugins_path(): void {
		$this->laid_out( 'my-plugins' );
		mkdir( $this->dirs['other-content'] . '/plugins/old', 0755, true );
		file_put_contents( $this->dirs['other-content'] . '/plugins/old/old.php', '<?php // Not the site\'s plugins.' );
	}

	const AT_PLUGINS_PATH = 'wp-content/plugins in the content directory is not in the backup: in a backup that path is the "plugins" group\'s, and this site has that group\'s directory in another place.';

	/**
	 * What a backup made without the directory says, and holds.
	 */
	private function assert_made_without_it( Job $job ): void {
		$this->assertSame( Job::COMPLETED, $job->status, 'the export completed: ' . $job->last_error );
		$made = $this->backups_made();
		$this->assertCount( 1, $made );
		$manifest = Manifest::from_json( (string) file_get_contents( Plugin::instance()->directories()->backups() . '/' . $made[0] . '.manifest.json' ) );
		$about    = array_values(
			array_filter(
				$manifest->warnings(),
				static function ( string $warning ): bool {
					return false !== strpos( $warning, 'wp-content/plugins' );
				}
			)
		);
		$this->assertSame( array( self::AT_PLUGINS_PATH ), $about, 'the manifest says it once, as what it is' );
		foreach ( $manifest->warnings() as $warning ) {
			$this->assertStringNotContainsString( 'could not be read', $warning, 'nothing could not be read' );
		}
		$this->assertSame( 1, substr_count( self::log_of( $job ), self::AT_PLUGINS_PATH ), 'and the scan\'s report in the job log' );
		$counts = $manifest->group_counts_declared();
		$this->assertNotNull( $counts );
		$this->assertSame( self::files_in( $this->dirs['plugins'] ), $counts['plugins'], 'the plugins group holds the files of the directory the site uses, and no other' );
		$this->assertGreaterThan( 0, $counts['plugins'], 'the control: it has files' );
	}

	public function test_an_export_nobody_attends_fails_at_a_directory_at_a_groups_path_and_makes_no_backup(): void {
		$this->with_a_directory_at_the_plugins_path();
		$job = $this->export_started( true, null, ExportOptions::UNATTENDED );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'One entry of the content directory has the name of a content group whose directory is in another place on this site (wp-content/plugins).', (string) $job->last_error );
		$this->assertStringContainsString( 'would not be in the backup', (string) $job->last_error );
		$this->assertStringContainsString( '--skip-at-group-paths', (string) $job->last_error );
		$this->assertSame( array(), $this->backups_made() );

		// The control: without that directory the same export completes.
		\WPCheckpoint\Tests\Fixtures\Sandbox::remove( $this->dirs['other-content'] . '/plugins' );
		$this->assertSame( Job::COMPLETED, $this->export_started( true, null, ExportOptions::UNATTENDED )->status );
	}

	public function test_an_export_told_by_its_policy_to_go_on_leaves_the_directory_out_and_says_so(): void {
		$this->with_a_directory_at_the_plugins_path();
		$this->assert_made_without_it( $this->export_started( true, null, array_merge( ExportOptions::UNATTENDED, array( 'group_paths' => 'continue' ) ) ) );
	}

	public function test_an_attended_export_asks_about_the_directory_and_goes_on_when_told_to(): void {
		$this->with_a_directory_at_the_plugins_path();
		$job = $this->export_started(); // The helper's policy answers the other questions, not this one.
		$this->assertSame( Job::PAUSED, $job->status, (string) $job->last_error );
		$this->assertSame( array( 'group_paths' ), self::asked( $job ) );
		$line = $this->words( $job, 'group_paths' );
		$this->assertSame( 'One entry of the content directory has the name of a content group whose directory is in another place on this site (wp-content/plugins). A backup keeps that path for the group\'s files, so the entry and everything in it would not be in the backup. Continue without, or stop?', $line['text'] );
		$this->assertSame( array(), $this->backups_made(), 'nothing is made before the answer' );
		$this->assertNotNull( Plugin::instance()->job_actions()->answer( $job->id, array( 'group_paths' => 'continue' ) ) );
		$this->assert_made_without_it( $this->export_ticked( Plugin::instance()->jobs()->find( $job->id ) ) );
	}

	public function test_an_attended_export_told_to_stop_at_the_directory_makes_no_backup(): void {
		$this->with_a_directory_at_the_plugins_path();
		$job = $this->export_started();
		$this->assertSame( Job::PAUSED, $job->status, (string) $job->last_error );
		$this->assertNotNull( Plugin::instance()->job_actions()->answer( $job->id, array( 'group_paths' => 'stop' ) ) );
		$now = $this->export_ticked( Plugin::instance()->jobs()->find( $job->id ) );
		$this->assertSame( Job::FAILED, $now->status );
		$this->assertStringContainsString( 'The backup was stopped as chosen: One entry of the content directory has the name of a content group', (string) $now->last_error );
		$this->assertSame( array(), $this->backups_made() );
	}

	/**
	 * A group whose directory is the content directory itself is backed up as part of it; a directory in there with
	 * the group's name is at the group's path all the same.
	 */
	public function test_an_export_nobody_attends_fails_at_the_name_of_a_group_set_to_the_content_directory_itself(): void {
		$uploads               = $this->dirs['uploads'];
		$this->dirs['uploads'] = $this->dirs['other-content'];
		$this->assertSame( $this->dirs['other-content'] . '/uploads', $uploads, 'the control: the directory with the group\'s name is in the content directory' );
		$job = $this->export_started( true, null, ExportOptions::UNATTENDED );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( '(wp-content/uploads)', (string) $job->last_error );
		$this->assertSame( array(), $this->backups_made() );
	}
}
