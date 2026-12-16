<?php

namespace WPCheckpoint\Tests\Fixtures\Restore;

use WPCheckpoint\Archive\ZipReader;
use WPCheckpoint\Database\TableExporter;
use WPCheckpoint\Database\WpdbConnection;
use WPCheckpoint\Jobs\SwapStep;
use WPCheckpoint\Jobs\Budget;
use WPCheckpoint\Jobs\Job;
use WPCheckpoint\Jobs\Residue;
use WPCheckpoint\Jobs\RestoreJob;
use WPCheckpoint\Jobs\RestorePreflightStep;
use WPCheckpoint\Jobs\Runner;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Plugin;
use WPCheckpoint\Support\Directories;
use WPCheckpoint\Support\Deleter;
use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Tests\Fixtures\Archive\ArchiveBuilder;
use WPCheckpoint\Tests\Fixtures\Jobs\JobTestCase;
use WPCheckpoint\Tests\Fixtures\Leftovers;
use WPCheckpoint\Tests\Fixtures\Sandbox;

/**
 * Backups made of this site's own tables with the real exporter (1 MiB
 * chunks, so a table of a few MB spans several), packed by ArchiveBuilder
 * into the plugin's backups directory; and restore jobs run on them.
 */
abstract class RestoreTestCase extends JobTestCase {

	/** @var string[] Tables a test created. */
	protected $created = array();

	/** @var ArchiveBuilder[] */
	private $builders = array();

	/** @var float */
	protected $now = 1_800_000_000.0;

	/** @var string The stand-in for the running copy of this plugin the test's restores read (PluginStandIn::dir()). */
	protected $plugin_copy = '';

	/** @var string[]|null The restore's tables ("wcptmp", "wcpold") there before the test; null before set_up(). */
	private $run_tables_before = null;

	public function set_up(): void {
		parent::set_up();
		$this->run_tables_before = Leftovers::tables();
		// The restore as it is; the running plugin copy it reads and stages is this test's stand-in (PluginStandIn).
		$this->plugin_copy = PluginStandIn::dir();
		$steps             = Plugin::instance()->job_types()->get( RestoreJob::ID )->steps();
		foreach ( $steps as $i => $step ) {
			if ( SwapStep::ID === $step->id() ) {
				// Up to the final check: the swap renames the site's own tables and directories, and its tests set it
				// up in a sandbox of their own (SwapTestCase).
				unset( $steps[ $i ] );
			}
		}
		$this->register( RestoreJob::ID, array_values( $steps ) );
	}

	/**
	 * The parts of a staging step a test makes: its own. The stand-in for the running plugin (its directory, main file)
	 * is given to the step when a registry hands it out (PluginStandIn), as to the registered restore's.
	 *
	 * @param array<string, mixed> $more The test's parts.
	 * @return array<string, mixed>
	 */
	protected function staging_parts( array $more = array() ): array {
		return $more;
	}

	/**
	 * The parts of a final check a test makes: its own; the stand-in and its version come as for staging_parts().
	 *
	 * @param array<string, mixed> $more The test's parts.
	 * @return array<string, mixed>
	 */
	protected function check_parts( array $more = array() ): array {
		return $more;
	}

	/**
	 * Clean up and let go of the backups this test made so far (tear_down() does; a test that makes many in a loop
	 * does between them, or what they hold adds up in one process).
	 */
	protected function release_backups(): void {
		foreach ( $this->builders as $builder ) {
			$builder->cleanup();
		}
		// PHPUnit keeps every test object to the end of the suite: what they hold adds up in one process.
		$this->builders = array();
	}

	public function tear_down(): void {
		\WPCheckpoint\Tests\Fixtures\OpenTransaction::roll_back(); // What the test left uncommitted is not committed by what follows.
		global $wpdb;
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );
		foreach ( $this->created as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		// The restore's tables this test's jobs made (moved-aside "wcpold" ones included), and only those: another
		// test's are its own to remove, and the suite's leftover check names the test that left them.
		if ( null !== $this->run_tables_before ) {
			foreach ( array_diff( Leftovers::tables(), $this->run_tables_before ) as $table ) {
				$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
			}
		}
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
		$this->release_backups(); // The stand-in for the running plugin goes at the test's end (PluginStandIn).
		// The staging a completed restore leaves for the swap (and a failed one for its retry): not left behind a test.
		foreach ( Residue::scan_site( Residue::site_dirs( ScanRoots::site_directories() ), Directories::own_tokens() ) as $entry ) {
			Deleter::delete_tree( $entry['parent'], $entry['path'] );
		}
		parent::tear_down();
	}

	/**
	 * Create a table (dropped after the test).
	 */
	protected function create( string $table, string $definition ): void {
		global $wpdb;
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		$wpdb->query( "CREATE TABLE `{$table}` {$definition}" );
		$error = $wpdb->last_error; // Before the next statement clears it.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
		$this->assertSame( '', $error, $table );
		$this->created[] = $table;
	}

	/**
	 * The chunks of a table as the exporter writes them, and its row count.
	 *
	 * @return array{0: string[], 1: int}
	 */
	protected function export_table( string $table ): array {
		$dir = sys_get_temp_dir() . '/wpc-restore-export-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir, 0700 );
		$exporter = new TableExporter( new WpdbConnection(), $dir, ArchiveBuilder::CHUNK_BYTES, 262144 );
		$state    = TableExporter::initial_state( $table );
		for ( $i = 0; $i < 10000 && empty( $state['done'] ); $i++ ) {
			$state = $exporter->step( $state );
		}
		$chunks = array();
		for ( $c = 1; $c <= (int) $state['chunks']; $c++ ) {
			$chunks[] = (string) file_get_contents( $exporter->chunk_path( $table, $c ) );
		}
		Sandbox::remove( $dir );
		return array( $chunks, (int) $state['rows'] );
	}

	/**
	 * A backup of these tables of this site (chunk contents may be edited), in the backups directory.
	 *
	 * @param string[]      $tables  Tables in order.
	 * @param callable|null $edit    function( string $table, string[] $chunks ): string[].
	 * @param callable|null $site    function( array $site ): array, the manifest's site.
	 * @param array         $options ArchiveBuilder options; rows: table => row count where edited chunks change it; files: path => content; groups: the manifest's content groups; counts: group => the manifest's count of its files (none: a manifest without the counts, as archives were written before them); states: group => what the manifest says it knows of the group, where not "listed"; layout: the manifest's files.layout (none: an archive written before the paths were canonical); lists: "unread", "left_out", "not_held" => array( paths, more ), the manifest's lists of entries not in the archive (none: a manifest without them, as archives were written before them; given, every one of the three is written, empty where not given).
	 * @return string The backup's base name.
	 */
	protected function backup( array $tables, $edit = null, $site = null, array $options = array() ): string {
		global $wpdb;
		$rows    = array();
		$counts  = $options['rows'] ?? array();
		$files   = $options['files'] ?? array();
		// The content groups the manifest says the backup holds: the ones given, or the ones the files are in (by
		// the path as written: "wp-content/<group>/", anything else under "wp-content/" other content; a file outside
		// it is in none). A backup that names a group it has no file for is a case of its own (RestoreGroupGuardTest):
		// the restore asks before it swaps such a group's directory for an empty one.
		$groups     = $options['groups'] ?? self::groups_of( array_keys( $files ) );
		$group_nums = $options['counts'] ?? null;
		$group_says = $options['states'] ?? array();
		$layout     = $options['layout'] ?? null;
		$lists      = $options['lists'] ?? null;
		unset( $options['rows'], $options['files'], $options['groups'], $options['counts'], $options['states'], $options['layout'], $options['lists'] );
		$builder = new ArchiveBuilder(
			$options + array(
				'manifest' => static function ( array $manifest ) use ( &$rows, $site, $wpdb, $groups, $group_nums, $group_says, $layout, $lists ): array {
					if ( null !== $layout ) {
						$manifest['files']['layout'] = $layout; // The manifest's word that the paths are canonical.
					}
					if ( null !== $lists ) {
						foreach ( array( 'unread', 'left_out', 'not_held' ) as $list ) {
							$paths                       = array_values( (array) ( $lists[ $list ][0] ?? array() ) );
							$more                        = (int) ( $lists[ $list ][1] ?? 0 );
							$manifest['files'][ $list ] = array(
								'count' => count( $paths ) + $more,
								'paths' => $paths,
								'more'  => $more,
							);
						}
					}
					if ( null !== $groups ) {
						$manifest['contents']['files'] = $groups;
					}
					if ( null !== $group_nums ) {
						$manifest['files']['groups'] = array();
						foreach ( $group_nums as $group => $count ) {
							$manifest['files']['groups'][ $group ] = array(
								'count' => $count,
								'state' => $group_says[ $group ] ?? 'listed',
							);
						}
					}
					foreach ( $manifest['database']['tables'] as $i => $table ) {
						$manifest['database']['tables'][ $i ]['rows'] = $rows[ $table['name'] ];
					}
					$manifest['site']['table_prefix'] = $wpdb->base_prefix;
					$manifest['site']['multisite']    = is_multisite();
					if ( null !== $site ) {
						$manifest['site'] = $site( $manifest['site'] );
					}
					return $manifest;
				},
			)
		);
		$this->builders[] = $builder;
		foreach ( $files as $path => $content ) {
			$builder->file( (string) $path, (string) $content );
		}
		foreach ( $tables as $table ) {
			list( $chunks, $count ) = $this->export_table( $table );
			if ( null !== $edit ) {
				$chunks = $edit( $table, $chunks );
			}
			$rows[ $table ] = $counts[ $table ] ?? $count;
			$builder->table( $table, $chunks );
		}
		$builder->build();
		$backups = $this->backups_dir();
		foreach ( array_merge( $builder->volumes, array( $builder->manifest_path ) ) as $file ) {
			copy( $file, $backups . '/' . basename( $file ) );
		}
		return ArchiveBuilder::BASE;
	}

	/**
	 * The backups directory the test's backups are put in (the plugin's own; SwapTestCase may name another
	 * installation's).
	 *
	 * @return string
	 */
	/**
	 * The content groups a backup's files are in, in the manifest's order.
	 *
	 * @param array<int, int|string> $paths Archive paths.
	 * @return string[]
	 */
	protected static function groups_of( array $paths ): array {
		$in = array();
		foreach ( $paths as $path ) {
			$parts = explode( '/', (string) $path );
			if ( count( $parts ) < 2 || 'wp-content' !== $parts[0] ) {
				continue;
			}
			$named                                       = count( $parts ) >= 3 && in_array( $parts[1], array( 'plugins', 'themes', 'uploads', 'mu-plugins' ), true );
			$in[ $named ? $parts[1] : 'other-content' ] = true;
		}
		return array_values( array_intersect( array( 'plugins', 'themes', 'uploads', 'mu-plugins', 'other-content' ), array_keys( $in ) ) );
	}

	/**
	 * Answer every question a paused restore asks, each by its kind, and run it on.
	 *
	 * @param Job                   $job     Paused job.
	 * @param array<string, string> $answers Kind => choice.
	 * @return Job
	 */
	protected function answer_and_run( Job $job, array $answers ): Job {
		$by_id = array();
		foreach ( $job->questions as $question ) {
			$this->assertArrayHasKey( $question['kind'], $answers, 'an answer for every question asked' );
			$by_id[ $question['id'] ] = $answers[ $question['kind'] ];
		}
		$this->assertNotNull( Plugin::instance()->job_actions()->answer( $job->id, $by_id ) );
		// Answered, it is paused still: the next tick takes it up.
		$runner = Plugin::instance()->runner();
		$this->autocommit(
			static function () use ( $runner, $job ): void {
				$runner->tick( $job->id, microtime( true ) );
			}
		);
		return $this->run_restore( Plugin::instance()->jobs()->find( $job->id ) );
	}

	protected function backups_dir(): string {
		return Plugin::instance()->directories()->backups();
	}

	/**
	 * The zip method (ZipFormat::METHOD_*) of an entry of a backup in the backups directory.
	 */
	protected function entry_method( string $base, string $entry ): int {
		return (int) $this->entry( $base, $entry )['method'];
	}

	/**
	 * An entry of a backup in the backups directory, as its central directory has it.
	 *
	 * @return array<string, mixed>
	 */
	protected function entry( string $base, string $entry ): array {
		foreach ( (array) glob( Plugin::instance()->directories()->backups() . '/' . $base . '*' ) as $volume ) {
			if ( '.manifest.json' === substr( (string) $volume, -14 ) ) {
				continue;
			}
			$found = ZipReader::open( (string) $volume )->find( $entry );
			if ( null !== $found ) {
				return $found;
			}
		}
		$this->fail( 'no entry ' . $entry );
	}

	/**
	 * The site's own tables every restore of it needs.
	 *
	 * @return string[]
	 */
	protected static function site_tables(): array {
		global $wpdb;
		return is_multisite() ? array( $wpdb->base_prefix . 'options', $wpdb->base_prefix . 'sitemeta' ) : array( $wpdb->base_prefix . 'options' );
	}

	/**
	 * The restore's steps up to the final check (without the swap, which the swap's own tests set up).
	 *
	 * @param \WPCheckpoint\Jobs\Step[] $steps Steps.
	 * @return \WPCheckpoint\Jobs\Step[]
	 */
	public static function up_to_check( array $steps ): array {
		return array_values(
			array_filter(
				$steps,
				static function ( \WPCheckpoint\Jobs\Step $step ): bool {
					return SwapStep::ID !== $step->id();
				}
			)
		);
	}

	/**
	 * The restore's steps with the one of the same id replaced (by id: a step added in between moves the others).
	 *
	 * @param \WPCheckpoint\Jobs\Step $step Replacement.
	 * @return \WPCheckpoint\Jobs\Step[]
	 */
	protected static function restore_steps_with( \WPCheckpoint\Jobs\Step $step ): array {
		$steps = self::up_to_check( Plugin::instance()->job_types()->get( RestoreJob::ID )->steps() );
		foreach ( $steps as $i => $existing ) {
			if ( $existing->id() === $step->id() ) {
				$steps[ $i ] = $step;
				return $steps;
			}
		}
		throw new \LogicException( 'The restore has no step ' . $step->id() );
	}

	/**
	 * Start a restore job.
	 */
	protected function start_restore( string $base, array $options = array() ): Job {
		return Plugin::instance()->jobs()->create( RestoreJob::ID, self::$admin_id, array(), array_merge( array( 'base' => $base ), $options ) );
	}

	/**
	 * Tick until the job is no longer running (large budget), or with one short tick at a time.
	 */
	protected function run_restore( Job $job, bool $small = false, int $max = 500 ): Job {
		$runner = $small ? $this->small_runner() : Plugin::instance()->runner();
		for ( $i = 0; $i < $max; $i++ ) {
			$now = Plugin::instance()->jobs()->find( $job->id );
			if ( ! in_array( $now->status, array( Job::QUEUED, Job::RUNNING ), true ) ) {
				// The test's own transaction holds a snapshot from before the import's connection created its tables.
				$GLOBALS['wpdb']->query( 'COMMIT' );
				return $now;
			}
			// As WP-CLI drives it: the job row committed between ticks, so the restore's own connection, which fences
			// its writes on that row (Restore\JobFence), does not wait for the test's transaction.
			$this->autocommit(
				static function () use ( $runner, $job ): void {
					$runner->tick( $job->id, microtime( true ) );
				}
			);
		}
		$this->fail( 'the restore did not end' );
	}


	/**
	 * One tick whose writes through $wpdb are committed as they are made, as outside a test: the restore's own
	 * connection reads the job row WordPress wrote (Restore\SameData, at the platform check and before the swap).
	 *
	 * @param Runner $runner Runner.
	 * @param Job    $job    Job.
	 * @param float  $at     When the request started.
	 * @return \WPCheckpoint\Jobs\TickResult
	 */
	protected function committed_tick( Runner $runner, Job $job, float $at ): \WPCheckpoint\Jobs\TickResult {
		return $this->autocommit(
			static function () use ( $runner, $job, $at ): \WPCheckpoint\Jobs\TickResult {
				return $runner->tick( $job->id, $at );
			}
		);
	}

	/**
	 * A runner whose clock moves on at every look, so each tick does a statement or two.
	 */
	protected function small_runner(): Runner {
		return new Runner(
			Plugin::instance()->jobs(),
			Plugin::instance()->job_types(),
			new Redactor( Redactor::installation_secrets() ),
			array(
				'clock'        => function (): float {
					$this->now += 0.25;
					return $this->now;
				},
				'memory'       => static function (): int {
					return 10 * 1048576;
				},
				'budget'       => new Budget( 2, 32 * 1048576, false ),
				'memory_limit' => -1,
			)
		);
	}

	/**
	 * The job's work directory.
	 */
	protected function work( Job $job ): string {
		return Residue::work_dir( $job->storage_path, $job->id );
	}

	/**
	 * The plan of a restore: backup name => temporary name.
	 *
	 * @return array<string, string>
	 */
	protected function temporary_names( Job $job ): array {
		return array_column( RestorePreflightStep::load_plan( $this->work( Plugin::instance()->jobs()->find( $job->id ) ) )['plan']->tables(), 'temporary', 'table' );
	}

	/**
	 * Every row of a table in primary key order (or all columns' order).
	 *
	 * @return array<int, array<string, string|null>>
	 */
	protected function rows_of( string $table ): array {
		global $wpdb;
		$columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
		return (array) $wpdb->get_results( "SELECT * FROM `{$table}` ORDER BY " . implode( ', ', array_map( static function ( string $c ): string {
			return "`{$c}`";
		}, $columns ) ), ARRAY_A );
	}

	/**
	 * A fingerprint of every live table of this site (names and content).
	 *
	 * @return array<string, string>
	 */
	protected function live_site(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ) ) as $table ) {
			if ( in_array( $table, array( $wpdb->base_prefix . 'wpcheckpoint_jobs', $wpdb->base_prefix . 'wpcheckpoint_swap_plan' ), true ) ) {
				continue; // The restore's own row and plan change.
			}
			$rows = $this->rows_of( $table );
			if ( in_array( $table, array( $wpdb->base_prefix . 'options', $wpdb->base_prefix . 'sitemeta' ), true ) ) {
				// The plugin's own bookkeeping (its options, transients, the cron option) moves while any job runs.
				$rows = array_values(
					array_filter(
						$rows,
						static function ( array $row ): bool {
							$name = (string) ( $row['option_name'] ?? $row['meta_key'] ?? '' );
							return false === strpos( $name, 'wpcheckpoint' ) && 'cron' !== $name && 0 !== strpos( $name, '_transient' ) && 0 !== strpos( $name, '_site_transient' );
						}
					)
				);
			}
			$out[ $table ] = md5( (string) wp_json_encode( $rows ) );
		}
		ksort( $out );
		return $out;
	}
}
