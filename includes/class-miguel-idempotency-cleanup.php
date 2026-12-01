<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Removes the idempotency options of Miguel's order creates and status changes once they are older than
 * RETENTION. Each create and status change leaves one or two of them, and nothing else ever removes them.
 *
 * Miguel repeats a create or a status change within a day of the first try, so a month keeps every key it can
 * still send.
 *
 * @package Miguel
 */
class Miguel_Idempotency_Cleanup {

	/**
	 * WP-Cron hook of the daily clean-up.
	 */
	const HOOK = 'miguel_idempotency_cleanup';

	/**
	 * WP-Cron hook of the follow-up of a run that ran out of time. Its own hook, so a pending follow-up never hides
	 * the daily event from schedule().
	 */
	const CONTINUE_HOOK = 'miguel_idempotency_cleanup_continue';

	/**
	 * Age from which an idempotency option is removed.
	 */
	const RETENTION = 30 * DAY_IN_SECONDS;

	/**
	 * Option name prefixes cleaned, each followed by the sha256 of an idempotency key.
	 */
	const PREFIXES = array(
		'miguel_order_idem_result_',
		'miguel_order_idem_lock_',
		'miguel_order_idem_order_',
		'miguel_order_status_idem_result_',
		'miguel_order_status_idem_lock_',
	);

	/**
	 * Rows read at a time.
	 */
	const BATCH = 500;

	/**
	 * Seconds a run may take before it leaves the rest to a follow-up a minute later.
	 */
	const TIME_BUDGET = 20;

	/**
	 * Keep the daily clean-up scheduled.
	 */
	public static function schedule() {
		try {
			if ( false === wp_get_schedule( self::HOOK ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
			}
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * Remove the scheduled clean-up when the plugin is deactivated.
	 */
	public static function deactivate() {
		try {
			wp_clear_scheduled_hook( self::HOOK );
			wp_clear_scheduled_hook( self::CONTINUE_HOOK );
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * Remove the idempotency options older than RETENTION. An option whose age cannot be read is kept.
	 */
	public static function run() {
		global $wpdb;

		$started  = microtime( true );
		$cutoff   = time() - self::RETENTION;
		$after_id = 0;
		$likes    = array();
		foreach ( self::PREFIXES as $prefix ) {
			$likes[] = $wpdb->esc_like( $prefix ) . '%';
		}

		while ( true ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT option_id, option_name, option_value FROM `$wpdb->options` WHERE option_id > %d AND ( " . implode( ' OR ', array_fill( 0, count( $likes ), 'option_name LIKE %s' ) ) . ' ) ORDER BY option_id LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( $after_id ), $likes, array( self::BATCH ) )
				)
			);
			if ( empty( $rows ) ) {
				return;
			}

			$old = array();
			foreach ( $rows as $row ) {
				$after_id = (int) $row->option_id;
				$at       = self::stored_at( maybe_unserialize( $row->option_value ) );
				if ( null !== $at && $at < $cutoff ) {
					$old[] = $row->option_name;
				}
			}

			if ( ! empty( $old ) ) {
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"DELETE FROM `$wpdb->options` WHERE option_name IN (" . implode( ', ', array_fill( 0, count( $old ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$old
					)
				);
				foreach ( $old as $name ) {
					wp_cache_delete( $name, 'options' );
				}
			}

			if ( count( $rows ) < self::BATCH ) {
				return;
			}
			if ( microtime( true ) - $started > self::TIME_BUDGET ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CONTINUE_HOOK );
				return;
			}
		}
	}

	/**
	 * When an idempotency option was written: a lock holds the Unix time, a result its `created_at` or
	 * `updated_at`, a key-to-order record its `created_at`.
	 *
	 * @param mixed $value The option's value.
	 * @return int|null Unix time, or null when it cannot be read.
	 */
	private static function stored_at( $value ) {
		if ( is_scalar( $value ) && ctype_digit( (string) $value ) ) {
			return (int) $value;
		}
		if ( ! is_array( $value ) ) {
			return null;
		}

		foreach ( array( 'created_at', 'updated_at' ) as $key ) {
			if ( ! isset( $value[ $key ] ) ) {
				continue;
			}
			if ( is_int( $value[ $key ] ) ) {
				return $value[ $key ];
			}
			$at = strtotime( (string) $value[ $key ] );
			if ( false !== $at ) {
				return $at;
			}
		}

		return null;
	}
}
