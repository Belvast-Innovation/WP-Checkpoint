<?php
/**
 * A restore's database import: every chunk, statement by statement, into temporary tables.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Archive\ChunkHasher;
use WPCheckpoint\Archive\EnvironmentFailure;
use WPCheckpoint\Database\SqlWriter;
use WPCheckpoint\Restore\ChunkReader;
use WPCheckpoint\Restore\ChunkWalk;
use WPCheckpoint\Restore\ClaimLost;
use WPCheckpoint\Restore\ConstraintNames;
use WPCheckpoint\Restore\CreateTable;
use WPCheckpoint\Restore\ImportSession;
use WPCheckpoint\Restore\ImportTarget;
use WPCheckpoint\Restore\JobFence;
use WPCheckpoint\Restore\Ledger;
use WPCheckpoint\Restore\Refused;
use WPCheckpoint\Restore\RestoreFiles;
use WPCheckpoint\Restore\ServerKind;
use WPCheckpoint\Restore\StateCarry;
use WPCheckpoint\Restore\StatementFailed;
use WPCheckpoint\Restore\Statement;
use WPCheckpoint\Restore\TablePlan;
use WPCheckpoint\Standalone\Credentials;
use WPCheckpoint\Standalone\Failure;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job errors with table names; the presenter cleans them.
// phpcs:disable WordPress.WP.AlternativeFunctions -- files in the job's work directory.

/**
 * Nothing the site uses is touched: every statement runs on a temporary
 * table (ChunkReader rewrites and refuses), through a connection of its own
 * (ImportSession). The chunks are taken in lockstep (ChunkWalk), one at a
 * time: extracted into the work directory as a unit of its own, checked
 * against the index's hash, then read and run statement by statement, and
 * deleted once its last statement is recorded.
 *
 * Where to go on is the ledger's to say (Ledger), not the cursor's: the
 * cursor names the chunk, the ledger the offset in it up to which the
 * statements' effects are committed. For a table with transactions, a
 * batch of INSERTs and the ledger's move are one transaction, committed at
 * the engine's checkpoint pace (2 s or 16 MB) and when the tick ends; for
 * a table without, after each statement, and a count that disagrees with
 * the ledger at the start of a tick empties the table and imports it again
 * from its first chunk. DROP and CREATE TABLE commit on their own; the
 * ledger holds the table as claimed (chunk 0) before its DROP and as
 * created only after its CREATE ran, so a replay before that runs the
 * chunk's DROP and CREATE again. A resumed chunk runs its
 * preamble (the session's character set) again from the chunk's head
 * first; a position is recorded only after a statement that is not part of
 * the preamble, so it never falls inside it.
 *
 * The cursor carries the chunk's offset too (from the ledger, after each
 * commit), so a tick that ran statements moves the cursor and is not taken
 * for one without progress.
 *
 * The time a statement takes depends on the database: a statement starts
 * as JobContext::may_start_unit() says (the first unit of a tick always;
 * another only while the time left covers the slowest statement, of this
 * tick or the last tick that ran one, 1.5 times), and a statement slower than the
 * whole budget ends the job with the reason.
 *
 * After a table's last chunk, the rows it received must be the rows the
 * manifest says it had; after the options table (and the network's
 * sitemeta table), the list of active plugins must be one WordPress wrote
 * (StateCarry::readable()): the restore does not guess which plugins the
 * restored site runs.
 */
final class DatabaseImportStep implements Step {

	const ID   = 'restore_database';
	const UNIT = 'restore_database.statement'; // The kind of its unit (one statement, DROP with its CREATE), for JobContext::may_start_unit().

	/**
	 * Times a table without transactions may be imported again from its first chunk before the job fails.
	 */
	const MAX_RESTARTS = 3;

	/**
	 * Engines with transactions (lowercase), as information_schema names them.
	 */
	const TRANSACTIONAL = array( 'innodb', 'tokudb', 'rocksdb' );

	/**
	 * Opens the import connection: function(): ImportSession.
	 *
	 * @var callable
	 */
	private $connect;

	/**
	 * Test seam: function( string $point, string $table, int $chunk ): void, called at "statement" (a statement ran, its record not
	 * yet), "commit" (a record committed, the cursor not yet checkpointed), "claiming" (about to claim a
	 * table), "claimed" (a table claimed, nothing run on it yet), and the steps of starting a table over:
	 * "marked", "truncated" (emptied, its AUTO_INCREMENT not set back yet), "emptied", "reset", "rewound" (the cursor back on the table's first chunk) and
	 * "restarted" (the mark removed); a test throws there to stand for a run stopped at that point, or
	 * changes the world there (the job taken over by another driver) to see what the run does next.
	 *
	 * @var callable|null
	 */
	private $crash;

	/**
	 * Tables this run marked to be started over (number => true): a mark this run found and did not set is logged
	 * (left by an earlier run, stopped or at the end of its time).
	 *
	 * @var array<int, bool>
	 */
	private $marked = array();

	/**
	 * Constructor.
	 *
	 * @param callable|null $connect function(): ImportSession (tests); the site's own settings by default.
	 * @param callable|null $crash   Test seam (see $crash).
	 */
	public function __construct( $connect = null, $crash = null ) {
		$this->crash   = is_callable( $crash ) ? $crash : null;
		$this->connect = is_callable( $connect ) ? $connect : static function (): ImportSession {
			try {
				$credentials = Credentials::from_wordpress();
			} catch ( Failure $e ) {
				throw new \RuntimeException( 'The database settings of this site cannot be read: ' . $e->getMessage() );
			}
			return ImportSession::open( $credentials );
		};
	}

	/**
	 * Step id.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Import until done or the tick ends.
	 *
	 * @param JobContext $context Context.
	 * @return StepResult
	 * @throws Refused When a chunk is not what the restore runs, or does not agree with the manifest.
	 * @throws TransientFailure When the database or the work directory is not available now.
	 * @throws ClaimLost When another run claimed a table (retried after the back-off).
	 * @throws WorkLost When the position and the plan or the ledger disagree.
	 */
	public function run( JobContext $context ): StepResult {
		$work         = $context->work_path();
		$plan         = RestorePreflightStep::load_plan( $work );
		$manifest     = RestorePreflightStep::manifest( $work );
		$rows_of      = array_column( $manifest->tables(), 'rows', 'name' );
		$cursor       = array_merge(
			array(
				'walk'        => ChunkWalk::start(),
				'current'     => null,
				'table_start' => null,
			),
			$context->cursor()
		);
		$walk         = new ChunkWalk( RestoreFiles::path( $work, RestoreFiles::INDEX ), $plan['volumes'], $plan['chunk_bytes'] );
		$names        = new ConstraintNames( $plan['random'] );
		$db           = call_user_func( $this->connect );
		$site_set     = $db->charset(); // Each chunk starts from the site's own character set; its preamble may set another.
		$counted      = array();
		$defined      = array();
		$collated     = array();
		$this->marked = array();
		try {
			// Each tick is a run of its own: it claims each table it works on, and a run that claimed after it wins.
			$ledger = new Ledger( $db, TempTables::ledger( $context->job()->storage_token, $context->job()->id, $plan['random'] ), bin2hex( random_bytes( 16 ) ) );
			while ( true ) {
				if ( null === $cursor['current'] ) {
					$chunk = $walk->at( $cursor['walk'] );
					if ( null === $chunk ) {
						$this->finish( $plan['plan'], $ledger );
						return StepResult::done( __( 'The database is ready next to the site', 'wp-checkpoint' ) );
					}
					$table = $plan['plan']->find( $chunk['line']['t'] );
					if ( null === $table ) {
						$cursor['walk'] = $chunk['next']; // Left out of the restore.
						if ( $context->should_stop() ) {
							return StepResult::progress( $cursor, $this->percent( $cursor, $plan['plan'] ), __( 'Importing the database', 'wp-checkpoint' ) );
						}
						continue;
					}
					if ( 1 === $chunk['line']['c'] ) {
						$cursor['table_start'] = $cursor['walk'];
					}
					$cursor['current'] = array(
						'at'    => $cursor['walk'],
						'n'     => $table['number'],
						'c'     => $chunk['line']['c'],
						'ready' => false,
						'pos'   => 0,
					);
					$cursor['walk']    = $chunk['next'];
				}
				$table = $plan['plan']->tables()[ (int) $cursor['current']['n'] ] ?? null;
				if ( null === $table ) {
					throw new WorkLost( 'The restore\'s position names a table its plan does not have.' );
				}
				$file = $this->chunk_file( $work, $walk, $cursor['current'] );
				if ( ! $cursor['current']['ready'] ) {
					$cursor['current']['ready'] = true;
					$context->checkpoint( $cursor, $this->percent( $cursor, $plan['plan'] ), __( 'Importing the database', 'wp-checkpoint' ) );
					if ( $context->should_stop() ) {
						return StepResult::progress( $cursor, $this->percent( $cursor, $plan['plan'] ), __( 'Importing the database', 'wp-checkpoint' ) );
					}
				}
				if ( ! isset( $defined[ $table['number'] ] ) ) {
					$defined  = array( $table['number'] => RestorePreflightStep::definition( RestoreFiles::path( $work, RestoreFiles::DEFINITIONS ), $table['number'] ) );
					$collated = array( $table['number'] => RestorePreflightStep::collations_of( RestoreFiles::path( $work, RestoreFiles::COLLATIONS ), $table['number'] ) );
				}
				$target = new ImportTarget(
					$table['table'],
					$table['temporary'],
					$table['final'],
					$table['number'],
					$names,
					array( $plan['plan'], 'reference' ),
					$defined[ $table['number'] ]['columns'],
					$collated[ $table['number'] ],
					ServerKind::from_info( $db->server_info() )
				);
				try {
					$outcome = $this->import_chunk( $context, $db, $ledger, $target, $file, (int) $cursor['current']['c'], $counted, $cursor, $plan['plan'], $site_set, (string) ( $defined[ $table['number'] ]['auto_increment'] ?? '' ) );
				} catch ( StatementFailed $e ) {
					// Which table: the database's own message names none, or (for the errors that carry row data) is
					// not kept at all (ImportSession::error()).
					throw new StatementFailed( sprintf( 'Table %1$s: %2$s', $target->table, $e->getMessage() ), (int) $e->getCode(), $e );
				}
				if ( 'restart' === $outcome ) {
					$cursor['current'] = null;
					$cursor['walk']    = $cursor['table_start'];
					$context->checkpoint( $cursor, $this->percent( $cursor, $plan['plan'] ), __( 'Importing the database', 'wp-checkpoint' ) );
					$this->crash( 'rewound', $table['table'] );
					if ( $context->should_stop() ) {
						return StepResult::progress( $cursor, $this->percent( $cursor, $plan['plan'] ), __( 'Importing the database', 'wp-checkpoint' ) );
					}
					continue;
				}
				if ( 'stopped' === $outcome ) {
					$context->checkpoint( $cursor, $this->percent( $cursor, $plan['plan'] ), __( 'Importing the database', 'wp-checkpoint' ) );
					return StepResult::progress( $cursor, $this->percent( $cursor, $plan['plan'] ), __( 'Importing the database', 'wp-checkpoint' ) );
				}
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the next chunk's extraction overwrites leftovers; the engine removes the directory.
				if ( (int) $cursor['current']['c'] === $table['chunks'] ) {
					$db->names( $site_set ); // Read the stored values in the site's own character set, not the chunk's.
					$this->table_done( $db, $ledger, $table, (int) ( $rows_of[ $table['table'] ] ?? -1 ), $plan );
				}
				$cursor['current'] = null;
				$context->checkpoint( $cursor, $this->percent( $cursor, $plan['plan'] ), __( 'Importing the database', 'wp-checkpoint' ) );
				if ( $context->should_stop() ) {
					return StepResult::progress( $cursor, $this->percent( $cursor, $plan['plan'] ), __( 'Importing the database', 'wp-checkpoint' ) );
				}
			}
		} catch ( ClaimLost $e ) {
			// A run that no longer holds the job stops as such (LockLost), not as one that is retried: the Runner
			// would log a retry that never comes. Only the job's holder waits the back-off and takes the table back.
			$context->confirm_lease();
			throw $e;
		} finally {
			$db->close();
		}
	}

	/**
	 * Run the statements of one chunk from where the ledger says.
	 *
	 * @param JobContext           $context Context.
	 * @param ImportSession        $db      Connection.
	 * @param Ledger               $ledger  Ledger.
	 * @param ImportTarget         $target  The table.
	 * @param string               $file    The extracted chunk.
	 * @param int                  $chunk   Chunk number.
	 * @param array<int, bool>     $counted Tables whose row count was checked in this tick (updated).
	 * @param array<string, mixed> $cursor  Cursor (its chunk's pos follows the ledger, so a tick that moves the ledger moves the cursor).
	 * @param TablePlan            $plan    Plan.
	 * @param string               $session_charset The site's character set, the session's before the chunk's preamble.
	 * @param string               $auto_increment  The AUTO_INCREMENT value of the table's CREATE TABLE ('' when it has none).
	 * @return string "done", "stopped" or "restart".
	 * @throws Refused When a statement is not one the restore runs.
	 * @throws WorkLost When the ledger and the position disagree.
	 * @throws ClaimLost When another run claimed the table (retried after the back-off).
	 * @throws \RuntimeException When one statement takes longer than the whole time budget.
	 */
	private function import_chunk( JobContext $context, ImportSession $db, Ledger $ledger, ImportTarget $target, string $file, int $chunk, array &$counted, array &$cursor, TablePlan $plan, string $session_charset, string $auto_increment ): string {
		$number = $target->number;
		// The claim decides who may change this table from now on: only while this run still holds the job.
		$this->crash( 'claiming', $target->table, $chunk );
		$context->confirm_lease();
		$state = $ledger->claim( $number );
		$this->crash( 'claimed', $target->table, $chunk );
		// And after it: a run whose lease ran out between the check and the claim may have taken the table from
		// the run that holds the job now. That run's next write on the table fails and it takes the table back;
		// this one stops here, before it acts on a record that is no longer its to act on.
		$context->confirm_lease();
		if ( $state['restarting'] ) {
			// Before any other check: a table being started over is in one of the states starting over passes through.
			if ( empty( $this->marked[ $number ] ) ) {
				$context->logger()->warning( 'A table without transactions is marked to be imported again from its first chunk; this run goes on with it', array( 'table' => $target->table ) );
			}
			$state = $this->start_over( $context, $db, $ledger, $target, $chunk, $auto_increment );
			if ( null === $state ) {
				return 'restart';
			}
			$counted[ $number ] = true;
		}
		if ( 0 === $state['chunk'] ) {
			if ( 1 !== $chunk ) {
				throw new WorkLost( sprintf( 'The restore\'s ledger has no record of the table %s, whose chunk %d is next.', $target->table, $chunk ) );
			}
			$state = null; // Claimed, not created yet: the chunk runs from its start, DROP and CREATE TABLE included.
			$pos   = 0;
		} elseif ( $state['chunk'] === $chunk ) {
			$pos = $state['pos'];
		} elseif ( $state['chunk'] === $chunk - 1 ) {
			$pos = 0; // The previous chunk ran to its end (a first chunk may hold no rows at all).
		} else {
			throw new WorkLost( sprintf( 'The restore\'s ledger and its position disagree about the table %s.', $target->table ) );
		}
		if ( null !== $state && ! $state['transactional'] && empty( $counted[ $number ] ) ) {
			$count = $db->rows( 'SELECT COUNT(*) FROM ' . SqlWriter::identifier( $target->temporary ) );
			if ( (int) ( $count[0][0] ?? -1 ) !== $state['rows'] ) {
				if ( $state['restarts'] >= self::MAX_RESTARTS ) {
					throw new \RuntimeException( sprintf( 'The table %1$s was imported again from its first chunk %2$d times, each time because its row count did not match the rows the restore had recorded: a run stopped between a statement and its record, a statement failed partway and kept some of its rows (see the log for the database\'s errors), or rows were written by another run of this restore that outlived its lease or by another process. Start the restore again; if this happens again, the host stops the import\'s runs too early or something else writes to the table.', $target->table, $state['restarts'] ) );
				}
				// A statement ran and was not recorded: its rows cannot be told from the others. Import the table again.
				$context->logger()->warning( 'The row count of a table without transactions does not match the ledger; the table is to be imported again from its first chunk', array( 'table' => $target->table ) );
				$ledger->mark_restarting( $number );
				$this->marked[ $number ] = true;
				$this->crash( 'marked', $target->table, $chunk );
				$state = $this->start_over( $context, $db, $ledger, $target, $chunk, $auto_increment );
				if ( null === $state ) {
					return 'restart';
				}
				$pos = $state['pos'];
			}
			$counted[ $number ] = true;
		}
		$db->names( $session_charset );
		$charset = $session_charset;
		if ( $pos > 0 ) {
			// The session's settings (the character set of the chunk's text) come from the preamble at the head.
			$head = new ChunkReader( $file, 0, $target, $chunk, ChunkReader::READ_BYTES, false, $session_charset );
			try {
				for ( $statement = $head->next(); null !== $statement && Statement::SET === $statement->kind; $statement = $head->next() ) {
					$this->run_set( $db, $statement );
				}
				$charset = $head->charset();
			} finally {
				$head->close();
			}
		}
		$reader   = new ChunkReader( $file, $pos, $target, $chunk, ChunkReader::READ_BYTES, false, $charset );
		$at_chunk = null === $state ? 0 : $state['chunk'];
		$at_pos   = null === $state ? 0 : $state['pos'];
		$rows     = 0;
		$end      = $pos;
		$open     = false;
		$bytes    = 0;
		$budget   = (float) $context->budget()->seconds;
		$dropped  = false; // A DROP ran: the CREATE after it is the rest of the same unit.
		$started  = $context->elapsed(); // When the unit under way started (set again before each unit).
		try {
			while ( true ) {
				$statement = $reader->next();
				if ( null === $statement ) {
					break;
				}
				if ( Statement::SET === $statement->kind ) {
					// Not a unit of work: it moves no recorded position (a resumed chunk runs the preamble again), so it
					// is not what a tick's first unit is (JobContext::may_start_unit() is asked only before a unit: a
					// SET that took the tick's first unit would leave every tick ending where it began).
					$this->run_set( $db, $statement );
					continue;
				}
				if ( ! $dropped ) {
					// A unit starts here (DROP and the CREATE after it are one): asked before it, after it was read; a
					// stop leaves it to the next tick, which reads it again from the recorded position.
					if ( ! $context->may_start_unit( self::UNIT ) ) {
						$this->flush( $db, $ledger, $target->table, $number, $chunk, $at_chunk, $at_pos, $end, $rows, $open, null !== $state );
						$cursor['current']['pos'] = $end;
						return 'stopped';
					}
					$started = $context->elapsed();
				}
				if ( Statement::DROP === $statement->kind || Statement::CREATE === $statement->kind ) {
					if ( null !== $state ) {
						throw new Refused( sprintf( 'Table %s, chunk %d: the table is dropped or created again after its rows began.', $target->table, $chunk ) );
					}
					if ( Statement::DROP === $statement->kind ) {
						$context->confirm_lease(); // Nothing between the check and the statement that removes the table.
					}
					$db->run( $statement->sql );
					if ( Statement::DROP === $statement->kind ) {
						// Not a unit either: until CREATE TABLE is recorded nothing is, and a replay runs DROP again.
						// DROP and the CREATE after it form one unit, ended by the ledger's record of the CREATE.
						$dropped = true;
						continue;
					}
					$dropped = false;
					$engine  = JobFence::engine_of( $db, $target->temporary );
					if ( null !== $engine && ! in_array( $engine, CreateTable::ENGINES, true ) ) {
						// The statement named an engine from CreateTable::ENGINES or none; the server made the table with
						// another. Nothing is inserted into it, and it stays under its temporary name for the cleanup.
						throw new Refused( sprintf( 'Table %1$s: the database server created the table with the engine %2$s, which the restore does not import into.', $target->table, $engine ) );
					}
					$this->warn_shortened( $context, $target, $statement );
					$ledger->created( $number, $statement->end, in_array( (string) $engine, self::TRANSACTIONAL, true ), self::constraints_json( $statement ) );
					$this->crash( 'commit', $target->table, $chunk );
					$state    = $ledger->get( $number );
					$at_chunk = 1;
					$at_pos   = $statement->end;
				} else {
					if ( null === $state ) {
						throw new Refused( sprintf( 'Table %s, chunk %d: rows before the table is created.', $target->table, $chunk ) );
					}
					if ( ! $open ) {
						$db->begin();
						$open = true;
					}
					$db->run( $statement->sql );
					$rows  += $statement->rows;
					$bytes += strlen( $statement->sql );
				}
				$end = $statement->end; // Never inside the preamble, which a resumed chunk runs again from its head.
				$this->crash( 'statement', $target->table, $chunk );
				$cost = $context->elapsed() - $started;
				$context->unit_took( self::UNIT, $cost );
				if ( $cost > $budget ) {
					throw new \RuntimeException( sprintf( 'The database is too slow on this server: one statement of the table %1$s took %2$d seconds, more than the %3$d-second time budget of a single run.', $target->table, (int) ceil( $cost ), (int) $budget ) );
				}
				if ( null !== $state && ! $state['transactional'] ) {
					// No transaction to put the record in: record each statement as soon as it ran.
					$this->flush( $db, $ledger, $target->table, $number, $chunk, $at_chunk, $at_pos, $end, $rows, $open, true );
				}
				if ( $context->should_checkpoint( $bytes ) ) {
					$this->flush( $db, $ledger, $target->table, $number, $chunk, $at_chunk, $at_pos, $end, $rows, $open, null !== $state );
					$bytes                    = 0;
					$cursor['current']['pos'] = $end;
					$context->checkpoint( $cursor, $this->percent( $cursor, $plan ), __( 'Importing the database', 'wp-checkpoint' ) );
				}
				if ( $context->should_stop() ) {
					$this->flush( $db, $ledger, $target->table, $number, $chunk, $at_chunk, $at_pos, $end, $rows, $open, null !== $state );
					$cursor['current']['pos'] = $end;
					return 'stopped';
				}
			}
			$this->flush( $db, $ledger, $target->table, $number, $chunk, $at_chunk, $at_pos, $end, $rows, $open, null !== $state );
			$cursor['current']['pos'] = $end;
			if ( null === $state ) {
				throw new Refused( sprintf( 'Table %s, chunk %d: the chunk does not create the table.', $target->table, $chunk ) );
			}
			return 'done';
		} finally {
			if ( $open ) {
				$db->rollback(); // Stopped by a failure: every return above committed first.
			}
			$reader->close();
		}
	}

	/**
	 * Start a table over, from whichever state a stopped run left it in (see
	 * Ledger): empty it unless it is empty already, move its position back to
	 * the start of its rows, then, on its first chunk, remove the mark.
	 *
	 * @param JobContext    $context Context.
	 * @param ImportSession $db      Connection.
	 * @param Ledger        $ledger  Ledger.
	 * @param ImportTarget  $target  The table.
	 * @param int           $chunk   The chunk the job's position is on.
	 * @param string        $auto_increment The AUTO_INCREMENT value of the table's CREATE TABLE ('' when it has none).
	 * @return array{chunk: int, pos: int, rows: int, data_offset: int, transactional: bool, restarts: int, holder: string, constraints: string, restarting: bool}|null The record to go on from, or null: the position must go back to the table's first chunk.
	 * @throws \RuntimeException When the table cannot be emptied.
	 * @throws WorkLost When the ledger lost the table's record.
	 */
	private function start_over( JobContext $context, ImportSession $db, Ledger $ledger, ImportTarget $target, int $chunk, string $auto_increment ) {
		$count = $db->rows( 'SELECT COUNT(*) FROM ' . SqlWriter::identifier( $target->temporary ) );
		if ( '0' !== (string) ( $count[0][0] ?? '' ) ) {
			try {
				$context->confirm_lease(); // Nothing between the check and the statement that removes the rows.
				$db->run( 'TRUNCATE TABLE ' . SqlWriter::identifier( $target->temporary ) );
				$this->crash( 'truncated', $target->table, $chunk );
			} catch ( StatementFailed $e ) {
				throw new \RuntimeException( sprintf( 'The table %1$s must be emptied to be imported again after an interrupted run, and the database did not empty it (%2$s). Start the restore again.', $target->table, $e->getMessage() ) );
			}
		}
		if ( 1 === preg_match( '/\A[1-9][0-9]{0,19}\z/', $auto_increment ) ) {
			// TRUNCATE sets the counter back to its start on every server; the CREATE TABLE's value is the one the
			// table had (rows deleted at its end on the original site keep their numbers unused). Also when the table
			// was found empty: a run may have stopped between the TRUNCATE and this.
			$db->run( 'ALTER TABLE ' . SqlWriter::identifier( $target->temporary ) . ' AUTO_INCREMENT = ' . $auto_increment );
		}
		$this->crash( 'emptied', $target->table, $chunk );
		$ledger->reset( $target->number );
		$this->crash( 'reset', $target->table, $chunk );
		if ( 1 !== $chunk ) {
			return null;
		}
		$ledger->restarted( $target->number );
		$this->crash( 'restarted', $target->table, $chunk );
		$state = $ledger->get( $target->number );
		if ( null === $state ) {
			throw new WorkLost( sprintf( 'The restore\'s ledger lost its record of the table %s.', $target->table ) );
		}
		return $state;
	}

	/**
	 * Run a preamble statement: SET NAMES through the connection (both of its sides), the others as they are.
	 *
	 * @param ImportSession $db        Connection.
	 * @param Statement     $statement A SET statement.
	 * @return void
	 */
	private function run_set( ImportSession $db, Statement $statement ): void {
		if ( '' !== $statement->charset ) {
			$db->names( $statement->charset );
			return;
		}
		$db->run( $statement->sql );
	}

	/**
	 * Commit what ran since the last record: the ledger's move and the rows, in one transaction.
	 *
	 * @param ImportSession $db       Connection.
	 * @param Ledger        $ledger   Ledger.
	 * @param string        $table    The table's name in the backup (for the test seam).
	 * @param int           $number   Table number.
	 * @param int           $chunk    Chunk number.
	 * @param int           $at_chunk Ledger chunk read before (updated).
	 * @param int           $at_pos   Ledger offset read before (updated).
	 * @param int           $end      Offset after the last statement run.
	 * @param int           $rows     Rows inserted since (reset).
	 * @param bool          $open     Whether a transaction is open (reset).
	 * @param bool          $recorded Whether the ledger knows the table (before its CREATE nothing is recorded).
	 * @return void
	 */
	private function flush( ImportSession $db, Ledger $ledger, string $table, int $number, int $chunk, int &$at_chunk, int &$at_pos, int $end, int &$rows, bool &$open, bool $recorded ): void {
		if ( $recorded && ( $at_chunk !== $chunk || $at_pos !== $end ) ) {
			if ( ! $open ) {
				$db->begin();
				$open = true;
			}
			$ledger->advance( $number, $at_chunk, $at_pos, $chunk, $end, $rows );
			$at_chunk = $chunk;
			$at_pos   = $end;
			$rows     = 0;
		}
		if ( $open ) {
			$db->commit();
			$open = false;
			$this->crash( 'commit', $table, $chunk );
		}
	}

	/**
	 * The test seam.
	 *
	 * @param string $point A point named at $crash.
	 * @param string $table The table's name in the backup ('' where the caller does not know it).
	 * @param int    $chunk The chunk (0 where the caller does not know it).
	 * @return void
	 */
	private function crash( string $point, string $table = '', int $chunk = 0 ): void {
		if ( null !== $this->crash ) {
			call_user_func( $this->crash, $point, $table, $chunk );
		}
	}

	/**
	 * The extracted chunk of the position, extracted and checked again when it is not there or not the chunk.
	 *
	 * @param string               $work    Work directory.
	 * @param ChunkWalk            $walk    Walk.
	 * @param array<string, mixed> $current Position of the chunk.
	 * @return string
	 * @throws Refused When the chunk does not match the index.
	 * @throws TransientFailure When it cannot be extracted.
	 */
	private function chunk_file( string $work, ChunkWalk $walk, array $current ): string {
		$chunk = $walk->at( $current['at'] );
		if ( null === $chunk ) {
			throw new WorkLost( 'The restore\'s position is past the end of the database index.' );
		}
		$line = $chunk['line'];
		$dir  = RestoreFiles::path( $work, RestoreFiles::CHUNKS );
		$path = $dir . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $line['p'] );
		clearstatcache( true, $path );
		if ( is_file( $path ) && (int) filesize( $path ) === $line['b'] && hash_equals( $line['h'], ChunkHasher::hash_file( $path ) ) ) {
			return $path;
		}
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0700 ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a warning would put the path into the error log.
			throw new TransientFailure( 'A work directory of the restore could not be created.' );
		}
		try {
			$piece = $chunk['reader']->extract_piece( $chunk['entry'], $dir, 0, $line['b'], 0 );
		} catch ( EnvironmentFailure $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			throw new Refused( sprintf( 'The database chunk %s cannot be read from the backup: %s', $line['p'], $e->getMessage() ) );
		}
		if ( ! hash_equals( $line['h'], ChunkHasher::hash_file( $piece['path'] ) ) ) {
			@unlink( $piece['path'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
			throw new Refused( sprintf( 'The database chunk %s does not match its checksum; the backup is damaged.', $line['p'] ) );
		}
		return $piece['path'];
	}

	/**
	 * A table's last chunk ran: its row count, and the lists of active plugins.
	 *
	 * @param ImportSession                                                                                $db     Connection.
	 * @param Ledger                                                                                       $ledger Ledger.
	 * @param array{table: string, temporary: string, final: string, number: int, chunks: int}             $table  The table.
	 * @param int                                                                                          $rows   Rows the manifest says it had.
	 * @param array{plan: TablePlan, random: string, chunk_bytes: int, volumes: string[], multisite: bool} $plan   Plan.
	 * @return void
	 * @throws Refused When they do not agree.
	 * @throws \RuntimeException When a table without transactions holds other rows than the ledger recorded, or one with transactions none.
	 */
	private function table_done( ImportSession $db, Ledger $ledger, array $table, int $rows, array $plan ): void {
		$state = $ledger->get( $table['number'] );
		if ( null === $state || $state['rows'] !== $rows ) {
			throw new Refused( sprintf( 'The chunks of the table %1$s hold %2$d rows, and its manifest says %3$d; the backup does not agree with itself.', $table['table'], null === $state ? 0 : $state['rows'], $rows ) );
		}
		if ( ! $state['transactional'] ) {
			// Both counts, not one of them: rows in the table the ledger did not record mean a second writer was at work
			// on it, where only one may ever be. A table with transactions needs no count (its rows and their record
			// commit together, under the holder's claim) and would pay a full scan for it; it is probed below.
			$count = $db->rows( 'SELECT COUNT(*) FROM ' . SqlWriter::identifier( $table['temporary'] ) );
			$held  = (int) ( $count[0][0] ?? -1 );
			if ( $held !== $state['rows'] ) {
				throw new \RuntimeException( sprintf( 'The table %1$s holds %2$d rows where the restore inserted %3$d: rows were added or removed by another run of this restore that outlived its lease, or by another process, while it ran. Start the restore again.', $table['table'], $held, $state['rows'] ) );
			}
		} elseif ( $state['rows'] > 0 && array() === $db->rows( 'SELECT 1 FROM ' . SqlWriter::identifier( $table['temporary'] ) . ' LIMIT 1' ) ) {
			// Its rows commit with their record, but DROP and CREATE TABLE are not in a transaction: a run that outlived
			// its lease can still drop the table after its last lease check and create it again, empty. One row is
			// enough to tell, where a count would scan the whole table. A table emptied and partly filled again is
			// not caught here: the final check before the swap counts it (SwapCheckStep).
			throw new \RuntimeException( sprintf( 'The table %1$s is empty where the restore inserted %2$d rows: it was dropped or emptied by another run of this restore that outlived its lease, or by another process, while it ran. Start the restore again.', $table['table'], $state['rows'] ) );
		}
		$prefix = (string) $plan['plan']->to_array()['backup_prefix'];
		if ( $prefix . 'options' === $table['table'] ) {
			foreach ( $db->rows( 'SELECT option_value FROM ' . SqlWriter::identifier( $table['temporary'] ) . " WHERE option_name = 'active_plugins'" ) as $row ) {
				if ( ! StateCarry::readable( null === $row[0] ? null : (string) $row[0] ) ) {
					throw new Refused( 'The backup\'s list of active plugins (active_plugins) is not one WordPress wrote, so its options table is damaged; the restore does not guess which plugins the restored site runs.' );
				}
			}
		}
		if ( $plan['multisite'] && $prefix . 'sitemeta' === $table['table'] ) {
			foreach ( $db->rows( 'SELECT meta_value FROM ' . SqlWriter::identifier( $table['temporary'] ) . " WHERE meta_key = 'active_sitewide_plugins'" ) as $row ) {
				if ( ! StateCarry::readable( null === $row[0] ? null : (string) $row[0] ) ) {
					throw new Refused( 'The backup\'s list of network-active plugins (active_sitewide_plugins) is not one WordPress wrote, so its sitemeta table is damaged; the restore does not guess which plugins the restored network runs.' );
				}
			}
		}
	}

	/**
	 * Every planned table was imported to its last chunk.
	 *
	 * @param TablePlan $plan   Plan.
	 * @param Ledger    $ledger Ledger.
	 * @return void
	 * @throws Refused When one was not.
	 */
	private function finish( TablePlan $plan, Ledger $ledger ): void {
		foreach ( $plan->tables() as $table ) {
			$state = $ledger->get( $table['number'] );
			if ( null === $state || $state['chunk'] !== $table['chunks'] ) {
				throw new Refused( sprintf( 'The database index ends before the last chunk of the table %s.', $table['table'] ) );
			}
		}
	}

	/**
	 * Warn about the constraints whose names had to be shortened (the name no longer holds the original whole).
	 *
	 * @param JobContext   $context   Context.
	 * @param ImportTarget $target    The table.
	 * @param Statement    $statement Its CREATE TABLE.
	 * @return void
	 */
	private function warn_shortened( JobContext $context, ImportTarget $target, Statement $statement ): void {
		foreach ( $statement->constraints as $constraint ) {
			if ( $constraint['shortened'] ) {
				$context->logger()->warning(
					'A constraint name of this table was shortened: plugins that look for it by its name will not find it until the restore is confirmed. Do not update WooCommerce before confirming the restore.',
					array(
						'table'      => $target->table,
						'constraint' => $constraint['intended'],
					)
				);
			}
		}
	}

	/**
	 * The names a table's constraints were given and are meant to end with, as the ledger keeps them (for the cleanup after the swap).
	 *
	 * @param Statement $statement Its CREATE TABLE.
	 * @return string
	 * @throws \RuntimeException When they cannot be encoded (names that are not UTF-8).
	 */
	private static function constraints_json( Statement $statement ): string {
		$json = json_encode( $statement->constraints, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- read back; a failure is thrown.
		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'The constraint names of a table cannot be recorded (names that are not UTF-8).' );
		}
		return $json;
	}

	/**
	 * Progress through the chunks (60-95).
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @param TablePlan            $plan   Plan.
	 * @return int
	 */
	private function percent( array $cursor, TablePlan $plan ): int {
		$total = max( 1, array_sum( array_column( $plan->tables(), 'chunks' ) ) + count( $plan->skipped() ) );
		return (int) min( 95, 60 + floor( 35 * (int) $cursor['walk']['line'] / $total ) );
	}

	/**
	 * Nothing to do: the temporary tables and the ledger carry the job's prefix and the engine drops them with its work directory.
	 *
	 * @param JobContext $context Context.
	 * @return void
	 */
	public function cleanup( JobContext $context ): void {
		unset( $context );
	}
}
