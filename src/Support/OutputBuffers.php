<?php
/**
 * Ending the output buffers before a response is streamed.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Support;

/**
 * A buffer may be one that cannot be removed (started without PHP_OUTPUT_HANDLER_REMOVABLE, by another plugin or
 * the host): ob_end_clean() then fails and the level stays, so "while a buffer is there, end it" never ends. Here
 * each buffer is tried once, and the first that stays ends the attempt.
 */
final class OutputBuffers {

	/**
	 * End the buffers above a level, discarding what they hold.
	 *
	 * @param int $down_to The level to get to (0: none left).
	 * @return bool Whether the level was reached; false when a buffer could not be removed (it and those below stay).
	 */
	public static function drop( int $down_to = 0 ): bool {
		for ( $level = ob_get_level(); $level > $down_to; $level = ob_get_level() ) {
			$ended = @ob_end_clean(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a buffer that cannot be removed gives a notice; the result is what is acted on.
			if ( ! $ended || ob_get_level() >= $level ) {
				return false;
			}
		}
		return true;
	}
}
