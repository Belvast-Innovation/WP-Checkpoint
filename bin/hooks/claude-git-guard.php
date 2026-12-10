<?php
/**
 * The judging of bin/hooks/claude-git-guard.sh: reads a tool call of Claude Code (JSON, standard input) and ends with
 * status 0 (let through) or 2 (refused, the reason on the error output).
 *
 * Refused: a call of the Bash tool in which one of these git commands stands together with any other command
 * (joined by &&, ||, ;, |, & or a new line; a single "cd <directory> &&" in front is not counted):
 *
 *   git stash           every form but "stash list" and "stash show" (push, pop, apply, drop, clear, ...)
 *   git restore
 *   git reset --hard
 *   git clean
 *   git checkout        every form but "checkout --detach <revision>" and "checkout -b <new branch>" without -f and
 *                       without "--"; whether an argument names a file is not looked at
 *   git switch          with -f, --force or --discard-changes
 *
 * Each of them alone in a call is let through. Where it cannot be told what would run (eval, bash -c, sh -c, a here
 * document, a command substitution) and the text names git and one of these commands, the call is refused.
 *
 * The command is read as text, not parsed as the shell parses it: a separator inside a quoted argument counts as a
 * separator, and the words "git stash" inside a quoted argument count as the command. Both err towards refusing.
 *
 * Not seen: git reached through an alias, a script or a function that does not have the words in the call, or
 * through xargs reading the command from elsewhere; a call that only names the script.
 */

const GUARD_REFUSE = 2;

/**
 * Refuse.
 *
 * @param string $why The reason.
 * @return void
 */
function guard_refuse( string $why ): void {
	fwrite( STDERR, 'claude-git-guard: ' . $why . "\n" );
	exit( GUARD_REFUSE );
}

set_error_handler(
	static function ( int $level, string $message ): bool {
		guard_refuse( 'the check failed (' . $message . '); the call is refused.' );
		return true;
	}
);
set_exception_handler(
	static function ( Throwable $e ): void {
		guard_refuse( 'the check failed (' . get_class( $e ) . '); the call is refused.' );
	}
);

/**
 * Whether the words after "git checkout" are a form that may stand with other commands: "--detach <revision>" or
 * "-b <new branch>", -q or --quiet allowed, without -f, --force and "--".
 *
 * @param string[] $words The words after "checkout".
 * @return bool
 */
function guard_checkout_may_chain( array $words ): bool {
	$rest = array();
	$skip = false;
	foreach ( $words as $word ) {
		if ( $skip ) {
			$skip = false; // The file a redirection names.
			continue;
		}
		if ( 1 === preg_match( '/\A[0-9]*(?:>>?|<)(.*)\z/', $word, $m ) ) {
			$skip = '' === $m[1]; // A redirection is no word of the command (2>&1, >out.txt, > out.txt).
			continue;
		}
		if ( '--' === $word || '--force' === $word || 1 === preg_match( '/\A-[A-Za-z]*f[A-Za-z]*\z/', $word ) ) {
			return false;
		}
		if ( '-q' !== $word && '--quiet' !== $word ) {
			$rest[] = $word;
		}
	}
	return 2 === count( $rest ) && in_array( $rest[0], array( '--detach', '-b' ), true ) && '-' !== substr( $rest[1], 0, 1 );
}

/**
 * The git commands of one command of the call that may not stand with others, as the refusal names them after the
 * word git (the names are kept without it: this script runs no git, and the scan for scripts that do, GitUsageTest,
 * reads a quoted command line of git as one).
 *
 * @param string $segment One command.
 * @return string[]
 */
function guard_listed( string $segment ): array {
	$words = preg_split( '/\s+/', trim( $segment ), -1, PREG_SPLIT_NO_EMPTY );
	$found = array();
	$count = count( $words );
	for ( $i = 0; $i < $count; $i++ ) {
		// The word git, however it is reached (sudo git, env X=1 git, /usr/bin/git, "(git").
		if ( 1 !== preg_match( '/(?:\A|[\/(])git\z/', $words[ $i ] ) ) {
			continue;
		}
		$j = $i + 1;
		// git's own options before the command: -C <dir>, -c <name=value>, and the ones in one word.
		while ( $j < $count && '-' === substr( $words[ $j ], 0, 1 ) ) {
			$j += in_array( $words[ $j ], array( '-C', '-c', '--git-dir', '--work-tree', '--namespace' ), true ) ? 2 : 1;
		}
		if ( $j >= $count ) {
			continue;
		}
		$command = trim( $words[ $j ], '"\'();' );
		$after   = array();
		for ( $k = $j + 1; $k < $count; $k++ ) {
			$after[] = trim( $words[ $k ], '"\'();' );
		}
		switch ( $command ) {
			case 'stash':
				if ( ! in_array( $after[0] ?? '', array( 'list', 'show' ), true ) ) {
					$found[] = 'stash';
				}
				break;
			case 'restore':
			case 'clean':
				$found[] = $command;
				break;
			case 'reset':
				if ( in_array( '--hard', $after, true ) ) {
					$found[] = 'reset --hard';
				}
				break;
			case 'checkout':
				if ( ! guard_checkout_may_chain( $after ) ) {
					$found[] = 'checkout (any form but "--detach <revision>" and "-b <new branch>")';
				}
				break;
			case 'switch':
				foreach ( $after as $word ) {
					if ( '--force' === $word || '--discard-changes' === $word || 1 === preg_match( '/\A-[A-Za-z]*f[A-Za-z]*\z/', $word ) ) {
						$found[] = 'switch that discards changes';
						break;
					}
				}
				break;
		}
	}
	return $found;
}

$input = stream_get_contents( STDIN );
if ( false === $input || '' === trim( $input ) ) {
	guard_refuse( 'the tool call could not be read from standard input; the call is refused.' );
}
$call = json_decode( $input, true );
if ( ! is_array( $call ) ) {
	guard_refuse( 'the tool call is not JSON that can be read; the call is refused.' );
}
if ( 'Bash' !== ( $call['tool_name'] ?? null ) ) {
	exit( 0 ); // Not the Bash tool: nothing of this hook's.
}
$command = $call['tool_input']['command'] ?? null;
if ( ! is_string( $command ) ) {
	guard_refuse( 'the Bash call has no command that can be read; the call is refused.' );
}

// Where what would run cannot be told from the text, a call that names git and one of the commands is refused.
$names = 1 === preg_match( '/\bgit\b/', $command ) && 1 === preg_match( '/\b(?:stash|restore|reset|clean|checkout|switch)\b/', $command );
if ( $names && 1 === preg_match( '/\beval\b|\b(?:ba|z|da|k)?sh\s+(?:-[A-Za-z]*\s+)*-[A-Za-z]*c\b|<<|\$\(|`/', $command ) ) {
	guard_refuse( 'the call names git with stash, restore, reset, clean, checkout or switch, and what it would run cannot be told from its text (eval, a shell started with -c, a here document or a command substitution). Run the git command alone in one call.' );
}

$text     = preg_replace( '/\A\s*cd\s+(?:"[^"]*"|\'[^\']*\'|[^\s;&|]+)\s*&&/', '', $command, 1 );
$segments = is_string( $text ) ? preg_split( '/&&|\|\||;|\||\n|(?<![>&])&(?![>&])/', $text ) : false;
if ( ! is_array( $segments ) ) {
	guard_refuse( 'the command could not be taken apart; the call is refused.' );
}
$segments = array_values(
	array_filter(
		$segments,
		static function ( string $segment ): bool {
			return '' !== trim( $segment );
		}
	)
);
$listed   = array();
foreach ( $segments as $segment ) {
	$listed = array_merge( $listed, guard_listed( $segment ) );
}
if ( array() !== $listed && count( $segments ) > 1 ) {
	guard_refuse( sprintf( '%s stands in one call with other commands. It changes the working tree in a way that is hard to take back: run it alone in one call, and look at its exit status and output before the next command.', implode(
			', ',
			array_map(
				static function ( string $name ): string {
					return 'git ' . $name;
				},
				array_unique( $listed )
			)
		) ) );
}
exit( 0 );
