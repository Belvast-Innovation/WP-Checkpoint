<?php
/**
 * The kinds of entry a backup does not hold, in words.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Files;

defined( 'ABSPATH' ) || exit;

/**
 * What a backup's files.not_held counts, said one way wherever it is said: what the file scan lists there (FileScanner:
 * a symbolic link, a directory junction on Windows, a FIFO, a socket, a device, and, where whether a directory is a
 * link cannot be told, a directory that resolves to another place than where it is listed). The restore's question
 * and its summary, the backup's completeness and the restore's log and refusal all name them with this. Written twice,
 * the translatable literal (which the translation tools read) and the English one for the job log and the texts that
 * are not translated; NotHeldKindsTest holds the two equal.
 */
final class NotHeldKinds {

	/**
	 * The kinds, in English (the job log, the refusal of an unattended restore).
	 */
	const ENGLISH = 'links and directory junctions, FIFOs, sockets, device files, and directories that resolve to another place than where they are listed';

	/**
	 * The kinds, translated: to go in parentheses after "of a kind a backup does not hold", in the singular and the
	 * plural alike.
	 *
	 * @return string
	 */
	public static function text(): string {
		return __( 'links and directory junctions, FIFOs, sockets, device files, and directories that resolve to another place than where they are listed', 'wp-checkpoint' );
	}
}
