<?php
/**
 * A status change that died (a PHP fatal, a killed worker) never deletes its idempotency lock. Like the create's,
 * an old lock is taken over instead of answering "in progress" for good (GitHub issue 67).
 *
 * @package Miguel\Tests
 */
class Test_Miguel_Order_Status_Stale_Lock extends Miguel_Test_Case {

	/**
	 * Hold the key's lock, as a status change that started at the given time would.
	 *
	 * @param string $key       Idempotency key.
	 * @param int    $locked_at Unix time the lock was taken.
	 */
	private function lock( $key, $locked_at ) {
		add_option( 'miguel_order_status_idem_lock_' . hash( 'sha256', $key ), (string) $locked_at, '', 'no' );
	}

	public function test_a_status_lock_left_by_a_dead_change_is_taken_over() {
		$order = Miguel_Helper_Order::create_order();
		$key   = 'idem-status-' . wp_generate_uuid4();
		$this->lock( $key, time() - HOUR_IN_SECONDS );

		$result = ( new Miguel_Order_Status_Writer() )->apply( $order->get_id(), 'completed', $key );

		$this->assertIsArray( $result );
		$this->assertSame( 'completed', $result['status'] );
		$this->assertFalse( $result['idempotent_replay'] );
		$this->assertFalse( get_option( 'miguel_order_status_idem_lock_' . hash( 'sha256', $key ), false ), 'the lock is released' );
	}

	public function test_a_fresh_status_lock_is_in_progress() {
		$order = Miguel_Helper_Order::create_order();
		$key   = 'idem-status-' . wp_generate_uuid4();
		$this->lock( $key, time() );

		$result = ( new Miguel_Order_Status_Writer() )->apply( $order->get_id(), 'completed', $key );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'idempotency.in_progress', $result->get_error_code() );
		$this->assertNotSame( 'completed', wc_get_order( $order->get_id() )->get_status() );
	}
}
