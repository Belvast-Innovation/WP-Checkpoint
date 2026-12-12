<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Jobs\RestoreJob;
use WPCheckpoint\Jobs\SwapStep;
use WPCheckpoint\Restore\SiteCheck;
use WPCheckpoint\Support\Schema;
use WPCheckpoint\Tests\Fixtures\ActivePlugin;
use WPCheckpoint\Tests\Fixtures\WpCli;
use WP_UnitTestCase;

/**
 * Under a real WP-CLI older than 2.12 the plugin's commands refuse to run (status 1, nothing on the standard output) and
 * say which version this is and that "wp cli update" settles it; other commands, "wp help wpcheckpoint" among them,
 * run. While a restore job holds the site, the refusal says what comes next for it, from its row: a swap a visitor's
 * request puts back, with the time from which it may; one that stays held until a newer WP-CLI goes on with it. The
 * run's own WP-CLI (2.12 or newer) runs the same command (the control).
 *
 * The older WP-CLI is the one the run hands on (bin/test-integration.sh: WPCHECKPOINT_TEST_OLD_WP): the container's own
 * wp where it is older than 2.12 (the PHP 7.4 image's 2.7.1), or the pinned one WPCHECKPOINT_TEST_OLD_WP_CLI names.
 * Without one the tests are skipped, and fail where WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI=1 (the CI jobs whose image has
 * one).
 *
 * Real WP-CLI processes on the test site: the plugin is made active in its tables for the test (and put back after);
 * the job row is committed for the other process to read, and deleted (and that committed) after.
 *
 * @group wp-cli
 */
final class WpCliMinimumTest extends WP_UnitTestCase {

	/** When a run in WordPress last wrote the job, as the row says: 2026-12-12 10:30:00 UTC. */
	const WROTE = 1797071400;

	/** @var string The older WP-CLI. */
	private $old = '';

	/** @var string The run's own WP-CLI. */
	private $wp = '';

	public function set_up(): void {
		parent::set_up();
		$this->old = (string) getenv( 'WPCHECKPOINT_TEST_OLD_WP' );
		$this->wp  = WpCli::command();
		if ( '' === $this->old || '' === $this->wp ) {
			$why = '' === $this->wp ? 'Needs WP-CLI (wp) on the PATH.' : 'Needs a WP-CLI older than 2.12: the run hands on the container\'s own wp when it is (the PHP 7.4 image\'s 2.7.1), or the pinned one WPCHECKPOINT_TEST_OLD_WP_CLI names (sh bin/wp-cli-pinned.sh 2.7.1 on the host).';
			if ( '1' === getenv( 'WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI' ) ) {
				$this->fail( $why . ' This job is to have one (WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI=1).' );
			}
			$this->markTestSkipped( $why );
		}
	}

	/**
	 * Run a WP-CLI on the test site as the kind of site the suite runs on (as CliHeldGuardTest's wp_watched(): the test
	 * site's wp-config.php is a single site's whatever the suite runs as, so in a multisite run the constants of a
	 * network are defined before WordPress loads, and the process finds the network's storage directory): exit status,
	 * standard output, standard error (read apart).
	 *
	 * @param string $wp      The wp command.
	 * @param string ...$args Arguments.
	 * @return array{0: int, 1: string, 2: string}
	 */
	private function run_wp( string $wp, string ...$args ): array {
		$before = array( $wp, '--path=' . ABSPATH );
		if ( is_multisite() && array( '--version' ) !== $args ) {
			$network  = get_network();
			$before[] = '--url=' . $network->domain . $network->path;
			$before[] = '--exec=define( "MULTISITE", true ); define( "SUBDOMAIN_INSTALL", false ); define( "DOMAIN_CURRENT_SITE", ' . var_export( $network->domain, true ) . ' ); define( "PATH_CURRENT_SITE", ' . var_export( $network->path, true ) . ' ); define( "SITE_ID_CURRENT_SITE", ' . (int) $network->id . ' ); define( "BLOG_ID_CURRENT_SITE", ' . (int) $network->site_id . ' );';
		}
		$pipes   = array();
		$process = proc_open( array_merge( $before, $args ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $process );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		return array( proc_close( $process ), $out, $err );
	}

	/**
	 * The older WP-CLI's version, as it says it: older than 2.12, or the test fails.
	 *
	 * @return string
	 */
	private function old_version(): string {
		list( $status, $out, $err ) = $this->run_wp( $this->old, '--version' );
		$version                    = WpCli::parse_version( $out );
		$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
		$this->assertNotSame( '', $version, $out );
		$this->assertTrue( version_compare( $version, '2.12.0', '<' ), "the control: {$version} is older than 2.12" );
		return $version;
	}

	public function test_under_an_older_wp_cli_the_plugins_commands_refuse_and_say_why_and_other_commands_run(): void {
		$version = $this->old_version();
		ActivePlugin::on();
		try {
			list( $status, $out, $err ) = $this->run_wp( $this->old, 'wpcheckpoint', 'job', 'list', '--format=json' );
			$this->assertSame( 1, $status, "refused.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertSame( '', $out, 'nothing ran' );
			$this->assertStringContainsString( "Error: WP Checkpoint's commands need WP-CLI 2.12 or newer, and this is WP-CLI {$version}. Run wp cli update (or put a newer wp-cli.phar in place of this one), then run the command again.", $err );

			list( $status, $out, $err ) = $this->run_wp( $this->old, 'wpcheckpoint', 'export' );
			$this->assertSame( 1, $status, "every command of the plugin's.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertStringContainsString( 'need WP-CLI 2.12 or newer', $err );

			// Other commands run, and the help names the plugin's commands.
			list( $status, $out, $err ) = $this->run_wp( $this->old, 'option', 'get', 'siteurl' );
			$this->assertSame( 0, $status, "another command runs.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertNotSame( '', trim( $out ) );
			$this->assertStringNotContainsString( 'need WP-CLI 2.12', $err );
			list( $status, $out, $err ) = $this->run_wp( $this->old, 'help', 'wpcheckpoint' );
			$this->assertSame( 0, $status, "help runs.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertStringContainsString( 'job', $out );

			// The control: the run's own WP-CLI, 2.12 or newer, runs the same command.
			list( $status, $out, $err ) = $this->run_wp( $this->wp, 'wpcheckpoint', 'job', 'list', '--format=json' );
			$this->assertSame( 0, $status, "runs under the run's WP-CLI.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertIsArray( json_decode( $out, true ), $out );
		} finally {
			ActivePlugin::off();
		}
	}

	public function test_while_a_restore_holds_the_site_the_refusal_says_what_comes_next_for_it(): void {
		global $wpdb;
		$this->old_version();
		ActivePlugin::on();
		$table = $wpdb->base_prefix . Schema::JOBS_TABLE;
		$id    = 0;
		try {
			// Made by the run's own WP-CLI, as LoaderRealSiteTest makes its job: made here, the jobs table would be checked
			// under the test library's filter, which makes tables temporary (and they hide the real ones afterwards).
			list( $status, $out, $err ) = $this->run_wp( $this->wp, 'eval', 'echo \WPCheckpoint\Plugin::instance()->jobs()->create( ' . var_export( RestoreJob::ID, true ) . ', 1, array(), array( "base" => "example-20260918-100000-a1b2" ) )->id;' );
			$this->assertSame( 0, $status, "the job is made.\nstdout: {$out}\nstderr: {$err}" );
			$id = (int) trim( $out );
			$this->assertGreaterThan( 0, $id, $out );
			$wpdb->query( 'COMMIT' ); // So that the row is seen.

			// Not holding the site yet (queued, untouched): the refusal says nothing of a held site. The same command
			// says it below, once the row holds the site.
			list( $status, $out, $err ) = $this->run_wp( $this->old, 'wpcheckpoint', 'job', 'list' );
			$this->assertSame( 1, $status, "refused.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertStringContainsString( 'need WP-CLI 2.12 or newer', $err );
			$this->assertStringNotContainsString( 'Meanwhile', $err );

			// On a network the swap records the network before it enters the site, and a run without WordPress takes on
			// only a job that has it (WebRun): recorded here as the swap would.
			$options = array( 'base' => 'example-20260918-100000-a1b2' );
			if ( is_multisite() ) {
				$options['recorded'] = array( SwapStep::NETWORK_RECORD => get_current_network_id() );
			}
			$at = function ( array $cursor, int $locked_until = 0 ) use ( $wpdb, $table, $id, $options ): void {
				$wpdb->update(
					$table,
					array(
						'options_json' => wp_json_encode( $options ),
						'status'       => 'running',
						'step'         => SwapStep::ID,
						'cursor_json'  => wp_json_encode( $cursor ),
						'site_state'   => 1,
						'wp_run_at'    => self::WROTE,
						'lock_token'   => $locked_until > 0 ? 'a-lease-of-the-test' : '',
						'locked_until' => $locked_until,
					),
					array( 'id' => $id )
				);
				$this->assertSame( '', $wpdb->last_error );
				$wpdb->query( 'COMMIT' );
			};

			// A swap a visitor's request puts back.
			$at( array( 'phase' => 'dirs' ) );
			list( $status, $out, $err ) = $this->run_wp( $this->old, 'wpcheckpoint', 'job', 'run', (string) $id );
			$this->assertSame( 1, $status, "refused.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertSame( '', $out, 'nothing ran' );
			$this->assertStringContainsString( 'need WP-CLI 2.12 or newer', $err );
			$this->assertStringContainsString( "Meanwhile a restore holds this site, and this WP-CLI cannot run the commands that finish it or put it back. Restore job {$id}: a visitor's request after 2026-12-12 10:40 UTC (10 minutes after a run in WordPress last wrote the job) is to put the site back as it was, once it finds the restore's files in place;", $err );

			// Its lease, judged on the database's clock: live, the job is at work in another process; run out (a claim
			// would count one takeover, below the limit), the visitor's request is said again.
			$db_now = (int) $wpdb->get_var( 'SELECT UNIX_TIMESTAMP()' );
			$at( array( 'phase' => 'dirs' ), $db_now + 600 );
			list( $status, $out, $err ) = $this->run_wp( $this->old, 'wpcheckpoint', 'job', 'list' );
			$this->assertSame( 1, $status, "refused.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertStringContainsString( "Restore job {$id} is at work on the site in another process.", $err );
			$this->assertStringNotContainsString( 'a visitor\'s request after', $err );
			$at( array( 'phase' => 'dirs' ), $db_now - 60 );
			list( $status, $out, $err ) = $this->run_wp( $this->old, 'wpcheckpoint', 'job', 'list' );
			$this->assertSame( 1, $status, "refused.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertStringContainsString( "Restore job {$id}: a visitor's request after 2026-12-12 10:40 UTC", $err );
			$this->assertStringNotContainsString( 'at work on the site', $err );

			// One no visitor's request puts back: swapped in and checked.
			$at(
				array(
					'phase'   => 'committed',
					'post'    => 'forget',
					'verdict' => SiteCheck::PASSED,
				)
			);
			list( $status, $out, $err ) = $this->run_wp( $this->old, 'wpcheckpoint', 'job', 'list' );
			$this->assertSame( 1, $status, "refused.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertStringContainsString( "Restore job {$id} holds the site until WP-CLI 2.12 or newer goes on with it (wp wpcheckpoint job list says how): from where it stands, no visitor's request puts the site back.", $err );
			$this->assertStringNotContainsString( 'a visitor\'s request after', $err );

			// The control: the run's own WP-CLI runs the command, and lists the job.
			list( $status, $out, $err ) = $this->run_wp( $this->wp, 'wpcheckpoint', 'job', 'list', '--format=json' );
			$this->assertSame( 0, $status, "runs under the run's WP-CLI.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertContains( $id, array_map( 'intval', array_column( (array) json_decode( $out, true ), 'id' ) ), $out );
		} finally {
			if ( $id > 0 ) {
				$wpdb->query( 'ROLLBACK' );
				$wpdb->delete( $table, array( 'id' => $id ) );
				$wpdb->query( 'COMMIT' );
			}
			ActivePlugin::off();
		}
	}
}
