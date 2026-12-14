<?php
/**
 * The export's own scan step (FileScanStep::from_plan_in(), with the site's directories given) over the cases of
 * ScanObstructionsTest, in a process of its own: the step encodes with wp_json_encode(), which the unit suite does not
 * define (WordPress is never loaded there), and a run without readlink() needs it disabled before PHP starts
 * (-d disable_functions=readlink).
 *
 * Usage: php [-d disable_functions=readlink] obstructions-child.php <cases.json> <results.json>. Cases: a list of
 * {storage, dirs, groups, exclusions}. Writes a list of {lines, states, reasons, unread_roots, lists, readlink}.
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

use WPCheckpoint\Jobs\Budget;
use WPCheckpoint\Jobs\ExportPlan;
use WPCheckpoint\Jobs\FileScanStep;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\JobContext;
use WPCheckpoint\Jobs\ManifestStep;
use WPCheckpoint\Jobs\Residue;
use WPCheckpoint\Jobs\StepResult;
use WPCheckpoint\Support\Logger;
use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Support\TextMask;

$cases = json_decode( (string) file_get_contents( $argv[1] ), true );
if ( ! is_array( $cases ) ) {
	fwrite( STDERR, "no cases\n" );
	exit( 2 );
}
$out = array();
foreach ( $cases as $case ) {
	$job               = new Job();
	$job->id           = 1;
	$job->storage_path = (string) $case['storage'];
	$work              = Residue::work_dir( $job->storage_path, 1 );
	if ( ! is_dir( $work ) ) {
		mkdir( $work, 0700, true );
	}
	ExportPlan::write(
		$work,
		ExportPlan::PLAN,
		array(
			'groups'     => $case['groups'],
			'exclusions' => $case['exclusions'],
		)
	);
	$dirs   = $case['dirs'];
	$step   = FileScanStep::from_plan_in(
		static function () use ( $dirs ): array {
			return $dirs;
		}
	);
	$logger = new Logger( $work . '/log.txt', TextMask::redact_only( new Redactor() ) );
	$cursor = array();
	$now    = 1000.0;
	for ( $tick = 0; $tick < 100; $tick++ ) {
		$context = new JobContext(
			$job,
			$cursor,
			new Budget( 20, 33554432, false ),
			$logger,
			static function () use ( &$now ): float {
				return $now;
			},
			static function (): int {
				return memory_get_usage();
			},
			$now,
			-1
		);
		$result = $step->run( $context );
		if ( StepResult::DONE === $result->kind ) {
			break;
		}
		$cursor = $result->cursor;
	}
	$lines = array();
	foreach ( file( $work . '/files.index.jsonl', FILE_IGNORE_NEW_LINES ) ?: array() as $line ) {
		$lines[] = json_decode( $line, true )['p'];
	}
	$summary = ExportPlan::read( $work, FileScanStep::SUMMARY );
	$out[]   = array(
		'lines'        => $lines,
		'states'       => $summary['group_states'] ?? array(),
		'reasons'      => $summary['group_reasons'] ?? array(),
		'unread_roots' => $summary['unread_roots'] ?? array(),
		'lists'        => ManifestStep::entry_lists( $work ),
		'readlink'     => \WPCheckpoint\Support\HostFunctions::available( 'readlink' ),
	);
}
$json = json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
if ( ! is_string( $json ) || false === file_put_contents( $argv[2], $json ) ) {
	fwrite( STDERR, "the results could not be written\n" );
	exit( 4 );
}
