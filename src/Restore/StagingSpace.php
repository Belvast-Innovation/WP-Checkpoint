<?php
/**
 * How much free space a restore's staging needs on each file system.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * Pure PHP. The staged copy is written next to the live directories and
 * swapped in by rename, so each file system must hold the bytes staged on
 * it (the backup's files for the groups staged there, and the copy of this
 * plugin for the plugins' file system) and a block for each file and
 * directory of the backup staged there, plus a margin for what those leave
 * out: block rounding, other writers. Free inodes are not read: no PHP
 * function tells them.
 *
 * Bytes are floats: a site's files add up past PHP_INT_MAX on 32-bit PHP
 * (2 GiB), and a float is exact far beyond any disk (2^53 bytes).
 */
final class StagingSpace {

	/**
	 * The margin: this share of the staged bytes, in percent ...
	 */
	const MARGIN_PERCENT = 5;

	/**
	 * ... and at least this much (100 MiB).
	 */
	const MARGIN_MIN_BYTES = 104857600;

	/**
	 * What a file or a directory takes whatever its size: counted as one block of this many bytes. A backup of
	 * empty files under long paths stages megabytes of directories for a count of zero bytes; the margin is a share
	 * of the bytes and does not grow with them.
	 */
	const ENTRY_BYTES = 4096;

	/**
	 * The entries staging a file adds: the file, and each directory of its path that the path listed before it is
	 * not in. Paths are relative with "/" between their segments; '' for no path before. Listed in order (as a
	 * backup's index is) each directory is counted once; out of order one is counted again, never left out.
	 *
	 * @param string $before The path listed before this one, or ''.
	 * @param string $path   The file's path.
	 * @return int
	 */
	public static function entries( string $before, string $path ): int {
		$was  = '' === $before ? array() : explode( '/', $before );
		$is   = explode( '/', $path );
		$dirs = count( $is ) - 1;
		$most = min( $dirs, count( $was ) - 1 );
		$same = 0;
		while ( $same < $most && $was[ $same ] === $is[ $same ] ) {
			++$same;
		}
		return 1 + $dirs - $same;
	}

	/**
	 * The free bytes a file system needs for $bytes staged on it.
	 *
	 * @param float $bytes Bytes staged on it.
	 * @return float
	 */
	public static function required( float $bytes ): float {
		return $bytes + max( ceil( $bytes * self::MARGIN_PERCENT / 100 ), (float) self::MARGIN_MIN_BYTES );
	}

	/**
	 * The file systems that are short: for each, what it needs and what it has.
	 *
	 * @param array<string, float>      $staged Bytes staged, by file system.
	 * @param array<string, float|null> $free   Free bytes, by file system (null: unknown).
	 * @return array{short: array<string, array{need: float, free: float}>, unknown: array<string, float>} Unknown: what each would need.
	 */
	public static function check( array $staged, array $free ): array {
		$out = array(
			'short'   => array(),
			'unknown' => array(),
		);
		foreach ( $staged as $fs => $bytes ) {
			$need = self::required( $bytes );
			$have = $free[ $fs ] ?? null;
			if ( null === $have ) {
				$out['unknown'][ $fs ] = $need;
			} elseif ( $have < $need ) {
				$out['short'][ $fs ] = array(
					'need' => $need,
					'free' => $have,
				);
			}
		}
		return $out;
	}
}
