<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use WPCheckpoint\Tests\Fixtures\Sandbox;
use WPCheckpoint\Tests\Fixtures\SandboxGit;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * bin/build-dist.sh builds the package from the paths it lists and nothing else from the repository, then checks the
 * built tree with the same list: only those paths at the top, and nowhere a symbolic link, a vendor directory or a
 * name beginning with a dot. Before it copies anything it asks git what under those paths is not tracked, and builds
 * nothing when there is such a file or when the directory is no git work tree of its own (unless --no-git is given).
 * Each case runs a copy of the script in a repository of its own in the sandbox.
 */
final class BuildDistTest extends TestCase {

	/** @var string The sandbox; '' before set_up() made it. */
	private $sandbox = '';

	/** @var string The repository in the sandbox. */
	private $repo = '';

	protected function set_up(): void {
		parent::set_up();
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'A bash script; the package is built on Linux (CI) and in the wp-env container.' );
		}
		foreach ( array( 'bash', 'rsync', 'find' ) as $tool ) {
			if ( '' === trim( (string) shell_exec( 'command -v ' . $tool ) ) ) {
				$this->markTestSkipped( 'No ' . $tool . ' here; the build needs it.' );
			}
		}
		$this->sandbox = Sandbox::make( 'build-dist' );
		$this->repo    = $this->sandbox . '/repo';
		foreach ( array( 'bin', 'src/Jobs', 'assets/admin' ) as $dir ) {
			mkdir( $this->repo . '/' . $dir, 0755, true );
		}
		copy( dirname( __DIR__, 3 ) . '/bin/build-dist.sh', $this->repo . '/bin/build-dist.sh' );
		foreach ( array( 'wp-checkpoint.php', 'uninstall.php', 'src/Plugin.php', 'src/Jobs/Job.php' ) as $file ) {
			file_put_contents( $this->repo . '/' . $file, '<?php // ' . $file );
		}
		file_put_contents( $this->repo . '/readme.txt', '=== WP Checkpoint ===' );
		file_put_contents( $this->repo . '/LICENSE', 'GPL' );
		file_put_contents( $this->repo . '/assets/admin/admin.css', 'body {}' );
	}

	protected function tear_down(): void {
		if ( '' !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tear_down();
	}

	/**
	 * Run the script as it is given (from the sandbox, not from the repository). It asks git, so it is started
	 * through the entry for git in tests.
	 *
	 * @param string[]              $args Arguments.
	 * @param array<string, string> $more More environment variables.
	 * @return array{code: int, stdout: string, stderr: string}
	 */
	private function script( array $args, array $more = array() ): array {
		return SandboxGit::command( $this->sandbox, array_merge( array( 'bash', $this->repo . '/bin/build-dist.sh' ), $args ), $more );
	}

	/**
	 * Run the script without asking git what is tracked: the repository set up above is under no git, and the cases
	 * that use this are about the list and the check of the built package.
	 *
	 * @param string[] $args Arguments; none builds.
	 * @return array{code: int, stdout: string, stderr: string}
	 */
	private function run_script( array $args = array() ): array {
		return $this->script( array() === $args ? array( '--no-git' ) : $args );
	}

	/**
	 * Put the repository set up above under git, with everything in it tracked but what the pattern ignores.
	 *
	 * @param string $ignored A pattern for .gitignore.
	 */
	private function track( string $ignored = '*.log' ): void {
		if ( ! SandboxGit::available() ) {
			$this->markTestSkipped( 'No git here.' );
		}
		file_put_contents( $this->repo . '/.gitignore', $ignored . "\n" );
		foreach ( array( 'init -q', 'add -A' ) as $args ) {
			$ran = SandboxGit::run( $this->repo, $args );
			$this->assertSame( 0, $ran['code'], $args . ': ' . $ran['stdout'] . $ran['stderr'] );
		}
	}

	/** The built package. */
	private function package(): string {
		return $this->repo . '/build/wp-checkpoint';
	}

	/**
	 * Every entry of the package, relative, links not followed.
	 *
	 * @return string[]
	 */
	private function listing(): array {
		$found = array();
		$walk  = function ( string $dir, string $prefix ) use ( &$walk, &$found ): void {
			foreach ( (array) scandir( $dir ) as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$found[] = $prefix . $name;
				if ( is_dir( $dir . '/' . $name ) && ! is_link( $dir . '/' . $name ) ) {
					$walk( $dir . '/' . $name, $prefix . $name . '/' );
				}
			}
		};
		$walk( $this->package(), '' );
		sort( $found );
		return $found;
	}

	/** What a package of the repository set up above holds. */
	private const SHIPPED = array( 'LICENSE', 'assets', 'assets/admin', 'assets/admin/admin.css', 'readme.txt', 'src', 'src/Jobs', 'src/Jobs/Job.php', 'src/Plugin.php', 'uninstall.php', 'wp-checkpoint.php' );

	public function test_only_the_listed_paths_are_shipped_whatever_else_the_repository_holds(): void {
		$built = $this->run_script();
		$this->assertSame( 0, $built['code'], 'the control: a repository of the listed paths only builds: ' . $built['stderr'] );
		$this->assertSame( self::SHIPPED, $this->listing() );

		// Beside them: what a working copy holds that is not the plugin, a dot directory among it.
		foreach ( array( '.claude', 'extra', 'tests', 'node_modules/pkg', 'vendor/composer', '.git', 'languages' ) as $dir ) {
			mkdir( $this->repo . '/' . $dir, 0755, true );
			file_put_contents( $this->repo . '/' . $dir . '/file', 'x' );
		}
		file_put_contents( $this->repo . '/.distignore', '/tests' );
		file_put_contents( $this->repo . '/composer.json', '{}' );
		$built = $this->run_script();
		$this->assertSame( 0, $built['code'], $built['stderr'] );
		$this->assertSame( self::SHIPPED, $this->listing(), 'none of it shipped' );
	}

	public function test_the_check_refuses_a_package_with_a_path_the_list_does_not_name(): void {
		$this->assertSame( 0, $this->run_script()['code'] );
		$checked = $this->run_script( array( '--check', $this->package() ) );
		$this->assertSame( 0, $checked['code'], 'the control: the package as built passes: ' . $checked['stderr'] );
		foreach ( array( '.claude', 'extra' ) as $dir ) {
			mkdir( $this->package() . '/' . $dir );
			file_put_contents( $this->package() . '/' . $dir . '/file', 'x' );
		}
		$checked = $this->run_script( array( '--check', $this->package() ) );
		$this->assertSame( 1, $checked['code'] );
		$this->assertStringContainsString( 'Not allowed in the package: .claude (not one of the paths the plugin ships)', $checked['stderr'] );
		$this->assertStringContainsString( 'Not allowed in the package: extra (not one of the paths the plugin ships)', $checked['stderr'] );
	}

	/**
	 * A shipped directory is copied as it is: what is in it that may not be shipped stops the build.
	 *
	 * @return array<string, array{0: callable, 1: string}>
	 */
	public function inside_a_shipped_directory(): array {
		return array(
			'a dot directory'                  => array(
				static function ( string $repo ): void {
					mkdir( $repo . '/src/.claude' );
					file_put_contents( $repo . '/src/.claude/scheduled_tasks.lock', 'x' );
				},
				'src/.claude (a name beginning with a dot)',
			),
			'a dot file'                       => array(
				static function ( string $repo ): void {
					file_put_contents( $repo . '/assets/.DS_Store', 'x' );
				},
				'assets/.DS_Store (a name beginning with a dot)',
			),
			'a vendor directory'               => array(
				static function ( string $repo ): void {
					mkdir( $repo . '/src/vendor/composer', 0755, true );
					file_put_contents( $repo . '/src/vendor/autoload.php', '<?php' );
				},
				'src/vendor (a vendor directory',
			),
			'a symbolic link'                  => array(
				static function ( string $repo ): void {
					mkdir( dirname( $repo ) . '/elsewhere' );
					symlink( dirname( $repo ) . '/elsewhere', $repo . '/src/Linked' );
				},
				'src/Linked (a symbolic link)',
			),
			'a listed path that is a link'     => array(
				static function ( string $repo ): void {
					rename( $repo . '/assets', dirname( $repo ) . '/assets' );
					symlink( dirname( $repo ) . '/assets', $repo . '/assets' );
				},
				'assets (a symbolic link)',
			),
		);
	}

	/**
	 * @dataProvider inside_a_shipped_directory
	 */
	public function test_what_may_not_be_shipped_inside_a_shipped_directory_stops_the_build( callable $add, string $reported ): void {
		$built = $this->run_script();
		$this->assertSame( 0, $built['code'], 'the control: without it, the package builds: ' . $built['stderr'] );
		$add( $this->repo );
		$built = $this->run_script();
		$this->assertSame( 1, $built['code'] );
		$this->assertStringContainsString( 'Not allowed in the package: ' . $reported, $built['stderr'] );
		$this->assertStringContainsString( 'is not one to ship', $built['stderr'] );
	}

	public function test_a_listed_path_missing_from_the_repository_stops_the_build(): void {
		$this->assertSame( 0, $this->run_script()['code'], 'the control: with it, the package builds' );
		Sandbox::remove( $this->repo . '/LICENSE' );
		$built = $this->run_script();
		$this->assertSame( 1, $built['code'] );
		$this->assertStringContainsString( 'Not in the repository, so the package cannot be built: LICENSE', $built['stderr'] );
	}

	/**
	 * A shipped directory is copied whole: a file in it that git does not track would ship.
	 *
	 * @return array<string, array{0: string[], 1: string[]}> Files to add => the ones reported.
	 */
	public function untracked(): array {
		return array(
			'a file git ignores'               => array( array( 'src/Jobs/debug.log' ), array( 'src/Jobs/debug.log' ) ),
			'a file git does not ignore'       => array( array( 'src/New.php' ), array( 'src/New.php' ) ),
			'several, ignored and not, nested' => array( array( 'assets/admin/draft.css', 'src/trace.log', 'src/Deep/er/Left.php' ), array( 'assets/admin/draft.css', 'src/trace.log', 'src/Deep/er/Left.php' ) ),
		);
	}

	/**
	 * @dataProvider untracked
	 *
	 * @param string[] $files    Files to add.
	 * @param string[] $reported The ones reported.
	 */
	public function test_a_file_git_does_not_track_under_a_listed_path_stops_the_build_and_is_named( array $files, array $reported ): void {
		$this->track();
		// Not under a listed path: of no concern to the package, tracked or not.
		mkdir( $this->repo . '/tests' );
		file_put_contents( $this->repo . '/tests/left.log', 'x' );
		file_put_contents( $this->repo . '/notes.txt', 'x' );
		$built = $this->script( array() );
		$this->assertSame( 0, $built['code'], 'the control: without the file, the package builds: ' . $built['stderr'] );
		$this->assertSame( self::SHIPPED, $this->listing() );
		$this->assertStringNotContainsString( 'Not tracked by git', $built['stderr'] );

		foreach ( $files as $file ) {
			if ( ! is_dir( dirname( $this->repo . '/' . $file ) ) ) {
				mkdir( dirname( $this->repo . '/' . $file ), 0755, true );
			}
			file_put_contents( $this->repo . '/' . $file, 'x' );
		}
		$built = $this->script( array() );
		$this->assertSame( 1, $built['code'], $built['stdout'] . $built['stderr'] );
		foreach ( $reported as $file ) {
			$this->assertStringContainsString( "Not tracked by git, so not to be shipped: {$file}\n", $built['stderr'] );
		}
		$this->assertSame( count( $reported ), substr_count( $built['stderr'], 'Not tracked by git' ), 'and nothing else is: ' . $built['stderr'] );
		$this->assertFileDoesNotExist( $this->package(), 'no package is left, the one built before neither' );
		$this->assertStringNotContainsString( 'Built ', $built['stdout'] );

		// Said to ship the paths as they are, the script does: it is the caller's word then.
		$built = $this->script( array( '--no-git' ) );
		$this->assertSame( 0, $built['code'], $built['stderr'] );
		foreach ( $files as $file ) {
			$this->assertContains( $file, $this->listing() );
		}
	}

	public function test_a_directory_that_is_no_git_work_tree_is_built_only_when_that_is_said(): void {
		if ( ! SandboxGit::available() ) {
			$this->markTestSkipped( 'No git here.' );
		}
		$built = $this->script( array() );
		$this->assertSame( 1, $built['code'], $built['stdout'] . $built['stderr'] );
		$this->assertStringContainsString( 'what is tracked under the listed paths', $built['stderr'] );
		$this->assertStringContainsString( 'Nothing is built. To ship the listed paths as they are: bash bin/build-dist.sh --no-git', $built['stderr'] );
		$this->assertFileDoesNotExist( $this->package() );

		$built = $this->script( array( '--no-git' ) );
		$this->assertSame( 0, $built['code'], $built['stderr'] );
		$this->assertSame( self::SHIPPED, $this->listing() );
		$this->assertSame( '', $built['stderr'] );

		// The control of the refusal: the same directory, once git tracks it, builds without the word.
		$this->track();
		$built = $this->script( array() );
		$this->assertSame( 0, $built['code'], $built['stderr'] );
	}

	public function test_a_directory_inside_another_repository_s_work_tree_is_not_taken_for_a_work_tree(): void {
		if ( ! SandboxGit::available() ) {
			$this->markTestSkipped( 'No git here.' );
		}
		// The repository is the sandbox; the plugin's directory is one of its directories, untracked.
		$ran = SandboxGit::run( $this->sandbox, 'init -q' );
		$this->assertSame( 0, $ran['code'], $ran['stderr'] );
		$built = $this->script( array() );
		$this->assertSame( 1, $built['code'], $built['stdout'] . $built['stderr'] );
		$this->assertStringContainsString( 'Not a git work tree of its own', $built['stderr'] );
		$this->assertStringNotContainsString( 'Not tracked by git', $built['stderr'] );
		$this->assertFileDoesNotExist( $this->package() );
		$this->assertSame( 0, $this->script( array( '--no-git' ) )['code'] );
	}

	public function test_an_argument_the_script_does_not_know_builds_nothing(): void {
		$built = $this->script( array( '--nogit' ) );
		$this->assertSame( 2, $built['code'] );
		$this->assertStringContainsString( 'Usage: bash bin/build-dist.sh [--no-git | --check DIR]', $built['stderr'] );
		$this->assertFileDoesNotExist( $this->package() );
		$this->assertSame( 0, $this->script( array( '--no-git' ) )['code'], 'the control: the argument it knows builds' );
	}

	/**
	 * Started from a git hook, the script would ask git about the hook's repository (GIT_DIR), not about the one it
	 * is in. A stand-in for git writes down what it was started with, then starts git.
	 */
	public function test_git_is_asked_without_any_of_git_s_environment(): void {
		$this->track();
		mkdir( $this->sandbox . '/stand-in' );
		file_put_contents(
			$this->sandbox . '/stand-in/git',
			"#!/bin/sh\n"
			. "env | grep '^GIT_\\|^WPCHECKPOINT_KEPT=' >> \"\$SEEN\"\n"
			. "PATH=\"\$REAL_PATH\"\n"
			. "exec git \"\$@\"\n"
		);
		chmod( $this->sandbox . '/stand-in/git', 0755 );
		$built = $this->script(
			array(),
			array(
				'PATH'              => $this->sandbox . '/stand-in' . PATH_SEPARATOR . getenv( 'PATH' ),
				'REAL_PATH'         => (string) getenv( 'PATH' ),
				'SEEN'              => $this->sandbox . '/seen',
				'WPCHECKPOINT_KEPT' => 'kept',
			)
		);
		$this->assertSame( 0, $built['code'], $built['stderr'] );
		// The entry gives every command GIT_CEILING_DIRECTORIES and GIT_CONFIG_*: they are what must not arrive.
		$this->assertSame( "WPCHECKPOINT_KEPT=kept\nWPCHECKPOINT_KEPT=kept\n", file_get_contents( $this->sandbox . '/seen' ), 'git was asked twice, each time with no GIT_* variable; the control: another variable, given and looked for the same way, arrived' );
	}
}
