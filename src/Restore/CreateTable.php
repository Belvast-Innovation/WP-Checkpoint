<?php
/**
 * A backup's CREATE TABLE statement: what it defines, and the same statement for the temporary table.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Restore;

use WPCheckpoint\Database\SqlWriter;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages are fixed text with names from the archive; the importer adds the table and chunk.

/**
 * Reads the statement as SHOW CREATE TABLE writes it (MySQL 5.7 to 8.4,
 * MariaDB 10.x to 12) from SqlLexer's tokens, and refuses anything else:
 *
 * - the head is CREATE TABLE and the name of the chunk's table (not
 *   TEMPORARY, not IF NOT EXISTS, not CREATE ... SELECT or LIKE);
 * - each item of the definition is a column, PRIMARY KEY, UNIQUE, KEY,
 *   INDEX, FULLTEXT, SPATIAL, CHECK or a named constraint (a foreign key,
 *   a CHECK, a unique or primary key); a foreign key must have a name
 *   (SHOW CREATE TABLE always writes one), reference a table of this
 *   database (no "db"."table"), and a column must not carry an inline
 *   REFERENCES (MariaDB would make it a foreign key the rules below never
 *   saw);
 * - the table options name an engine from ENGINES (MERGE, FEDERATED,
 *   CONNECT, SPIDER and the like reach other tables, files or servers) and
 *   none of DATA DIRECTORY, INDEX DIRECTORY, CONNECTION, UNION, SELECT, LIKE.
 *
 * What it does not judge: expressions in DEFAULT, generated columns and
 * CHECK constraints are the site's own definition and are evaluated by the
 * server on this table's rows only (the servers refuse subqueries and, for
 * generated columns, non-deterministic functions there); the INSERT
 * statements list every stored column, so no DEFAULT is evaluated while
 * importing. Whether the types, character sets and engine exist here is
 * the server's to say when the statement runs on the temporary table.
 *
 * A versioned comment ("/*!80023 INVISIBLE *\/") is resolved before anything
 * is judged: ServerKind says whether this server would run its content, and
 * read() writes spaces over the markers (content kept) or over the whole
 * comment (content dropped). The statement kept for the server therefore
 * holds no comment at all, and the tokens judged are the tokens it reads:
 * no server decides later that a judged token was only a comment. Any other
 * comment, and a control character outside strings and names, is refused
 * (SHOW CREATE TABLE writes neither).
 *
 * rewrite() replaces, by byte position, the table's name, the name of each
 * foreign key and CHECK constraint (ConstraintNames), and the referenced
 * table of each foreign key: a target restored too is referenced by its
 * temporary name (the server follows the rename at the swap), any other
 * by the name it has on this site), and the collations it is given a new
 * name for. Every other byte is kept.
 * Collations are found by their token, wherever COLLATE stands: the table
 * option, a column, a generated column's expression, a DEFAULT expression,
 * a CHECK constraint, a functional index. A string literal is never one
 * (COMMENT 'COLLATE x' is text), nor is a comment (the lexer drops them).
 */
final class CreateTable {

	/**
	 * Engines a restored table may use (lowercase): none of them reads or writes outside the table itself,
	 * and each can be emptied (TRUNCATE) to be imported again after an interrupted run. ARCHIVE cannot
	 * (ARCHIVE_ENGINE), so a restore of it would work or fail by chance: refused before anything starts.
	 */
	const ENGINES = array( 'innodb', 'myisam', 'aria', 'memory', 'heap', 'csv', 'blackhole', 'rocksdb', 'tokudb' );

	/**
	 * The ARCHIVE engine (lowercase), refused with its own reason.
	 */
	const ARCHIVE_ENGINE = 'archive';

	/**
	 * Words that never belong in the table options: they point the table at other tables, files or servers, or make it a copy of something.
	 */
	const REFUSED_OPTIONS = array( 'DIRECTORY', 'CONNECTION', 'UNION', 'SELECT', 'LIKE', 'AS', 'IGNORE', 'REPLACE' );

	/**
	 * What may stand between two tokens: MySQL's spaces (SqlLexer::spaces()). Anything else there is a comment.
	 */
	const SPACES = " \t\r\n\x0B\x0C";

	/**
	 * Words that start an index item.
	 */
	const INDEX_WORDS = array( 'KEY', 'INDEX', 'UNIQUE', 'FULLTEXT', 'SPATIAL' );

	/**
	 * The statement (without the semicolon).
	 *
	 * @var string
	 */
	private $sql;

	/**
	 * Table name.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Byte range of the table's name in $sql.
	 *
	 * @var array{0: int, 1: int}
	 */
	private $table_span;

	/**
	 * Columns in order: name => whether generated.
	 *
	 * @var array<string, bool>
	 */
	private $columns = array();

	/**
	 * Primary key columns.
	 *
	 * @var string[]
	 */
	private $primary = array();

	/**
	 * Foreign keys.
	 *
	 * @var array<int, array{name: string, name_span: array{0: int, 1: int}, columns: string[], references: string, references_span: array{0: int, 1: int}, referenced_columns: string[]}>
	 */
	private $foreign = array();

	/**
	 * Named CHECK constraints.
	 *
	 * @var array<int, array{name: string, name_span: array{0: int, 1: int}}>
	 */
	private $checks = array();

	/**
	 * Engine as written (empty when the statement names none).
	 *
	 * @var string
	 */
	private $engine = '';

	/**
	 * The AUTO_INCREMENT table option's value as written (digits), or '' when there is none.
	 *
	 * @var string
	 */
	private $auto_increment = '';

	/**
	 * Every collation named after a COLLATE, in order: its name as written, where it stands (AT_* or "column:<name>")
	 * and the byte range of the name in $sql (the quotes included when it was written as a string).
	 *
	 * @var array<int, array{name: string, at: string, span: array{0: int, 1: int}}>
	 */
	private $collations = array();

	/**
	 * Where a collation stands: the table option.
	 */
	const AT_TABLE = 'table';

	/**
	 * Where a collation stands: inside an expression (a generated column, a DEFAULT, a functional index).
	 */
	const AT_EXPRESSION = 'expression';

	/**
	 * Where a collation stands: a CHECK constraint.
	 */
	const AT_CHECK = 'check';

	/**
	 * Read a CREATE TABLE statement.
	 *
	 * @param string                                                  $buffer Buffer holding the statement.
	 * @param array<int, array{0: string, 1: int, 2: int, 3: string}> $tokens SqlLexer::tokens() of it, the last one "end".
	 * @param string                                                  $table  The chunk's table: the statement must create this one.
	 * @param ServerKind|null                                         $server The server the statement is for; without one a statement with a versioned comment is refused.
	 * @return self
	 * @throws Refused When the statement is not one the restore runs.
	 */
	public static function read( string $buffer, array $tokens, string $table, $server = null ): self {
		$start = $tokens[0][1];
		$end   = $tokens[ count( $tokens ) - 1 ][1];
		$self  = new self();

		$self->sql = substr( $buffer, $start, $end - $start );
		// Positions relative to the statement. Every versioned comment is resolved here: its markers are written
		// over with spaces when this server would run its content, the whole comment when it would not, so the
		// statement kept for the server has no comment and the tokens judged below are the ones it will read.
		$list  = array();
		$kept  = true;
		$open  = 0;
		$after = $start;
		foreach ( $tokens as $token ) {
			$gap = $token[1] - $after;
			if ( strspn( $buffer, self::SPACES, $after, $gap ) !== $gap ) {
				throw new Refused( 'CREATE TABLE holds a comment, which SHOW CREATE TABLE does not write.' );
			}
			$after = $token[2];
			if ( 'vopen' === $token[0] ) {
				if ( 1 !== preg_match( '/\A\/\*(M?)!([0-9]{5,6})?\z/', $token[3], $marker ) || 1 !== strspn( $buffer, self::SPACES, $token[2], 1 ) ) {
					throw new Refused( 'CREATE TABLE has a versioned comment that does not start as SHOW CREATE TABLE writes one (no version or one of five or six digits, then a space).' );
				}
				if ( null === $server ) {
					throw new Refused( 'CREATE TABLE has a versioned comment, and the database server it would run on is not known.' );
				}
				$kept = $server->runs( 'M' === $marker[1], isset( $marker[2] ) ? (int) $marker[2] : null );
				$open = $token[1];
				if ( $kept ) {
					$self->blank( $open - $start, $token[2] - $start );
				}
				continue;
			}
			if ( 'vclose' === $token[0] ) {
				$self->blank( ( $kept ? $token[1] : $open ) - $start, $token[2] - $start );
				$kept = true;
				continue;
			}
			if ( 'end' === $token[0] || ! $kept ) {
				continue;
			}
			if ( 'p' === $token[0] && ( ord( $token[3] ) < 0x20 || 0x7F === ord( $token[3] ) ) ) {
				throw new Refused( 'CREATE TABLE has a control character outside any string or name.' );
			}
			// What such a byte is depends on the connection's character set, and the server need not take it for part
			// of a word as this reader does. SHOW CREATE TABLE quotes every name, so it writes none outside quotes.
			if ( 'word' === $token[0] && 0 !== preg_match( '/[\x80-\xFF]/', $token[3] ) ) {
				throw new Refused( 'CREATE TABLE has a byte that is not ASCII outside any string or name.' );
			}
			$list[] = array( $token[0], $token[1] - $start, $token[2] - $start, $token[3] );
		}
		if ( count( $list ) < 5 || ! self::is_word( $list[0], 'CREATE' ) || ! self::is_word( $list[1], 'TABLE' ) ) {
			throw new Refused( 'The statement is not CREATE TABLE followed by the table\'s name.' );
		}
		if ( 'id' !== $list[2][0] || $list[2][3] !== $table ) {
			throw new Refused( 'CREATE TABLE names another table.' );
		}
		$self->table      = $table;
		$self->table_span = array( $list[2][1], $list[2][2] );
		if ( 'p' !== $list[3][0] || '(' !== $list[3][3] ) {
			throw new Refused( 'CREATE TABLE is not followed by a column list.' );
		}
		$depth = 1;
		$item  = array();
		$i     = 4;
		for ( $count = count( $list ); $i < $count; $i++ ) {
			$token = $list[ $i ];
			if ( 'p' === $token[0] && '(' === $token[3] ) {
				++$depth;
			} elseif ( 'p' === $token[0] && ')' === $token[3] ) {
				--$depth;
				if ( 0 === $depth ) {
					$self->item( $item );
					break;
				}
			} elseif ( 'p' === $token[0] && ',' === $token[3] && 1 === $depth ) {
				$self->item( $item );
				$item = array();
				continue;
			}
			$item[] = $token;
		}
		if ( 0 !== $depth ) {
			throw new Refused( 'The column list of CREATE TABLE is not closed.' );
		}
		$self->options( array_slice( $list, $i + 1 ) );
		if ( array() === $self->columns ) {
			throw new Refused( 'CREATE TABLE defines no columns.' );
		}
		return $self;
	}

	/**
	 * Write spaces over a byte range of the statement (every position after it stays where it was).
	 *
	 * @param int $from First byte.
	 * @param int $to   The byte after the last.
	 * @return void
	 */
	private function blank( int $from, int $to ): void {
		$this->sql = substr_replace( $this->sql, str_repeat( ' ', $to - $from ), $from, $to - $from );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public function table(): string {
		return $this->table;
	}

	/**
	 * The columns an INSERT must list: every column that is not generated, in order.
	 *
	 * @return string[]
	 */
	public function stored_columns(): array {
		// As strings: PHP makes an integer of an array key that is a number ("1"), and the INSERT's list holds the name.
		return array_map(
			'strval',
			array_keys(
				array_filter(
					$this->columns,
					static function ( bool $generated ): bool {
						return ! $generated;
					}
				)
			)
		);
	}

	/**
	 * Every column in order, generated ones included.
	 *
	 * @return string[]
	 */
	public function columns(): array {
		return array_map( 'strval', array_keys( $this->columns ) );
	}

	/**
	 * Primary key columns (empty when the table has none).
	 *
	 * @return string[]
	 */
	public function primary_key(): array {
		return $this->primary;
	}

	/**
	 * Foreign keys: name, columns, referenced table and columns.
	 *
	 * @return array<int, array{name: string, columns: string[], references: string, referenced_columns: string[]}>
	 */
	public function foreign_keys(): array {
		$out = array();
		foreach ( $this->foreign as $key ) {
			$out[] = array(
				'name'               => $key['name'],
				'columns'            => $key['columns'],
				'references'         => $key['references'],
				'referenced_columns' => $key['referenced_columns'],
			);
		}
		return $out;
	}

	/**
	 * Names of the named CHECK constraints.
	 *
	 * @return string[]
	 */
	public function check_names(): array {
		return array_column( $this->checks, 'name' );
	}

	/**
	 * Engine as written, or '' when none is named.
	 *
	 * @return string
	 */
	public function engine(): string {
		return $this->engine;
	}

	/**
	 * The AUTO_INCREMENT table option's value (digits), or '' when there is none.
	 *
	 * @return string
	 */
	public function auto_increment(): string {
		return $this->auto_increment;
	}

	/**
	 * The collations the statement names, in order: each with its name as written and where it stands (AT_TABLE,
	 * AT_EXPRESSION, AT_CHECK, or "column:<name>" for a column's own). The same name may come more than once.
	 *
	 * @return array<int, array{name: string, at: string}>
	 */
	public function collations(): array {
		$out = array();
		foreach ( $this->collations as $found ) {
			$out[] = array(
				'name' => $found['name'],
				'at'   => $found['at'],
			);
		}
		return $out;
	}

	/**
	 * The statement for the temporary table.
	 *
	 * @param string                $temporary  The table's temporary name.
	 * @param string                $final_name  The table's final name.
	 * @param int                   $number     The table's position in the backup (0-based).
	 * @param ConstraintNames       $names      Constraint names.
	 * @param callable              $reference  function( string $table ): string, the name to reference instead of a table named in the backup (TablePlan::reference()).
	 * @param array<string, string> $collations Collation name (as in the backup, any case) => the name to write instead; the others stay.
	 * @return array{sql: string, constraints: array<int, array{kind: string, name: string, intended: string, shortened: bool}>}
	 */
	public function rewrite( string $temporary, string $final_name, int $number, ConstraintNames $names, callable $reference, array $collations = array() ): array {
		$replace     = array( array( $this->table_span, $temporary, true ) );
		$constraints = array();
		foreach ( $this->foreign as $key ) {
			$chosen        = $names->choose( $key['name'], 'ibfk', $this->table, $temporary, $final_name, $number );
			$replace[]     = array( $key['name_span'], $chosen['name'], true );
			$constraints[] = array( 'kind' => 'foreign' ) + $chosen;
			$target        = (string) call_user_func( $reference, $key['references'] );
			if ( $target !== $key['references'] ) {
				$replace[] = array( $key['references_span'], $target, true );
			}
		}
		foreach ( $this->checks as $check ) {
			$chosen        = $names->choose( $check['name'], 'chk', $this->table, $temporary, $final_name, $number );
			$replace[]     = array( $check['name_span'], $chosen['name'], true );
			$constraints[] = array( 'kind' => 'check' ) + $chosen;
		}
		$renamed = array();
		foreach ( $collations as $from => $to ) {
			$renamed[ strtolower( (string) $from ) ] = (string) $to;
		}
		foreach ( $this->collations as $found ) {
			$key = strtolower( $found['name'] );
			if ( isset( $renamed[ $key ] ) && $renamed[ $key ] !== $found['name'] ) {
				$replace[] = array( $found['span'], $renamed[ $key ], false ); // A collation name is written bare, as the server writes it.
			}
		}
		usort(
			$replace,
			static function ( array $a, array $b ): int {
				return $b[0][0] <=> $a[0][0];
			}
		);
		$sql = $this->sql;
		foreach ( $replace as $piece ) {
			$sql = substr_replace( $sql, $piece[2] ? SqlWriter::identifier( $piece[1] ) : $piece[1], $piece[0][0], $piece[0][1] - $piece[0][0] );
		}
		return array(
			'sql'         => $sql,
			'constraints' => $constraints,
		);
	}

	/**
	 * Read one item of the definition.
	 *
	 * @param array<int, array{0: string, 1: int, 2: int, 3: string}> $item Tokens.
	 * @return void
	 * @throws Refused When the item is not one the restore runs.
	 */
	private function item( array $item ): void {
		if ( array() === $item ) {
			throw new Refused( 'CREATE TABLE has an empty item.' );
		}
		$first = $item[0];
		if ( 'id' === $first[0] ) {
			$this->collate_in( $item, 'column:' . $first[3], self::AT_EXPRESSION );
			$this->column( $item );
			return;
		}
		if ( 'word' !== $first[0] ) {
			throw new Refused( 'CREATE TABLE has an item that is neither a column nor a key.' );
		}
		$word = strtoupper( $first[3] );
		if ( 'PRIMARY' === $word ) {
			$this->primary_key_item( $item, 0 );
			return;
		}
		if ( in_array( $word, self::INDEX_WORDS, true ) ) {
			$this->collate_in( $item, self::AT_EXPRESSION, self::AT_EXPRESSION ); // A functional index.
			return;
		}
		if ( 'CHECK' === $word ) {
			$this->collate_in( $item, self::AT_CHECK, self::AT_CHECK );
			return; // Unnamed: the server names it for this table.
		}
		if ( 'FOREIGN' === $word ) {
			throw new Refused( 'CREATE TABLE has a foreign key without a name.' );
		}
		if ( 'CONSTRAINT' !== $word ) {
			throw new Refused( 'CREATE TABLE has an item of a kind the restore does not create (' . $word . ').' );
		}
		$at   = 1;
		$name = null;
		if ( isset( $item[1] ) && 'id' === $item[1][0] ) {
			$name = $item[1];
			$at   = 2;
		}
		$kind = isset( $item[ $at ] ) && 'word' === $item[ $at ][0] ? strtoupper( $item[ $at ][3] ) : '';
		if ( 'FOREIGN' === $kind ) {
			if ( null === $name ) {
				throw new Refused( 'CREATE TABLE has a foreign key without a name.' );
			}
			$this->foreign_key( $item, $at, $name );
			return;
		}
		if ( 'CHECK' === $kind ) {
			$this->collate_in( $item, self::AT_CHECK, self::AT_CHECK );
			if ( null !== $name ) {
				$this->checks[] = array(
					'name'      => $name[3],
					'name_span' => array( $name[1], $name[2] ),
				);
			}
			return;
		}
		if ( 'PRIMARY' === $kind ) {
			$this->primary_key_item( $item, $at );
			return;
		}
		if ( 'UNIQUE' === $kind ) {
			return;
		}
		throw new Refused( 'CREATE TABLE has a constraint of a kind the restore does not create.' );
	}

	/**
	 * Read a column definition.
	 *
	 * @param array<int, array{0: string, 1: int, 2: int, 3: string}> $item Tokens.
	 * @return void
	 * @throws Refused When the column carries a reference or repeats a name.
	 */
	private function column( array $item ): void {
		$name = $item[0][3];
		if ( isset( $this->columns[ $name ] ) ) {
			throw new Refused( 'CREATE TABLE defines a column twice.' );
		}
		$generated = false;
		$depth     = 0;
		foreach ( $item as $i => $token ) {
			if ( 'p' === $token[0] && '(' === $token[3] ) {
				++$depth;
			} elseif ( 'p' === $token[0] && ')' === $token[3] ) {
				--$depth;
			} elseif ( 0 === $depth && 'word' === $token[0] ) {
				$word = strtoupper( $token[3] );
				if ( 'REFERENCES' === $word ) {
					throw new Refused( 'CREATE TABLE has a column with an inline REFERENCES.' );
				}
				if ( 'AS' === $word || 'GENERATED' === $word ) {
					$generated = true;
				}
				if ( 'CONSTRAINT' === $word && isset( $item[ $i + 1 ] ) && 'id' === $item[ $i + 1 ][0] ) {
					$this->checks[] = array(
						'name'      => $item[ $i + 1 ][3],
						'name_span' => array( $item[ $i + 1 ][1], $item[ $i + 1 ][2] ),
					);
				}
			}
		}
		$this->columns[ $name ] = $generated;
	}

	/**
	 * Read PRIMARY KEY (...) from $at.
	 *
	 * @param array<int, array{0: string, 1: int, 2: int, 3: string}> $item Tokens.
	 * @param int                                                     $at   Position of PRIMARY.
	 * @return void
	 * @throws Refused When it is not PRIMARY KEY with a column list, or a second one.
	 */
	private function primary_key_item( array $item, int $at ): void {
		if ( ! isset( $item[ $at + 1 ] ) || ! self::is_word( $item[ $at + 1 ], 'KEY' ) ) {
			throw new Refused( 'CREATE TABLE has PRIMARY without KEY.' );
		}
		if ( array() !== $this->primary ) {
			throw new Refused( 'CREATE TABLE has two primary keys.' );
		}
		$open = $at + 2;
		while ( isset( $item[ $open ] ) && ! ( 'p' === $item[ $open ][0] && '(' === $item[ $open ][3] ) ) {
			++$open; // USING BTREE and the like.
		}
		list( $columns ) = self::name_list( $item, $open );
		if ( array() === $columns ) {
			throw new Refused( 'CREATE TABLE has a primary key without columns.' );
		}
		$this->primary = $columns;
	}

	/**
	 * Read FOREIGN KEY [name] (columns) REFERENCES table (columns) ... from $at.
	 *
	 * @param array<int, array{0: string, 1: int, 2: int, 3: string}> $item Tokens.
	 * @param int                                                     $at   Position of FOREIGN.
	 * @param array{0: string, 1: int, 2: int, 3: string}             $name The constraint's name token.
	 * @return void
	 * @throws Refused When the shape is not that, or the reference names another database.
	 */
	private function foreign_key( array $item, int $at, array $name ): void {
		if ( ! isset( $item[ $at + 1 ] ) || ! self::is_word( $item[ $at + 1 ], 'KEY' ) ) {
			throw new Refused( 'CREATE TABLE has FOREIGN without KEY.' );
		}
		$open = $at + 2;
		if ( isset( $item[ $open ] ) && 'id' === $item[ $open ][0] ) {
			++$open; // The index name.
		}
		list( $columns, $next ) = self::name_list( $item, $open );
		if ( ! isset( $item[ $next ] ) || ! self::is_word( $item[ $next ], 'REFERENCES' ) || ! isset( $item[ $next + 1 ] ) || 'id' !== $item[ $next + 1 ][0] ) {
			throw new Refused( 'CREATE TABLE has a foreign key without REFERENCES and a table.' );
		}
		$target = $item[ $next + 1 ];
		if ( isset( $item[ $next + 2 ] ) && 'p' === $item[ $next + 2 ][0] && '.' === $item[ $next + 2 ][3] ) {
			throw new Refused( 'CREATE TABLE has a foreign key to a table in another database.' );
		}
		list( $referenced ) = self::name_list( $item, $next + 2 );
		if ( array() === $columns || count( $columns ) !== count( $referenced ) ) {
			throw new Refused( 'CREATE TABLE has a foreign key whose column lists do not match.' );
		}
		$this->foreign[] = array(
			'name'               => $name[3],
			'name_span'          => array( $name[1], $name[2] ),
			'columns'            => $columns,
			'references'         => $target[3],
			'references_span'    => array( $target[1], $target[2] ),
			'referenced_columns' => $referenced,
		);
	}

	/**
	 * Read the table options (and partitioning) after the definition.
	 *
	 * @param array<int, array{0: string, 1: int, 2: int, 3: string}> $options Tokens.
	 * @return void
	 * @throws Refused When an option points the table elsewhere or names an engine outside ENGINES.
	 */
	private function options( array $options ): void {
		$this->collate_in( $options, self::AT_TABLE, self::AT_TABLE );
		foreach ( $options as $i => $token ) {
			if ( 'word' !== $token[0] ) {
				continue;
			}
			$word = strtoupper( $token[3] );
			if ( in_array( $word, self::REFUSED_OPTIONS, true ) ) {
				throw new Refused( 'CREATE TABLE has the table option ' . $word . ', which the restore does not run.' );
			}
			if ( 'AUTO_INCREMENT' === $word ) {
				$value = $options[ $i + 1 ] ?? null;
				if ( null !== $value && 'p' === $value[0] && '=' === $value[3] ) {
					$value = $options[ $i + 2 ] ?? null;
				}
				if ( null === $value || 'word' !== $value[0] || 1 !== preg_match( '/\A[0-9]{1,20}\z/', $value[3] ) ) {
					throw new Refused( 'CREATE TABLE has an AUTO_INCREMENT option without a number.' );
				}
				$this->auto_increment = $value[3];
				continue;
			}
			if ( 'ENGINE' !== $word && 'TYPE' !== $word ) {
				continue;
			}
			$value = $options[ $i + 1 ] ?? null;
			if ( null !== $value && 'p' === $value[0] && '=' === $value[3] ) {
				$value = $options[ $i + 2 ] ?? null;
			}
			if ( null !== $value && 'word' === $value[0] && self::ARCHIVE_ENGINE === strtolower( $value[3] ) ) {
				throw new Refused( 'The table uses the ARCHIVE engine: its rows cannot be removed, so the restore could not import it again after an interrupted run and would work or fail by chance. Leave the table out of the restore.' );
			}
			if ( null === $value || 'word' !== $value[0] || ! in_array( strtolower( $value[3] ), self::ENGINES, true ) ) {
				throw new Refused( 'CREATE TABLE names an engine the restore does not create tables with' . ( null !== $value ? ' (' . $value[3] . ')' : '' ) . '.' );
			}
			if ( '' === $this->engine ) {
				$this->engine = $value[3];
			}
		}
	}

	/**
	 * Note every collation named after a COLLATE among $tokens (a word, not a string: COMMENT 'COLLATE x' is text).
	 * The name follows, after an "=" when there is one, as a word, a quoted identifier or a string; its byte range is
	 * kept for rewrite(). Where it stands is $at_top outside any parenthesis and $at_nested inside one (a column's
	 * COLLATE attribute against the expression of its DEFAULT or of a generated column).
	 *
	 * @param array<int, array{0: string, 1: int, 2: int, 3: string}> $tokens    Tokens of one item, or the table options.
	 * @param string                                                  $at_top    Where a collation at depth 0 stands.
	 * @param string                                                  $at_nested Where a collation inside parentheses stands.
	 * @return void
	 * @throws Refused When COLLATE is not followed by a name.
	 */
	private function collate_in( array $tokens, string $at_top, string $at_nested ): void {
		$depth = 0;
		$count = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( 'p' === $token[0] && '(' === $token[3] ) {
				++$depth;
				continue;
			}
			if ( 'p' === $token[0] && ')' === $token[3] ) {
				--$depth;
				continue;
			}
			if ( 'word' !== $token[0] || 'COLLATE' !== strtoupper( $token[3] ) ) {
				continue;
			}
			$j = $i + 1;
			if ( isset( $tokens[ $j ] ) && 'p' === $tokens[ $j ][0] && '=' === $tokens[ $j ][3] ) {
				++$j;
			}
			$name = $tokens[ $j ] ?? null;
			if ( null === $name || ! in_array( $name[0], array( 'word', 'id', 'str' ), true ) ) {
				throw new Refused( 'CREATE TABLE has COLLATE without a collation name.' );
			}
			$text = $name[3];
			if ( 'str' === $name[0] ) {
				$quote = $text[0];
				$text  = str_replace( $quote . $quote, $quote, substr( $text, 1, -1 ) );
			}
			$this->collations[] = array(
				'name' => $text,
				'at'   => $depth > 0 ? $at_nested : $at_top,
				'span' => array( $name[1], $name[2] ),
			);
			$i                  = $j;
		}
	}

	/**
	 * Read "(`a`, `b`(10), ...)" starting at $open: the names, and the position after the closing parenthesis.
	 *
	 * @param array<int, array{0: string, 1: int, 2: int, 3: string}> $item Tokens.
	 * @param int                                                     $open Position of "(".
	 * @return array{0: string[], 1: int}
	 * @throws Refused When there is no list there.
	 */
	private static function name_list( array $item, int $open ): array {
		if ( ! isset( $item[ $open ] ) || 'p' !== $item[ $open ][0] || '(' !== $item[ $open ][3] ) {
			throw new Refused( 'CREATE TABLE has a key without a column list.' );
		}
		$names = array();
		$depth = 0;
		for ( $i = $open, $count = count( $item ); $i < $count; $i++ ) {
			$token = $item[ $i ];
			if ( 'p' === $token[0] && '(' === $token[3] ) {
				++$depth;
			} elseif ( 'p' === $token[0] && ')' === $token[3] ) {
				--$depth;
				if ( 0 === $depth ) {
					return array( $names, $i + 1 );
				}
			} elseif ( 1 === $depth && 'id' === $token[0] ) {
				$names[] = $token[3];
			}
		}
		throw new Refused( 'CREATE TABLE has a column list that is not closed.' );
	}

	/**
	 * Whether a token is this word (any case).
	 *
	 * @param array{0: string, 1: int, 2: int, 3: string} $token Token.
	 * @param string                                      $word  Uppercase word.
	 * @return bool
	 */
	private static function is_word( array $token, string $word ): bool {
		return 'word' === $token[0] && strtoupper( $token[3] ) === $word;
	}
}
