<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\MissingPaths;
use WPCheckpoint\Jobs\RestoreAsk;
use WPCheckpoint\Jobs\RestoreFilesPreflightStep;
use WPCheckpoint\Jobs\RestoreSummary;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * What can be told of the paths a restore would leave missing is said from one place (MissingPaths): the English and
 * the translatable words are the same, the five texts that speak of them (the question, the summary, the refusal of a
 * restore nobody attends, the stop, the job log) take them from there, and no other place writes them itself or says
 * the paths the backup names are simply "this site has".
 */
final class MissingPathsTest extends TestCase {

	/**
	 * The files that speak of the missing paths, and how many times each takes the words from MissingPaths.
	 */
	const USERS = array(
		'src/Jobs/QuestionText.php'              => 1, // The question.
		'src/Jobs/RestoreSummary.php'            => 1, // The summary.
		'src/Jobs/RestoreAsk.php'                => 1, // The refusal.
		'src/Jobs/RestoreFilesPreflightStep.php' => 3, // The stop, and the two log lines (as chosen, as the option lets).
	);

	public function test_the_english_words_are_the_translatable_ones(): void {
		$this->assertSame( MissingPaths::ENGLISH_ONE, MissingPaths::named( 1 ) );
		$this->assertSame( MissingPaths::ENGLISH_MANY, MissingPaths::named( 2 ) );
		$this->assertSame( MissingPaths::english( 1 ), MissingPaths::named( 1 ) );
		$this->assertSame( MissingPaths::english( 7 ), MissingPaths::named( 7 ) );
		$this->assertStringContainsString( MissingPaths::ENGLISH_MANY, MissingPaths::ENGLISH_BOTH );
	}

	public function test_the_texts_take_the_words_from_one_place_and_no_other_writes_them(): void {
		$root  = dirname( __DIR__, 3 );
		$found = array();
		$own   = 0; // The control: the same look finds the words where they are.
		$uses  = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( '.php' !== substr( (string) $file, -4 ) ) {
				continue;
			}
			$relative = str_replace( '\\', '/', substr( (string) $file, strlen( $root ) + 1 ) );
			$tokens   = token_get_all( (string) file_get_contents( (string) $file ) );
			foreach ( $tokens as $i => $token ) {
				if ( ! is_array( $token ) ) {
					continue;
				}
				if ( T_STRING === $token[0] && 'MissingPaths' === $token[1] && is_array( $tokens[ $i + 1 ] ?? null ) && T_DOUBLE_COLON === $tokens[ $i + 1 ][0] ) {
					$uses[ $relative ] = ( $uses[ $relative ] ?? 0 ) + 1;
				}
				// The words themselves, or the old ones that said "this site has" of all of them.
				if ( T_CONSTANT_ENCAPSED_STRING === $token[0] && 1 === preg_match( '/could not be shown to be gone|when the restore looked|this site has would|paths this site has (?:would|that)|this site (?:has|had) (?:is|are) missing/i', $token[1] ) ) {
					if ( 'src/Jobs/MissingPaths.php' === $relative ) {
						++$own;
					} else {
						$found[] = $relative . ':' . $token[2];
					}
				}
			}
		}
		$this->assertSame( 4, $own, 'the control: the two English constants and the two translatable literals are found' );
		$this->assertSame( array(), $found, 'the words written elsewhere than in MissingPaths' );
		$users = self::USERS;
		$taken = array_intersect_key( $uses, self::USERS );
		ksort( $users );
		ksort( $taken );
		$this->assertSame( $users, $taken, 'each text takes the words from MissingPaths' );
		$this->assertSame( array(), array_diff_key( $uses, self::USERS ), 'a place that takes them is listed here' );
	}

	public function test_the_summary_and_the_refusal_say_them(): void {
		$summary = RestoreSummary::text(
			array(
				RestoreFilesPreflightStep::RECORD_NOT_HELD         => 3,
				RestoreFilesPreflightStep::RECORD_NOT_HELD_UNNAMED => 1,
			)
		);
		$this->assertStringContainsString( '2 files and directories are missing after the restore (' . MissingPaths::named( 2 ) . ')', $summary );
		$one = RestoreSummary::text( array( RestoreFilesPreflightStep::RECORD_NOT_HELD => 1 ) );
		$this->assertStringContainsString( '1 file or directory is missing after the restore (' . MissingPaths::named( 1 ) . ')', $one );
		$this->assertStringContainsString( MissingPaths::ENGLISH_BOTH, RestoreAsk::KINDS[ RestoreFilesPreflightStep::MISSING_KIND ][1] );
	}
}
