<?php
/**
 * No secret in what a job's row keeps.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Support\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * The check that an encoded cursor (or the options, or the questions) holds none of the installation's secrets, in
 * any of their escaped forms (Redactor::forms()): JobRepository::assert_cursor_has_no_secrets() encodes with
 * wp_json_encode() and asks here; a run made without WordPress encodes with PlainJson and asks here too.
 *
 * How a secret is looked for depends on whether it could be there by chance:
 *
 * - A distinctive secret (distinctive()): at least LONG bytes, or at least MIXED bytes with a byte that is not one
 *   of PLAIN (an upper-case letter, a space, another sign, a non-ASCII byte) or with letters and digits together
 *   (a generated password in lower case). Each of its forms is looked for
 *   anywhere in the encoded text, keys and numbers included, as a part of a longer value too (a URL with the
 *   password in it).
 * - Any other secret of at least MIN_LENGTH bytes (a word such as "data", "password" or "wp-checkpoint", a short
 *   number): refused only where a string value, decoded, is one of its forms and nothing else. Keys, numbers and
 *   parts of longer values are not compared: "database" as a key or a table's name does not hold the password
 *   "data".
 * - A secret shorter than MIN_LENGTH is not looked for.
 *
 * Known limits. A secret that is not distinctive goes unseen inside a longer value. A value that is by itself a
 * word that is also such a secret is refused (the two cannot be told apart). A distinctive secret that occurs by
 * chance in a key or a value (the password "WordPress" and a value holding that word) is refused.
 */
final class CursorSecrets {

	/**
	 * Secrets shorter than this are not looked for (they would match by chance).
	 */
	const MIN_LENGTH = 4;

	/**
	 * From this length a secret with a byte outside PLAIN is looked for anywhere.
	 */
	const MIXED = 8;

	/**
	 * From this length any secret is looked for anywhere.
	 */
	const LONG = 16;

	/**
	 * The bytes identifiers, table names and file names are made of.
	 */
	const PLAIN = 'abcdefghijklmnopqrstuvwxyz0123456789._-';

	/**
	 * Refuse an encoded value that holds a secret.
	 *
	 * @param string|false      $json    The value, encoded (false when it could not be).
	 * @param array<mixed>|null $secrets The secrets (Redactor::installation_secrets() by default).
	 * @return void
	 * @throws \InvalidArgumentException When it could not be encoded, or holds a secret.
	 */
	public static function assert_none( $json, $secrets = null ): void {
		if ( ! is_string( $json ) ) {
			throw new \InvalidArgumentException( 'Cursor cannot be encoded.' );
		}
		$user   = defined( 'DB_USER' ) && is_string( DB_USER ) ? DB_USER : '';
		$values = null;
		foreach ( is_array( $secrets ) ? $secrets : Redactor::installation_secrets() as $secret ) {
			if ( ! is_string( $secret ) || strlen( $secret ) < self::MIN_LENGTH || ( '' !== $user && $secret === $user ) ) {
				continue;
			}
			$anywhere = self::distinctive( $secret );
			if ( ! $anywhere && null === $values ) {
				$values = self::values( $json );
			}
			foreach ( Redactor::forms( $secret ) as $form ) {
				if ( strlen( $form ) < self::MIN_LENGTH ) {
					continue;
				}
				if ( $anywhere ? false !== strpos( $json, $form ) : isset( $values[ $form ] ) ) {
					throw new \InvalidArgumentException( 'Cursor must not contain credentials.' );
				}
			}
		}
	}

	/**
	 * Whether a secret is looked for anywhere in the encoded text (see the class description).
	 *
	 * @param string $secret Secret.
	 * @return bool
	 */
	public static function distinctive( string $secret ): bool {
		$length = strlen( $secret );
		if ( $length >= self::LONG ) {
			return true;
		}
		if ( $length < self::MIXED ) {
			return false;
		}
		// A byte that is not one of PLAIN, or letters and digits together (a generated password in lower case).
		return strspn( $secret, self::PLAIN ) !== $length || ( strcspn( $secret, '0123456789' ) !== $length && strcspn( $secret, 'abcdefghijklmnopqrstuvwxyz' ) !== $length );
	}

	/**
	 * The string values of an encoded value, at any depth, as keys.
	 *
	 * @param string $json Encoded value.
	 * @return array<string, true>
	 * @throws \InvalidArgumentException When it does not decode.
	 */
	private static function values( string $json ): array {
		$decoded = json_decode( $json, true, 1024 ); // Deeper than either encoder goes (512).
		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			throw new \InvalidArgumentException( 'Cursor cannot be encoded.' );
		}
		$values = array();
		$left   = array( $decoded );
		while ( array() !== $left ) {
			$value = array_pop( $left );
			if ( is_array( $value ) ) {
				foreach ( $value as $inner ) {
					$left[] = $inner;
				}
			} elseif ( is_string( $value ) ) {
				$values[ $value ] = true;
			}
		}
		return $values;
	}
}
