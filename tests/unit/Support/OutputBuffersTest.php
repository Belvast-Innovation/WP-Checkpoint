<?php

namespace WPCheckpoint\Tests\Unit\Support;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * OutputBuffers::drop() in a process of its own (tests/Fixtures/Support/output-buffers-child.php).
 */
final class OutputBuffersTest extends TestCase {

	/**
	 * @return array{status: int, out: string, err: string}
	 */
	private static function child( int $below, bool $stuck, int $above, int $down_to = 0 ): array {
		$proc = proc_open(
			array( PHP_BINARY, '-d', 'output_buffering=0', '-d', 'display_errors=stderr', dirname( __DIR__, 2 ) . '/Fixtures/Support/output-buffers-child.php', (string) $below, $stuck ? '1' : '0', (string) $above, (string) $down_to ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $proc );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		return array(
			'status' => proc_close( $proc ),
			'out'    => $out,
			'err'    => $err,
		);
	}

	public function test_buffers_that_can_be_removed_are_all_ended_and_what_they_held_is_discarded(): void {
		$run = self::child( 3, false, 0 );
		$this->assertSame( 0, $run['status'], $run['err'] );
		$this->assertSame( 'true 3 0', $run['err'] );
		$this->assertSame( '', $run['out'], 'discarded, not sent' );

		$none = self::child( 0, false, 0 );
		$this->assertSame( 'true 0 0', $none['err'], 'none to end' );

		$some = self::child( 4, false, 0, 1 );
		$this->assertSame( 'true 4 1', $some['err'], 'down to the level asked for' );
	}

	public function test_a_buffer_that_cannot_be_removed_ends_the_attempt_instead_of_being_tried_for_ever(): void {
		$run = self::child( 2, true, 2 );
		$this->assertSame( 0, $run['status'], 'the process ended by itself, not by its time limit: ' . $run['err'] );
		$this->assertSame( 'false 5 3', $run['err'], 'those above it are ended; it and those below it stay' );

		$top = self::child( 0, true, 0 );
		$this->assertSame( 0, $top['status'], $top['err'] );
		$this->assertSame( 'false 1 1', $top['err'] );
	}
}
