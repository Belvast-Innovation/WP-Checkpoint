<?php

namespace WPCheckpoint\Tests\Unit\Files;

use WPCheckpoint\Files\Exclusions;
use WPCheckpoint\Files\FileScanner;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Tests\Fixtures\Sandbox;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * A named content group's files are archived under "wp-content/<group>" wherever the site has the group's
 * directory. An entry of the content directory that has a group's name without being that group's directory would
 * be archived at the same paths, so the scan leaves it out and lists it as a finding of its own
 * (FileScanner::GROUP_PATHS): on real directories, from the roots ScanRoots gives.
 */
final class GroupPathsTest extends TestCase {

	/**
	 * Sandbox.
	 *
	 * @var string
	 */
	private $root = '';

	protected function set_up(): void {
		parent::set_up();
		$this->root = Sandbox::make( 'group-paths' );
	}

	protected function tear_down(): void {
		if ( '' !== $this->root ) {
			Sandbox::remove( $this->root );
		}
		parent::tear_down();
	}

	private function put( string $rel ): void {
		$path = $this->root . '/' . $rel;
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0700, true );
		}
		file_put_contents( $path, 'x' );
	}

	/**
	 * A site with the content directory at <sandbox>/site/wp-content and every group where WordPress has it by
	 * default, but for the groups given.
	 *
	 * @param array<string, string> $moved Group => directory relative to the sandbox.
	 * @return array<string, string>
	 */
	private function dirs( array $moved = array() ): array {
		$content = $this->root . '/site/wp-content';
		$dirs    = array(
			'abspath'       => $this->root . '/site',
			'content'       => $content,
			'other-content' => $content,
		);
		foreach ( array( 'plugins', 'themes', 'uploads', 'mu-plugins' ) as $group ) {
			$dirs[ $group ] = isset( $moved[ $group ] ) ? $this->root . '/' . $moved[ $group ] : $content . '/' . $group;
		}
		return $dirs;
	}

	/**
	 * The scan of the roots ScanRoots gives for the directories.
	 *
	 * @param array<string, string> $dirs   Directories.
	 * @param string[]              $groups Chosen groups.
	 * @return array{paths: string[], state: array<string, mixed>, resolved: array<string, mixed>}
	 */
	private function scan( array $dirs, array $groups = ScanRoots::GROUPS ): array {
		$resolved = ScanRoots::resolve_dirs( $dirs, $groups );
		$scanner  = new FileScanner( $resolved['roots'], new Exclusions( array(), array() ), PHP_INT_SIZE, 16777216, array( 'abspath' => $dirs['abspath'] ) );
		$paths    = array();
		$state    = FileScanner::initial_state();
		for ( $units = 0; empty( $state['done'] ); $units++ ) {
			$this->assertLessThan( 10000, $units, 'the scan must end' );
			$state = $scanner->scan_unit(
				$state,
				static function ( array $line ) use ( &$paths ): void {
					$paths[] = (string) $line['p'];
				}
			);
		}
		sort( $paths, SORT_STRING );
		return array(
			'paths'    => $paths,
			'state'    => $state,
			'resolved' => $resolved,
		);
	}

	private function default_site(): void {
		$this->put( 'site/wp-content/index.php' );
		$this->put( 'site/wp-content/plugins/a/a.php' );
		$this->put( 'site/wp-content/themes/t/style.css' );
		$this->put( 'site/wp-content/uploads/2026/photo.jpg' );
		$this->put( 'site/wp-content/mu-plugins/m.php' );
	}

	public function test_where_every_group_is_at_its_default_place_nothing_is_left_out(): void {
		$this->default_site();
		$scan = $this->scan( $this->dirs() );
		$this->assertSame(
			array( 'wp-content/index.php', 'wp-content/mu-plugins/m.php', 'wp-content/plugins/a/a.php', 'wp-content/themes/t/style.css', 'wp-content/uploads/2026/photo.jpg' ),
			$scan['paths']
		);
		$this->assertSame( 0, $scan['state']['counts']['group_paths'] );
		$this->assertSame( array(), $scan['state']['warnings'] );
		$this->assertSame( array(), $scan['resolved']['warnings'] );
		$this->assertSame( array(), $this->left_to_groups( $scan['resolved'] ), 'the resolver names no entry: each is its group\'s own directory' );
	}

	/**
	 * The entries the resolver tells the content directory's root to leave to a group's path, relative to the sandbox.
	 *
	 * @param array<string, mixed> $resolved ScanRoots::resolve_dirs().
	 * @return string[]
	 */
	private function left_to_groups( array $resolved ): array {
		$out = array();
		foreach ( $resolved['roots'] as $root ) {
			foreach ( 'other-content' === $root['group'] ? $root['collide'] : array() as $dir ) {
				$out[] = substr( (string) $dir, strlen( $this->root ) + 1 );
			}
		}
		sort( $out );
		return $out;
	}

	public function test_a_directory_with_the_name_of_a_group_kept_in_another_place_is_left_out_and_said(): void {
		$this->default_site();
		$this->put( 'srv/media/2026/new.jpg' );
		$scan = $this->scan( $this->dirs( array( 'uploads' => 'srv/media' ) ) );
		$this->assertSame(
			array( 'wp-content/index.php', 'wp-content/mu-plugins/m.php', 'wp-content/plugins/a/a.php', 'wp-content/themes/t/style.css', 'wp-content/uploads/2026/new.jpg' ),
			$scan['paths'],
			'the path is the group\'s: its files are the ones of the directory the site uses'
		);
		$this->assertSame( array( 'wp-content/uploads' ), $scan['state']['lists']['group_paths'] );
		$this->assertSame( 0, $scan['state']['counts']['unreadable'] );
		$this->assertSame(
			array( 'wp-content/uploads in the content directory is not in the backup: in a backup that path is the "uploads" group\'s, and this site has that group\'s directory in another place.' ),
			$scan['state']['warnings']
		);
		$this->assertSame( array(), $scan['resolved']['warnings'], 'said once, by the scan that met it' );
	}

	public function test_it_is_left_out_whether_or_not_the_group_is_backed_up(): void {
		// A restore reads "wp-content/uploads/..." as the uploads group's whatever the backup held.
		$this->default_site();
		$this->put( 'srv/media/2026/new.jpg' );
		$scan = $this->scan( $this->dirs( array( 'uploads' => 'srv/media' ) ), array( 'other-content' ) );
		$this->assertSame( array( 'wp-content/index.php' ), $scan['paths'] );
		$this->assertSame( array( 'wp-content/uploads' ), $scan['state']['lists']['group_paths'] );
	}

	public function test_a_group_inside_the_content_directory_under_another_name_leaves_the_groups_name_to_no_other_directory(): void {
		$this->default_site();
		$this->put( 'site/wp-content/addons/b/b.php' );
		$scan = $this->scan( $this->dirs( array( 'plugins' => 'site/wp-content/addons' ) ) );
		$this->assertContains( 'wp-content/plugins/b/b.php', $scan['paths'], 'the group\'s files under the group\'s path' );
		$this->assertNotContains( 'wp-content/plugins/a/a.php', $scan['paths'] );
		$this->assertNotContains( 'wp-content/addons/b/b.php', $scan['paths'], 'and once only' );
		$this->assertSame( array( 'wp-content/plugins' ), $scan['state']['lists']['group_paths'] );
	}

	/**
	 * A group whose directory is the content directory itself is backed up as part of it, as other content. A
	 * directory in there with the group's name would again be read as the group's by a restore.
	 */
	public function test_a_group_set_to_the_content_directory_itself_leaves_its_name_in_there_out_too(): void {
		$this->default_site();
		$scan = $this->scan( $this->dirs( array( 'uploads' => 'site/wp-content' ) ) );
		$this->assertSame(
			array( 'wp-content/index.php', 'wp-content/mu-plugins/m.php', 'wp-content/plugins/a/a.php', 'wp-content/themes/t/style.css' ),
			$scan['paths']
		);
		$this->assertSame( array( 'wp-content/uploads' ), $scan['state']['lists']['group_paths'] );
		$this->assertSame( ScanRoots::UNREAD, $scan['resolved']['states']['uploads'], 'the group itself: backed up as part of the content directory' );
		$this->assertSame( array( 'The "uploads" directory is the same directory as the "other-content" directory and is backed up as part of it.' ), $scan['resolved']['warnings'] );

		// The control: without a directory of that name in there, nothing is left out.
		Sandbox::remove( $this->root . '/site/wp-content/uploads' );
		$this->assertSame( 0, $this->scan( $this->dirs( array( 'uploads' => 'site/wp-content' ) ) )['state']['counts']['group_paths'] );
	}

	/**
	 * A link with a group's name is left out like every link. The directory it leads to has a name of its own
	 * and is not at the group's path: it is backed up.
	 */
	public function test_a_link_with_a_groups_name_does_not_leave_out_the_directory_it_leads_to(): void {
		$this->default_site();
		$this->put( 'srv/addons/b/b.php' );
		$this->put( 'site/wp-content/legacy/keep.txt' );
		Sandbox::remove( $this->root . '/site/wp-content/plugins' );
		if ( ! @symlink( $this->root . '/site/wp-content/legacy', $this->root . '/site/wp-content/plugins' ) ) {
			$this->markTestSkipped( 'No symbolic links here.' );
		}
		$scan = $this->scan( $this->dirs( array( 'plugins' => 'srv/addons' ) ) );
		$this->assertContains( 'wp-content/legacy/keep.txt', $scan['paths'], 'the directory the link leads to is other content' );
		$this->assertContains( 'wp-content/plugins/b/b.php', $scan['paths'], 'the control: the group\'s files, from where the site has them' );
		$this->assertNotContains( 'wp-content/plugins/keep.txt', $scan['paths'] );
		$this->assertSame( array(), $scan['state']['lists']['group_paths'] );
		$this->assertSame( 1, $scan['state']['counts']['links'], 'the link is counted with the links' );

		// The control: a directory in the link's place is the finding.
		Sandbox::remove( $this->root . '/site/wp-content/plugins' );
		$this->put( 'site/wp-content/plugins/old.php' );
		$this->assertSame( array( 'wp-content/plugins' ), $this->scan( $this->dirs( array( 'plugins' => 'srv/addons' ) ) )['state']['lists']['group_paths'] );
	}

	/**
	 * A group whose directory has another group's name (themes in "wp-content/uploads") is backed up under its own
	 * path by its own root: the entry is that group's directory, not something left out.
	 */
	public function test_a_groups_directory_named_after_another_group_is_backed_up_and_not_called_left_out(): void {
		$this->put( 'site/wp-content/index.php' );
		$this->put( 'site/wp-content/uploads/mytheme/style.css' ); // The themes, under the name "uploads".
		$this->put( 'site/wp-content/media/2026/photo.jpg' );      // The uploads, under a name of their own.
		$this->put( 'site/wp-content/plugins/a/a.php' );
		$dirs = $this->dirs( array( 'themes' => 'site/wp-content/uploads', 'uploads' => 'site/wp-content/media' ) );
		$scan = $this->scan( $dirs );
		$this->assertSame(
			array( 'wp-content/index.php', 'wp-content/plugins/a/a.php', 'wp-content/themes/mytheme/style.css', 'wp-content/uploads/2026/photo.jpg' ),
			$scan['paths']
		);
		$this->assertSame( array(), $scan['state']['lists']['group_paths'] );
		$this->assertSame( array(), $scan['state']['warnings'] );
		// The resolver itself: the name "uploads" is the themes' directory (not named), the name "themes" is nobody's.
		$this->assertSame( array( 'site/wp-content/themes' ), $this->left_to_groups( $scan['resolved'] ) );

		// With the themes not backed up their directory stays out as theirs, and is still not called left out for its name.
		$without = $this->scan( $dirs, array( 'plugins', 'uploads', 'mu-plugins', 'other-content' ) );
		$this->assertSame( array( 'wp-content/index.php', 'wp-content/plugins/a/a.php', 'wp-content/uploads/2026/photo.jpg' ), $without['paths'] );
		$this->assertSame( array(), $without['state']['lists']['group_paths'] );
	}
}
