<?php
/**
 * Which database server a restore runs on, as far as versioned comments go.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fixed text; the importer adds the table and chunk.

/**
 * SHOW CREATE TABLE wraps what only some servers understand in a versioned
 * comment ("/*!50100 PARTITION BY ... *\/", "/*!80023 INVISIBLE *\/",
 * MariaDB's "/*M!100307 ... *\/"), and each server decides by its own kind
 * and version whether to run the content. CreateTable takes that decision
 * here, before the statement is judged, and sends the server a statement
 * without any comment: what is judged is what runs.
 *
 * The rule of runs() is the servers' own, so that a backup restores as it
 * did when the server decided: MySQL runs "/*!NNNNN" when its version is at least
 * NNNNN and never "/*M!"; MariaDB runs both when its version is at least
 * the number, except "/*!" with a number from 50700 to 99999 (features of
 * MySQL 5.7 and later it does not share). A comment without a number is
 * run by every server of its kind. One place where it does not follow:
 * MySQL 5.7 and 8.0 read only five digits of a six-digit number and run the
 * rest, sixth digit first, which is a syntax error (observed on 5.7.44 and
 * 8.0.46); such a comment is dropped here, as MySQL 8.4 drops it, so a
 * table from MariaDB loses the attribute instead of failing the restore.
 * If this rule were wrong about a server,
 * a table would lose an attribute or the statement would fail there; it
 * could not make the server run something that was not judged.
 */
final class ServerKind {

	/**
	 * Whether the server is MariaDB.
	 *
	 * @var bool
	 */
	private $mariadb;

	/**
	 * Version as the comments write it (major * 10000 + minor * 100 + patch), or 0 when it could not be read.
	 *
	 * @var int
	 */
	private $version;

	/**
	 * Constructor.
	 *
	 * @param bool $mariadb Whether the server is MariaDB.
	 * @param int  $version Version number, 0 when unknown.
	 */
	public function __construct( bool $mariadb, int $version ) {
		$this->mariadb = $mariadb;
		$this->version = max( 0, $version );
	}

	/**
	 * From the server's own description of itself (mysqli's server_info, $wpdb->db_server_info()): "8.0.36",
	 * "10.11.6-MariaDB-log", or "5.5.5-10.6.12-MariaDB", the form MariaDB sends to older clients.
	 *
	 * @param string $info The description.
	 * @return self The version is 0 when the description does not start with one.
	 */
	public static function from_info( string $info ): self {
		$mariadb = false !== stripos( $info, 'mariadb' );
		if ( $mariadb && 0 === strncmp( $info, '5.5.5-', 6 ) ) {
			$info = (string) substr( $info, 6 );
		}
		$version = 0;
		if ( 1 === preg_match( '/\A([0-9]{1,3})\.([0-9]{1,2})\.([0-9]{1,2})(?![0-9])/', $info, $m ) ) {
			$version = (int) $m[1] * 10000 + (int) $m[2] * 100 + (int) $m[3];
		}
		return new self( $mariadb, $version );
	}

	/**
	 * Whether this server runs the content of a versioned comment.
	 *
	 * @param bool     $mariadb_only Whether the comment is MariaDB's own form ("/*M!").
	 * @param int|null $version      The comment's version number, or null when it has none.
	 * @return bool
	 * @throws Refused When the comment has a number and this server's version is not known.
	 */
	public function runs( bool $mariadb_only, $version ): bool {
		if ( $mariadb_only && ! $this->mariadb ) {
			return false;
		}
		if ( null === $version ) {
			return true;
		}
		if ( 0 === $this->version ) {
			throw new Refused( 'CREATE TABLE has a versioned comment, and the version of this database server could not be read to decide whether its content applies here.' );
		}
		if ( $this->mariadb && ! $mariadb_only && $version >= 50700 && $version <= 99999 ) {
			return false;
		}
		return $this->version >= $version;
	}
}
