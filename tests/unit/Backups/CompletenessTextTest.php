<?php

namespace WPCheckpoint\Tests\Unit\Backups;

use WPCheckpoint\Archive\Completeness;
use WPCheckpoint\Backups\CompletenessText;
use WPCheckpoint\Files\NotHeldKinds;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * What a backup's completeness says, in words: every reason code has words of its own (a code added without them
 * falls to the words for a code this version does not know, and fails here), and each reason is said as what it is.
 */
final class CompletenessTextTest extends TestCase {

	public function test_every_reason_code_has_words_of_its_own(): void {
		$unknown = CompletenessText::group( 'plugins', 'later-reason' );
		$this->assertStringContainsString( 'does not know', $unknown, 'the control: the words for a code this version does not know' );
		$none = CompletenessText::group( 'plugins', '' );
		$this->assertSame( 'the backup does not say what became of the plugins group', $none, 'none given (a group not read, or in a state of a later version): not called a reason this version does not know' );
		$this->assertNotSame( $unknown, $none );
		$seen = array();
		foreach ( ( new \ReflectionClass( Completeness::class ) )->getConstants() as $name => $code ) {
			if ( 0 !== strpos( $name, 'REASON_' ) ) {
				continue;
			}
			$text = CompletenessText::group( 'plugins', $code );
			$this->assertNotSame( $unknown, $text, $name . ' has no words of its own' );
			$this->assertStringContainsString( 'plugins', $text, $name );
			$this->assertNotContains( $text, $seen, $name . ' says what another code says' );
			$seen[] = $text;
		}
		$this->assertCount( count( Completeness::INCOMPLETE ), $seen, 'the control: every code was looked at' );
	}

	public function test_each_reason_a_backup_is_incomplete_is_said(): void {
		$this->assertSame(
			array(
				'3 files or directories could not be read',
				'1 file or directory was left out (a name a backup cannot hold, a path that is a content group\'s, or a file that changed or moved out of its directory while it was packed)',
				'the plugins group was refused: it is, or leads to, the WordPress directory or a directory that holds it',
				'the uploads group could not be read',
			),
			CompletenessText::reasons(
				array(
					'complete' => false,
					'unread'   => 3,
					'left_out' => 1,
					'not_held' => 7,
					'groups'   => array(
						'plugins' => Completeness::REASON_REFUSED_SITE,
						'uploads' => Completeness::REASON_CANNOT_BE_READ,
					),
				)
			)
		);
		$this->assertSame(
			array(),
			CompletenessText::reasons(
				array(
					'complete' => true,
					'unread'   => 0,
					'left_out' => 0,
					'not_held' => 7,
					'groups'   => array(),
				)
			),
			'entries the format does not hold are no reason'
		);
		$this->assertStringStartsWith( '7 entries are not in the backup', CompletenessText::not_held( 7 ) );
		// The kinds as the restore's question and summary say them (NotHeldKinds), device files among them.
		$this->assertStringContainsString( '(' . NotHeldKinds::text() . ')', CompletenessText::not_held( 7 ) );
		$this->assertStringContainsString( 'device files', NotHeldKinds::text() );
		$this->assertStringStartsWith( '1 entry is not in the backup', CompletenessText::not_held( 1 ) );
		$this->assertSame( '', CompletenessText::not_held( 0 ) );
	}
}
