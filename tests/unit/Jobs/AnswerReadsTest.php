<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\SwapStep;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The answers to the swap's questions are read in one place, SwapStep::answered(), which takes an answer only for the
 * asking it was given to. A second reader (the uninstall read the options itself once) takes an answer left from an
 * earlier asking for the present one.
 *
 * Held to it: every file of the plugin that touches the answers of a job's options (the key 'answers' of an array, in
 * code) is registered here with how often and why; in SwapStep the key is read once, inside answered(); and nowhere
 * is an answer to one of the swap's questions taken out of the options by its id, whether the id is written as the
 * constant or as its text (a statement that only forgets one, unset(), is none).
 *
 * Not seen: the answers reached under another name than the key (a variable holding the options' answers and read by
 * a swap question's id is seen only when the id is on the same line as the key).
 */
final class AnswerReadsTest extends TestCase {

	/**
	 * File => how often it has the key, and why that is no second reader of the swap's answers.
	 */
	const TOUCHES = array(
		'src/Jobs/SwapStep.php'                  => array( 1, 'answered(): the one reader' ),
		'src/Jobs/JobRepository.php'             => array( 12, 'answer() merges the answers given now into the options; reopen_for_undo() and without_answers() forget answers (unset)' ),
		'src/Jobs/JobStore.php'                  => array( 7, 'transition() forgets the answers a failure names, and all of them on a retry from a named step (unset); it reads the keys only to know which are there' ),
		'src/Jobs/RestorePreflightStep.php'      => array( 3, 'its own questions, whose ids end with a digest of the tables they are about' ),
		'src/Jobs/RestoreFilesPreflightStep.php' => array( 6, 'its own questions, whose ids end with a digest of what they are about' ),
		'src/Jobs/ReviewStep.php'                => array( 4, 'the export\'s own questions, and the options without the key for the normaliser' ),
		'src/Jobs/ExportJob.php'                 => array( 1, 'whether any answer was given, for the estimate' ),
		'src/Admin/Notices.php'                  => array( 2, 'the choices of a notice, not a job\'s options' ),
	);

	/**
	 * The swap's questions, as their constants are named and as their ids read.
	 *
	 * @return string[]
	 */
	private static function ids(): array {
		return array(
			'UNVERIFIED_QUESTION',
			'CARRY_QUESTION',
			'REDO_CARRY_QUESTION',
			'AFTER_UNDO_QUESTION',
			"'" . SwapStep::UNVERIFIED_QUESTION . "'",
			"'" . SwapStep::CARRY_QUESTION . "'",
			"'" . SwapStep::REDO_CARRY_QUESTION . "'",
			"'" . SwapStep::AFTER_UNDO_QUESTION . "'",
		);
	}

	public function test_every_file_that_touches_the_answers_of_the_options_is_registered(): void {
		$root  = dirname( __DIR__, 3 );
		$found = array();
		foreach ( self::files( $root ) as $file ) {
			$count = count( self::touches( (string) file_get_contents( $root . '/' . $file ) ) );
			if ( $count > 0 ) {
				$found[ $file ] = $count;
			}
		}
		ksort( $found );
		$registered = array_map(
			static function ( array $entry ): int {
				return $entry[0];
			},
			self::TOUCHES
		);
		ksort( $registered );
		$this->assertSame( $registered, $found, 'each file that has the key is registered with how often, and each registration still matches' );
		foreach ( self::TOUCHES as $file => $entry ) {
			$this->assertNotSame( '', trim( $entry[1] ), $file . ': with why' );
		}
	}

	public function test_the_swap_reads_the_answers_in_answered_and_nowhere_else(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/src/Jobs/SwapStep.php' );
		$lines  = self::touches( $source );
		$this->assertCount( 1, $lines );
		$start = strpos( $source, 'public static function answered(' );
		$this->assertNotFalse( $start, 'the control: the reader is there' );
		$end = strpos( $source, "\n\t}\n", (int) $start );
		$this->assertNotFalse( $end );
		$first = substr_count( substr( $source, 0, (int) $start ), "\n" ) + 1;
		$last  = substr_count( substr( $source, 0, (int) $end ), "\n" ) + 1;
		$this->assertGreaterThan( $first, $lines[0], 'inside answered()' );
		$this->assertLessThanOrEqual( $last, $lines[0], 'inside answered()' );
	}

	public function test_no_answer_to_a_question_of_the_swap_is_taken_out_of_the_options_by_its_id(): void {
		$root = dirname( __DIR__, 3 );
		$all  = array();
		foreach ( self::files( $root ) as $file ) {
			foreach ( self::by_id( (string) file_get_contents( $root . '/' . $file ) ) as $line ) {
				$all[] = $file . ':' . $line;
			}
		}
		$this->assertSame( array(), $all, 'read through SwapStep::answered() instead' );
	}

	public function test_the_scan_finds_what_it_is_for(): void {
		$source = <<<'PHP'
<?php
// A comment with $options['answers'] is no code.
$a = $options['answers']['unverified'] ?? null;
$b = $options['answers'][ SwapStep::CARRY_QUESTION ] ?? null;
$c = $job->options[ 'answers' ][ \WPCheckpoint\Jobs\SwapStep::REDO_CARRY_QUESTION ];
$d = $context->options()["answers"]['after_undo'];
unset( $options['answers'][ SwapStep::CARRY_QUESTION ] );
$e = $options['answers'][ $id ] ?? null;
$f = 'a text with [\'answers\'] in it';
$g = array( 'answers' => array() );
PHP;
		$this->assertSame( array( 3, 4, 5, 6, 7, 8 ), self::touches( $source ), 'the key of an array, in code: not the comment, the text or the key of a literal' );
		$this->assertSame( array( 3, 4, 5, 6 ), self::by_id( $source ), 'by the id as text and as each constant; not the unset, not a variable id' );
	}

	/**
	 * The plugin's PHP files, relative to its root.
	 *
	 * @param string $root The plugin's root.
	 * @return string[]
	 */
	private static function files( string $root ): array {
		$out      = array( 'wp-checkpoint.php', 'uninstall.php' );
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$out[] = 'src/' . str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root . '/src/' ) ) );
			}
		}
		sort( $out );
		return array_values(
			array_filter(
				$out,
				static function ( string $file ) use ( $root ): bool {
					return is_file( $root . '/' . $file );
				}
			)
		);
	}

	/**
	 * The lines on which the key 'answers' of an array is used, in code: "[", the text, "]".
	 *
	 * @param string $source PHP source.
	 * @return int[]
	 */
	private static function touches( string $source ): array {
		$tokens = array_values(
			array_filter(
				token_get_all( $source ),
				static function ( $token ): bool {
					return ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
				}
			)
		);
		$lines  = array();
		foreach ( $tokens as $i => $token ) {
			if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] && 'answers' === substr( $token[1], 1, -1 ) && '[' === ( $tokens[ $i - 1 ] ?? null ) && ']' === ( $tokens[ $i + 1 ] ?? null ) ) {
				$lines[] = (int) $token[2];
			}
		}
		return $lines;
	}

	/**
	 * The lines that take an answer to one of the swap's questions out of the options by its id: the key, then the id
	 * as the next key; a line that begins with unset( forgets one and is none.
	 *
	 * @param string $source PHP source.
	 * @return int[]
	 */
	private static function by_id( string $source ): array {
		$text  = explode( "\n", $source );
		$lines = array();
		foreach ( self::touches( $source ) as $line ) {
			$code = trim( $text[ $line - 1 ] );
			if ( 0 === strpos( $code, 'unset(' ) ) {
				continue;
			}
			foreach ( self::ids() as $id ) {
				if ( 1 === preg_match( '/[\'"]answers[\'"]\s*\]\s*\[\s*(?:[\\\\A-Za-z_]*::)?' . preg_quote( $id, '/' ) . '\s*\]/', $code ) ) {
					$lines[] = $line;
					break;
				}
			}
		}
		return $lines;
	}
}
