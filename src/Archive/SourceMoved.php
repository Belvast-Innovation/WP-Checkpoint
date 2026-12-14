<?php
/**
 * A source file that is not the file it was when its entry was decided on.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Archive;

/**
 * Thrown by the packer when the file at an entry's source path is another file (another device or inode) than the
 * one the entry was begun with, or than the one the caller checked: a directory on the way to it was replaced (by a
 * link, say) between the check and the open. Distinct from SourceChanged (the same file, with other bytes) and
 * SourceGone (no file): nothing of the other file is read.
 */
final class SourceMoved extends \RuntimeException {
}
