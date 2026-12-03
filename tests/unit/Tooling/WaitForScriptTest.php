<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;
use WPCheckpoint\Tests\Fixtures\Sandbox;

/**
 * bin/wait-for.sh, the one way to wait for something started elsewhere: it ends with 0 when the process is gone or the
 * line is in the file, with 124 when the time is up first, and with 2 for arguments it does not understand. It never
 * looks a process up by its command line: a wait for a process ends although another process has the same words in
 * its own.
 */
final class WaitForScriptTest extends TestCase {

	/**
	 * The longest a run of the script is given here, in seconds: none of these tests waits for half as long.
	 */
	const LONGEST = 30;

	/** @var string */
	private $sandbox = '';

	protected function setUp(): void {
		parent::setUp();
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'A POSIX shell script.' );
		}
		$this->sandbox = Sandbox::make( 'wait-for' );
	}

	protected function tearDown(): void {
		if ( '' !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tearDown();
	}

	/**
	 * Run the script: its status, error output, and how long it took in seconds.
	 *
	 * @param string[] $args Arguments.
	 * @return array{0: int, 1: string, 2: float}
	 */
	private function wait( array $args ): array {
		$pipes   = array();
		$start   = microtime( true );
		$process = proc_open(
			array_merge( array( 'sh', dirname( __DIR__, 3 ) . '/bin/wait-for.sh' ), $args ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$this->sandbox
		);
		$this->assertIsResource( $process );
		// The script's own end is not waited for without an end: one that waits on although it should not is stopped
		// here and fails the test, instead of keeping the suite.
		$status = proc_get_status( $process );
		while ( $status['running'] && microtime( true ) - $start < self::LONGEST ) {
			usleep( 50000 );
			$status = proc_get_status( $process );
		}
		$over = $status['running'];
		if ( $over ) {
			proc_terminate( $process, 9 );
		}
		stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$closed = proc_close( $process );
		$this->assertFalse( $over, 'the script ended within ' . self::LONGEST . ' seconds (it was stopped): ' . implode( ' ', $args ) );
		return array( $status['running'] ? $closed : (int) $status['exitcode'], $err, microtime( true ) - $start );
	}

	/**
	 * Start a process that is nobody's child here (its shell ends at once, so nothing keeps it as a zombie) and
	 * that sleeps for the seconds given; its ID.
	 *
	 * @param int    $seconds Seconds.
	 * @param string $words   Words to have in its command line.
	 */
	private function sleeper( int $seconds, string $words = 'sleeper' ): int {
		$pid = (int) trim( (string) shell_exec( 'sh -c ' . escapeshellarg( 'sh -c ' . escapeshellarg( 'sleep ' . $seconds . ' # ' . $words ) . ' >/dev/null 2>&1 & echo $!' ) ) );
		$this->assertGreaterThan( 1, $pid );
		return $pid;
	}

	public function test_it_waits_for_a_process_to_end_and_no_longer(): void {
		$pid = $this->sleeper( 2 );
		list( $status, $err, $took ) = $this->wait( array( '--pid', (string) $pid, '--every', '1', '--timeout', '20' ) );
		$this->assertSame( 0, $status, $err );
		$this->assertGreaterThanOrEqual( 1.0, $took, 'the control: the process was there, and was waited for' );
		$this->assertLessThan( 10.0, $took );

		// Gone already: no wait at all.
		list( $status, $err, $took ) = $this->wait( array( '--pid', (string) $pid, '--every', '5' ) );
		$this->assertSame( 0, $status, $err );
		$this->assertLessThan( 3.0, $took );
	}

	public function test_a_process_still_there_when_the_time_is_up_ends_the_wait_with_124(): void {
		$pid = $this->sleeper( 25 );
		list( $status, $err, $took ) = $this->wait( array( '--pid', (string) $pid, '--every', '1', '--timeout', '2' ) );
		$this->assertSame( 124, $status, $err );
		$this->assertStringContainsString( "Process {$pid} is still there after 2 seconds.", $err );
		$this->assertLessThan( 20.0, $took );
	}

	public function test_another_process_with_the_same_words_in_its_command_line_does_not_keep_the_wait(): void {
		// The loop this script is in place of looked for the words, found its own command line, and never ended.
		$other = $this->sleeper( 40, 'wait-for-words' );
		$pid   = $this->sleeper( 1, 'wait-for-words' );
		list( $status, $err, $took ) = $this->wait( array( '--pid', (string) $pid, '--every', '1', '--timeout', '25' ) );
		$this->assertSame( 0, $status, $err );
		$this->assertLessThan( 25.0, $took );
		list( $status ) = $this->wait( array( '--pid', (string) $other, '--every', '1', '--timeout', '1' ) );
		$this->assertSame( 124, $status, 'the control: the other one was still there' );
	}

	public function test_it_waits_for_a_line_with_the_text_in_a_file_that_need_not_be_there_yet(): void {
		$file = $this->sandbox . '/run.txt';
		shell_exec( 'sh -c ' . escapeshellarg( '( sleep 2; printf "%s\n" "one line" "run ended: status=0 [done]" >> ' . escapeshellarg( $file ) . ' ) >/dev/null 2>&1 &' ) );
		$this->assertFileDoesNotExist( $file, 'the control: not there when the wait begins' );
		list( $status, $err, $took ) = $this->wait( array( '--marker', $file, 'status=0 [done]', '--every', '1', '--timeout', '20' ) );
		$this->assertSame( 0, $status, $err );
		$this->assertGreaterThanOrEqual( 1.0, $took, 'the control: it waited' );

		// The text is taken as it is, not as a pattern: "status=. [done]" is in no line.
		list( $status, $err ) = $this->wait( array( '--marker', $file, 'status=. [done]', '--every', '1', '--timeout', '1' ) );
		$this->assertSame( 124, $status, $err );
		$this->assertStringContainsString( 'has the text after 1 seconds', $err );
		// And a text that begins like an option is a text.
		file_put_contents( $file, "--run-ended--\n", FILE_APPEND );
		list( $status, $err ) = $this->wait( array( '--marker', $file, '--run-ended--', '--every', '1', '--timeout', '1' ) );
		$this->assertSame( 0, $status, $err );
	}

	public function test_arguments_it_does_not_understand_end_it_with_2_and_the_usage(): void {
		$cases = array(
			array(),
			array( '--pid' ),
			array( '--pid', 'sleep' ),
			array( '--pid', '0' ),
			array( '--pid', '12', '--marker', 'a', 'b' ),
			array( '--marker', $this->sandbox . '/x' ),
			array( '--marker', $this->sandbox . '/x', '' ),
			array( '--pid', '12', '--timeout', 'soon' ),
			array( '--pid', '12', '--every', '0' ),
			array( '--pid', '12', '--every', '08' ),
			array( '--pid', '012' ),
			array( '--pid', '12', '--timeout', '010' ),
			array( '--pid', '12', '--timeout', '99999999999999999999' ),
			array( '--pid', '99999999999' ),
			array( '--marker', $this->sandbox . '/x', "run ended\nrunning" ),
			array( '--name', 'phpunit' ),
		);
		foreach ( $cases as $args ) {
			list( $status, $err, $took ) = $this->wait( $args );
			$this->assertSame( 2, $status, implode( ' ', $args ) . ': ' . $err );
			$this->assertStringContainsString( 'Usage: sh bin/wait-for.sh', $err );
			$this->assertLessThan( 3.0, $took, 'and no wait' );
		}
	}

	public function test_the_script_asks_for_no_process_by_name(): void {
		$code = array();
		foreach ( explode( "\n", (string) file_get_contents( dirname( __DIR__, 3 ) . '/bin/wait-for.sh' ) ) as $line ) {
			if ( 1 !== preg_match( '/^\s*#/', $line ) ) {
				$code[] = $line;
			}
		}
		$this->assertGreaterThan( 20, count( $code ), 'the control: the script was read' );
		$this->assertStringContainsString( 'kill -0 "$PID"', implode( "\n", $code ), 'the control: how it asks is found by this reading' );
		$this->assertSame( 0, preg_match( '/\b(pgrep|pkill|pidof|killall|ps)\b/', implode( "\n", $code ) ) );
	}
}
