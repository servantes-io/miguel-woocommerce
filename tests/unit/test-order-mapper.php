<?php
/**
 * Tests for Miguel_Order_Mapper.
 *
 * @package Miguel\Tests
 */
class Miguel_Test_Order_Mapper extends Miguel_Test_Case {

	public function test_maps_single_product_with_quantity_and_address(): void {
		$product = Miguel_Helper_Product::create_downloadable_product();

		$order = Miguel_Helper_Order::create_order();
		$order->add_product( $product, 2 );
		$order->set_status( 'processing' );
		$order->set_date_paid( '2023-01-15 10:00:00' );
		$order->save();

		$mapper = new Miguel_Order_Mapper();
		$dto    = $mapper->map( $order );

		$this->assertInstanceOf( Miguel_V2_Order_Create::class, $dto );

		$arr = $dto->to_array();
		$this->assertSame( strval( $order->get_id() ), $arr['code'] );
		$this->assertSame( strval( $order->get_id() ), $arr['eshopId'] );
		$this->assertSame( 'disable', $arr['sendEmail'] );
		$this->assertSame( $order->get_currency(), $arr['currencyCode'] );
		$this->assertSame( $arr['source'], 'woocommerce' );
		$this->assertNull( $arr['socialDrmContent'] );

		$this->assertCount( 1, $arr['items'] );
		$this->assertSame( 'dummy-name', $arr['items'][0]['code'] );
		$this->assertSame( 10.0, $arr['items'][0]['soldPrice'] );
		$this->assertSame( 2, $arr['items'][0]['quantity'] );

		// Guest order => null user id.
		$this->assertNull( $arr['user']['id'] );
		$this->assertSame( $order->get_billing_email(), $arr['user']['email'] );

		// Billing address present (helper sets billing fields).
		$this->assertArrayHasKey( 'billingAddress', $arr );

		Miguel_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_purchased_at_of_paid_order_without_date_paid_falls_back_to_date_created(): void {
		$product = Miguel_Helper_Product::create_downloadable_product();

		$order = Miguel_Helper_Order::create_order();
		$order->add_product( $product, 1 );
		$order->set_status( 'processing' );
		$order->set_date_created( '2020-03-14 10:00:00' );
		$order->set_date_paid( null );
		$order->save();

		$mapper = new Miguel_Order_Mapper();
		$arr    = $mapper->map( $order )->to_array();

		$this->assertSame( $order->get_date_created()->format( DateTime::ATOM ), $arr['purchasedAt'] );

		Miguel_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_send_email_flag_controls_send_email_value(): void {
		$product = Miguel_Helper_Product::create_downloadable_product();

		$order = Miguel_Helper_Order::create_order();
		$order->add_product( $product, 1 );
		$order->set_status( 'processing' );
		$order->set_date_paid( '2023-01-15 10:00:00' );
		$order->save();

		$mapper = new Miguel_Order_Mapper();

		$enabled  = $mapper->map( $order, true );
		$disabled = $mapper->map( $order, false );
		$default  = $mapper->map( $order );

		$this->assertSame( 'auto', $enabled->to_array()['sendEmail'] );
		$this->assertSame( 'disable', $disabled->to_array()['sendEmail'] );
		$this->assertSame( 'disable', $default->to_array()['sendEmail'] );

		Miguel_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_maps_bundle_with_proportional_sold_prices(): void {
		// Two downloadable Miguel products with distinct codes and regular prices.
		$book1 = Miguel_Helper_Product::create_downloadable_product();
		Miguel_Helper_Product::set_product_downloads_bypass_validation(
			$book1,
			array(
				'bundle_book1_epub_' . wp_generate_uuid4() => array(
					'name' => 'Bundle book 1',
					'file' => '[miguel id="bundle-book-1" format="epub"]',
				),
			)
		);
		$book1->set_regular_price( '30' );
		$book1->save();

		$book2 = Miguel_Helper_Product::create_downloadable_product();
		Miguel_Helper_Product::set_product_downloads_bypass_validation(
			$book2,
			array(
				'bundle_book2_epub_' . wp_generate_uuid4() => array(
					'name' => 'Bundle book 2',
					'file' => '[miguel id="bundle-book-2" format="epub"]',
				),
			)
		);
		$book2->set_regular_price( '10' );
		$book2->save();

		// Parent "bundle" product referencing the two books via _bundle_ids meta.
		// It is not itself downloadable, so only the bundled books yield codes.
		$bundle = WC_Helper_Product::create_simple_product();
		$bundle->set_regular_price( '20' );
		$bundle->save();
		update_post_meta(
			$bundle->get_id(),
			'_bundle_ids',
			array(
				(string) $book1->get_id() => array(),
				(string) $book2->get_id() => array(),
			)
		);

		$order = Miguel_Helper_Order::create_order();
		$order->add_product( $bundle, 1 );
		$order->set_status( 'processing' );
		$order->set_date_paid( '2023-01-15 10:00:00' );
		$order->save();

		$mapper = new Miguel_Order_Mapper();
		$dto    = $mapper->map( $order );

		$this->assertInstanceOf( Miguel_V2_Order_Create::class, $dto );

		$arr = $dto->to_array();
		$this->assertCount( 2, $arr['items'] );

		$by_code = array();
		foreach ( $arr['items'] as $item ) {
			$by_code[ $item['code'] ] = $item;
			$this->assertSame( 1, $item['quantity'] );
		}

		$this->assertArrayHasKey( 'bundle-book-1', $by_code );
		$this->assertArrayHasKey( 'bundle-book-2', $by_code );

		// Bundle per-unit line total is 20; split proportionally to 30:10.
		$this->assertSame( 15.0, $by_code['bundle-book-1']['soldPrice'] );
		$this->assertSame( 5.0, $by_code['bundle-book-2']['soldPrice'] );

		// Proportional split sums back to the line total.
		$this->assertSame(
			20.0,
			$by_code['bundle-book-1']['soldPrice'] + $by_code['bundle-book-2']['soldPrice']
		);

		Miguel_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_returns_null_without_miguel_items(): void {
		// Build a non-Miguel downloadable product (no Miguel shortcode in its
		// downloads) inline, because Miguel_Helper_Product::create_simple_product()
		// does not exist.
		$product = WC_Helper_Product::create_simple_product();
		$product->set_virtual( 'yes' );
		$product->set_downloadable( 'yes' );
		$product->save();

		Miguel_Helper_Product::set_product_downloads_bypass_validation(
			$product,
			array(
				'plain_file_' . wp_generate_uuid4() => array(
					'name' => 'Plain download',
					'file' => 'https://example.com/file.pdf',
				),
			)
		);

		$order = Miguel_Helper_Order::create_order();
		$order->add_product( $product, 1 );
		$order->set_status( 'processing' );
		$order->set_date_paid( '2023-01-15 10:00:00' );
		$order->save();

		$mapper = new Miguel_Order_Mapper();
		$this->assertNull( $mapper->map( $order ) );

		Miguel_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_maps_a_registered_customers_order_with_the_account_email(): void {
		$user_id = self::factory()->user->create( array( 'user_email' => 'account@example.com' ) );

		$order = Miguel_Helper_Order::create_order();
		$order->add_product( Miguel_Helper_Product::create_downloadable_product(), 1 );
		$order->set_customer_id( $user_id );
		$order->set_billing_email( 'billing@example.com' );
		$order->save();

		$arr = ( new Miguel_Order_Mapper() )->map( $order )->to_array();

		$this->assertSame( strval( $user_id ), $arr['user']['id'] );
		$this->assertSame( 'account@example.com', $arr['user']['email'] );

		Miguel_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_maps_physical_product_as_print_code(): void {
		add_filter( 'miguel_print_code_suffix', function () {
			return ':print';
		} );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_downloadable( false );
		$product->set_virtual( false );
		$product->set_sku( 'printed-book-1' );
		$product->save();

		$order = wc_create_order( array( 'status' => 'processing' ) );
		$order->add_product( $product, 1 );
		$order->set_billing_email( 'test@melvil.cz' );
		$order->set_date_paid( '2023-01-15 10:00:00' );
		$order->save();

		$dto = ( new Miguel_Order_Mapper() )->map( $order );

		$this->assertInstanceOf( Miguel_V2_Order_Create::class, $dto );
		$codes = array_column( $dto->to_array()['items'], 'code' );
		$this->assertContains( 'printed-book-1:print', $codes );

		Miguel_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_a_refunded_quantity_lowers_the_quantity_sent(): void {
		$product = Miguel_Helper_Product::create_downloadable_product();
		$order   = Miguel_Helper_Order::create_order();
		$item_id = $order->add_product( $product, 2 );
		$order->calculate_totals( false );
		$order->save();

		Miguel_Helper_Order::refund_line( $order, $item_id, 1, 10.00 );

		$arr = ( new Miguel_Order_Mapper() )->map( wc_get_order( $order->get_id() ) )->to_array();

		$this->assertCount( 1, $arr['items'] );
		$this->assertSame( 'dummy-name', $arr['items'][0]['code'] );
		$this->assertSame( 1, $arr['items'][0]['quantity'] );
		$this->assertSame( 10.0, $arr['items'][0]['soldPrice'], 'the price of the units kept is unchanged' );

		Miguel_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_a_fully_refunded_line_is_left_out(): void {
		$kept     = Miguel_Helper_Product::create_miguel_product( 'kept-book' );
		$refunded = Miguel_Helper_Product::create_miguel_product( 'refunded-book' );

		$order = Miguel_Helper_Order::create_order();
		$order->add_product( $kept, 1 );
		$refunded_item_id = $order->add_product( $refunded, 1 );
		$order->calculate_totals( false );
		$order->save();

		// Amount only, as shops refunding e-books often do.
		Miguel_Helper_Order::refund_line( $order, $refunded_item_id, 0, 10.00 );

		$arr = ( new Miguel_Order_Mapper() )->map( wc_get_order( $order->get_id() ) )->to_array();

		$this->assertSame( array( 'kept-book' ), array_column( $arr['items'], 'code' ) );

		Miguel_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_a_refunded_bundle_line_leaves_out_all_its_codes(): void {
		$book1 = Miguel_Helper_Product::create_miguel_product( 'bundle-book-1' );
		$book2 = Miguel_Helper_Product::create_miguel_product( 'bundle-book-2' );

		$bundle = WC_Helper_Product::create_simple_product();
		$bundle->set_regular_price( '20' );
		$bundle->save();
		update_post_meta(
			$bundle->get_id(),
			'_bundle_ids',
			array(
				(string) $book1->get_id() => array(),
				(string) $book2->get_id() => array(),
			)
		);

		$order = Miguel_Helper_Order::create_order();
		$order->add_product( Miguel_Helper_Product::create_downloadable_product(), 1 );
		$bundle_item_id = $order->add_product( $bundle, 1 );
		$order->calculate_totals( false );
		$order->save();

		Miguel_Helper_Order::refund_line( $order, $bundle_item_id, 1, 20.00 );

		$arr = ( new Miguel_Order_Mapper() )->map( wc_get_order( $order->get_id() ) )->to_array();

		$this->assertSame( array( 'dummy-name' ), array_column( $arr['items'], 'code' ) );

		Miguel_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_returns_null_once_every_miguel_line_is_refunded(): void {
		$product = Miguel_Helper_Product::create_downloadable_product();
		$order   = Miguel_Helper_Order::create_order();
		$item_id = $order->add_product( $product, 1 );
		$order->calculate_totals( false );
		$order->save();

		Miguel_Helper_Order::refund_line( $order, $item_id, 1, 10.00 );

		$this->assertNull( ( new Miguel_Order_Mapper() )->map( wc_get_order( $order->get_id() ) ) );

		Miguel_Helper_Order::delete_order( $order->get_id() );
	}
}
