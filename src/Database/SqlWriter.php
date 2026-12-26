<?php
/**
 * Turns rows into SQL text.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Database;

/**
 * Pure formatting: identifiers in backticks, NULL as NULL, numeric
 * columns unquoted when the value looks like a number, BIT columns as the
 * number their bits make, binary columns as
 * X'..' hex, everything else as a single-quoted string with backslash
 * escapes. Backslash escaping is byte-safe only when no continuation
 * byte of a multibyte character can be 0x5C or 0x27, which holds for
 * utf8 and utf8mb4 (continuation bytes are 0x80-0xBF) and not for GBK,
 * Big5 or Shift_JIS; on such a connection every string goes out as hex
 * (hex_all), correct at the cost of readability.
 *
 * A text column whose character set the connection does not carry without loss (carries()) is a kind of its
 * own, "as:<character set>" (text_kind()): the server would convert its values to the connection's character
 * set on the way out, losing every character that set does not have, and a literal without a character set
 * is read back as the connection's. The exporter asks for such a column's own bytes (select_term()) and
 * value() writes them as _<character set> X'..', which every supported server stores as they are, whatever the
 * connection of the import.
 */
final class SqlWriter {

	/**
	 * Whether every string is written as hex.
	 *
	 * @var bool
	 */
	private $hex_all;

	/**
	 * Constructor.
	 *
	 * @param string $charset Connection character set.
	 */
	public function __construct( string $charset ) {
		$this->hex_all = ! self::backslash_safe( $charset );
	}

	/**
	 * The prefix of the kind of a text column that is written with its own character set.
	 */
	const AS_PREFIX = 'as:';

	/**
	 * A character set's name as compared here: lower case, "utf8" as "utf8mb3" (two names of one set), '' for
	 * anything that is not a plain name.
	 *
	 * @param string $charset Name.
	 * @return string
	 */
	public static function charset_name( string $charset ): string {
		$charset = strtolower( $charset );
		if ( 1 !== preg_match( '/\A[a-z0-9]{1,32}\z/', $charset ) ) {
			return '';
		}
		return 'utf8' === $charset ? 'utf8mb3' : $charset;
	}

	/**
	 * The character set of a column from what SHOW FULL COLUMNS says of it: the collation's first part, utf8mb4
	 * for MySQL's JSON type (which has no collation and takes text of that set only), '' for a column that has
	 * none (numbers, dates, binary).
	 *
	 * @param string      $type      Column type.
	 * @param string|null $collation Collation, null when the column has none.
	 * @return string
	 */
	public static function column_charset( string $type, $collation ): string {
		if ( null === $collation || '' === (string) $collation ) {
			return 1 === preg_match( '/\Ajson\b/i', $type ) ? 'utf8mb4' : '';
		}
		$collation = strtolower( (string) $collation );
		$end       = strpos( $collation, '_' );
		$name      = self::charset_name( false === $end ? $collation : substr( $collation, 0, $end ) );
		return 'binary' === $name ? '' : $name;
	}

	/**
	 * Whether a connection in one character set returns and takes the values of a column in another without
	 * loss: the same set, a column whose every character has the same bytes in the connection's (ascii in a
	 * set that keeps ASCII, utf8mb3 in utf8mb4), and latin1 through a UTF-8 connection. Nothing else: what
	 * another conversion keeps is not judged here.
	 *
	 * @param string $connection Connection character set ('' when unknown).
	 * @param string $column     Column character set.
	 * @return bool
	 */
	public static function carries( string $connection, string $column ): bool {
		$connection = self::charset_name( $connection );
		$column     = self::charset_name( $column );
		if ( '' === $connection || '' === $column ) {
			return false;
		}
		if ( $connection === $column ) {
			return true;
		}
		if ( 'ascii' === $column ) {
			return in_array( $connection, array( 'utf8mb3', 'utf8mb4', 'latin1' ), true );
		}
		if ( 'latin1' === $column ) {
			// Not the same bytes, but a conversion that loses nothing: each of latin1's 256 bytes is a character of
			// its own in both, and comes back as that byte (every one of them is run on every supported server,
			// tests/Fixtures/Database/charset-matrix.php). The tables of an older site are written as they always were.
			return in_array( $connection, array( 'utf8mb3', 'utf8mb4' ), true );
		}
		return 'utf8mb3' === $column && 'utf8mb4' === $connection;
	}

	/**
	 * The kind of a text column on a connection: 'text' when the connection carries its character set (or it
	 * has none), "as:<character set>" otherwise.
	 *
	 * @param string $connection Connection character set ('' when unknown).
	 * @param string $column     Column character set ('' when it has none).
	 * @return string
	 */
	public static function text_kind( string $connection, string $column ): string {
		$column = self::charset_name( $column );
		return '' === $column || self::carries( $connection, $column ) ? 'text' : self::AS_PREFIX . $column;
	}

	/**
	 * The character set a kind names, '' for the other kinds.
	 *
	 * @param string $kind Column kind.
	 * @return string
	 */
	public static function kind_charset( string $kind ): string {
		return 0 === strpos( $kind, self::AS_PREFIX ) ? self::charset_name( substr( $kind, strlen( self::AS_PREFIX ) ) ) : '';
	}

	/**
	 * Bytes as a literal of a character set: _<character set> X'..'.
	 *
	 * @param string $value   Bytes, as the column stores them.
	 * @param string $charset Character set (a plain name: charset_name()).
	 * @return string
	 * @throws \UnexpectedValueException When the name is not a plain one.
	 */
	public static function hex_as( string $value, string $charset ): string {
		if ( '' === self::charset_name( $charset ) ) {
			throw new \UnexpectedValueException( 'A character set without a plain name.' );
		}
		$hex = bin2hex( $value );
		return "_{$charset} X'{$hex}'"; // See hex().
	}

	/**
	 * Whether backslash escaping is byte-safe for a character set.
	 *
	 * @param string $charset MySQL charset name.
	 * @return bool
	 */
	public static function backslash_safe( string $charset ): bool {
		return in_array( strtolower( $charset ), array( 'utf8', 'utf8mb3', 'utf8mb4', 'latin1', 'ascii', 'binary' ), true );
	}

	/**
	 * Whether every string is hex-encoded on this connection.
	 *
	 * @return bool
	 */
	public function hex_all(): bool {
		return $this->hex_all;
	}

	/**
	 * A quoted identifier.
	 *
	 * @param string $name Table or column name.
	 * @return string
	 */
	public static function identifier( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Classify a column from its SHOW COLUMNS type: 'binary', 'numeric', 'bit' or 'text'.
	 *
	 * A BIT column is a kind of its own: what a driver returns for it is not the same everywhere (mysqlnd turns
	 * the bits into a decimal number, as text; a client library that does not returns the bytes), so the exporter
	 * asks the server for the number (select_term()) and value() writes that number.
	 *
	 * @param string $type Column type as SHOW COLUMNS prints it ("bigint(20) unsigned", "varbinary(255)").
	 * @return string
	 */
	public static function kind( string $type ): string {
		$type = strtolower( $type );
		if ( 1 === preg_match( '/\Abit\b/', $type ) ) {
			return 'bit';
		}
		if ( 1 === preg_match( '/\A(?:tiny|medium|long)?blob|\A(?:var)?binary/', $type ) ) {
			return 'binary';
		}
		if ( 1 === preg_match( '/\A(?:tiny|small|medium|big)?int\b|\A(?:decimal|numeric|float|double|real|year)\b|\Abool(?:ean)?\b/', $type ) ) {
			return 'numeric';
		}
		return 'text';
	}

	/**
	 * How a column of a kind is selected for value(): by its name, except a BIT column, whose value is asked for
	 * as a number ("col + 0": the server's own conversion, up to 18446744073709551615 for BIT(64)), whatever the
	 * driver would have made of the bits, and a column written with its own character set, whose bytes are asked
	 * for as they are stored (CAST AS BINARY).
	 *
	 * @param string $column Column name.
	 * @param string $kind   Column kind (see kind()).
	 * @return string
	 */
	public static function select_term( string $column, string $kind ): string {
		if ( '' !== self::kind_charset( $kind ) ) {
			return 'CAST(' . self::identifier( $column ) . ' AS BINARY)'; // The column's own bytes: no conversion to the connection's character set.
		}
		return 'bit' === $kind ? '(' . self::identifier( $column ) . '+0)' : self::identifier( $column );
	}

	/**
	 * One value as SQL.
	 *
	 * @param string|null $value Value as the driver returned it (a BIT column's as select_term() asks for it).
	 * @param string      $kind  Column kind (see kind()).
	 * @return string
	 * @throws \UnexpectedValueException When a BIT column's value is not a number: it was not selected as select_term() has it.
	 */
	public function value( $value, string $kind ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		$value = (string) $value;
		if ( 'bit' === $kind ) {
			// A number, written as one: the import stores its bits. Anything else would be bytes of unknown meaning
			// ("0" as text is the byte 0x30, and as bits it is 48), and is not guessed at.
			if ( 1 !== preg_match( '/\A[0-9]{1,20}\z/', $value ) ) {
				throw new \UnexpectedValueException( 'A BIT column\'s value did not arrive as a number.' );
			}
			return $value;
		}
		if ( 'numeric' === $kind && 1 === preg_match( '/\A-?(?:\d+|\d*\.\d+)(?:[eE][-+]?\d+)?\z/', $value ) ) {
			return $value;
		}
		$charset = self::kind_charset( $kind );
		if ( '' !== $charset ) {
			return self::hex_as( $value, $charset );
		}
		if ( $this->hex_all && '' === $value ) {
			return "X''"; // Not '': a quoted string, which the import refuses under such a character set (ChunkReader).
		}
		if ( 'binary' === $kind || $this->hex_all ) {
			return self::hex( $value );
		}
		return self::quote( $value );
	}

	/**
	 * A string as X'..' (or '' when empty, which MySQL treats the same).
	 *
	 * @param string $value Bytes.
	 * @return string
	 */
	public static function hex( string $value ): string {
		if ( '' === $value ) {
			return "''";
		}
		$hex = bin2hex( $value );
		return "X'{$hex}'"; // Interpolation allocates the result once; a large value is not copied twice.
	}

	/**
	 * A single-quoted, backslash-escaped string.
	 *
	 * @param string $value Bytes.
	 * @return string
	 */
	public static function quote( string $value ): string {
		$escaped = strtr(
			$value,
			array(
				'\\'   => '\\\\',
				"'"    => "\\'",
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"\x1a" => '\\Z',
			)
		);
		return "'{$escaped}'"; // See hex().
	}

	/**
	 * The head of an INSERT statement: INSERT INTO `t` (`a`, `b`) VALUES .
	 *
	 * @param string   $table   Table name.
	 * @param string[] $columns Column names.
	 * @return string
	 */
	public static function insert_head( string $table, array $columns ): string {
		return 'INSERT INTO ' . self::identifier( $table ) . ' (' . implode( ', ', array_map( array( __CLASS__, 'identifier' ), $columns ) ) . ') VALUES ';
	}

	/**
	 * The values of one row as SQL, in order. The exporter writes them
	 * one by one so a large value is held once, not concatenated.
	 *
	 * @param array<int, string|null> $row   Values.
	 * @param string[]                $kinds Column kinds in the same order.
	 * @return string[]
	 */
	public function values( array $row, array $kinds ): array {
		$out = array();
		foreach ( $row as $i => $value ) {
			$out[] = $this->value( $value, isset( $kinds[ $i ] ) ? $kinds[ $i ] : 'text' );
		}
		return $out;
	}

	/**
	 * One row as a parenthesised tuple.
	 *
	 * @param array<int, string|null> $row   Values.
	 * @param string[]                $kinds Column kinds in the same order.
	 * @return string
	 */
	public function tuple( array $row, array $kinds ): string {
		return '(' . implode( ',', $this->values( $row, $kinds ) ) . ')';
	}
}
