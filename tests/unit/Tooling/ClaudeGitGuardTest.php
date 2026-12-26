<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;
use WPCheckpoint\Tests\Fixtures\Sandbox;

/**
 * bin/hooks/claude-git-guard.sh, the hook .claude/settings.json runs before a call of Claude Code's Bash tool: a git
 * command that changes the working tree in a way that is hard to take back is let through alone and refused (status
 * 2) when it stands with other commands; a command that edits a file in place (sed -i, perl -i, ruby -i, awk -i
 * inplace) is refused alone or not; a call that cannot be judged is refused. A call without the words git, sed, perl,
 * ruby and awk in it is let through whatever is wrong with the hook; where the hook itself fails, a call with one of
 * them is refused.
 *
 * The hook only reads the call's text: no command of a test is run, and no git.
 */
final class ClaudeGitGuardTest extends TestCase {

	/** @var string */
	private $sandbox = '';

	protected function setUp(): void {
		parent::setUp();
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'A shell script.' );
		}
		$this->sandbox = Sandbox::make( 'claude-git-guard' );
	}

	protected function tearDown(): void {
		if ( '' !== $this->sandbox ) {
			Sandbox::remove( $this->sandbox );
		}
		parent::tearDown();
	}

	/**
	 * The hook in the repository.
	 */
	private static function hook(): string {
		return dirname( __DIR__, 3 ) . '/bin/hooks/claude-git-guard.sh';
	}

	/**
	 * Run a hook with what it is given on standard input.
	 *
	 * @param string|null $input What it reads; null for a standard input that is closed.
	 * @param string      $hook  The script ('' for the repository's).
	 * @param string      $path  PATH ('' for this process's).
	 * @return array{0: int, 1: string, 2: string} Its status, standard output and error output.
	 */
	private function run_hook( $input, string $hook = '', string $path = '' ): array {
		$pipes   = array();
		$process = proc_open(
			array( '/bin/sh', '' === $hook ? self::hook() : $hook ),
			array(
				0 => null === $input ? array( 'file', $this->sandbox . '/no-such-directory/input', 'r' ) : array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			null,
			array( 'PATH' => '' === $path ? (string) getenv( 'PATH' ) : $path )
		);
		if ( ! is_resource( $process ) ) {
			// The input could not be opened: as the hook is started with a standard input that cannot be read.
			return array( -1, '', 'not started' );
		}
		if ( null !== $input ) {
			// A hook that ends before it reads (nothing on its PATH) closes the pipe: the write then fails with a
			// broken pipe, by a race with the child's exit. What the hook answered is its status and output, read below.
			@fwrite( $pipes[0], $input ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
			fclose( $pipes[0] );
		}
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		return array( proc_close( $process ), $out, $err );
	}

	/**
	 * The hook's answer to a command of the Bash tool.
	 *
	 * @param string $command The command.
	 * @return array{0: int, 1: string, 2: string}
	 */
	private function judge( string $command ): array {
		return $this->run_hook(
			(string) json_encode(
				array(
					'tool_name'  => 'Bash',
					'tool_input' => array( 'command' => $command ),
				)
			)
		);
	}

	/**
	 * The git commands that may not stand with other commands.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function listed(): array {
		$out = array();
		foreach ( array(
			'git stash',
			'git stash -q',
			'git stash push -m work',
			'git stash pop',
			'git stash apply',
			'git stash drop',
			'git stash clear',
			'git restore src/a.php',
			'git restore --source=HEAD --staged --worktree src/a.php',
			'git reset --hard',
			'git reset --hard HEAD~1',
			'git clean -fd',
			'git clean -n',
			'git checkout main',
			'git checkout -- src/a.php',
			'git checkout -q 265bcc6 -- src/a.php',
			'git checkout src/a.php',
			'git checkout -f --detach 265bcc6',
			'git checkout --force -b new',
			'git checkout -B new',
			'git checkout -b new origin/main',
			'git checkout --detach 265bcc6 src/a.php',
			'git checkout --detach',
			'git switch -f main',
			'git switch --force main',
			'git switch --discard-changes main',
			'git -C ../other clean -fd',
			'git -c core.hooksPath=/dev/null stash',
			'/usr/bin/git stash',
			'sudo git clean -fd',
		) as $command ) {
			$out[ $command ] = array( $command );
		}
		return $out;
	}

	/**
	 * @dataProvider listed
	 */
	public function test_a_listed_command_is_let_through_alone_and_refused_with_another_command( string $command ): void {
		list( $status, , $err ) = $this->judge( $command );
		$this->assertSame( 0, $status, 'alone: ' . $err );
		$this->assertSame( 0, $this->judge( 'cd /somewhere/else && ' . $command )[0], 'alone, in another directory' );
		foreach ( array(
			$command . ' && echo done',
			'echo first && ' . $command,
			$command . ' || echo failed',
			$command . '; echo done',
			$command . ' | cat',
			$command . "\necho done",
			$command . ' & echo meanwhile',
			'cd /a && cd /b && ' . $command,
		) as $joined ) {
			list( $status, $out, $err ) = $this->judge( $joined );
			$this->assertSame( 2, $status, 'refused: ' . $joined );
			$this->assertSame( '', $out, $joined );
			$this->assertStringContainsString( 'stands in one call with other commands', $err, $joined );
			$this->assertStringContainsString( 'run it alone in one call', $err, $joined );
		}
	}

	public function test_the_command_that_went_wrong_is_refused_and_both_of_its_git_commands_are_named(): void {
		list( $status, , $err ) = $this->judge( 'cd /repo && WPCHECKPOINT_TEST_SUITE=unit vendor/bin/phpunit --testsuite unit --filter AnswerReadsTest 2>&1 | tail -4; git stash -q && git checkout -q 265bcc6 -- src/Support/Uninstaller.php 2>/dev/null; echo skip' );
		$this->assertSame( 2, $status );
		$this->assertStringContainsString( 'git stash', $err );
		$this->assertStringContainsString( 'git checkout', $err );
		// As it was asked for: a test command, the two git commands and an echo, all joined by &&.
		$this->assertSame( 2, $this->judge( 'vendor/bin/phpunit --filter AnswerReadsTest && git stash -q && git checkout -q 265bcc6 -- src/Support/Uninstaller.php && echo skip' )[0] );
	}

	/**
	 * What the work does every day, joined with other commands, and git commands that are not listed.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function let_through(): array {
		$out = array();
		foreach ( array(
			'git switch main && git pull',
			'git fetch -q origin && git checkout -q --detach 265bcc6db5a8 && sh bin/test-integration.sh',
			'git checkout --detach 265bcc6 && ls',
			'git checkout -b fix-something && git status',
			'git checkout -q -b fix-something 2>&1; git status',
			'git checkout --detach 265bcc6 > /dev/null 2> err.txt && git status',
			'git stash list | head -3',
			'git stash show -p && git status',
			'git reset --soft HEAD~1 && git status',
			'git reset HEAD src/a.php && git status',
			'git switch -c new && git status',
			'git switch --detach 265bcc6 && git status',
			'git merge --no-ff other && git status',
			'git rebase main && git status',
			'git cherry-pick 265bcc6 && git status',
			'git commit --amend --no-edit && git status',
			'git add -A src && git commit -q -s -m "A restore proves it" && git push -q origin wip/x',
			'git status --short | head -3; git log -1 --format=%H 2>&1',
			'bin/gate.sh > out.txt 2>&1 && git add a && git commit -m x && git push',
			'ls && echo "nothing of git here: stash, restore, clean"',
			'bash -c "ls -la"',
			"python3 - <<'E'\nprint( 1 )\nE",
			'H=$(git rev-parse HEAD) && echo $H',
		) as $command ) {
			$out[ $command ] = array( $command );
		}
		return $out;
	}

	/**
	 * @dataProvider let_through
	 */
	public function test_what_is_not_listed_is_let_through_joined_with_other_commands( string $command ): void {
		list( $status, $out, $err ) = $this->judge( $command );
		$this->assertSame( array( 0, '', '' ), array( $status, $out, $err ), $command );
	}

	public function test_a_call_whose_commands_cannot_be_told_from_its_text_is_refused_when_it_names_git_and_a_listed_command(): void {
		foreach ( array(
			'eval "git stash"',
			'eval "$cleanup" && git clean -fd',
			'bash -c "git clean -fd"',
			'sh -c \'git restore .\'',
			'bash -lc "git reset --hard"',
			"bash <<'SH'\ngit stash\nSH",
			'echo $(git stash)',
			'echo `git clean -fd`',
			'git checkout --detach $(git rev-parse origin/main) && ls',
		) as $command ) {
			list( $status, $out, $err ) = $this->judge( $command );
			$this->assertSame( 2, $status, $command );
			$this->assertSame( '', $out, $command );
			$this->assertStringContainsString( 'cannot be told from its text', $err, $command );
		}
		// The controls: the same shapes without a listed command are let through (the provider above has more).
		$this->assertSame( 0, $this->judge( 'eval "ls"' )[0] );
		$this->assertSame( 0, $this->judge( 'echo $(git rev-parse HEAD)' )[0] );
	}

	/**
	 * Commands that edit a file in place, one of each form.
	 *
	 * @return array<string, array{0: string, 1: string}> The command and the edit the refusal names.
	 */
	public function in_place(): array {
		$out = array();
		foreach ( array(
			array( "sed -i 's/a/b/' a.txt", 'sed -i' ),
			array( "sed -i.bak -e 's/a/b/' a.txt", 'sed -i' ),
			array( "sed -i'' 's/a/b/' a.txt", 'sed -i' ),
			array( "sed -I '' 's/a/b/' a.txt", 'sed -i' ),
			array( "sed --in-place 's/a/b/' a.txt", 'sed -i' ),
			array( "sed --in-place=.bak 's/a/b/' a.txt", 'sed -i' ),
			array( "sed --in 's/a/b/' a.txt", 'sed -i' ),
			array( "sed -ni 'p' a.txt", 'sed -i' ),
			array( "sed -Ei 's/a+/b/' a.txt", 'sed -i' ),
			array( "sed -ie 's/a/b/' a.txt", 'sed -i' ),
			array( "sed -n -e 'p' a.txt -i", 'sed -i' ),
			array( "sed '-i' 's/a/b/' a.txt", 'sed -i' ),
			array( "'sed' -i 's/a/b/' a.txt", 'sed -i' ),
			array( "sed -e 's/a/b/' -i a.txt", 'sed -i' ),
			array( 'gsed -i s/a/b/ a.txt', 'sed -i' ),
			array( '/usr/bin/sed -i s/a/b/ a.txt', 'sed -i' ),
			array( 'sudo sed -i s/a/b/ a.txt', 'sed -i' ),
			array( 'env LC_ALL=C sed -i s/a/b/ a.txt', 'sed -i' ),
			array( 'xargs sed -i s/a/b/ < list.txt', 'sed -i' ),
			array( "find src -name '*.php' -exec sed -i 's/a/b/' {} +", 'sed -i' ),
			array( '(sed -i s/a/b/ a.txt)', 'sed -i' ),
			array( 'ls && sed -i s/a/b/ a.txt', 'sed -i' ),
			array( 'sed -i s/a/b/ a.txt && git add a.txt', 'sed -i' ),
			array( "perl -i -pe 's/a/b/' a.txt", 'perl -i' ),
			array( "perl -pi -e 's/a/b/' a.txt", 'perl -i' ),
			array( "perl -pie 's/a/b/' a.txt", 'perl -i' ),
			array( "perl -i.bak -pe 's/a/b/' a.txt", 'perl -i' ),
			array( "perl -lpi -e 's/a/b/' a.txt", 'perl -i' ),
			array( "perl -0777 -pi -e 's/a/b/' a.txt", 'perl -i' ),
			array( "perl -0777pi -e 's/a/b/' a.txt", 'perl -i' ),
			array( "perl -pe 's/a/b/' -i a.txt", 'perl -i' ),
			array( "perl -w -i -p -e 's/a/b/' a.txt", 'perl -i' ),
			array( "perl -I lib -pi -e 's/a/b/' a.txt", 'perl -i' ),
			array( "perl -le 'print' -i a.txt", 'perl -i' ),
			array( 'perl -0x0Api -e 1 a.txt', 'perl -i' ),
			array( "ruby -i -pe 'sub(/a/, %q(b))' a.txt", 'ruby -i' ),
			array( "ruby -pi -e 'sub(/a/, %q(b))' a.txt", 'ruby -i' ),
			array( "gawk -i inplace '{ print }' a.txt", 'awk -i inplace' ),
			array( "awk -i inplace '{ print }' a.txt", 'awk -i inplace' ),
			array( "gawk -iinplace '{ print }' a.txt", 'awk -i inplace' ),
			array( "gawk --include=inplace '{ print }' a.txt", 'awk -i inplace' ),
			array( "gawk --include inplace '{ print }' a.txt", 'awk -i inplace' ),
			array( "gawk -v n=1 -i inplace '{ print }' a.txt", 'awk -i inplace' ),
			array( "sed -i -e '' /dev/null", 'sed -i' ),
		) as $given ) {
			$out[ $given[0] ] = $given;
		}
		return $out;
	}

	/**
	 * @dataProvider in_place
	 */
	public function test_an_edit_in_place_is_refused_alone_and_with_other_commands( string $command, string $named ): void {
		foreach ( array( $command, 'cd /somewhere/else && ' . $command, $command . ' && echo done' ) as $given ) {
			list( $status, $out, $err ) = $this->judge( $given );
			$this->assertSame( 2, $status, 'refused: ' . $given );
			$this->assertSame( '', $out, $given );
			$this->assertStringContainsString( $named . ' edits a file in place', $err, $given );
			$this->assertStringContainsString( 'Change files with the Edit or Write tool', $err, $given );
		}
	}

	/**
	 * What reads with these programs, the words in quotes or as no command, and other options with an i in them.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function in_place_let_through(): array {
		$out = array();
		foreach ( array(
			"sed -n '1,5p' a.txt",
			'sed -n 1,5p a.txt | head -3',
			"sed 's/a/b/' a.txt > /dev/null",
			"sed -e 's/a/b/' -f script.sed a.txt",
			"sed -n -l 5 'l' a.txt",
			"sed --expression='s/a/b/' a.txt",
			"sed -n 'p' -- -i",
			'sed -es/x/i/ a.txt',
			"awk '{ print }' -i inplace",
			'grep -i x a.txt',
			'grep -rni sed src',
			'ls -i',
			"grep -n 'sed -i' CLAUDE.md",
			'grep -n "perl -pi" CLAUDE.md && echo found',
			'git commit -s -m "Refuse sed -i and perl -pi in the hook" && git push',
			"git log --grep='sed -i' --oneline",
			'echo used && ls -li',
			"perl -ne 'print if /x/' a.txt",
			"perl -MList::Util=sum -le 'print sum( 1, 2 )'",
			"perl -Ilib -e 'print 1'",
			"perl -e 'print 1' a.txt -i",
			"ruby -e 'puts 1'",
			"ruby -rjson -e 'puts 1'",
			"awk '{ print \$1 }' a.txt",
			"awk -F: '{ print \$1 }' a.txt",
			"awk -v i=1 '{ print i }' a.txt",
			"gawk -i other.awk '{ print }' a.txt",
			"awk '{ print }' -i a.txt",
			'echo $(sed -n 1p a.txt)',
			"bash -c 'sed -n 1p a.txt'",
			'n=$(find . -name a -print) && sed -n 1p a.txt',
		) as $command ) {
			$out[ $command ] = array( $command );
		}
		return $out;
	}

	/**
	 * @dataProvider in_place_let_through
	 */
	public function test_what_does_not_edit_a_file_in_place_is_let_through( string $command ): void {
		list( $status, $out, $err ) = $this->judge( $command );
		$this->assertSame( array( 0, '', '' ), array( $status, $out, $err ), $command );
	}

	public function test_an_edit_in_place_where_the_commands_cannot_be_told_from_the_text_is_refused(): void {
		// In quotes: only the reading of the text as it is finds them.
		foreach ( array(
			"bash -c 'sed -i s/a/b/ a.txt'"                    => 'sed -i',
			'sh -c "perl -pi -e 1 a.txt"'                      => 'perl -i',
			'eval "sed -i s/a/b/ a.txt"'                       => 'sed -i',
			'echo "$(sed -i s/a/b/ a.txt)"'                    => 'sed -i',
			'echo "`ruby -pi -e 1 a.txt`"'                     => 'ruby -i',
			"x=\$(ls) && echo \"\$(gawk -i inplace 1 a.txt)\"" => 'awk -i inplace',
		) as $command => $named ) {
			list( $status, $out, $err ) = $this->judge( $command );
			$this->assertSame( 2, $status, $command );
			$this->assertSame( '', $out, $command );
			$this->assertStringContainsString( $named . ' edits a file in place in a call whose commands cannot be told from its text', $err, $command );
		}
		// A here document is no quote: its lines are commands to the first reading already. A commit message given in
		// one that mentions an edit in place is refused with it (a message given with -m is let through, above).
		foreach ( array(
			"bash <<'SH'\nsed -i s/a/b/ a.txt\nSH"             => 'sed -i',
			"git commit -s -F - <<'EOF'\nUse sed -i here\nEOF" => 'sed -i',
		) as $command => $named ) {
			list( $status, , $err ) = $this->judge( $command );
			$this->assertSame( 2, $status, $command );
			$this->assertStringContainsString( $named . ' edits a file in place', $err, $command );
		}
		// The controls: the same shapes with the quoted text alone are let through (the provider above has more).
		$this->assertSame( 0, $this->judge( "grep -n 'sed -i s/a/b/ a.txt' CLAUDE.md" )[0] );
		$this->assertSame( 0, $this->judge( "bash -c 'sed -n 1p a.txt'" )[0] );
	}

	public function test_another_tool_is_none_of_the_hooks_business(): void {
		$this->assertSame(
			0,
			$this->run_hook(
				(string) json_encode(
					array(
						'tool_name'  => 'Read',
						'tool_input' => array( 'file_path' => '/git stash && git clean' ), // The word is there: the judging is asked.
					)
				)
			)[0]
		);
	}

	public function test_input_that_names_git_and_cannot_be_understood_is_refused_and_input_without_the_word_is_let_through(): void {
		// The control: the same runner lets a call through, and refuses one.
		$this->assertSame( 0, $this->judge( 'git status' )[0] );
		$this->assertSame( 2, $this->judge( 'git stash && ls' )[0] );
		foreach ( array(
			'not JSON'                    => array( 'git status', 'is not JSON that can be read' ),
			'JSON cut short'              => array( '{"tool_name":"Bash","tool_input":{"command":"git status"', 'is not JSON that can be read' ),
			'JSON that is no object'      => array( '"git"', 'is not JSON that can be read' ),
			'a Bash call without command' => array( '{"tool_name":"Bash","tool_input":{"note":"git"}}', 'has no command that can be read' ),
			'a command that is no text'   => array( '{"tool_name":"Bash","tool_input":{"command":["git","stash"]}}', 'has no command that can be read' ),
		) as $case => $given ) {
			list( $status, $out, $err ) = $this->run_hook( $given[0] );
			$this->assertSame( 2, $status, $case );
			$this->assertSame( '', $out, $case );
			$this->assertStringContainsString( $given[1], $err, $case );
			$this->assertStringContainsString( 'the call is refused', $err, $case );
		}
		// Without the word git in it, the input is none of the hook's, whatever it is.
		foreach ( array(
			'nothing on standard input'    => '',
			'only white space'             => "  \n",
			'not JSON'                     => 'ls -la',
			'JSON cut short'               => '{"tool_name":"Bash","tool_input":{"command":"ls"',
			'a Bash call without command'  => '{"tool_name":"Bash","tool_input":{}}',
			'a call without a tool\'s name' => '{"tool_input":{"command":"ls"}}',
		) as $case => $given ) {
			$this->assertSame( array( 0, '', '' ), $this->run_hook( $given ), $case );
		}
		// A call of the Bash tool that has the word but no tool's name is not the Bash tool's: let through by the judging.
		$this->assertSame( 0, $this->run_hook( '{"tool_input":{"command":"git stash && ls"}}' )[0] );
	}

	public function test_a_standard_input_that_is_a_directory_is_refused(): void {
		$pipes   = array();
		$process = proc_open(
			'/bin/sh ' . escapeshellarg( self::hook() ) . ' < ' . escapeshellarg( $this->sandbox ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			null,
			array( 'PATH' => (string) getenv( 'PATH' ) )
		);
		$this->assertIsResource( $process );
		stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		$this->assertSame( 2, proc_close( $process ), $err );
		$this->assertStringContainsString( 'the call is refused', $err );
	}

	/**
	 * A copy of the hook in the sandbox, with what is given as its judging script (null for none).
	 *
	 * @param string|null $judging PHP source.
	 * @return string The copy's path.
	 */
	private function copy_with( $judging ): string {
		$dir = $this->sandbox . '/hooks-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );
		copy( self::hook(), $dir . '/claude-git-guard.sh' );
		if ( null !== $judging ) {
			file_put_contents( $dir . '/claude-git-guard.php', $judging );
		}
		return $dir . '/claude-git-guard.sh';
	}

	public function test_where_the_hook_itself_fails_a_call_that_names_git_is_refused_and_any_other_is_let_through(): void {
		$call = static function ( string $command ): string {
			return (string) json_encode(
				array(
					'tool_name'  => 'Bash',
					'tool_input' => array( 'command' => $command ),
				)
			);
		};
		// The control: a copy with the real judging script lets both calls through.
		$real = $this->copy_with( (string) file_get_contents( dirname( self::hook() ) . '/claude-git-guard.php' ) );
		$this->assertSame( 0, $this->run_hook( $call( 'ls' ), $real )[0] );
		$this->assertSame( 0, $this->run_hook( $call( 'git status' ), $real )[0] );
		foreach ( array( 'sed -n 1p a.txt', 'perl -ne print a.txt', 'ruby -e 1', 'awk 1 a.txt' ) as $command ) {
			$this->assertSame( array( 0, '', '' ), $this->run_hook( $call( $command ), $real ), 'the control: ' . $command );
		}

		// A PATH with what the hook itself needs (cat, dirname) and no php.
		$bin = $this->sandbox . '/without-php';
		mkdir( $bin );
		foreach ( array( 'cat', 'dirname' ) as $tool ) {
			$found = trim( (string) shell_exec( 'command -v ' . $tool ) );
			$this->assertNotSame( '', $found, 'the control: ' . $tool . ' is found' );
			symlink( $found, $bin . '/' . $tool );
		}

		foreach ( array(
			'the judging script is not there (a commit without it is checked out)' => array( $this->copy_with( null ), '', 'claude-git-guard.php is not beside the hook' ),
			'the judging script cannot be parsed'                                  => array( $this->copy_with( "<?php\nthis is no php (\n" ), '', 'the check ended with status 255' ),
			'the judging script ends with another status'                          => array( $this->copy_with( "<?php\nexit( 1 );\n" ), '', 'the check ended with status 1' ),
			'the judging script ends with a status above 2'                        => array( $this->copy_with( "<?php\nexit( 3 );\n" ), '', 'the check ended with status 3' ),
			'no php'                                                               => array( $real, $bin, 'php is not found' ),
		) as $case => $given ) {
			// Without the word git: let through, and nothing said. What puts the working copy right is among these.
			foreach ( array( 'ls -la', 'composer install', 'vendor/bin/phpunit --filter X && echo done' ) as $command ) {
				$this->assertSame( array( 0, '', '' ), $this->run_hook( $call( $command ), $given[0], $given[1] ), $case . ': ' . $command );
			}
			// With one of the words: refused, with what failed and how to go on. A command that would be let through
			// alone, and a command that only reads, too: each word is one the hook hands to the judging.
			foreach ( array( 'git status', 'git switch main', 'git stash && ls', 'sed -n 1p a.txt', 'perl -ne print a.txt', 'ruby -e 1', 'awk 1 a.txt' ) as $command ) {
				list( $status, $out, $err ) = $this->run_hook( $call( $command ), $given[0], $given[1] );
				$this->assertSame( 2, $status, $case . ': ' . $command );
				$this->assertSame( '', $out, $case );
				$this->assertStringContainsString( $given[2], $err, $case . ': ' . $command );
				$this->assertStringContainsString( 'a call that names git, sed, perl, ruby or awk is refused', $err, $case . ': ' . $command );
				$this->assertStringContainsString( 'To go on: run a command without the words git, sed, perl, ruby and awk in it', $err, $case . ': how to go on' );
			}
		}

		// Nothing at all on the PATH: the hook cannot read its input, and cannot tell whether the call names git.
		list( $status, , $err ) = $this->run_hook( $call( 'ls' ), $real, $this->sandbox . '/empty-path' );
		$this->assertSame( 2, $status, 'nothing on the PATH' );
		$this->assertStringContainsString( 'could not be read from standard input', $err );
	}

	public function test_an_error_inside_the_judging_refuses_the_call(): void {
		// The judging script's own handlers: a warning or an exception in it ends with 2, not with PHP's status.
		$source = (string) file_get_contents( dirname( self::hook() ) . '/claude-git-guard.php' );
		$marker = '$input = stream_get_contents( STDIN );';
		$this->assertSame( 1, substr_count( $source, $marker ), 'the control: the place the failure is put' );
		foreach ( array(
			'a warning'    => 'trigger_error( "simulated", E_USER_WARNING );',
			'an exception' => 'throw new \RuntimeException( "simulated" );',
		) as $case => $failure ) {
			list( $status, $out, $err ) = $this->run_hook( '{"tool_name":"Bash","tool_input":{"command":"git status"}}', $this->copy_with( str_replace( $marker, $failure . "\n" . $marker, $source ) ) );
			$this->assertSame( 2, $status, $case . ': ' . $err );
			$this->assertSame( '', $out, $case );
			$this->assertStringContainsString( 'the check failed', $err, $case );
			$this->assertStringContainsString( 'the call is refused', $err, $case );
		}
	}

	public function test_the_settings_run_the_hook_before_the_bash_tool(): void {
		$root     = dirname( __DIR__, 3 );
		$settings = json_decode( (string) file_get_contents( $root . '/.claude/settings.json' ), true );
		$this->assertIsArray( $settings );
		$found = array();
		foreach ( (array) ( $settings['hooks']['PreToolUse'] ?? array() ) as $entry ) {
			foreach ( (array) ( $entry['hooks'] ?? array() ) as $hook ) {
				$found[] = array( $entry['matcher'] ?? null, $hook['type'] ?? null, $hook['command'] ?? null );
			}
		}
		$this->assertSame( array( array( 'Bash', 'command', '"$CLAUDE_PROJECT_DIR"/bin/hooks/claude-git-guard.sh' ) ), $found );
		$this->assertTrue( is_executable( self::hook() ), 'the hook can be run' );
		$this->assertFileExists( dirname( self::hook() ) . '/claude-git-guard.php' );
	}

	public function test_neither_the_settings_nor_the_hooks_are_among_what_the_plugin_ships(): void {
		$build = (string) file_get_contents( dirname( __DIR__, 3 ) . '/bin/build-dist.sh' );
		$this->assertSame( 1, preg_match( '/^SHIP=\(([^)]*)\)$/m', $build, $m ), 'the control: the list is read' );
		$ships = preg_split( '/\s+/', trim( $m[1] ) );
		$this->assertContains( 'src', $ships, 'the control: it is the list of what ships' );
		$this->assertNotContains( 'bin', $ships );
		$this->assertNotContains( '.claude', $ships );
		$this->assertStringContainsString( 'a name', $build );
		$this->assertStringContainsString( 'beginning with a dot (.claude', $build, 'and the package\'s own check refuses a name that begins with a dot' );
	}
}
