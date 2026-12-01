<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * A lock held as a row of the options table, holding the Unix time it was taken.
 *
 * `add_option()` cannot take one: it checks whether the option exists, then upserts it, so two requests that both
 * saw no lock both "add" it and both go on.
 *
 * @package Miguel
 */
class Miguel_Option_Lock {

	/**
	 * Take the lock: true only when this call inserted the row.
	 *
	 * @param string $option Lock option name.
	 * @return bool
	 */
	public static function acquire( $option ) {
		global $wpdb;

		$inserted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT IGNORE INTO `$wpdb->options` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')",
				$option,
				(string) time()
			)
		);
		self::forget( $option );

		return 1 === $inserted;
	}

	/**
	 * Whether the lock is held now, read from the table.
	 *
	 * @param string $option Lock option name.
	 * @return bool
	 */
	public static function is_held( $option ) {
		self::forget( $option );

		return false !== get_option( $option, false );
	}

	/**
	 * The lock's stored value when it is at least `$max_age` seconds old, i.e. left by a request that died; else null.
	 *
	 * @param string $option  Lock option name.
	 * @param int    $max_age Age in seconds from which the lock is stale.
	 * @return string|null
	 */
	public static function stale_value( $option, $max_age ) {
		$value = get_option( $option, false );
		if ( false === $value ) {
			return null;
		}

		return time() - (int) $value >= $max_age ? (string) $value : null;
	}

	/**
	 * Deletes a stale lock only if it still holds the value read, so of two requests taking over the same dead
	 * request's lock, the slower one cannot delete the lock the faster one has just taken.
	 *
	 * @param string $option Lock option name.
	 * @param string $value  The stale lock's value.
	 * @return bool Whether the stale lock was deleted.
	 */
	public static function release_if( $option, $value ) {
		global $wpdb;

		$deleted = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->options,
			array(
				'option_name'  => $option,
				'option_value' => $value,
			)
		);
		self::forget( $option );

		return 1 === $deleted;
	}

	/**
	 * Drop what this request's option caches say about the lock, so the next read goes to the table.
	 *
	 * @param string $option Lock option name.
	 */
	private static function forget( $option ) {
		wp_cache_delete( $option, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
			unset( $notoptions[ $option ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}
}
