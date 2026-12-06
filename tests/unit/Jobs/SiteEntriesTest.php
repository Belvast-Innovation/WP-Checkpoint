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
 * What the scan does not see: a call made another way than "$this->name(" (a callable, a variable method name), and
 * whether the proof's own arguments are the right ones. The order is the source's, not the execution's: a proof
 * inside a branch the call is not in would pass. The integration tests (SameDataSwapTest, RestorePlatformTest) hold
 * each PROVES entry to its behaviour.
 */
final class SiteEntriesTest extends TestCase {

	const PROVES = 'proves first';

	/**
	 * SwapStep: "method>called#n" => PROVES, or why not.
	 */
	const SWAP_STEP = array(
		'run>swap#1'                => 'a later tick of a swap that proved it where it started (start())',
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
		'redo>swap#1'               => self::PROVES,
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
