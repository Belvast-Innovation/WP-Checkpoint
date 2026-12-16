<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The export's test seams are used by tests only: the scanner's unit size ('unit_entries', given through
 * FileScanStep::from_plan_in()) and the pack step's own directories and its seam between judging a file and opening it
 * (PackStep::in_directories(), 'after_judge'). The plugin's code (src/, restore/ and the entry files, comments left
 * out) names them only where they are defined and read, each word counted per file in HOME: a production caller that
 * passed one (the export run on directories other than WordPress's, a unit smaller than a site's) changes a count, or
 * names one in a file not in HOME, and fails here. The tests and their fixtures are not scanned.
 */
final class TestSeamsUsageTest extends TestCase {

	/** The words of the seams. */
	const WORDS = array( 'unit_entries', 'from_plan_in', 'in_directories', 'after_judge' );

	/**
	 * Where the seams are defined and read: path => [counts by word, why].
	 */
	const HOME = array(
		'src/Files/FileScanner.php' => array( array( 'unit_entries' => 2 ), 'reads the option (FileScanner::$unit)' ),
		'src/Jobs/FileScanStep.php' => array(
			array(
				'unit_entries' => 7,
				'from_plan_in' => 1,
			),
			'defines from_plan_in(), keeps the size it is given and passes it to the scanner',
		),
		'src/Jobs/PackStep.php'     => array(
			array(
				'in_directories' => 1,
				'after_judge'    => 9,
			),
			'defines in_directories(), keeps the seam it is given and calls it',
		),
	);

	/**
	 * A source without its comments.
	 */
	private static function code( string $source ): string {
		$out = '';
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$out .= is_array( $token ) ? $token[1] : $token;
		}
		return $out;
	}

	/**
	 * The words of the seams in each source, counted (path => word => count; only the words found).
	 *
	 * @param array<string, string> $sources Sources (path relative to the repository => source).
	 * @return array<string, array<string, int>>
	 */
	public static function counts( array $sources ): array {
		$out = array();
		foreach ( $sources as $path => $source ) {
			preg_match_all( '/\b(' . implode( '|', self::WORDS ) . ')\b/', self::code( $source ), $m );
			if ( array() !== $m[1] ) {
				$found = array_count_values( $m[1] );
				ksort( $found );
				$out[ $path ] = $found;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * What the rule finds: every file naming a seam other than as HOME says, and every HOME entry with no reason.
	 *
	 * @param array<string, string>                                     $sources Sources.
	 * @param array<string, array{0: array<string, int>, 1: string}> $home    As HOME.
	 * @return string[]
	 */
	public static function findings( array $sources, array $home ): array {
		$found  = array();
		$counts = self::counts( $sources );
		foreach ( $counts as $path => $words ) {
			$want = isset( $home[ $path ] ) ? $home[ $path ][0] : array();
			ksort( $want );
			if ( $words !== $want ) {
				$found[] = $path . ': names ' . self::said( $words ) . '; HOME says ' . ( array() === $want ? 'nothing' : self::said( $want ) );
			}
		}
		foreach ( $home as $path => $entry ) {
			if ( ! isset( $counts[ $path ] ) ) {
				$found[] = $path . ': in HOME, names none of the seams (or is not there)';
			}
			if ( '' === trim( $entry[1] ) ) {
				$found[] = $path . ': in HOME without a reason';
			}
		}
		return $found;
	}

	/**
	 * Counts as text.
	 *
	 * @param array<string, int> $words Counts.
	 * @return string
	 */
	private static function said( array $words ): string {
		$parts = array();
		foreach ( $words as $word => $count ) {
			$parts[] = $word . ' ' . $count . 'x';
		}
		return implode( ', ', $parts );
	}

	/**
	 * The plugin's code: src/, restore/ and the entry files.
	 *
	 * @return array<string, string>
	 */
	private static function sources(): array {
		$top = dirname( __DIR__, 3 );
		$out = array();
		foreach ( array( 'wp-checkpoint.php', 'uninstall.php' ) as $file ) {
			$out[ $file ] = (string) file_get_contents( $top . '/' . $file );
		}
		foreach ( array( 'src', 'restore' ) as $dir ) {
			$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $top . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $items as $path => $item ) {
				if ( $item->isFile() && '.php' === substr( (string) $path, -4 ) ) {
					$out[ str_replace( '\\', '/', substr( (string) $path, strlen( $top ) + 1 ) ) ] = (string) file_get_contents( (string) $path );
				}
			}
		}
		ksort( $out );
		return $out;
	}

	public function test_the_plugins_code_names_the_test_seams_only_where_they_are_defined_and_read(): void {
		$sources = self::sources();
		// The controls: the scan reads the code it is about, and finds the seams where they are.
		$this->assertArrayHasKey( 'src/Jobs/ExportJob.php', $sources );
		$this->assertArrayHasKey( 'wp-checkpoint.php', $sources );
		$this->assertSame( array_keys( self::HOME ), array_keys( self::counts( $sources ) ), 'the seams are found in the files that define them, and nowhere else' );
		$this->assertSame( array(), self::findings( $sources, self::HOME ) );
	}

	/**
	 * Each way of passing a seam from the plugin's code is found; a comment is not.
	 */
	public function test_each_use_of_a_seam_is_found(): void {
		$fine  = "<?php\n// FileScanStep::from_plan_in( \$d, 1, null, 2 ), PackStep::in_directories( \$d ), 'unit_entries' => 2\n/** after_judge */\n\$s = FileScanStep::from_plan( 1 );\n\$p = new PackStep();\n\$q = \$plan_in_directories;\n";
		$cases = array(
			'the scan on directories of its own'  => "<?php\n\$s = FileScanStep::from_plan_in( \$dirs, 1, null );\n",
			'a unit of its own'                   => "<?php\n\$s = new FileScanner( \$r, \$e, 8, 1, array( 'unit_entries' => 2 ) );\n",
			'the pack on directories of its own'  => "<?php\n\$p = PackStep::in_directories( \$dirs );\n",
			'as a callable'                       => "<?php\n\$p = call_user_func( array( PackStep::class, 'in_directories' ), \$dirs );\n",
			'the seam between judging and opening' => "<?php\n\$step->after_judge = \$fn;\n",
		);
		$this->assertSame( array(), self::findings( array( 'src/Jobs/ExportJob.php' => $fine ), array() ), 'comments and other names' );
		foreach ( $cases as $name => $source ) {
			$this->assertNotSame( array(), self::findings( array( 'src/Jobs/ExportJob.php' => $source ), array() ), $name );
		}
		// Where a seam is defined: as many times as HOME says, not one more; a HOME entry gone or without a reason.
		$home = array( 'src/Jobs/PackStep.php' => array( array( 'in_directories' => 1 ), 'defines it' ) );
		$def  = "<?php\nfinal class PackStep {\n\tpublic static function in_directories( callable \$d ) {}\n}\n";
		$this->assertSame( array(), self::findings( array( 'src/Jobs/PackStep.php' => $def ), $home ) );
		$this->assertNotSame( array(), self::findings( array( 'src/Jobs/PackStep.php' => $def . "\$x = self::in_directories( \$d );\n" ), $home ), 'one more than HOME says' );
		$this->assertNotSame( array(), self::findings( array(), $home ), 'in HOME and gone' );
		$this->assertNotSame( array(), self::findings( array( 'src/Jobs/PackStep.php' => $def ), array( 'src/Jobs/PackStep.php' => array( array( 'in_directories' => 1 ), ' ' ) ) ), 'no reason' );
	}
}
