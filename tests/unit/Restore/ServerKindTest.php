<?php

namespace WPCheckpoint\Tests\Unit\Restore;

use WPCheckpoint\Restore\Refused;
use WPCheckpoint\Restore\ServerKind;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Which versioned comments a server runs, from its description of itself.
 * The same table is compared with the real servers by
 * tests/Fixtures/Restore/versioned-comments.php in CI.
 */
final class ServerKindTest extends TestCase {

	/**
	 * @return array<string, array{0: string, 1: bool, 2: int|null, 3: bool}>
	 */
	public function decisions(): array {
		return array(
			'MySQL 8.4, an old feature'             => array( '8.4.3', false, 50100, true ),
			'MySQL 8.4, its own version'            => array( '8.4.3', false, 80403, true ),
			'MySQL 8.4, a later patch'              => array( '8.4.3', false, 80404, false ),
			'MySQL 8.4, never'                      => array( '8.4.3', false, 99999, false ),
			'MySQL 8.4, a MariaDB number'           => array( '8.4.3', false, 100301, false ),
			'MySQL 8.4, MariaDB\'s form'            => array( '8.4.3', true, 100100, false ),
			'MySQL 8.4, MariaDB\'s form, no number' => array( '8.4.3', true, null, false ),
			'MySQL 8.4, no number'                  => array( '8.4.3', false, null, true ),
			'MySQL 5.7, a feature of 8.0'           => array( '5.7.44-log', false, 80023, false ),
			'MySQL 5.7, a feature of 5.1'           => array( '5.7.44-log', false, 50100, true ),
			'MySQL 8.0 with a suffix'               => array( '8.0.36-28', false, 80023, true ),
			'MariaDB 10.6, a feature of 5.1'        => array( '10.6.21-MariaDB-ubu2004', false, 50100, true ),
			'MariaDB 10.6, the last it shares'      => array( '10.6.21-MariaDB-ubu2004', false, 50699, true ),
			'MariaDB 10.6, MySQL 5.7'               => array( '10.6.21-MariaDB-ubu2004', false, 50700, false ),
			'MariaDB 10.6, MySQL 8.0'               => array( '10.6.21-MariaDB-ubu2004', false, 80023, false ),
			'MariaDB 10.6, the last it skips'       => array( '10.6.21-MariaDB-ubu2004', false, 99999, false ),
			'MariaDB 10.6, its own numbers'         => array( '10.6.21-MariaDB-ubu2004', false, 100301, true ),
			'MariaDB 10.6, a later MariaDB'         => array( '10.6.21-MariaDB-ubu2004', false, 110400, false ),
			'MariaDB 10.6, its form'                => array( '10.6.21-MariaDB-ubu2004', true, 100100, true ),
			'MariaDB 10.6, its form, later'         => array( '10.6.21-MariaDB-ubu2004', true, 999999, false ),
			'MariaDB 10.6, its form, 5.7 to 9.9'    => array( '10.6.21-MariaDB-ubu2004', true, 50700, true ),
			'MariaDB 10.6, its form, no number'     => array( '10.6.21-MariaDB-ubu2004', true, null, true ),
			'MariaDB as older clients are told'     => array( '5.5.5-10.11.6-MariaDB-log', false, 100301, true ),
			'MariaDB as older clients are told, 2'  => array( '5.5.5-10.11.6-MariaDB-log', false, 101107, false ),
			'MariaDB 12'                            => array( '12.3.4-MariaDB', false, 120304, true ),
		);
	}

	/**
	 * @dataProvider decisions
	 *
	 * @param int|null $version The comment's number.
	 */
	public function test_it_decides_as_the_server_does( string $info, bool $mariadb_only, $version, bool $runs ): void {
		$this->assertSame( $runs, ServerKind::from_info( $info )->runs( $mariadb_only, $version ) );
	}

	public function test_a_description_without_a_version_decides_nothing_that_needs_one(): void {
		foreach ( array( '', 'unknown', 'MariaDB', 'v8.0.1', '8.0' ) as $info ) {
			$server = ServerKind::from_info( $info );
			$this->assertTrue( $server->runs( false, null ), $info . ': no number, nothing to compare' );
			try {
				$server->runs( false, 50100 );
				$this->fail( $info );
			} catch ( Refused $e ) {
				$this->assertStringContainsString( 'could not be read', $e->getMessage() );
			}
		}
		$this->assertTrue( ServerKind::from_info( '8.0.36' )->runs( false, 50100 ), 'the control: a description with a version decides' );
		$this->assertFalse( ServerKind::from_info( 'unknown' )->runs( true, 100100 ), 'not MariaDB: its form is a comment whatever the version' );
	}
}
