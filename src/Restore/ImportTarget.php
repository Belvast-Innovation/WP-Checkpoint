<?php
/**
 * One table of a restore: its names and what its chunks must contain.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * What ChunkReader needs to judge and rewrite the statements of one table:
 * the table's name in the backup (every statement must be about it), its
 * temporary and final names and position (for the table name and the
 * constraint names), the name a foreign key references instead of each
 * table named in the backup (TablePlan::reference()), and, once the
 * table's CREATE TABLE has been read, the columns every INSERT must list;
 * and the collations to write under another name, when this server does
 * not know those of the backup (the restore's collation check); and which
 * server the statements are for.
 */
final class ImportTarget {

	/**
	 * Name in the backup.
	 *
	 * @var string
	 */
	public $table;

	/**
	 * Temporary name.
	 *
	 * @var string
	 */
	public $temporary;

	/**
	 * Final name.
	 *
	 * @var string
	 */
	public $final_name;

	/**
	 * Position in the backup (0-based).
	 *
	 * @var int
	 */
	public $number;

	/**
	 * Constraint names.
	 *
	 * @var ConstraintNames
	 */
	public $names;

	/**
	 * What a foreign key references instead of a table named in the backup: function( string $table ): string.
	 *
	 * @var callable
	 */
	public $reference;

	/**
	 * Columns every INSERT must list, in order; null while unknown (the reader then accepts any list and reports it).
	 *
	 * @var string[]|null
	 */
	public $columns;

	/**
	 * Collation name in the backup => the name CREATE TABLE is written with instead; empty when every one stays.
	 *
	 * @var array<string, string>
	 */
	public $collations;

	/**
	 * The database server the statements are for (CreateTable resolves versioned comments by it); null when not
	 * known, and a CREATE TABLE with a versioned comment is then refused.
	 *
	 * @var ServerKind|null
	 */
	public $server;

	/**
	 * Constructor.
	 *
	 * @param string                $table      Name in the backup.
	 * @param string                $temporary  Temporary name.
	 * @param string                $final_name Final name.
	 * @param int                   $number     Position in the backup.
	 * @param ConstraintNames       $names      Constraint names.
	 * @param callable              $reference  What a foreign key references instead of a table named in the backup.
	 * @param string[]|null         $columns    Columns every INSERT must list.
	 * @param array<string, string> $collations Collation name in the backup => the name to write instead.
	 * @param ServerKind|null       $server     The database server the statements are for.
	 */
	public function __construct( string $table, string $temporary, string $final_name, int $number, ConstraintNames $names, callable $reference, $columns = null, array $collations = array(), $server = null ) {
		$this->server     = $server;
		$this->table      = $table;
		$this->temporary  = $temporary;
		$this->final_name = $final_name;
		$this->number     = $number;
		$this->names      = $names;
		$this->reference  = $reference;
		$this->columns    = $columns;
		$this->collations = $collations;
	}
}
