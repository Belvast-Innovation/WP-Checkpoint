<?php
/**
 * The export's own scan and pack steps (FileScanStep::from_plan_in(), PackStep::in_directories()) over the cases of
 * ExportShiftsTest, in a process of its own (the scan encodes with wp_json_encode(), which the unit suite does not
 * define). Each case changes the site's directories at given moments, and may kill a step at a given save.
 *
 * Usage: php shifts-child.php <cases.json> <results.json>. A case: {work, storage, dirs_file, groups, policy,
 * unit_entries, events, kill}. The directories are read from dirs_file on every call (an event may rewrite it). An
 * event: {step: scan|pack, clock: n} (fires on the n-th reading of the clock in that step: between two units) or
 * {step: pack, judge: n} (fires after the pack step judged the n-th file and before the packer opens it), with ops:
 * [link, path, target] (whatever is at path is moved aside, then path is a link to target), [aside, path]
 * (moved aside), [clone, path, source] (moved aside, then a copy of source made at path), [set, key, value]
 * (dirs_file's key set). kill: {step, save: k}: the k-th save of that step (a
 * checkpoint, or the cursor a tick ends with) is not written and the step is run again from the save before it, the
 * disk as the killed run left it. Optional: steps (default [scan, pack]; [scan, review] runs the export's review on
 * the scan instead of the pack, with a preflight that finds nothing); legacy: n, the scan's n-th tick (from 1) begins
 * from its cursor without the record of the roots (as a cursor an earlier version wrote).
 *
 * Writes, per case: {result, message, lines, packed, scan, pack, review, truth, record, fired, saves, killed}; review:
 * {kind, questions: [{id, text}]} (text: QuestionText::describe()) when the review ran to an answer or a question.
 *
 * @package WPCheckpoint
 */

// phpcs:disable -- a test fixture run as a script.

require dirname( __DIR__, 2 ) . '/bootstrap.php';

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Stand-in: the encoding the step uses, without WordPress (only valid UTF-8 reaches it here).
	 *
	 * @param mixed $value   Value.
	 * @param int   $options Flags.
	 * @param int   $depth   Depth.
	 * @return string|false
	 */
	function wp_json_encode( $value, int $options = 0, int $depth = 512 ) {
		return json_encode( $value, $options, $depth );
	}
}

use WPCheckpoint\Archive\IndexLine;
use WPCheckpoint\Jobs\Budget;
use WPCheckpoint\Jobs\ExportPlan;
use WPCheckpoint\Jobs\FileScanStep;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\JobContext;
use WPCheckpoint\Jobs\PackStep;
use WPCheckpoint\Jobs\QuestionText;
use WPCheckpoint\Jobs\ReviewStep;
use WPCheckpoint\Jobs\StepResult;
use WPCheckpoint\Jobs\Stopped;
use WPCheckpoint\Support\Logger;
use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Support\TextMask;

/** Thrown by the save callback at the save that is killed. */
final class ShiftsKill extends \RuntimeException {
}

const SHIFTS_CHUNK = 4096;

/**
 * Apply an event's operations.
 *
 * @param array<int, array<int, string>> $ops       Operations.
 * @param string                         $dirs_file The directories file.
 */
function shifts_apply( array $ops, string $dirs_file ): void {
	static $aside = 0;
	foreach ( $ops as $op ) {
		$path = (string) $op[1];
		if ( 'set' === $op[0] ) {
			$dirs           = json_decode( (string) file_get_contents( $dirs_file ), true );
			$dirs[ $path ]  = (string) $op[2];
			file_put_contents( $dirs_file, json_encode( $dirs, JSON_UNESCAPED_SLASHES ) );
			continue;
		}
		if ( is_link( $path ) || file_exists( $path ) ) {
			// Moved aside, a link as a directory: nothing is deleted here (the sandbox is removed by the test).
			rename( $path, $path . '.aside-' . ( ++$aside ) );
		}
		if ( 'link' === $op[0] ) {
			if ( ! is_dir( dirname( $path ) ) ) {
				mkdir( dirname( $path ), 0700, true );
			}
			symlink( (string) $op[2], $path );
		}
		if ( 'clone' === $op[0] ) {
			// A new directory at the path, a copy of another (a directory replaced by another at the same path).
			foreach ( shifts_tree( (string) $op[2] ) as $rel => $content ) {
				if ( ! is_dir( dirname( $path . '/' . $rel ) ) ) {
					mkdir( dirname( $path . '/' . $rel ), 0700, true );
				}
				file_put_contents( $path . '/' . $rel, $content );
			}
		}
	}
	clearstatcache( true );
}

/**
 * Every file under a directory (links below it not followed), relative path => content.
 *
 * @param string $dir Directory.
 * @return array<string, string>
 */
function shifts_tree( string $dir ): array {
	$out = array();
	$walk = static function ( string $abs, string $rel ) use ( &$walk, &$out ): void {
		$names = @scandir( $abs );
		foreach ( false === $names ? array() : $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $abs . '/' . $name;
			$sub  = '' === $rel ? $name : $rel . '/' . $name;
			if ( is_link( $path ) ) {
				continue;
			}
			if ( is_dir( $path ) ) {
				$walk( $path, $sub );
			} elseif ( is_file( $path ) ) {
				$out[ $sub ] = (string) file_get_contents( $path );
			}
		}
	};
	$walk( $dir, '' );
	ksort( $out, SORT_STRING );
	return $out;
}

$cases = json_decode( (string) file_get_contents( $argv[1] ), true );
if ( ! is_array( $cases ) ) {
	fwrite( STDERR, "no cases\n" );
	exit( 2 );
}
$out = array();
foreach ( $cases as $case ) {
	$work      = (string) $case['work'];
	$dirs_file = (string) $case['dirs_file'];
	$job               = new Job();
	$job->id           = 1;
	$job->storage_path = (string) $case['storage'];
	$job->options      = array( 'policy' => array( 'unread_roots' => (string) $case['policy'] ) );
	if ( ! is_dir( $work ) ) {
		mkdir( $work, 0700, true );
	}
	ExportPlan::write( $work, ExportPlan::PLAN, array( 'base' => 'shifts', 'tables' => array(), 'groups' => $case['groups'], 'exclusions' => array() ) );
	ExportPlan::write( $work, ExportPlan::REVIEW, array( 'findings' => array(), 'decisions' => array( 'exclude_tables' => array(), 'exclude_oversize' => array(), 'exclude_paths' => array(), 'notes' => array() ) ) );
	file_put_contents( $work . '/database.index.jsonl', '' );
	$directories = static function () use ( $dirs_file ): array {
		return (array) json_decode( (string) file_get_contents( $dirs_file ), true );
	};
	$logger  = new Logger( $work . '/log.txt', TextMask::redact_only( new Redactor() ) );
	$fired   = array();
	$saves   = array( 'scan' => 0, 'pack' => 0 );
	$killed  = false;
	$judged  = 0;
	$events  = (array) $case['events'];
	$fire    = static function ( string $step, string $kind, int $n ) use ( $events, $dirs_file, &$fired ): void {
		foreach ( $events as $i => $event ) {
			if ( $step === $event['step'] && isset( $event[ $kind ] ) && $n === (int) $event[ $kind ] && ! isset( $fired[ $i ] ) ) {
				$fired[ $i ] = true;
				shifts_apply( (array) $event['ops'], $dirs_file );
			}
		}
	};
	$wanted = isset( $case['steps'] ) ? (array) $case['steps'] : array( 'scan', 'pack' );
	if ( in_array( 'review', $wanted, true ) ) {
		ExportPlan::write(
			$work,
			ExportPlan::PREFLIGHT,
			array(
				'checks'   => array(
					'int_size'        => 8,
					'max_entry_bytes' => 4398046511104,
				),
				'findings' => array( 'oversize' => array() ),
				'warnings' => array(),
			)
		);
	}
	$steps = array(
		'review' => new ReviewStep(),
		'scan'   => FileScanStep::from_plan_in( $directories, SHIFTS_CHUNK, null, (int) $case['unit_entries'] ),
		'pack' => PackStep::in_directories(
			$directories,
			array(
				'volume_bytes'       => 300000,
				'volume_chunk_bytes' => SHIFTS_CHUNK,
				'deflate_max_bytes'  => 0,
				'disk_free'          => static function (): int {
					return PHP_INT_MAX;
				},
			),
			SHIFTS_CHUNK,
			null,
			static function () use ( $fire, &$judged ): void {
				$fire( 'pack', 'judge', ++$judged );
			}
		),
	);
	$result  = 'done';
	$message = '';
	$truth   = array();
	$record  = null;
	$review  = null;
	try {
		foreach ( $wanted as $name ) {
			$step   = $steps[ $name ];
			$cursor = array();
			$last   = array();
			$clock  = 0;
			$now    = 1000.0;
			for ( $tick = 0; ; $tick++ ) {
				if ( $tick > 400 ) {
					throw new \RuntimeException( "the {$name} step did not finish" );
				}
				if ( 'scan' === $name && isset( $case['legacy'] ) && $tick + 1 === (int) $case['legacy'] ) {
					unset( $cursor['roots'] ); // As an earlier version left its cursor.
				}
				$save    = static function ( array $saved ) use ( $name, $case, &$saves, &$killed, &$last, &$record ): void {
					++$saves[ $name ];
					if ( ! $killed && isset( $case['kill'] ) && is_array( $case['kill'] ) && $name === $case['kill']['step'] && $saves[ $name ] === (int) $case['kill']['save'] ) {
						$killed = true;
						throw new ShiftsKill( 'killed' );
					}
					$last = $saved;
					if ( 'scan' === $name && isset( $saved['roots'] ) ) {
						$record = $saved['roots']; // What the scan last wrote of its roots.
					}
				};
				$context = new JobContext(
					$job,
					$cursor,
					new Budget( 5, 33554432, false ),
					$logger,
					static function () use ( $fire, $name, &$clock, &$now ): float {
						$fire( $name, 'clock', ++$clock );
						$now += 0.25;
						return $now;
					},
					static function (): int {
						return memory_get_usage();
					},
					$now,
					-1,
					static function ( array $saved ) use ( $save ): void {
						$save( $saved );
					}
				);
				try {
					$step_result = $step->run( $context );
				} catch ( ShiftsKill $e ) {
					$cursor = $last; // The disk as the killed run left it; the cursor as last written.
					continue;
				}
				if ( StepResult::DONE === $step_result->kind || StepResult::ASK === $step_result->kind ) {
					if ( 'review' === $name ) {
						$findings = (array) ( ExportPlan::read( $work, ExportPlan::REVIEW )['findings'] ?? array() );
						$review   = array(
							'kind'      => $step_result->kind,
							'questions' => array(),
						);
						foreach ( (array) $step_result->questions as $question ) {
							$review['questions'][] = array(
								'id'   => (string) $question['id'],
								'text' => QuestionText::describe( (string) $question['id'], (array) $question, $findings ),
							);
						}
					}
					break;
				}
				try {
					$save( $step_result->cursor );
				} catch ( ShiftsKill $e ) {
					$cursor = $last;
					continue;
				}
				$cursor = $step_result->cursor;
			}
			if ( 'scan' === $name ) {
				$summary = ExportPlan::read( $work, FileScanStep::SUMMARY );
				foreach ( (array) ( $summary['group_states'] ?? array() ) as $group => $state ) {
					$source = (string) ( $summary['group_sources'][ $group ] ?? '' );
					$real   = '' === $source ? false : realpath( $source );
					$truth[ $group ] = 'listed' === $state && false !== $real ? shifts_tree( $real ) : array();
				}
			}
		}
	} catch ( Stopped $e ) {
		$result  = 'stopped';
		$message = $e->getMessage();
	} catch ( \Throwable $e ) {
		$result  = 'error';
		$message = get_class( $e ) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine();
	}
	$lines = array();
	foreach ( file( $work . '/files.index.jsonl', FILE_IGNORE_NEW_LINES ) ?: array() as $line ) {
		$lines[] = (string) json_decode( $line, true )['p'];
	}
	$packed = array();
	if ( is_file( $work . '/' . PackStep::PACKED_INDEX ) ) {
		foreach ( file( $work . '/' . PackStep::PACKED_INDEX, FILE_IGNORE_NEW_LINES ) ?: array() as $line ) {
			$data     = IndexLine::files( $line, SHIFTS_CHUNK );
			$packed[] = array(
				'p' => $data['p'],
				'h' => $data['h'],
			);
		}
	}
	$out[] = array(
		'result'  => $result,
		'message' => $message,
		'lines'   => $lines,
		'packed'  => $packed,
		'scan'    => ExportPlan::exists( $work, FileScanStep::SUMMARY ) ? ExportPlan::read( $work, FileScanStep::SUMMARY ) : null,
		'pack'    => ExportPlan::exists( $work, PackStep::SUMMARY ) ? ExportPlan::read( $work, PackStep::SUMMARY ) : null,
		'review'  => $review,
		'truth'   => $truth,
		'record'  => $record,
		'fired'   => array_keys( $fired ),
		'saves'   => $saves,
		'killed'  => $killed,
		'log'     => is_file( $work . '/log.txt' ) ? (string) file_get_contents( $work . '/log.txt' ) : '',
	);
}
$json = json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
if ( ! is_string( $json ) || false === file_put_contents( $argv[2], $json ) ) {
	fwrite( STDERR, "the results could not be written\n" );
	exit( 4 );
}
