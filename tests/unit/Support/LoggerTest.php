<?php

namespace WPCheckpoint\Tests\Unit\Support;

use WPCheckpoint\Support\Logger;
use WPCheckpoint\Support\Redactor;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class LoggerTest extends TestCase {

	/** @var string */
	private $dir;

	protected function set_up(): void {
		parent::set_up();
		$this->dir = sys_get_temp_dir() . '/wpcheckpoint-logger-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir, 0700, true );
	}

	protected function tear_down(): void {
		foreach ( glob( $this->dir . '/*' ) as $file ) {
			unlink( $file );
		}
		rmdir( $this->dir );
	}

	public function test_lines_are_rendered_and_redacted(): void {
		$logger = Logger::for_job( $this->dir, 'Export #12', \WPCheckpoint\Support\TextMask::redact_only( new Redactor( array( 'hunter2!' ) ) ) );
		$logger->info( 'Connecting as admin@example.com with hunter2!', array( 'note' => 'pw is hunter2!', 'kind' => 'a/b' ) );
		$logger->error( "multi\nline", array( 'password' => 'x' ) );

		$this->assertMatchesRegularExpression( '#[/\\\\]job-export-12-[0-9a-f]{8}\.log$#', $logger->path() );
		$lines = file( $logger->path(), FILE_IGNORE_NEW_LINES );
		$this->assertCount( 2, $lines );
		$this->assertMatchesRegularExpression( '/^\[\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\] INFO /', $lines[0] );
		$this->assertStringNotContainsString( 'hunter2!', $lines[0] );
		$this->assertStringContainsString( 'a***@example.com', $lines[0] );
		$this->assertStringContainsString( '"kind":"a/b"', $lines[0], 'slashes are not escaped' );
		$this->assertStringContainsString( 'ERROR multi line', $lines[1] );
		$this->assertStringContainsString( '"password":"[redacted]"', $lines[1] );
	}

	public function test_a_windows_path_in_the_context_is_masked_as_one_in_the_message_is(): void {
		$mask   = new \WPCheckpoint\Support\TextMask( new Redactor(), array( '{abspath}' => 'D:\\sites\\shop' ), array(), array( 'paths' => array(), 'coarse' => false, 'network_root' => '' ) );
		$logger = new Logger( $this->dir . '/x.log', $mask );
		$logger->info(
			'Reading D:\\sites\\shop\\wp-config.php for C:\\Users\\dave\\notes.txt',
			array(
				'file'  => 'D:\\sites\\shop\\wp-content\\uploads\\a.jpg',
				'other' => 'C:\\Users\\dave\\Documents\\b.txt',
				'kind'  => 'kept',
			)
		);
		$line = (string) file_get_contents( $logger->path() );
		// The control: the message, where the path stands as it is, is masked.
		$this->assertStringContainsString( 'Reading {abspath}\\wp-config.php for C:\\Users\\***\\notes.txt', $line );
		// The context holds each backslash doubled (JSON).
		$this->assertStringContainsString( '"file":"{abspath}\\\\wp-content\\\\uploads\\\\a.jpg"', $line );
		$this->assertStringContainsString( '"other":"C:\\\\Users\\\\***\\\\Documents\\\\b.txt"', $line );
		$this->assertStringContainsString( '"kind":"kept"', $line );
		$this->assertStringNotContainsString( 'dave', $line );
		$this->assertStringNotContainsString( 'sites', $line );
	}

	public function test_invalid_utf8_in_context_and_message_is_scrubbed_not_dropped(): void {
		$logger = new Logger( $this->dir . '/x.log', \WPCheckpoint\Support\TextMask::redact_only( new Redactor( array( 'Hunter2!x' ) ) ) );
		$logger->info( "bad \xFF message pw=Hunter2!x", array( 'blob' => "\xB1\x31", 'nested' => array( "k\xFE" => "v\xD6\xD0" ), 'ok' => 1 ) );
		$line = (string) file_get_contents( $logger->path() );
		$this->assertStringContainsString( '"ok":1', $line );
		$this->assertStringContainsString( '"blob":"' . \WPCheckpoint\Support\Utf8::REPLACEMENT . '1"', $line, 'value kept, invalid byte replaced' );
		$this->assertStringContainsString( '"k' . \WPCheckpoint\Support\Utf8::REPLACEMENT . '":"v' . \WPCheckpoint\Support\Utf8::REPLACEMENT . \WPCheckpoint\Support\Utf8::REPLACEMENT . '"', $line );
		$this->assertStringNotContainsString( 'null', $line, 'nothing was dropped by JSON_PARTIAL_OUTPUT_ON_ERROR' );
		$this->assertStringNotContainsString( 'Hunter2!x', $line );
		$this->assertStringNotContainsString( "\xB1\x31", $line );
		$this->assertSame( 1, preg_match( '//u', $line ) );
	}

	public function test_an_unencodable_context_is_replaced_by_its_key_list_and_the_line_is_written(): void {
		$logger = new Logger( $this->dir . '/x.log', \WPCheckpoint\Support\TextMask::redact_only( new Redactor() ) );
		$logger->info( 'bad', array( 'blob' => fopen( 'php://memory', 'r' ), 'ok' => 1 ) );
		$line = (string) file_get_contents( $logger->path() );
		$this->assertStringContainsString( 'INFO bad {"_unencodable_keys":["blob","ok"]}', $line, 'no partial encoding: the whole context is replaced by fixed text' );
		$this->assertStringNotContainsString( 'null', $line );
	}

	public function test_size_cap_writes_marker_and_stops(): void {
		$logger = new Logger( $this->dir . '/cap.log', \WPCheckpoint\Support\TextMask::redact_only( new Redactor() ), 300 );
		for ( $i = 0; $i < 20; $i++ ) {
			$logger->info( str_repeat( 'x', 50 ) );
		}
		$content = file_get_contents( $logger->path() );
		$this->assertLessThanOrEqual( 300 + 120, strlen( $content ) );
		$this->assertStringContainsString( 'Log size limit reached', $content );
		$this->assertSame( 1, substr_count( $content, 'Log size limit reached' ) );
	}

	public function test_logger_has_a_single_write_path_after_the_mask(): void {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/src/Support/Logger.php' );
		$this->assertSame( 1, preg_match_all( '/\bfwrite\s*\(/', $source ), 'exactly one fwrite() in Logger' );
		$this->assertSame( 0, preg_match_all( '/\bfile_put_contents\s*\(/', $source ) );
		$mask_pos  = strpos( $source, '$this->mask->clean(' );
		$write_pos = strpos( $source, 'fwrite(' );
		$this->assertNotFalse( $mask_pos );
		$this->assertLessThan( $write_pos, $mask_pos, 'the mask (redaction included) comes before the write' );
		$this->assertSame( 1, preg_match_all( '/private function write\(/', $source ), 'write() is private' );
	}
}
