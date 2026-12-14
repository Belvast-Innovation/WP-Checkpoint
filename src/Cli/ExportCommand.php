<?php
/**
 * WP-CLI: wp wpcheckpoint export.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Cli;

use WP_CLI;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Jobs\ExportJob;
use WPCheckpoint\Jobs\ExportOptions;
use WPCheckpoint\Jobs\JobActions;
use WPCheckpoint\Jobs\JobPresenter;
use WPCheckpoint\Jobs\JobConflict;
use WPCheckpoint\Jobs\JobsUnavailable;
use WPCheckpoint\Support\Directories;

defined( 'ABSPATH' ) || exit;

/**
 * Back up this site into the plugin's backups directory.
 */
final class ExportCommand {

	/**
	 * Actions.
	 *
	 * @var JobActions
	 */
	private $actions;

	/**
	 * Presenter.
	 *
	 * @var JobPresenter
	 */
	private $presenter;

	/**
	 * Storage directories.
	 *
	 * @var Directories
	 */
	private $directories;

	/**
	 * Constructor.
	 *
	 * @param JobActions   $actions     Actions.
	 * @param JobPresenter $presenter   Presenter.
	 * @param Directories  $directories Storage directories.
	 */
	public function __construct( JobActions $actions, JobPresenter $presenter, Directories $directories ) {
		$this->actions     = $actions;
		$this->presenter   = $presenter;
		$this->directories = $directories;
	}

	/**
	 * Back up the site: database and files, or one of them.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask: keep going without unreadable files and directories (the backup is marked incomplete and names them), include large directories, stop on rows larger than the single-row limit, stop when the directory of a whole content group cannot be read (see --exclude-group), and stop when the content directory has an entry at a content group's path (see --skip-at-group-paths).
	 *
	 * [--exclude-group=<groups>]
	 * : Comma-separated content groups to leave out of the backup: plugins, themes, uploads, mu-plugins, other-content. A group left out is not in the backup at all, and a restore of it keeps that group of the site as it is.
	 *
	 * [--skip-at-group-paths]
	 * : Leave out, without asking, an entry of the content directory that has a content group's name (plugins, themes, uploads, mu-plugins) while that group's directory is in another place: a backup keeps that path for the group's files. The backup's warnings name each entry left out.
	 *
	 * [--database-only]
	 * : Only the database.
	 *
	 * [--files-only]
	 * : Only the files.
	 *
	 * [--exclude=<patterns>]
	 * : Comma-separated path patterns to leave out, relative to the site (wp-content/cache/*).
	 *
	 * [--exclude-table=<tables>]
	 * : Comma-separated tables to leave out.
	 *
	 * [--include-table=<tables>]
	 * : Comma-separated tables to include although they look like another WordPress installation in the same database.
	 *
	 * [--wait]
	 * : Wait through retries instead of exiting.
	 *
	 * [--porcelain]
	 * : Print only the backup's base name on success; warnings go to standard error.
	 *
	 * ## EXIT CODES
	 *
	 * 0 backup written, 1 failed, 2 cancelled, 3 taken over by another process, 4 waiting (run again, or use --wait), 5 another process is running it, 6 waiting for your decision (the answer command is printed), 7 the job completed but its backup cannot be confirmed (no longer in backups/, or not identifiable any more).
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpcheckpoint export --yes
	 *     wp wpcheckpoint export --database-only --porcelain
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Options.
	 * @return void
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		Unexpected::guard(
			function () use ( $args, $assoc_args ): void {
				$this->invoke_body( $args, $assoc_args );
			},
			array( $this->presenter, 'clean' )
		);
	}

	/**
	 * Command-line flags as export options (ExportOptions validates them).
	 *
	 * @param array<string, mixed> $assoc_args Flags.
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException When both --database-only and --files-only are given, or --exclude-group with
	 *                                   --database-only, or --exclude-group names a group that is not one.
	 */
	public static function options( array $assoc_args ): array {
		$options = array();
		if ( ! empty( $assoc_args['database-only'] ) && ! empty( $assoc_args['files-only'] ) ) {
			throw new \InvalidArgumentException( 'Choose either --database-only or --files-only, not both.' );
		}
		if ( ! empty( $assoc_args['database-only'] ) ) {
			$options['contents'] = array( 'files' => array() );
		}
		if ( ! empty( $assoc_args['files-only'] ) ) {
			$options['contents'] = array( 'database' => false );
		}
		if ( isset( $assoc_args['exclude-group'] ) ) {
			if ( ! empty( $assoc_args['database-only'] ) ) {
				throw new \InvalidArgumentException( '--exclude-group leaves out content groups of a backup of the files; --database-only has none.' );
			}
			$left_out = array_values(
				array_filter(
					array_map( 'trim', explode( ',', (string) $assoc_args['exclude-group'] ) ),
					static function ( string $group ): bool {
						return '' !== $group;
					}
				)
			);
			$unknown  = array_values( array_diff( $left_out, ScanRoots::GROUPS ) );
			if ( array() === $left_out || array() !== $unknown ) {
				throw new \InvalidArgumentException( sprintf( '--exclude-group takes content groups: %s.', implode( ', ', ScanRoots::GROUPS ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the fixed group names.
			}
			$options['contents']          = isset( $options['contents'] ) ? $options['contents'] : array();
			$options['contents']['files'] = array_values( array_diff( ScanRoots::GROUPS, $left_out ) );
		}
		foreach ( array(
			'exclude'       => 'exclusions',
			'exclude-table' => 'exclude_tables',
			'include-table' => 'include_tables',
		) as $flag => $key ) {
			if ( isset( $assoc_args[ $flag ] ) ) {
				$options[ $key ] = array_values(
					array_filter(
						array_map( 'trim', explode( ',', (string) $assoc_args[ $flag ] ) ),
						static function ( string $item ): bool {
							return '' !== $item;
						}
					)
				);
			}
		}
		if ( ! empty( $assoc_args['yes'] ) ) {
			$options['policy'] = ExportOptions::UNATTENDED;
		}
		if ( ! empty( $assoc_args['skip-at-group-paths'] ) ) {
			$options['policy']['group_paths'] = 'continue';
		}
		return $options;
	}

	/**
	 * The body of __invoke(), run through Unexpected::guard().
	 *
	 * @param string[]             $args       Positional arguments (see __invoke()).
	 * @param array<string, mixed> $assoc_args Options (see __invoke()).
	 * @return void
	 */
	private function invoke_body( array $args, array $assoc_args ): void {
		unset( $args );
		try {
			$options = ExportOptions::normalize( self::options( $assoc_args ) );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $this->presenter->clean( $e->getMessage() ) ); // Exits.
		}
		$porcelain = ! empty( $assoc_args['porcelain'] );
		try {
			$job = $this->actions->start( ExportJob::ID, get_current_user_id(), $options );
		} catch ( JobsUnavailable $e ) {
			WP_CLI::error( $this->presenter->clean( $e->getMessage() ) ); // Exits.
		} catch ( JobConflict $e ) {
			WP_CLI::error( $this->presenter->clean( $e->getMessage() ) ); // Exits.
		}
		if ( ! $porcelain ) {
			WP_CLI::line( sprintf( 'Backup job %d started.', $job->id ) );
		}
		$run = ExportRun::terminal( $this->actions, $this->presenter, $this->directories );
		WP_CLI::halt( $run->run( $job->id, ! empty( $assoc_args['wait'] ), $porcelain ) );
	}
}
