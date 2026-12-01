<?php
/**
 * The idempotency options of Miguel's creates and status changes (one or two rows per order) are removed once
 * they are older than the retention limit, by a scheduled clean-up (GitHub issue 67).
 *
 * @package Miguel\Tests
 */
class Test_Miguel_Idempotency_Cleanup extends Miguel_Test_Case {

	public function test_old_idempotency_options_are_removed() {
		$old   = time() - Miguel_Idempotency_Cleanup::RETENTION - DAY_IN_SECONDS;
		$young = time() - HOUR_IN_SECONDS;
		$rows  = array();
		foreach ( array( 'old' => $old, 'young' => $young ) as $age => $at ) {
			$hash = hash( 'sha256', $age . wp_generate_uuid4() );
			$rows[ $age ] = array(
				'miguel_order_idem_result_' . $hash        => array(
					'order_id'     => 1,
					'payload_hash' => 'x',
					'created_at'   => gmdate( 'c', $at ),
				),
				'miguel_order_idem_lock_' . $hash          => (string) $at,
				'miguel_order_idem_order_' . $hash         => array(
					'order_id'   => 1,
					'created_at' => $at,
				),
				'miguel_order_status_idem_result_' . $hash => array(
					'order_id'     => 1,
					'payload_hash' => 'x',
					'status'       => 'completed',
					'paid'         => true,
					'updated_at'   => gmdate( 'c', $at ),
				),
				'miguel_order_status_idem_lock_' . $hash   => (string) $at,
			);
			foreach ( $rows[ $age ] as $name => $value ) {
				add_option( $name, $value, '', 'no' );
			}
		}
		add_option( 'miguel_order_idem_result_undated', array( 'order_id' => 1 ), '', 'no' );
		add_option( 'miguel_unrelated_option', (string) $old, '', 'no' );

		Miguel_Idempotency_Cleanup::run();

		foreach ( array_keys( $rows['old'] ) as $name ) {
			$this->assertFalse( get_option( $name, false ), $name . ' is removed' );
		}
		foreach ( $rows['young'] as $name => $value ) {
			$this->assertSame( $value, get_option( $name, false ), $name . ' is kept' );
		}
		$this->assertNotFalse( get_option( 'miguel_order_idem_result_undated', false ), 'an option it cannot date is kept' );
		$this->assertNotFalse( get_option( 'miguel_unrelated_option', false ) );
	}

	public function test_the_clean_up_is_scheduled_daily() {
		wp_clear_scheduled_hook( Miguel_Idempotency_Cleanup::HOOK );

		Miguel_Idempotency_Cleanup::schedule();

		$this->assertSame( 'daily', wp_get_schedule( Miguel_Idempotency_Cleanup::HOOK ) );

		Miguel_Idempotency_Cleanup::deactivate();
		$this->assertFalse( wp_get_schedule( Miguel_Idempotency_Cleanup::HOOK ) );
	}
}
