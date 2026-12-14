<?php
/**
 * The judging of bin/hooks/claude-git-guard.sh: reads a tool call of Claude Code (JSON, standard input) and ends with
 * status 0 (let through) or 2 (refused, the reason on the error output).
 *
 * Refused, alone in a call or not: a command that edits a file in place, in place of the Edit and Write tools.
 *
 *   sed, gsed           -i, -i<suffix>, -I, --in-place[=<suffix>] (and the abbreviations getopt takes, --in, --in-p,
 *                       ...), and a group of short options with i or I in it before the one that takes an argument
 *                       (-ni, -Ei, -ie: GNU sed reads -ie as -i with the suffix "e"); anywhere after the word sed in
 *                       the command, as GNU sed reads options after its script too
 *   perl, ruby          the switch i in a group of switches (-i, -i.bak, -pi, -pie, -lpi, -0777 -pi, -pe '...' -i)
 *                       before a switch that takes the rest of the word as its argument (-e, -M, -I, ...: so
 *                       -MList::Util is no -i), up to the program's file or "--"
 *   awk, gawk           -i inplace, -iinplace, --include=inplace, --include inplace
 *
 * The word of the program may have a path before it (/usr/bin/sed), and may stand after any other word of the same
 * command: sudo sed, env X=1 sed, xargs sed, find ... -exec sed. Text in quotes is not a command: grep -n 'sed -i'
 * or a commit message that mentions it is let through. A quoted text that is one plain word ('-i', 'sed') is read as
 * that word, since the shell reads it so. Where it cannot be told what would run (eval, bash -c, sh -c, a here
 * document, a command substitution), the text in quotes is read as well, and a call in which it edits a file in place
 * is refused.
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
 * The command is read as text, not parsed as the shell parses it. For the git commands, a separator inside a quoted
 * argument counts as a separator, and the words "git stash" inside a quoted argument count as the command; for the
 * edits in place, an unquoted word sed (or perl, ruby, awk) followed in the same command by an option of an edit in
 * place counts, whatever the command (grep -rn sed src -i is refused). All of it errs towards refusing.
 *
 * Not seen: git, or an edit in place, reached through an alias, a function, a variable ($SED) or a script that does
 * not have the words in the call, or through xargs reading the command from elsewhere; a call that only names the
 * script. Files written in other ways are not looked at: python -c, php -r, node -e, a redirection (>, >>), tee, cp,
 * mv, dd, truncate, ed, ex, vim.
 */

const GUARD_REFUSE = 2;

/**
 * The word of a program that can edit a file in place, as it is matched: what is before it in the same word may be a
 * path, "(", "$(" or "`". The group is the program's name.
 */
const GUARD_EDITORS = '/(?:\A|[\/(`])(g?sed|perl|ruby|g?awk)\z/';

/**
 * The separators of commands in a call, as the text is cut.
 */
const GUARD_SEPARATORS = '/&&|\|\||;|\||\n|(?<![>&])&(?![>&])/';

/**
 * What can hide from the text what would run: eval, a shell started with -c, a here document, a command substitution.
 */
const GUARD_OPAQUE = '/\beval\b|\b(?:ba|z|da|k)?sh\s+(?:-[A-Za-z]*\s+)*-[A-Za-z]*c\b|<<|\$\(|`/';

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
 * The text with what is in quotes taken out: a quoted text that is one plain word (letters, digits and . / = + , : @
 * % - _) stays as that word, as the shell reads it ('-i' is -i); any other is put as the word Q. A backslash keeps
 * the character after it. A quote that is not closed leaves the rest as it is.
 *
 * @param string $command The call's text.
 * @return string
 */
function guard_unquoted( string $command ): string {
	$out    = '';
	$length = strlen( $command );
	for ( $i = 0; $i < $length; $i++ ) {
		$char = $command[ $i ];
		if ( '\\' === $char ) {
			$out .= substr( $command, $i, 2 );
			++$i;
			continue;
		}
		if ( '\'' !== $char && '"' !== $char ) {
			$out .= $char;
			continue;
		}
		$end = $i + 1;
		while ( $end < $length && $command[ $end ] !== $char ) {
			$end += ( '"' === $char && '\\' === $command[ $end ] ) ? 2 : 1;
		}
		if ( $end >= $length ) {
			return $out . substr( $command, $i );
		}
		$inside = substr( $command, $i + 1, $end - $i - 1 );
		$out   .= 1 === preg_match( '/\A[\w.\/=+,:@%-]+\z/', $inside ) ? $inside : 'Q';
		$i      = $end;
	}
	return $out;
}

/**
 * Whether the words after sed edit in place.
 *
 * @param string[] $after The words after the word sed in its command.
 * @return bool
 */
function guard_sed_in_place( array $after ): bool {
	$count = count( $after );
	for ( $k = 0; $k < $count; $k++ ) {
		$word = $after[ $k ];
		if ( '--' === $word ) {
			return false;
		}
		if ( '--' === substr( $word, 0, 2 ) ) {
			$name = explode( '=', $word, 2 )[0];
			if ( strlen( $name ) >= 3 && 0 === strpos( '--in-place', $name ) ) {
				return true;
			}
			if ( in_array( $word, array( '--expression', '--file', '--line-length' ), true ) ) {
				++$k; // Its argument is the next word.
			}
			continue;
		}
		if ( '-' !== substr( $word, 0, 1 ) || '-' === $word ) {
			continue; // The script or a file: GNU sed reads options after them too.
		}
		$letters = substr( $word, 1 );
		$length  = strlen( $letters );
		for ( $c = 0; $c < $length; $c++ ) {
			$letter = $letters[ $c ];
			if ( 'i' === $letter || 'I' === $letter ) {
				return true;
			}
			if ( false !== strpos( 'efl', $letter ) ) {
				if ( $c === $length - 1 ) {
					++$k; // Its argument is the next word.
				}
				break;
			}
		}
	}
	return false;
}

/**
 * Whether the switches after perl or ruby have i among them.
 *
 * @param string[] $after      The words after the program's word in its command.
 * @param string   $takes_rest The switches whose argument is the rest of their word.
 * @param string   $takes_next Of those, the ones whose argument is the next word when the rest is empty.
 * @return bool
 */
function guard_switch_in_place( array $after, string $takes_rest, string $takes_next ): bool {
	$count = count( $after );
	for ( $k = 0; $k < $count; $k++ ) {
		$word = $after[ $k ];
		if ( '--' === $word || '-' === $word || '-' !== substr( $word, 0, 1 ) ) {
			return false; // The program's file or "--": what follows is the program's.
		}
		if ( '--' === substr( $word, 0, 2 ) ) {
			continue; // A long option (ruby's --disable=..., perl's --help).
		}
		$letters = substr( $word, 1 );
		$length  = strlen( $letters );
		for ( $c = 0; $c < $length; $c++ ) {
			$letter = $letters[ $c ];
			if ( 'i' === $letter ) {
				return true;
			}
			if ( false !== strpos( $takes_rest, $letter ) ) {
				if ( $c === $length - 1 && false !== strpos( $takes_next, $letter ) ) {
					++$k;
				}
				break;
			}
			if ( 'l' === $letter || '0' === $letter ) {
				// -l and -0 take the octal digits after them (-0777, -l012), -0 also x and hex digits (-0x1F).
				$digits = ( '0' === $letter && $c + 1 < $length && 'x' === $letters[ $c + 1 ] ) ? '/[xX0-9a-fA-F]/' : '/[0-7]/';
				while ( $c + 1 < $length && 1 === preg_match( $digits, $letters[ $c + 1 ] ) ) {
					++$c;
				}
			}
		}
	}
	return false;
}

/**
 * Whether the options after awk load gawk's inplace extension.
 *
 * @param string[] $after The words after the word awk in its command.
 * @return bool
 */
function guard_awk_in_place( array $after ): bool {
	$count = count( $after );
	for ( $k = 0; $k < $count; $k++ ) {
		$word = $after[ $k ];
		if ( '--' === $word || '-' === $word || '-' !== substr( $word, 0, 1 ) ) {
			return false; // The program: what follows is its files.
		}
		if ( '--' === substr( $word, 0, 2 ) ) {
			$parts = explode( '=', $word, 2 );
			$takes = in_array( $parts[0], array( '--file', '--assign', '--exec', '--load', '--source', '--field-separator' ), true );
			if ( strlen( $parts[0] ) >= 5 && 0 === strpos( '--include', $parts[0] ) ) {
				$value = $parts[1] ?? ( $after[ $k + 1 ] ?? '' );
				if ( 0 === strpos( $value, 'inplace' ) ) {
					return true;
				}
				$takes = true;
			}
			if ( $takes && ! isset( $parts[1] ) ) {
				++$k;
			}
			continue;
		}
		$letter = (string) substr( $word, 1, 1 );
		if ( false === strpos( 'ivfFlEe', $letter ) ) {
			continue;
		}
		$rest = (string) substr( $word, 2 );
		if ( '' === $rest ) {
			++$k;
			$rest = $after[ $k ] ?? '';
		}
		if ( 'i' === $letter && 0 === strpos( $rest, 'inplace' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * The edits in place in a text, as the refusal names them.
 *
 * @param string $text The text, cut into commands here.
 * @return string[]
 */
function guard_in_place( string $text ): array {
	$segments = preg_split( GUARD_SEPARATORS, $text );
	if ( ! is_array( $segments ) ) {
		guard_refuse( 'the command could not be taken apart; the call is refused.' );
	}
	$found = array();
	foreach ( $segments as $segment ) {
		$words = preg_split( '/\s+/', trim( $segment ), -1, PREG_SPLIT_NO_EMPTY );
		$count = count( $words );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( 1 !== preg_match( GUARD_EDITORS, trim( $words[ $i ], '"\'();`' ), $m ) ) {
				continue;
			}
			$after = array();
			for ( $k = $i + 1; $k < $count; $k++ ) {
				$after[] = trim( $words[ $k ], '"\'();`' );
			}
			$program = ltrim( $m[1], 'g' );
			if ( 'sed' === $program && guard_sed_in_place( $after ) ) {
				$found[] = 'sed -i';
			} elseif ( 'perl' === $program && guard_switch_in_place( $after, 'eEMmIxdDCFV', 'eEIMm' ) ) {
				$found[] = 'perl -i';
			} elseif ( 'ruby' === $program && guard_switch_in_place( $after, 'eErICFKWx', 'erICEF' ) ) {
				$found[] = 'ruby -i';
			} elseif ( 'awk' === $program && guard_awk_in_place( $after ) ) {
				$found[] = 'awk -i inplace';
			}
		}
	}
	return array_values( array_unique( $found ) );
}

/**
 * Whether the words after "git checkout" are a form that may stand with other commands: "--detach <revision>" or
 * "-b <new branch>", -q or --quiet allowed, and no other word: with -f, --force, "--", a start point or a path there
 * are more words than these two, and the form is not one of them.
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
if ( false === $input ) {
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

// An edit in place, alone or not: in the text without what is in quotes; and where what would run cannot be told
// from the text, in the text as it is.
$edits = guard_in_place( guard_unquoted( $command ) );
if ( array() !== $edits ) {
	guard_refuse( sprintf( '%s edits a file in place. Change files with the Edit or Write tool; a command that only reads (sed -n, perl -ne, awk) is let through.', implode( ', ', $edits ) ) );
}
if ( 1 === preg_match( GUARD_OPAQUE, $command ) ) {
	$edits = guard_in_place( $command );
	if ( array() !== $edits ) {
		guard_refuse( sprintf( '%s edits a file in place in a call whose commands cannot be told from its text (eval, a shell started with -c, a here document or a command substitution). Change files with the Edit or Write tool.', implode( ', ', $edits ) ) );
	}
}

// Where what would run cannot be told from the text, a call that names git and one of the commands is refused.
$names = 1 === preg_match( '/\bgit\b/', $command ) && 1 === preg_match( '/\b(?:stash|restore|reset|clean|checkout|switch)\b/', $command );
if ( $names && 1 === preg_match( GUARD_OPAQUE, $command ) ) {
	guard_refuse( 'the call names git with stash, restore, reset, clean, checkout or switch, and what it would run cannot be told from its text (eval, a shell started with -c, a here document or a command substitution). Run the git command alone in one call.' );
}

$text     = preg_replace( '/\A\s*cd\s+(?:"[^"]*"|\'[^\']*\'|[^\s;&|]+)\s*&&/', '', $command, 1 );
$segments = is_string( $text ) ? preg_split( GUARD_SEPARATORS, $text ) : false;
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
