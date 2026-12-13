<?php

namespace WPCheckpoint\Tests\Unit\Files;

use WPCheckpoint\Tests\Fixtures\Files\Obstructions;
use WPCheckpoint\Tests\Fixtures\Permissions;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The export's own scan step over generated layouts with obstructions (Tests\Fixtures\Files\Obstructions): every
 * content group not read reaches "not read" with its reason, nothing that could be read or held is recorded, and
 * the backup is incomplete exactly when something it should hold is not in it (invariants U1-U5, there).
 *
 * The step runs in a child process (tests/Fixtures/Files/obstructions-child.php): it encodes with wp_json_encode(),
 * which this suite does not define, and half of the layouts run with readlink() disabled before PHP starts.
 *
 * Size: WPCHECKPOINT_OBSTRUCTIONS layouts from seed WPCHECKPOINT_OBSTRUCTIONS_SEED (default 120 from 1). A failure
 * names the seed: build( seed ) makes the layout again.
 */
final class ScanObstructionsTest extends TestCase {

	/** @var Obstructions|null */
	private $layouts;

	protected function set_up(): void {
		parent::set_up();
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'The layouts are made of symbolic links and POSIX modes.' );
		}
		Permissions::require_enforced();
		$this->layouts = new Obstructions();
	}

	protected function tear_down(): void {
		if ( null !== $this->layouts ) {
			$this->layouts->remove();
		}
		parent::tear_down();
	}

	/**
	 * Run the child on cases, readlink() available or not.
	 *
	 * @param array<int, array<string, mixed>> $cases    Cases.
	 * @param bool                             $readlink Whether readlink() is available.
	 * @return array<int, array<string, mixed>>
	 */
	private function run_child( array $cases, bool $readlink ): array {
		$dir     = $this->layouts->sandbox();
		$in      = $dir . '/cases-' . ( $readlink ? 'with' : 'without' ) . '.json';
		$results = $dir . '/results-' . ( $readlink ? 'with' : 'without' ) . '.json';
		file_put_contents( $in, (string) json_encode( array_values( $cases ), JSON_UNESCAPED_SLASHES ) );
		$command = array_merge(
			array( PHP_BINARY ),
			$readlink ? array() : array( '-d', 'disable_functions=readlink' ),
			array( dirname( __DIR__, 2 ) . '/Fixtures/Files/obstructions-child.php', $in, $results )
		);
		$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $process );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $process );
		$this->assertSame( 0, $code, "exit code {$code}\nstdout: {$stdout}\nstderr: {$stderr}" );
		$out = json_decode( (string) file_get_contents( $results ), true );
		$this->assertIsArray( $out, "stdout: {$stdout}\nstderr: {$stderr}" );
		$this->assertCount( count( $cases ), $out );
		foreach ( $out as $result ) {
			$this->assertSame( $readlink, $result['readlink'], 'the control: readlink() is ' . ( $readlink ? 'available' : 'disabled' ) . ' in the child' );
		}
		return $out;
	}

	public function test_generated_layouts_keep_the_invariants(): void {
		$count   = max( 2, (int) ( getenv( 'WPCHECKPOINT_OBSTRUCTIONS' ) ?: 120 ) );
		$first   = (int) ( getenv( 'WPCHECKPOINT_OBSTRUCTIONS_SEED' ) ?: 1 );
		$layouts = array();
		$cases   = array(
			true  => array(),
			false => array(),
		);
		for ( $seed = $first; $seed < $first + $count; $seed++ ) {
			$layout             = $this->layouts->build( $seed );
			$layouts[ $seed ]   = $layout;
			$cases[ (int) $layout['readlink'] ][ $seed ] = $layout['case'];
		}
		$results = array();
		foreach ( array( true, false ) as $readlink ) {
			$seeds = array_keys( $cases[ (int) $readlink ] );
			foreach ( $this->run_child( $cases[ (int) $readlink ], $readlink ) as $i => $result ) {
				$results[ $seeds[ $i ] ] = $result;
			}
		}
		// The modes are put back by tear_down() (Obstructions::remove()), whatever happens here.

		$found = array();
		$forms = array();
		$kinds = array();
		foreach ( $layouts as $seed => $layout ) {
			foreach ( Obstructions::check( $layout, $results[ $seed ] ) as $violation ) {
				$found[] = 'seed ' . $seed . ' (' . ( $layout['readlink'] ? 'readlink' : 'no readlink' ) . '): ' . $violation;
			}
			foreach ( $layout['chosen'] as $group ) {
				if ( isset( $layout['forms'][ $group ] ) ) {
					$forms[ $layout['forms'][ $group ] . ( $layout['readlink'] ? '' : ', no readlink' ) ] = true;
				}
			}
			foreach ( $layout['kinds'] as $kind => $n ) {
				$kinds[ $kind ] = ( $kinds[ $kind ] ?? 0 ) + $n;
			}
		}
		// The control: every form of a chosen group, with readlink() and without, and every obstruction was made.
		$missing = array();
		foreach ( Obstructions::FORMS as $form ) {
			foreach ( array( '', ', no readlink' ) as $mode ) {
				if ( ! isset( $forms[ $form . $mode ] ) ) {
					$missing[] = $form . $mode;
				}
			}
		}
		foreach ( Obstructions::INSIDE as $kind ) {
			if ( 'fifo' === $kind && ! function_exists( 'posix_mkfifo' ) ) {
				continue;
			}
			if ( empty( $kinds[ $kind ] ) ) {
				$missing[] = $kind;
			}
		}
		$this->assertSame( array(), array_slice( $found, 0, 30 ), count( $found ) . ' violations in ' . count( $layouts ) . ' layouts' );
		if ( $count >= 100 ) {
			$this->assertSame( array(), $missing, 'every form and obstruction was generated' );
		}
	}
}
