<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\JobStore;
use WPCheckpoint\Jobs\RunnerTexts;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * A progress message cut to its column (JobStore::cut_message()): whole while it fits; cut at a word's end with a
 * marker that says the job log has the full text when it does not; never part of a run without spaces (a path, a
 * host or a secret cut in two would pass the masks on its way out), the marker alone instead, never nothing.
 */
final class CutMessageTest extends TestCase {

	/**
	 * Words of $n characters each, separated by spaces.
	 *
	 * @param int $words How many.
	 * @param int $n     Characters in each.
	 * @return string
	 */
	private static function words( int $words, int $n ): string {
		$out = array();
		for ( $i = 0; $i < $words; $i++ ) {
			$out[] = str_repeat( chr( 97 + $i % 26 ), $n );
		}
		return implode( ' ', $out );
	}

	public function test_a_message_of_191_characters_is_kept_whole_and_one_of_192_is_cut_with_the_marker(): void {
		$fits = str_repeat( 'x', 90 ) . ' ' . str_repeat( 'y', 100 );
		$this->assertSame( 191, mb_strlen( $fits ) );
		$this->assertTrue( JobStore::fits( $fits ) );
		$this->assertSame( $fits, JobStore::cut_message( $fits ), 'the control: what fits is kept as it is' );
		$this->assertStringNotContainsString( JobStore::CUT_MARKER, JobStore::cut_message( $fits ) );

		$long = $fits . 'z';
		$this->assertFalse( JobStore::fits( $long ) );
		$cut = JobStore::cut_message( $long );
		$this->assertLessThanOrEqual( 191, mb_strlen( $cut ) );
		$this->assertStringEndsWith( JobStore::CUT_MARKER, $cut );
		$this->assertSame( str_repeat( 'x', 90 ) . JobStore::CUT_MARKER, $cut, 'cut where a word ends, the part of the word that fits not kept' );
	}

	public function test_a_long_message_keeps_as_many_whole_words_as_fit_before_the_marker(): void {
		$message = self::words( 40, 9 ); // 399 characters.
		$cut     = JobStore::cut_message( $message );
		$this->assertLessThanOrEqual( 191, mb_strlen( $cut ) );
		$this->assertStringEndsWith( JobStore::CUT_MARKER, $cut );
		$kept = substr( $cut, 0, -strlen( JobStore::CUT_MARKER ) );
		$this->assertStringStartsWith( $kept, $message );
		$this->assertSame( ' ', substr( $message, strlen( $kept ), 1 ), 'what is kept ends where a word ends' );
		$this->assertGreaterThan( 191 - mb_strlen( JobStore::CUT_MARKER ) - 10, mb_strlen( $kept ), 'as much as fits, not less' );
	}

	public function test_a_message_with_no_space_early_enough_is_stored_as_the_marker_alone_not_as_nothing(): void {
		$run = '/srv/www/' . str_repeat( 'secret-path-', 20 );
		$cut = JobStore::cut_message( $run );
		$this->assertSame( ltrim( JobStore::CUT_MARKER ), $cut, 'before: an empty string' );
		$this->assertStringNotContainsString( 'secret-path', $cut, 'no part of the run' );
		$late = $run . ' words after it';
		$this->assertSame( ltrim( JobStore::CUT_MARKER ), JobStore::cut_message( $late ), 'a space only after the room: the same' );
	}

	public function test_the_marker_given_is_used_and_one_that_would_not_leave_room_falls_back_to_the_english_one(): void {
		$message = self::words( 40, 9 );
		$ours    = ' [cut: see the log]';
		$cut     = JobStore::cut_message( $message, $ours );
		$this->assertStringEndsWith( $ours, $cut );
		$this->assertLessThanOrEqual( 191, mb_strlen( $cut ) );
		$this->assertStringEndsWith( JobStore::CUT_MARKER, JobStore::cut_message( $message, str_repeat( 'm', 120 ) ), 'a marker longer than half the column' );
		$this->assertStringEndsWith( JobStore::CUT_MARKER, JobStore::cut_message( $message, '  ' ), 'an empty one' );
	}

	public function test_the_runners_marker_is_the_stores_and_characters_are_counted_not_bytes(): void {
		$this->assertSame( JobStore::CUT_MARKER, ( new RunnerTexts( false ) )->cut_marker() );
		$this->assertSame( JobStore::CUT_MARKER, ( new RunnerTexts( true ) )->cut_marker(), 'translated by the stand-in, which returns the text' );
		$wide = str_repeat( 'ü', 100 ) . ' ' . str_repeat( 'ö', 90 ); // 191 characters, 381 bytes.
		$this->assertSame( $wide, JobStore::cut_message( $wide ) );
		$cut = JobStore::cut_message( $wide . ' ä' );
		$this->assertSame( str_repeat( 'ü', 100 ) . JobStore::CUT_MARKER, $cut );
		$this->assertTrue( mb_check_encoding( $cut, 'UTF-8' ) );
	}

	public function test_invalid_utf8_is_scrubbed_before_it_is_measured_and_cut(): void {
		$bad = self::words( 30, 9 ) . "\xC3";
		$cut = JobStore::cut_message( $bad );
		$this->assertTrue( mb_check_encoding( $cut, 'UTF-8' ) );
		$this->assertStringEndsWith( JobStore::CUT_MARKER, $cut );
	}
}
