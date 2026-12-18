<?php
/**
 * What a paused job's questions are about, in words.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Files\NotHeldKinds;
use WPCheckpoint\Files\ScanRoots;
use WPCheckpoint\Restore\LinkedTargets;
use WPCheckpoint\Restore\IncomingQuestions;
use WPCheckpoint\Restore\IncomingTables;
use WPCheckpoint\Restore\RestoreFiles;
use WPCheckpoint\Restore\SiteCheck;
use WPCheckpoint\Support\Directories;
use WPCheckpoint\Support\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * A question stored on a job holds only an id, a kind, counts and choices
 * (JobRepository::validate_questions()); what it is about (which directory,
 * which table, which files) is in the job's work files. This turns both
 * into one line per question, for every place that asks: the terminal
 * (ExportRun) and the admin page (REST). Every text goes through the given
 * cleaner (JobPresenter::clean()); the work files are read only when the
 * job belongs to the current storage directory.
 */
final class QuestionText {

	/**
	 * Unreadable files, or tables, listed with their question.
	 */
	const MAX_LISTED = 5;

	/**
	 * The restore's questions about tables another installation may use (RestorePreflightStep), by their kind (their
	 * ids carry a digest of their tables, IncomingQuestions): the kind of table each is about (IncomingTables).
	 */
	const TABLE_QUESTIONS = array(
		'tables_of_either_installation'           => IncomingTables::UNCERTAIN,
		'tables_shared_with_another_installation' => IncomingTables::SHARED,
	);

	/**
	 * What a question says first when it is asked again because its answer could not be acted on
	 * (SwapStep::UNREAD_KINDS): what was seen, the likely causes, what each answer does now. It does not say that the
	 * database is another one: that was not seen (Restore\SameData).
	 *
	 * @param string $kind SwapStep::UNVERIFIED_UNREAD_KIND or SwapStep::CARRY_UNREAD_KIND.
	 * @return string
	 */
	public static function unread( string $kind ): string {
		if ( SwapStep::UNVERIFIED_UNREAD_KIND === $kind ) {
			return __( 'Your answer to undo could not be acted on, and it does not stand: the restore\'s own database connection (made with the settings of wp-config.php) did not read within 4 seconds what WordPress had just written for this job. The most likely causes: a database drop-in (wp-content/db.php) sends WordPress to another database than the one wp-config.php names, or the database\'s replication was behind. Nothing was changed. Answer "undo" again to try it once more (if replication was behind, it goes on), or answer "keep": the restored site then stays and the restore is completed.', 'wp-checkpoint' );
		}
		return __( 'Your answer to put the site back could not be acted on, and it does not stand: the restore\'s own database connection (made with the settings of wp-config.php) did not read within 4 seconds what WordPress had just written for this job. The most likely causes: a database drop-in (wp-content/db.php) sends WordPress to another database than the one wp-config.php names, or the database\'s replication was behind. Nothing was changed. Answer "put_back" again to try it once more (if replication was behind, it goes on). What "keep" does, and whether it can be answered from here, is said below.', 'wp-checkpoint' );
	}

	/**
	 * The job's questions in words.
	 *
	 * @param Job         $job         Paused job.
	 * @param Directories $directories Current storage directories.
	 * @param callable    $clean       Text cleaner.
	 * @return array<int, array{id: string, kind: string, choices: string[], text: string, listed: string[]}>
	 */
	public static function for_job( Job $job, Directories $directories, callable $clean ): array {
		$findings = array();
		$tables   = array();
		$work     = self::work_dir( $job, $directories );
		if ( '' !== $work && ExportPlan::exists( $work, ExportPlan::REVIEW ) ) {
			try {
				$review   = ExportPlan::read( $work, ExportPlan::REVIEW );
				$findings = isset( $review['findings'] ) && is_array( $review['findings'] ) ? $review['findings'] : array();
			} catch ( \RuntimeException $e ) {
				$findings = array(); // Gone or changed since: each question is still listed, with a generic line.
			}
		}
		if ( '' !== $work && ExportPlan::exists( $work, RestoreFiles::INCOMING ) ) {
			try {
				$tables = ExportPlan::read( $work, RestoreFiles::INCOMING );
			} catch ( \RuntimeException $e ) {
				$tables = array(); // As above: the question stays, without its tables.
			}
		}
		$out = array();
		foreach ( $job->questions as $question ) {
			$id     = (string) $question['id'];
			$asked  = (string) ( $question['kind'] ?? '' );
			$kind   = SwapStep::UNREAD_KINDS[ $asked ] ?? $asked; // Asked again: the question it is asked again for, and why.
			$listed = 'unreadable' === $id && isset( $findings['unreadable']['listed'] ) ? array_slice( array_filter( (array) $findings['unreadable']['listed'], 'is_string' ), 0, self::MAX_LISTED ) : array();
			if ( ReviewStep::GROUP_PATHS === $id && isset( $findings['group_paths']['listed'] ) ) {
				$listed = array_slice( array_filter( (array) $findings['group_paths']['listed'], 'is_string' ), 0, self::MAX_LISTED );
			}
			$shown = array();
			if ( isset( self::TABLE_QUESTIONS[ $kind ] ) && self::lists( $id, $kind, $tables ) ) {
				$shown  = $tables;
				$listed = array_slice( array_filter( (array) $tables[ self::TABLE_QUESTIONS[ $kind ] ], 'is_string' ), 0, self::MAX_LISTED );
			}
			if ( LinkedTargets::KIND === $kind && '' !== $work ) {
				$listed = self::linked( $id, $work, $clean );
			}
			if ( RestoreFilesPreflightStep::UNMAPPED_KIND === $kind && '' !== $work ) {
				$listed = self::unmapped( $work );
			}
			if ( RestoreFilesPreflightStep::EMPTY_KIND === $kind && '' !== $work ) {
				$shown  = self::empty_groups( $id, $work );
				$listed = array_slice( array_filter( (array) ( $shown['groups'] ?? array() ), 'is_string' ), 0, self::MAX_LISTED );
			}
			if ( RestoreFilesPreflightStep::MISSING_KIND === $kind && '' !== $work ) {
				$shown  = self::missing( $id, $work );
				$listed = (array) ( $shown['listed'] ?? array() );
			}
			$carry = null;
			if ( SwapStep::CARRY_KIND === $kind || SwapStep::REDO_CARRY_KIND === $kind ) {
				$carry = self::carry_file( $work, SwapStep::CARRY_KIND === $kind ? RestoreFiles::CARRY_BACK : RestoreFiles::REDO_CARRY );
			}
			if ( null !== $carry ) {
				$listed = null === $carry['names'] ? array() : array_slice( $carry['names'], 0, self::MAX_LISTED );
			}
			switch ( $kind ) {
				case SwapStep::UNVERIFIED_KIND:
					$text = self::unverified( $job );
					break;
				case SwapStep::CARRY_KIND:
					$text = self::carry( $job, $question, $carry );
					if ( SwapStep::putting_back( $job->cursor ) && ! JobRepository::managed_with( $job, $directories ) ) {
						// Neither answer is taken from here (JobRepository::not_kept_here(), and the job is not run here).
						/* translators: %d: job id */
						$text .= ' ' . sprintf( __( 'This job is managed by another installation of WP Checkpoint: it is answered there, or taken over here first with wp wpcheckpoint job rebind %d (wp wpcheckpoint job status says how).', 'wp-checkpoint' ), $job->id );
					} elseif ( SwapStep::putting_back( $job->cursor ) && '' === $work ) {
						// Taken over from another storage directory: what keep needs is there (JobRepository::not_kept_here()).
						$text .= ' ' . __( 'Here only "put back" can be answered: what the put-back wrote over is kept in another storage directory, so keep cannot put the job back as it was from here.', 'wp-checkpoint' );
					}
					break;
				case SwapStep::REDO_CARRY_KIND:
					$text = self::redo_carry( $job, $question, $carry );
					break;
				case SwapStep::AFTER_UNDO_KIND:
					$text = self::after_undo( $job, $work );
					break;
				default:
					$text = self::describe( $id, $question, $findings, $shown );
			}
			if ( isset( SwapStep::UNREAD_KINDS[ $asked ] ) ) {
				$text = self::unread( $asked ) . ' ' . $text;
			}
			$out[] = array(
				'id'      => $id,
				'kind'    => (string) ( $question['kind'] ?? '' ),
				'choices' => array_map( 'strval', (array) ( $question['choices'] ?? array() ) ),
				'text'    => (string) call_user_func( $clean, $text ),
				'listed'  => array_map(
					static function ( string $p ) use ( $clean ): string {
						return (string) call_user_func( $clean, $p );
					},
					$listed
				),
			);
		}
		return $out;
	}

	/**
	 * The question of a restore whose restored site could not be checked after the swap: what the checks found (the
	 * swap's cursor keeps it), and what undoing costs.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	private static function unverified( Job $job ): string {
		return sprintf(
			/* translators: %s: what the checks found */
			__( 'The restored site could not be checked after the swap: %s. It is open to visitors now. Keep it, or undo the restore: undoing puts the site back as it was before the restore, and everything written on the site since the swap (orders, comments, edits, new users) is lost.', 'wp-checkpoint' ),
			SwapStep::unchecked_text( isset( $job->cursor['unverified'] ) && is_array( $job->cursor['unverified'] ) ? $job->cursor['unverified'] : array() )
		);
	}

	/**
	 * What the swap wrote before it asked about a carry that failed (RestoreFiles::CARRY_BACK on an undo,
	 * RestoreFiles::REDO_CARRY on a redo): why, and the names of the rows that would not be carried (null when they
	 * could not be read); null when the file is not there or cannot be read.
	 *
	 * @param string $work The job's work directory ('' when it is not this storage directory's).
	 * @param string $name The file.
	 * @return array{reason: string, names: string[]|null}|null
	 */
	private static function carry_file( string $work, string $name ) {
		if ( '' === $work || ! ExportPlan::exists( $work, $name ) ) {
			return null;
		}
		try {
			$read = ExportPlan::read( $work, $name );
		} catch ( \RuntimeException $e ) {
			return null;
		}
		return array(
			'reason' => is_string( $read['reason'] ?? null ) ? $read['reason'] : '',
			'names'  => is_array( $read['names'] ?? null ) ? array_values( array_filter( $read['names'], 'is_string' ) ) : null,
		);
	}

	/**
	 * The question of an undo whose carry back failed: what failed, what each answer does, what is lost, and until when
	 * it can be answered (the end of the time the restore can be undone in, from its commit: Undo::WINDOW_SECONDS).
	 *
	 * @param Job                                              $job      The job.
	 * @param array<string, mixed>                             $question The question.
	 * @param array{reason: string, names: string[]|null}|null $carry    carry_file().
	 * @return string
	 */
	private static function carry( Job $job, array $question, $carry ): string {
		$count = (int) ( $question['count'] ?? 0 );
		$why   = null === $carry || '' === $carry['reason'] ? __( 'the job log says why', 'wp-checkpoint' ) : $carry['reason'];
		$lost  = null === $carry || null === $carry['names']
			? __( 'which of WP Checkpoint\'s own settings would be lost could not be read', 'wp-checkpoint' )
			/* translators: %d: number of settings */
			: sprintf( _n( '%d setting of WP Checkpoint written since the restore would be lost (listed below)', '%d settings of WP Checkpoint written since the restore would be lost (listed below)', $count, 'wp-checkpoint' ), $count );
		return sprintf(
			/* translators: 1: why the carry failed, 2: what would be lost, 3: date and time (UTC) */
			__( 'The undo could not carry WP Checkpoint\'s own settings back into the site as it was before the restore (%1$s); nothing was put back yet, and the restored site is open to visitors as it was. Put the site back anyway: as the undo said, everything written on the site since the restore is dropped, and %2$s, among them may be where its backups are stored and how it recognises this site, so it may start a new storage directory and no longer list the backups it made. Or keep the restored site and give the undo up. Answer by %3$s UTC: after that the undo is given up and the restored site kept, whatever the answer.', 'wp-checkpoint' ),
			$why,
			$lost,
			gmdate( 'Y-m-d H:i', $job->committed_at + Undo::WINDOW_SECONDS )
		);
	}

	/**
	 * The question of a redo whose carry of WP Checkpoint's own settings into the restored copy failed: what failed,
	 * what each answer does, what is lost, and until when it can be answered (the end of the time a redo can be made in,
	 * from the undo: Undo::WINDOW_SECONDS).
	 *
	 * @param Job                                              $job      The job.
	 * @param array<string, mixed>                             $question The question.
	 * @param array{reason: string, names: string[]|null}|null $carry    carry_file().
	 * @return string
	 */
	private static function redo_carry( Job $job, array $question, $carry ): string {
		$count = (int) ( $question['count'] ?? 0 );
		$why   = null === $carry || '' === $carry['reason'] ? __( 'the job log says why', 'wp-checkpoint' ) : $carry['reason'];
		$lost  = null === $carry || null === $carry['names']
			? __( 'which of WP Checkpoint\'s own settings would be lost could not be read', 'wp-checkpoint' )
			/* translators: %d: number of settings */
			: sprintf( _n( '%d setting of WP Checkpoint written since the undo would be lost (listed below)', '%d settings of WP Checkpoint written since the undo would be lost (listed below)', $count, 'wp-checkpoint' ), $count );
		return sprintf(
			/* translators: 1: why the carry failed, 2: what would be lost, 3: date and time (UTC) */
			__( 'The redo could not carry WP Checkpoint\'s own settings into the restored copy (%1$s); nothing was swapped yet, and the site is open as the undo left it. Swap the restored copy back in anyway: as the redo said, everything written on the site since the undo is dropped, and %2$s, among them may be where its backups are stored and how it recognises this site. If the settings that would be lost have changed by the time the redo goes on, the answer is void and this is asked again with them. Or give the redo up. Answer by %3$s UTC: after that the redo is given up, whatever the answer.', 'wp-checkpoint' ),
			$why,
			$lost,
			gmdate( 'Y-m-d H:i', (int) ( $job->cursor['undone_at'] ?? 0 ) + Undo::WINDOW_SECONDS )
		);
	}

	/**
	 * The question of an undo whose site, as put back, failed its check or could not be checked: what was found
	 * (RestoreFiles::AFTER_UNDO), what each answer does, and until when it can be answered.
	 *
	 * @param Job    $job  The job.
	 * @param string $work The job's work directory ('' when it is not this storage directory's).
	 * @return string
	 */
	private static function after_undo( Job $job, string $work ): string {
		$found = '';
		if ( '' !== $work && ExportPlan::exists( $work, RestoreFiles::AFTER_UNDO ) ) {
			try {
				$read  = ExportPlan::read( $work, RestoreFiles::AFTER_UNDO );
				$found = is_string( $read['found'] ?? null ) ? $read['found'] : '';
			} catch ( \RuntimeException $e ) {
				$found = '';
			}
		}
		/* translators: 1: what the check found, 2: date and time (UTC) */
		$failed = __( 'The undo put the site back as it was before the restore, but the site\'s check then failed (%1$s). The site is open now: look at it before you answer. Keep it, or swap the restored copy back in: that drops everything written on the site since the undo, and runs every check of a redo first. Answer by %2$s UTC: after that the site is kept.', 'wp-checkpoint' );
		/* translators: 1: what the check found, 2: date and time (UTC) */
		$unsure = __( 'The undo put the site back as it was before the restore, but the site could not be checked (%1$s). The site is open now: look at it before you answer. Keep it, or swap the restored copy back in: that drops everything written on the site since the undo, and runs every check of a redo first. Answer by %2$s UTC: after that the site is kept.', 'wp-checkpoint' );
		return sprintf(
			SiteCheck::FAILED === ( $job->cursor['after_undo'] ?? '' ) ? $failed : $unsure,
			'' === $found ? __( 'the job log says what was found', 'wp-checkpoint' ) : $found,
			gmdate( 'Y-m-d H:i', (int) ( $job->cursor['undone_at'] ?? 0 ) + Undo::WINDOW_SECONDS )
		);
	}

	/**
	 * Whether the work file lists the tables (and evidence) of the question, as its id names them: a file written by
	 * another run (one that outlived its lease) may list others, and then none are shown. The file holds the names
	 * made valid UTF-8 for display, the id their bytes: a name that is not UTF-8 is not listed (the question, its
	 * count and the answer are not affected).
	 *
	 * @param string               $id     The question's id.
	 * @param string               $kind   The question's kind.
	 * @param array<string, mixed> $tables RestoreFiles::INCOMING.
	 * @return bool
	 */
	private static function lists( string $id, string $kind, array $tables ): bool {
		$key = array_search( $kind, IncomingQuestions::QUESTION_KINDS, true );
		if ( ! is_string( $key ) || ! isset( $tables[ self::TABLE_QUESTIONS[ $kind ] ] ) ) {
			return false;
		}
		$evidence = array_filter( (array) ( $tables['evidence'] ?? array() ), 'is_string' );
		return hash_equals( IncomingQuestions::id( $key, array_filter( (array) $tables[ self::TABLE_QUESTIONS[ $kind ] ], 'is_string' ), $evidence, ! empty( $tables['over'] ) ), $id );
	}

	/**
	 * The lines of the question about content directories that are not positively this site's, when its work
	 * file names the groups and targets its id was made from (a file written by another run may name others: then
	 * none are listed). Each target masked, numbered where two read the same (LinkedTargets::lines()).
	 *
	 * @param string   $id    The question's id.
	 * @param string   $work  Work directory.
	 * @param callable $clean Text cleaner.
	 * @return string[]
	 */
	private static function linked( string $id, string $work, callable $clean ): array {
		try {
			$file = ExportPlan::exists( $work, RestoreFiles::LINKED ) ? ExportPlan::read( $work, RestoreFiles::LINKED ) : array();
		} catch ( \RuntimeException $e ) {
			return array();
		}
		$why = array();
		foreach ( (array) ( $file['hex'] ?? array() ) as $group => $entry ) {
			$target = is_array( $entry ) ? self::unhex( $entry['target'] ?? null ) : false;
			$at     = is_array( $entry ) ? self::unhex( $entry['at'] ?? null ) : false;
			if ( false === $target || false === $at || ! is_string( $entry['verdict'] ?? null ) ) {
				return array();
			}
			$why[ (string) $group ] = array(
				'target'  => $target,
				'verdict' => $entry['verdict'],
				'at'      => $at,
			);
		}
		if ( array() === $why || ! hash_equals( LinkedTargets::id( $why ), $id ) ) {
			return array();
		}
		$entries = array();
		foreach ( (array) ( $file['entries'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['group'] ?? null ) && is_string( $entry['target'] ?? null ) && is_string( $entry['relation'] ?? null ) ) {
				$entries[] = array(
					'group'    => $entry['group'],
					'target'   => $entry['target'],
					'relation' => $entry['relation'],
					'verdict'  => is_string( $entry['verdict'] ?? null ) ? $entry['verdict'] : LinkedTargets::OUTSIDE,
					'at'       => is_string( $entry['at'] ?? null ) ? $entry['at'] : '',
				);
			}
		}
		return LinkedTargets::lines( $entries, $clean );
	}

	/**
	 * The first of the backup's paths that belong to no content group (RestoreFiles::UNMAPPED, a JSON line each).
	 *
	 * @param string $work Work directory.
	 * @return string[]
	 */
	private static function unmapped( string $work ): array {
		$out    = array();
		$handle = @fopen( RestoreFiles::path( $work, RestoreFiles::UNMAPPED ), 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a work file; a warning would put its path into the error log.
		if ( false === $handle ) {
			return $out;
		}
		for ( $read = 0; $read < self::MAX_LISTED; $read++ ) {
			$text = fgets( $handle, 65536 );
			if ( false === $text ) {
				break;
			}
			$data = json_decode( $text, true );
			if ( is_array( $data ) && isset( $data['p'] ) && is_string( $data['p'] ) ) {
				$out[] = $data['p'];
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as above.
		return $out;
	}

	/**
	 * What the question about groups the backup lists no file for was asked about (RestoreFiles::EMPTY_GROUPS):
	 * its groups and how many paths of the backup belong to no group; empty when the file is gone or is another
	 * question's.
	 *
	 * @param string $id   The question's id.
	 * @param string $work Work directory.
	 * @return array<string, mixed>
	 */
	private static function empty_groups( string $id, string $work ): array {
		try {
			$file = ExportPlan::exists( $work, RestoreFiles::EMPTY_GROUPS ) ? ExportPlan::read( $work, RestoreFiles::EMPTY_GROUPS ) : array();
		} catch ( \RuntimeException $e ) {
			return array();
		}
		if ( ! is_string( $file['id'] ?? null ) || ! hash_equals( $file['id'], $id ) || ! is_array( $file['groups'] ?? null ) ) {
			return array();
		}
		return array(
			'groups'   => array_values( array_filter( $file['groups'], 'is_string' ) ),
			'unmapped' => (int) ( $file['unmapped'] ?? 0 ),
			'states'   => array_filter( (array) ( $file['states'] ?? array() ), 'is_string' ),
		);
	}

	/**
	 * What the question about paths this site would be missing after the restore was asked about
	 * (RestoreFiles::MISSING_ASKED): how many paths the manifest does not name, and the first of the paths listed in
	 * RestoreFiles::MISSING that are in the groups it counts; empty when the file is gone or is another question's.
	 *
	 * @param string $id   The question's id.
	 * @param string $work Work directory.
	 * @return array{unnamed?: int, listed?: string[]}
	 */
	private static function missing( string $id, string $work ): array {
		try {
			$file = ExportPlan::exists( $work, RestoreFiles::MISSING_ASKED ) ? ExportPlan::read( $work, RestoreFiles::MISSING_ASKED ) : array();
		} catch ( \RuntimeException $e ) {
			return array();
		}
		if ( ! is_string( $file['id'] ?? null ) || ! hash_equals( $file['id'], $id ) || ! is_array( $file['groups'] ?? null ) ) {
			return array();
		}
		$groups = array_flip( array_filter( $file['groups'], 'is_string' ) );
		$listed = array();
		$handle = @fopen( RestoreFiles::path( $work, RestoreFiles::MISSING ), 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a work file; a warning would put its path into the error log.
		if ( false !== $handle ) {
			// The file holds the paths of every group the restore stages; the question counts those of the groups it
			// replaces. At most as many lines as the manifest's lists hold (Manifest::MAX_UNREAD_PATHS each).
			for ( $found = 0; $found < self::MAX_LISTED; ) {
				$text = fgets( $handle, 65536 );
				if ( false === $text ) {
					break;
				}
				$data = json_decode( $text, true );
				if ( is_array( $data ) && is_string( $data['p'] ?? null ) && is_string( $data['g'] ?? null ) && isset( $groups[ $data['g'] ] ) ) {
					$listed[] = $data['p'];
					++$found;
				}
			}
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as above.
		}
		return array(
			'unnamed' => (int) ( $file['unnamed'] ?? 0 ),
			'listed'  => $listed,
		);
	}

	/**
	 * Bytes from hex as the work file holds them, or false when it is not hex.
	 *
	 * @param mixed $hex Hex.
	 * @return string|false
	 */
	private static function unhex( $hex ) {
		return is_string( $hex ) && 1 === preg_match( '/\A(?:[0-9a-f]{2})*\z/', $hex ) ? hex2bin( $hex ) : false;
	}

	/**
	 * The job's work directory, or '' when the job's storage is not the
	 * current storage directory (another directory choice or installation:
	 * never read).
	 *
	 * @param Job         $job         Job.
	 * @param Directories $directories Current storage directories.
	 * @return string
	 */
	public static function work_dir( Job $job, Directories $directories ): string {
		$base = $directories->base();
		if ( '' === $base || ! Paths::same_location( $job->storage_path, $base ) ) {
			return '';
		}
		return Residue::work_dir( $base, $job->id );
	}

	/**
	 * What a question is about, in a line (not yet cleaned).
	 *
	 * @param string               $id       Question id.
	 * @param array<string, mixed> $question Question.
	 * @param array<string, mixed> $findings Review findings.
	 * @param array<string, mixed> $tables   The restore's tables another installation may use (RestoreFiles::INCOMING).
	 * @return string
	 */
	public static function describe( string $id, array $question, array $findings, array $tables = array() ): string {
		$count = (int) ( $question['count'] ?? 0 );
		if ( 'unreadable' === $id ) {
			$listed   = isset( $findings['unreadable']['listed'] ) ? array_slice( array_filter( (array) $findings['unreadable']['listed'], 'is_string' ), 0, self::MAX_LISTED ) : array();
			$changing = isset( $findings['changing'] ) && is_array( $findings['changing'] ) ? array_values( array_filter( $findings['changing'], 'is_string' ) ) : array();
			$database = ! isset( $findings['with_database'] ) || ! empty( $findings['with_database'] );
			if ( array() !== $changing && ! empty( $findings['all_held'] ) ) {
				// No group was listed: said as what the backup would be, not as a list of entries that cannot be read.
				return ReviewStep::changing_text( $changing, ! empty( $findings['changed_whole'] ), true, $database ) . ( $database ? ' Continue with a backup of the database alone (it is then marked incomplete and says why), or stop?' : ' Continue anyway (the backup is then marked incomplete and says why), or stop?' );
			}
			if ( array() !== $changing ) {
				// A group held out is among the entries not read (its prefix, once): said as what it is, not as a
				// directory that cannot be read.
				$held   = array_map( array( ScanRoots::class, 'prefix' ), $changing );
				$listed = array_values( array_diff( $listed, $held ) );
				$count  = max( 0, $count - count( $changing ) );
				$cause  = ReviewStep::changing_text( $changing, ! empty( $findings['changed_whole'] ) );
				if ( 0 === $count ) {
					return $cause . ' Continue without ' . ( 1 === count( $changing ) ? 'it' : 'them' ) . ' (the backup is then marked incomplete and says why), or stop?';
				}
				return $cause . ' ' . sprintf( 'Besides, %d other files or directories cannot be read and would not be in the backup (a directory with all it holds)%s. Continue without all of them (the backup is then marked incomplete and names them), or stop?', $count, array() === $listed ? '' : ': for example ' . implode( ', ', $listed ) );
			}
			return sprintf( '%d files or directories cannot be read and would not be in the backup (a directory with all it holds)%s. Continue without them (the backup is then marked incomplete and names them), or stop?', $count, array() === $listed ? '' : ': for example ' . implode( ', ', $listed ) );
		}
		if ( ReviewStep::GROUP_PATHS === $id ) {
			$listed = isset( $findings['group_paths']['listed'] ) ? array_slice( array_filter( (array) $findings['group_paths']['listed'], 'is_string' ), 0, self::MAX_LISTED ) : array();
			return ReviewStep::group_paths_text(
				array(
					'count'  => $count,
					'listed' => array_values( $listed ),
				)
			) . ' Continue without, or stop?';
		}
		if ( 1 === preg_match( '/\Alarge_dir_(\d+)\z/', $id, $m ) && isset( $findings['heavy'][ (int) $m[1] ]['p'], $findings['heavy'][ (int) $m[1] ]['bytes'] ) && is_scalar( $findings['heavy'][ (int) $m[1] ]['p'] ) ) {
			$dir = $findings['heavy'][ (int) $m[1] ];
			return sprintf( 'Directory %s holds %d MB (development files, not usually needed to restore the site). Include it, or leave it out?', (string) $dir['p'], (int) ( (int) $dir['bytes'] / 1048576 ) );
		}
		if ( 'large_dirs_more' === $id ) {
			return sprintf( '%d more large directories (listed in the job log). Include them, or leave them out?', $count );
		}
		if ( 1 === preg_match( '/\Aoversize_(\d+)\z/', $id, $m ) && isset( $findings['oversize'][ (int) $m[1] ]['table'], $findings['oversize'][ (int) $m[1] ]['limit'] ) && is_scalar( $findings['oversize'][ (int) $m[1] ]['table'] ) && array_key_exists( 'count', $findings['oversize'][ (int) $m[1] ] ) ) {
			$table = $findings['oversize'][ (int) $m[1] ];
			$rows  = null === $table['count'] ? 'may have rows' : sprintf( 'has %d rows', (int) $table['count'] );
			return sprintf( 'Table %s %s larger than the single-row limit of %d bytes. Leave those rows out, or stop?', (string) $table['table'], $rows, (int) $table['limit'] );
		}
		if ( RestoreFilesPreflightStep::FREE_QUESTION === $id || 0 === strpos( $id, RestoreFilesPreflightStep::FREE_QUESTION . '_' ) ) {
			return sprintf( 'This server does not say how much disk space is free, so whether the restore\'s staged files (%d MB with a margin) fit cannot be confirmed. Continue anyway, or stop?', (int) ceil( (int) ( $question['bytes'] ?? 0 ) / 1048576 ) );
		}
		$kind = (string) ( $question['kind'] ?? '' );
		if ( RestoreFilesPreflightStep::UNMAPPED_KIND === $kind ) {
			return sprintf(
				/* translators: %d: number of paths */
				_n(
					'%d path of the backup belongs to none of this site\'s content directories (plugins, themes, uploads, must-use plugins, or the rest of the content directory), so the restore has no place for it; it is listed below. This happens when the site the backup was made on kept a directory under another name or in another place. Skip: restore everything else and leave this file out. Stop: end the restore; nothing of the site was changed.',
					'%d paths of the backup belong to none of this site\'s content directories (plugins, themes, uploads, must-use plugins, or the rest of the content directory), so the restore has no place for them; the first are listed below, all of them in the job\'s work files. This happens when the site the backup was made on kept a directory under another name or in another place. Skip: restore everything else and leave these files out. Stop: end the restore; nothing of the site was changed.',
					$count,
					'wp-checkpoint'
				),
				$count
			);
		}
		if ( RestoreFilesPreflightStep::MISSING_KIND === $kind ) {
			// Said by what can be told of each, in MissingPaths's words (RestoreSummary says the restore's end the same
			// way): the ones the backup names, which this site had when the restore looked or which could not be shown to
			// be gone; the ones it counts without a name that can be found on this site, of which whether this site had
			// them cannot be told. Each sentence takes the plural of its own count.
			$unnamed = max( 0, min( $count, (int) ( $tables['unnamed'] ?? 0 ) ) );
			$named   = $count - $unnamed;
			$lines   = array();
			if ( $named > 0 ) {
				$lines[] = sprintf(
					/* translators: 1: number of files and directories, 2: what can be told of them (MissingPaths) */
					_n(
						'%1$d file or directory would be missing after the restore (%2$s): the backup does not hold it, and the restore replaces the content directory it is in.',
						'%1$d files and directories would be missing after the restore (%2$s): the backup does not hold them, and the restore replaces the content directories they are in.',
						$named,
						'wp-checkpoint'
					),
					$named,
					MissingPaths::named( $named )
				);
			}
			if ( $unnamed > 0 ) {
				$lines[] = $named > 0
					? sprintf(
						/* translators: %d: number of files and directories */
						_n(
							'%d more may be missing too: the backup counts it without a name it can be found by on this site, so whether this site has it cannot be told; it is counted as missing.',
							'%d more may be missing too: the backup counts them without names they can be found by on this site, so whether this site has them cannot be told; they are counted as missing.',
							$unnamed,
							'wp-checkpoint'
						),
						$unnamed
					)
					: sprintf(
						/* translators: %d: number of files and directories */
						_n(
							'%d file or directory may be missing after the restore: the backup counts it without a name it can be found by on this site, so whether this site has it cannot be told; it is counted as missing. The restore replaces the content directory it would be in.',
							'%d files and directories may be missing after the restore: the backup counts them without names they can be found by on this site, so whether this site has them cannot be told; they are counted as missing. The restore replaces the content directories they would be in.',
							$unnamed,
							'wp-checkpoint'
						),
						$unnamed
					);
			}
			$lines[] = sprintf(
				/* translators: %s: the kinds of entry a backup does not hold */
				_n(
					'When the backup was made it could not be read, it was left out, or it is of a kind a backup does not hold (%s). Continue: restore the backup; the directory it is in is moved aside with it, and comes back only if the restore is undone. Stop: end the restore; nothing of the site was changed.',
					'When the backup was made they could not be read, they were left out, or they are of a kind a backup does not hold (%s). Continue: restore the backup; the directories they are in are moved aside with them, and come back only if the restore is undone. Stop: end the restore; nothing of the site was changed.',
					$count,
					'wp-checkpoint'
				),
				NotHeldKinds::text()
			);
			$text = implode( ' ', $lines );
			if ( array() !== (array) ( $tables['listed'] ?? array() ) ) {
				// Said only over a list (none when the work file is gone, another question's, or in another storage directory).
				$text .= ' ' . sprintf(
					/* translators: %d: number of files and directories */
					_n(
						'The %d the backup names is listed below.',
						'Of the %d the backup names, the first are listed below; all of them are in the job\'s work files.',
						$named,
						'wp-checkpoint'
					),
					$named
				);
			}
			return $text;
		}
		if ( RestoreFilesPreflightStep::EMPTY_KIND === $kind ) {
			$lost = (int) ( $tables['unmapped'] ?? 0 );
			$text = sprintf(
				/* translators: %d: number of content directories */
				_n(
					'The backup says it holds %d content directory (listed below) for which it lists no file, while this site\'s directory holds files. Keep: leave this site\'s directory as it is; it is not restored. Replace: put an empty directory in its place; what is there now is moved aside, and comes back only if the restore is undone.',
					'The backup says it holds %d content directories (listed below) for which it lists no file, while this site\'s directories hold files. Keep: leave this site\'s directories as they are; they are not restored. Replace: put empty directories in their place; what is there now is moved aside, and comes back only if the restore is undone.',
					$count,
					'wp-checkpoint'
				),
				$count
			);
			// What the backup knows of them, where it says (a backup that counts each directory's files): none of
			// these was read and found empty, which is not asked about.
			$states = array_count_values( array_map( 'strval', (array) ( $tables['states'] ?? array() ) ) );
			if ( ( $states['absent'] ?? 0 ) > 0 ) {
				$text .= ' ' . sprintf(
					/* translators: %d: number of content directories */
					_n(
						'The site the backup was made on did not have %d of them: the backup holds nothing of it because nothing was there.',
						'The site the backup was made on did not have %d of them: the backup holds nothing of them because nothing was there.',
						(int) $states['absent'],
						'wp-checkpoint'
					),
					(int) $states['absent']
				);
			}
			if ( ( $states['unread'] ?? 0 ) > 0 ) {
				$text .= ' ' . sprintf(
					/* translators: %d: number of content directories */
					_n(
						'Of %d of them the backup holds no file and does not say what the directory held when it was made (it could not be read, its files were left out, or it was backed up as part of another directory): replacing it does not bring that back.',
						'Of %d of them the backup holds no file and does not say what the directories held when it was made (they could not be read, their files were left out, or they were backed up as part of another directory): replacing them does not bring that back.',
						(int) $states['unread'],
						'wp-checkpoint'
					),
					(int) $states['unread']
				);
			}
			$left_out = (int) ( $states['not-archived'] ?? 0 );
			if ( $left_out > 0 ) {
				$text .= ' ' . sprintf(
					/* translators: %d: number of content directories */
					_n(
						'Of %d of them the backup holds no file although the directory was read and was not empty when the backup was made: its files were left out of the backup (by an exclusion, or when the backup was reviewed), could not be read, or it held only directories. Replacing it does not bring back what it held.',
						'Of %d of them the backup holds no file although the directories were read and were not empty when the backup was made: their files were left out of the backup (by an exclusion, or when the backup was reviewed), could not be read, or they held only directories. Replacing them does not bring back what they held.',
						$left_out,
						'wp-checkpoint'
					),
					$left_out
				);
			}
			// A state this version does not know (a backup made by a later one): it is not known to say "empty".
			$unknown = array_sum( array_diff_key( $states, array_flip( \WPCheckpoint\Archive\Manifest::GROUP_STATES ) ) );
			if ( $unknown > 0 ) {
				$text .= ' ' . sprintf(
					/* translators: %d: number of content directories */
					_n(
						'Of %d of them the backup says something this version of WP Checkpoint does not understand (it was made by a later version): whether the directory was empty when the backup was made is not known here.',
						'Of %d of them the backup says something this version of WP Checkpoint does not understand (it was made by a later version): whether the directories were empty when the backup was made is not known here.',
						$unknown,
						'wp-checkpoint'
					),
					$unknown
				);
			}
			if ( $lost > 0 ) {
				$text .= ' ' . sprintf(
					/* translators: %d: number of paths */
					_n(
						'%d path of the backup belongs to no content directory of this site (the other question is about it): it may be a file of these very directories, kept under another name on the site the backup was made on.',
						'%d paths of the backup belong to no content directory of this site (the other question is about them): they may be the files of these very directories, kept under another name on the site the backup was made on.',
						$lost,
						'wp-checkpoint'
					),
					$lost
				);
			}
			return $text;
		}
		if ( 'tables_of_either_installation' === $kind ) {
			return sprintf(
				/* translators: %d: number of tables */
				_n(
					'%d table of the backup has the name of a table that may belong to this site or to another WordPress installation in the same database (listed below, all of them in the job log): its name fits both. Restore it: if it is the other installation\'s, its data is replaced by the backup\'s. Or leave it out: if it is this site\'s, it keeps its current data and is not restored.',
					'%d tables of the backup have the names of tables that may belong to this site or to another WordPress installation in the same database (listed below, all of them in the job log): their names fit both. Restore them: if they are the other installation\'s, their data is replaced by the backup\'s. Or leave them out: if they are this site\'s, they keep their current data and are not restored.',
					$count,
					'wp-checkpoint'
				),
				$count
			);
		}
		if ( 'tables_shared_with_another_installation' === $kind ) {
			$evidence = array_slice( array_filter( (array) ( $tables['evidence'] ?? array() ), 'is_string' ), 0, self::MAX_LISTED );
			$found    = '';
			if ( array() !== $evidence ) {
				/* translators: %s: table prefixes, comma-separated */
				$found .= ' ' . sprintf( __( 'This site\'s user table holds the roles of users of another installation, with the table prefix %s.', 'wp-checkpoint' ), implode( ', ', $evidence ) );
			}
			if ( ! empty( $tables['over'] ) ) {
				$found .= ' ' . __( 'This site\'s user table holds the roles of more other installations than could be told apart, so the restore counts it as shared.', 'wp-checkpoint' );
			}
			return sprintf(
				/* translators: %d: number of tables */
				_n(
					'%d table of the backup is used by this site and by another WordPress installation in the same database (listed below, all of them in the job log), for example a users table both share. Restore it: the other installation\'s data in it is replaced by the backup\'s too. Or leave it out: it keeps its current data, for this site as well.',
					'%d tables of the backup are used by this site and by another WordPress installation in the same database (listed below, all of them in the job log), for example a users table both share. Restore them: the other installation\'s data in them is replaced by the backup\'s too. Or leave them out: they keep their current data, for this site as well.',
					$count,
					'wp-checkpoint'
				),
				$count
			) . $found;
		}
		if ( LinkedTargets::KIND === $kind ) {
			return sprintf(
				/* translators: %d: number of content directories */
				_n(
					'%d content directory of this site is not positively this site\'s own (listed below, with why): it is outside this site\'s directories, or inside another WordPress installation, or whether it is this site\'s could not be told. The restore replaces a directory where it is, so it would replace the files there, which may be another installation\'s (a staging site whose uploads are the production site\'s, through a link or its settings, for example). Swap it as usual, or leave it out of the restore: it then stays as it is, and the job log says it was not restored. If it is this site\'s own (a deployment\'s shared directory, for example), swap it.',
					'%d content directories of this site are not positively this site\'s own (listed below, with why): each is outside this site\'s directories, or inside another WordPress installation, or whether it is this site\'s could not be told. The restore replaces a directory where it is, so it would replace the files there, which may be another installation\'s (a staging site whose uploads are the production site\'s, through a link or its settings, for example). Swap them as usual, or leave them out of the restore: they then stay as they are, and the job log says they were not restored. If they are this site\'s own (a deployment\'s shared directories, for example), swap them.',
					$count,
					'wp-checkpoint'
				),
				$count
			);
		}
		if ( 'oversize_more' === $id ) {
			return sprintf( '%d more tables have rows larger than the single-row limit (listed in the job log). Leave those rows out, or stop?', $count );
		}
		return sprintf( 'A decision is needed (%s).', (string) ( $question['kind'] ?? $id ) );
	}
}
