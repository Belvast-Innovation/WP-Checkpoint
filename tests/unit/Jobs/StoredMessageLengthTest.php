<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\JobRepository;
use WPCheckpoint\Jobs\JobActions;
use WPCheckpoint\Jobs\JobStore;
use WPCheckpoint\Jobs\RestoreSummary;
use WPCheckpoint\Jobs\RunnerTexts;
use WPCheckpoint\Jobs\SwapStep;
use WPCheckpoint\Restore\SiteCheck;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * A job's progress message is stored in 191 characters (varchar(191)); what does not fit is cut, with a marker that
 * sends the reader to the job log (JobStore::cut_message()). So that it is not cut in the first place, every literal
 * that becomes a stored message is at most LIMIT characters in English, which leaves room for a translation to be
 * longer: what a step returns or checkpoints, what ends a job as cancelled or undone, what the repository writes
 * without a run, and what the functions in TEXTS return. Detail goes to the job log, and what is variable in a
 * message is a number or a short fixed word; a message built from a longer value (an exception's text, a list) is a
 * head of its own here with the value in the log.
 *
 * Not covered: a message put in a local variable first (a step's "$message = __( … )" a few lines up: short ones, at
 * the time this was written), one passed from further away than the functions in TEXTS and the helpers in CALLS, and
 * a translation longer than the column: the runtime cut and its marker are for those. A new helper that passes its
 * parameter on as the message goes in CALLS (a mutation of the text a helper passes on survived until it did).
 */
final class StoredMessageLengthTest extends TestCase {

	/**
	 * The most characters a literal that becomes a stored message has, in English.
	 */
	const LIMIT = 130;

	/**
	 * Calls whose argument at this position (from 0) becomes a stored progress message.
	 */
	const CALLS = array(
		'StepResult::progress'   => 2,
		'StepResult::done'       => 0,
		'StepResult::wait'       => 2,
		'StepResult::ask'        => 2,
		'->checkpoint'           => 2,
		'Undone::back'           => 0,
		'new Undone'             => 0,
		'Cancelled::said'        => 0,
		'Cancelled::by_put_back' => 0,
		'->settle_undone'        => 2,
		'->answer'               => 2,
		'self::fit_message'      => 0,
		// Helpers that pass a parameter on as the message (StepResult or checkpoint() inside them).
		'self::waits_for_file'   => 2,
		'->give_up_undo'         => 3,
		'RestoreAsk::ask'        => 3,
		// The repository's writes of a message made without a run.
		'->reopen_for_undo'      => 2,
		'->reopen_for_redo'      => 2,
		'->claim_put_back'       => 4,
		'->note_held_back'       => 1,
	);

	/**
	 * Functions whose every literal (but the text domain) becomes a stored message, file => functions.
	 */
	const TEXTS = array(
		'src/Jobs/ManifestStep.php'   => array( 'check_message' ),
		'src/Jobs/SwapStep.php'       => array( 'other_file', 'undone_text' ),
		'src/Jobs/JobRepository.php'  => array( 'unanswered_text' ),
		'src/Jobs/RestoreSummary.php' => array( 'headline' ),
		'src/Jobs/RunnerTexts.php'    => array( 'fence_closed', 'held_unreadable_head', 'held_columns_head' ),
	);

	/**
	 * The literals in a source that become stored messages, longer than LIMIT.
	 *
	 * @param string   $source    PHP source.
	 * @param string[] $functions Functions of the source whose every literal counts (TEXTS).
	 * @param int      $found     Set to how many literals were looked at.
	 * @return string[] "line: text".
	 */
	public static function scan( string $source, array $functions, ?int &$found = null ): array {
		$tokens = array_values(
			array_filter(
				token_get_all( $source ),
				static function ( $token ): bool {
					return ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
				}
			)
		);
		$found  = 0;
		$long   = array();
		$count  = count( $tokens );
		$within = array(); // Token ranges [from, to] of the functions whose literals all count.
		for ( $i = 0; $i < $count; $i++ ) {
			if ( is_array( $tokens[ $i ] ) && T_FUNCTION === $tokens[ $i ][0] && isset( $tokens[ $i + 1 ] ) && is_array( $tokens[ $i + 1 ] ) && in_array( $tokens[ $i + 1 ][1], $functions, true ) ) {
				for ( $j = $i; $j < $count && '{' !== $tokens[ $j ]; $j++ ) {
					continue;
				}
				$within[] = array( $j, self::close( $tokens, $j ) );
			}
		}
		$take = static function ( array $token ) use ( &$found, &$long ): void {
			$text = self::literal( $token[1] );
			if ( 'wp-checkpoint' === $text ) {
				return;
			}
			++$found;
			if ( mb_strlen( $text, 'UTF-8' ) > self::LIMIT ) {
				$long[ $token[2] . ': ' . $text ] = true;
			}
		};
		foreach ( $within as $range ) {
			for ( $k = $range[0]; $k <= $range[1]; $k++ ) {
				if ( is_array( $tokens[ $k ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $k ][0] ) {
					$take( $tokens[ $k ] );
				}
			}
		}
		for ( $i = 0; $i < $count; $i++ ) {
			$name = self::call( $tokens, $i );
			if ( null === $name || ! isset( self::CALLS[ $name[0] ] ) || '(' !== ( $tokens[ $name[1] ] ?? null ) ) {
				continue;
			}
			$arg   = 0;
			$depth = 0;
			for ( $k = $name[1]; $k < $count; $k++ ) {
				$token = $tokens[ $k ];
				if ( in_array( $token, array( '(', '[', '{' ), true ) ) {
					++$depth;
				} elseif ( in_array( $token, array( ')', ']', '}' ), true ) ) {
					--$depth;
					if ( 0 === $depth ) {
						break;
					}
				} elseif ( ',' === $token && 1 === $depth ) {
					++$arg;
				} elseif ( $arg === self::CALLS[ $name[0] ] && is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] ) {
					$take( $token );
				}
			}
		}
		return array_keys( $long );
	}

	/**
	 * The call that starts at token $i, and the position of what follows its name; null when none of CALLS's forms.
	 *
	 * @param array<int, mixed> $tokens Tokens.
	 * @param int               $i      Position.
	 * @return array{string, int}|null
	 */
	private static function call( array $tokens, int $i ): ?array {
		$token = $tokens[ $i ];
		if ( ! is_array( $token ) ) {
			return null;
		}
		$next = $tokens[ $i + 1 ] ?? null;
		if ( in_array( $token[0], array( T_STRING, T_STATIC ), true ) && is_array( $next ) && T_DOUBLE_COLON === $next[0] && is_array( $tokens[ $i + 2 ] ?? null ) ) {
			return array( $token[1] . '::' . $tokens[ $i + 2 ][1], $i + 3 );
		}
		if ( T_NEW === $token[0] && is_array( $next ) ) {
			return array( 'new ' . $next[1], $i + 2 );
		}
		if ( T_OBJECT_OPERATOR === $token[0] && is_array( $next ) ) {
			return array( '->' . $next[1], $i + 2 );
		}
		return null;
	}

	/**
	 * The position of the brace that closes the one at $open.
	 *
	 * @param array<int, mixed> $tokens Tokens.
	 * @param int               $open   Position of "{".
	 * @return int
	 */
	private static function close( array $tokens, int $open ): int {
		$depth = 0;
		$count = count( $tokens );
		for ( $k = $open; $k < $count; $k++ ) {
			$text = is_array( $tokens[ $k ] ) ? $tokens[ $k ][1] : $tokens[ $k ];
			if ( '{' === $text || ( is_array( $tokens[ $k ] ) && in_array( $tokens[ $k ][0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
			} elseif ( '}' === $text ) {
				--$depth;
				if ( 0 === $depth ) {
					return $k;
				}
			}
		}
		return $count - 1;
	}

	/**
	 * A string literal's value.
	 *
	 * @param string $literal As in the source, with its quotes.
	 * @return string
	 */
	private static function literal( string $literal ): string {
		$body = substr( $literal, 1, -1 );
		return "'" === $literal[0] ? strtr( $body, array( "\\'" => "'", '\\\\' => '\\' ) ) : stripcslashes( $body );
	}

	public function test_no_literal_that_becomes_a_stored_message_is_longer_than_the_limit(): void {
		$root  = dirname( __DIR__, 3 );
		$long  = array();
		$total = 0;
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( '.php' !== substr( (string) $file, -4 ) ) {
				continue;
			}
			$relative = str_replace( '\\', '/', substr( (string) $file, strlen( $root ) + 1 ) );
			foreach ( self::scan( (string) file_get_contents( (string) $file ), self::TEXTS[ $relative ] ?? array(), $found ) as $line ) {
				$long[] = $relative . ':' . $line;
			}
			$total += $found;
		}
		$this->assertGreaterThan( 150, $total, 'the control: the scan finds the messages of the steps' );
		$this->assertSame( array(), $long, 'longer than ' . self::LIMIT . ' characters: a few words in the message, the rest in the job log' );
	}

	public function test_every_function_in_the_registry_is_there(): void {
		$root = dirname( __DIR__, 3 );
		foreach ( self::TEXTS as $file => $functions ) {
			foreach ( $functions as $function ) {
				$this->assertSame( 1, preg_match( '/function\s+' . preg_quote( $function, '/' ) . '\s*\(/', (string) file_get_contents( $root . '/' . $file ) ), "$file: $function()" );
			}
		}
	}

	public function test_the_scan_finds_each_form_and_only_in_the_argument_that_is_stored(): void {
		$long   = str_repeat( 'word ', 30 ); // 150 characters.
		$short  = 'A short message';
		$source = "<?php\n"
			. "StepResult::done( __( '$long', 'wp-checkpoint' ) );\n"           // 2
			. "StepResult::wait( 60, array( 'k' => '$long' ), '$short' );\n"    // 3: the cursor's literal is not a message.
			. "StepResult::wait( 60, \$cursor, sprintf( __( '$long', 'wp-checkpoint' ), \$n ) );\n" // 4
			. "StepResult::progress( \$cursor, 5, '$long' );\n"                  // 5
			. "StepResult::ask( \$cursor, array( 'id' => '$long' ), '$short' );\n" // 6: a question, not the message.
			. "\$context->checkpoint( \$cursor, 99, _n( '$short', '$long', \$n, 'wp-checkpoint' ) );\n" // 7
			. "throw Undone::back( '$long', \$at );\n"                           // 8
			. "throw new Undone( '$long' );\n"                                   // 9
			. "return Cancelled::by_put_back( '$long' );\n"                      // 10
			. "\$this->settle_undone( \$job, \$phase, '$long', true );\n"        // 11
			. "\$this->answer( \$job, array( 'q' => '$long' ), '$short' );\n"    // 12: the answers are not.
			. "self::fit_message( __( '$long', 'wp-checkpoint' ) );\n"           // 13
			. "\$logger->info( '$long' );\n"                                     // 14: a log line is not.
			. "function said() { return '$long'; }\n"                            // 15: a function in the registry.
			. "function other() { return '$long'; }\n"                           // 16: one that is not.
			. "return self::waits_for_file( \$context, \$cursor, '$long', 'x $long' );\n" // 17: a helper's message, not its log text.
			. "\$r->reopen_for_undo( \$job, array( 'a' => 'z $long' ), '$long', 'y $long' );\n" // 18: the message, not the cursor or the token.
			. "\$r->reopen_for_redo( \$job, array( 'a' => 'z $long' ), '$long', 'y $long' );\n" // 19
			. "\$r->claim_put_back( \$job, array( 'b' => 'z $long' ), array(), true, '$long', 'y $long' );\n" // 20
			. "\$r->note_held_back( \$job, '$long' );\n";                         // 21
		$lines  = array_map(
			static function ( string $found ): int {
				return (int) strtok( $found, ':' );
			},
			self::scan( $source, array( 'said' ), $found )
		);
		sort( $lines );
		$this->assertSame( array( 2, 4, 5, 7, 8, 9, 10, 11, 13, 15, 17, 18, 19, 20, 21 ), $lines );
		$this->assertSame( array(), self::scan( "<?php\nStepResult::done( '" . str_repeat( 'x', self::LIMIT ) . "' );\n", array() ), 'at the limit: not reported' );
		$this->assertSame( 1, count( self::scan( "<?php\nStepResult::done( '" . str_repeat( 'x', self::LIMIT + 1 ) . "' );\n", array() ) ), 'one over it: reported' );
		$this->assertSame( array(), self::scan( "<?php\nStepResult::done( 'it\\'s " . str_repeat( 'x', self::LIMIT - 5 ) . "' );\n", array() ), 'counted as the text, not as written: an escaped quote is one character' );
	}

	public function test_the_texts_with_values_in_them_fit_the_column_whole_whatever_the_values(): void {
		$big = PHP_INT_MAX;
		foreach ( array( SwapStep::UNVERIFIED_QUESTION, SwapStep::CARRY_QUESTION ) as $question ) {
			$this->assertTrue( JobStore::fits( JobRepository::unanswered_text( $question, $big ) ), $question );
		}
		$found = array(
			'check'  => 'self',
			'why'    => 'other_host',
			'status' => 503,
		);
		foreach (
			array(
				array(),
				array(
					'after_undo'       => SiteCheck::FAILED,
					'after_undo_found' => 'unknown',
				),
				array(
					'after_undo'       => SiteCheck::UNKNOWN,
					'after_undo_found' => $found,
				),
			) as $cursor
		) {
			$text = SwapStep::undone_text( $cursor );
			$this->assertLessThanOrEqual( self::LIMIT, mb_strlen( $text ), $text );
			$this->assertStringNotContainsString( SwapStep::unchecked_text( $found ), $text, 'what was found is in the log' );
		}
		$other = new \ReflectionMethod( SwapStep::class, 'other_file' );
		$other->setAccessible( true );
		foreach ( array( null, JobActions::LEFT_NO_JOB, JobActions::LEFT_NOT_ENDED, JobActions::LEFT_STAYS, 'gone' ) as $outcome ) {
			$left = null === $outcome ? null : array(
				'outcome' => $outcome,
				'id'      => $big,
			);
			$this->assertTrue( JobStore::fits( (string) $other->invoke( null, $left ) ), (string) $outcome );
		}
		$this->assertLessThanOrEqual( self::LIMIT, mb_strlen( ( new RunnerTexts( false ) )->fence_closed() ) );
		// Written without a run: whole, with the most of what they name.
		$this->assertTrue( JobStore::fits( ( new RunnerTexts( false ) )->held_unreadable_head( JobRepository::unreadable_parts( array( 'cursor_json', 'options_json', 'questions_json' ) ) ) ) );
		$this->assertTrue( JobStore::fits( ( new RunnerTexts( false ) )->held_columns_head( str_repeat( 'f', 8 ) ) ) );
		$this->assertLessThanOrEqual( self::LIMIT, mb_strlen( RestoreSummary::headline() ) );
	}
}
