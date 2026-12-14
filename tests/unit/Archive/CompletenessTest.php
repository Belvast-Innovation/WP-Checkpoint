<?php

namespace WPCheckpoint\Tests\Unit\Archive;

use WPCheckpoint\Archive\Completeness;
use WPCheckpoint\Archive\Manifest;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Whether a backup is complete follows from its manifest (Completeness::of()), and the reason codes of a group not
 * read are placed in one table: every code is listed here, and a code added without being placed fails.
 */
final class CompletenessTest extends TestCase {

	private const FIXTURES = __DIR__ . '/../../Fixtures/Manifest';

	/**
	 * The REASON_ constants of Completeness, name => code.
	 *
	 * @return array<string, string>
	 */
	private static function codes(): array {
		$out = array();
		foreach ( ( new \ReflectionClass( Completeness::class ) )->getConstants() as $name => $value ) {
			if ( 0 === strpos( $name, 'REASON_' ) ) {
				$out[ $name ] = $value;
			}
		}
		return $out;
	}

	public function test_every_reason_code_is_placed_and_every_placed_code_is_one(): void {
		$codes = self::codes();
		$this->assertCount( 9, $codes, 'the control: the codes are found (a new one changes this number, and is placed below)' );
		foreach ( $codes as $name => $code ) {
			$this->assertArrayHasKey( $code, Completeness::INCOMPLETE, $name . ' is not placed: whether a group not read for it makes a backup incomplete is not said' );
			$this->assertMatchesRegularExpression( '/\A[a-z][a-z0-9-]{0,31}\z/', $code, $name . ' has the shape the manifest reads' );
		}
		$this->assertSame( array(), array_diff( array_keys( Completeness::INCOMPLETE ), array_values( $codes ) ), 'nothing placed that is not a code' );
		$this->assertSame(
			array( 'cannot-be-read', 'not-a-directory', 'refused-site', 'refused-root', 'refused-storage', 'refused-content', 'refused-site-unknown', 'kept-changing' ),
			array_keys( array_filter( Completeness::INCOMPLETE ) ),
			'the codes that make a backup incomplete, as decided: all but a group backed up as part of another'
		);
	}

	public function test_a_reason_code_is_spelled_only_in_completeness(): void {
		$src   = dirname( __DIR__, 3 ) . '/src';
		$found = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src, \FilesystemIterator::SKIP_DOTS ) );
		$seen  = 0;
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			foreach ( token_get_all( (string) file_get_contents( $file->getPathname() ) ) as $token ) {
				if ( ! is_array( $token ) || T_CONSTANT_ENCAPSED_STRING !== $token[0] ) {
					continue;
				}
				$literal = substr( $token[1], 1, -1 );
				if ( in_array( $literal, self::codes(), true ) ) {
					if ( 'Completeness.php' === $file->getFilename() ) {
						++$seen;
					} else {
						$found[] = $file->getFilename() . ': ' . $literal;
					}
				}
			}
		}
		$this->assertSame( count( self::codes() ), $seen, 'the control: the scan finds the codes where they are spelled' );
		$this->assertSame( array(), $found, 'a reason code is named by its constant: one spelled elsewhere is not placed' );
	}

	public function test_a_code_this_version_does_not_know_or_none_counts(): void {
		$this->assertTrue( Completeness::counts( 'later-reason' ) );
		$this->assertTrue( Completeness::counts( '' ) );
		$this->assertFalse( Completeness::counts( Completeness::REASON_MERGED ), 'the control: a known code that does not count' );
	}

	/**
	 * A manifest from group_states_of_each_kind.json (themes not read, mu-plugins absent) with changes.
	 *
	 * @param array<string, mixed> $files Keys of files to set.
	 * @param array<string, mixed> $themes Keys of files.groups.themes to set.
	 * @return Manifest
	 */
	private function manifest( array $files, array $themes = array() ): Manifest {
		$base                               = json_decode( (string) file_get_contents( self::FIXTURES . '/valid/group_states_of_each_kind.json' ), true );
		$base['files']                      = array_replace( $base['files'], $files );
		$base['files']['groups']['themes'] = array_replace( $base['files']['groups']['themes'], $themes );
		return Manifest::from_json( (string) json_encode( $base ) );
	}

	public function test_what_a_manifest_says_of_its_completeness(): void {
		$none = array(
			'count' => 0,
			'paths' => array(),
			'more'  => 0,
		);
		$some = array(
			'count' => 2,
			'paths' => array( 'wp-content/x' ),
			'more'  => 1,
		);
		// Written before files.unread was: not known.
		$this->assertNull( Completeness::of( $this->manifest( array(), array( 'reason' => 'cannot-be-read' ) ) ) );

		$complete = Completeness::of( $this->manifest( array( 'unread' => $none, 'left_out' => $none, 'not_held' => $some ), array( 'reason' => 'merged' ) ) );
		$this->assertSame(
			array(
				'complete' => true,
				'unread'   => 0,
				'left_out' => 0,
				'not_held' => 2,
				'groups'   => array(),
			),
			$complete,
			'entries the format does not hold and a group backed up as part of another leave a backup complete'
		);

		$this->assertFalse( Completeness::of( $this->manifest( array( 'unread' => $some ), array( 'reason' => 'merged' ) ) )['complete'], 'entries not read' );
		$left = Completeness::of( $this->manifest( array( 'unread' => $none, 'left_out' => $some ), array( 'reason' => 'merged' ) ) );
		$this->assertFalse( $left['complete'], 'entries left out' );
		$this->assertSame( 2, $left['left_out'] );
		foreach ( array_keys( array_filter( Completeness::INCOMPLETE ) ) as $code ) {
			$of = Completeness::of( $this->manifest( array( 'unread' => $none ), array( 'reason' => $code ) ) );
			$this->assertFalse( $of['complete'], $code );
			$this->assertSame( array( 'themes' => $code ), $of['groups'], $code );
		}
		$this->assertSame( array( 'themes' => 'later-reason' ), Completeness::of( $this->manifest( array( 'unread' => $none ), array( 'reason' => 'later-reason' ) ) )['groups'], 'a code of a later version' );
		$this->assertSame( array( 'themes' => '' ), Completeness::of( $this->manifest( array( 'unread' => $none ) ) )['groups'], 'a group not read with no reason given' );
		$this->assertSame( array( 'themes' => '' ), Completeness::of( $this->manifest( array( 'unread' => $none ), array( 'state' => 'later-state' ) ) )['groups'], 'a group in a state of a later version, with no reason: counted (a review finding)' );
		$this->assertTrue( Completeness::of( $this->manifest( array( 'unread' => $none ), array( 'state' => 'later-state', 'reason' => 'merged' ) ) )['complete'], 'the control: with a reason that does not count, not' );
		$this->assertTrue( Completeness::of( $this->manifest( array( 'unread' => $none ), array( 'state' => 'listed', 'count' => 0 ) ) )['complete'], 'the control: with every group read, nothing missing' );
	}
}
