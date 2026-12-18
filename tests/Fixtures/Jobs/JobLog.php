<?php

namespace WPCheckpoint\Tests\Fixtures\Jobs;

use WPCheckpoint\Jobs\Job;

/**
 * A job's log as written (tests only): where a message says "the job log says what", the test reads it here.
 */
final class JobLog {

	/**
	 * The text of the job's log in its storage directory ('' when there is none).
	 *
	 * @param Job $job Job, as read.
	 * @return string
	 */
	public static function of( Job $job ): string {
		$path = $job->storage_path . '/' . ( '' !== $job->log_path ? $job->log_path : 'logs/job-' . $job->id . '.log' );
		clearstatcache( true, $path );
		return is_file( $path ) ? (string) file_get_contents( $path ) : '';
	}
}
