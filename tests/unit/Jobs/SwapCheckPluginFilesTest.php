<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use WPCheckpoint\Jobs\SwapCheckStep;
use WPCheckpoint\Jobs\TransientFailure;
use WPCheckpoint\Tests\Fixtures\Permissions;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The swap check lists the running plugin's files again to see that they are the ones staged
 * (SwapCheckStep::files_under()). A directory of it that cannot be read now is not a directory without files: the
 * check cannot be made, it says which directory, and it is tried again (never "updated", never passed).
 */
final class SwapCheckPluginFilesTest extends TestCase {

	/** @var string */
	private $root = '';

	/** @var string[] */
	private $closed = array();

	protected function set_up(): void {
		parent::set_up();
		$this->root   = Sandbox::make( 'swap-plugin-files' );
		$this->closed = array();
	}

	protected function tear_down(): void {
		foreach ( $this->closed as $dir ) {
			@chmod( $dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- may be gone.
		}
		if ( '' !== $this->root ) {
			Sandbox::remove( $this->root );
		}
		parent::tear_down();
	}

	/**
	 * @return string[]|null
	 */
	private function files_under( string $root ) {
		$method = new \ReflectionMethod( SwapCheckStep::class, 'files_under' );
		$method->setAccessible( true );
		return $method->invoke( null, $root, 1000 );
	}

	/**
	 * @return array<string, array{int}>
	 */
	public static function closed_modes(): array {
		return array(
			'cannot be listed (0311)'  => array( 0311 ),
			'cannot be entered (0644)' => array( 0644 ),
		);
	}

	/**
	 * @dataProvider closed_modes
	 */
	public function test_a_directory_of_the_plugin_that_cannot_be_read_is_named_and_the_check_is_retried( int $mode ): void {
		Permissions::require_enforced();
		$plugin = $this->root . '/wp-checkpoint';
		mkdir( $plugin . '/src/inner/deeper', 0700, true );
		file_put_contents( $plugin . '/readme.txt', 'r' );
		file_put_contents( $plugin . '/src/inner/part.php', 'p' );
		file_put_contents( $plugin . '/src/inner/deeper/more.php', 'm' );
		$this->assertSame( array( 'readme.txt', 'src/inner/deeper/more.php', 'src/inner/part.php' ), $this->files_under( $plugin ), 'the control: every file, read' );

		$this->closed[] = $plugin . '/src/inner';
		chmod( $plugin . '/src/inner', $mode );
		try {
			$listed = $this->files_under( $plugin );
			$this->fail( 'not a plugin without those files: ' . json_encode( $listed ) );
		} catch ( TransientFailure $e ) {
			$this->assertSame( 'The directory wp-checkpoint/src/inner of WP Checkpoint cannot be read now (it cannot be listed, or what it holds cannot be looked at), so whether its files are the ones staged cannot be checked.', $e->getMessage() );
		}
	}
}
