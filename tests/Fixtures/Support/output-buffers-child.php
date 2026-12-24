<?php
/**
 * OutputBuffersTest, in a process of its own: a buffer that cannot be removed stays until the process ends, which
 * a test in PHPUnit's process could not undo.
 *
 * Usage: php output-buffers-child.php <removable buffers> <stuck: 0|1> <removable buffers above> <down to>
 * Prints, on standard error: "<result> <level before> <level after>".
 *
 * @package WPCheckpoint
 */

'cli' === PHP_SAPI || exit;

require dirname( __DIR__, 3 ) . '/src/Support/OutputBuffers.php';

set_time_limit( 5 ); // A loop that never ends is ended here, with a fatal error and another exit status.

$base = ob_get_level();
for ( $i = 0; $i < (int) $argv[1]; $i++ ) {
	ob_start();
}
if ( '1' === $argv[2] ) {
	ob_start( null, 0, 0 ); // Not cleanable, not flushable, not removable.
}
for ( $i = 0; $i < (int) $argv[3]; $i++ ) {
	ob_start();
}
echo 'held in a buffer';
$before = ob_get_level() - $base;
$result = \WPCheckpoint\Support\OutputBuffers::drop( $base + (int) $argv[4] );
fwrite( STDERR, ( $result ? 'true' : 'false' ) . ' ' . $before . ' ' . ( ob_get_level() - $base ) );
exit( 0 );
