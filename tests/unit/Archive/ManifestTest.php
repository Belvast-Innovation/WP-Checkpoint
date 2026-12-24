<?php

namespace WPCheckpoint\Tests\Unit\Archive;

use JsonSchema\Validator;
use WPCheckpoint\Archive\Manifest;
use WPCheckpoint\Archive\ManifestError;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class ManifestTest extends TestCase {

	private const FIXTURES = __DIR__ . '/../../Fixtures/Manifest';
	private const SCHEMA   = __DIR__ . '/../../../schema/manifest-v1.json';

	/**
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public function cases(): array {
		$out = array();
		foreach ( require self::FIXTURES . '/cases.php' as $name => $expect ) {
			$out[ $name ] = array( (string) file_get_contents( self::FIXTURES . '/' . $name . '.json' ), $expect );
		}
		return $out;
	}

	private function schema_accepts( string $json ): bool {
		$validator = new Validator();
		$document  = json_decode( $json );
		$validator->validate( $document, (object) array( '$ref' => 'file://' . realpath( self::SCHEMA ) ) );
		return $validator->isValid();
	}

	/**
	 * @dataProvider cases
	 */
	public function test_runtime_and_schema_agree_on_every_fixture( string $json, array $expect ): void {
		if ( $expect['valid'] ) {
			$manifest = Manifest::from_json( $json );
			$this->assertTrue( $this->schema_accepts( $json ), 'the schema accepts what the runtime accepts' );
			$this->assertSame( 1, $manifest->format_version() );
			return;
		}
		try {
			Manifest::from_json( $json );
			$this->fail( 'expected ManifestError' );
		} catch ( ManifestError $e ) {
			$this->assertSame( $expect['field'], $e->field(), $e->getMessage() );
		}
		if ( $expect['runtime_only'] ) {
			$this->assertTrue( $this->schema_accepts( $json ), 'a runtime-only rule: the schema cannot express it and must accept the document' );
		} else {
			$this->assertFalse( $this->schema_accepts( $json ), 'the schema rejects what the runtime rejects' );
		}
	}

	public function test_every_fixture_file_has_a_case(): void {
		$cases = require self::FIXTURES . '/cases.php';
		foreach ( array( 'valid', 'invalid' ) as $dir ) {
			foreach ( glob( self::FIXTURES . '/' . $dir . '/*.json' ) ?: array() as $file ) {
				$this->assertArrayHasKey( $dir . '/' . basename( $file, '.json' ), $cases, basename( $file ) . ' has no expectation in cases.php' );
			}
		}
	}

	public function test_round_trip_is_stable_and_canonical(): void {
		$json     = (string) file_get_contents( self::FIXTURES . '/valid/extra_keys_ignored.json' );
		$manifest = Manifest::from_json( $json );
		$out      = $manifest->to_json();
		$this->assertStringNotContainsString( 'x_pro_extension', $out, 'unknown keys are dropped on output' );
		$this->assertSame( $out, Manifest::from_json( $out )->to_json(), 'stable' );
		$this->assertStringStartsWith( '{"format":"wpcheckpoint-archive","format_version":1,"required_features":[],', $out, 'canonical key order, compact' );
		$this->assertStringContainsString( '"home_url":"https://example.com"', $out, 'slashes unescaped' );
		$this->assertStringEndsWith( "}\n", $out );
		$this->assertSame( 16777216, $manifest->chunk_bytes() );
		$this->assertSame( 'backup', $manifest->kind() );
		$this->assertSame( 'manual', $manifest->trigger() );
		$this->assertSame( 'wp_posts', $manifest->tables()[0]['name'] );
		$this->assertSame( 2, $manifest->tables()[0]['chunks'], 'a table summary carries the chunk count, not the chunk list' );
		$this->assertSame( 'database.index.jsonl', $manifest->database_index()['path'] );
		$this->assertSame( 'files.index.jsonl', $manifest->files_index()['path'] );
		$this->assertCount( 2, $manifest->volumes() );
		$this->assertArrayNotHasKey( 'chunks', $manifest->volumes()[1] );
		$this->assertSame( array( 'Views were not exported.' ), $manifest->warnings() );
		$this->assertSame( 'wp_', $manifest->site()['table_prefix'] );
	}

	public function test_the_counts_of_each_groups_files_are_read_and_written_back_the_same(): void {
		$manifest = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/group_counts.json' ) );
		$this->assertSame( array( 'plugins' => 234, 'themes' => 1000, 'uploads' => 16000, 'mu-plugins' => 0, 'other-content' => 1000 ), $manifest->group_counts_declared() );
		$this->assertSame( array( 'plugins' => 'listed', 'themes' => 'listed', 'uploads' => 'listed', 'mu-plugins' => 'absent', 'other-content' => 'listed' ), $manifest->group_states_declared() );
		$out = $manifest->to_json();
		$this->assertStringContainsString( '"files":{"count":18234,"bytes":2143233211,"groups":{"plugins":{"count":234,"state":"listed"},"themes":{"count":1000,"state":"listed"},"uploads":{"count":16000,"state":"listed"},"mu-plugins":{"count":0,"state":"absent"},"other-content":{"count":1000,"state":"listed"}},"index":', $out );
		$this->assertSame( $out, Manifest::from_json( $out )->to_json(), 'stable' );
		$this->assertTrue( $this->schema_accepts( $out ) );

		// A key of a group this version does not know is dropped, like any unknown key.
		$more = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/group_counts_with_an_unknown_key_in_a_group.json' ) );
		$this->assertSame( $out, $more->to_json() );

		// The control: a manifest without the counts has none, and none are written.
		$base = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/base.json' ) );
		$this->assertNull( $base->group_counts_declared() );
		$this->assertNull( $base->group_states_declared() );
		$this->assertStringNotContainsString( '"groups"', $base->to_json() );

		// Counts written before the state was (never released): read as a manifest without them, whatever they say.
		$early = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/group_counts_without_states.json' ) );
		$this->assertNull( $early->group_counts_declared() );
		$this->assertNull( $early->group_states_declared() );
		$this->assertStringNotContainsString( '"groups"', $early->to_json() );

		$each = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/group_states_of_each_kind.json' ) );
		$this->assertSame( array( 'plugins' => 'listed', 'themes' => 'unread', 'uploads' => 'listed', 'mu-plugins' => 'absent', 'other-content' => 'listed' ), $each->group_states_declared() );
		$this->assertSame( 0, $each->group_counts_declared()['themes'] );

		// The counts of no group are not kept: an empty list would not be read back.
		$none = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/group_counts_of_no_group.json' ) );
		$this->assertNull( $none->group_counts_declared() );
		$this->assertStringNotContainsString( '"groups"', $none->to_json() );
		$this->assertSame( $none->to_json(), Manifest::from_json( $none->to_json() )->to_json() );
	}

	/**
	 * Each of files.unread, files.left_out and files.not_held on base.json: what each variant does in the runtime
	 * (accepted, or the field it reports) and whether the schema can say so (runtime_only: the schema must accept
	 * the document while the runtime rejects it). The three lists have one shape and one set of limits.
	 *
	 * @return array<string, array{string, mixed, string|null, bool}>
	 */
	public static function unread_cases(): array {
		$long = static function ( int $n, int $bytes ): array {
			$out = array();
			for ( $i = 0; $i < $n; $i++ ) {
				$out[] = str_pad( sprintf( 'wp-content/uploads/%04d/', $i ), $bytes, 'x' );
			}
			return $out;
		};
		$cases = array(
			'complete'                       => array( array( 'count' => 0, 'paths' => array(), 'more' => 0 ), null, false ),
			'all listed'                     => array( array( 'count' => 2, 'paths' => array( 'wp-content/uploads/locked', 'wp-content/a.txt' ), 'more' => 0 ), null, false ),
			'some not listed'                => array( array( 'count' => 5000, 'paths' => array( 'wp-content/uploads/locked' ), 'more' => 4999 ), null, false ),
			'at the most paths'              => array( array( 'count' => 1000, 'paths' => $long( 1000, 200 ), 'more' => 0 ), null, false ),
			'at the most bytes'              => array( array( 'count' => 64, 'paths' => $long( 64, 4096 ), 'more' => 0 ), null, false ),
			'an unknown key'                 => array( array( 'count' => 0, 'paths' => array(), 'more' => 0, 'later' => true ), null, false ),
			'not an object'                  => array( array( 1, 2 ), '', false ),
			'without the count'              => array( array( 'paths' => array(), 'more' => 0 ), '.count', false ),
			'without the more'               => array( array( 'count' => 0, 'paths' => array() ), '.more', false ),
			'without the paths'              => array( array( 'count' => 0, 'more' => 0 ), '.paths', false ),
			'a negative count'               => array( array( 'count' => -1, 'paths' => array(), 'more' => 0 ), '.count', false ),
			'a path not a string'            => array( array( 'count' => 1, 'paths' => array( 7 ), 'more' => 0 ), '.paths[0]', false ),
			'paths as an object'             => array( array( 'count' => 1, 'paths' => array( 'a' => 'b' ), 'more' => 0 ), '.paths', false ),
			'one path too many'              => array( array( 'count' => 1001, 'paths' => $long( 1001, 30 ), 'more' => 0 ), '.paths', false ),
			'one byte too many'              => array( array( 'count' => 65, 'paths' => array_merge( $long( 64, 4096 ), array( 'x' ) ), 'more' => 0 ), '.paths', true ),
			'listed and not do not add up'   => array( array( 'count' => 3, 'paths' => array( 'a' ), 'more' => 1 ), '.more', true ),
			'more listed than counted'       => array( array( 'count' => 0, 'paths' => array( 'a' ), 'more' => 0 ), '.more', true ),
		);
		$out = array();
		foreach ( Manifest::ENTRY_LISTS as $list ) {
			foreach ( $cases as $name => $case ) {
				$out[ $list . ': ' . $name ] = array( $list, $case[0], null === $case[1] ? null : 'files.' . $list . $case[1], $case[2] );
			}
		}
		return $out;
	}

	/**
	 * @dataProvider unread_cases
	 *
	 * @param string      $list         One of Manifest::ENTRY_LISTS.
	 * @param mixed       $unread       The list.
	 * @param string|null $field        The field reported, or null when accepted.
	 * @param bool        $runtime_only Only the runtime can say so.
	 */
	public function test_the_entries_a_backup_could_not_read_are_checked_alike_by_the_runtime_and_the_schema( string $list, $unread, $field, bool $runtime_only ): void {
		$base                   = json_decode( (string) file_get_contents( self::FIXTURES . '/valid/base.json' ), true );
		$base['files'][ $list ] = $unread;
		$json                   = (string) json_encode( $base );
		if ( null === $field ) {
			$manifest = Manifest::from_json( $json );
			$this->assertTrue( $this->schema_accepts( $json ), 'the schema accepts what the runtime accepts' );
			$expected = array_intersect_key( $unread, array_flip( array( 'count', 'paths', 'more' ) ) );
			$this->assertSame( $expected, $manifest->{$list}() );
			foreach ( array_diff( Manifest::ENTRY_LISTS, array( $list ) ) as $other ) {
				$this->assertNull( $manifest->{$other}(), 'the other lists are not said' );
			}
			$out = $manifest->to_json();
			$this->assertStringContainsString( '"' . $list . '":' . json_encode( $expected, JSON_UNESCAPED_SLASHES ), $out, 'written back as read, without what this version does not know' );
			$this->assertSame( $out, Manifest::from_json( $out )->to_json(), 'stable' );
			return;
		}
		try {
			Manifest::from_json( $json );
			$this->fail( 'expected ManifestError' );
		} catch ( ManifestError $e ) {
			$this->assertSame( $field, $e->field(), $e->getMessage() );
		}
		$this->assertSame( $runtime_only, $this->schema_accepts( $json ), $runtime_only ? 'a runtime-only rule: the schema must accept the document' : 'the schema rejects what the runtime rejects' );
	}

	/**
	 * What from_json() says of a text.
	 *
	 * @param string $json Text.
	 * @return string The error's message, or '' when the text was taken.
	 */
	private function refusal( string $json ): string {
		try {
			Manifest::from_json( $json );
		} catch ( \WPCheckpoint\Archive\ManifestError $e ) {
			return $e->getMessage();
		}
		return '';
	}

	public function test_a_text_of_more_parts_than_any_manifest_has_is_refused_before_it_is_decoded(): void {
		$parts = 'The manifest holds more objects, lists or values than any manifest this plugin writes.';
		$small = '[' . implode( ',', array_fill( 0, 40000, '{"a":1}' ) ) . ']';
		$this->assertLessThan( Manifest::MAX_JSON_BYTES, strlen( $small ), 'far below the size limit' );
		// The control: decoded, this text is many times its size.
		$before  = memory_get_usage();
		$decoded = json_decode( $small );
		$this->assertGreaterThan( 20 * strlen( $small ), memory_get_usage() - $before );
		unset( $decoded );
		$this->assertStringContainsString( $parts, $this->refusal( $small ) );
		// It is refused in less memory than decoding it takes.
		$said =\WPCheckpoint\Tests\Fixtures\MemoryBudget::within(
			4 * 1048576,
			function () use ( $small ): string {
				return $this->refusal( $small );
			}
		);
		$this->assertStringContainsString( $parts, $said );

		// Each count at its most is let through to the reading (which refuses a list for another reason), and one
		// more is refused.
		$objects = static function ( int $n ): string {
			return '[' . implode( ',', array_fill( 0, $n, '{}' ) ) . ']';
		};
		$lists   = static function ( int $n ): string {
			return '[' . implode( ',', array_fill( 0, $n - 1, '[]' ) ) . ']';
		};
		$values  = static function ( int $commas ): string {
			return '[' . implode( ',', array_fill( 0, $commas + 1, '1' ) ) . ']';
		};
		foreach (
			array(
				'objects' => array( $objects, Manifest::MAX_JSON_OBJECTS ),
				'lists'   => array( $lists, Manifest::MAX_JSON_LISTS ),
				'values'  => array( $values, Manifest::MAX_JSON_VALUES ),
			) as $what => $case
		) {
			$this->assertStringContainsString( 'not a JSON object', $this->refusal( $case[0]( $case[1] ) ), $what . ' at their most' );
			$this->assertStringContainsString( $parts, $this->refusal( $case[0]( $case[1] + 1 ) ), 'one more of ' . $what );
		}

		// What stands inside a string is not counted, whatever it looks like.
		$text = str_repeat( ',{[', Manifest::MAX_JSON_VALUES );
		$this->assertStringContainsString( 'not a JSON object', $this->refusal( '["' . $text . '"]' ) );
		$this->assertStringContainsString( 'not a JSON object', $this->refusal( '["a\\"' . $text . '"]' ), 'an escaped quote does not end the string' );
		// And what follows a string that ends after an escaped backslash is.
		$this->assertStringContainsString( $parts, $this->refusal( '["a\\\\",' . substr( $objects( Manifest::MAX_JSON_OBJECTS + 1 ), 1 ) ) );
		// One string of escapes, as long as a text may be, is one string.
		$this->assertStringContainsString( 'not a JSON object', $this->refusal( '["' . str_repeat( 'x\\"', 1300000 ) . '"]' ) );
		// A string that is never closed takes the rest of the text, whatever stands in it; one closed before the
		// rest does not.
		$rest = substr( $objects( Manifest::MAX_JSON_OBJECTS + 1 ), 1 );
		$this->assertStringContainsString( 'not a JSON object', $this->refusal( '["a' . $rest ) );
		$this->assertStringContainsString( 'not a JSON object', $this->refusal( '["a\\' ) );
		$this->assertStringContainsString( $parts, $this->refusal( '["a",' . $rest ) );
	}

	public function test_a_text_of_quotes_that_are_never_closed_is_counted_in_time_that_grows_with_its_length(): void {
		// Each second quote of this text begins a string that the rest of the text does not close. A pattern that
		// skips strings looks through the rest for each of them: 160 KB of it took 47 seconds where this was
		// measured, and this text is twenty times that.
		$text  = str_repeat( '"\\', 1600000 );
		$start = microtime( true );
		$said  = $this->refusal( $text );
		$took  = microtime( true ) - $start;
		$this->assertStringContainsString( 'not a JSON object', $said );
		$this->assertLessThan( 3.0, $took, sprintf( '%d bytes took %.2f s', strlen( $text ), $took ) );
		// The same for quotes that open and close nothing between them.
		$text  = str_repeat( '"', Manifest::MAX_JSON_BYTES );
		$start = microtime( true );
		$this->assertStringContainsString( 'not a JSON object', $this->refusal( $text ) );
		$took = microtime( true ) - $start;
		$this->assertLessThan( 3.0, $took, sprintf( '%d bytes took %.2f s', strlen( $text ), $took ) );
	}

	/**
	 * The shapes that take the most memory for their count of values: members whose names are numbers (reading the
	 * object as an array builds a second table for them), in order and not.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function shapes_of_one_large_object(): array {
		return array(
			'names that are numbers, in order'     => array( 'ordered' ),
			'names that are numbers, not in order' => array( 'mixed' ),
			'a list of short strings'              => array( 'list' ),
		);
	}

	/**
	 * In a process of its own: within a long run of tests the memory already taken from the system and freed is
	 * room the read uses without it counting, and a limit too high for a step's memory passes.
	 *
	 * @dataProvider shapes_of_one_large_object
	 */
	public function test_one_object_of_the_most_values_is_read_within_a_steps_memory( string $shape ): void {
		$process = proc_open(
			array( PHP_BINARY, dirname( __DIR__, 2 ) . '/Fixtures/Archive/manifest-parts-child.php', $shape ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process );
		$out  = (string) stream_get_contents( $pipes[1] );
		$err  = (string) stream_get_contents( $pipes[2] );
		$exit = proc_close( $process );
		$told = sprintf( "exit %d\nstdout: %s\nstderr: %s", $exit, substr( $out, -600 ), substr( $err, -600 ) );
		$this->assertSame( 0, $exit, $told );
		$read = json_decode( $out, true );
		$this->assertIsArray( $read, $told );
		$this->assertLessThanOrEqual( Manifest::MAX_JSON_BYTES, $read['bytes'], $told );
		$this->assertSame( Manifest::MAX_JSON_VALUES, $read['commas'], 'the control: at the limit' );
		$this->assertNotSame( '', $read['said'], 'it is no manifest' );
		$this->assertStringNotContainsString( 'more objects', $read['said'], 'and was decoded and read to find that out' );
		$this->assertStringNotContainsString( 'not a JSON object', $read['said'] );
	}

	public function test_a_text_at_the_most_of_every_part_is_decoded_within_a_steps_memory(): void {
		$members = array();
		for ( $k = 0; $k < 7; $k++ ) {
			$members[] = '"a' . $k . '":"v' . $k . '"';
		}
		$object  = '{' . implode( ',', $members ) . '}';
		$objects = Manifest::MAX_JSON_OBJECTS - 1; // And the outer one.
		$lists   = Manifest::MAX_JSON_LISTS - 3; // And the three that hold the parts.
		$commas  = $objects * 6 + ( $objects - 1 ) + ( $lists - 1 ) + 2;
		$strings = Manifest::MAX_JSON_VALUES - $commas + 1;
		$json    = '{"o":[' . implode( ',', array_fill( 0, $objects, $object ) ) . '],"l":[' . implode( ',', array_fill( 0, $lists, '["x"]' ) ) . '],"s":[' . implode( ',', array_fill( 0, $strings, '"zz"' ) ) . ']}';
		$this->assertLessThanOrEqual( Manifest::MAX_JSON_BYTES, strlen( $json ) );
		// The control: the text is at each limit, as from_json() counts it.
		$bare = (string) preg_replace( '/"[^"]*"/', '', $json );
		$this->assertSame( Manifest::MAX_JSON_OBJECTS, substr_count( $bare, '{' ) );
		$this->assertSame( Manifest::MAX_JSON_LISTS, substr_count( $bare, '[' ) );
		$this->assertSame( Manifest::MAX_JSON_VALUES, substr_count( $bare, ',' ) );
		unset( $bare );
		$said = \WPCheckpoint\Tests\Fixtures\MemoryBudget::within(
			32 * 1048576,
			function () use ( $json ): string {
				return $this->refusal( $json );
			}
		);
		$this->assertNotSame( '', $said, 'it is no manifest' );
		$this->assertStringNotContainsString( 'more objects', $said, 'and was decoded to find that out' );
		$this->assertStringNotContainsString( 'not a JSON object', $said );
	}

	public function test_a_manifest_written_before_the_unread_entries_were_says_nothing_of_them(): void {
		$base = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/base.json' ) );
		$this->assertNull( $base->unread(), 'not known: not "complete"' );
		$this->assertStringNotContainsString( '"unread"', $base->to_json() );
	}

	/**
	 * files.unread, files.left_out and files.not_held each at its most (MAX_UNREAD_BYTES, paths of the longest a
	 * string may be), every group with a reason, and every other list at the realistic most of
	 * test_the_largest_legal_manifest_stays_under_the_size_limit(): within MAX_JSON_BYTES, and read within the
	 * step's memory budget.
	 */
	public function test_the_most_unread_entries_with_the_largest_manifest_stay_under_the_size_and_memory_limits(): void {
		$base                       = json_decode( (string) file_get_contents( self::FIXTURES . '/valid/base.json' ), true );
		$base['database']['tables'] = array();
		for ( $i = 0; $i < Manifest::MAX_TABLES; $i++ ) {
			$base['database']['tables'][] = array( 'name' => str_pad( 'wp_' . $i . '_', Manifest::MAX_TABLE_NAME, 'x' ), 'rows' => Manifest::MAX_BYTES, 'bytes' => Manifest::MAX_BYTES, 'chunks' => Manifest::MAX_TABLE_CHUNKS, 'sha256' => hash( 'sha256', (string) $i ) );
		}
		$base['volumes'] = array();
		$four            = array( hash( 'sha256', 'a' ), hash( 'sha256', 'b' ), hash( 'sha256', 'c' ), hash( 'sha256', 'd' ) );
		for ( $i = 0; $i < Manifest::MAX_VOLUMES; $i++ ) {
			$base['volumes'][] = array( 'path' => sprintf( 'site-20260918-100000-a1b2.part%04d.wpcheckpoint.zip', $i ), 'bytes' => 1073741824, 'chunks' => $four, 'sha256' => hash( 'sha256', implode( '', $four ) ) );
		}
		$base['warnings'] = array_fill( 0, Manifest::MAX_WARNINGS, str_repeat( 'w', 200 ) );
		// JSON escapes a "/" when not told otherwise; the canonical output does not: the worst case is the bytes.
		$paths = array();
		$per   = 4096;
		for ( $i = 0; $i < intdiv( Manifest::MAX_UNREAD_BYTES, $per ); $i++ ) {
			$paths[] = str_pad( sprintf( 'wp-content/uploads/%04d/', $i ), $per, 'x' );
		}
		$this->assertSame( Manifest::MAX_UNREAD_BYTES, strlen( implode( '', $paths ) ), 'the control: the paths are at their most' );
		foreach ( Manifest::ENTRY_LISTS as $list ) {
			$base['files'][ $list ] = array( 'count' => Manifest::MAX_BYTES, 'paths' => $paths, 'more' => Manifest::MAX_BYTES - count( $paths ) );
		}
		$base['files']['count'] = 0;
		$base['files']['groups'] = array();
		foreach ( $base['contents']['files'] as $group ) {
			$base['files']['groups'][ $group ] = array( 'count' => 0, 'state' => 'unread', 'reason' => str_repeat( 'r', 32 ), 'source' => '/' . str_repeat( 's', 4095 ) );
		}
		$json = (string) json_encode( $base, JSON_UNESCAPED_SLASHES );
		$this->assertLessThanOrEqual( Manifest::MAX_JSON_BYTES, strlen( $json ) );
		$manifest = \WPCheckpoint\Tests\Fixtures\MemoryBudget::within(
			32 * 1048576,
			static function () use ( $json ): Manifest {
				return Manifest::from_json( $json );
			}
		);
		$out = $manifest->to_json();
		$this->assertLessThanOrEqual( Manifest::MAX_JSON_BYTES, strlen( $out ), 'the canonical output fits the limit' );
		$this->assertSame( $out, Manifest::from_json( $out )->to_json(), 'and reads back' );
		foreach ( Manifest::ENTRY_LISTS as $list ) {
			$this->assertSame( count( $paths ), count( $manifest->{$list}()['paths'] ), $list );
		}
		$this->assertCount( count( $base['contents']['files'] ), $manifest->group_reasons_declared() );
	}

	public function test_the_reasons_and_the_lists_of_entries_not_in_the_archive_are_read_and_written_back_the_same(): void {
		$manifest = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/group_reasons_and_entry_lists.json' ) );
		$this->assertSame( array( 'themes' => 'cannot-be-read', 'mu-plugins' => 'merged' ), $manifest->group_reasons_declared() );
		$this->assertSame( array( 'count' => 1, 'paths' => array( 'wp-content/themes' ), 'more' => 0 ), $manifest->unread() );
		$this->assertSame( array( 'count' => 3, 'paths' => array( "wp-content/uploads/a\u{e9}" ), 'more' => 2 ), $manifest->left_out() );
		$this->assertSame( array( 'count' => 2, 'paths' => array( 'wp-content/plugins/dev-plugin', 'wp-content/uploads/fifo' ), 'more' => 0 ), $manifest->not_held() );
		$out = $manifest->to_json();
		$this->assertStringContainsString( '"themes":{"count":0,"state":"unread","reason":"cannot-be-read"}', $out );
		$this->assertStringContainsString( '"unread":{"count":1,"paths":["wp-content/themes"],"more":0},"left_out":{"count":3,', $out );
		$this->assertSame( $out, Manifest::from_json( $out )->to_json(), 'stable' );
		$this->assertTrue( $this->schema_accepts( $out ) );

		// A group held out because its directory kept changing: the reason read back as written, the schema and the
		// reader agree, and the backup is incomplete for it (the code counts), with its prefix among the unread.
		$held = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/group_kept_changing.json' ) );
		$this->assertSame( array( 'uploads' => 'kept-changing', 'mu-plugins' => 'merged' ), $held->group_reasons_declared() );
		$this->assertTrue( $this->schema_accepts( $held->to_json() ) );
		$this->assertSame( $held->to_json(), Manifest::from_json( $held->to_json() )->to_json(), 'stable' );
		$said = \WPCheckpoint\Archive\Completeness::of( $held );
		$this->assertFalse( $said['complete'] );
		$this->assertSame( array( 'uploads' => 'kept-changing' ), $said['groups'], 'counted; merged is not' );

		// The control: a manifest without them says none.
		$base = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/group_states_of_each_kind.json' ) );
		$this->assertSame( array(), $base->group_reasons_declared() );
		$this->assertNull( $base->left_out() );
		$this->assertNull( $base->not_held() );
	}

	/**
	 * files.groups.<group>.reason on group_states_of_each_kind.json (themes unread, mu-plugins absent, plugins listed):
	 * group => [state (null: as it is), reason], the field reported (null: accepted), runtime only.
	 *
	 * @return array<string, array{string, string|null, mixed, string|null, bool}>
	 */
	public static function reason_cases(): array {
		return array(
			'a known code on a group not read'       => array( 'themes', null, 'cannot-be-read', null, false ),
			'another known code'                     => array( 'themes', null, 'merged', null, false ),
			'a code of a later version'              => array( 'themes', null, 'later-reason', null, false ),
			'on a state of a later version'          => array( 'themes', 'later', 'cannot-be-read', null, false ),
			'not the shape of a code'                => array( 'themes', null, 'Cannot Be Read', 'files.groups.themes.reason', false ),
			'too long'                               => array( 'themes', null, str_repeat( 'r', 33 ), 'files.groups.themes.reason', false ),
			'not a string'                           => array( 'themes', null, 7, 'files.groups.themes.reason', false ),
			'on a listed group'                      => array( 'plugins', null, 'cannot-be-read', 'files.groups.plugins.reason', true ),
			'on a group not there'                   => array( 'mu-plugins', null, 'cannot-be-read', 'files.groups.mu-plugins.reason', true ),
			'on a group read and not archived'       => array( 'themes', 'not-archived', 'cannot-be-read', 'files.groups.themes.reason', true ),
		);
	}

	/**
	 * @dataProvider reason_cases
	 *
	 * @param string      $group        Group.
	 * @param string|null $state        Its state instead of the fixture's.
	 * @param mixed       $reason       Its reason.
	 * @param string|null $field        The field reported, or null when accepted.
	 * @param bool        $runtime_only Only the runtime can say so.
	 */
	public function test_a_groups_reason_is_checked_alike_by_the_runtime_and_the_schema( string $group, $state, $reason, $field, bool $runtime_only ): void {
		$base = json_decode( (string) file_get_contents( self::FIXTURES . '/valid/group_states_of_each_kind.json' ), true );
		if ( null !== $state ) {
			$base['files']['groups'][ $group ]['state'] = $state;
		}
		$base['files']['groups'][ $group ]['reason'] = $reason;
		$json                                        = (string) json_encode( $base );
		if ( null === $field ) {
			$manifest = Manifest::from_json( $json );
			$this->assertTrue( $this->schema_accepts( $json ), 'the schema accepts what the runtime accepts' );
			$this->assertSame( array( $group => $reason ), $manifest->group_reasons_declared() );
			$out = $manifest->to_json();
			$this->assertSame( $out, Manifest::from_json( $out )->to_json(), 'stable' );
			return;
		}
		try {
			Manifest::from_json( $json );
			$this->fail( 'expected ManifestError' );
		} catch ( ManifestError $e ) {
			$this->assertSame( $field, $e->field(), $e->getMessage() );
		}
		$this->assertSame( $runtime_only, $this->schema_accepts( $json ), $runtime_only ? 'a runtime-only rule: the schema must accept the document' : 'the schema rejects what the runtime rejects' );
	}

	public function test_document_level_rejections(): void {
		foreach ( array( '', 'null', '[]', '"x"', '{"format": ', str_repeat( '[', 40 ) . str_repeat( ']', 40 ) ) as $json ) {
			try {
				Manifest::from_json( $json );
				$this->fail( 'accepted: ' . $json );
			} catch ( ManifestError $e ) {
				$this->assertSame( '', $e->field() );
			}
		}
		$this->expectException( ManifestError::class );
		$this->expectExceptionMessage( 'larger than the maximum' );
		Manifest::from_json( str_repeat( ' ', Manifest::MAX_JSON_BYTES + 1 ) );
	}

	public function test_the_largest_legal_manifest_stays_under_the_size_limit(): void {
		// Every list at its maximum with realistic entries: the size limits must not contradict each other.
		$base = json_decode( (string) file_get_contents( self::FIXTURES . '/valid/base.json' ), true );
		$base['database']['tables'] = array();
		for ( $i = 0; $i < Manifest::MAX_TABLES; $i++ ) {
			$base['database']['tables'][] = array( 'name' => str_pad( 'wp_' . $i . '_', Manifest::MAX_TABLE_NAME, 'x' ), 'rows' => Manifest::MAX_BYTES, 'bytes' => Manifest::MAX_BYTES, 'chunks' => Manifest::MAX_TABLE_CHUNKS, 'sha256' => hash( 'sha256', (string) $i ) );
		}
		$base['volumes'] = array();
		$four            = array( hash( 'sha256', 'a' ), hash( 'sha256', 'b' ), hash( 'sha256', 'c' ), hash( 'sha256', 'd' ) );
		for ( $i = 0; $i < Manifest::MAX_VOLUMES; $i++ ) {
			$base['volumes'][] = array( 'path' => sprintf( 'site-20260918-100000-a1b2.part%04d.wpcheckpoint.zip', $i ), 'bytes' => 1073741824, 'chunks' => $four, 'sha256' => hash( 'sha256', implode( '', $four ) ) );
		}
		$base['warnings'] = array_fill( 0, Manifest::MAX_WARNINGS, str_repeat( 'w', 200 ) );
		$json = (string) json_encode( $base );
		$manifest = Manifest::from_json( $json );
		$pretty   = $manifest->to_json();
		$this->assertLessThanOrEqual( Manifest::MAX_JSON_BYTES, strlen( $pretty ), 'the canonical (compact) output of a maximal manifest fits the limit' );
		$this->assertGreaterThan( Manifest::MAX_JSON_BYTES * 0.6, strlen( $pretty ), 'the limits are close to each other, so this test is worth keeping' );
		$this->assertSame( $pretty, Manifest::from_json( $pretty )->to_json(), 'and reads back' );
		$this->assertSame( 268435456, $manifest->volume_chunk_bytes() );
	}

	public function test_a_manifest_of_ten_thousand_tables_fits_the_limit_and_the_memory_of_a_shared_host(): void {
		$base = json_decode( (string) file_get_contents( self::FIXTURES . '/valid/base.json' ), true );
		$base['database']['tables'] = array();
		for ( $i = 0; $i < Manifest::MAX_TABLES; $i++ ) {
			$base['database']['tables'][] = array( 'name' => 'wp_' . $i . '_options', 'rows' => $i, 'bytes' => $i * 1000, 'chunks' => 12, 'sha256' => hash( 'sha256', (string) $i ) );
		}
		$json = (string) json_encode( $base );
		$this->assertLessThan( 2 * 1048576, strlen( $json ), 'the manifest grows with the number of tables only' );
		$before   = memory_get_usage( true );
		$manifest = Manifest::from_json( $json );
		$this->assertLessThan( 32 * 1048576, memory_get_usage( true ) - $before, 'decoding and validating stay within the step memory budget' );
		$this->assertCount( Manifest::MAX_TABLES, $manifest->tables() );
	}

	public function test_integers_beyond_a_32_bit_platform_are_reported_as_a_platform_limit(): void {
		$this->assertSame( Manifest::INTEGER, Manifest::classify_integer( 3221225472, 8 ) );
		$this->assertSame( Manifest::INTEGER, Manifest::classify_integer( 7, 4 ) );
		$this->assertSame( Manifest::NOT_AN_INTEGER, Manifest::classify_integer( 1.5, 4 ), 'a real fraction is never a platform limit' );
		$this->assertSame( Manifest::NOT_AN_INTEGER, Manifest::classify_integer( 3221225472.0, 8 ), '64-bit: json_decode would have produced an int; a float here is a malformed manifest' );
		$this->assertSame( Manifest::NOT_AN_INTEGER, Manifest::classify_integer( '3221225472', 4 ) );
		$this->assertSame( Manifest::NOT_AN_INTEGER, Manifest::classify_integer( 2147483647.0, 4 ), 'fits 32-bit, so a float is malformed' );
		$this->assertSame( Manifest::INTEGER_TOO_LARGE_FOR_PLATFORM, Manifest::classify_integer( 3221225472.0, 4 ), '32-bit: a 3 GB archive from a 64-bit site' );
		$this->assertSame( Manifest::INTEGER_TOO_LARGE_FOR_PLATFORM, Manifest::classify_integer( -2147483649.0, 4 ) );
		$this->assertIsInt( Manifest::MAX_BYTES );
		$this->assertLessThanOrEqual( PHP_INT_MAX, Manifest::MAX_BYTES );
		if ( PHP_INT_SIZE < 8 ) {
			try {
				Manifest::from_json( str_replace( '"bytes": 2143233211', '"bytes": 3221225472', (string) file_get_contents( self::FIXTURES . '/valid/base.json' ) ) );
				$this->fail( 'expected ManifestError' );
			} catch ( ManifestError $e ) {
				$this->assertSame( 'files.bytes', $e->field() );
				$this->assertStringContainsString( '32-bit PHP', $e->getMessage() );
			}
		}
	}

	public function test_size_limits_are_enforced_by_both_sides(): void {
		$base = json_decode( (string) file_get_contents( self::FIXTURES . '/valid/base.json' ), true );

		$many = $base;
		for ( $i = 0; $i <= Manifest::MAX_WARNINGS; $i++ ) {
			$many['warnings'][] = 'w' . $i;
		}
		$json = (string) json_encode( $many );
		$this->assertFalse( $this->schema_accepts( $json ) );
		try {
			Manifest::from_json( $json );
			$this->fail( 'too many warnings accepted' );
		} catch ( ManifestError $e ) {
			$this->assertSame( 'warnings', $e->field() );
		}

		$long           = $base;
		$long['site']['locale'] = str_repeat( 'x', Manifest::MAX_STRING + 1 );
		$json           = (string) json_encode( $long );
		$this->assertFalse( $this->schema_accepts( $json ) );
		try {
			Manifest::from_json( $json );
			$this->fail( 'over-long string accepted' );
		} catch ( ManifestError $e ) {
			$this->assertSame( 'site.locale', $e->field() );
		}

		$nul = $base;
		$nul['generator']['name'] = "wp\0checkpoint";
		try {
			Manifest::from_json( (string) json_encode( $nul ) );
			$this->fail( 'NUL accepted' );
		} catch ( ManifestError $e ) {
			$this->assertSame( 'generator.name', $e->field() );
		}
	}

	public function test_the_word_for_canonical_paths_and_where_each_group_was_are_read_from_the_manifest(): void {
		$marked = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/layout_canonical.json' ) );
		$this->assertTrue( $marked->canonical_layout() );
		$plain = Manifest::from_json( (string) file_get_contents( self::FIXTURES . '/valid/group_sources.json' ) );
		$this->assertFalse( $plain->canonical_layout(), 'the control: a manifest without the word' );
		$sources = $plain->group_sources_declared();
		$this->assertNotSame( array(), $sources );
		foreach ( $sources as $source ) {
			$this->assertTrue( Manifest::is_canonical_dir( $source ) );
		}
		$this->assertSame( array(), $marked->group_sources_declared(), 'the control: none said, none read' );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function data_directory_paths(): array {
		return array(
			'from the root'                 => array( '/srv/www/wp-content/uploads', true ),
			'the root'                      => array( '/', true ),
			'on a drive'                    => array( 'C:/inetpub/wwwroot/wp-content', true ),
			'a drive\'s root'               => array( 'C:/', true ),
			'not ASCII'                     => array( '/srv/café/上传', true ),
			'relative'                      => array( 'wp-content/uploads', false ),
			'empty'                         => array( '', false ),
			'a drive without a root'        => array( 'C:uploads', false ),
			'a trailing slash'              => array( '/srv/www/', false ),
			'an empty segment'              => array( '/srv//www', false ),
			'a segment "."'                 => array( '/srv/./www', false ),
			'a segment ".."'                => array( '/srv/../www', false ),
			'".." at the end'               => array( '/srv/www/..', false ),
			'a backslash after the root'    => array( '/srv\\www', false ),
			'a drive with backslashes'      => array( 'C:\\inetpub\\wwwroot', false ),
			'a backslash in a later segment' => array( 'C:/inetpub\\wwwroot', false ),
			'a control character'           => array( "/srv/www\n/x", false ),
			'a NUL'                         => array( "/srv/www\0", false ),
			'DEL'                           => array( "/srv/www\x7f", false ),
		);
	}

	/**
	 * @dataProvider data_directory_paths
	 */
	public function test_a_directory_path_is_canonical_only_from_the_root_with_plain_segments( string $path, bool $canonical ): void {
		$this->assertSame( $canonical, Manifest::is_canonical_dir( $path ) );
	}
}
