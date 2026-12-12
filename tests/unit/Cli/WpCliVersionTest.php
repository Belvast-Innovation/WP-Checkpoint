<?php

namespace WPCheckpoint\Tests\Unit\Cli;

use WPCheckpoint\Cli\WpCliVersion;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\RestoreJob;
use WPCheckpoint\Jobs\Runner;
use WPCheckpoint\Jobs\SwapStep;
use WPCheckpoint\Jobs\WebJobs;
use WPCheckpoint\Restore\SiteCheck;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Under a WP-CLI older than 2.12 the plugin's commands refuse to run and say why and what settles it; no other command
 * is refused, and under 2.12 or newer nothing is. While a restore holds the site the refusal says what comes next for
 * each job that holds it, from its row alone, and nothing when anything of that cannot be told.
 */
final class WpCliVersionTest extends TestCase {

	/** A time a run in WordPress last wrote a job (the database's clock): 2026-12-12 10:30:00 UTC. */
	const WROTE = 1797071400;

	public function test_only_the_plugins_commands_refuse_and_only_under_a_wp_cli_older_than_2_12(): void {
		$ours   = array(
			'wpcheckpoint job list'    => array( 'wpcheckpoint', 'job', 'list' ),
			'wpcheckpoint job run 3'   => array( 'wpcheckpoint', 'job', 'run', '3' ),
			'wpcheckpoint (its help)'  => array( 'wpcheckpoint' ),
			'WPCHECKPOINT in capitals' => array( 'WPCHECKPOINT', 'job', 'list' ),
		);
		$others = array(
			'option get'           => array( 'option', 'get', 'home' ),
			'help wpcheckpoint'    => array( 'help', 'wpcheckpoint' ),
			'cli update'           => array( 'cli', 'update' ),
			'eval'                 => array( 'eval', 'echo 1;' ),
			'a word like ours'     => array( 'wpcheckpoints' ),
			'no command'           => array(),
			'words that cannot be read' => null,
		);
		$old    = array( '2.7.1', '2.11.0', '2.11.9', '2.12.0-alpha', '1.5.1', '' );
		$new    = array( '2.12.0', '2.12.1', '2.13.0-alpha-1a2b3c', '3.0.1', '10.0.0' );
		foreach ( $old as $version ) {
			foreach ( $ours as $what => $args ) {
				$why = WpCliVersion::refusal( $args, $version );
				$this->assertStringStartsWith( 'WP Checkpoint\'s commands need WP-CLI 2.12 or newer, and ', $why, "$what, $version" );
				$this->assertStringContainsString( 'Run wp cli update (or put a newer wp-cli.phar in place of this one), then run the command again.', $why, "$what, $version" );
				$this->assertStringContainsString( '' === $version ? 'the version of this WP-CLI cannot be told' : 'this is WP-CLI ' . $version . '.', $why, "$what, $version" );
				$this->assertTrue( WpCliVersion::too_old( $version ), $version );
			}
			foreach ( $others as $what => $args ) {
				$this->assertSame( '', WpCliVersion::refusal( $args, $version ), "$what, $version" );
			}
		}
		foreach ( $new as $version ) {
			$this->assertFalse( WpCliVersion::too_old( $version ), $version );
			foreach ( array_merge( $ours, $others ) as $what => $args ) {
				$this->assertSame( '', WpCliVersion::refusal( $args, $version ), "$what, $version" );
			}
		}
		$this->assertSame( '2.12.0', WpCliVersion::MINIMUM );
	}

	public function test_what_is_said_of_the_held_site_comes_after_the_reason_and_nothing_when_nothing_is_told(): void {
		$args = array( 'wpcheckpoint', 'job', 'list' );
		$plain = WpCliVersion::refusal( $args, '2.7.1' );
		$this->assertSame( $plain . ' Meanwhile …', WpCliVersion::refusal( $args, '2.7.1', 'Meanwhile …' ) );
		$this->assertSame( $plain, WpCliVersion::refusal( $args, '2.7.1', '' ) );
		$this->assertSame( '', WpCliVersion::refusal( $args, '2.12.0', 'Meanwhile …' ), 'nothing said where nothing is refused' );
	}

	/**
	 * A restore job holding the site at its swap, as a run in WordPress left it.
	 *
	 * @param array<string, mixed> $cursor  The swap's cursor.
	 * @param array<string, mixed> $set     Other properties.
	 * @param array<string, mixed> $options The job's options, past its base.
	 * @return Job
	 */
	private static function job( array $cursor, array $set = array(), array $options = array() ): Job {
		$job             = new Job();
		$job->id         = 7;
		$job->type       = RestoreJob::ID;
		$job->status     = Job::RUNNING;
		$job->step       = SwapStep::ID;
		$job->cursor     = $cursor;
		$job->site_state = Job::SITE_CHANGING;
		$job->wp_run_at  = self::WROTE;
		$job->options    = array_merge( array( 'base' => 'example-20260918-100000-a1b2' ), $options );
		foreach ( $set as $name => $value ) {
			$job->$name = $value;
		}
		return $job;
	}

	/**
	 * What held() says of one job.
	 *
	 * @param Job  $job       The job.
	 * @param bool $here      Whether this installation manages it.
	 * @param bool $multisite Whether the site is a network.
	 * @return string
	 */
	private static function said( Job $job, bool $here = true, bool $multisite = false ): string {
		return WpCliVersion::held(
			array(
				array(
					'job'  => $job,
					'here' => $here,
				),
			),
			self::WROTE + 60,
			WebJobs::GRACE_SECONDS,
			$multisite
		);
	}

	public function test_a_job_whose_takeovers_are_at_the_limit_or_whose_columns_are_missing_is_not_told(): void {
		$dirs = array( 'phase' => 'dirs' );
		$this->assertStringContainsString( 'is to put the site back', self::said( self::job( $dirs, array( 'takeovers' => Runner::MAX_TAKEOVERS - 1 ) ) ), 'the control: below the limit, with no lease to count' );
		// At the limit: the Runner leaves it to WP-CLI unless its position moved since, which the row does not tell.
		$this->assertSame( '', self::said( self::job( $dirs, array( 'takeovers' => Runner::MAX_TAKEOVERS ) ) ) );
		// One below, with a lease run out: the next claim counts one more (or starts again, if the position moved).
		$this->assertSame(
			'',
			self::said(
				self::job(
					$dirs,
					array(
						'takeovers'    => Runner::MAX_TAKEOVERS - 1,
						'lock_token'   => 'abc',
						'locked_until' => self::WROTE,
					)
				)
			)
		);
		// The same row with its lease live: at work in another process, as said.
		$this->assertStringEndsWith(
			'Restore job 7 is at work on the site in another process.',
			self::said(
				self::job(
					$dirs,
					array(
						'takeovers'    => Runner::MAX_TAKEOVERS - 1,
						'lock_token'   => 'abc',
						'locked_until' => self::WROTE + 120,
					)
				)
			)
		);
		// The limit matters only where a visitor's request would put the site back: a job no such request takes on
		// stays held whatever its takeovers, and is said as one; with it, a job at the limit says nothing for either.
		$checked = self::job(
			array(
				'phase'   => 'committed',
				'post'    => 'forget',
				'verdict' => SiteCheck::PASSED,
			),
			array( 'takeovers' => Runner::MAX_TAKEOVERS )
		);
		$this->assertStringEndsWith( 'from where it stands, no visitor\'s request puts the site back.', self::said( $checked ) );
		$this->assertStringEndsWith( 'the user running WP-CLI is not the owner of the site\'s files, so a visitor\'s request cannot put the site back.', self::said( self::job( $dirs, array( 'takeovers' => Runner::MAX_TAKEOVERS ), array( 'recorded' => array( SwapStep::OWNER_RECORD => true ) ) ) ) );
		$this->assertSame(
			'',
			WpCliVersion::held(
				array(
					array(
						'job'  => $checked,
						'here' => true,
					),
					array(
						'job'  => self::job( $dirs, array( 'id' => 9, 'takeovers' => Runner::MAX_TAKEOVERS ) ),
						'here' => true,
					),
				),
				self::WROTE + 60,
				WebJobs::GRACE_SECONDS,
				false
			)
		);
		// The lease up to and including its last second (the claim takes only one that ran out before now).
		$this->assertStringEndsWith(
			'Restore job 7 is at work on the site in another process.',
			self::said(
				self::job(
					$dirs,
					array(
						'lock_token'   => 'abc',
						'locked_until' => self::WROTE + 60,
					)
				)
			)
		);
		// A column the code needs is missing: the Runner fails the job rather than put the site back.
		$this->assertSame( '', self::said( self::job( $dirs, array( 'missing_columns' => array( 'wp_run_at' ) ) ) ) );
	}

	public function test_the_network_the_swap_recorded_is_asked_as_the_run_without_wordpress_asks_it(): void {
		$dirs   = array( 'phase' => 'dirs' );
		$stays  = 'from where it stands, no visitor\'s request puts the site back.';
		$put    = 'is to put the site back as it was';
		$on     = array( 'recorded' => array( SwapStep::NETWORK_RECORD => 1 ) );
		$this->assertStringContainsString( $put, self::said( self::job( $dirs ), true, false ), 'a single site, no network recorded' );
		$this->assertStringContainsString( $put, self::said( self::job( $dirs, array(), $on ), true, true ), 'a network, its network recorded' );
		$this->assertStringEndsWith( $stays, self::said( self::job( $dirs ), true, true ), 'a network, none recorded' );
		$this->assertStringEndsWith( $stays, self::said( self::job( $dirs, array(), $on ), true, false ), 'a single site, a network recorded' );
		$this->assertStringEndsWith( $stays, self::said( self::job( $dirs, array(), array( 'recorded' => array( SwapStep::NETWORK_RECORD => '1' ) ) ), true, true ), 'a network, a network that is not a number' );
	}

	public function test_a_swap_a_visitors_request_puts_back_is_said_with_the_time_from_which_it_may(): void {
		$lead = 'Meanwhile a restore holds this site, and this WP-CLI cannot run the commands that finish it or put it back. ';
		$back = 'Restore job 7: a visitor\'s request after 2026-12-12 10:40 UTC (10 minutes after a run in WordPress last wrote the job) is to put the site back as it was, once it finds the restore\'s files in place; WP-CLI 2.12 or newer can go on with the job before then (wp wpcheckpoint job list says how).';
		foreach ( array(
			'enter'                       => array( 'phase' => 'enter' ),
			'dirs'                        => array( 'phase' => 'dirs' ),
			'rename'                      => array( 'phase' => 'rename' ),
			'committed, not yet verified' => array(
				'phase' => 'committed',
				'post'  => 'verify',
			),
			'a rollback going on'         => array(
				'phase'  => 'rollback',
				'reason' => SwapStep::INTERRUPTED,
			),
			'put back, its end left'      => array(
				'phase'  => 'restored',
				'reason' => SwapStep::INTERRUPTED,
			),
		) as $what => $cursor ) {
			$this->assertSame( $lead . $back, self::said( self::job( $cursor ) ), $what );
			// Queued and paused (with no question) are taken on as running is.
			foreach ( array( Job::QUEUED, Job::PAUSED ) as $status ) {
				$this->assertSame( $lead . $back, self::said( self::job( $cursor, array( 'status' => $status ) ) ), "$what, $status" );
			}
		}
		// No run in WordPress wrote the job since the column came: no time to wait for.
		$this->assertStringContainsString( 'Restore job 7: a visitor\'s request is to put the site back as it was,', self::said( self::job( array( 'phase' => 'dirs' ), array( 'wp_run_at' => 0 ) ) ) );
		// A site that could not be checked is put back when the policy says undo; with keep or ask it is left.
		$unknown = array(
			'phase'   => 'committed',
			'post'    => 'forget',
			'verdict' => SiteCheck::UNKNOWN,
		);
		$this->assertStringContainsString( 'is to put the site back as it was', self::said( self::job( $unknown, array(), array( 'policy' => array( RestoreJob::UNVERIFIED => RestoreJob::UNDO ) ) ) ) );
		foreach ( array( RestoreJob::KEEP, 'ask' ) as $policy ) {
			$this->assertStringContainsString( 'holds the site until WP-CLI 2.12 or newer goes on with it', self::said( self::job( $unknown, array(), array( 'policy' => array( RestoreJob::UNVERIFIED => $policy ) ) ) ), $policy );
		}
	}

	public function test_a_swap_no_visitors_request_puts_back_stays_held_until_a_newer_wp_cli_and_says_why(): void {
		$stays = 'Restore job 7 holds the site until WP-CLI 2.12 or newer goes on with it (wp wpcheckpoint job list says how): from where it stands, no visitor\'s request puts the site back.';
		$dirs  = array( 'phase' => 'dirs' );
		foreach ( array(
			'swapped in and checked'          => self::job(
				array(
					'phase'   => 'committed',
					'post'    => 'forget',
					'verdict' => SiteCheck::PASSED,
				)
			),
			'a site let out to visitors'      => self::job(
				array(
					'phase' => 'dirs',
					'out'   => 1,
				)
			),
			'a redo'                          => self::job(
				array(
					'phase'     => 'dirs',
					'undone_at' => 5,
				)
			),
			'failed'                          => self::job( $dirs, array( 'status' => Job::FAILED ) ),
			'waiting for an answer'           => self::job(
				$dirs,
				array(
					'status'    => Job::PAUSED,
					'questions' => array( array( 'id' => 'q' ) ),
				)
			),
			'at another step'                 => self::job( $dirs, array( 'step' => 'restore_review' ) ),
			'no position'                     => self::job( array() ),
		) as $what => $job ) {
			$this->assertStringEndsWith( $stays, self::said( $job ), $what );
		}
		// The swap recorded that WP-CLI's user is not the owner of the site's files: no visitor's request puts it back.
		$this->assertStringEndsWith(
			'Restore job 7 holds the site until WP-CLI 2.12 or newer goes on with it (wp wpcheckpoint job list says how): the user running WP-CLI is not the owner of the site\'s files, so a visitor\'s request cannot put the site back.',
			self::said( self::job( $dirs, array(), array( 'recorded' => array( SwapStep::OWNER_RECORD => true ) ) ) )
		);
		$this->assertStringContainsString( 'is to put the site back', self::said( self::job( $dirs, array(), array( 'recorded' => array( SwapStep::OWNER_RECORD => false ) ) ) ), 'the control: recorded as the owner' );
		// A run at work on it in another process.
		$this->assertStringEndsWith(
			'Restore job 7 is at work on the site in another process.',
			self::said(
				self::job(
					$dirs,
					array(
						'lock_token'   => 'abc',
						'locked_until' => self::WROTE + 120,
					)
				)
			)
		);
		$this->assertStringContainsString( 'is to put the site back', self::said( self::job( $dirs, array( 'lock_token' => 'abc', 'locked_until' => self::WROTE + 30 ) ) ), 'the control: a lease run out' );
	}

	public function test_nothing_is_said_when_anything_of_it_cannot_be_told_and_each_job_is_said_in_turn(): void {
		$dirs = self::job( array( 'phase' => 'dirs' ) );
		$this->assertNotSame( '', self::said( $dirs ), 'the control: said' );
		$this->assertSame( '', WpCliVersion::held( null, self::WROTE, WebJobs::GRACE_SECONDS, false ), 'the jobs could not be read' );
		$this->assertSame( '', WpCliVersion::held( array(), self::WROTE, WebJobs::GRACE_SECONDS, false ), 'no job holds the site' );
		$this->assertSame( '', self::said( $dirs, false ), 'managed by another installation' );
		$this->assertSame( '', self::said( self::job( array( 'phase' => 'dirs' ), array( 'unreadable_columns' => array( 'cursor_json' ) ) ) ), 'a column cannot be read' );
		$this->assertSame( '', WpCliVersion::held( array( array( 'job' => null, 'here' => true ) ), self::WROTE, WebJobs::GRACE_SECONDS, false ), 'not a job' );

		$other     = self::job( array( 'phase' => 'committed', 'post' => 'forget', 'verdict' => SiteCheck::PASSED ), array( 'id' => 9 ) );
		$two       = array(
			array(
				'job'  => $dirs,
				'here' => true,
			),
			array(
				'job'  => $other,
				'here' => true,
			),
		);
		$said      = WpCliVersion::held( $two, self::WROTE + 60, WebJobs::GRACE_SECONDS, false );
		$this->assertStringContainsString( 'Restore job 7: a visitor\'s request after', $said );
		$this->assertStringContainsString( ' Restore job 9 holds the site until WP-CLI 2.12 or newer', $said );
		$two[1]['here'] = false;
		$this->assertSame( '', WpCliVersion::held( $two, self::WROTE + 60, WebJobs::GRACE_SECONDS, false ), 'one of two cannot be told: neither is said' );
	}

	public function test_what_a_run_without_wordpress_asks_of_the_row_is_what_acquire_asks(): void {
		$job = self::job( array( 'phase' => 'dirs' ) );
		$this->assertTrue( WebJobs::takes_on( $job ) );
		foreach ( array( Job::QUEUED, Job::PAUSED ) as $status ) {
			$job->status = $status;
			$this->assertTrue( WebJobs::takes_on( $job ), $status );
		}
		$job->questions = array( array( 'id' => 'q' ) );
		$this->assertFalse( WebJobs::takes_on( $job ), 'waiting for an answer' );
		$job->questions = array();
		foreach ( array( Job::FAILED, Job::COMPLETED, Job::CANCELLED ) as $status ) {
			$job->status = $status;
			$this->assertFalse( WebJobs::takes_on( $job ), $status );
		}
		$job->status     = Job::RUNNING;
		$job->site_state = Job::SITE_UNTOUCHED;
		$this->assertFalse( WebJobs::takes_on( $job ), 'not holding the site' );
	}

	public function test_the_policy_for_a_site_that_could_not_be_checked_is_read_from_the_options_and_ask_when_they_are_not_valid(): void {
		$base = array( 'base' => 'example-20260918-100000-a1b2' );
		$this->assertSame( 'ask', SwapStep::unverified_policy( $base ) );
		$this->assertSame( RestoreJob::UNDO, SwapStep::unverified_policy( $base + array( 'policy' => array( RestoreJob::UNVERIFIED => RestoreJob::UNDO ) ) ) );
		$this->assertSame( RestoreJob::KEEP, SwapStep::unverified_policy( $base + array( 'policy' => array( RestoreJob::UNVERIFIED => RestoreJob::KEEP ) ) ) );
		$this->assertSame( 'ask', SwapStep::unverified_policy( array( 'policy' => array( RestoreJob::UNVERIFIED => RestoreJob::UNDO ) ) ), 'no base: not valid' );
	}
}
