<?php
/**
 * Read-change-write on an option without losing a concurrent write.
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Compare-and-swap for an option that several requests change at once.
 *
 * Reading, changing and writing back with get_option() and update_option()
 * lets the later of two requests erase what the earlier one wrote: two
 * visitors submitting together, or a visitor and a queue run that read the
 * option minutes ago. Here the write only lands if the row still holds what
 * was read, and one that lost the race reads again.
 *
 * Used by the dashboard's counters (Send4_Stats) and the activity log
 * (Send4_Logger), the two options every delivery writes to.
 */
class Send4_Option_Swap {

	/**
	 * How many times a write that lost the race is tried again.
	 */
	const ATTEMPTS = 10;

	/**
	 * Change an option's value.
	 *
	 * @param string   $name   Option name. Never autoloaded.
	 * @param callable $change Takes the stored value (unserialized; null when
	 *                         there is no row) and returns the new one.
	 * @return bool False when every attempt lost the race.
	 */
	public static function update( $name, callable $change ): bool {
		for ( $try = 0; $try < self::ATTEMPTS; $try++ ) {
			$stored = self::read_raw( $name );
			$value  = call_user_func( $change, null === $stored ? null : maybe_unserialize( $stored ) );

			if ( self::swap( $name, $stored, $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The option's serialized value as the database holds it now, or null
	 * when there is no such row.
	 *
	 * Straight from the table: the object cache may hold an older copy, and
	 * the swap has to compare against exactly what is stored.
	 *
	 * @param string $name Option name.
	 * @return string|null
	 */
	private static function read_raw( $name ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Write a new value, only if the option still holds what was read.
	 *
	 * @param string      $name     Option name.
	 * @param string|null $expected The serialized value read, null for no row.
	 * @param mixed       $value    The value to write.
	 * @return bool False when another request wrote in between.
	 */
	private static function swap( $name, $expected, $value ): bool {
		global $wpdb;

		if ( null === $expected ) {
			// add_option() is an INSERT ... ON DUPLICATE KEY UPDATE, which
			// would overwrite a row a concurrent request just added. INSERT
			// IGNORE loses to it instead, and the retry builds on top.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$written = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
					$name,
					maybe_serialize( $value ),
					self::autoload_off()
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$written = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					maybe_serialize( $value ),
					$name,
					$expected
				)
			);
		}

		if ( 1 !== (int) $written ) {
			// The same value written again matches no row as changed, and is
			// not a lost race: what is stored is already what was wanted.
			return null !== $expected && maybe_serialize( $value ) === $expected;
		}

		// What get_option() would otherwise answer from, until the next request.
		wp_cache_delete( $name, 'options' );

		$notoptions = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
			unset( $notoptions[ $name ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}

		return true;
	}

	/**
	 * The autoload value WordPress stores for an option that is not autoloaded.
	 *
	 * @return string
	 */
	private static function autoload_off(): string {
		return function_exists( 'wp_determine_option_autoload_value' ) ? 'off' : 'no';
	}
}
