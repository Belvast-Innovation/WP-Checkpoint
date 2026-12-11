<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Backups\Estimate;
use WPCheckpoint\Cli\ExportCommand;
use WPCheckpoint\Cli\ExportRun;
use WPCheckpoint\Cli\RunLoop;
use WPCheckpoint\Jobs\ExportJob;
use WPCheckpoint\Jobs\ExportOptions;
use WPCheckpoint\Jobs\ExportPlan;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\PreflightStep;
use WPCheckpoint\Jobs\Residue;
use WPCheckpoint\Plugin;
use WPCheckpoint\Support\Deleter;
use WPCheckpoint\Support\Schema;
use WPCheckpoint\Tests\Fixtures\Jobs\JobTestCase;
use WPCheckpoint\Tests\Fixtures\Leftovers;

/**
 * The export job as the plugin registers it, driven the way
 * "wp wpcheckpoint export" drives it (ExportRun with injected output and
 * input): the real WordPress adapter, the table selection against a
 * neighbour installation in the same database, the question on a
 * terminal and without one, and what the command prints.
 */
final class ExportJobTest extends JobTestCase {

	/** @var string */
	private $uploads;

	/** @var string[] */
	private $neighbour = array();

	/** @var string[] */
	private $out = array();

	/** @var string[] */
	private $err = array();

	/** @var callable|null Called with each output or error line (tests that act mid-run). */
	private $on_out;

	public function set_up(): void {
		parent::set_up();
		$this->uploads = wp_upload_dir()['basedir'] . '/wpcexport';
		\WPCheckpoint\Support\Deleter::allow( $this->uploads ); // Made by this test under the site's own directories: registered to be deleted.
		mkdir( $this->uploads . '/images', 0755, true );
		file_put_contents( $this->uploads . '/images/a.jpg', str_repeat( 'jpeg', 500 ) );
		file_put_contents( $this->uploads . '/images/b.txt', 'text' );
	}

	public function tear_down(): void {
		\WPCheckpoint\Tests\Fixtures\OpenTransaction::roll_back(); // What the test left uncommitted is not committed by what follows.
		global $wpdb;
		Deleter::empty_directory( $this->uploads );
		@rmdir( $this->uploads );
		foreach ( $this->neighbour as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		parent::tear_down();
	}

	/**
	 * A second WordPress installation in the same database, under a longer prefix.
	 */
	private function add_neighbour(): void {
		global $wpdb;
		$prefix = $wpdb->base_prefix . 'old_';
		foreach ( array( 'posts', 'postmeta', 'options', 'comments', 'terms', 'term_taxonomy', 'term_relationships', 'users', 'extra' ) as $name ) {
			$table             = $prefix . $name;
			$this->neighbour[] = $table;
			$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$table}` (`id` bigint(20) NOT NULL AUTO_INCREMENT, `v` text, PRIMARY KEY (`id`))" );
			$wpdb->query( "INSERT INTO `{$table}` (`v`) VALUES ('neighbour data')" );
		}
		$this->assertSame( '', $wpdb->last_error );
	}

	private function run_export( array $flags, $input = null ): array {
		$this->out = array();
		$this->err = array();
		$options   = ExportOptions::normalize( array_merge( ExportCommand::options( $flags ), array( 'contents' => array( 'files' => array( 'uploads' ) ) ) ) );
		$job       = Plugin::instance()->jobs()->create( ExportJob::ID, self::$admin_id, array(), $options );
		$code      = $this->driver( $input )->run( $job->id, true, ! empty( $flags['porcelain'] ) );
		return array( $code, $job->id );
	}

	/**
	 * What the last export said and how its job ended, for the message of an assertion on its exit code: the two
	 * outputs apart, the job's status, its step, its error and the end of its log.
	 *
	 * @param int $id The job.
	 */
	private function said( int $id ): string {
		$job = Plugin::instance()->jobs()->find( $id );
		$end = null === $job
			? 'no row'
			: 'status ' . $job->status . ', step "' . $job->step . '", failure kind "' . $job->failure_kind . '", reason "' . $job->failure_reason . '", error: ' . $job->last_error
				. "\nlog (its end):\n" . Plugin::instance()->job_presenter()->log_tail( $job );
		return "The export's exit code.\nstdout:\n" . implode( "\n", $this->out ) . "\nstderr:\n" . implode( "\n", $this->err ) . "\njob {$id}: " . $end;
	}

	private function driver( $input = null ): ExportRun {
		$plugin = Plugin::instance();
		return new ExportRun(
			$plugin->job_actions(),
			$plugin->job_presenter(),
			$plugin->directories(),
			function ( string $line ): void {
				$this->out[] = $line;
				if ( null !== $this->on_out ) {
					call_user_func( $this->on_out, $line );
				}
			},
			function ( string $line ): void {
				$this->err[] = $line;
				if ( null !== $this->on_out ) {
					call_user_func( $this->on_out, $line );
				}
			},
			$input,
			static function (): void {}
		);
	}

	private function work( int $id ): string {
		$job = Plugin::instance()->jobs()->find( $id );
		return Residue::work_dir( $job->storage_path, $job->id );
	}

	private function slug(): string {
		return (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}

	public function test_the_registered_job_backs_up_the_site_and_the_command_names_the_backup(): void {
		$this->assertArrayHasKey( ExportJob::ID, Plugin::instance()->job_types()->all() );
		list( $code, $id ) = $this->run_export( array( 'yes' => true ) );
		$this->assertSame( RunLoop::EXIT_COMPLETED, $code, implode( "\n", array_merge( $this->out, $this->err ) ) );
		$base    = (string) ExportPlan::read( $this->work( $id ), ExportPlan::PLAN )['base'];
		$written = preg_grep( '/^Backup written: backups\/[a-z0-9-]+\.manifest\.json$/', $this->out );
		$this->assertSame( array( 'Backup written: backups/' . $base . '.manifest.json' ), array_values( $written ) );
		$this->assertStringStartsWith( $this->slug() . '-', $base, 'the base name starts with the site address' );
		// Every other line is free of the site: the success line names the file the user acts on.
		foreach ( array_merge( array_diff( $this->out, $written ), $this->err ) as $line ) {
			$this->assertStringNotContainsString( (string) wp_parse_url( home_url(), PHP_URL_HOST ), $line );
			$this->assertStringNotContainsString( $this->slug(), $line );
		}
		$manifest = Manifest::from_json( (string) file_get_contents( Plugin::instance()->directories()->backups() . '/' . $base . '.manifest.json' ) );
		$this->assertSame( home_url(), $manifest->site()['home_url'] );
		$this->assertSame( is_multisite(), $manifest->site()['multisite'] );
		$this->assertGreaterThanOrEqual( 2, $manifest->files_summary()['count'] );
		// The registered job resolves the site's own directories: its manifest says the layout and where each group was.
		$this->assertTrue( $manifest->canonical_layout() );
		$sources = $manifest->group_sources_declared();
		$this->assertSame( array( 'uploads' ), array_keys( $sources ), 'the group this export backs up' );
		$this->assertSame( realpath( wp_get_upload_dir()['basedir'] ), realpath( $sources['uploads'] ), 'where the site has its uploads' );

		// Porcelain: the base name and nothing else on standard output.
		list( $code, $id ) = $this->run_export(
			array(
				'yes'       => true,
				'porcelain' => true,
			)
		);
		$this->assertSame( RunLoop::EXIT_COMPLETED, $code, $this->said( $id ) );
		$this->assertSame( array( (string) ExportPlan::read( $this->work( $id ), ExportPlan::PLAN )['base'] ), $this->out );
	}

	private function reclaim( int $id ): void {
		Deleter::empty_directory( $this->work( $id ) );
		@rmdir( $this->work( $id ) );
	}

	public function test_a_backup_whose_name_is_reclaimed_during_the_command_is_confirmed_by_its_completion(): void {
		// Another request's maintenance reclaims the work directory right after the final tick, before the report.
		$this->on_out = function ( string $line ): void {
			if ( 0 === strpos( $line, 'completed' ) ) {
				$this->reclaim( (int) Plugin::instance()->jobs()->list_jobs( array( 'completed' ), 1 )[0]->id );
			}
		};
		list( $code ) = $this->run_export( array( 'yes' => true, 'porcelain' => true ) );
		$this->on_out = null;
		$this->assertSame( RunLoop::EXIT_COMPLETED, $code, 'the store step has just renamed the backup into place' );
		$this->assertSame( array(), preg_grep( '/^[a-z0-9]/', $this->out ), 'porcelain prints no name it does not have' );
		$said = preg_grep( '/^The backup was written to backups\/, but its file name could not be read: The file plan\.json of this job is missing/', $this->err );
		$this->assertCount( 1, $said, implode( "\n", $this->err ) );
		$this->assertStringNotContainsString( ABSPATH, implode( "\n", $this->err ) );
	}

	public function test_a_backup_that_cannot_be_confirmed_later_exits_with_7(): void {
		list( $code, $id ) = $this->run_export( array( 'yes' => true ) );
		$this->assertSame( RunLoop::EXIT_COMPLETED, $code );
		$work = $this->work( $id );
		$plan = ExportPlan::read( $work, ExportPlan::PLAN );
		$this->assertMatchesRegularExpression( PreflightStep::BASE_PATTERN, (string) $plan['base'] );

		// A name that is not a backup's: never printed, never used as a path.
		ExportPlan::write( $work, ExportPlan::PLAN, array_merge( $plan, array( 'base' => '../../x' ) ) );
		$this->out = array();
		$this->err = array();
		$this->assertSame( ExportRun::EXIT_UNCONFIRMED, $this->driver()->run( $id, true, true ) );
		$this->assertSame( array(), $this->out );
		$this->assertCount( 1, preg_grep( '/^The job completed earlier; its backup can no longer be identified: The file plan\.json of this job does not name a backup/', $this->err ), implode( "\n", $this->err ) );

		// The manifest is gone from backups/.
		ExportPlan::write( $work, ExportPlan::PLAN, $plan );
		$manifest = Plugin::instance()->directories()->backups() . '/' . $plan['base'] . '.manifest.json';
		rename( $manifest, $manifest . '.moved' );
		$this->err = array();
		$this->assertSame( ExportRun::EXIT_UNCONFIRMED, $this->driver()->run( $id, true, false ) );
		$this->assertSame( array( 'The job completed, but its backup is no longer in backups/.' ), array_values( preg_grep( '/backups\//', $this->err ) ) );
		rename( $manifest . '.moved', $manifest );

		// The work directory was reclaimed since: nothing tells whether the backup is still there.
		$this->reclaim( $id );
		$this->out = array();
		$this->err = array();
		$this->assertSame( ExportRun::EXIT_UNCONFIRMED, $this->driver()->run( $id, true, true ) );
		$this->assertSame( array(), $this->out );
		$this->assertCount( 1, preg_grep( '/^The job completed earlier; its backup can no longer be identified: The file plan\.json of this job is missing/', $this->err ), implode( "\n", $this->err ) );
	}

	public function test_another_installation_in_the_same_database_is_left_out_and_can_be_named_back(): void {
		global $wpdb;
		$this->add_neighbour();
		$old = $wpdb->base_prefix . 'old_';
		list( $code, $id ) = $this->run_export( array( 'yes' => true ) );
		$this->assertSame( RunLoop::EXIT_COMPLETED, $code, implode( "\n", $this->err ) );
		$tables = ExportPlan::read( $this->work( $id ), ExportPlan::PLAN )['tables'];
		foreach ( array_diff( $this->neighbour, array( $old . 'extra' ) ) as $table ) {
			$this->assertNotContains( $table, $tables, $table . ' is the neighbour\'s core' );
		}
		$this->assertContains( $old . 'extra', $tables, 'not certainly the neighbour\'s: stays in' );
		$this->assertContains( $wpdb->posts, $tables, 'this site\'s own tables are there' );
		$this->assertNotContains( Schema::jobs_table(), $tables, 'the plugin\'s own job table is never in a backup' );
		$left = preg_grep( '/^Warning: 8 tables with the prefix ' . preg_quote( $old, '/' ) . ' are the core tables of another WordPress installation in the same database and are not in the backup \(for example /', $this->out );
		$this->assertCount( 1, $left, 'the command lists the left-out tables: ' . implode( "\n", $this->out ) );
		$this->assertStringContainsString( '--include-table', (string) reset( $left ) );
		$kept = preg_grep( '/^Warning: 1 other tables with the prefix ' . preg_quote( $old, '/' ) . ' are in the backup although they may belong to that installation \(for example ' . preg_quote( $old, '/' ) . 'extra\)/', $this->out );
		$this->assertCount( 1, $kept, implode( "\n", $this->out ) );

		// Porcelain: the name alone on standard output, the warnings on standard error.
		list( $code, $id ) = $this->run_export( array( 'yes' => true, 'porcelain' => true ) );
		$this->assertSame( RunLoop::EXIT_COMPLETED, $code, $this->said( $id ) );
		$this->assertSame( array( (string) ExportPlan::read( $this->work( $id ), ExportPlan::PLAN )['base'] ), $this->out );
		$this->assertCount( 2, preg_grep( '/^Warning: .* with the prefix ' . preg_quote( $old, '/' ) . '/', $this->err ), implode( "\n", $this->err ) );

		// Named back and named out: exactly those.
		list( $code, $id ) = $this->run_export(
			array(
				'yes'           => true,
				'include-table' => $old . 'options',
				'exclude-table' => $old . 'extra',
			)
		);
		$this->assertSame( RunLoop::EXIT_COMPLETED, $code );
		$tables = ExportPlan::read( $this->work( $id ), ExportPlan::PLAN )['tables'];
		$this->assertContains( $old . 'options', $tables );
		$this->assertNotContains( $old . 'posts', $tables );
		$this->assertNotContains( $old . 'extra', $tables );
		$this->assertCount( 1, preg_grep( '/7 tables with the prefix/', $this->out ) );
		$this->assertCount( 0, preg_grep( '/other tables with the prefix/', $this->out ), 'the one kept table was left out by name' );
	}

	public function test_multisite_sub_sites_are_part_of_the_backup(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		$site = self::factory()->blog->create();
		try {
			list( $code, $id ) = $this->run_export( array( 'yes' => true ) );
			$this->assertSame( RunLoop::EXIT_COMPLETED, $code, implode( "\n", $this->err ) );
			$tables = ExportPlan::read( $this->work( $id ), ExportPlan::PLAN )['tables'];
			$this->assertContains( $wpdb->get_blog_prefix( $site ) . 'posts', $tables, 'a sub-site is this network, not a neighbour' );
			$this->assertContains( $wpdb->base_prefix . 'users', $tables );
			$this->assertCount( 0, preg_grep( '/look like another WordPress installation/', $this->out ) );
		} finally {
			Leftovers::remove_site( $site ); // Created with real tables (the filters are off): committed.
		}
	}

	/**
	 * An export is of the network, whichever of its sites the request that runs it is for: WP-CLI with --url of a
	 * sub-site, a REST request or a cron run on a sub-site's address. There WordPress gives that site's upload
	 * directory ("uploads/sites/N"), and the export took it for the uploads group's. The manifest and the files
	 * index of an export run as a sub-site are the main site's, byte for byte, but for what differs between any two
	 * runs: created_at; the volumes (their names carry the time, their bytes the manifest's copy); and the database
	 * part (when it was exported, and the rows the first run itself changed).
	 */
	public function test_an_export_run_for_a_sub_site_is_the_same_as_one_run_for_the_main_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$site = self::factory()->blog->create();
		try {
			$this->assertNotSame( wp_upload_dir( null, false )['basedir'], ( function () use ( $site ) {
				switch_to_blog( $site );
				$dir = wp_upload_dir( null, false )['basedir'];
				restore_current_blog();
				return $dir;
			} )(), 'the control: WordPress gives a sub-site another upload directory' );
			$described = array();
			foreach ( array( 'main', 'sub' ) as $which ) {
				if ( 'sub' === $which ) {
					switch_to_blog( $site );
				}
				try {
					$roots             = array_column( \WPCheckpoint\Files\ScanRoots::resolve( \WPCheckpoint\Files\ScanRoots::GROUPS )['roots'], 'prefix', 'group' );
					$this->assertSame( 'sub' === $which ? $site : get_main_site_id(), get_current_blog_id(), 'the request is still for the site it was for' );
					$this->assertSame( 'sub' === $which, ms_is_switched(), 'and nothing is left switched' );
					list( $code, $id ) = $this->run_export( array( 'yes' => true, 'files-only' => true ) );
				} finally {
					if ( 'sub' === $which ) {
						restore_current_blog();
					}
				}
				$this->assertSame( RunLoop::EXIT_COMPLETED, $code, $which . ': ' . implode( "\n", $this->err ) );
				$base     = (string) ExportPlan::read( $this->work( $id ), ExportPlan::PLAN )['base'];
				$manifest = json_decode( (string) file_get_contents( Plugin::instance()->directories()->backups() . '/' . $base . '.manifest.json' ), true );
				unset( $manifest['created_at'], $manifest['volumes'], $manifest['database'] );
				$described[ $which ] = array(
					'roots'    => $roots,
					'manifest' => $manifest,
					'index'    => (string) file_get_contents( $this->work( $id ) . '/' . \WPCheckpoint\Jobs\PackStep::PACKED_INDEX ),
				);
			}
			$this->assertGreaterThan( 0, $described['main']['manifest']['files']['count'], 'the control: the main site\'s export has the uploads' );
			$this->assertStringContainsString( 'wpcexport/images/a.jpg', $described['main']['index'] );
			$this->assertSame( $described['main']['roots'], $described['sub']['roots'], 'the roots of every group' );
			$this->assertSame( $described['main']['index'], $described['sub']['index'], 'the files index, byte for byte' );
			$this->assertSame( $described['main']['manifest'], $described['sub']['manifest'], 'the manifest' );
			$this->assertSame( array( 'format', 'format_version', 'required_features', 'kind', 'trigger', 'generator', 'site', 'contents', 'exclusions', 'hashing', 'files', 'embedded', 'encryption', 'warnings' ), array_keys( $described['main']['manifest'] ), 'the control: everything else of the manifest was compared' );
		} finally {
			Leftovers::remove_site( $site ); // Created with real tables (the filters are off): committed.
		}
	}

	/**
	 * A heavy directory: the review asks whether to include it.
	 */
	private function add_heavy_directory(): void {
		mkdir( $this->uploads . '/node_modules/pkg', 0755, true );
		foreach ( array( 'one', 'two' ) as $name ) {
			$h = fopen( $this->uploads . '/node_modules/pkg/' . $name . '.bin', 'wb' );
			ftruncate( $h, 30 * 1048576 ); // Sparse: over the review's 50 MB floor, never read (left out).
			fclose( $h );
		}
	}

	public function test_without_a_terminal_the_question_ends_the_run_with_code_6_and_the_answer_command(): void {
		$this->add_heavy_directory();
		list( $code, $id ) = $this->run_export( array() );
		$this->assertSame( RunLoop::EXIT_PAUSED, $code );
		$this->assertSame( Job::PAUSED, Plugin::instance()->jobs()->find( $id )->status );
		$text = implode( "\n", $this->err );
		$this->assertStringContainsString( '[large_dir_0] Directory wp-content/uploads/wpcexport/node_modules holds 60 MB', $text );
		$this->assertStringContainsString( sprintf( "wp wpcheckpoint job answer %d '{\"large_dir_0\":\"include|exclude\"}'", $id ), $text );
		$this->assertStringContainsString( sprintf( 'wp wpcheckpoint job run %d', $id ), $text );
		$this->assertStringContainsString( '--yes', $text );
		$this->assertStringNotContainsString( (string) wp_parse_url( home_url(), PHP_URL_HOST ), $text );
		$this->assertStringNotContainsString( ABSPATH, $text );
		$this->assertSame( array(), preg_grep( '/^Backup written/', $this->out ) );
		// The printed command works: answer, run again, done.
		Plugin::instance()->job_actions()->answer( $id, array( 'large_dir_0' => 'exclude' ) );
		$this->assertSame( RunLoop::EXIT_COMPLETED, $this->driver()->run( $id, true, false ) );
		$this->assertSame( array( 'wp-content/uploads/wpcexport/node_modules' ), ExportPlan::read( $this->work( $id ), ExportPlan::REVIEW )['decisions']['exclude_paths'] );
	}

	public function test_a_job_cancelled_while_its_question_is_on_the_terminal_ends_with_a_clean_message(): void {
		$this->add_heavy_directory();
		$input = fopen( 'php://memory', 'r+b' );
		fwrite( $input, "exclude\n" );
		rewind( $input );
		// Someone cancels the job (the admin page, another shell) while the prompt waits for the answer.
		$this->on_out = static function ( string $line ): void {
			if ( 0 === strpos( $line, 'Answer (' ) ) {
				$paused = Plugin::instance()->jobs()->list_jobs( array( 'paused' ), 1 );
				Plugin::instance()->job_actions()->cancel( (int) $paused[0]->id );
			}
		};
		list( $code ) = $this->run_export( array(), $input );
		$this->on_out = null;
		fclose( $input );
		$this->assertSame( RunLoop::EXIT_CANCELLED, $code );
		$said = implode( "\n", $this->err );
		$this->assertStringContainsString( 'The answer was not taken:', $said );
		$this->assertStringNotContainsString( ABSPATH, $said );
		$this->assertStringNotContainsString( 'Stack trace', $said );
	}

	public function test_on_a_terminal_the_question_is_asked_and_the_run_goes_on(): void {
		$this->add_heavy_directory();
		$input = fopen( 'php://memory', 'r+b' );
		fwrite( $input, "maybe\nexclude\n" ); // A wrong answer first: asked again.
		rewind( $input );
		list( $code, $id ) = $this->run_export( array(), $input );
		fclose( $input );
		$this->assertSame( RunLoop::EXIT_COMPLETED, $code, implode( "\n", array_merge( $this->out, $this->err ) ) );
		$this->assertCount( 2, preg_grep( '/^Answer \(include \/ exclude\): $/', $this->out ), 'asked twice: the first answer was not a choice' );
		$this->assertSame( array( 'wp-content/uploads/wpcexport/node_modules' ), ExportPlan::read( $this->work( $id ), ExportPlan::REVIEW )['decisions']['exclude_paths'] );
		$options = Plugin::instance()->jobs()->find( $id )->options;
		$this->assertNull( Estimate::seconds_for( 1048576, Estimate::scope( $options ) ), 'an export that waited for an answer is no rate' );
	}

	public function test_a_finished_export_gives_a_time_only_for_exports_of_the_same_scope(): void {
		$this->assertNull( \WPCheckpoint\Support\Options::get( Estimate::RATE_OPTION, null ), 'nothing measured before' );
		list( $code, $id ) = $this->run_export( array( 'yes' => true ) );
		$this->assertSame( RunLoop::EXIT_COMPLETED, $code );
		$options = Plugin::instance()->jobs()->find( $id )->options;
		$rate    = \WPCheckpoint\Support\Options::get( Estimate::RATE_OPTION, null );
		$this->assertGreaterThan( 0, $rate['bytes'], 'the bytes stored' );
		$this->assertGreaterThanOrEqual( 0, $rate['seconds'] );
		$this->assertFalse( $rate['waited'] );
		if ( 0 === (int) $rate['seconds'] ) {
			// A test export can finish within its first second: no rate to divide by, so no time either.
			$this->assertNull( Estimate::seconds_for( 1048576, Estimate::scope( $options ) ) );
			\WPCheckpoint\Support\Options::set( Estimate::RATE_OPTION, array_merge( $rate, array( 'seconds' => 10 ) ) );
		}
		$this->assertIsInt( Estimate::seconds_for( 1048576, Estimate::scope( $options ) ), 'the same scope: a time' );
		$other = $options;
		$other['contents']['files'] = array();
		$this->assertNull( Estimate::seconds_for( 1048576, Estimate::scope( $other ) ), 'a database-only export says nothing about this one' );
	}
}
