<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use WPCheckpoint\Tests\Fixtures\Sandbox;
use WPCheckpoint\Tests\Fixtures\SandboxGit;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * bin/hooks/pre-push, installed by bin/install-hooks.sh: nothing is pushed that the gate has not passed, and the
 * repository the hook is of is left as it was.
 *
 * The repository is one in a sandbox, with a linked worktree and a bare repository to push to. Its bin/ holds this
 * working copy's hook and installer, and a gate of its own: one that notes each run and what it was given of git's
 * environment, and ends with the status the test wrote for it.
 */
final class PrePushHookTest extends TestCase {

	/** @var string The sandbox; '' before set_up() made it. */
	private $sandbox = '';

	/** @var string The repository's own working tree. */
	private $repo = '';

	/** @var string Its linked worktree. */
	private $tree = '';

	/** @var string The repository pushed to. */
	private $remote = '';

	protected function set_up(): void {
		parent::set_up();
		if ( 'Windows' === PHP_OS_FAMILY || ! SandboxGit::available() ) {
			$this->markTestSkipped( 'Needs git and a POSIX shell.' );
		}
		$this->sandbox = Sandbox::make( 'pre-push' );
		$this->repo    = $this->sandbox . '/outer';
		$this->tree    = $this->sandbox . '/tree';
		$this->remote  = $this->sandbox . '/remote.git';
		$plugin        = dirname( __DIR__, 3 );
		mkdir( $this->repo . '/bin/hooks', 0777, true );
		mkdir( $this->remote );
		copy( $plugin . '/bin/hooks/pre-push', $this->repo . '/bin/hooks/pre-push' );
		copy( $plugin . '/bin/install-hooks.sh', $this->repo . '/bin/install-hooks.sh' );
		file_put_contents(
			$this->repo . '/bin/gate.sh',
			"#!/usr/bin/env bash\n"
			. '{ echo "ran in $(pwd)"; env | grep "^GIT_"; echo "PATH=${PATH:+set}"; } >> ' . escapeshellarg( $this->sandbox . '/gate.ran' ) . "\n"
			. 'exit "$(cat ' . escapeshellarg( $this->sandbox . '/gate.status' ) . " 2>/dev/null || echo 0)\"\n"
		);
		chmod( $this->repo . '/bin/gate.sh', 0755 );
		chmod( $this->repo . '/bin/hooks/pre-push', 0755 );
		$this->git( $this->repo, 'init -q -b main' );
		$this->git( $this->repo, 'add bin' );
		$this->git( $this->repo, 'commit -q -m first' );
		$this->git( $this->remote, 'init -q --bare' );
		$this->git( $this->repo, 'worktree add -q -b pushed ' . escapeshellarg( $this->tree ) );
	}

	protected function tear_down(): void {
		if ( '' !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tear_down();
	}

	private function git( string $dir, string $args ): string {
		$run = SandboxGit::run( $dir, $args );
		$this->assertSame( 0, $run['code'], 'git ' . $args . ': ' . $run['stdout'] . $run['stderr'] );
		return trim( $run['stdout'] );
	}

	/**
	 * Run the installer of a working tree.
	 *
	 * @param string   $dir  Working tree.
	 * @param string[] $args Arguments.
	 * @return array{code: int, stdout: string, stderr: string}
	 */
	private function installer( string $dir, array $args = array() ): array {
		return SandboxGit::command( $dir, array_merge( array( 'bash', $dir . '/bin/install-hooks.sh' ), $args ) );
	}

	private function install(): void {
		$run = $this->installer( $this->repo );
		$this->assertSame( 0, $run['code'], $run['stdout'] . $run['stderr'] );
	}

	/**
	 * Push, without sending anything unless told to.
	 *
	 * @param string $from    Working tree.
	 * @param string $refspec What to push.
	 * @param bool   $really  Whether the push is made (else a dry run: the hook runs all the same).
	 * @return array{code: int, stdout: string, stderr: string}
	 */
	private function push( string $from, string $refspec, bool $really = false ): array {
		return SandboxGit::run( $from, 'push ' . ( $really ? '' : '--dry-run ' ) . escapeshellarg( $this->remote ) . ' ' . $refspec );
	}

	/**
	 * How often the gate ran.
	 */
	private function runs(): int {
		$noted = $this->sandbox . '/gate.ran';
		return is_file( $noted ) ? substr_count( (string) file_get_contents( $noted ), 'ran in ' ) : 0;
	}

	/**
	 * The trees the hook noted as passed.
	 *
	 * @return string[]
	 */
	private function passed(): array {
		$noted = $this->repo . '/.git/wpcheckpoint-gate-passed';
		return is_file( $noted ) ? array_values( array_filter( explode( "\n", (string) file_get_contents( $noted ) ) ) ) : array();
	}

	/**
	 * What the repository holds that a stray git command changes: what git says of its working trees and
	 * references, and every file of its directory but the objects, the logs and the hook's own note of passed trees.
	 *
	 * @return array<string, string>
	 */
	private function state(): array {
		$out = array();
		foreach ( array( $this->repo, $this->tree ) as $tree ) {
			$said                                    = SandboxGit::run( $tree, 'status --porcelain --branch' );
			$out[ 'status of ' . basename( $tree ) ] = 'exit ' . $said['code'] . "\n" . $said['stdout'] . $said['stderr'];
		}
		$said              = SandboxGit::run( $this->repo, 'for-each-ref' );
		$out['references'] = 'exit ' . $said['code'] . "\n" . $said['stdout'] . $said['stderr'];
		$git               = $this->repo . '/.git';
		$out['config']     = (string) file_get_contents( $git . '/config' );
		$files             = array();
		$it                = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $git, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $it as $file ) {
			$relative = substr( $file->getPathname(), strlen( $git ) + 1 );
			if ( 1 !== preg_match( '#\A(?:objects|logs)(?:/|\z)|\Aworktrees/[^/]+/logs(?:/|\z)|\Awpcheckpoint-gate-passed\z#', $relative ) ) {
				$files[] = $relative . ' ' . ( $file->isDir() ? 'dir' : hash_file( 'sha256', $file->getPathname() ) );
			}
		}
		sort( $files );
		$out['files'] = implode( "\n", $files );
		return $out;
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function ways_to_push(): array {
		return array(
			'from the repository\'s own directory' => array( 'outer', 'HEAD:refs/heads/main' ),
			'from a linked worktree'               => array( 'tree', 'HEAD:refs/heads/pushed' ),
		);
	}

	/**
	 * @dataProvider ways_to_push
	 */
	public function test_a_tree_the_gate_passes_is_pushed_and_noted_and_not_checked_again( string $where, string $refspec ): void {
		$from = $this->sandbox . '/' . $where;
		$this->install();
		$this->state(); // Once before the one compared: the first status settles the indexes.
		$before = $this->state();
		$this->assertStringContainsString( 'worktrees/tree/index ', $before['files'], 'the control: the linked worktree\'s files are among the ones compared' );
		$this->assertStringContainsString( 'hooks/pre-push ', $before['files'], 'the hook is installed' );

		$first = $this->push( $from, $refspec );
		$this->assertSame( 0, $first['code'], $first['stdout'] . $first['stderr'] );
		$this->assertSame( 1, $this->runs(), 'the gate ran' );
		$noted = (string) file_get_contents( $this->sandbox . '/gate.ran' );
		$this->assertStringContainsString( 'ran in ' . realpath( $from ) . "\n", $noted, 'in the working tree pushed from' );
		$this->assertStringContainsString( "PATH=set\n", $noted, 'the control: the gate notes what it is given' );
		$this->assertStringNotContainsString( 'GIT_', $noted, 'nothing of git\'s environment reaches the gate' );
		$this->assertSame( array( $this->git( $from, 'rev-parse HEAD^{tree}' ) ), $this->passed(), 'the tree is noted as passed' );

		$again = $this->push( $from, $refspec );
		$this->assertSame( 0, $again['code'], $again['stdout'] . $again['stderr'] );
		$this->assertStringContainsString( 'the gate has passed this tree', $again['stderr'] );
		$this->assertSame( 1, $this->runs(), 'the same tree is not checked again' );
		$this->assertCount( 1, $this->passed() );

		$after = $this->state();
		foreach ( $before as $what => $was ) {
			$this->assertSame( $was, $after[ $what ], 'the repository\'s ' . $what . ' after its hook ran' );
		}

		// Another tree is checked, whatever was noted of the first.
		file_put_contents( $from . '/more.txt', 'another tree' );
		$this->git( $from, 'add more.txt' );
		$this->git( $from, 'commit -q -m second' );
		$other = $this->push( $from, $refspec );
		$this->assertSame( 0, $other['code'], $other['stdout'] . $other['stderr'] );
		$this->assertSame( 2, $this->runs(), 'a tree that was not noted is checked' );
		$this->assertCount( 2, $this->passed() );
	}

	public function test_the_hook_s_look_at_the_working_tree_writes_no_index(): void {
		$this->install();
		$index = $this->repo . '/.git/worktrees/tree/index';
		$this->git( $this->tree, 'status --porcelain' );
		// A tracked file with another time: a status that may write refreshes the index for it.
		$this->assertTrue( touch( $this->tree . '/bin/gate.sh', time() + 120 ) );
		clearstatcache();
		$before = hash_file( 'sha256', $index );
		$push   = $this->push( $this->tree, 'HEAD:refs/heads/pushed' );
		$this->assertSame( 0, $push['code'], $push['stdout'] . $push['stderr'] );
		$this->assertSame( 1, $this->runs(), 'the hook ran, and looked at the working tree' );
		$this->assertSame( $before, hash_file( 'sha256', $index ), 'the hook did not write the index' );
		// The control: a plain status does.
		$this->git( $this->tree, 'status --porcelain' );
		$this->assertNotSame( $before, hash_file( 'sha256', $index ) );
	}

	public function test_a_tag_with_an_object_of_its_own_is_pushed_when_it_is_of_the_commit_checked_out(): void {
		$this->install();
		$this->git( $this->tree, 'tag -a -m first v1' );
		file_put_contents( $this->tree . '/more.txt', 'a later commit' );
		$this->git( $this->tree, 'add more.txt' );
		$this->git( $this->tree, 'commit -q -m second' );
		$this->git( $this->tree, 'tag -a -m second v2' );
		$refused = $this->push( $this->tree, 'v1' );
		$this->assertNotSame( 0, $refused['code'], $refused['stdout'] . $refused['stderr'] );
		$this->assertStringContainsString( 'not the commit checked out here', $refused['stderr'] );
		$this->assertSame( 0, $this->runs() );
		$let = $this->push( $this->tree, 'v2' );
		$this->assertSame( 0, $let['code'], $let['stdout'] . $let['stderr'] );
		$this->assertSame( 1, $this->runs(), 'the tag of the commit checked out is checked and pushed' );
	}

	public function test_a_file_git_was_told_not_to_show_is_seen_all_the_same(): void {
		$this->install();
		$this->git( $this->repo, 'config status.showUntrackedFiles no' );
		file_put_contents( $this->tree . '/left.txt', 'not committed' );
		$this->assertSame( '', $this->git( $this->tree, 'status --porcelain' ), 'the control: git\'s own status does not show it' );
		$refused = $this->push( $this->tree, 'HEAD:refs/heads/pushed' );
		$this->assertNotSame( 0, $refused['code'], $refused['stdout'] . $refused['stderr'] );
		$this->assertStringContainsString( 'the working tree is not clean', $refused['stderr'] );
		$this->assertSame( 0, $this->runs() );
	}

	public function test_a_working_tree_that_is_not_clean_is_not_pushed(): void {
		$this->install();
		file_put_contents( $this->tree . '/left.txt', 'not committed' );
		$refused = $this->push( $this->tree, 'HEAD:refs/heads/pushed' );
		$this->assertNotSame( 0, $refused['code'], $refused['stdout'] . $refused['stderr'] );
		$this->assertStringContainsString( 'the working tree is not clean', $refused['stderr'] );
		$this->assertSame( 0, $this->runs(), 'the gate was not run' );
		$this->assertSame( array(), $this->passed() );
		// The control: committed, the same push runs the gate and is let through.
		$this->git( $this->tree, 'add left.txt' );
		$this->git( $this->tree, 'commit -q -m second' );
		$let = $this->push( $this->tree, 'HEAD:refs/heads/pushed' );
		$this->assertSame( 0, $let['code'], $let['stdout'] . $let['stderr'] );
		$this->assertSame( 1, $this->runs() );
	}

	public function test_a_commit_that_is_not_the_one_checked_out_is_not_pushed(): void {
		$this->install();
		file_put_contents( $this->tree . '/more.txt', 'a commit main does not have' );
		$this->git( $this->tree, 'add more.txt' );
		$this->git( $this->tree, 'commit -q -m second' );
		$refused = $this->push( $this->tree, 'main:refs/heads/main' );
		$this->assertNotSame( 0, $refused['code'], $refused['stdout'] . $refused['stderr'] );
		$this->assertStringContainsString( 'not the commit checked out here', $refused['stderr'] );
		$this->assertSame( 0, $this->runs(), 'the gate was not run: it would have checked another tree than the one pushed' );
		// The control: the commit checked out is pushed from the same place.
		$let = $this->push( $this->tree, 'HEAD:refs/heads/pushed' );
		$this->assertSame( 0, $let['code'], $let['stdout'] . $let['stderr'] );
		$this->assertSame( 1, $this->runs() );
	}

	public function test_a_gate_that_fails_stops_the_push_and_the_tree_is_not_noted(): void {
		$this->install();
		file_put_contents( $this->sandbox . '/gate.status', '3' );
		$refused = $this->push( $this->tree, 'HEAD:refs/heads/pushed', true );
		$this->assertNotSame( 0, $refused['code'], $refused['stdout'] . $refused['stderr'] );
		$this->assertStringContainsString( 'the gate failed (status 3); nothing was pushed', $refused['stderr'] );
		$this->assertSame( 1, $this->runs(), 'the control: the gate ran' );
		$this->assertSame( array(), $this->passed(), 'a tree that failed is not noted as passed' );
		$this->assertSame( '', $this->git( $this->remote, 'for-each-ref' ), 'nothing reached the repository pushed to' );
		// The control: the same push with a gate that passes; the gate runs again and the commit arrives.
		file_put_contents( $this->sandbox . '/gate.status', '0' );
		$let = $this->push( $this->tree, 'HEAD:refs/heads/pushed', true );
		$this->assertSame( 0, $let['code'], $let['stdout'] . $let['stderr'] );
		$this->assertSame( 2, $this->runs() );
		$this->assertStringContainsString( 'refs/heads/pushed', $this->git( $this->remote, 'for-each-ref' ) );
	}

	public function test_a_push_that_only_deletes_is_let_through_without_the_gate(): void {
		$this->install();
		$made = $this->push( $this->tree, 'HEAD:refs/heads/gone', true );
		$this->assertSame( 0, $made['code'], $made['stdout'] . $made['stderr'] );
		$this->assertSame( 1, $this->runs(), 'the control: a push that sends a commit runs the gate' );
		// Neither clean nor passing now: a push that sent a commit would be refused.
		file_put_contents( $this->sandbox . '/gate.status', '3' );
		file_put_contents( $this->tree . '/left.txt', 'not committed' );
		$deleted = $this->push( $this->tree, ':refs/heads/gone', true );
		$this->assertSame( 0, $deleted['code'], $deleted['stdout'] . $deleted['stderr'] );
		$this->assertSame( 1, $this->runs() );
		$this->assertSame( '', $this->git( $this->remote, 'for-each-ref' ), 'the reference is gone' );
	}

	public function test_the_installer_serves_every_working_tree_and_says_whether_the_hook_is_the_one_of_now(): void {
		$installed = $this->repo . '/.git/hooks/pre-push';
		$source    = dirname( __DIR__, 3 ) . '/bin/hooks/pre-push';
		foreach ( array( $this->repo, $this->tree ) as $from ) {
			$this->assertSame( 1, $this->installer( $from, array( '--check' ) )['code'], 'not installed yet, as seen from ' . basename( $from ) );
		}
		// Installed from the linked worktree: into the repository's common directory, not the worktree's own.
		$run = $this->installer( $this->tree );
		$this->assertSame( 0, $run['code'], $run['stdout'] . $run['stderr'] );
		$this->assertFileEquals( $source, $installed );
		$this->assertTrue( is_executable( $installed ) );
		foreach ( array( $this->repo, $this->tree ) as $from ) {
			$check = $this->installer( $from, array( '--check' ) );
			$this->assertSame( 0, $check['code'], 'installed, as seen from ' . basename( $from ) );
			$this->assertSame( '', $check['stdout'] . $check['stderr'], 'the check says nothing' );
		}
		// An older hook of this plugin is replaced.
		file_put_contents( $installed, (string) file_get_contents( $source ) . "# an older version\n" );
		$this->assertSame( 1, $this->installer( $this->repo, array( '--check' ) )['code'], 'a hook that differs is not the one of now' );
		$run = $this->installer( $this->repo );
		$this->assertSame( 0, $run['code'], $run['stdout'] . $run['stderr'] );
		$this->assertFileEquals( $source, $installed );
		// A hook that is there without the executable bit is not one git runs.
		chmod( $installed, 0644 );
		$this->assertSame( 1, $this->installer( $this->repo, array( '--check' ) )['code'] );
		$run = $this->installer( $this->repo );
		$this->assertSame( 0, $run['code'], $run['stdout'] . $run['stderr'] );
		$this->assertTrue( is_executable( $installed ) );
		// A link to the hook of a working tree is not the hook installed: it changes with what is checked out there.
		$this->assertSame( 0, $this->installer( $this->repo, array( '--check' ) )['code'], 'the control: installed' );
		rename( $installed, $installed . '.aside' );
		symlink( $source, $installed );
		$this->assertSame( 1, $this->installer( $this->repo, array( '--check' ) )['code'] );
		rename( $installed, $installed . '.link' );
		rename( $installed . '.aside', $installed );
		// Somebody else's hook is left as it is, one that mentions this plugin's too.
		foreach ( array( "#!/bin/sh\n# somebody else's\nexit 0\n", "#!/bin/sh\n# my own checks, then the wp-checkpoint pre-push hook by hand\nexit 0\n" ) as $other ) {
			file_put_contents( $installed, $other );
			$run = $this->installer( $this->repo );
			$this->assertSame( 1, $run['code'], $run['stdout'] . $run['stderr'] );
			$this->assertStringContainsString( 'is not this plugin\'s hook', $run['stderr'] );
			$this->assertSame( $other, file_get_contents( $installed ) );
		}
		// Not a working copy: neither installed nor "missing".
		$apart = $this->sandbox . '/apart';
		mkdir( $apart . '/bin/hooks', 0777, true );
		copy( $source, $apart . '/bin/hooks/pre-push' );
		copy( dirname( __DIR__, 3 ) . '/bin/install-hooks.sh', $apart . '/bin/install-hooks.sh' );
		$this->assertSame( 2, $this->installer( $apart, array( '--check' ) )['code'] );
		$this->assertSame( 2, $this->installer( $apart )['code'] );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function places_to_set_it(): array {
		return array(
			'in the repository\'s configuration' => array( '', 'elsewhere/hooks' ),
			'in the user\'s configuration'       => array( '--global ', '/nowhere/hooks' ),
			'set to nothing'                     => array( '', '' ),
		);
	}

	/**
	 * With core.hooksPath set git does not read the repository's hooks directory: a hook there is not run.
	 *
	 * @dataProvider places_to_set_it
	 */
	public function test_a_hook_git_would_not_run_is_not_called_installed( string $scope, string $value ): void {
		$installed = $this->repo . '/.git/hooks/pre-push';
		$this->install();
		$this->assertSame( 0, $this->installer( $this->tree, array( '--check' ) )['code'], 'the control: installed, and git reads the directory' );
		copy( dirname( __DIR__, 3 ) . '/bin/gate.sh', $this->repo . '/bin/real-gate.sh' );
		$gate = function (): array {
			return SandboxGit::command( $this->repo, array( 'bash', $this->repo . '/bin/real-gate.sh', 'echo step-ran' ), array( 'WPCHECKPOINT_TEST_OUTPUT' => $this->sandbox . '/out' ) );
		};
		$this->assertSame( '', $gate()['stderr'], 'the control: the gate has nothing to say' );

		$this->git( $this->repo, 'config ' . $scope . 'core.hooksPath ' . escapeshellarg( $value ) );
		// The control: git itself does not run the hook now.
		$push = $this->push( $this->tree, 'HEAD:refs/heads/pushed' );
		$this->assertSame( 0, $push['code'], $push['stdout'] . $push['stderr'] );
		$this->assertSame( 0, $this->runs(), 'git did not run the installed hook' );
		foreach ( array( $this->repo, $this->tree ) as $from ) {
			$check = $this->installer( $from, array( '--check' ) );
			$this->assertSame( 3, $check['code'], 'not called installed, as seen from ' . basename( $from ) );
			$this->assertSame( $value . "\n", $check['stdout'], 'the setting is given' );
		}
		$run = $gate();
		$this->assertSame( 0, $run['code'], 'only a hint: ' . $run['stdout'] . $run['stderr'] );
		$this->assertStringContainsString( 'core.hooksPath is set to "' . $value . '": git does not run the pre-push hook', $run['stderr'] );
		$this->assertStringContainsString( 'step 1 passed', $run['stdout'] );
		// Nothing is installed either, and what is there is left.
		file_put_contents( $installed, (string) file_get_contents( dirname( __DIR__, 3 ) . '/bin/hooks/pre-push' ) . "# an older version\n" );
		$before = (string) file_get_contents( $installed );
		$run    = $this->installer( $this->repo );
		$this->assertSame( 3, $run['code'], $run['stdout'] . $run['stderr'] );
		$this->assertStringContainsString( 'Nothing was installed', $run['stderr'] );
		$this->assertSame( $before, file_get_contents( $installed ) );

		// Unset, the installer and the check are as before.
		$this->git( $this->repo, 'config ' . $scope . '--unset core.hooksPath' );
		$run = $this->installer( $this->repo );
		$this->assertSame( 0, $run['code'], $run['stdout'] . $run['stderr'] );
		$this->assertSame( 0, $this->installer( $this->tree, array( '--check' ) )['code'] );
	}

	public function test_a_setting_that_names_the_repository_s_own_hooks_directory_changes_nothing(): void {
		$this->install();
		$this->git( $this->repo, 'config core.hooksPath .git/hooks' );
		$this->assertSame( 0, $this->installer( $this->repo, array( '--check' ) )['code'], 'named as from the working tree' );
		// As from the working tree the script is of, wherever it is started from.
		$started = SandboxGit::command( $this->sandbox, array( 'bash', $this->repo . '/bin/install-hooks.sh', '--check' ) );
		$this->assertSame( 0, $started['code'], 'started from another directory: ' . $started['stdout'] . $started['stderr'] );
		// From the linked worktree the same words name a directory that is not there: git runs no hook from it.
		$push = $this->push( $this->tree, 'HEAD:refs/heads/pushed' );
		$this->assertSame( 0, $push['code'], $push['stdout'] . $push['stderr'] );
		$this->assertSame( 0, $this->runs(), 'the control: git did not run the hook for a push from the linked worktree' );
		$this->assertSame( 3, $this->installer( $this->tree, array( '--check' ) )['code'], 'and the check, asked there, does not call it installed' );
		$this->git( $this->repo, 'config core.hooksPath ' . escapeshellarg( $this->repo . '/.git/../.git/hooks' ) );
		foreach ( array( $this->repo, $this->tree ) as $from ) {
			$this->assertSame( 0, $this->installer( $from, array( '--check' ) )['code'], 'named in another spelling, as seen from ' . basename( $from ) );
		}
		// The control: git runs the hook there.
		$push = $this->push( $this->tree, 'HEAD:refs/heads/pushed' );
		$this->assertSame( 0, $push['code'], $push['stdout'] . $push['stderr'] );
		$this->assertSame( 1, $this->runs() );
	}

	public function test_the_gate_says_in_one_line_when_the_hook_is_missing_and_runs_all_the_same(): void {
		copy( dirname( __DIR__, 3 ) . '/bin/gate.sh', $this->repo . '/bin/real-gate.sh' );
		$gate = function (): array {
			return SandboxGit::command(
				$this->repo,
				array( 'bash', $this->repo . '/bin/real-gate.sh', 'echo step-ran' ),
				array( 'WPCHECKPOINT_TEST_OUTPUT' => $this->sandbox . '/out' )
			);
		};
		$hint = 'the pre-push hook is not installed, or is not bin/hooks/pre-push as it is now; run bin/install-hooks.sh';
		$run  = $gate();
		$this->assertSame( 0, $run['code'], 'only a hint: ' . $run['stdout'] . $run['stderr'] );
		$this->assertStringContainsString( $hint, $run['stderr'] );
		$this->assertStringContainsString( 'step 1 passed', $run['stdout'] );
		$this->install();
		$run = $gate();
		$this->assertSame( 0, $run['code'], $run['stdout'] . $run['stderr'] );
		$this->assertSame( '', $run['stderr'], 'installed: nothing is said' );
		$this->assertStringContainsString( 'step 1 passed', $run['stdout'], 'the control: the gate ran' );
		// Where there is no repository there is no hook to miss.
		$apart = $this->sandbox . '/apart';
		mkdir( $apart . '/bin/hooks', 0777, true );
		foreach ( array( 'gate.sh', 'install-hooks.sh', 'hooks/pre-push' ) as $script ) {
			copy( dirname( __DIR__, 3 ) . '/bin/' . $script, $apart . '/bin/' . $script );
		}
		$run = SandboxGit::command( $apart, array( 'bash', $apart . '/bin/gate.sh', 'echo step-ran' ), array( 'WPCHECKPOINT_TEST_OUTPUT' => $this->sandbox . '/out' ) );
		$this->assertSame( 0, $run['code'], $run['stdout'] . $run['stderr'] );
		$this->assertSame( '', $run['stderr'] );
		$this->assertStringContainsString( 'step 1 passed', $run['stdout'] );
	}
}
