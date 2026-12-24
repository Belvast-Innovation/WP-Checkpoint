<?php
/**
 * The archive manifest (manifest.json), validated by hand.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Archive;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- ManifestError messages carry field paths, never HTML. There is no caller yet; the tasks that show them to a user are responsible for routing them through JobPresenter::clean() and esc_html().

/**
 * Reads and writes manifest.json of format version 1.
 *
 * The from_json() method validates by hand, field by field, and fails closed: no
 * JSON Schema library at runtime (the distribution has no dependencies and
 * an uploaded archive is untrusted input). The checks a schema cannot
 * express are here too: relative paths without traversal, the chunk list
 * rule (present exactly when the content is larger than chunk_bytes, with
 * the right number of entries), the size limits, and required_features
 * (an unknown value rejects the whole manifest; every other unknown key is
 * ignored for forward compatibility within a format version). The schema
 * file schema/manifest-v1.json is the specification text and the test
 * fixtures keep both in agreement.
 *
 * The manifest holds one summary line per table; the per-chunk records
 * live in the database.index.jsonl sidecar (described by an entry with its
 * own hash), so the document grows with the number of tables only and a
 * 4 MB limit is enough for any site while json_decode() stays within the
 * memory of a shared host. The document is decoded once, as objects, so a
 * JSON object and a JSON array stay distinguishable.
 *
 * A valid manifest proves nothing about the archive beyond its own
 * structure: checksums detect corruption, not tampering, and every path,
 * size and table name in it stays untrusted input when the archive is
 * unpacked.
 */
final class Manifest {

	const FORMAT               = 'wpcheckpoint-archive';
	const VERSIONS             = array( 1 );
	const KINDS                = array( 'backup', 'checkpoint' );
	const TRIGGERS             = array( 'manual', 'scheduled', 'pre_update', 'pre_replace', 'pre_rollback', 'pre_restore' );
	const ALGORITHM            = 'sha256';
	const DEFAULT_CHUNK        = Limits::CONTENT_CHUNK_BYTES;
	const DEFAULT_VOLUME_CHUNK = 268435456;
	const MAX_VOLUME_CHUNK     = PHP_INT_SIZE >= 8 ? 4294967296 : PHP_INT_MAX; // As MAX_BYTES: the literal would be a float on 32-bit PHP.
	const MIN_CHUNK            = 1048576;
	const MAX_CHUNK            = 1073741824;
	const MAX_JSON_BYTES       = 4194304;
	const MAX_DEPTH            = 32;
	/**
	 * The most objects, lists and commas (outside strings) a manifest's text may hold, whatever they are: above what
	 * the limits of the lists below add up to (MAX_TABLES and MAX_VOLUMES objects; a list of chunks for each volume;
	 * the members of those, the hashes MAX_JSON_BYTES has room for, MAX_EXCLUSIONS and the smaller lists), and few
	 * enough that decoding a text at all three stays within a step's memory (tested).
	 */
	const MAX_JSON_OBJECTS = 16384;
	const MAX_JSON_LISTS   = 4096;
	const MAX_JSON_VALUES  = 131071;
	const MAX_STRING       = 4096;
	/**
	 * Largest count or byte size accepted: 2^53 - 1 (exact in JSON) on 64-bit
	 * PHP, PHP_INT_MAX on 32-bit PHP where that literal would be a float.
	 */
	const MAX_BYTES          = PHP_INT_SIZE >= 8 ? 9007199254740991 : PHP_INT_MAX;
	const MAX_TABLES         = 10000;
	const MAX_TABLE_CHUNKS   = 100000;
	const DATABASE_INDEX     = 'database.index.jsonl';
	const FILES_INDEX        = 'files.index.jsonl';
	const MAX_VOLUMES        = 2000; // 2 TB of 1 GiB volumes; keeps a maximal manifest under MAX_JSON_BYTES (tested).
	const MAX_VOLUME_CHUNKS  = 65536;
	const MAX_WARNINGS       = 1000;
	const MAX_UNREAD_PATHS   = 1000; // Of each of ENTRY_LISTS.
	const MAX_UNREAD_BYTES   = 262144; // The paths of each of ENTRY_LISTS together: all three at their most, with the other lists at their realistic most, under MAX_JSON_BYTES (tested).
	const MAX_EXCLUSIONS     = 10000;
	const MAX_CONTENT_GROUPS = 100;
	const MAX_FEATURES       = 100;
	const MAX_TABLE_NAME     = 64;

	/**
	 * What a backup knows of a content group it names (files.groups.<group>.state): its directory was read (the
	 * count is what it held); it was not there; it was not read. The writer's names are Files\ScanRoots's.
	 */
	const GROUP_LISTED       = 'listed';
	const GROUP_ABSENT       = 'absent';
	const GROUP_UNREAD       = 'unread';
	const GROUP_NOT_ARCHIVED = 'not-archived';
	/**
	 * The states this version knows. A manifest may name another (a later version's): it is read as "whether the
	 * group was empty is not known", never refused, so that a state added later does not make an archive unreadable.
	 */
	const GROUP_STATES = array( self::GROUP_LISTED, self::GROUP_ABSENT, self::GROUP_UNREAD, self::GROUP_NOT_ARCHIVED );

	/**
	 * The lists of entries a content group holds that are not in the archive, each {count, paths, more} with the
	 * same limits: entries that could not be read (files.unread), entries left out for another reason
	 * (files.left_out), and entries of a kind the format does not hold (files.not_held: links, FIFOs, sockets).
	 * Which of them make a backup incomplete is Completeness's.
	 */
	const ENTRY_LISTS = array( 'unread', 'left_out', 'not_held' );

	/**
	 * The files.layout of an archive whose file paths are canonical: a named group's files under "wp-content/<group>",
	 * the rest of the content directory under "wp-content", whatever the directories were called on the site.
	 */
	const LAYOUT_CANONICAL = 'canonical';

	const INTEGER                        = 'integer';
	const INTEGER_TOO_LARGE_FOR_PLATFORM = 'too_large_for_platform';
	const NOT_AN_INTEGER                 = 'not_an_integer';

	/**
	 * Validated data in canonical key order.
	 *
	 * @var array<string, mixed>
	 */
	private $data;

	/**
	 * Use from_json() or from_object().
	 *
	 * @param array<string, mixed> $data Validated data.
	 */
	private function __construct( array $data ) {
		$this->data = $data;
	}

	/**
	 * Optional features this plugin version understands. A manifest whose
	 * required_features names anything else is rejected as a whole. Empty in
	 * format version 1; every entry added here needs a reader that honours it.
	 *
	 * @return string[]
	 */
	public static function known_features(): array {
		return array();
	}

	/**
	 * Whether a table summary describes a table with no chunks (an empty
	 * table): zero chunks, zero bytes and the list hash of nothing. The
	 * verifier skips such tables in the index and the writer's audit
	 * expects no lines for them; both use this one definition.
	 *
	 * @param array<string, mixed> $table Table summary ({name, rows, bytes, chunks, sha256}).
	 * @return bool
	 */
	public static function is_empty_table( array $table ): bool {
		return 0 === (int) ( $table['chunks'] ?? -1 ) && 0 === (int) ( $table['bytes'] ?? -1 ) && hash_equals( hash( 'sha256', '' ), (string) ( $table['sha256'] ?? '' ) );
	}

	/**
	 * Parse and validate a manifest document.
	 *
	 * @param string $json JSON text.
	 * @return Manifest
	 * @throws ManifestError When the document is not an acceptable manifest.
	 */
	public static function from_json( string $json ): Manifest {
		if ( strlen( $json ) > self::MAX_JSON_BYTES ) {
			throw new ManifestError( '', 'The manifest is larger than the maximum of 4 MB.' );
		}
		// What json_decode() builds is many times the text (an object of one member in 8 bytes of text is some
		// hundreds of bytes of memory), so its parts are counted before it builds them: with the strings taken out,
		// each "{" is an object, each "[" a list, and the values are at most one more than the commas. A text that
		// is not JSON is counted the same way up to where a decoder would stop.
		if ( ! self::within_parts( $json ) ) {
			throw new ManifestError( '', 'The manifest holds more objects, lists or values than any manifest this plugin writes.' );
		}
		// Decoded once, as objects: a JSON object is a stdClass and a JSON array a PHP array, so
		// the two stay distinguishable and no second tree is built.
		$object = json_decode( $json, false, self::MAX_DEPTH );
		if ( ! $object instanceof \stdClass || JSON_ERROR_NONE !== json_last_error() ) {
			throw new ManifestError( '', 'The manifest is not a JSON object.' );
		}
		return self::from_object( $object );
	}

	/**
	 * Whether a text holds no more objects, lists and commas outside its strings than MAX_JSON_OBJECTS,
	 * MAX_JSON_LISTS and MAX_JSON_VALUES. Read once from the start, each byte looked at once (no pattern: one that
	 * skips strings takes the square of the length for a text of quotes that are never closed), and no further than
	 * the first count that is exceeded. A string that is not closed takes the rest of the text, as it does for a
	 * decoder, which stops there.
	 *
	 * @param string $json Text.
	 * @return bool
	 */
	private static function within_parts( string $json ): bool {
		$length = strlen( $json );
		$left   = array(
			'{' => self::MAX_JSON_OBJECTS,
			'[' => self::MAX_JSON_LISTS,
			',' => self::MAX_JSON_VALUES,
		);
		$at     = 0;
		while ( true ) {
			$at += strcspn( $json, '"{[,', $at );
			if ( $at >= $length ) {
				return true;
			}
			$byte = $json[ $at ];
			++$at;
			if ( '"' !== $byte ) {
				if ( --$left[ $byte ] < 0 ) {
					return false;
				}
				continue;
			}
			// To the quote that closes the string: a backslash takes the byte after it with it.
			while ( true ) {
				$at += strcspn( $json, '"\\', $at );
				if ( $at >= $length ) {
					return true;
				}
				if ( '"' === $json[ $at ] ) {
					++$at;
					break;
				}
				$at += 2;
				if ( $at >= $length ) {
					return true;
				}
			}
		}
	}

	/**
	 * Validate a decoded document.
	 *
	 * @param \stdClass $document Decoded JSON object (nested objects are stdClass, arrays are PHP arrays).
	 * @return Manifest
	 * @throws ManifestError When the data is not an acceptable manifest.
	 */
	public static function from_object( \stdClass $document ): Manifest {
		$data  = (array) $document;
		$out   = array();
		$paths = array();

		$out['format'] = self::string_field( $data, 'format', '' );
		if ( self::FORMAT !== $out['format'] ) {
			throw new ManifestError( 'format', 'Unknown format.' );
		}
		$out['format_version'] = self::int_field( $data, 'format_version', '', 0, PHP_INT_MAX );
		if ( ! in_array( $out['format_version'], self::VERSIONS, true ) ) {
			throw new ManifestError( 'format_version', sprintf( 'Unsupported format version %d.', $out['format_version'] ) );
		}

		$features = self::string_list( $data, 'required_features', '', self::MAX_FEATURES );
		foreach ( $features as $i => $feature ) {
			if ( 1 !== preg_match( '/\A[a-z0-9_.-]{1,64}\z/', $feature ) ) {
				throw new ManifestError( "required_features[{$i}]", 'Invalid feature name.' );
			}
			if ( ! in_array( $feature, self::known_features(), true ) ) {
				throw new ManifestError( "required_features[{$i}]", sprintf( 'This plugin version does not understand the required feature "%s".', $feature ) );
			}
		}
		$out['required_features'] = array_values( $features );

		$out['kind']       = self::enum_field( $data, 'kind', '', self::KINDS );
		$out['trigger']    = self::enum_field( $data, 'trigger', '', self::TRIGGERS );
		$out['created_at'] = self::timestamp_field( $data, 'created_at', '' );

		$generator        = self::object_field( $data, 'generator', '' );
		$out['generator'] = array(
			'name'    => self::string_field( $generator, 'name', 'generator' ),
			'version' => self::string_field( $generator, 'version', 'generator' ),
		);

		$site        = self::object_field( $data, 'site', '' );
		$out['site'] = array();
		foreach ( array( 'home_url', 'site_url', 'abspath', 'content_dir', 'table_prefix', 'wp_version', 'php_version', 'db_server', 'locale', 'charset', 'collate' ) as $key ) {
			$out['site'][ $key ] = self::string_field( $site, $key, 'site' );
		}
		$out['site']['multisite'] = self::bool_field( $site, 'multisite', 'site' );

		$contents          = self::object_field( $data, 'contents', '' );
		$out['contents']   = array(
			'database' => self::bool_field( $contents, 'database', 'contents' ),
			'files'    => self::string_list( $contents, 'files', 'contents', self::MAX_CONTENT_GROUPS ),
		);
		$out['exclusions'] = self::string_list( $data, 'exclusions', '', self::MAX_EXCLUSIONS );

		$hashing = self::object_field( $data, 'hashing', '' );
		if ( self::ALGORITHM !== self::string_field( $hashing, 'algorithm', 'hashing' ) ) {
			throw new ManifestError( 'hashing.algorithm', 'Unsupported hash algorithm.' );
		}
		$chunk_bytes = self::int_field( $hashing, 'chunk_bytes', 'hashing', self::MIN_CHUNK, self::MAX_CHUNK );
		// Volumes are hashed in coarser chunks: the manifest must not grow with the data (a 1 TB site
		// has 1000 volumes), and a damaged volume is re-transferred whole, so fine location is useless.
		$volume_chunk_bytes = self::int_field( $hashing, 'volume_chunk_bytes', 'hashing', $chunk_bytes, self::MAX_VOLUME_CHUNK );
		if ( 0 !== $volume_chunk_bytes % $chunk_bytes ) {
			throw new ManifestError( 'hashing.volume_chunk_bytes', 'Must be a multiple of chunk_bytes.' );
		}
		$out['hashing'] = array(
			'algorithm'          => self::ALGORITHM,
			'chunk_bytes'        => $chunk_bytes,
			'volume_chunk_bytes' => $volume_chunk_bytes,
		);

		$database        = self::object_field( $data, 'database', '' );
		$out['database'] = array(
			'index'    => self::content_entry( self::object_field( $database, 'index', 'database' ), 'database.index', $chunk_bytes, $paths, self::DATABASE_INDEX ),
			'tables'   => array(),
			'exported' => null,
		);
		// The export is not a snapshot: batches run while the site keeps writing. The period says how long.
		if ( array_key_exists( 'exported', $database ) && null !== $database['exported'] ) {
			$exported                    = self::object_field( $database, 'exported', 'database' );
			$out['database']['exported'] = array(
				'started_at'  => self::timestamp_field( $exported, 'started_at', 'database.exported' ),
				'finished_at' => self::timestamp_field( $exported, 'finished_at', 'database.exported' ),
			);
		}
		$seen_tables = array();
		foreach ( self::list_field( $database, 'tables', 'database', self::MAX_TABLES ) as $i => $table ) {
			$field = "database.tables[{$i}]";
			$table = self::object_item( $table, $field );
			$name  = self::string_field( $table, 'name', $field, self::MAX_TABLE_NAME );
			if ( '' === $name || 1 === preg_match( '/[\x00-\x1F\x7F]/', $name ) ) {
				throw new ManifestError( "{$field}.name", 'Invalid table name.' );
			}
			if ( isset( $seen_tables[ $name ] ) ) {
				throw new ManifestError( "{$field}.name", 'Duplicate table.' );
			}
			$seen_tables[ $name ]        = true;
			$out['database']['tables'][] = array(
				'name'   => $name,
				'rows'   => self::int_field( $table, 'rows', $field, 0, self::MAX_BYTES ),
				'bytes'  => self::int_field( $table, 'bytes', $field, 0, self::MAX_BYTES ),
				'chunks' => self::int_field( $table, 'chunks', $field, 0, self::MAX_TABLE_CHUNKS ),
				'sha256' => self::hash_field( $table, 'sha256', $field ),
			);
		}

		$files        = self::object_field( $data, 'files', '' );
		$out['files'] = array(
			'count' => self::int_field( $files, 'count', 'files', 0, self::MAX_BYTES ),
			'bytes' => self::int_field( $files, 'bytes', 'files', 0, self::MAX_BYTES ),
		);
		if ( array_key_exists( 'layout', $files ) ) {
			// Absent: an archive written before the paths were canonical. Present, it is the one layout there is.
			$out['files']['layout'] = self::enum_field( $files, 'layout', 'files', array( self::LAYOUT_CANONICAL ) );
		}
		if ( array_key_exists( 'groups', $files ) && self::groups_have_states( $files['groups'] ) ) {
			// The counts of no group (a backup without files) say nothing and are not kept: written out again they
			// would be an empty list, which is not the object this reads.
			$counts = self::group_counts( self::object_field( $files, 'groups', 'files' ), $out['contents']['files'], $out['files']['count'] );
			if ( array() !== $counts ) {
				$out['files']['groups'] = $counts;
			}
		}
		$out['files']['index'] = self::content_entry( self::object_field( $files, 'index', 'files' ), 'files.index', $chunk_bytes, $paths, self::FILES_INDEX );
		foreach ( self::ENTRY_LISTS as $list ) {
			if ( array_key_exists( $list, $files ) ) {
				// Absent: an archive written before it was (files.unread absent: whether that one is complete is not known).
				$out['files'][ $list ] = self::entry_list_field( self::object_field( $files, $list, 'files' ), 'files.' . $list );
			}
		}

		$out['volumes'] = array();
		foreach ( self::list_field( $data, 'volumes', '', self::MAX_VOLUMES ) as $i => $volume ) {
			$field = "volumes[{$i}]";
			$entry = self::content_entry( self::object_item( $volume, $field ), $field, $volume_chunk_bytes, $paths );
			if ( false !== strpos( $entry['path'], '/' ) ) {
				throw new ManifestError( "{$field}.path", 'A volume path is a file name without directories.' );
			}
			if ( 1 !== preg_match( '/\.wpcheckpoint\.(zip|tar)\z/', $entry['path'] ) ) {
				throw new ManifestError( "{$field}.path", 'A volume is named *.wpcheckpoint.zip or *.wpcheckpoint.tar.' );
			}
			$out['volumes'][] = $entry;
		}

		// The copy inside the last volume cannot describe that volume: readers never derive a full pass from it.
		$out['embedded'] = false;
		if ( array_key_exists( 'embedded', $data ) ) {
			$out['embedded'] = self::bool_field( $data, 'embedded', '' );
		}

		if ( array_key_exists( 'encryption', $data ) && null !== $data['encryption'] ) {
			throw new ManifestError( 'encryption', 'Encryption is not supported by this format version.' );
		}
		$out['encryption'] = null;
		$out['warnings']   = self::string_list( $data, 'warnings', '', self::MAX_WARNINGS );

		return new self( $out );
	}

	/**
	 * Canonical JSON: fixed key order, compact (no indentation), slashes and
	 * unicode unescaped, one trailing newline. Compact on purpose: the largest
	 * legal manifest is about 3.1 MB this way and 4.5 MB with four-space
	 * indentation, which readers must refuse (MAX_JSON_BYTES). Use jq to
	 * read one by eye.
	 *
	 * @return string
	 */
	public function to_json(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure PHP class, also used where WordPress is not loaded.
		$json = json_encode( $this->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $json ) ? $json . "\n" : '';
	}

	/**
	 * Validated data.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * Format version.
	 *
	 * @return int
	 */
	public function format_version(): int {
		return (int) $this->data['format_version'];
	}

	/**
	 * Whether this is the copy embedded in the last volume (its volume list
	 * leaves out the volume holding it; a verifier never reports a full pass
	 * from it).
	 *
	 * @return bool
	 */
	public function embedded(): bool {
		return (bool) $this->data['embedded'];
	}

	/**
	 * Hash chunk size.
	 *
	 * @return int
	 */
	public function chunk_bytes(): int {
		return (int) $this->data['hashing']['chunk_bytes'];
	}

	/**
	 * Hash chunk size of volumes (a multiple of chunk_bytes).
	 *
	 * @return int
	 */
	public function volume_chunk_bytes(): int {
		return (int) $this->data['hashing']['volume_chunk_bytes'];
	}

	/**
	 * Kind.
	 *
	 * @return string
	 */
	public function kind(): string {
		return (string) $this->data['kind'];
	}

	/**
	 * Trigger.
	 *
	 * @return string
	 */
	public function trigger(): string {
		return (string) $this->data['trigger'];
	}

	/**
	 * Table summaries (the per-chunk records are in the database index sidecar).
	 *
	 * @return array<int, array{name: string, rows: int, bytes: int, chunks: int, sha256: string}>
	 */
	public function tables(): array {
		return $this->data['database']['tables'];
	}

	/**
	 * Volumes.
	 *
	 * @return array<int, array{path: string, bytes: int, chunks?: string[], sha256: string}>
	 */
	public function volumes(): array {
		return $this->data['volumes'];
	}

	/**
	 * The database index sidecar entry.
	 *
	 * @return array{path: string, bytes: int, chunks?: string[], sha256: string}
	 */
	public function database_index(): array {
		return $this->data['database']['index'];
	}

	/**
	 * The files index sidecar entry.
	 *
	 * @return array{path: string, bytes: int, chunks?: string[], sha256: string}
	 */
	public function files_index(): array {
		return $this->data['files']['index'];
	}

	/**
	 * When the database export ran, or null when the manifest does not say.
	 *
	 * @return array{started_at: string, finished_at: string}|null
	 */
	public function database_exported() {
		return $this->data['database']['exported'];
	}

	/**
	 * A required ISO 8601 timestamp.
	 *
	 * @param array<string, mixed> $data   Object.
	 * @param string               $key    Key.
	 * @param string               $prefix Parent path.
	 * @return string
	 * @throws ManifestError When missing or not a timestamp.
	 */
	private static function timestamp_field( array $data, string $key, string $prefix ): string {
		$value = self::string_field( $data, $key, $prefix );
		if ( 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $value ) ) {
			throw new ManifestError( self::path( $prefix, $key ), 'Not an ISO 8601 timestamp.' );
		}
		return $value;
	}

	/**
	 * The count of each content group's files (files.groups): present, it names exactly the groups of
	 * contents.files, each with a count, and the counts add up to files.count. Anything else rejects the manifest:
	 * a count that says something else than the archive holds is found by the restore, which counts the files it
	 * puts into each group; one that is not a count is not read as "no count".
	 *
	 * @param array<string, mixed> $groups The decoded object.
	 * @param string[]             $names  contents.files.
	 * @param int                  $total  files.count.
	 * @return array<string, array{count: int, state: string, source?: string}> In the order of contents.files.
	 * @throws ManifestError When the object is not as described.
	 */
	private static function group_counts( array $groups, array $names, int $total ): array {
		foreach ( array_keys( $groups ) as $key ) {
			// A group's name as this format has them: nothing a JSON object's key turns into in PHP (a number), and not empty.
			if ( 1 !== preg_match( '/\A[a-z][a-z0-9-]{0,63}\z/', (string) $key ) || ! in_array( (string) $key, $names, true ) ) {
				throw new ManifestError( 'files.groups', 'Names a content group that contents.files does not.' );
			}
		}
		$out = array();
		$sum = 0;
		foreach ( $names as $name ) {
			if ( isset( $out[ $name ] ) ) {
				throw new ManifestError( 'contents.files', 'Names a content group twice.' );
			}
			if ( ! array_key_exists( $name, $groups ) ) {
				throw new ManifestError( 'files.groups', sprintf( 'Has no count for the "%s" content group.', $name ) );
			}
			$field = self::path( 'files.groups', $name );
			if ( ! $groups[ $name ] instanceof \stdClass ) {
				throw new ManifestError( $field, 'Not an object.' );
			}
			$group = get_object_vars( $groups[ $name ] );
			$count = self::int_field( $group, 'count', $field, 0, self::MAX_BYTES );
			// What the backup knows of the group. A state this version does not know is kept as it is (see
			// GROUP_STATES); of the ones it knows only "listed" says what the group held, so only that has files.
			$state = self::string_field( $group, 'state', $field );
			if ( 1 !== preg_match( '/\A[a-z][a-z0-9-]{0,31}\z/', $state ) ) {
				throw new ManifestError( self::path( $field, 'state' ), 'Not the name of a state.' );
			}
			if ( $count > 0 && self::GROUP_LISTED !== $state && in_array( $state, self::GROUP_STATES, true ) ) {
				throw new ManifestError( self::path( $field, 'count' ), 'A content group whose directory was not read has no files.' );
			}
			$out[ $name ] = array(
				'count' => $count,
				'state' => $state,
			);
			if ( array_key_exists( 'reason', $group ) ) {
				// Why a group was not read (Completeness's codes). A code this version does not know is kept as it is,
				// like a state; only a group not read has one (of the states this version knows).
				$reason = self::string_field( $group, 'reason', $field );
				if ( 1 !== preg_match( '/\A[a-z][a-z0-9-]{0,31}\z/', $reason ) ) {
					throw new ManifestError( self::path( $field, 'reason' ), 'Not the name of a reason.' );
				}
				if ( self::GROUP_UNREAD !== $state && in_array( $state, self::GROUP_STATES, true ) ) {
					throw new ManifestError( self::path( $field, 'reason' ), 'Only a content group whose directory was not read has a reason.' );
				}
				$out[ $name ]['reason'] = $reason;
			}
			if ( array_key_exists( 'source', $group ) ) {
				// Where the group's directory was on the site the backup was made on: for people to read, never
				// used to place a file. Untrusted all the same: a canonical absolute path or the manifest is refused.
				$source = self::string_field( $group, 'source', $field );
				if ( ! self::is_canonical_dir( $source ) ) {
					throw new ManifestError( self::path( $field, 'source' ), 'Not a canonical absolute path.' );
				}
				$out[ $name ]['source'] = $source;
			}
			$sum += $count;
		}
		if ( $sum !== $total ) {
			throw new ManifestError( 'files.groups', 'The counts of the content groups do not add up to files.count.' );
		}
		return $out;
	}

	/**
	 * Whether a string is a canonical absolute directory path as this format writes them: from the root ("/…", or a
	 * drive "C:/…"), forward slashes only, no empty, "." or ".." segment, no control character, no trailing slash.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function is_canonical_dir( string $path ): bool {
		if ( strlen( $path ) > self::MAX_STRING || false !== strpos( $path, '\\' ) || 1 === preg_match( '/[\x00-\x1f\x7f]/', $path ) ) {
			return false;
		}
		if ( 1 !== preg_match( '#\A(?:[A-Za-z]:)?/#', $path, $root ) ) {
			return false;
		}
		$rest = substr( $path, strlen( $root[0] ) );
		if ( '' === $rest ) {
			return true; // The root itself.
		}
		foreach ( explode( '/', $rest ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether files.groups is one this version reads: not one whose groups all lack "state" (written before the
	 * state was, by a version that was never released: read as an archive without the counts, since a count of
	 * none does not say there whether the group was empty or not read). One in which some groups have it and
	 * some do not is read, and refused for the ones that do not.
	 *
	 * @param mixed $groups The decoded files.groups.
	 * @return bool
	 */
	private static function groups_have_states( $groups ): bool {
		if ( ! $groups instanceof \stdClass ) {
			return true; // Not an object: refused where it is read.
		}
		$any = false;
		foreach ( get_object_vars( $groups ) as $group ) {
			if ( ! $group instanceof \stdClass ) {
				return true;
			}
			$any = true;
			if ( property_exists( $group, 'state' ) ) {
				return true;
			}
		}
		return ! $any;
	}

	/**
	 * What the manifest knows of each content group (one of GROUP_STATES, or a state this version does not know),
	 * or null when it declares no counts.
	 *
	 * @return array<string, string>|null
	 */
	public function group_states_declared() {
		if ( ! isset( $this->data['files']['groups'] ) ) {
			return null;
		}
		$out = array();
		foreach ( $this->data['files']['groups'] as $name => $group ) {
			$out[ (string) $name ] = (string) $group['state'];
		}
		return $out;
	}

	/**
	 * Whether the archive's file paths are canonical (files.layout): each named group's files under
	 * "wp-content/<group>", whatever its directory was called on the site the backup was made on. False for an
	 * archive written before they were.
	 *
	 * @return bool
	 */
	public function canonical_layout(): bool {
		return isset( $this->data['files']['layout'] ) && self::LAYOUT_CANONICAL === $this->data['files']['layout'];
	}

	/**
	 * Where each content group's directory was on the site the backup was made on, for the groups the manifest
	 * says it of. For people to read: nothing is placed by it, and nothing in the plugin shows it yet (a site path:
	 * whatever comes to show it masks it).
	 *
	 * @return array<string, string>
	 */
	public function group_sources_declared(): array {
		$out = array();
		foreach ( isset( $this->data['files']['groups'] ) ? $this->data['files']['groups'] : array() as $name => $group ) {
			if ( isset( $group['source'] ) ) {
				$out[ (string) $name ] = (string) $group['source'];
			}
		}
		return $out;
	}

	/**
	 * The count of each content group's files as the manifest declares it, or null when it declares none (an
	 * archive written before the counts were).
	 *
	 * @return array<string, int>|null
	 */
	public function group_counts_declared() {
		if ( ! isset( $this->data['files']['groups'] ) ) {
			return null;
		}
		$out = array();
		foreach ( $this->data['files']['groups'] as $name => $group ) {
			$out[ (string) $name ] = (int) $group['count'];
		}
		return $out;
	}

	/**
	 * The entries the export could not read, which are not in the archive (files.unread): how many, the first of
	 * their paths, and how many are not listed. Null for an archive written before it was recorded: whether that one
	 * is complete is not known.
	 *
	 * @return array{count: int, paths: string[], more: int}|null
	 */
	public function unread() {
		return isset( $this->data['files']['unread'] ) ? $this->data['files']['unread'] : null;
	}

	/**
	 * The entries a content group holds that could be read and are not in the archive for another reason
	 * (files.left_out), as unread(); null when the manifest does not say.
	 *
	 * @return array{count: int, paths: string[], more: int}|null
	 */
	public function left_out() {
		return isset( $this->data['files']['left_out'] ) ? $this->data['files']['left_out'] : null;
	}

	/**
	 * The entries of a kind the format does not hold (files.not_held: links, FIFOs, sockets), as unread(); null when
	 * the manifest does not say.
	 *
	 * @return array{count: int, paths: string[], more: int}|null
	 */
	public function not_held() {
		return isset( $this->data['files']['not_held'] ) ? $this->data['files']['not_held'] : null;
	}

	/**
	 * Why each content group the manifest gives a reason for was not read (files.groups.<group>.reason; a code
	 * Completeness may not know).
	 *
	 * @return array<string, string>
	 */
	public function group_reasons_declared(): array {
		$out = array();
		foreach ( isset( $this->data['files']['groups'] ) ? $this->data['files']['groups'] : array() as $name => $group ) {
			if ( isset( $group['reason'] ) ) {
				$out[ (string) $name ] = (string) $group['reason'];
			}
		}
		return $out;
	}

	/**
	 * Validate one of ENTRY_LISTS.
	 *
	 * @param array<string, mixed> $entries Decoded object.
	 * @param string               $field   Its field path ("files.unread").
	 * @return array{count: int, paths: string[], more: int}
	 * @throws ManifestError When it is not one.
	 */
	private static function entry_list_field( array $entries, string $field ): array {
		$count = self::int_field( $entries, 'count', $field, 0, self::MAX_BYTES );
		$list  = self::string_list( $entries, 'paths', $field, self::MAX_UNREAD_PATHS );
		$more  = self::int_field( $entries, 'more', $field, 0, self::MAX_BYTES );
		$bytes = 0;
		foreach ( $list as $path ) {
			$bytes += strlen( $path );
		}
		if ( $bytes > self::MAX_UNREAD_BYTES ) {
			throw new ManifestError( $field . '.paths', sprintf( 'The paths add up to more than %d bytes.', self::MAX_UNREAD_BYTES ) );
		}
		if ( count( $list ) + $more !== $count ) {
			throw new ManifestError( $field . '.more', 'The paths listed and the ones not listed do not add up to the count.' );
		}
		return array(
			'count' => $count,
			'paths' => $list,
			'more'  => $more,
		);
	}

	/**
	 * Declared file count and total bytes.
	 *
	 * @return array{count: int, bytes: int}
	 */
	public function files_summary(): array {
		return array(
			'count' => (int) $this->data['files']['count'],
			'bytes' => (int) $this->data['files']['bytes'],
		);
	}

	/**
	 * A content entry (a volume or an index file): path, bytes, sha256 and,
	 * exactly when bytes > the entry's chunk size, the chunk hash list
	 * (chunk_bytes for index files, volume_chunk_bytes for volumes). Paths are
	 * unique across the whole manifest.
	 *
	 * @param array<string, mixed> $entry       Decoded entry.
	 * @param string               $field       Field path of the entry.
	 * @param int                  $chunk_bytes Chunk size.
	 * @param array<string, bool>  $paths       Paths seen so far (updated).
	 * @param string|null          $fixed_name  When set, the path must be exactly this name.
	 * @return array{path: string, bytes: int, chunks?: string[], sha256: string}
	 * @throws ManifestError When the entry is invalid.
	 */
	private static function content_entry( array $entry, string $field, int $chunk_bytes, array &$paths, $fixed_name = null ): array {
		$path = self::relative_path( $entry, 'path', $field );
		if ( null !== $fixed_name && $path !== $fixed_name ) {
			throw new ManifestError( "{$field}.path", sprintf( 'Expected "%s".', $fixed_name ) );
		}
		if ( isset( $paths[ $path ] ) ) {
			throw new ManifestError( "{$field}.path", 'Duplicate path.' );
		}
		$paths[ $path ] = true;
		$bytes          = self::int_field( $entry, 'bytes', $field, 0, self::MAX_BYTES );
		$out            = array(
			'path'  => $path,
			'bytes' => $bytes,
		);
		$expected       = $bytes > $chunk_bytes ? ChunkHasher::chunk_count( $bytes, $chunk_bytes ) : 0;
		if ( $expected > 0 ) {
			if ( ! array_key_exists( 'chunks', $entry ) ) {
				throw new ManifestError( "{$field}.chunks", 'Content larger than its chunk size must carry its chunk hashes.' );
			}
			$chunks = self::list_field( $entry, 'chunks', $field, self::MAX_VOLUME_CHUNKS );
			if ( count( $chunks ) !== $expected ) {
				throw new ManifestError( "{$field}.chunks", sprintf( 'Expected %d chunk hashes for %d bytes, found %d.', $expected, $bytes, count( $chunks ) ) );
			}
			$out['chunks'] = array();
			foreach ( $chunks as $j => $hash ) {
				$out['chunks'][] = self::hash_value( $hash, "{$field}.chunks[{$j}]" );
			}
		} elseif ( array_key_exists( 'chunks', $entry ) ) {
			throw new ManifestError( "{$field}.chunks", 'Content of at most its chunk size has no chunk list.' );
		}
		$out['sha256'] = self::hash_field( $entry, 'sha256', $field );
		return $out;
	}

	/**
	 * A list item that must be a JSON object.
	 *
	 * @param mixed  $item  Decoded item.
	 * @param string $field Field path of the item.
	 * @return array<string, mixed>
	 * @throws ManifestError When the item is not an object.
	 */
	private static function object_item( $item, string $field ): array {
		if ( ! $item instanceof \stdClass ) {
			throw new ManifestError( $field, 'Not an object.' );
		}
		return (array) $item;
	}

	/**
	 * Site facts as recorded.
	 *
	 * @return array<string, mixed>
	 */
	public function site(): array {
		return $this->data['site'];
	}

	/**
	 * Warnings.
	 *
	 * @return string[]
	 */
	public function warnings(): array {
		return $this->data['warnings'];
	}

	/**
	 * A required string of bounded length.
	 *
	 * @param array<string, mixed> $data   Object.
	 * @param string               $key    Key.
	 * @param string               $prefix Field path of the object.
	 * @param int                  $max    Maximum bytes.
	 * @return string
	 * @throws ManifestError When missing or not a string.
	 */
	private static function string_field( array $data, string $key, string $prefix, int $max = self::MAX_STRING ): string {
		$field = self::path( $prefix, $key );
		if ( ! array_key_exists( $key, $data ) ) {
			throw new ManifestError( $field, 'Missing.' );
		}
		if ( ! is_string( $data[ $key ] ) ) {
			throw new ManifestError( $field, 'Not a string.' );
		}
		if ( strlen( $data[ $key ] ) > $max ) {
			throw new ManifestError( $field, 'Too long.' );
		}
		if ( false !== strpos( $data[ $key ], "\0" ) ) {
			throw new ManifestError( $field, 'Contains a NUL byte.' );
		}
		return $data[ $key ];
	}

	/**
	 * A required integer within a range (JSON floats are not accepted).
	 *
	 * @param array<string, mixed> $data   Object.
	 * @param string               $key    Key.
	 * @param string               $prefix Parent path.
	 * @param int                  $min    Minimum.
	 * @param int                  $max    Maximum.
	 * @return int
	 * @throws ManifestError When missing, not an integer or out of range.
	 */
	private static function int_field( array $data, string $key, string $prefix, int $min, int $max ): int {
		$field = self::path( $prefix, $key );
		if ( ! array_key_exists( $key, $data ) ) {
			throw new ManifestError( $field, 'Missing.' );
		}
		$kind = self::classify_integer( $data[ $key ] );
		if ( self::INTEGER_TOO_LARGE_FOR_PLATFORM === $kind ) {
			throw new ManifestError( $field, 'This value is larger than the 32-bit PHP on this server can handle; a 64-bit PHP is needed for an archive of this size.' );
		}
		if ( self::INTEGER !== $kind ) {
			throw new ManifestError( $field, 'Not an integer.' );
		}
		if ( $data[ $key ] < $min || $data[ $key ] > $max ) {
			throw new ManifestError( $field, sprintf( 'Out of range (%d to %d).', $min, $max ) );
		}
		return $data[ $key ];
	}

	/**
	 * What a decoded JSON number is on this platform. json_decode() turns an
	 * integer above PHP_INT_MAX into a float, so on 32-bit PHP a legitimate
	 * manifest from a 64-bit site (a 3 GB archive) arrives with float sizes;
	 * that is a platform limit, not a malformed manifest, and is reported as
	 * such.
	 *
	 * @param mixed $value    Decoded value.
	 * @param int   $int_size PHP_INT_SIZE of the platform (tests inject 4).
	 * @return string INTEGER, INTEGER_TOO_LARGE_FOR_PLATFORM or NOT_AN_INTEGER.
	 */
	public static function classify_integer( $value, int $int_size = PHP_INT_SIZE ): string {
		if ( is_int( $value ) ) {
			return self::INTEGER;
		}
		if ( is_float( $value ) && $int_size < 8 && floor( $value ) === $value && abs( $value ) > 2147483647.0 ) {
			return self::INTEGER_TOO_LARGE_FOR_PLATFORM;
		}
		return self::NOT_AN_INTEGER;
	}

	/**
	 * A required boolean.
	 *
	 * @param array<string, mixed> $data   Object.
	 * @param string               $key    Key.
	 * @param string               $prefix Parent path.
	 * @return bool
	 * @throws ManifestError When missing or not a boolean.
	 */
	private static function bool_field( array $data, string $key, string $prefix ): bool {
		$field = self::path( $prefix, $key );
		if ( ! array_key_exists( $key, $data ) ) {
			throw new ManifestError( $field, 'Missing.' );
		}
		if ( ! is_bool( $data[ $key ] ) ) {
			throw new ManifestError( $field, 'Not a boolean.' );
		}
		return $data[ $key ];
	}

	/**
	 * A required string from a fixed set.
	 *
	 * @param array<string, mixed> $data    Object.
	 * @param string               $key     Key.
	 * @param string               $prefix  Parent path.
	 * @param string[]             $allowed Allowed values.
	 * @return string
	 * @throws ManifestError When not one of the allowed values.
	 */
	private static function enum_field( array $data, string $key, string $prefix, array $allowed ): string {
		$value = self::string_field( $data, $key, $prefix );
		if ( ! in_array( $value, $allowed, true ) ) {
			throw new ManifestError( self::path( $prefix, $key ), 'Not one of ' . implode( ', ', $allowed ) . '.' );
		}
		return $value;
	}

	/**
	 * A required JSON object.
	 *
	 * @param array<string, mixed> $data   Object.
	 * @param string               $key    Key.
	 * @param string               $prefix Parent path.
	 * @return array<string, mixed>
	 * @throws ManifestError When missing or not an object.
	 */
	private static function object_field( array $data, string $key, string $prefix ): array {
		$field = self::path( $prefix, $key );
		if ( ! array_key_exists( $key, $data ) ) {
			throw new ManifestError( $field, 'Missing.' );
		}
		if ( ! $data[ $key ] instanceof \stdClass ) {
			throw new ManifestError( $field, 'Not an object.' );
		}
		return (array) $data[ $key ];
	}

	/**
	 * A required JSON array of bounded length.
	 *
	 * @param array<string, mixed> $data   Object.
	 * @param string               $key    Key.
	 * @param string               $prefix Parent path.
	 * @param int                  $max    Maximum entries.
	 * @return array<int, mixed>
	 * @throws ManifestError When missing, not a list or too long.
	 */
	private static function list_field( array $data, string $key, string $prefix, int $max ): array {
		$field = self::path( $prefix, $key );
		if ( ! array_key_exists( $key, $data ) ) {
			throw new ManifestError( $field, 'Missing.' );
		}
		$value = $data[ $key ];
		if ( ! is_array( $value ) ) {
			// Decoded as objects, only a JSON array is a PHP array here; a JSON object is a stdClass.
			throw new ManifestError( $field, 'Not a list.' );
		}
		if ( count( $value ) > $max ) {
			throw new ManifestError( $field, sprintf( 'More than %d entries.', $max ) );
		}
		return array_values( $value );
	}

	/**
	 * A required list of bounded strings.
	 *
	 * @param array<string, mixed> $data   Object.
	 * @param string               $key    Key.
	 * @param string               $prefix Parent path.
	 * @param int                  $max    Maximum entries.
	 * @return string[]
	 * @throws ManifestError When an entry is not a string.
	 */
	private static function string_list( array $data, string $key, string $prefix, int $max ): array {
		$field = self::path( $prefix, $key );
		$out   = array();
		foreach ( self::list_field( $data, $key, $prefix, $max ) as $i => $value ) {
			if ( ! is_string( $value ) || strlen( $value ) > self::MAX_STRING || false !== strpos( $value, "\0" ) ) {
				throw new ManifestError( "{$field}[{$i}]", 'Not a string of at most 4096 bytes.' );
			}
			$out[] = $value;
		}
		return $out;
	}

	/**
	 * A required lowercase hex SHA-256.
	 *
	 * @param array<string, mixed> $data   Object.
	 * @param string               $key    Key.
	 * @param string               $prefix Parent path.
	 * @return string
	 * @throws ManifestError When not a SHA-256 hex string.
	 */
	private static function hash_field( array $data, string $key, string $prefix ): string {
		$field = self::path( $prefix, $key );
		if ( ! array_key_exists( $key, $data ) ) {
			throw new ManifestError( $field, 'Missing.' );
		}
		return self::hash_value( $data[ $key ], $field );
	}

	/**
	 * Validate one hash value.
	 *
	 * @param mixed  $value Value.
	 * @param string $field Field path.
	 * @return string
	 * @throws ManifestError When not a SHA-256 hex string.
	 */
	private static function hash_value( $value, string $field ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $value ) ) {
			throw new ManifestError( $field, 'Not a lowercase hex SHA-256.' );
		}
		return $value;
	}

	/**
	 * A required relative path: forward slashes only, no empty, "." or ".."
	 * segments, no leading slash or drive letter, no NUL.
	 *
	 * @param array<string, mixed> $data   Object.
	 * @param string               $key    Key.
	 * @param string               $prefix Parent path.
	 * @return string
	 * @throws ManifestError When the value could escape the archive.
	 */
	private static function relative_path( array $data, string $key, string $prefix ): string {
		$field   = self::path( $prefix, $key );
		$value   = self::string_field( $data, $key, $prefix );
		$problem = EntryPath::problem( $value );
		if ( null !== $problem ) {
			throw new ManifestError( $field, $problem );
		}
		return $value;
	}

	/**
	 * Field path of a key under a parent.
	 *
	 * @param string $prefix Field path of the enclosing object.
	 * @param string $key    Key.
	 * @return string
	 */
	private static function path( string $prefix, string $key ): string {
		return '' === $prefix ? $key : $prefix . '.' . $key;
	}
}
