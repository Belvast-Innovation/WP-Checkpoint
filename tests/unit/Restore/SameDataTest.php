<?php

namespace WPCheckpoint\Tests\Unit\Restore;

use PHPUnit\Framework\TestCase;
use WPCheckpoint\Jobs\LockLost;
use WPCheckpoint\Jobs\TransientFailure;
use WPCheckpoint\Restore\NotReadBack;
use WPCheckpoint\Restore\Queries;
use WPCheckpoint\Restore\SameData;
use WPCheckpoint\Restore\StatementFailed;
use WPCheckpoint\Support\Thresholds;

/**
 * SameData::prove(): the run's lock token, written through $wpdb, read over the restore's own connection.
 */
final class SameDataTest extends TestCase {

	const FENCE = array(
		'table' => 'wp_wpcheckpoint_jobs',
		'id'    => 7,
		'token' => 'abcdef0123456789abcdef0123456789',
	);

	/**
	 * A connection whose reads answer in turn: true (the row), false (no row), or an exception.
	 *
	 * @param array<int, bool|\Throwable> $answers The answers, in order; the last one again afterwards.
	 * @param array<int, mixed>           $seen    The statements and their values, as asked.
	 */
	private static function connection( array $answers, array &$seen ): Queries {
		return new class( $answers, $seen ) implements Queries {
			private $answers;
			private $seen;
			public function __construct( array $answers, array &$seen ) {
				$this->answers = $answers;
				$this->seen    = &$seen;
			}
			public function run( string $sql ): int {
				throw new \LogicException( 'The proof runs nothing: ' . $sql );
			}
			public function rows( string $sql, array $params = array() ): array {
				$this->seen[] = array( $sql, $params );
				$answer       = count( $this->answers ) > 1 ? array_shift( $this->answers ) : $this->answers[0];
				if ( $answer instanceof \Throwable ) {
					throw $answer;
				}
				return $answer ? array( array( '7' ) ) : array();
			}
			public function write( string $sql, array $params ): int {
				throw new \LogicException( 'The proof writes nothing: ' . $sql );
			}
		};
	}

	/**
	 * Run the proof: what happened.
	 *
	 * @param array<int, bool|\Throwable> $answers  The reads' answers.
	 * @param bool                        $holds    Whether the run still holds the job where WordPress writes.
	 * @return array{thrown: \Throwable|null, reads: int, waits: int[], confirmed: int, seen: array<int, mixed>}
	 */
	private static function prove( array $answers, bool $holds = true ): array {
		$seen      = array();
		$waits     = array();
		$confirmed = 0;
		$thrown    = null;
		try {
			SameData::prove(
				self::connection( $answers, $seen ),
				self::FENCE,
				static function () use ( &$confirmed, $holds ): void {
					++$confirmed;
					if ( ! $holds ) {
						throw new LockLost( 'lost' );
					}
				},
				static function ( int $milliseconds ) use ( &$waits ): void {
					$waits[] = $milliseconds;
				}
			);
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		return array(
			'thrown'    => $thrown,
			'reads'     => count( $seen ),
			'waits'     => $waits,
			'confirmed' => $confirmed,
			'seen'      => $seen,
		);
	}

	public function test_the_token_read_at_once_proves_it_without_a_wait(): void {
		$done = self::prove( array( true ) );
		$this->assertNull( $done['thrown'] );
		$this->assertSame( 1, $done['reads'] );
		$this->assertSame( array(), $done['waits'] );
		$this->assertSame( 0, $done['confirmed'], 'nothing more is asked once it is read' );
		// What is read: this job's row under this run's token, in the jobs table the run names.
		$this->assertSame( array( 'SELECT id FROM `wp_wpcheckpoint_jobs` WHERE id = ? AND lock_token = ?', array( '7', self::FENCE['token'] ) ), $done['seen'][0] );
	}

	/**
	 * @return array<string, array{0: int}>
	 */
	public function reads_before_it_is_read(): array {
		return array(
			'the second read' => array( 2 ),
			'the third read'  => array( 3 ),
			'the fourth read' => array( 4 ),
			'the last read'   => array( 5 ),
		);
	}

	/**
	 * @dataProvider reads_before_it_is_read
	 */
	public function test_a_token_read_late_proves_it_after_the_waits_before_that_read( int $read ): void {
		$done = self::prove( array_merge( array_fill( 0, $read - 1, false ), array( true ) ) );
		$this->assertNull( $done['thrown'], 'read late (a cluster\'s read after a write) is read' );
		$this->assertSame( $read, $done['reads'] );
		$this->assertSame( array_slice( SameData::WAITS_MS, 0, $read - 1 ), $done['waits'] );
		$this->assertSame( 0, $done['confirmed'] );
	}

	public function test_a_token_never_read_while_the_run_holds_the_job_fails_after_every_read(): void {
		$done = self::prove( array( false ) );
		$this->assertInstanceOf( NotReadBack::class, $done['thrown'] );
		$this->assertSame( SameData::REFUSAL, $done['thrown']->getMessage() );
		$this->assertSame( SameData::READS, $done['reads'] );
		$this->assertSame( SameData::WAITS_MS, $done['waits'] );
		$this->assertSame( 1, $done['confirmed'], 'the lease was asked where WordPress writes, once, after the last read' );
	}

	public function test_a_jobs_table_that_is_not_there_is_read_again_and_refused_like_a_row_that_is_not(): void {
		$done = self::prove( array( new StatementFailed( 'no such table', 1146 ) ) );
		$this->assertInstanceOf( NotReadBack::class, $done['thrown'] );
		$this->assertSame( SameData::READS, $done['reads'] );
		// And there once the table arrived (with the row): proved.
		$done = self::prove( array( new StatementFailed( 'no such table', 1146 ), true ) );
		$this->assertNull( $done['thrown'] );
		$this->assertSame( 2, $done['reads'] );
	}

	public function test_a_run_that_lost_the_job_says_so_and_nothing_of_the_connections(): void {
		$done = self::prove( array( false ), false );
		$this->assertInstanceOf( LockLost::class, $done['thrown'], 'a token that is no longer the row\'s is not read either: not a refusal' );
		$this->assertSame( SameData::READS, $done['reads'] );
	}

	public function test_a_read_that_fails_otherwise_proves_nothing_and_is_tried_again_later(): void {
		// The statement refused for another reason (no privilege on the table).
		$done = self::prove( array( new StatementFailed( 'denied', 1142 ) ) );
		$this->assertInstanceOf( TransientFailure::class, $done['thrown'] );
		$this->assertStringContainsString( 'could not be checked', $done['thrown']->getMessage() );
		$this->assertSame( 1, $done['reads'], 'not read again in this run' );
		$this->assertSame( 0, $done['confirmed'] );
		// The connection lost: the session's own transient failure, unchanged.
		$lost = new TransientFailure( 'The database is busy or the connection was lost (2006)', 2006 );
		$done = self::prove( array( false, $lost ) );
		$this->assertSame( $lost, $done['thrown'] );
		$this->assertSame( 2, $done['reads'] );
		$this->assertSame( 0, $done['confirmed'] );
	}

	public function test_the_waits_are_one_unit_within_the_smallest_budget_of_a_step(): void {
		$this->assertSame( 5, SameData::READS );
		$this->assertCount( SameData::READS - 1, SameData::WAITS_MS, 'a wait before every read but the first' );
		foreach ( SameData::WAITS_MS as $wait ) {
			$this->assertGreaterThan( 0, $wait );
		}
		$total = array_sum( SameData::WAITS_MS ) / 1000;
		$this->assertLessThanOrEqual( 4, $total, 'about four seconds in all' );
		$this->assertLessThan( Thresholds::BUDGET_MIN_SECONDS, $total, 'the unit ends within the smallest time budget a step is given' );
		// And the waits made are these: by the clock, without an injected pause, for the first of them.
		$seen    = array();
		$started = microtime( true );
		SameData::prove(
			self::connection( array( false, true ), $seen ),
			self::FENCE,
			static function (): void {
			}
		);
		$took = microtime( true ) - $started;
		// The lower bound is nine tenths of the wait: what it guards against is a wrong unit (a thousand times off), not
		// the error of a timer, and a sleep may be measured a little short of what was asked (0.1995 s for 0.2 s was seen).
		$this->assertGreaterThanOrEqual( 0.9 * SameData::WAITS_MS[0] / 1000, $took, 'it waited before the second read' );
		$this->assertLessThan( SameData::WAITS_MS[1] / 1000 + SameData::WAITS_MS[0] / 1000 + 5, $took, 'and not the later waits (a loaded machine may add seconds, not the hours a wrong unit would)' );
	}

	public function test_the_failure_says_what_was_seen_the_likely_causes_and_what_to_do_and_no_more(): void {
		// What was seen, with the seconds the waits come to.
		$seconds = (int) ceil( array_sum( SameData::WAITS_MS ) / 1000 );
		$this->assertStringContainsString( "did not read within {$seconds} seconds what WordPress had just written for this job", SameData::REFUSAL );
		// The likely causes, both, as likely.
		$this->assertStringContainsString( 'The most likely causes: a database drop-in (wp-content/db.php) sends WordPress to another database than the one wp-config.php names, or the database\'s replication was behind.', SameData::REFUSAL );
		// What to do.
		$this->assertStringContainsString( 'Retry:', SameData::REFUSAL );
		$this->assertStringContainsString( 'Nothing was changed by this step.', SameData::REFUSAL );
		// Not that the database is another one: that was not seen.
		$this->assertStringNotContainsString( 'does not write to the database', SameData::REFUSAL );
		$this->assertStringNotContainsString( 'is not the database', SameData::REFUSAL );
		$this->assertStringContainsString( 'likely', SameData::REFUSAL, 'the control: the text is read' );
	}

	public function test_the_failure_is_not_one_the_runner_takes_for_final(): void {
		$kind = new \ReflectionMethod( \WPCheckpoint\Jobs\Runner::class, 'failure_of' );
		$kind->setAccessible( true );
		$this->assertSame( '', $kind->invoke( null, new NotReadBack( SameData::REFUSAL ) ), 'not read in a given time is no proof: it can be retried' );
		$this->assertSame( \WPCheckpoint\Jobs\Job::FAILURE_FINAL, $kind->invoke( null, new \WPCheckpoint\Restore\PlatformUnsupported( 'x' ) ), 'the control: a final failure is told by the same reading' );
	}

	public function test_what_a_caller_adds_follows_the_failure_and_nothing_follows_it_otherwise(): void {
		$seen = array();
		$more = sprintf( SameData::CANCEL_UNDO, 7 );
		try {
			SameData::prove(
				self::connection( array( false ), $seen ),
				self::FENCE,
				static function (): void {
				},
				static function (): void {
				},
				$more
			);
			$this->fail( 'not read' );
		} catch ( NotReadBack $e ) {
			$this->assertSame( SameData::REFUSAL . ' ' . $more, $e->getMessage() );
		}
		$this->assertSame( SameData::REFUSAL, self::prove( array( false ) )['thrown']->getMessage(), 'the control: nothing added' );
		// The two ways out name the command and what the site is after it.
		$this->assertSame( 'To keep the restored site instead, cancel the undo: wp wpcheckpoint job cancel 7 (the restore is then completed again, with the restored site in place).', $more );
		$this->assertSame( 'To give the redo up instead, cancel it: wp wpcheckpoint job cancel 7 (the restore then stays undone, with the site as the undo left it).', sprintf( SameData::CANCEL_REDO, 7 ) );
	}
}
