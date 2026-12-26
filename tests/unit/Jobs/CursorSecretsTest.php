<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\CursorSecrets;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * A secret that is an ordinary word refuses a cursor only where a value is that word and nothing else; a distinctive
 * secret is found anywhere in the encoded cursor, in every escaped form.
 */
final class CursorSecretsTest extends TestCase {

	/**
	 * Whether a value is refused for holding one of the secrets.
	 *
	 * @param array<mixed> $value   Cursor, options or questions.
	 * @param string[]     $secrets Secrets.
	 * @return bool
	 */
	private static function refused( array $value, array $secrets ): bool {
		try {
			CursorSecrets::assert_none( json_encode( $value ), $secrets );
		} catch ( \InvalidArgumentException $e ) {
			self::assertSame( 'Cursor must not contain credentials.', $e->getMessage() );
			return true;
		}
		return false;
	}

	public function test_a_secret_that_is_an_ordinary_word_refuses_only_a_value_that_is_that_word(): void {
		$secrets  = array( 'data', 'file', 'password', 'wp-checkpoint', '123456' );
		$ordinary = array(
			'contents' => array(
				'database' => true,
				'files'    => array( 'uploads', 'plugins' ),
			),
			'data'     => array( 'table' => 'wp_postmeta_data' ),
			'file'     => 'site-password-20261226.wpcheckpoint.zip',
			'dir'      => 'wp-checkpoint-a1b2c3/backups',
			'offset'   => 123456,
			'bytes'    => 91234567,
			'id'       => 'x123456',
		);
		$this->assertFalse( self::refused( $ordinary, $secrets ), 'keys, numbers and parts of longer values' );
		// The control: each of these secrets is looked for, and found where a value is it and nothing else.
		foreach ( $secrets as $secret ) {
			$this->assertTrue( self::refused( array( 'note' => $secret ) + $ordinary, array( $secret ) ), $secret );
			$this->assertTrue( self::refused( $ordinary + array( 'deep' => array( array( 'list', array( 'in' => $secret ) ) ) ), array( $secret ) ), 'at any depth: ' . $secret );
		}
		$this->assertFalse( self::refused( array( 'note' => 'abc' ), array( 'abc' ) ), 'shorter than the minimum: not looked for' );
	}

	public function test_a_distinctive_secret_is_found_anywhere_in_every_escaped_form(): void {
		$secrets = array( 'Ab/cd123', 'x"y12345678', 'back\\slash1', 'pässwörd123', 'pass word', 'abcdefghijklmnop', 'k3j9x7q2', 'ab.cd-12_x' );
		foreach ( $secrets as $secret ) {
			$this->assertTrue( CursorSecrets::distinctive( $secret ), $secret );
			$this->assertTrue( self::refused( array( 'url' => 'mysql://user:' . $secret . '@host/name' ), $secrets ), 'inside a value: ' . $secret );
			$this->assertTrue( self::refused( array( 'url' => 'mysql://user:' . rawurlencode( $secret ) . '@host/name' ), $secrets ), 'URL-encoded inside a value: ' . $secret );
			$this->assertTrue( self::refused( array( 'html' => '<a title="' . htmlspecialchars( $secret, ENT_QUOTES, 'UTF-8' ) . '">' ), $secrets ), 'as HTML inside a value: ' . $secret );
			$this->assertTrue( self::refused( array( 'x' . $secret => 1 ), $secrets ), 'inside a key: ' . $secret );
		}
		$this->assertTrue( self::refused( array( 'offset' => 1234567890123456 ), array( '1234567890123456' ) ), 'a long secret inside a number' );
		$this->assertFalse( self::refused( array( 'table' => 'wp_posts', 'offset' => 500 ), $secrets ), 'the control: identifiers pass' );
		// Where the line is: one byte shorter, or without the byte that sets it apart, only a whole value is compared.
		foreach ( array( 'Ab/cd12', 'k3j9x7q', 'abcdefghijklmno', 'ab.cd-ef_x', '123456789012345' ) as $secret ) {
			$this->assertFalse( CursorSecrets::distinctive( $secret ), $secret );
			$this->assertFalse( self::refused( array( 'url' => 'mysql://user:' . $secret . '@host/name' ), array( $secret ) ), 'inside a value: ' . $secret );
			$this->assertTrue( self::refused( array( 'url' => $secret ), array( $secret ) ), 'the control, a whole value: ' . $secret );
		}
	}

	public function test_a_whole_value_is_compared_with_every_escaped_form_of_a_short_secret(): void {
		$secret = 'a/b"';
		$this->assertFalse( CursorSecrets::distinctive( $secret ) );
		$this->assertTrue( self::refused( array( 'v' => $secret ), array( $secret ) ), 'as it is' );
		$this->assertTrue( self::refused( array( 'v' => rawurlencode( $secret ) ), array( $secret ) ), 'URL-encoded' );
		$this->assertTrue( self::refused( array( 'v' => htmlspecialchars( $secret, ENT_QUOTES, 'UTF-8' ) ), array( $secret ) ), 'as HTML' );
		$this->assertTrue( self::refused( array( 'v' => substr( (string) json_encode( $secret ), 1, -1 ) ), array( $secret ) ), 'JSON-escaped once more' );
		$this->assertFalse( self::refused( array( 'v' => 'see ' . $secret ), array( $secret ) ), 'not a part of a longer value' );
		$this->assertFalse( self::refused( array( $secret => 1 ), array( $secret ) ), 'not a key' );
		$this->assertTrue( self::refused( array( 'v' => '1234' ), array( '1234' ) ), 'a string of digits that is the whole value' );
		$this->assertFalse( self::refused( array( 'v' => 1234 ), array( '1234' ) ), 'not a number' );
	}

	public function test_what_cannot_be_encoded_or_decoded_is_refused(): void {
		foreach ( array( false, '{"a":' ) as $json ) {
			try {
				CursorSecrets::assert_none( $json, array( 'data' ) );
				$this->fail( 'accepted' );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertSame( 'Cursor cannot be encoded.', $e->getMessage() );
			}
		}
		CursorSecrets::assert_none( '{"a":"b"}', array( 'data' ) );
		$this->assertTrue( true, 'the control: what decodes passes' );
	}
}
