<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;
use WPCheckpoint\Tests\Fixtures\Sandbox;

/**
 * bin/wp-versions.php, which works out the WordPress versions the integration suite runs on from what
 * api.wordpress.org says: the newest branch and the two before it, the newest version of each. Run on answers kept
 * in files (one as the API gave it on 2026-12-10, the others made here); nothing here asks the network. An answer
 * that does not say what is asked ends the script with status 3 and nothing on standard output: no version stands in.
 */
final class WpVersionsTest extends TestCase {

	private const RECORDED = '/Fixtures/WpVersions/version-check-2026-12-10.json';

	/** @var string */
	private $sandbox = '';

	protected function setUp(): void {
		parent::setUp();
		$this->sandbox = Sandbox::make( 'wp-versions' );
	}

	protected function tearDown(): void {
		if ( '' !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tearDown();
	}

	/**
	 * Run the script.
	 *
	 * @param string[] $args Its arguments.
	 * @return array{0: int, 1: string, 2: string} Status, standard output, standard error.
	 */
	private function run_script( array $args ): array {
		$pipes   = array();
		$process = proc_open(
			array_merge( array( PHP_BINARY, dirname( __DIR__, 3 ) . '/bin/wp-versions.php' ), $args ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$this->sandbox
		);
		$this->assertIsResource( $process );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		return array( proc_close( $process ), $out, $err );
	}

	/**
	 * An answer of the API's shape, in a file.
	 *
	 * @param array<int, array{0: string, 1: string, 2?: string|null}> $offers Response, version, the PHP asked for (null: not said).
	 * @return string The file.
	 */
	private function answer( array $offers ): string {
		$list = array();
		foreach ( $offers as $offer ) {
			$entry = array(
				'response' => $offer[0],
				'version'  => $offer[1],
			);
			if ( ! array_key_exists( 2, $offer ) ) {
				$entry['php_version'] = '7.4';
			} elseif ( null !== $offer[2] ) {
				$entry['php_version'] = $offer[2];
			}
			$list[] = $entry;
		}
		$file = $this->sandbox . '/answer-' . count( (array) scandir( $this->sandbox ) ) . '.json';
		file_put_contents( $file, (string) json_encode( array( 'offers' => $list ) ) );
		return $file;
	}

	private static function recorded(): string {
		return dirname( __DIR__, 2 ) . self::RECORDED;
	}

	public function test_the_recorded_answer_gives_the_newest_branch_and_the_two_before_it(): void {
		list( $status, $out, $err ) = $this->run_script( array( '--from', self::recorded(), 'list' ) );
		$this->assertSame( 0, $status, $err );
		$this->assertSame( "n 7.2 7.2 PHP 7.4\nn-1 7.1 7.1.5 PHP 7.4\nn-2 7.0 7.0.9 PHP 7.4\n", $out );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}> Position, version, branch.
	 */
	public function positions(): array {
		return array(
			'n'   => array( 'n', '7.2', '7.2' ),
			'n-1' => array( 'n-1', '7.1.5', '7.1' ),
			'n-2' => array( 'n-2', '7.0.9', '7.0' ),
		);
	}

	/**
	 * @dataProvider positions
	 *
	 * @param string $position Position.
	 * @param string $version  Its version in the recorded answer.
	 * @param string $branch   Its branch.
	 */
	public function test_a_position_is_given_as_the_lines_a_job_puts_in_its_environment( string $position, string $version, string $branch ): void {
		list( $status, $out, $err ) = $this->run_script( array( '--from', self::recorded(), 'env', $position, '--php', '7.4' ) );
		$this->assertSame( 0, $status, $err );
		$this->assertSame( "WP_ENV_CORE=https://wordpress.org/wordpress-$version.zip\nWPCHECKPOINT_WP_VERSION=$version\nWPCHECKPOINT_WP_BRANCH=$branch\n", $out );
	}

	public function test_the_branches_are_counted_as_wordpress_numbers_them(): void {
		$across = $this->answer( array( array( 'upgrade', '8.0.1' ), array( 'autoupdate', '7.9.3' ), array( 'autoupdate', '7.8' ), array( 'autoupdate', '7.7.9' ) ) );
		list( $status, $out, $err ) = $this->run_script( array( '--from', $across, 'list' ) );
		$this->assertSame( 0, $status, $err );
		$this->assertSame( "n 8.0 8.0.1 PHP 7.4\nn-1 7.9 7.9.3 PHP 7.4\nn-2 7.8 7.8 PHP 7.4\n", $out );

		$second = $this->answer( array( array( 'upgrade', '7.1' ), array( 'autoupdate', '7.0.2' ), array( 'autoupdate', '6.9.12' ), array( 'autoupdate', '6.8.1' ) ) );
		list( $status, $out, $err ) = $this->run_script( array( '--from', $second, 'list' ) );
		$this->assertSame( 0, $status, $err );
		$this->assertSame( "n 7.1 7.1 PHP 7.4\nn-1 7.0 7.0.2 PHP 7.4\nn-2 6.9 6.9.12 PHP 7.4\n", $out );
	}

	public function test_the_newest_version_of_a_branch_is_chosen_by_number_and_whatever_the_order(): void {
		$file = $this->answer(
			array(
				array( 'autoupdate', '7.1.9' ),
				array( 'autoupdate', '7.0.2' ),
				array( 'upgrade', '7.2.1' ),
				array( 'autoupdate', '7.1.10' ),
				array( 'autoupdate', '7.2.1' ),
				array( 'autoupdate', '7.1.2' ),
				array( 'autoupdate', '7.0.11' ),
				array( 'autoupdate', '7.3-RC1' ), // Not a release, and not the upgrade: not looked at.
			)
		);
		list( $status, $out, $err ) = $this->run_script( array( '--from', $file, 'list' ) );
		$this->assertSame( 0, $status, $err );
		$this->assertSame( "n 7.2 7.2.1 PHP 7.4\nn-1 7.1 7.1.10 PHP 7.4\nn-2 7.0 7.0.11 PHP 7.4\n", $out );
	}

	/**
	 * @return array<string, array{0: array<int, array<int, string>>|string, 1: string}> The offers (or the file's text), words of the reason.
	 */
	public function answers_that_do_not_say(): array {
		$rest = array( array( 'autoupdate', '7.1.5' ), array( 'autoupdate', '7.0.9' ) );
		return array(
			'not JSON'                            => array( '<html>Service Unavailable</html>', 'is not a list of WordPress\'s offers' ),
			'JSON without offers'                 => array( '{"translations":[]}', 'is not a list of WordPress\'s offers' ),
			'an empty file'                       => array( '', 'is not a list of WordPress\'s offers' ),
			'no offers'                           => array( array(), 'offers no version as the upgrade' ),
			'no upgrade among the offers'         => array( array_merge( array( array( 'autoupdate', '7.2' ) ), $rest ), 'offers no version as the upgrade' ),
			'the upgrade is not a release'        => array( array_merge( array( array( 'upgrade', '7.3-RC1' ) ), $rest ), 'is not a release\'s' ),
			'the upgrade has more after it'       => array( array_merge( array( array( 'upgrade', "7.2\n" ) ), $rest ), 'is not a release\'s' ),
			'upgrades of two branches'            => array( array_merge( array( array( 'upgrade', '7.2' ), array( 'upgrade', '7.1.5' ) ), $rest ), 'more than one branch as the upgrade' ),
			'the branch before is not offered'    => array( array( array( 'upgrade', '7.2' ), array( 'autoupdate', '7.0.9' ), array( 'autoupdate', '6.9.12' ) ), 'offers no version of WordPress 7.1 (n-1)' ),
			'the one before that is not offered'  => array( array( array( 'upgrade', '7.2' ), array( 'autoupdate', '7.1.5' ), array( 'autoupdate', '6.9.12' ) ), 'offers no version of WordPress 7.0 (n-2)' ),
			'a branch this counting does not know' => array( array( array( 'upgrade', '7.12' ), array( 'autoupdate', '7.11.1' ), array( 'autoupdate', '7.10.1' ) ), 'The branch before WordPress 7.12 cannot be told' ),
		);
	}

	/**
	 * @dataProvider answers_that_do_not_say
	 *
	 * @param array<int, array<int, string>>|string $offers   The offers, or the file's text.
	 * @param string                                $expected Words of the reason.
	 */
	public function test_an_answer_that_does_not_say_the_versions_ends_the_script_and_no_version_is_printed( $offers, string $expected ): void {
		if ( is_string( $offers ) ) {
			$file = $this->sandbox . '/answer.txt';
			file_put_contents( $file, $offers );
		} else {
			$file = $this->answer( $offers );
		}
		foreach ( array( array( 'list' ), array( 'env', 'n' ), array( 'env', 'n-2', '--php', '7.4' ), array( 'requires', dirname( __DIR__, 3 ) . '/readme.txt' ) ) as $command ) {
			list( $status, $out, $err ) = $this->run_script( array_merge( array( '--from', $file ), $command ) );
			$this->assertSame( 3, $status, implode( ' ', $command ) . ': ' . $err );
			$this->assertSame( '', $out, implode( ' ', $command ) );
			$this->assertStringContainsString( $expected, $err );
		}
	}

	public function test_an_answer_that_is_not_there_ends_the_script_and_no_version_is_printed(): void {
		list( $status, $out, $err ) = $this->run_script( array( '--from', $this->sandbox . '/none.json', 'env', 'n-1' ) );
		$this->assertSame( 3, $status, $err );
		$this->assertSame( '', $out );
		$this->assertStringContainsString( 'could not be read from', $err );

		// The control: the same call with an answer that is there.
		list( $status, $out ) = $this->run_script( array( '--from', self::recorded(), 'env', 'n-1' ) );
		$this->assertSame( 0, $status );
		$this->assertStringContainsString( 'WP_ENV_CORE=', $out );
	}

	public function test_a_version_that_asks_for_a_newer_php_than_the_jobs_is_refused(): void {
		$file = $this->answer( array( array( 'upgrade', '8.2', '8.1' ), array( 'autoupdate', '8.1.3', '8.0' ), array( 'autoupdate', '8.0.9', '7.4.33' ), array( 'autoupdate', '7.9.9', null ) ) );

		list( $status, $out, $err ) = $this->run_script( array( '--from', $file, 'env', 'n-1', '--php', '7.4' ) );
		$this->assertSame( 3, $status, $err );
		$this->assertSame( '', $out );
		$this->assertStringContainsString( 'WordPress 8.1.3 (n-1) asks for PHP 8.0, and this is to run on PHP 7.4.', $err );

		// The same PHP, a newer one, and a patch version asked for of the same X.Y: it runs there.
		foreach ( array( array( 'n-1', '8.0' ), array( 'n-1', '8.3' ), array( 'n-2', '7.4' ), array( 'n', '8.10' ) ) as $case ) {
			list( $status, $out, $err ) = $this->run_script( array( '--from', $file, 'env', $case[0], '--php', $case[1] ) );
			$this->assertSame( 0, $status, implode( ' on ', $case ) . ': ' . $err );
			$this->assertStringContainsString( 'WP_ENV_CORE=https://wordpress.org/wordpress-', $out );
		}

		// Without --php nothing is asked of it.
		list( $status, , $err ) = $this->run_script( array( '--from', $file, 'env', 'n-1' ) );
		$this->assertSame( 0, $status, $err );

		// A version whose PHP the answer does not say cannot be judged.
		$unsaid = $this->answer( array( array( 'upgrade', '8.2', null ), array( 'autoupdate', '8.1.3' ), array( 'autoupdate', '8.0.9' ) ) );
		list( $status, $out, $err ) = $this->run_script( array( '--from', $unsaid, 'env', 'n', '--php', '8.3' ) );
		$this->assertSame( 3, $status, $err );
		$this->assertSame( '', $out );
		$this->assertStringContainsString( 'does not say which PHP WordPress 8.2 asks for', $err );
	}

	/**
	 * A file with a "Requires at least" line, as the plugin's main file or its readme has it.
	 *
	 * @param string $name Its name.
	 * @param string $line The line, or '' for none.
	 * @return string The file.
	 */
	private function declaring( string $name, string $line ): string {
		$file = $this->sandbox . '/' . $name;
		file_put_contents( $file, "<?php\n/**\n * Plugin Name: Stand-in\n" . ( '' === $line ? '' : $line . "\n" ) . " * Requires PHP:      7.4\n */\n" );
		return $file;
	}

	public function test_requires_at_least_is_compared_with_the_oldest_branch_the_suite_runs_on(): void {
		$header = $this->declaring( 'plugin.php', ' * Requires at least: 7.0' );
		$readme = $this->declaring( 'readme.txt', 'Requires at least: 7.0' );
		list( $status, $out, $err ) = $this->run_script( array( '--from', self::recorded(), 'requires', $header, $readme ) );
		$this->assertSame( 0, $status, $err );
		$this->assertSame( "plugin.php: Requires at least 7.0, the oldest WordPress the suite runs on.\nreadme.txt: Requires at least 7.0, the oldest WordPress the suite runs on.\n", $out );

		// One of the two says another version: said of that file, and the status is 1, whichever of them it is.
		$older = $this->declaring( 'older.txt', "Requires at least: 6.9\r" );
		$newer = $this->declaring( 'newer.php', ' * Requires at least: 7.1' );
		foreach ( array( array( $older, $readme, 'older.txt', '6.9' ), array( $header, $newer, 'newer.php', '7.1' ), array( $header, $this->declaring( 'patch.txt', 'Requires at least: 7.0.9' ), 'patch.txt', '7.0.9' ) ) as $case ) {
			list( $status, $out, $err ) = $this->run_script( array( '--from', self::recorded(), 'requires', $case[0], $case[1] ) );
			$this->assertSame( 1, $status, $err );
			$this->assertStringContainsString( $case[2] . ': Requires at least ' . $case[3] . ', and the oldest WordPress the suite runs on (N-2) is 7.0.', $out );
			$this->assertSame( 1, substr_count( $out, 'and the oldest' ) );
		}

		// The branch compared with moves with the answer.
		$next = $this->answer( array( array( 'upgrade', '7.3' ), array( 'autoupdate', '7.2.4' ), array( 'autoupdate', '7.1.9' ) ) );
		list( $status, $out ) = $this->run_script( array( '--from', $next, 'requires', $header ) );
		$this->assertSame( 1, $status );
		$this->assertStringContainsString( '(N-2) is 7.1.', $out );
	}

	public function test_a_file_that_does_not_say_what_it_requires_cannot_be_compared(): void {
		foreach ( array( $this->declaring( 'none.php', '' ), $this->declaring( 'empty.php', ' * Requires at least:' ), $this->sandbox . '/not-there.php' ) as $file ) {
			list( $status, $out, $err ) = $this->run_script( array( '--from', self::recorded(), 'requires', $this->declaring( 'plugin.php', ' * Requires at least: 7.0' ), $file ) );
			$this->assertSame( 3, $status, $err );
			$this->assertSame( '', $out );
			$this->assertStringContainsString( '"Requires at least" could not be read from', $err );
		}
	}

	public function test_the_plugins_own_two_declarations_are_found_and_say_the_same(): void {
		$root = dirname( __DIR__, 3 );
		list( $status, $out, $err ) = $this->run_script( array( '--from', self::recorded(), 'requires', $root . '/wp-checkpoint.php', $root . '/readme.txt' ) );
		$this->assertContains( $status, array( 0, 1 ), $err ); // Which of the two depends on the day the answer was recorded.
		$this->assertSame( 1, preg_match( '/^wp-checkpoint\.php: Requires at least (\d+\.\d+)[,.].*\nreadme\.txt: Requires at least (\d+\.\d+)[,.]/', $out, $found ), $out );
		$this->assertSame( $found[1], $found[2] );
	}

	/**
	 * @return array<string, array{0: string[]}>
	 */
	public function calls_not_understood(): array {
		return array(
			'nothing'                  => array( array() ),
			'another command'          => array( array( 'newest' ) ),
			'list with more'           => array( array( 'list', 'n' ) ),
			'env without a position'   => array( array( 'env' ) ),
			'env with another one'     => array( array( 'env', 'n-3' ) ),
			'env with a version'       => array( array( 'env', '7.1' ) ),
			'--php without a value'    => array( array( 'env', 'n', '--php' ) ),
			'--php with a patch'       => array( array( 'env', 'n', '--php', '7.4.33' ) ),
			'something after position' => array( array( 'env', 'n', '7.4' ) ),
			'requires without a file'  => array( array( 'requires' ) ),
		);
	}

	/**
	 * @dataProvider calls_not_understood
	 *
	 * @param string[] $args The call.
	 */
	public function test_a_call_it_does_not_understand_prints_no_version( array $args ): void {
		list( $status, $out, $err ) = $this->run_script( array_merge( array( '--from', self::recorded() ), $args ) );
		$this->assertSame( 2, $status, $err );
		$this->assertSame( '', $out );
	}

	public function test_the_script_names_no_version_of_its_own(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/bin/wp-versions.php' );
		$code   = '';
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$code .= is_array( $token ) ? $token[1] : $token;
		}
		// The control: the scan reads the code (the API's own version is in the address it asks).
		$this->assertStringContainsString( 'version-check/1.7/', $code );
		$this->assertSame( 0, preg_match( '/[\'"](?:wordpress-)?\d+\.\d+(?:\.\d+)?(?:\.zip)?[\'"]/', $code ), 'a version written in the script' );
	}
}
