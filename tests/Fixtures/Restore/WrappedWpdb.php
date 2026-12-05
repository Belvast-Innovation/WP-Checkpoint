<?php

namespace WPCheckpoint\Tests\Fixtures\Restore;

/**
 * $wpdb as a harmless database drop-in (wp-content/db.php) leaves it: an instance of a class that extends wpdb and
 * looks at every query before it hands it on, over the same connection. No file is put anywhere: put() makes the
 * instance from the $wpdb there is (its connection and every other property taken over, no new connection) and puts
 * it in its place; take_away() puts the original back.
 */
final class WrappedWpdb extends \wpdb {

	/**
	 * Every statement that went through query(), in order.
	 *
	 * @var string[]
	 */
	public $wrapped_queries = array();

	/**
	 * The $wpdb this one stands in for.
	 *
	 * @var \wpdb|null
	 */
	private static $original = null;

	/**
	 * As a drop-in's class does: look, then the parent's.
	 *
	 * @param string $query Statement.
	 * @return int|bool
	 */
	public function query( $query ) {
		$this->wrapped_queries[] = (string) $query;
		return parent::query( $query );
	}

	/**
	 * Put a wrapped instance in the place of $wpdb.
	 *
	 * @return self
	 */
	public static function put(): self {
		if ( null !== self::$original ) {
			throw new \LogicException( 'A wrapped $wpdb is in place already.' );
		}
		$original = $GLOBALS['wpdb'];
		$wrapped  = ( new \ReflectionClass( self::class ) )->newInstanceWithoutConstructor();
		$copy     = \Closure::bind(
			static function ( \wpdb $from, \wpdb $to ): void {
				foreach ( get_object_vars( $from ) as $name => $value ) {
					$to->$name = $value;
				}
				// The last statement's result stays the original's alone: two objects would each free it.
				$to->result = null;
			},
			null,
			\wpdb::class
		);
		$copy( $original, $wrapped );
		$wrapped->wrapped_queries = array();
		self::$original           = $original;
		$GLOBALS['wpdb']          = $wrapped; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- what a database drop-in does.
		return $wrapped;
	}

	/**
	 * Put the original $wpdb back (nothing when none is wrapped).
	 *
	 * @return void
	 */
	public static function take_away(): void {
		if ( null !== self::$original ) {
			$GLOBALS['wpdb'] = self::$original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- back as it was.
			self::$original  = null;
		}
	}
}
