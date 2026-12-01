<?php
/**
 * Each order create and coupon preview writes one timing line to the WooCommerce log (source `miguel`), always,
 * so a shop's log shows where a slow request spent its time (GitHub issue 67).
 *
 * @package Miguel\Tests
 */
class Test_Miguel_Request_Timing extends Miguel_Test_Case {

	/**
	 * Messages the spy logger received: each array( level, message, source ).
	 *
	 * @var array
	 */
	private $logged = array();

	public function setUp(): void {
		parent::setUp();

		$this->logged = array();
		$logged       = &$this->logged;
		$handler      = new class( $logged ) implements WC_Log_Handler_Interface {
			private $logged;

			public function __construct( &$logged ) {
				$this->logged = &$logged;
			}

			public function handle( $timestamp, $level, $message, $context ) {
				$this->logged[] = array( $level, $message, $context['source'] ?? '' );
				return true;
			}
		};
		$logger = new WC_Logger( array( $handler ), 'debug' );
		add_filter(
			'woocommerce_logging_class',
			function () use ( $logger ) {
				return $logger;
			}
		);
	}

	public function tearDown(): void {
		parent::tearDown();

		// wc_get_logger() keeps the last logger in a static; hand it a plain one again.
		$logger = new WC_Logger();
		add_filter(
			'woocommerce_logging_class',
			function () use ( $logger ) {
				return $logger;
			}
		);
		wc_get_logger();
		remove_all_filters( 'woocommerce_logging_class' );
	}

	/**
	 * The info lines of source miguel that start with a prefix.
	 *
	 * @param string $prefix Line prefix.
	 * @return string[]
	 */
	private function lines_starting( $prefix ) {
		$lines = array();
		foreach ( $this->logged as $entry ) {
			if ( 'info' === $entry[0] && 'miguel' === $entry[2] && str_starts_with( $entry[1], $prefix ) ) {
				$lines[] = $entry[1];
			}
		}

		return $lines;
	}

	/**
	 * A create request for a downloadable product.
	 *
	 * @param array $overrides Payload overrides.
	 * @return WP_REST_Request
	 */
	private function create_request( $overrides = array() ) {
		$product = Miguel_Helper_Product::create_downloadable_product();
		$request = new WP_REST_Request( 'POST', '/miguel/v1/orders' );
		$request->add_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array_merge(
					array(
						'idempotency_key' => 'MIGUEL-TIMING-' . wp_generate_uuid4(),
						'payment_method'  => 'cod',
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
					),
					$overrides
				)
			)
		);

		return $request;
	}

	public function test_create_writes_one_timing_line_with_every_step() {
		$response = ( new Miguel_Order_Create_Api( new Miguel_Hook_Manager() ) )->create_order( $this->create_request() );
		$this->assertSame( 201, $response->get_status() );

		$lines = $this->lines_starting( 'Order create' );
		$this->assertCount( 1, $lines );
		$this->assertMatchesRegularExpression(
			'/^Order create 201 \(key MIGUEL-TIMING-[^)]+\): to_handler \d+\.\d{3} s, prepare \d+\.\d{3} s, wc_create \d+\.\d{3} s, post_create \d+\.\d{3} s, total \d+\.\d{3} s$/',
			$lines[0]
		);

		Miguel_Helper_Order::delete_order( $response->get_data()['id'] );
	}

	public function test_a_refused_create_still_writes_its_timing_line() {
		$result = ( new Miguel_Order_Create_Api( new Miguel_Hook_Manager() ) )->create_order( $this->create_request( array( 'idempotency_key' => '' ) ) );
		$this->assertInstanceOf( WP_Error::class, $result );

		$lines = $this->lines_starting( 'Order create' );
		$this->assertCount( 1, $lines );
		$this->assertMatchesRegularExpression( '/^Order create 400: to_handler \d+\.\d{3} s, prepare -, wc_create -, post_create -, total \d+\.\d{3} s$/', $lines[0] );
	}

	public function test_preview_writes_one_timing_line() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'timing-sku' );
		$product->save();
		$coupon = WC_Helper_Coupon::create_coupon( 'timing10' );

		$request = new WP_REST_Request( 'POST', '/miguel/v1/coupons/preview' );
		$request->add_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'code'       => 'timing10',
					'email'      => 'buyer@example.com',
					'line_items' => array(
						array(
							'product_code' => 'timing-sku',
							'quantity'     => 1,
						),
					),
				)
			)
		);

		$response = ( new Miguel_Coupon_Preview_Api( new Miguel_Hook_Manager() ) )->preview_coupon( $request );
		$this->assertSame( 200, $response->get_status() );

		$lines = $this->lines_starting( 'Coupon preview' );
		$this->assertCount( 1, $lines );
		$this->assertMatchesRegularExpression( '/^Coupon preview 200: to_handler \d+\.\d{3} s, prepare \d+\.\d{3} s, price \d+\.\d{3} s, total \d+\.\d{3} s$/', $lines[0] );

		$coupon->delete( true );
	}
}
