<?php
/**
 * WooCommerce's e-mails of an order Miguel creates or changes go out from Action Scheduler after the response,
 * not inside the request (GitHub issue 67).
 *
 * @package Miguel\Tests
 */
class Test_Miguel_Deferred_Emails extends Miguel_Test_Case {

	/**
	 * Hook manager of the queued e-mails' sender.
	 *
	 * @var Miguel_Hook_Manager
	 */
	private $hooks;

	public function setUp(): void {
		parent::setUp();

		$this->hooks = new Miguel_Hook_Manager();
		Miguel_Deferred_Emails::register_hooks( $this->hooks );
		reset_phpmailer_instance();

		// The mailer is a singleton whose e-mails hook themselves when it is built, and every test's hooks are
		// removed after it: build it again so its e-mails are hooked in this test. Newer WooCommerce renamed the property.
		$mailer = new ReflectionProperty( 'WC_Emails', property_exists( 'WC_Emails', 'instance' ) ? 'instance' : '_instance' );
		$mailer->setAccessible( true );
		$mailer->setValue( null, null );
	}

	public function tearDown(): void {
		$this->hooks->remove_all_hooks();
		as_unschedule_all_actions( Miguel_Deferred_Emails::ACTION );

		parent::tearDown();
	}

	/**
	 * The e-mails sent so far.
	 *
	 * @return array
	 */
	private function sent() {
		return tests_retrieve_phpmailer_instance()->mock_sent;
	}

	/**
	 * Ids of the queued e-mail actions.
	 *
	 * @return int[]
	 */
	private function queued() {
		return as_get_scheduled_actions(
			array(
				'hook'     => Miguel_Deferred_Emails::ACTION,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'group'    => 'miguel',
				'per_page' => -1,
			),
			'ids'
		);
	}

	/**
	 * Create a processing order through Miguel's create API.
	 *
	 * @return int Order id.
	 */
	private function create_processing_order() {
		$product = Miguel_Helper_Product::create_downloadable_product();
		$request = new WP_REST_Request( 'POST', '/miguel/v1/orders' );
		$request->add_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'idempotency_key' => 'MIGUEL-MAIL-' . wp_generate_uuid4(),
					'payment_method'  => 'cod',
					'status'          => 'processing',
					'billing'         => array(
						'first_name' => 'Test',
						'email'      => 'buyer@example.com',
					),
					'shipping'        => array( 'first_name' => 'Test' ),
					'shipping_lines'  => array(
						array(
							'method_id' => 'flat_rate',
							'total'     => '0.00',
						),
					),
					'line_items'      => array(
						array(
							'product_id' => $product->get_id(),
							'quantity'   => 1,
						),
					),
				)
			)
		);

		$response = ( new Miguel_Order_Create_Api( new Miguel_Hook_Manager() ) )->create_order( $request );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'processing', $response->get_data()['status'] );

		return (int) $response->get_data()['id'];
	}

	public function test_create_sends_no_email_and_queues_them() {
		$this->create_processing_order();

		$this->assertSame( array(), $this->sent(), 'no e-mail inside the request' );
		$this->assertNotEmpty( $this->queued(), 'the e-mails are queued' );
	}

	public function test_queued_emails_go_out_when_the_action_runs() {
		$order_id = $this->create_processing_order();

		foreach ( $this->queued() as $action_id ) {
			ActionScheduler::runner()->process_action( $action_id );
		}

		$recipients = array_map(
			function ( $mail ) {
				return $mail['to'][0][0];
			},
			$this->sent()
		);
		$this->assertContains( 'buyer@example.com', $recipients, 'the customer gets the processing e-mail' );
		$this->assertContains( get_option( 'admin_email' ), $recipients, 'the shop gets the new-order e-mail' );
		$this->assertSame( array(), $this->queued() );

		Miguel_Helper_Order::delete_order( $order_id );
	}

	public function test_status_change_queues_its_email() {
		$order = Miguel_Helper_Order::create_order();
		reset_phpmailer_instance();

		$result = ( new Miguel_Order_Status_Writer() )->apply( $order->get_id(), 'completed', 'idem-status-' . wp_generate_uuid4() );

		$this->assertSame( 'completed', $result['status'] );
		$this->assertSame( array(), $this->sent(), 'no e-mail inside the request' );
		$this->assertNotEmpty( $this->queued() );

		foreach ( $this->queued() as $action_id ) {
			ActionScheduler::runner()->process_action( $action_id );
		}
		$this->assertNotEmpty( $this->sent(), 'the completed e-mail goes out from the queue' );
	}

	/**
	 * A backorder's e-mail carries its product inside an array, which the queue cannot hold: it goes out at once.
	 */
	public function test_an_email_with_an_object_inside_an_array_is_sent_at_once() {
		$product = WC_Helper_Product::create_simple_product();
		$sent    = array();
		$record  = function ( $args ) use ( &$sent ) {
			$sent[] = $args;
		};
		add_action( 'woocommerce_product_on_backorder_notification', $record );

		Miguel_Deferred_Emails::begin();
		do_action(
			'woocommerce_product_on_backorder',
			array(
				'product'  => $product,
				'order_id' => 1,
				'quantity' => 1,
			)
		);
		Miguel_Deferred_Emails::end();

		$this->assertCount( 1, $sent );
		$this->assertSame( $product->get_id(), $sent[0]['product']->get_id() );
		$this->assertSame( array(), $this->queued() );
	}

	public function test_emails_outside_miguel_requests_are_sent_as_before() {
		$order = Miguel_Helper_Order::create_order();
		reset_phpmailer_instance();

		( new Miguel_Order_Create_Api( new Miguel_Hook_Manager() ) )->create_order( new WP_REST_Request( 'POST', '/miguel/v1/orders' ) );
		$order->update_status( 'completed' );

		$this->assertNotEmpty( $this->sent(), 'a status change outside Miguel sends at once' );
		$this->assertSame( array(), $this->queued() );
	}
}
