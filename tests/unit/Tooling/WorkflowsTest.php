<?php

namespace WPCheckpoint\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;

/**
 * What the workflows must keep: the run on a WordPress before its release is asked for in one place only, every job
 * that runs the integration suite has a time limit of its own, the older WordPress versions are worked out and not
 * written, the seed of a run in random order is said in the job's first step, each scheduled check has an issue of its
 * own, the code scanning reports the checks main requires on every pull request, and from the fetch of a pinned WP-CLI
 * on every step of the job that runs tests starts it (save the older one handed to the test of the plugin's refusal;
 * a step that runs tests is one naming bin/test-integration.sh, npm run test:integration or phpunit, and one that runs
 * them by any other name is not looked at), and every action is used at a whole commit, the same one wherever it is
 * used (an action of the repository itself excepted; upper-case hexadecimal is not taken). Read from the files as text: the
 * jobs of a workflow are the blocks under "jobs:" that begin two spaces in, their comment lines left out (the comment
 * before a job is about the next one).
 */
final class WorkflowsTest extends TestCase {

	private const ALLOW = 'WPCHECKPOINT_TEST_ALLOW_PRERELEASE';

	private static function root(): string {
		return dirname( __DIR__, 3 );
	}

	/**
	 * A workflow's jobs.
	 *
	 * @param string $file Its file name.
	 * @return array<string, string> Job ID => the job's text.
	 */
	private static function jobs( string $file ): array {
		$text = str_replace( "\r\n", "\n", (string) file_get_contents( self::root() . '/.github/workflows/' . $file ) );
		$at   = strpos( $text, "\njobs:\n" );
		self::assertNotFalse( $at, $file );
		$jobs = array();
		$id   = '';
		foreach ( explode( "\n", substr( $text, (int) $at + 7 ) ) as $line ) {
			if ( 1 === preg_match( '/^  ([A-Za-z0-9_-]+):\s*$/', $line, $found ) ) {
				$id          = $found[1];
				$jobs[ $id ] = '';
			} elseif ( '' !== $id && 0 === preg_match( '/^\s*#/', $line ) ) {
				$jobs[ $id ] .= $line . "\n";
			}
		}
		return $jobs;
	}

	/**
	 * @return string[] The workflows' file names.
	 */
	private static function workflows(): array {
		$files = array_map( 'basename', (array) glob( self::root() . '/.github/workflows/*.yml' ) );
		sort( $files );
		return $files;
	}

	public function test_the_jobs_of_a_workflow_are_read(): void {
		// The control of every test below: the jobs known to be there are found, with their text.
		$this->assertContains( 'ci.yml', self::workflows() );
		$this->assertContains( 'nightly.yml', self::workflows() );
		$ci = self::jobs( 'ci.yml' );
		foreach ( array( 'static', 'integration', 'integration-wp-cli-2', 'integration-random', 'integration-wordpress', 'integration-multisite', 'plugin-check' ) as $id ) {
			$this->assertArrayHasKey( $id, $ci );
		}
		$this->assertStringContainsString( 'npm run test:integration:multisite', $ci['integration-multisite'] );
		$this->assertStringNotContainsString( 'npm run test:integration:multisite', $ci['integration'] );
		$this->assertSame( array( 'random-order', 'report', 'requires' ), array_keys( self::jobs( 'random-order.yml' ) ) );
		$this->assertSame( array( 'nightly', 'report' ), array_keys( self::jobs( 'nightly.yml' ) ) );
	}

	public function test_a_run_on_a_wordpress_before_its_release_is_asked_for_by_the_nightly_workflow_alone(): void {
		$root  = self::root();
		$files = array_merge(
			(array) glob( $root . '/.github/workflows/*' ),
			(array) glob( $root . '/.github/*.yml' ),
			(array) glob( $root . '/bin/*' ),
			(array) glob( $root . '/bin/hooks/*' ),
			array( $root . '/package.json', $root . '/composer.json', $root . '/.wp-env.json', $root . '/phpunit.xml.dist', $root . '/tests/bootstrap.php' )
		);
		$naming = array();
		foreach ( $files as $file ) {
			if ( is_file( $file ) && false !== strpos( (string) file_get_contents( $file ), self::ALLOW ) ) {
				$naming[] = str_replace( '\\', '/', substr( $file, strlen( $root ) + 1 ) );
			}
		}
		sort( $naming );
		// The script that reads it (the control: the scan finds the name where it is) and the one workflow that sets it.
		$this->assertSame( array( '.github/workflows/nightly.yml', 'bin/test-integration.sh' ), $naming );

		$nightly = self::jobs( 'nightly.yml' );
		$this->assertSame( 1, substr_count( $nightly['nightly'], self::ALLOW . '=1 ' ) );
		$this->assertStringNotContainsString( self::ALLOW, $nightly['report'] );
		// That workflow runs by the clock or by hand, never for a pull request or a push.
		$text = (string) file_get_contents( $root . '/.github/workflows/nightly.yml' );
		$this->assertSame( 1, preg_match( '/^on:\n  schedule:\n    - cron: \'[0-9* ]+\'\n  workflow_dispatch:\n\n/m', str_replace( "\r\n", "\n", $text ) ), 'its triggers' );
		$this->assertSame( 0, preg_match( '/pull_request|^\s+push:/m', $text ) );
	}

	public function test_every_job_that_runs_the_integration_suite_has_a_time_limit_of_its_own(): void {
		$seen = array();
		foreach ( self::workflows() as $file ) {
			foreach ( self::jobs( $file ) as $id => $job ) {
				if ( 0 === preg_match( '#bin/test-integration\.sh|npm run test:integration#', $job ) ) {
					continue;
				}
				// The whole suite: 75 minutes. One group of its tests alone: 15.
				$whole    = 1 === preg_match( '/npm run test:integration|test-integration\.sh(?! --(group|filter) )/', $job );
				$expected = $whole ? 75 : 15;
				$this->assertSame( 1, preg_match_all( '/^    timeout-minutes: (\d+)$/m', $job, $found ), "$file, $id: one limit, on the job" );
				$this->assertSame( $expected, (int) $found[1][0], "$file, $id" );
				$seen[ $file . ' ' . $id ] = $expected;
			}
		}
		ksort( $seen );
		$this->assertSame(
			array(
				'ci.yml integration'            => 75,
				'ci.yml integration-multisite'  => 75,
				'ci.yml integration-random'     => 75,
				'ci.yml integration-wordpress'  => 75,
				'ci.yml integration-wp-cli-2'   => 15,
				'nightly.yml nightly'           => 75,
				'random-order.yml random-order' => 75,
			),
			$seen
		);
	}

	public function test_the_older_wordpress_versions_are_worked_out_and_none_is_written(): void {
		$job = self::jobs( 'ci.yml' )['integration-wordpress'];
		$this->assertSame( 1, substr_count( $job, 'php bin/wp-versions.php env "$POSITION" --php "$PHP" > "$RUNNER_TEMP/wordpress.env"' ) );
		// The two branches before the newest, a single site and a multisite each; the oldest on the oldest PHP.
		$this->assertSame( 4, preg_match_all( "/^          - \{ wordpress: (N-[12]), position: (n-[12]), php: '([0-9.]+)', site: (single site|multisite) \}$/m", $job, $rows, PREG_SET_ORDER ) );
		$this->assertSame(
			array( 'N-1 n-1 8.3 single site', 'N-1 n-1 8.3 multisite', 'N-2 n-2 7.4 single site', 'N-2 n-2 7.4 multisite' ),
			array_map(
				static function ( array $row ): string {
					return implode( ' ', array_slice( $row, 1 ) );
				},
				$rows
			)
		);
		$this->assertSame( 4, substr_count( $job, '          - { wordpress: ' ), 'no row the pattern above did not read' );
		// The run is checked to have been on the version worked out.
		$this->assertStringContainsString( 'grep -F -q "; WordPress $WPCHECKPOINT_WP_VERSION (" ../wp-checkpoint-test-output/wordpress.txt', $job );

		// No workflow that runs for a pull request names a WordPress package or version of its own.
		foreach ( array( 'ci.yml', 'random-order.yml' ) as $file ) {
			$text = (string) file_get_contents( self::root() . '/.github/workflows/' . $file );
			$this->assertSame( 0, preg_match( '/WP_ENV_CORE\s*[:=]|wordpress-[0-9]|\.zip/', $text ), $file );
		}
		// The control: the pattern reads a workflow that does name one.
		$this->assertSame( 1, preg_match( '/WP_ENV_CORE\s*[:=]/', (string) file_get_contents( self::root() . '/.github/workflows/nightly.yml' ) ) );

		// wp-env's sites do not update WordPress by themselves, whichever version a job installed.
		$config = json_decode( (string) file_get_contents( self::root() . '/.wp-env.json' ), true );
		$this->assertIsArray( $config );
		$this->assertTrue( $config['config']['AUTOMATIC_UPDATER_DISABLED'] );
		$this->assertArrayNotHasKey( 'WP_AUTO_UPDATE_CORE', $config['config'] );
		$this->assertSame( 'https://wordpress.org/latest.zip', $config['core'] );
	}

	public function test_the_jobs_on_php_7_4_run_the_suite_with_the_pinned_wp_cli_2_12_and_must_run_the_test_of_an_older_one(): void {
		// The image of PHP 7.4 has WP-CLI 2.7.1, older than the plugin's commands accept: there the suite's tests start
		// the pinned 2.12.0, and the image's own is the older WP-CLI the test that sees them refuse must run.
		$ci    = self::jobs( 'ci.yml' );
		$fetch = "      - if: matrix.php == '7.4'\n        run: sh bin/wp-cli-pinned.sh 2.12.0\n";
		$env   = "          PIN_WP_CLI: \${{ matrix.php == '7.4' && 'WPCHECKPOINT_TEST_WP_CLI=2.12.0 WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI=1 ' || '' }}\n";
		$jobs  = array();
		foreach ( $ci as $id => $job ) {
			if ( 1 === preg_match( "/^\s+php: \[[^\]]*'7\.4'/m", $job ) || 1 === preg_match( "/php: '7\.4'/", $job ) ) {
				$jobs[] = $id;
			}
		}
		$this->assertSame( array( 'static', 'integration', 'integration-wordpress' ), $jobs, 'the jobs on PHP 7.4' );
		$alone = '      - name: One test that needs the must-use plugins directory, alone on the new site' . "\n";
		$pin   = "          PIN_WP_CLI: \${{ matrix.php == '7.4' && 'WPCHECKPOINT_TEST_WP_CLI=2.12.0 ' || '' }}\n";
		foreach ( array( 'integration' => 'Run the integration suite', 'integration-wordpress' => 'Run the integration suite on that WordPress' ) as $id => $step ) {
			$job = $ci[ $id ];
			$this->assertSame( 1, substr_count( $job, $fetch ), $id );
			$this->assertSame( 1, substr_count( $job, $env ), $id );
			// The test run alone before the suite starts the pinned one too (without the older one, which it does not run).
			$this->assertSame( 1, substr_count( $job, $pin ), $id );
			$this->assertSame( 2, substr_count( $job, 'sh -c "${PIN_WP_CLI}' ), $id . ': the test alone and the suite run with them' );
			$this->assertLessThan( strpos( $job, $alone ), strpos( $job, $fetch ), $id . ': fetched before the first step that runs tests' );
			$this->assertLessThan( strpos( $job, $pin ), strpos( $job, $alone ), $id );
			$this->assertLessThan( strpos( $job, '      - name: ' . $step . "\n" ), strpos( $job, $pin ), $id );
			$this->assertLessThan( strrpos( $job, 'sh -c "${PIN_WP_CLI}' ), strpos( $job, '      - name: ' . $step . "\n" ), $id );
		}
		// The job of the group "wp-cli" on WP-CLI 2.12 runs the test of the refusal with the pinned 2.7.1, which must
		// run there (that image's own wp is newer), and checks it was handed on.
		$group = $ci['integration-wp-cli-2'];
		$this->assertSame( 1, substr_count( $group, "      - run: sh bin/wp-cli-pinned.sh 2.7.1\n" ) );
		$this->assertSame( 1, substr_count( $group, "sh -c 'WPCHECKPOINT_TEST_WP_CLI=2.12.0 WPCHECKPOINT_TEST_OLD_WP_CLI=2.7.1 WPCHECKPOINT_TEST_NEEDS_OLD_WP_CLI=1 " ) );
		$this->assertSame( 1, substr_count( $group, "grep -q '^Older WP-CLI of this run: WP-CLI 2\\.7\\.1 ' ../wp-checkpoint-test-output/wp-cli-2.txt\n" ) );
		// The control: the pattern finds the PHP versions of a job that has none of 7.4.
		$this->assertSame( 0, preg_match( "/^\s+php: \[[^\]]*'7\.4'/m", $ci['integration-wp-cli-2'] ) );
	}

	/**
	 * The steps of a job, in order: each begins at a line "      - " and runs to the next.
	 *
	 * @param string $job The job's text.
	 * @return string[]
	 */
	private static function steps( string $job ): array {
		$steps = array();
		foreach ( explode( "\n", $job ) as $line ) {
			if ( 0 === strpos( $line, '      - ' ) ) {
				$steps[] = '';
			}
			if ( array() !== $steps ) {
				$steps[ count( $steps ) - 1 ] .= $line . "\n";
			}
		}
		return $steps;
	}

	/**
	 * Whether a step's command starts the pinned WP-CLI of that version, under the condition it was fetched on: the
	 * command names it (WPCHECKPOINT_TEST_WP_CLI=<version>) and the step runs on the same condition as the fetch; or a
	 * variable of the step's env holds it on exactly that condition (${{ <condition> && '…' || '' }}) and the command
	 * puts that variable in (${NAME}).
	 *
	 * @param string $step      The step's text.
	 * @param string $version   The pinned version.
	 * @param string $condition The fetch's "if", or '' when it has none.
	 */
	private static function carries( string $step, string $version, string $condition ): bool {
		$word = 'WPCHECKPOINT_TEST_WP_CLI=' . $version . ' ';
		if ( 1 !== preg_match( '/^ +(?:- )?run: /m', $step, $found, PREG_OFFSET_CAPTURE ) ) {
			return false;
		}
		$head = substr( $step, 0, (int) $found[0][1] );
		$run  = substr( $step, (int) $found[0][1] );
		$own  = 1 === preg_match( '/^ +(?:- )?if: (.+)$/m', $head, $if ) ? $if[1] : '';
		if ( $own === $condition && false !== strpos( $run, $word ) ) {
			return true;
		}
		if ( '' === $condition || ( '' !== $own && $own !== $condition ) ) {
			return false;
		}
		preg_match_all( "/^          ([A-Z_]+): \\$\\{\\{ (.+?) && '([^']*)' \\|\\| '' \\}\\}$/m", $head, $vars, PREG_SET_ORDER );
		foreach ( $vars as $var ) {
			if ( $var[2] === $condition && false !== strpos( $var[3], $word ) && false !== strpos( $run, '${' . $var[1] . '}' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Where a job's steps leave out a WP-CLI it pinned: from the step that fetches a version (sh bin/wp-cli-pinned.sh)
	 * on, every step that runs tests must start it, unless the job hands that version on as the older one the test of
	 * the plugin's refusal runs (WPCHECKPOINT_TEST_OLD_WP_CLI=<version>).
	 *
	 * @param string $job The job's text.
	 * @return array{0: string[], 1: string[]} The steps that leave one out, and what was seen of each fetch.
	 */
	private static function pinned_left_out( string $job ): array {
		$problems = array();
		$seen     = array();
		$steps    = self::steps( $job );
		foreach ( $steps as $i => $step ) {
			if ( 1 !== preg_match( '#^ +(?:- )?run: sh bin/wp-cli-pinned\.sh (\S+)$#m', $step, $pin ) ) {
				continue;
			}
			$version   = $pin[1];
			$condition = 1 === preg_match( '/^ +(?:- )?if: (.+)$/m', $step, $if ) ? $if[1] : '';
			if ( false !== strpos( $job, 'WPCHECKPOINT_TEST_OLD_WP_CLI=' . $version . ' ' ) ) {
				$seen[] = $version . ': the older one';
				continue;
			}
			$carried = 0;
			foreach ( array_slice( $steps, $i + 1, null, true ) as $j => $later ) {
				if ( 0 === preg_match( '#bin/test-integration\.sh|npm run test:integration|phpunit#', $later ) ) {
					continue;
				}
				if ( self::carries( $later, $version, $condition ) ) {
					++$carried;
				} else {
					$first      = strtok( trim( $later ), "\n" );
					$problems[] = "$version left out by step $j: $first";
				}
			}
			$seen[] = $version . ': ' . $carried;
		}
		return array( $problems, $seen );
	}

	public function test_from_the_fetch_of_a_pinned_wp_cli_on_every_step_that_runs_tests_starts_it(): void {
		$seen = array();
		foreach ( self::workflows() as $file ) {
			foreach ( self::jobs( $file ) as $id => $job ) {
				list( $problems, $fetches ) = self::pinned_left_out( $job );
				$this->assertSame( array(), $problems, "$file, $id" );
				if ( array() !== $fetches ) {
					$seen[ "$file $id" ] = $fetches;
				}
			}
		}
		// The control: every fetch there is was found, and the steps after it that run tests were looked at.
		$this->assertSame(
			array(
				'ci.yml integration'           => array( '2.12.0: 2' ),
				'ci.yml integration-wp-cli-2'  => array( '2.12.0: 1', '2.7.1: the older one' ),
				'ci.yml integration-wordpress' => array( '2.12.0: 2' ),
			),
			$seen
		);
	}

	public function test_a_step_that_leaves_out_the_pinned_wp_cli_is_found(): void {
		$fetch = "      - if: matrix.php == '7.4'\n        run: sh bin/wp-cli-pinned.sh 2.12.0\n";
		$env   = "        env:\n          PIN: \${{ matrix.php == '7.4' && 'WPCHECKPOINT_TEST_WP_CLI=2.12.0 ' || '' }}\n";
		$suite = "        run: wp sh -c \"\${PIN}sh bin/test-integration.sh\"\n";
		$step  = "      - name: Tests\n";
		$cases = array(
			'carried by the env'               => array( $fetch . $step . $env . $suite, 0 ),
			'a step before the fetch'          => array( "      - run: sh bin/test-integration.sh\n" . $fetch . $step . $env . $suite, 0 ),
			'the older one'                    => array( "      - run: sh bin/wp-cli-pinned.sh 2.7.1\n      - run: sh -c 'WPCHECKPOINT_TEST_OLD_WP_CLI=2.7.1 sh bin/test-integration.sh'\n", 0 ),
			'named, on the same condition'     => array( $fetch . "      - if: matrix.php == '7.4'\n        run: sh -c 'WPCHECKPOINT_TEST_WP_CLI=2.12.0 sh bin/test-integration.sh'\n", 0 ),
			'named, fetched without condition' => array( "      - run: sh bin/wp-cli-pinned.sh 2.12.0\n      - run: sh -c 'WPCHECKPOINT_TEST_WP_CLI=2.12.0 sh bin/test-integration.sh --group wp-cli'\n", 0 ),
			'left out'                         => array( $fetch . "      - run: sh bin/test-integration.sh --filter one\n" . $step . $env . $suite, 1 ),
			'left out by npm'                  => array( $fetch . "      - run: npm run test:integration\n", 1 ),
			'another version'                  => array( $fetch . $step . str_replace( '2.12.0', '3.0.1', $env ) . $suite, 1 ),
			'another condition'                => array( $fetch . $step . str_replace( "'7.4'", "'8.3'", $env ) . $suite, 1 ),
			'the env not put in'               => array( $fetch . $step . $env . "        run: wp sh -c \"sh bin/test-integration.sh\"\n", 1 ),
			'named, without the condition'     => array( $fetch . "      - run: sh -c 'WPCHECKPOINT_TEST_WP_CLI=2.12.0 sh bin/test-integration.sh'\n", 1 ),
			'the older one is another version' => array( "      - run: sh bin/wp-cli-pinned.sh 2.12.0\n      - run: sh -c 'WPCHECKPOINT_TEST_OLD_WP_CLI=2.7.1 sh bin/test-integration.sh'\n", 1 ),
		);
		foreach ( $cases as $name => $case ) {
			list( $problems ) = self::pinned_left_out( $case[0] );
			$this->assertCount( $case[1], $problems, $name . ': ' . implode( '; ', $problems ) );
		}
	}

	public function test_every_wordpress_version_of_a_pull_request_runs_the_test_that_needs_the_must_use_plugins_directory_alone_first(): void {
		$ci    = self::jobs( 'ci.yml' );
		$suite = array(
			'integration'           => '      - name: Run the integration suite' . "\n",
			'integration-multisite' => '      - run: npm run test:integration:multisite' . "\n",
			'integration-wordpress' => '      - name: Run the integration suite on that WordPress' . "\n",
		);
		foreach ( $suite as $id => $run ) {
			$job   = $ci[ $id ];
			$parts = array(
				'      - run: npx wp-env start' . "\n",
				'      - name: One test that needs the must-use plugins directory, alone on the new site' . "\n",
				'          set -o pipefail' . "\n",
				"          npx wp-env run tests-cli sh -c 'if [ -e /var/www/html/wp-content/mu-plugins ]; then echo \"The test site already has a must-use plugins directory: this step would show nothing.\"; exit 1; fi'\n",
				' sh bin/test-integration.sh --filter test_it_sees_a_restores_loader_left_in_the_must_use_plugins_and_removes_it',
				" 2>&1 | tee ../wp-checkpoint-test-output/mu-alone.txt\n",
				"          grep -q 'OK (1 test, ' ../wp-checkpoint-test-output/mu-alone.txt\n",
				$run,
			);
			$at    = 0;
			foreach ( $parts as $part ) {
				$found = strpos( $job, $part, $at );
				$this->assertNotFalse( $found, "$id: after the parts before it, " . trim( $part ) );
				$at = (int) $found + strlen( $part );
			}
			$this->assertSame( 1, substr_count( $job, '--filter test_it_sees_a_restores_loader_left_in_the_must_use_plugins_and_removes_it' ), $id );
			// Nothing between the site's start and the step: the site is new when the step looks at it.
			$this->assertStringContainsString( $parts[0] . $parts[1], $job, $id );
		}
		// The site is of the kind the job's suite runs on, and the older versions' step is checked for its version.
		$this->assertStringContainsString( 'sh -c "${PIN_WP_CLI}WPCHECKPOINT_TEST_LOOPBACK_HOST=http://tests-wordpress sh bin/test-integration.sh --filter ', $ci['integration'] );
		$this->assertStringContainsString( "sh -c 'WP_TESTS_MULTISITE=1 WPCHECKPOINT_TEST_LOOPBACK_HOST=http://tests-wordpress sh bin/test-integration.sh --filter ", $ci['integration-multisite'] );
		$this->assertStringContainsString( 'sh -c "${PIN_WP_CLI}WP_TESTS_MULTISITE=$MULTISITE WPCHECKPOINT_TEST_LOOPBACK_HOST=http://tests-wordpress sh bin/test-integration.sh --filter ', $ci['integration-wordpress'] );
		$this->assertSame( 2, substr_count( $ci['integration-wordpress'], "          MULTISITE: \${{ matrix.site == 'multisite' && '1' || '0' }}\n" ) );
		$this->assertStringContainsString( 'grep -F -q "; WordPress $WPCHECKPOINT_WP_VERSION (" ../wp-checkpoint-test-output/mu-alone.txt', $ci['integration-wordpress'] );
		// The test the steps name is there.
		$this->assertStringContainsString( 'function test_it_sees_a_restores_loader_left_in_the_must_use_plugins_and_removes_it(', (string) file_get_contents( self::root() . '/tests/integration/LeftoversCheckTest.php' ) );
	}

	public function test_the_seed_of_a_run_in_random_order_is_said_in_the_jobs_first_step_as_the_report_reads_it(): void {
		$report = (string) file_get_contents( self::root() . '/bin/daily-run-report.sh' );
		$this->assertStringContainsString( "'s/^Random order seed\\t(SEED: [0-9]+)\$/\\1/p'", $report, 'the control: what the report looks for' );
		foreach ( array( array( 'ci.yml', 'integration-random' ), array( 'random-order.yml', 'random-order' ) ) as list( $file, $id ) ) {
			$job = self::jobs( $file )[ $id ];
			$at  = strpos( $job, "    steps:\n" );
			$this->assertNotFalse( $at );
			$steps = substr( $job, (int) $at + 11 );
			$this->assertStringStartsWith( "      - name: Choose the seed\n", $steps, "$file, $id" );
			$this->assertSame( 1, substr_count( $job, 'echo "::notice title=Random order seed::SEED: $seed"' ), "$file, $id" );
			$this->assertSame( 1, substr_count( $job, '--random-order-seed=$SEED' ), "$file, $id" );
		}
	}

	public function test_each_scheduled_check_has_an_issue_of_its_own_and_only_the_script_changes_issues(): void {
		$labels = array();
		$titles = array();
		$writes = array();
		foreach ( self::workflows() as $file ) {
			$text = (string) file_get_contents( self::root() . '/.github/workflows/' . $file );
			$this->assertSame( 0, preg_match( '/gh issue |gh label /', $text ), $file . ': the issue is changed by the script alone' );
			foreach ( self::jobs( $file ) as $id => $job ) {
				if ( false === strpos( $job, 'issues: write' ) ) {
					continue;
				}
				$writes[] = $file . ' ' . $id;
				$this->assertSame( 1, substr_count( $job, 'bash bin/daily-run-report.sh' ), "$file, $id" );
				$this->assertStringContainsString( "github.event_name == 'schedule'", $job, "$file, $id: runs started by hand say nothing" );
				$labels[] = 1 === preg_match( '/^\s+LABEL: (\S+)$/m', $job, $found ) ? $found[1] : 'daily-run';
				$titles[] = 1 === preg_match( '/^\s+TITLE: (.+)$/m', $job, $found ) ? $found[1] : 'The daily integration run in random order fails on main';
				$this->assertSame( 1, preg_match( '/^\s+JOBS: \'\^/m', $job ), "$file, $id: reads its own jobs' logs only" );
			}
		}
		$this->assertSame( array( 'nightly.yml report', 'random-order.yml report', 'random-order.yml requires' ), $writes );
		$this->assertSame( array( 'nightly-run', 'daily-run', 'requires-at-least' ), $labels );
		$this->assertCount( 3, array_unique( $titles ) );
		// The defaults read above are the script's.
		$script = (string) file_get_contents( self::root() . '/bin/daily-run-report.sh' );
		$this->assertStringContainsString( 'TITLE="${TITLE:-The daily integration run in random order fails on main}"', $script );
		$this->assertStringContainsString( 'LABEL="${LABEL:-daily-run}"', $script );
	}

	public function test_the_code_scanning_checks_have_the_names_the_rules_of_main_require_and_no_pull_request_is_left_out(): void {
		// What the rules of main (the ruleset "Protect main", a setting on GitHub) require of this workflow: while no job
		// reports a check of that name, no pull request can be merged.
		$required = array( 'Analyze (actions)', 'Analyze (javascript-typescript)' );

		// The names the jobs report: the job's name once for each language of its matrix.
		$jobs = self::jobs( 'codeql.yml' );
		$this->assertSame( array( 'analyze' ), array_keys( $jobs ) );
		$job = $jobs['analyze'];
		$this->assertSame( 1, preg_match_all( '/^    name: (.+)$/m', $job, $name ) );
		$this->assertSame( 1, preg_match( '/^    strategy:\n      fail-fast: false\n      matrix:\n        language: \[([a-z, -]+)\]\n    steps:\n/m', $job, $languages ), 'the matrix is the languages alone' );
		$names = array();
		foreach ( explode( ', ', $languages[1] ) as $language ) {
			$names[] = str_replace( '${{ matrix.language }}', $language, $name[1][0] );
		}
		$this->assertSame( array( 'Analyze (actions)', 'Analyze (javascript-typescript)' ), $names );
		$this->assertSame( array(), array_diff( $required, $names ) );
		// Each job analyses the language it is named after.
		$this->assertSame( 1, preg_match_all( '/^          languages: (.+)$/m', $job, $analysed ) );
		$this->assertSame( '${{ matrix.language }}', $analysed[1][0] );
		$this->assertSame( 1, preg_match_all( '/^          category: (.+)$/m', $job, $category ) );
		$this->assertSame( '/language:${{ matrix.language }}', $category[1][0] );

		// Every pull request into main has them, whoever pushed it and whatever it changes: the triggers are these to
		// the letter (no list of paths, no other kind of event), and neither the job nor a step has a condition.
		$text = str_replace( "\r\n", "\n", (string) file_get_contents( self::root() . '/.github/workflows/codeql.yml' ) );
		$this->assertSame( 1, preg_match( '/^on:\n(.*?\n)\npermissions:\n/ms', $text, $on ) );
		$this->assertSame( "  push:\n    branches: [main]\n  pull_request:\n    branches: [main]\n  schedule:\n    - cron: 'M H * * D'\n", preg_replace( "/'\d+ \d+ \* \* [0-6]'/", "'M H * * D'", $on[1] ) );
		$this->assertSame( 0, preg_match( '/^\s+(?:- )?(?:if|needs|continue-on-error):/m', $job ) );
		// The control: the pattern finds a condition where there is one.
		$this->assertSame( 1, preg_match( '/^\s+(?:- )?(?:if|needs|continue-on-error):/m', self::jobs( 'nightly.yml' )['report'] ) );

		// What its token may write is the results of the scan and nothing else.
		$this->assertStringContainsString( "    permissions:\n      contents: read\n      security-events: write\n    strategy:\n", $job );

		// No other workflow reports checks of these names.
		foreach ( array_diff( self::workflows(), array( 'codeql.yml' ) ) as $file ) {
			foreach ( self::jobs( $file ) as $id => $other ) {
				$this->assertSame( 0, preg_match( '/^    name: Analyze/m', $other ), "$file, $id" );
			}
		}
	}

	/**
	 * What the "uses:" lines of a workflow's text name, comment lines left out and quotes taken off.
	 *
	 * @param string $text A workflow's text.
	 * @return string[] One per line, in the order of the text.
	 */
	public static function used( string $text ): array {
		$used = array();
		foreach ( explode( "\n", str_replace( "\r\n", "\n", $text ) ) as $line ) {
			if ( 1 === preg_match( '/^\s*(?:-\s+)?uses:\s*(\S.*?)\s*(?:\s#.*)?$/', $line, $found ) ) {
				$used[] = trim( $found[1], '"\'' );
			}
		}
		return $used;
	}

	/**
	 * Of what a workflow uses, what is not pinned to a commit: anything but "<path>@<40 hexadecimal characters>" and
	 * an action of the repository itself ("./..."), which is of the commit that is checked out.
	 *
	 * @param string[] $used What used() gave.
	 * @return string[] Those not pinned.
	 */
	public static function unpinned( array $used ): array {
		return array_values(
			array_filter(
				$used,
				static function ( string $name ): bool {
					return 0 !== strpos( $name, './' ) && 1 !== preg_match( '/^[^@\s]+@[0-9a-f]{40}$/', $name );
				}
			)
		);
	}

	public function test_every_action_a_workflow_uses_is_pinned_to_a_commit_the_same_one_wherever_it_is_used(): void {
		$commits = array();
		$count   = 0;
		foreach ( self::workflows() as $file ) {
			$text = (string) file_get_contents( self::root() . '/.github/workflows/' . $file );
			$used = self::used( $text );
			// Every line that says "uses:" was read, so none is left out of the check by the way it is written.
			$this->assertSame( preg_match_all( '/^[^#\n]*\buses:/m', $text ), count( $used ), $file );
			$this->assertSame( array(), self::unpinned( $used ), $file );
			foreach ( $used as $name ) {
				if ( 0 === strpos( $name, './' ) ) {
					continue;
				}
				++$count;
				list( $path, $commit ) = explode( '@', $name );
				// The repository an action is in: its first two segments (github/codeql-action/init and .../analyze).
				$commits[ implode( '/', array_slice( explode( '/', $path ), 0, 2 ) ) ][ $commit ] = true;
			}
		}
		// The control: the scan finds what the workflows are known to use.
		$this->assertGreaterThanOrEqual( 50, $count );
		foreach ( array( 'actions/checkout', 'actions/cache', 'shivammathur/setup-php', 'github/codeql-action', 'WordPress/plugin-check-action' ) as $repository ) {
			$this->assertArrayHasKey( $repository, $commits );
		}
		foreach ( $commits as $repository => $of ) {
			$this->assertCount( 1, $of, $repository . ' is used at one commit' );
		}
	}

	public function test_an_action_that_is_not_pinned_to_a_whole_commit_is_found(): void {
		$commit = str_repeat( '0a1b2c3d', 5 );
		$text   = "jobs:\n  a:\n    steps:\n"
			. "      - uses: actions/checkout@{$commit} # v4\n"
			. "      - name: Cache\n        uses: actions/cache@v4\n"
			. "      - uses: actions/setup-node@" . substr( $commit, 0, 7 ) . " # v4\n"
			. "      - uses: actions/upload-artifact@" . substr( $commit, 0, 39 ) . "\n"
			. "      - uses: actions/download-artifact@" . strtoupper( $commit ) . "\n"
			. "      - uses: \"github/codeql-action/init@main\"\n"
			. "      - uses: github/codeql-action/analyze@{$commit}\n"
			. "      - uses: owner/name\n"
			. "      - uses: docker://alpine:3\n"
			. "      - uses: ./.github/actions/local\n"
			. "      # - uses: actions/commented@v1\n"
			. "    uses: owner/name/.github/workflows/reused.yml@v2\r\n";
		$used   = self::used( $text );
		$this->assertCount( 11, $used, 'every line is read but the comment' );
		$this->assertSame(
			array(
				'actions/cache@v4',
				'actions/setup-node@' . substr( $commit, 0, 7 ),
				'actions/upload-artifact@' . substr( $commit, 0, 39 ),
				'actions/download-artifact@' . strtoupper( $commit ),
				'github/codeql-action/init@main',
				'owner/name',
				'docker://alpine:3',
				'owner/name/.github/workflows/reused.yml@v2',
			),
			self::unpinned( $used )
		);
	}

	public function test_every_workflow_grants_read_only_at_the_top(): void {
		foreach ( self::workflows() as $file ) {
			$text = str_replace( "\r\n", "\n", (string) file_get_contents( self::root() . '/.github/workflows/' . $file ) );
			$this->assertSame( 1, preg_match( '/^permissions:\n  contents: read\n\n/m', $text ), $file );
		}
	}
}
