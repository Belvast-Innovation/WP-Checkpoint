<?php

namespace WPCheckpoint\Tests\Unit\Support;

use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Support\Report;
use WPCheckpoint\Support\TextMask;
use WPCheckpoint\Support\Utf8;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The masking patterns that are tried once for a run of characters (Redactor::redact(), TextMask::clean()) mask a
 * text exactly as the patterns they replaced, which were tried from every place in the run: the earlier patterns are
 * kept here as the reference, and generated texts are put through both. And they take time that grows with the
 * length of a text, not with its square.
 */
final class MaskPatternsTest extends TestCase {

	const KEY = '(?:pass(?:word|wd|phrase)?|pwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|client[_-]?secret|authorization|credentials?|auth)';

	/**
	 * The redactor's patterns as they were, in its order.
	 *
	 * @return array<string, string>
	 */
	private static function earlier(): array {
		return array(
			'#(\b[a-z][a-z0-9+.-]*://[^/\s:@]+:)[^@\s/]+(@)#i' => '$1[redacted]$2',
			'#\b(bearer|basic)\s+[A-Za-z0-9\-._~+/=]+#i' => '$1 [redacted]',
			'#("[^"]*' . self::KEY . '[^"]*"\s*:\s*)("(?:\\\\.|[^"\\\\])*"|[^,}\s\]]+)#i' => '$1"[redacted]"',
			'#(\b[A-Za-z0-9_.\-]*' . self::KEY . '[A-Za-z0-9_.\-]*\s*(?:=>|=|:)\s*)(?!\[redacted\])(?:"[^"]*"|\'[^\']*\'|[^\s&,;"\'\]\}]+)#i' => '$1[redacted]',
			'#\b(?:AKIA|ASIA)[0-9A-Z]{16}\b#'            => '[redacted]',
			'#\b([A-Za-z0-9])[A-Za-z0-9._%+\-]*@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})\b#' => '$1***@$2',
		);
	}

	/**
	 * A text through the redactor's earlier patterns.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function redacted_earlier( string $text ): string {
		$text = Utf8::scrub( $text );
		foreach ( self::earlier() as $pattern => $replacement ) {
			$text = (string) preg_replace( $pattern, $replacement, $text );
		}
		return $text;
	}

	/**
	 * A text through the pipeline with the earlier patterns: TextMask::clean() of a mask that knows no path and no
	 * host, step for step.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function cleaned_earlier( string $text ): string {
		$text = self::redacted_earlier( Utf8::neutralize_controls( Utf8::scrub( $text ) ) );
		$text = (string) Report::mask_paths( $text, array() );
		$text = (string) Report::mask_hosts( $text, array(), array(), false, '' );
		return (string) preg_replace( '/[a-z0-9][a-z0-9-]*-\d{8}-\d{6}-[0-9a-f]{4}(?![a-z0-9-])(?!\.(?!(?:part\d{3,}\.)?wpcheckpoint\.|manifest\.json)[A-Za-z0-9])/', '[backup]', $text );
	}

	/**
	 * The pieces the texts of a kind are put together from: what the pattern of that kind is made of, what ends a
	 * run of it, and whole examples of what it masks.
	 *
	 * @return array<string, string[]>
	 */
	private static function pieces(): array {
		return array(
			'address in a URL' => array( 'http', 'HTTP', 's3', '://', ':', '@', '/', 'user', 'pw', 'host', '.', '+', '-', '_', ' ', 'a', '1', "\n", ':/', '//', 'ftp://u:p@h', '://u:', ':p@' ),
			'quoted key'       => array( '"', '"', 'password', 'auth', 'Token', 'x', ':', ' ', ',', '}', ']', '\\', '\\"', 'secret', 'a', '{', "\n", 'api_key', 'pass', '"pwd":"x"', '": ' ),
			'key and value'    => array( 'password', 'auth', 'TOKEN', 'x', 'y1', '=', '=>', ':', ' ', '.', '-', '_', '&', ',', ';', '"', "'", '[redacted]', ']', '}', 'pwd', "\t", 'a', '>', '[', 'bearer ', 'basic ', 'AKIA0123456789ABCDEF' ),
			'e-mail address'   => array( 'a', 'B', '1', '.', '_', '%', '+', '-', '@', 'example', '.com', '.c', ' ', 'x.org', '@@', ',', 'aa', '/', 'bob@x.org' ),
			'backup name'      => array( 'site', 'a', '-', '--', '20260918', '100000', 'a1b2', 'ffff', '.', 'wpcheckpoint.', 'zip', 'part001.', 'manifest.json', 'S', ' ', '1', 'x', '/', '-20260918-100000-a1b2', 'g' ),
		);
	}

	public function test_generated_texts_are_masked_as_the_earlier_patterns_masked_them(): void {
		$rounds = 20000;
		$mask   = TextMask::redact_only( new Redactor() );
		$all    = array_merge( ...array_values( self::pieces() ) );
		$kinds  = self::pieces() + array( 'every kind together' => $all );
		mt_srand( 20261224 );
		foreach ( $kinds as $kind => $pieces ) {
			$masked = 0;
			for ( $i = 0; $i < $rounds; $i++ ) {
				$count = mt_rand( 1, 14 );
				$text  = '';
				for ( $k = 0; $k < $count; $k++ ) {
					$text .= $pieces[ mt_rand( 0, count( $pieces ) - 1 ) ];
				}
				$expected = self::cleaned_earlier( $text );
				$this->assertSame( $expected, $mask->clean( $text ), $kind . ': ' . var_export( $text, true ) );
				$this->assertSame( self::redacted_earlier( $text ), ( new Redactor() )->redact( $text ), $kind . ' (redactor): ' . var_export( $text, true ) );
				if ( $expected !== $text ) {
					++$masked;
				}
			}
			// The control: the generator makes texts of this kind that are masked at all, and many of them.
			$this->assertGreaterThan( $rounds / 200, $masked, $kind . ': texts the earlier patterns change' );
		}
	}

	public function test_what_made_the_earlier_patterns_differ_from_a_pattern_tried_once_for_a_run_is_masked_the_same(): void {
		$mask = TextMask::redact_only( new Redactor() );
		foreach (
			array(
				// A match that ends inside a run: the next address begins where it ended.
				'.ca.com.cexample@.Bx.org+B@1x.org',
				'//aa@1.com.com.c@-x.org',
				// A run that begins with what cannot begin a match.
				'--password=x',
				'+.http://u:p@h',
				'%%foo@example.com',
				'--site-20260918-100000-a1b2',
				// A run after a match that ended at a quote.
				'password="x"token=abc',
				// A key in a later run of the value's own text.
				'foo=password=secret',
			) as $text
		) {
			$this->assertSame( self::cleaned_earlier( $text ), $mask->clean( $text ), $text );
			$this->assertNotSame( $text, $mask->clean( $text ), 'and it is masked: ' . $text );
		}
	}

	public function test_a_long_run_takes_time_that_grows_with_its_length(): void {
		$proc = proc_open(
			array( PHP_BINARY, '-d', 'pcre.jit=0', dirname( __DIR__, 2 ) . '/Fixtures/Support/mask-time-child.php' ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			null,
			array(
				'WPCHECKPOINT_TEST_SUITE' => 'unit',
				'PATH'                    => (string) getenv( 'PATH' ),
			)
		);
		$this->assertIsResource( $proc );
		$out  = (string) stream_get_contents( $pipes[1] );
		$err  = (string) stream_get_contents( $pipes[2] );
		$code = proc_close( $proc );
		$this->assertSame( 0, $code, "exit {$code}\nstdout: {$out}\nstderr: {$err}" );
		$result = json_decode( $out, true );
		$this->assertIsArray( $result, "stdout: {$out}\nstderr: {$err}" );
		$this->assertTrue( $result['pipeline'], 'the control: the child masks' );
		$this->assertContains( $result['jit'], array( '0', '' ), 'and runs without the JIT' );
		unset( $result['pipeline'], $result['jit'] );
		$this->assertSame( array( 'key', 'name', 'mail', 'scheme', 'quoted' ), array_keys( $result ) );
		foreach ( $result as $which => $took ) {
			// Tried from every place in the run, each of these takes more than ten seconds on the machine this was
			// written on (the key's 10 KB took 21 s); tried once for the run, under a tenth of a second.
			$this->assertLessThan( 3000, $took['ms'], sprintf( '%s: %d bytes in %d ms', $which, $took['bytes'], $took['ms'] ) );
		}
	}
}
