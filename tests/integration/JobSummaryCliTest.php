<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\JobRepository;
use WPCheckpoint\Jobs\RestoreFilesPreflightStep;
use WPCheckpoint\Jobs\RestoreJob;
use WPCheckpoint\Jobs\RestoreSummary;
use WPCheckpoint\Jobs\SwapStep;
use WPCheckpoint\Tests\Fixtures\ActivePlugin;
use WPCheckpoint\Tests\Fixtures\WpCli;
use WP_UnitTestCase;

/**
 * A restore's summary in WP-CLI, as another process shows it from the job's row: "job status" shows it whole (below
 * the table: it has more than one line), "job list" its first line and where to see the rest. The row's message holds
 * only the headline the swap recorded (RestoreSummary); a row whose message is not that headline is shown as stored,
 * in both.
 *
 * Real WP-CLI processes on the test site: the plugin is made active in its tables for the test (and put back after),
 * and the rows are committed (and deleted, committed, at its end).
 *
 * @group wp-cli
 */
final class JobSummaryCliTest extends WP_UnitTestCase {

	/** @var string The wp command ('' when there is none). */
	private $wp = '';

	/** @var int[] The rows this test wrote. */
	private $rows = array();

	public function set_up(): void {
		parent::set_up();
		$this->wp = WpCli::command();
		if ( '' === $this->wp ) {
			$this->markTestSkipped( 'Needs WP-CLI (wp) on the PATH.' );
		}
	}

	public function tear_down(): void {
		\WPCheckpoint\Tests\Fixtures\OpenTransaction::roll_back(); // What the test left uncommitted is not committed by what follows.
		global $wpdb;
		foreach ( $this->rows as $id ) {
			$wpdb->delete( JobRepository::table(), array( 'id' => $id ) );
		}
		$wpdb->query( 'COMMIT' );
		ActivePlugin::off();
		parent::tear_down();
	}

	/**
	 * Run wp on the test site as the kind of site the suite runs on: exit status, standard output, standard error.
	 *
	 * @param string ...$args Arguments.
	 * @return array{0: int, 1: string, 2: string}
	 */
	private function wp( string ...$args ): array {
		$before = array( '--path=' . ABSPATH );
		if ( is_multisite() ) {
			// The test site's wp-config.php is a single site's: the network's constants before WordPress loads.
			$network  = get_network();
			$before[] = '--url=' . $network->domain . $network->path;
			$before[] = '--exec=define( "MULTISITE", true ); define( "SUBDOMAIN_INSTALL", false ); define( "DOMAIN_CURRENT_SITE", ' . var_export( $network->domain, true ) . ' ); define( "PATH_CURRENT_SITE", ' . var_export( $network->path, true ) . ' ); define( "SITE_ID_CURRENT_SITE", ' . (int) $network->id . ' ); define( "BLOG_ID_CURRENT_SITE", ' . (int) $network->site_id . ' );';
		}
		$pipes   = array();
		$process = proc_open( array_merge( array( $this->wp ), $before, $args ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $process );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		return array( proc_close( $process ), $out, $err );
	}

	/**
	 * A completed restore's row, committed: its message and what it recorded.
	 *
	 * @param string               $message  progress_message.
	 * @param array<string, mixed> $recorded options['recorded'].
	 * @return int
	 */
	private function row( string $message, array $recorded ): int {
		global $wpdb;
		$now = time();
		$this->assertSame(
			1,
			$wpdb->insert(
				JobRepository::table(),
				array(
					'type'             => RestoreJob::ID,
					'status'           => Job::COMPLETED,
					'step'             => SwapStep::ID,
					'progress'         => 100,
					'progress_message' => $message,
					'options_json'     => (string) wp_json_encode( array( 'recorded' => $recorded ) ),
					'cursor_json'      => '[]',
					'created_at'       => $now,
					'updated_at'       => $now,
					'finished_at'      => $now,
				)
			)
		);
		$id           = (int) $wpdb->insert_id;
		$this->rows[] = $id;
		$wpdb->query( 'COMMIT' );
		return $id;
	}

	/**
	 * The row of a job in "job list --format=json".
	 *
	 * @param int $id Job id.
	 * @return array<string, mixed>
	 */
	private function listed( int $id ): array {
		list( $status, $out, $err ) = $this->wp( 'wpcheckpoint', 'job', 'list', '--format=json' );
		$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
		foreach ( (array) json_decode( $out, true ) as $row ) {
			if ( $id === (int) ( $row['id'] ?? 0 ) ) {
				return $row;
			}
		}
		$this->fail( "Job {$id} is not in the list: {$out}" );
	}

	public function test_job_status_shows_a_restores_summary_whole_and_job_list_its_first_line_and_where_to_see_the_rest(): void {
		$recorded = array(
			RestoreSummary::RECORD                             => RestoreSummary::headline(),
			RestoreFilesPreflightStep::RECORD_NOT_HELD         => 3,
			RestoreFilesPreflightStep::RECORD_NOT_HELD_UNNAMED => 1,
			RestoreFilesPreflightStep::RECORD_SKIPPED          => 2,
		);
		$summary  = RestoreSummary::text( $recorded );
		$this->assertGreaterThan( 191, strlen( $summary ), 'the control: more than the column holds' );
		ActivePlugin::on();
		$id = $this->row( RestoreSummary::headline(), $recorded );

		list( $status, $out, $err ) = $this->wp( 'wpcheckpoint', 'job', 'status', (string) $id );
		$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
		// Not a terminal: WP-CLI writes the table as tab-separated lines.
		$this->assertMatchesRegularExpression( '/^\|?\s*message\s*[|\t]\s*\(below the table\)\s*\|?$/m', $out, 'the table says it follows' );
		$this->assertStringContainsString( "message:\n  " . implode( "\n  ", explode( "\n", $summary ) ), $out, 'whole, a line for each thing it says' );
		$this->assertStringContainsString( '2 files and directories are missing after the restore (this site had them', $out );
		$this->assertStringContainsString( '1 more of a kind a backup does not hold', $out );

		$this->assertSame( RestoreSummary::headline() . ' (wp wpcheckpoint job status ' . $id . ' shows the full summary)', $this->listed( $id )['message'] );

		// The control: a row whose message is not the recorded headline (an undo given up after the restore, say): as
		// stored, in both.
		$other = $this->row( 'The undo was cancelled before it changed the site: the restored site stays.', $recorded );
		list( $status, $out, $err ) = $this->wp( 'wpcheckpoint', 'job', 'status', (string) $other );
		$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
		$this->assertStringContainsString( 'The undo was cancelled before it changed the site: the restored site stays.', $out );
		$this->assertStringNotContainsString( 'are missing after the restore', $out );
		$this->assertSame( 'The undo was cancelled before it changed the site: the restored site stays.', $this->listed( $other )['message'] );
	}
}
