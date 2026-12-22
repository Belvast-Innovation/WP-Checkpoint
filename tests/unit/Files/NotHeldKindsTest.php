<?php

namespace WPCheckpoint\Tests\Unit\Files;

use WPCheckpoint\Files\NotHeldKinds;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The kinds of entry a backup does not hold are said one way (NotHeldKinds): the translatable text and the English
 * one are the same (with the unit tests' stand-in, which returns the text), they name each kind the file scan puts
 * in files.not_held, and every place that names the kinds takes them from here.
 */
final class NotHeldKindsTest extends TestCase {

	public function test_the_english_text_is_the_translatable_one_and_names_each_kind(): void {
		$this->assertSame( NotHeldKinds::ENGLISH, NotHeldKinds::text() );
		foreach ( array( 'links', 'directory junctions', 'FIFOs', 'sockets', 'device files', 'directories that resolve to another place' ) as $kind ) {
			$this->assertStringContainsString( $kind, NotHeldKinds::ENGLISH );
		}
	}

	public function test_no_other_place_in_the_plugin_lists_the_kinds_itself(): void {
		$root  = dirname( __DIR__, 3 );
		$found = array();
		$seen  = 0;
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( '.php' !== substr( (string) $file, -4 ) ) {
				continue;
			}
			foreach ( token_get_all( (string) file_get_contents( (string) $file ) ) as $token ) {
				// In a string only (a comment may say what the kinds are).
				if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] && 1 === preg_match( '/FIFO/i', $token[1] ) ) {
					++$seen;
					if ( false === strpos( (string) $file, 'NotHeldKinds.php' ) && false === strpos( (string) $file, 'ZipFormat.php' ) ) {
						$found[] = substr( (string) $file, strlen( $root ) + 1 ) . ':' . $token[2];
					}
				}
			}
		}
		$this->assertSame( 3, $seen, 'the control: the scan finds the two texts here and ZipFormat\'s name of the file type' );
		$this->assertSame( array(), $found, 'the kinds listed elsewhere than in NotHeldKinds' );
	}
}
