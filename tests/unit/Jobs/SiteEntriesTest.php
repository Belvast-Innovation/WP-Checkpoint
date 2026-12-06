<?php

namespace WPCheckpoint\Tests\Unit\Jobs;

use PHPUnit\Framework\TestCase;

/**
 * Every place that sets out to change the site is in a table, and says whether it first proves that the restore's own
 * connection reads what WordPress writes (Restore\SameData), or why it does not.
 *
 * The places: in SwapStep, every call of swap() (the site swapped in), roll_back() and reverse() (the site put back);
 * in JobActions, the claim of a put-back (JobRepository::claim_put_back()). Each is named by the method it is in, the
 * method called, and which call of that method in it (in the order of the source). An entry that changes the site
 * from a state it can stay in proves it first: PROVES. One that goes on with a swap already started, puts back a swap
 * half made, or runs without WordPress (one connection only) does not, and says why.
 *
 * A call that is not in the table, an entry of the table that is no longer in the source, and a PROVES entry without
 * a proof between the call before it in the same method (or the method's start) and itself, fail. The proofs
 * themselves are counted per method (PROOFS): one taken away, or one added elsewhere, fails too.
 *
 * The proof stands right before the first change. swap(), which both a swap and a redo enter the site by (in the tick
 * that enters it, which may be a later one than where they started), is held to that by its own check (adjacent()):
 * its one proof is the statement before the write that records the site as entered (the first checkpoint() of the
 * method), it is not inside a branch, and nothing that changes the site (CHANGES) is called before it. The other
 * PROVES entries are held to the order only: they enter the site right after their proof, in the same tick, with no
 * wait in between, so there is no later tick the proof could be stale in.
 *
 * What adjacent() does not see: a change made another way than "->name(" with a name of CHANGES (a plain rename(),
 * mkdir() or unlink()), and whether the checkpoint() is the context's. Two things are before the proof on purpose:
 * swap() makes the place for the site's own directories in the staging root (a directory of the restore's, not of the
 * site), and ready(), before swap(), may take down the maintenance file an ended restore left (found through $wpdb,
 * nothing of the restore's own connection).
 *
 * What the scan does not see: a call made another way than "$this->name(" (a callable, a variable method name), and
 * whether the proof's own arguments are the right ones. The order is the source's, not the execution's: a proof
 * inside a branch the call is not in would pass. The integration tests (SameDataSwapTest, RestorePlatformTest) hold
 * each PROVES entry to its behaviour.
 */
final class SiteEntriesTest extends TestCase {

	const PROVES = 'proves first';

	/**
	 * Why a call of swap() has no proof of its own before it: swap() makes it (test_the_swap_proves_it_right_before...).
	 */
	const INSIDE = 'swap() proves it itself, right before its first change of the site, in the tick that enters it';

	/**
	 * What changes the site in swap(), by the method called: none of them before the proof.
	 */
	const CHANGES = array( 'checkpoint', 'put', 'hold', 'rename', 'rename_tables', 'carry_in', 'carry', 'web_files', 'roll_back', 'record' );

	/**
	 * SwapStep: "method>called#n" => PROVES, or why not.
	 */
	const SWAP_STEP = array(
		'run>swap#1'                => self::INSIDE,
		'run>roll_back#1'           => 'a swap half made (enter, dirs, carry): a failure here would leave the site half swapped and held',
		'run>roll_back#2'           => 'a swap half made (rename, not committed): the same',
		'run>roll_back#3'           => 'a rollback under way (rollback): the same',
		'run>roll_back#4'           => 'a direction recorded (reverse): the site may be half put back',
		'put_back_here>roll_back#1' => 'a run without WordPress: its one connection reads the job row and renames the tables',
		'put_back_here>reverse#1'   => 'a run without WordPress: the same',
		'put_back_here>roll_back#2' => 'a run without WordPress: the same',
		'swap>roll_back#1'          => 'a swap half made, in the tick that made it',
		'swap>roll_back#2'          => 'a swap half made, in the tick that made it',
		'carry_asked>roll_back#1'   => self::PROVES,
		'start_undo>roll_back#1'    => self::PROVES,
		'redo>swap#1'               => self::INSIDE,
		'reverse>roll_back#1'       => 'reverse() is entered by after() and put_back_here(), whose calls of it are in this table',
		'after>reverse#1'           => 'the restored site failed its check with the maintenance file still held (in the swap\'s own run, or one that took it up there): nothing of it was served, and leaving it held on a failure here would be worse',
		'after>reverse#2'           => 'the same, where the check could not tell and the policy says undo',
		'after>reverse#3'           => self::PROVES,
	);

	/**
	 * SwapStep: the methods that hold a proof, and how many.
	 */
	const PROOFS = array(
		'start'       => 1,
		'swap'        => 1,
		'carry_asked' => 1,
		'start_undo'  => 1,
		'redo'        => 1,
		'after'       => 1,
	);

	/**
	 * The calls of the methods in $called made on $this, and the proofs (SameData::prove()), in source order.
	 *
	 * @param string   $source PHP source.
	 * @param string[] $called Method names.
	 * @return array{calls: array<int, array{key: string, method: string, at: int}>, proofs: array<int, array{method: string, at: int}>}
	 */
	public static function scan( string $source, array $called ): array {
		$tokens = token_get_all( $source );
		$calls  = array();
		$proofs = array();
		$method = '';
		$depth  = 0;
		$opened = -1;
		$counts = array();
		$count  = count( $tokens );
		$next   = static function ( int $i ) use ( $tokens, $count ): int {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				if ( ! is_array( $tokens[ $j ] ) || ! in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
					return $j;
				}
			}
			return $count;
		};
		$text = static function ( int $i ) use ( $tokens, $count ): string {
			if ( $i >= $count ) {
				return '';
			}
			return is_array( $tokens[ $i ] ) ? $tokens[ $i ][1] : $tokens[ $i ];
		};
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( is_array( $token ) && T_FUNCTION === $token[0] ) {
				$name = $next( $i );
				if ( is_array( $tokens[ $name ] ?? null ) && T_STRING === $tokens[ $name ][0] && '' === $method ) {
					$method = $tokens[ $name ][1];
					$opened = -1;
				}
				continue;
			}
			if ( '{' === $token || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				if ( '' !== $method && -1 === $opened ) {
					$opened = $depth;
				}
				++$depth;
				continue;
			}
			if ( '}' === $token ) {
				--$depth;
				if ( '' !== $method && $depth === $opened ) {
					$method = '';
					$opened = -1;
				}
				continue;
			}
			if ( ';' === $token && '' !== $method && -1 === $opened ) {
				$method = ''; // An abstract or interface method: no body.
				continue;
			}
			if ( '' === $method || -1 === $opened ) {
				continue;
			}
			if ( is_array( $token ) && T_VARIABLE === $token[0] && '$this' === $token[1] ) {
				$arrow = $next( $i );
				$name  = $next( $arrow );
				$paren = $next( $name );
				if ( '->' === $text( $arrow ) && in_array( $text( $name ), $called, true ) && '(' === $text( $paren ) ) {
					$which   = $method . '>' . $text( $name );
					$n       = ( $counts[ $which ] ?? 0 ) + 1;
					$counts[ $which ] = $n;
					$calls[] = array(
						'key'    => $which . '#' . $n,
						'method' => $method,
						'at'     => $i,
					);
				}
				continue;
			}
			if ( is_array( $token ) && T_STRING === $token[0] && 'SameData' === $token[1] ) {
				$colons = $next( $i );
				$name   = $next( $colons );
				if ( '::' === $text( $colons ) && 'prove' === $text( $name ) && '(' === $text( $next( $name ) ) ) {
					$proofs[] = array(
						'method' => $method,
						'at'     => $i,
					);
				}
			}
		}
		return array(
			'calls'  => $calls,
			'proofs' => $proofs,
		);
	}

	/**
	 * What is wrong with a source against a table: calls not in it, entries no longer in the source, PROVES entries
	 * without a proof of their own before them.
	 *
	 * @param string                $source PHP source.
	 * @param string[]              $called Method names.
	 * @param array<string, string> $table  "method>called#n" => PROVES or why not.
	 * @return string[]
	 */
	public static function wrong( string $source, array $called, array $table ): array {
		$seen  = self::scan( $source, $called );
		$wrong = array();
		$last  = array(); // Per method: the position of the call before.
		$found = array();
		foreach ( $seen['calls'] as $call ) {
			$found[ $call['key'] ] = true;
			$from                  = $last[ $call['method'] ] ?? -1;
			$last[ $call['method'] ] = $call['at'];
			if ( ! isset( $table[ $call['key'] ] ) ) {
				$wrong[] = 'not in the table: ' . $call['key'];
				continue;
			}
			if ( '' === trim( $table[ $call['key'] ] ) ) {
				$wrong[] = 'no reason: ' . $call['key'];
				continue;
			}
			if ( self::PROVES !== $table[ $call['key'] ] ) {
				continue;
			}
			$proved = false;
			foreach ( $seen['proofs'] as $proof ) {
				if ( $proof['method'] === $call['method'] && $proof['at'] > $from && $proof['at'] < $call['at'] ) {
					$proved = true;
				}
			}
			if ( ! $proved ) {
				$wrong[] = 'no proof before: ' . $call['key'];
			}
		}
		foreach ( array_keys( $table ) as $key ) {
			if ( ! isset( $found[ $key ] ) ) {
				$wrong[] = 'no longer in the source: ' . $key;
			}
		}
		return $wrong;
	}

	/**
	 * What is wrong with a method that must prove it right before its first change: not exactly one proof in it; the
	 * proof inside a block of the method (a branch could skip it); a call of one of $changes (on any object:
	 * "->name(") before the proof; the first call of $first after the proof not the very next statement (anything
	 * called, any statement ended, or any block closed, between the proof's own statement and it).
	 *
	 * @param string   $source  PHP source.
	 * @param string   $method  The method.
	 * @param string   $first   The method whose first call is the first change ("checkpoint").
	 * @param string[] $changes What changes the site, by the method called.
	 * @return string[]
	 */
	public static function adjacent( string $source, string $method, string $first, array $changes ): array {
		$tokens = token_get_all( $source );
		$count  = count( $tokens );
		$plain  = array(); // The tokens of the method's body that are code: array{0: string, 1: int} (text, kind or 0).
		$in     = false;
		$depth  = 0;
		$opened = -1;
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$text = is_array( $token ) ? $token[1] : $token;
			if ( ! $in && -1 === $opened && is_array( $token ) && T_STRING === $token[0] && $method === $text && array() !== $plain && 'function' === end( $plain )[0] ) {
				$in = true;
			}
			if ( ! $in ) {
				$plain = array( array( is_array( $token ) && T_FUNCTION === $token[0] ? 'function' : '', 0 ) );
				continue;
			}
			if ( '{' === $text || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				if ( -1 === $opened ) {
					$opened = $depth;
					$plain  = array();
					++$depth;
					continue;
				}
				++$depth;
			} elseif ( '}' === $text ) {
				--$depth;
				if ( $depth === $opened ) {
					break;
				}
			}
			if ( -1 !== $opened ) {
				$plain[] = array( $text, is_array( $token ) ? $token[0] : 0 );
			}
		}
		if ( ! $in || -1 === $opened ) {
			return array( 'no method ' . $method );
		}
		$proofs = array();
		$calls  = array(); // Position => method called through "->".
		foreach ( $plain as $i => $token ) {
			if ( T_STRING === $token[1] && 'SameData' === $token[0] && '::' === ( $plain[ $i + 1 ][0] ?? '' ) && 'prove' === ( $plain[ $i + 2 ][0] ?? '' ) && '(' === ( $plain[ $i + 3 ][0] ?? '' ) ) {
				$proofs[] = $i;
			}
			if ( T_STRING === $token[1] && '->' === ( $plain[ $i - 1 ][0] ?? '' ) && '(' === ( $plain[ $i + 1 ][0] ?? '' ) ) {
				$calls[ $i ] = $token[0];
			}
		}
		if ( 1 !== count( $proofs ) ) {
			return array( sprintf( '%d proofs in %s', count( $proofs ), $method ) );
		}
		$wrong = array();
		$proof = $proofs[0];
		$level = 0;
		for ( $i = 0; $i < $proof; $i++ ) {
			$level += '{' === $plain[ $i ][0] ? 1 : ( '}' === $plain[ $i ][0] ? -1 : 0 );
		}
		if ( 0 !== $level ) {
			$wrong[] = 'the proof is inside a block';
		}
		foreach ( $calls as $at => $name ) {
			if ( $at < $proof && in_array( $name, $changes, true ) ) {
				$wrong[] = 'before the proof: ' . $name;
			}
		}
		// Where the proof's own statement ends.
		$end    = null;
		$parens = 0;
		for ( $i = $proof; $i < count( $plain ); $i++ ) {
			if ( '(' === $plain[ $i ][0] ) {
				++$parens;
			} elseif ( ')' === $plain[ $i ][0] ) {
				--$parens;
			} elseif ( ';' === $plain[ $i ][0] && 0 === $parens ) {
				$end = $i;
				break;
			}
		}
		$change = null;
		foreach ( $calls as $at => $name ) {
			if ( $at > $proof && $first === $name && ( null === $end || $at > $end ) ) {
				$change = $at;
				break;
			}
		}
		if ( null === $end || null === $change ) {
			$wrong[] = 'no ' . $first . ' after the proof';
			return $wrong;
		}
		for ( $i = $end + 1; $i < $change; $i++ ) {
			if ( in_array( $plain[ $i ][0], array( '(', ';', '}' ), true ) ) {
				$wrong[] = 'something between the proof and ' . $first;
				break;
			}
		}
		return $wrong;
	}

	private static function source( string $file ): string {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/src/' . $file );
		self::assertIsString( $source );
		return $source;
	}

	public function test_every_place_that_sets_out_to_change_the_site_is_in_the_table_and_proves_first_where_it_says_so(): void {
		$source = self::source( 'Jobs/SwapStep.php' );
		$this->assertSame( array(), self::wrong( $source, array( 'swap', 'roll_back', 'reverse' ), self::SWAP_STEP ) );
		$proofs = array_count_values( array_column( self::scan( $source, array() )['proofs'], 'method' ) );
		ksort( $proofs );
		$expected = self::PROOFS;
		ksort( $expected );
		$this->assertSame( $expected, $proofs, 'the proofs, per method' );
		$this->assertContains( self::PROVES, self::SWAP_STEP, 'the control: some entries prove' );
	}

	public function test_the_swap_proves_it_right_before_its_first_change_of_the_site(): void {
		$this->assertSame( array(), self::adjacent( self::source( 'Jobs/SwapStep.php' ), 'swap', 'checkpoint', self::CHANGES ) );
		$this->assertContains( self::INSIDE, self::SWAP_STEP, 'the control: entries rely on it' );

		// The check itself, on methods made for it.
		$proof = "\t\tSameData::prove( \$db, \$context->fence(), array( \$context, 'confirm_lease' ), null, \$redo > 0 ? sprintf( 'x %d', 1 ) : '' );\n";
		$enter = "\t\ttry {\n\t\t\t\$context->checkpoint( \$cursor, 20, 'x' );\n\t\t} catch ( \\RuntimeException \$e ) {\n\t\t\tthrow \$e;\n\t\t}\n";
		$read  = "\t\t\$entries = \$this->entries( \$context, \$db, \$cursor );\n";
		$check = static function ( string $body, string $more = '' ): array {
			return self::adjacent( str_replace( 'function entry', 'function swap', self::with( $body, $more ) ), 'swap', 'checkpoint', self::CHANGES );
		};
		// Read, prove, enter: nothing wrong.
		$this->assertSame( array(), $check( $read . $proof . $enter . "\t\t\$file->put( 1 );\n" ) );
		// No proof; two proofs.
		$this->assertSame( array( '0 proofs in swap' ), $check( $read . $enter ) );
		$this->assertSame( array( '2 proofs in swap' ), $check( $proof . $proof . $enter ) );
		// The proof in another method only.
		$this->assertSame( array( '0 proofs in swap' ), $check( $read . $enter, "\tprivate function other() {\n{$proof}\t}\n" ) );
		// Something called between the proof and the first change.
		$this->assertSame( array( 'something between the proof and checkpoint' ), $check( $proof . $read . $enter ) );
		// A statement that calls nothing between them.
		$this->assertSame( array( 'something between the proof and checkpoint' ), $check( $proof . "\t\t\$a = 1;\n" . $enter ) );
		// The proof inside a branch.
		$this->assertSame( array( 'the proof is inside a block', 'something between the proof and checkpoint' ), $check( $read . "\t\tif ( \$redo > 0 ) {\n\t" . $proof . "\t\t}\n" . $enter ) );
		// The proof after the first change.
		$this->assertSame( array( 'before the proof: checkpoint', 'no checkpoint after the proof' ), $check( $enter . $proof ) );
		// A change of another kind before the proof.
		$this->assertSame( array( 'before the proof: put' ), $check( "\t\t\$file->put( 1 );\n" . $proof . $enter ) );
		$this->assertSame( array( 'before the proof: rename' ), $check( "\t\t\$this->rename( \$a, \$b );\n" . $proof . $enter ) );
		// In a comment or a string: neither.
		$this->assertSame( array(), $check( "\t\t// \$file->put( 1 ); \$context->checkpoint( 1 );\n\t\t\$a = '\$file->hold( 1 )';\n" . $proof . "\t\t// \$this->entries( 1 );\n" . $enter ) );
		// Another method of the same class with the same calls is not this method's.
		$this->assertSame( array(), $check( $proof . $enter, "\tprivate function other() {\n\t\t\$file->put( 1 );\n\t}\n" ) );
		$this->assertSame( array( 'no method swap' ), self::adjacent( self::with( $proof . $enter ), 'swap', 'checkpoint', self::CHANGES ) );
	}

	public function test_a_put_back_of_a_committed_swap_is_assessed_with_the_row_read_back_before_its_claim(): void {
		// The command: the assessment, made again under the start lock, before the claim.
		$actions = self::source( 'Jobs/JobActions.php' );
		$seen    = self::scan( str_replace( array( '$this->repository->claim_put_back(', '$gate->assess(' ), array( '$this->claim_put_back(', 'SameData::prove(' ), $actions ), array( 'claim_put_back' ) );
		$this->assertSame( array( 'put_back>claim_put_back#1' ), array_column( $seen['calls'], 'key' ), 'the one claim of a put-back' );
		$assessed = array_values(
			array_filter(
				$seen['proofs'],
				static function ( array $proof ): bool {
					return 'put_back' === $proof['method'];
				}
			)
		);
		$this->assertCount( 2, $assessed, 'assessed twice: before the code is given, and under the lock' );
		$this->assertLessThan( $seen['calls'][0]['at'], $assessed[1]['at'], 'the second assessment comes before the claim' );
		// The assessment: a committed swap's row is read back before it says yes.
		$gate = self::source( 'Jobs/PutBack.php' );
		$this->assertSame( 1, preg_match( '/function assess\(.*?\n\t}\n/s', $gate, $found ) );
		$read = strpos( $found[0], '$committed ? $this->read_back( $db, $id ) : \'same\';' );
		$this->assertNotFalse( strpos( $found[0], "if ( 'same' !== \$read ) {" ), 'and nothing but the same goes on' );
		$this->assertNotFalse( $read, 'a committed swap is read back' );
		$this->assertSame( 1, preg_match( '/\$out\[\'ok\'\]\s*=\s*true;/', $found[0], $yes, PREG_OFFSET_CAPTURE ) );
		$this->assertLessThan( $yes[0][1], $read, 'before the assessment says yes' );
	}

	/**
	 * A class with the given body of one method.
	 */
	private static function with( string $body, string $more = '' ): string {
		return "<?php\nfinal class S {\n\tprivate function entry() {\n{$body}\n\t}\n{$more}\n}\n";
	}

	public function test_the_scan_reports_what_it_should_and_nothing_else(): void {
		$called = array( 'swap', 'roll_back', 'reverse' );
		$proof  = "\t\tSameData::prove( \$db, \$context->fence(), array( \$context, 'confirm_lease' ) );\n";
		$call   = "\t\tthrow \$this->roll_back( \$context, \$db, \$cursor, 'x' );\n";

		// A proof, then the call: nothing wrong.
		$this->assertSame( array(), self::wrong( self::with( $proof . $call ), $called, array( 'entry>roll_back#1' => self::PROVES ) ) );
		// A call that is not in the table.
		$this->assertSame( array( 'not in the table: entry>roll_back#1' ), self::wrong( self::with( $proof . $call ), $called, array() ) );
		// A new call beside a registered one.
		$this->assertSame( array( 'not in the table: entry>swap#1' ), self::wrong( self::with( $proof . $call . "\t\treturn \$this->swap( \$context );\n" ), $called, array( 'entry>roll_back#1' => self::PROVES ) ) );
		// Said to prove, without a proof.
		$this->assertSame( array( 'no proof before: entry>roll_back#1' ), self::wrong( self::with( $call ), $called, array( 'entry>roll_back#1' => self::PROVES ) ) );
		// The proof after the call.
		$this->assertSame( array( 'no proof before: entry>roll_back#1' ), self::wrong( self::with( $call . $proof ), $called, array( 'entry>roll_back#1' => self::PROVES ) ) );
		// The proof before an earlier call only: the later one has none of its own.
		$this->assertSame(
			array( 'no proof before: entry>roll_back#2' ),
			self::wrong(
				self::with( $proof . $call . $call ),
				$called,
				array(
					'entry>roll_back#1' => self::PROVES,
					'entry>roll_back#2' => self::PROVES,
				)
			)
		);
		// The proof in another method.
		$this->assertSame( array( 'no proof before: entry>roll_back#1' ), self::wrong( self::with( $call, "\tprivate function other() {\n{$proof}\t}\n" ), $called, array( 'entry>roll_back#1' => self::PROVES ) ) );
		// Not proved, with its reason: nothing wrong; without one, said.
		$this->assertSame( array(), self::wrong( self::with( $call ), $called, array( 'entry>roll_back#1' => 'a swap half made' ) ) );
		$this->assertSame( array( 'no reason: entry>roll_back#1' ), self::wrong( self::with( $call ), $called, array( 'entry>roll_back#1' => ' ' ) ) );
		// An entry of the table that is gone.
		$this->assertSame( array( 'no longer in the source: entry>reverse#1' ), self::wrong( self::with( $proof . $call ), $called, array( 'entry>roll_back#1' => self::PROVES, 'entry>reverse#1' => 'gone' ) ) );
		// In a comment or a string: neither a call nor a proof.
		$quiet = "\t\t// \$this->roll_back( \$x ); SameData::prove( \$db );\n\t\t\$a = '\$this->swap( 1 ); SameData::prove( 2 )';\n";
		$this->assertSame( array( 'calls' => array(), 'proofs' => array() ), self::scan( self::with( $quiet ), $called ) );
		$this->assertSame( array( 'no proof before: entry>roll_back#1' ), self::wrong( self::with( $quiet . $call ), $called, array( 'entry>roll_back#1' => self::PROVES ) ) );
		// Across line breaks and a closure in between: the call and the proof are still the method's.
		$spread = "\t\t\$f = static function () { return 1; };\n\t\tSameData\n\t\t\t::prove( \$db );\n\t\tthrow \$this\n\t\t\t->roll_back( \$x );\n";
		$this->assertSame( array(), self::wrong( self::with( $spread ), $called, array( 'entry>roll_back#1' => self::PROVES ) ) );
		$this->assertSame( array( 'entry' ), array_column( self::scan( self::with( $spread ), $called )['proofs'], 'method' ) );
	}
}
