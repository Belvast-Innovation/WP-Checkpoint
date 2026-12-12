<?php

namespace WPCheckpoint\Tests\Integration;

use WPCheckpoint\Admin\Notices;
use WPCheckpoint\Backups\Estimate;
use WPCheckpoint\Jobs\JobRepository;
use WPCheckpoint\Jobs\Loopback;
use WPCheckpoint\Plugin;
use WPCheckpoint\Restore\HeldCron;
use WPCheckpoint\Restore\Maintenance;
use WPCheckpoint\Tests\Fixtures\ActivePlugin;
use WPCheckpoint\Tests\Fixtures\RealAbspath;
use WPCheckpoint\Tests\Fixtures\StorageDirs;
use WPCheckpoint\Tests\Fixtures\WpCli;
use WP_UnitTestCase;

/**
 * While a restore holds the site (a held maintenance file of this plugin's in the WordPress directory, or its held data
 * file alone once .maintenance was deleted), another WP-CLI process runs no command but this plugin's own and help:
 * "wp cron event run --due-now" is refused and runs no event. With neither file the same command runs the event (the
 * control). And WordPress starts no cron while the site is held (Restore\HeldCron): in a command let through on a held
 * site, in a job run that takes hold of the site as it runs, wherever WordPress hooks its cron; a hold that cannot be
 * told is taken as one, and said.
 *
 * Real WP-CLI processes on the test site: the plugin is made active in its tables for the test (and put back after),
 * and the maintenance file is put in the real ABSPATH through RealAbspath (the registered exception).
 *
 * @group wp-cli
 */
final class CliHeldGuardTest extends WP_UnitTestCase {

	const HOOK = 'wpcheckpoint_test_held_guard';
	const RAN  = 'wpcheckpoint_test_held_guard_ran';

	/** What this plugin's commands say while cron is kept from starting (Restore\HeldCron::said()). */
	const NO_CRON = 'scheduled events (WP-Cron) do not run on this site while a restore holds it';

	/** @var string The wp command ('' when there is none). */
	private $wp = '';

	public function set_up(): void {
		parent::set_up();
		RealAbspath::claim();
		$this->wp = trim( (string) shell_exec( 'command -v wp' ) );
		if ( '' === $this->wp ) {
			$this->markTestSkipped( 'Needs WP-CLI (wp) on the PATH.' );
		}
	}

	/**
	 * Run wp on the test site: exit status, standard output, standard error (read apart).
	 *
	 * @param string ...$args Arguments.
	 * @return array{0: int, 1: string, 2: string}
	 */
	private function wp( string ...$args ): array {
		$pipes   = array();
		$process = proc_open( array_merge( array( $this->wp, '--path=' . ABSPATH ), $args ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $process );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		return array( proc_close( $process ), $out, $err );
	}

	/**
	 * Whether the event's callback ran in the other process (the option it writes, read past any cache).
	 *
	 * @return bool
	 */
	private function ran(): bool {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		return 'yes' === $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::RAN ) );
	}

	/**
	 * Run wp on the test site with its --path spelled as given: exit status, standard output, standard error.
	 *
	 * @param string $path    The WordPress directory, as WP-CLI is told it.
	 * @param string ...$args Arguments.
	 * @return array{0: int, 1: string, 2: string}
	 */
	private function wp_at( string $path, string ...$args ): array {
		$pipes   = array();
		$process = proc_open( array_merge( array( $this->wp, '--path=' . $path ), $args ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $process );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		return array( proc_close( $process ), $out, $err );
	}

	/**
	 * Run wp on the test site as the kind of site the suite runs on: the test site's wp-config.php is a single site's
	 * whatever the suite runs as, so in a multisite run the constants of a network are defined before WordPress loads.
	 * Every HTTP request of the process is answered before it is sent, and named on its standard error, and so is
	 * each of DISABLE_WP_CRON and ALTERNATE_WP_CRON when it is defined.
	 *
	 * @param string ...$args Arguments.
	 * @return array{0: int, 1: string, 2: string}
	 */
	private function wp_watched( string ...$args ): array {
		$before = array( '--exec=WP_CLI::add_wp_hook( "pre_http_request", static function ( $answer, $sent, $url ) { fwrite( STDERR, "REQUEST " . $url . "\n" ); return array( "headers" => array(), "body" => "", "response" => array( "code" => 200, "message" => "OK" ), "cookies" => array(), "filename" => null ); }, 10, 3 ); WP_CLI::add_wp_hook( "wp_loaded", static function () { foreach ( array( "DISABLE_WP_CRON", "ALTERNATE_WP_CRON" ) as $name ) { if ( defined( $name ) ) { fwrite( STDERR, $name . " is defined\n" ); } } } );' );
		if ( is_multisite() ) {
			$network  = get_network();
			$before[] = '--url=' . $network->domain . $network->path;
			$before[] = '--exec=define( "MULTISITE", true ); define( "SUBDOMAIN_INSTALL", false ); define( "DOMAIN_CURRENT_SITE", ' . var_export( $network->domain, true ) . ' ); define( "PATH_CURRENT_SITE", ' . var_export( $network->path, true ) . ' ); define( "SITE_ID_CURRENT_SITE", ' . (int) $network->id . ' ); define( "BLOG_ID_CURRENT_SITE", ' . (int) $network->site_id . ' );';
		}
		return $this->wp( ...array_merge( $before, $args ) );
	}

	/**
	 * Whether WordPress's cron lock is in the main site's options table (read past any cache).
	 *
	 * @return bool
	 */
	private function cron_locked(): bool {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		return null !== $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = '_transient_doing_cron'" );
	}

	/**
	 * Take WordPress's cron lock away: it keeps the next process from starting cron for a minute.
	 *
	 * @return void
	 */
	private function unlock_cron(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' ); // So that what another process wrote is seen, and deleted.
		delete_transient( 'doing_cron' );
		$wpdb->query( 'COMMIT' );
		$this->assertFalse( $this->cron_locked() );
	}

	/**
	 * The states in which a site counts as held: the files put in the WordPress directory. The one of a name that ends
	 * in "unreadable" cannot be read (left out for root, who can read it all the same).
	 *
	 * @return array<string, array<string, string>> File name => its code.
	 */
	private function held_states(): array {
		$file = new Maintenance( ABSPATH, Maintenance::new_mark() );
		$states = array(
			'both files'          => array(
				Maintenance::DATA => $file->data( Maintenance::held() ),
				Maintenance::FILE => Maintenance::CODE,
			),
			'the data file alone' => array( Maintenance::DATA => $file->data( Maintenance::held() ) ),
			'the code alone'      => array( Maintenance::FILE => Maintenance::CODE ),
		);
		if ( function_exists( 'posix_geteuid' ) && 0 !== posix_geteuid() ) {
			// A time that holds nothing, were it read.
			$states['a data file, unreadable'] = array( Maintenance::DATA => $file->data( 1800000000 ) );
		}
		return $states;
	}

	public function test_a_command_let_through_on_a_held_site_does_not_start_wordpress_cron(): void {
		global $wpdb;
		$list = array( 'wpcheckpoint', 'job', 'list', '--format=json' );
		ActivePlugin::on();
		try {
			list( $status, $out, $err ) = $this->wp_watched( 'eval', 'echo is_multisite() ? "network" : "single site";' );
			$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
			$this->assertSame( is_multisite() ? 'network' : 'single site', $out, 'the process runs on the kind of site the suite does' );

			wp_schedule_single_event( time() - 60, self::HOOK );
			$wpdb->query( 'COMMIT' );
			// The control: with no restore, the same commands leave the lock and ask for wp-cron.php as they end.
			foreach ( array( $list, array( 'help', 'cron' ) ) as $args ) {
				$this->unlock_cron();
				list( $status, $out, $err ) = $this->wp_watched( ...$args );
				$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
				$this->assertTrue( $this->cron_locked(), 'The control: WordPress starts cron in wp ' . implode( ' ', $args ) . ".\nstdout: {$out}\nstderr: {$err}" );
				$this->assertMatchesRegularExpression( '#^REQUEST \S+/wp-cron\.php\?doing_wp_cron=#m', $err );
				$this->assertStringNotContainsString( self::NO_CRON, $err );
			}

			foreach ( $this->held_states() as $state => $files ) {
				foreach ( $files as $name => $code ) {
					RealAbspath::write( $name, $code );
				}
				if ( 'unreadable' === substr( $state, -10 ) ) {
					$this->assertTrue( chmod( rtrim( ABSPATH, '/' ) . '/' . Maintenance::DATA, 0 ) );
					clearstatcache();
				}
				$this->assertNotSame( Maintenance::NONE, Maintenance::held_evidence( ABSPATH )[0], "{$state}: the control: the site is held, or cannot be told not to be" );
				foreach ( array( $list, array( 'help', 'cron' ) ) as $args ) {
					$this->unlock_cron();
					$what                       = $state . ', wp ' . implode( ' ', $args );
					list( $status, $out, $err ) = $this->wp_watched( ...$args );
					$said                       = "{$what}\nstdout: {$out}\nstderr: {$err}";
					$this->assertSame( 0, $status, $said );
					$this->assertFalse( $this->cron_locked(), 'No lock. ' . $said );
					$this->assertStringNotContainsString( 'REQUEST ', $err, 'No request. ' . $said );
					$this->assertStringNotContainsString( 'DISABLE_WP_CRON', $err, 'The site\'s own setting is not made. ' . $said );
					if ( 'wpcheckpoint' === $args[0] ) {
						$this->assertStringContainsString( self::NO_CRON, $err, 'This plugin\'s command says so. ' . $said );
					} else {
						$this->assertStringNotContainsString( self::NO_CRON, $err, 'Another command says nothing of it. ' . $said );
					}
				}
				foreach ( array_keys( $files ) as $name ) {
					chmod( rtrim( ABSPATH, '/' ) . '/' . $name, 0644 );
					RealAbspath::remove( $name );
				}
			}

			// The control once more: nothing but the hold kept cron from starting above (the event is still due).
			$this->unlock_cron();
			list( $status, $out, $err ) = $this->wp_watched( ...$list );
			$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
			$this->assertTrue( $this->cron_locked(), "The control, after.\nstdout: {$out}\nstderr: {$err}" );
		} finally {
			$this->leave_no_trace();
		}
	}

	public function test_wherever_wordpress_hooks_its_cron_a_command_on_a_held_site_starts_none(): void {
		// A WordPress that starts its cron from elsewhere: moved, before any plugin is loaded (ms_loaded on a network,
		// whose plugins load before muplugins_loaded). The hold is judged when cron would start, wherever that is.
		$move = '--exec=$move = static function () { if ( remove_action( "init", "wp_cron" ) ) { add_action( "wp_loaded", "wp_cron" ); } }; WP_CLI::add_wp_hook( "ms_loaded", $move ); WP_CLI::add_wp_hook( "muplugins_loaded", $move );';
		$list = array( $move, 'wpcheckpoint', 'job', 'list', '--format=json' );
		$file = new Maintenance( ABSPATH, Maintenance::new_mark() );
		ActivePlugin::on();
		try {
			wp_schedule_single_event( time() - 60, self::HOOK );
			$this->unlock_cron();
			list( $status, $out, $err ) = $this->wp_watched( ...$list );
			$this->assertSame( 0, $status, "stdout: {$out}\nstderr: {$err}" );
			$this->assertTrue( $this->cron_locked(), 'the control: not held, cron starts from where it was moved' );
			$this->assertMatchesRegularExpression( '#^REQUEST \S+/wp-cron\.php\?doing_wp_cron=#m', $err );

			RealAbspath::write( Maintenance::DATA, $file->data( Maintenance::held() ) );
			$this->unlock_cron();
			list( $status, $out, $err ) = $this->wp_watched( ...$list );
			$this->assertSame( 0, $status, "The command runs.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertIsArray( json_decode( $out, true ), $out );
			$this->assertFalse( $this->cron_locked(), "No lock.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertStringNotContainsString( 'REQUEST ', $err, 'No request.' );
			$this->assertStringContainsString( self::NO_CRON, $err, 'and the command says so' );

			// A command that is refused starts nothing, and is told why it is refused.
			$this->unlock_cron();
			list( $status, $out, $err ) = $this->wp_watched( $move, 'option', 'get', 'home' );
			$this->assertSame( 1, $status, "stdout: {$out}\nstderr: {$err}" );
			$this->assertStringContainsString( 'A restore holds this site', $err );
			$this->assertFalse( $this->cron_locked() );
		} finally {
			$this->leave_no_trace();
		}
	}

	public function test_the_rule_answers_last_whatever_another_filter_makes_ready(): void {
		$this->assertSame( PHP_INT_MAX, has_filter( 'pre_get_ready_cron_jobs', array( HeldCron::class, 'ready' ) ), 'hooked last' );
		$due     = array( time() - 60 => array( self::HOOK => array() ) );
		$another = static function () use ( $due ) {
			return $due;
		};
		// In the cron option nothing is due: what is due is only what the other filter gives, and that is what is judged.
		$option = static function () {
			return array(
				time() + 3600 => array( self::HOOK => array() ),
				'version'     => 2,
			);
		};
		add_filter( 'pre_option_cron', $option );
		add_filter( 'pre_get_ready_cron_jobs', $another, 1000 );
		try {
			remove_filter( 'pre_get_ready_cron_jobs', $another, 1000 );
			$this->assertSame( array(), wp_get_ready_cron_jobs(), 'the control: in the cron option nothing is due' );
			$this->assertSame( array(), apply_filters( 'pre_get_ready_cron_jobs', null ), 'nothing due: no events, so that WordPress does not look again a moment later' );
			add_filter( 'pre_get_ready_cron_jobs', $another, 1000 );
			$this->assertSame( $due, wp_get_ready_cron_jobs(), 'the control: not held, what the other filter makes ready is ready' );
			RealAbspath::write( Maintenance::DATA, ( new Maintenance( ABSPATH, Maintenance::new_mark() ) )->data( Maintenance::held() ) );
			$this->assertSame( array(), wp_get_ready_cron_jobs(), 'held: nothing is ready' );
		} finally {
			remove_filter( 'pre_get_ready_cron_jobs', $another, 1000 );
			remove_filter( 'pre_option_cron', $option );
			foreach ( RealAbspath::listing() as $left ) {
				RealAbspath::remove( basename( $left ) );
			}
		}
	}

	public function test_a_hold_that_cannot_be_told_keeps_cron_from_starting_and_is_said_on_every_admin_page_and_command(): void {
		if ( ! function_exists( 'posix_geteuid' ) || 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Needs a user that a file can be made unreadable to.' );
		}
		$data    = rtrim( ABSPATH, '/' ) . '/' . Maintenance::DATA;
		$notices = new Notices( Plugin::instance()->directories() );
		$none    = static function (): array {
			return array();
		};
		try {
			wp_schedule_single_event( time() - 60, self::HOOK );
			// A data file with a time that holds nothing: read, the site is not held.
			RealAbspath::write( Maintenance::DATA, ( new Maintenance( ABSPATH, Maintenance::new_mark() ) )->data( 1800000000 ) );
			$this->assertSame( array( Maintenance::NONE, '' ), Maintenance::held_evidence( ABSPATH ), 'the control: read, it holds nothing' );
			$this->assertArrayHasKey( self::HOOK, (array) array_merge( ...array_values( wp_get_ready_cron_jobs() ) ), 'the control: the event is ready' );
			$this->assertArrayNotHasKey( HeldCron::NOTICE, $notices->everywhere() );
			$this->assertNotContains( HeldCron::said(), Plugin::instance()->half_swapped_warnings( $none ) );

			$this->assertTrue( chmod( $data, 0 ) );
			clearstatcache();
			$this->assertSame( array( Maintenance::UNKNOWN, Maintenance::UNTOLD_DATA ), Maintenance::held_evidence( ABSPATH ), 'the control: it cannot be read' );
			$this->assertSame( array(), wp_get_ready_cron_jobs(), 'taken as held: nothing is ready' );
			$everywhere = $notices->everywhere();
			$this->assertArrayHasKey( HeldCron::NOTICE, $everywhere, 'every admin page says so' );
			$this->assertSame( HeldCron::said(), $everywhere[ HeldCron::NOTICE ]['message'] );
			$this->assertFalse( $everywhere[ HeldCron::NOTICE ]['dismissible'], 'and it is not dismissed: it goes when the file can be read' );
			$this->assertContains( HeldCron::said(), Plugin::instance()->half_swapped_warnings( $none ), 'and every wp wpcheckpoint command' );

			$this->assertTrue( chmod( $data, 0644 ) );
			clearstatcache();
			$this->assertArrayHasKey( self::HOOK, (array) array_merge( ...array_values( wp_get_ready_cron_jobs() ) ), 'readable again: ready again' );
			$this->assertArrayNotHasKey( HeldCron::NOTICE, $notices->everywhere() );
		} finally {
			if ( file_exists( $data ) ) {
				chmod( $data, 0644 );
			}
			foreach ( RealAbspath::listing() as $left ) {
				RealAbspath::remove( basename( $left ) );
			}
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * What became of WordPress's cron in a "wp wpcheckpoint job run" process on a site that is not held when the
	 * process starts, and that it takes hold of as it runs ($hold), or not: as the swap does, through Maintenance::put()
	 * and hold() with a mark and a runtime's hash (the files are the very ones a swap writes, but the runtime the hash
	 * names is not there: nothing that judges whether the site is held reads it). It takes hold once WordPress is
	 * loaded, as the command is about to run: the plugin's guard has let the command through by then.
	 *
	 * What it says, at the start of the command and as the process ends (on shutdown, before WordPress's cron, which
	 * WordPress hooks there at 10): whether the site is held then, and how many due events WordPress would take as
	 * ready; for the request of wp-cron.php, whether it was sent on shutdown and whether the site was held then; and
	 * whether the process left the cron lock.
	 *
	 * @param bool $hold Whether the process takes hold of the site.
	 * @return array<string, mixed>
	 */
	private function job_run_that_holds( bool $hold ): array {
		global $wpdb;
		$make                       = 'echo \WPCheckpoint\Plugin::instance()->jobs()->create( \WPCheckpoint\Jobs\EstimateJob::ID, 0 )->id;';
		list( $status, $out, $err ) = $this->wp_watched( 'eval', $make );
		$this->assertSame( 0, $status, "a job is made.\nstdout: {$out}\nstderr: {$err}" );
		$this->assertSame( 1, preg_match( '/\A[0-9]+\z/', trim( $out ) ), $out . $err );
		$id = (int) trim( $out );
		$this->unlock_cron(); // The process that made the job left it.

		$said  = 'static function ( string $when ) { fwrite( STDERR, $when . " held=" . (int) \WPCheckpoint\Restore\Maintenance::held_in( ABSPATH ) . "\n" ); }';
		$take  = $hold ? '$f = new \WPCheckpoint\Restore\Maintenance( ABSPATH, \WPCheckpoint\Restore\Maintenance::new_mark(), hash( "sha256", "a runtime" ) ); $f->put( time() ); $f->hold();' : '';
		$watch = '--exec=$said = ' . $said . '; '
			. 'WP_CLI::add_hook( "before_run_command", static function () use ( $said ) { $said( "START" ); ' . $take . ' } ); '
			. 'WP_CLI::add_wp_hook( "shutdown", static function () { $due = 0; foreach ( wp_get_ready_cron_jobs() as $hooks ) { $due += isset( $hooks[ ' . var_export( self::HOOK, true ) . ' ] ) ? 1 : 0; } fwrite( STDERR, "SHUTDOWN held=" . (int) \WPCheckpoint\Restore\Maintenance::held_in( ABSPATH ) . " due=" . $due . "\n" ); }, 9 ); '
			. 'WP_CLI::add_wp_hook( "pre_http_request", static function ( $answer, $sent, $url ) { if ( false !== strpos( (string) $url, "/wp-cron.php" ) ) { fwrite( STDERR, "CRON shutdown=" . (int) doing_action( "shutdown" ) . " held=" . (int) \WPCheckpoint\Restore\Maintenance::held_in( ABSPATH ) . "\n" ); } return $answer; }, 9, 3 );';
		try {
			list( $status, $out, $err ) = $this->wp_watched( $watch, 'wpcheckpoint', 'job', 'run', (string) $id );
			$this->assertStringNotContainsString( 'Fatal error', $out . $err, "stdout: {$out}\nstderr: {$err}" );
			$seen = array(
				'at the start, held'       => preg_match( '/^START held=1$/m', $err ),
				'on shutdown, held'        => preg_match( '/^SHUTDOWN held=1 /m', $err ),
				'on shutdown, due events'  => preg_match( '/^SHUTDOWN held=\d due=(\d+)$/m', $err, $due ) ? (int) $due[1] : null,
				'wp-cron.php requested'    => preg_match( '#^REQUEST \S+/wp-cron\.php\?doing_wp_cron=#m', $err ),
				'requested on shutdown'    => preg_match( '/^CRON shutdown=1 /m', $err ),
				'requested while held'     => preg_match( '/^CRON shutdown=\d held=1$/m', $err ),
				'the cron lock left'       => $this->cron_locked(),
				'the site held, after'     => Maintenance::held_in( ABSPATH ),
				'what the process said'    => "exit {$status}\nstdout: {$out}\nstderr: {$err}",
			);
		} finally {
			$wpdb->query( 'COMMIT' );
			$wpdb->delete( JobRepository::table(), array( 'id' => $id ) );
			wp_unschedule_hook( Loopback::HOOK );
			delete_option( Estimate::OPTION );
			delete_site_option( Estimate::OPTION );
			$wpdb->query( 'COMMIT' );
			foreach ( RealAbspath::listing() as $left ) {
				RealAbspath::remove( basename( $left ) );
			}
		}
		return $seen;
	}

	public function test_a_job_run_that_takes_hold_of_the_site_as_it_runs_starts_no_cron_as_it_ends(): void {
		$storage = StorageDirs::listing();
		ActivePlugin::on();
		try {
			wp_schedule_single_event( time() - 60, self::HOOK );
			$this->unlock_cron();
			// The control: the same process with the site not held starts cron as it ends, and the test sees it do so.
			$seen = $this->job_run_that_holds( false );
			$said = array_pop( $seen );
			$this->assertSame(
				array(
					'at the start, held'      => 0,
					'on shutdown, held'       => 0,
					'on shutdown, due events' => 1,
					'wp-cron.php requested'   => 1,
					'requested on shutdown'   => 1,
					'requested while held'    => 0,
					'the cron lock left'      => true,
					'the site held, after'    => false,
				),
				$seen,
				'The control. ' . $said
			);

			$this->unlock_cron();
			$seen = $this->job_run_that_holds( true );
			$said = array_pop( $seen );
			$this->assertSame(
				array(
					'at the start, held'      => 0,
					'on shutdown, held'       => 1,
					'on shutdown, due events' => 0,
					'wp-cron.php requested'   => 0,
					'requested on shutdown'   => 0,
					'requested while held'    => 0,
					'the cron lock left'      => false,
					'the site held, after'    => true,
				),
				$seen,
				'Held as it runs. ' . $said
			);
		} finally {
			$this->leave_no_trace();
			StorageDirs::remove_made_since( $storage );
		}
	}

	/**
	 * Take away what a test put on the test site, committed.
	 *
	 * @return void
	 */
	private function leave_no_trace(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' ); // So that what the other processes wrote is seen, and deleted.
		$data = rtrim( ABSPATH, '/' ) . '/' . Maintenance::DATA;
		if ( file_exists( $data ) ) {
			chmod( $data, 0644 );
		}
		foreach ( RealAbspath::listing() as $left ) {
			RealAbspath::remove( basename( $left ) );
		}
		wp_clear_scheduled_hook( self::HOOK );
		delete_option( self::RAN );
		delete_transient( 'doing_cron' );
		ActivePlugin::off(); // Commits.
	}

	/**
	 * The test site's WordPress directory, spelled with a dot segment.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function dotted_paths(): array {
		$site = rtrim( ABSPATH, '/' );
		return array(
			'a "." segment'  => array( 'a "." segment', dirname( $site ) . '/./' . basename( $site ) . '/' ),
			'a ".." segment' => array( 'a ".." segment', $site . '/wp-includes/../' ),
		);
	}

	/**
	 * @dataProvider dotted_paths
	 *
	 * @param string $what   The spelling.
	 * @param string $dotted The directory, spelled so.
	 */
	public function test_a_wordpress_directory_spelled_with_dots_is_not_taken_for_one_that_cannot_be_told( string $what, string $dotted ): void {
		WpCli::needs_spelling( $this, $dotted );
		ActivePlugin::on();
		try {
			$this->assertSame( realpath( ABSPATH ), realpath( $dotted ), $what . ': the control: the same directory' );
			list( $status, $out, $err ) = $this->wp_at( $dotted, 'eval', 'echo ABSPATH;' );
			$this->assertSame( 0, $status, "{$what}: no restore holds the site: the command runs.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertSame( $dotted, $out, $what . ': the control: WP-CLI kept the spelling in ABSPATH, the case looked for' );
			$this->assertSame( array( Maintenance::NONE, '' ), Maintenance::held_evidence( $dotted ), $what );
			// The control: the guard is loaded in a process with this path, and judges there. With the held data
			// file it refuses the same command, for the data file.
			RealAbspath::write( Maintenance::DATA, ( new Maintenance( ABSPATH, Maintenance::new_mark() ) )->data( Maintenance::held() ) );
			try {
				list( $status, $out, $err ) = $this->wp_at( $dotted, 'eval', 'echo ABSPATH;' );
				$this->assertSame( 1, $status, "{$what}: held: refused.\nstdout: {$out}\nstderr: {$err}" );
				$this->assertSame( '', $out, $what . ': nothing ran' );
				$this->assertStringContainsString( 'A restore holds this site: its data file says so', $err, $what );
			} finally {
				RealAbspath::remove( Maintenance::DATA );
			}
		} finally {
			ActivePlugin::off();
		}
	}

	public function test_a_file_that_cannot_be_read_is_taken_as_held_and_said_so(): void {
		if ( ! function_exists( 'posix_geteuid' ) || 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Needs a user for whom a file can be made unreadable (not root).' );
		}
		$file = new Maintenance( ABSPATH, Maintenance::new_mark() );
		$path = rtrim( ABSPATH, '/' ) . '/' . Maintenance::DATA;
		$none = static function (): array {
			return array();
		};
		ActivePlugin::on();
		try {
			RealAbspath::write( Maintenance::DATA, $file->data( 1800000000 ) ); // Not a held time: read, it holds nothing.
			$this->assertSame( array( Maintenance::NONE, '' ), Maintenance::held_evidence( ABSPATH ), 'the control: read, positively not held' );
			list( $status, $out, $err ) = $this->wp( 'eval', 'echo "ran";' );
			$this->assertSame( 0, $status, "the control: it runs.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertTrue( chmod( $path, 0 ) );
			clearstatcache();
			$this->assertSame( array( Maintenance::UNKNOWN, Maintenance::UNTOLD_DATA ), Maintenance::held_evidence( ABSPATH ) );
			list( $status, $out, $err ) = $this->wp( 'eval', 'echo "ran";' );
			$this->assertSame( 1, $status, "refused.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertSame( '', $out );
			$this->assertStringContainsString( 'Whether a restore holds this site cannot be told, and it is taken as held: .wpcheckpoint-maintenance.php', $err );
			list( $status, $out, $err ) = $this->wp( 'wpcheckpoint', 'job', 'list', '--format=json' );
			$this->assertSame( 0, $status, "this plugin's commands run.\nstdout: {$out}\nstderr: {$err}" );
			$said = implode( "\n", Plugin::instance()->half_swapped_warnings( $none ) );
			$this->assertStringContainsString( 'Whether a restore holds this site cannot be told: .wpcheckpoint-maintenance.php in the WordPress directory cannot be read', $said );
		} finally {
			if ( file_exists( $path ) ) {
				chmod( $path, 0644 );
			}
			foreach ( RealAbspath::listing() as $left ) {
				RealAbspath::remove( basename( $left ) );
			}
			ActivePlugin::off();
		}
	}

	public function test_while_the_site_is_held_another_wp_cli_process_runs_no_command_but_the_plugins_and_no_event(): void {
		$hook = '--exec=WP_CLI::add_wp_hook( ' . var_export( self::HOOK, true ) . ', static function () { update_option( ' . var_export( self::RAN, true ) . ', "yes" ); } );';
		$file = new Maintenance( ABSPATH, Maintenance::new_mark() );
		ActivePlugin::on();
		try {
			wp_schedule_single_event( time() - 60, self::HOOK );
			$this->unlock_cron(); // Another test's process may have left it.
			RealAbspath::write( Maintenance::DATA, $file->data( Maintenance::held() ) );
			RealAbspath::write( Maintenance::FILE, Maintenance::CODE );
			$this->assertTrue( Maintenance::held_in( ABSPATH ), 'the control: the site is held' );

			list( $status, $out, $err ) = $this->wp( $hook, 'cron', 'event', 'run', '--due-now' );
			$this->assertSame( 1, $status, "refused.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertSame( '', $out, 'nothing ran' );
			$this->assertStringContainsString( 'A restore holds this site', $err, 'refused by this plugin, which the other process loaded' );
			$this->assertFalse( $this->ran(), 'no event ran' );
			// With the hook's name WP-CLI reads the cron option itself, not through wp_get_ready_cron_jobs() (where
			// Restore\HeldCron finds nothing ready): only the refusal stops it.
			list( $status, $out, $err ) = $this->wp( $hook, 'cron', 'event', 'run', self::HOOK );
			$this->assertSame( 1, $status, "refused by name too.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertStringContainsString( 'A restore holds this site', $err );
			$this->assertFalse( $this->ran(), 'no event ran' );

			list( $status, $out, $err ) = $this->wp( 'wpcheckpoint', 'job', 'list', '--format=json' );
			$this->assertSame( 0, $status, "this plugin's commands run.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertIsArray( json_decode( $out, true ), $out );
			list( $status, $out, $err ) = $this->wp( 'help', 'cron' );
			$this->assertSame( 0, $status, "help runs.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertFalse( $this->ran(), 'and still no event ran' );

			// .maintenance deleted (by a person, a deployment, a cleaner), the held data file still there: the site's
			// tables and directories may be half swapped all the same, and the command is refused as before.
			RealAbspath::remove( Maintenance::FILE );
			$this->assertSame( array( Maintenance::HELD, Maintenance::BY_DATA ), Maintenance::held_evidence( ABSPATH ), 'the control: only the held data file is there' );
			list( $status, $out, $err ) = $this->wp( $hook, 'cron', 'event', 'run', '--due-now' );
			$this->assertSame( 1, $status, "refused with .maintenance deleted.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertSame( '', $out, 'nothing ran' );
			$this->assertStringContainsString( 'A restore holds this site: its data file says so', $err, 'refused for the data file, and said so' );
			$this->assertStringContainsString( 'remove .wpcheckpoint-maintenance.php', $err, 'with what ends it' );
			$this->assertFalse( $this->ran(), 'no event ran' );
			list( $status, $out, $err ) = $this->wp( 'wpcheckpoint', 'job', 'list', '--format=json' );
			$this->assertSame( 0, $status, "this plugin's commands run.\nstdout: {$out}\nstderr: {$err}" );

			// The plugin's warnings say it in the same words of what holds the site, and offer no release (there is no
			// maintenance file of a job to take down).
			$none = static function (): array {
				return array();
			};
			$said = implode( "\n", Plugin::instance()->half_swapped_warnings( $none ) );
			$this->assertStringContainsString( 'A restore\'s data file says the site is held', $said );
			$this->assertStringContainsString( 'No restore holds the site now; check with wp wpcheckpoint job list, and if none does, remove .wpcheckpoint-maintenance.php.', $said );
			$this->assertStringNotContainsString( 'job release', $said );
			$this->assertStringNotContainsString( 'maintenance file is up', $said, 'not the words of a .maintenance in place' );
			$one  = static function (): array {
				return array( PHP_INT_MAX ); // Listed as holding the site (and not found: nothing is said of the job itself).
			};
			$this->assertStringContainsString( 'until the restore above ends', implode( "\n", Plugin::instance()->half_swapped_warnings( $one ) ) );
			$fail = static function (): array {
				throw new \RuntimeException( 'not read' );
			};
			$this->assertStringContainsString( 'The jobs could not be read: do not remove .wpcheckpoint-maintenance.php until', implode( "\n", Plugin::instance()->half_swapped_warnings( $fail ) ) );

			// The control: the same command once the site is not held runs the event. WP-CLI 3's "cron event run
			// --due-now" runs nothing while WordPress's cron lock is there (the doing_cron transient, for
			// WP_CRON_LOCK_TIMEOUT seconds; WP-CLI 2 does not look at it). No wp process above left it, with an event due:
			// those that ran were kept from starting cron.
			$this->assertFalse( $this->cron_locked(), 'the commands let through left no cron lock' );
			RealAbspath::remove( Maintenance::DATA );
			$this->assertSame( array(), Plugin::instance()->half_swapped_warnings( $none ), 'the control: nothing to say with neither file' );
			list( $status, $out, $err ) = $this->wp( $hook, 'cron', 'event', 'run', '--due-now' );
			$this->assertSame( 0, $status, "not held: it runs.\nstdout: {$out}\nstderr: {$err}" );
			$this->assertTrue( $this->ran(), 'the event ran' );
		} finally {
			$this->leave_no_trace();
		}
	}
}
