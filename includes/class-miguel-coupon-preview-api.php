<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Public REST API that shows Miguel what a WooCommerce coupon does to a cart.
 *
 * Miguel keeps no coupon definitions and no coupon logic: it sends the cart, the shop prices it in
 * a throwaway WooCommerce cart with and without the coupon, and Miguel shows the difference.
 * Nothing is saved. Other plugins' cart hooks run during a preview, as for a web cart, with the
 * shop user who has the request's e-mail as the current user.
 *
 * @package Miguel
 */
class Miguel_Coupon_Preview_Api {
	use Miguel_Rest_Auth_Trait;

	/**
	 * Hook manager instance.
	 *
	 * @var Miguel_Hook_Manager_Interface
	 */
	private Miguel_Hook_Manager_Interface $hook_manager;

	/**
	 * Product code resolver.
	 *
	 * @var Miguel_Product_Code_Resolver
	 */
	private Miguel_Product_Code_Resolver $resolver;

	/**
	 * Cart probe.
	 *
	 * @var Miguel_Coupon_Cart_Probe
	 */
	private Miguel_Coupon_Cart_Probe $probe;

	/**
	 * Constructor.
	 *
	 * @param Miguel_Hook_Manager_Interface     $hook_manager Hook manager.
	 * @param Miguel_Product_Code_Resolver|null $resolver Product code resolver.
	 * @param Miguel_Coupon_Cart_Probe|null     $probe Cart probe.
	 */
	public function __construct( Miguel_Hook_Manager_Interface $hook_manager, $resolver = null, $probe = null ) {
		$this->hook_manager = $hook_manager;
		$this->resolver     = $resolver instanceof Miguel_Product_Code_Resolver ? $resolver : new Miguel_Product_Code_Resolver();
		$this->probe        = $probe instanceof Miguel_Coupon_Cart_Probe ? $probe : new Miguel_Coupon_Cart_Probe();
	}

	/**
	 * Register WordPress hooks.
	 */
	public function register_hooks() {
		$this->hook_manager->add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 */
	public function register_routes() {
		register_rest_route(
			'miguel/v1',
			'/coupons/preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview_coupon' ),
				'permission_callback' => array( $this, 'validate_api_access' ),
			)
		);
	}

	/**
	 * Show what a coupon code does to a cart.
	 *
	 * The cart is priced in throwaway WooCommerce carts, without and with the coupon (see
	 * price_both()). A coupon the shop refuses is a normal answer (200 with `applied` false), not
	 * an error.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview_coupon( $request ) {
		$timing = new Miguel_Request_Timing( 'Coupon preview', array( 'prepare', 'price' ) );
		$result = null;
		try {
			$result = $this->preview_coupon_timed( $request, $timing );

			return $result;
		} finally {
			$timing->log( $result );
		}
	}

	/**
	 * The preview itself; see preview_coupon().
	 *
	 * @param WP_REST_Request       $request REST request.
	 * @param Miguel_Request_Timing $timing  Timing of this preview.
	 * @return WP_REST_Response|WP_Error
	 */
	private function preview_coupon_timed( $request, Miguel_Request_Timing $timing ) {
		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		$sent_code = isset( $payload['code'] ) && is_string( $payload['code'] ) ? trim( $payload['code'] ) : '';
		$code      = wc_format_coupon_code( wc_clean( $sent_code ) );
		if ( '' === $code ) {
			return new WP_Error(
				'coupon.code_required',
				esc_html__( 'Coupon code is required.', 'miguel' ),
				array( 'status' => 400 )
			);
		}

		$sent_lines = $this->get_valid_lines( $payload['line_items'] ?? null );
		if ( null === $sent_lines ) {
			return new WP_Error(
				'coupon.line_items_invalid',
				esc_html__( 'Coupon line_items must be a non-empty array of objects with product_code and a positive integer quantity.', 'miguel' ),
				array( 'status' => 400 )
			);
		}

		$customer = $this->build_customer( $payload );
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}

		$timing->begin( 'prepare' );
		$lines = array();
		foreach ( $sent_lines as $sent_line ) {
			$resolved = $this->resolver->resolve_product_code( $sent_line['product_code'] );
			if ( is_wp_error( $resolved ) ) {
				$timing->end( 'prepare' );
				return $resolved;
			}

			$lines[] = array(
				'product_id' => (int) $resolved['product_id'],
				'quantity'   => $sent_line['quantity'],
			);
		}

		$timing->end( 'prepare' );

		$coupon    = new WC_Coupon( $code );
		$unchecked = $this->unchecked_restrictions( $coupon, $customer );

		// A location rule cannot be judged without the address: price as if it passed.
		$silenced = in_array( 'location', $unchecked, true ) ? $this->silence_location_validator() : null;

		try {
			$timing->begin( 'price' );
			list( $before, $after ) = $this->price_both( $lines, $code, $customer );
			$timing->end( 'price' );
		} catch ( Throwable $e ) {
			Miguel::debug_log(
				'Coupon preview failed',
				array(
					'error' => $e->getMessage(),
					'class' => get_class( $e ),
					'file'  => $e->getFile(),
					'line'  => $e->getLine(),
				)
			);

			return new WP_Error(
				'coupon.preview_failed',
				esc_html__( 'The shop could not price the cart.', 'miguel' ),
				array( 'status' => 500 )
			);
		} finally {
			if ( $silenced ) {
				$this->restore_location_validator( $silenced );
			}
		}

		return new WP_REST_Response( $this->build_response( $sent_code, $code, $coupon, $sent_lines, $before, $after, $unchecked ), 200 );
	}

	/**
	 * The cart without and with the coupon, both priced for a guest with the customer's e-mail.
	 *
	 * A shop may price its registered customer's cart differently (say, a book the customer already
	 * has at 0), and Miguel compares the lines with its own prices. Whether the
	 * coupon is theirs to use (per-user limits, a role rule) is judged in a third cart priced for the
	 * customer; a coupon only they may use is priced in their cart throughout.
	 *
	 * @param array  $lines    Lines for the probe.
	 * @param string $code     Formatted coupon code.
	 * @param array  $customer Result of build_customer().
	 * @return array array( $before, $after ) snapshots.
	 */
	private function price_both( array $lines, $code, array $customer ) {
		$guest  = array_merge( $customer, array( 'user_id' => 0 ) );
		$before = $this->probe->price( $lines, null, $guest );
		if ( 0 === $customer['user_id'] ) {
			return array( $before, $this->probe->price( $lines, $code, $guest ) );
		}

		$verdict = $this->probe->price( $lines, $code, $customer );
		if ( ! in_array( $code, $verdict['coupons'], true ) ) {
			return array( $before, $verdict );
		}

		$after = $this->probe->price( $lines, $code, $guest );
		if ( ! in_array( $code, $after['coupons'], true ) ) {
			return array( $this->probe->price( $lines, null, $customer ), $verdict );
		}

		return array( $before, $after );
	}

	/**
	 * Make Smart Coupons' location validator pass every coupon until restore_location_validator().
	 *
	 * The validator's entry stays where it is among the other priority-11 validators (Smart Coupons
	 * hooks several there, and their order decides which refusal message wins); only the callable
	 * in it is swapped for a pass-through.
	 *
	 * @return array|null What restore_location_validator() needs, or null when the validator is
	 *                    not hooked where Smart Coupons hooks it.
	 */
	private function silence_location_validator() {
		global $wp_filter;

		if ( ! class_exists( 'WC_SC_Coupons_By_Location' ) || ! is_callable( array( 'WC_SC_Coupons_By_Location', 'get_instance' ) ) || ! isset( $wp_filter['woocommerce_coupon_is_valid'] ) ) {
			return null;
		}

		$validator = array( WC_SC_Coupons_By_Location::get_instance(), 'validate' );
		$hook      = $wp_filter['woocommerce_coupon_is_valid'];
		foreach ( $hook->callbacks[11] ?? array() as $id => $entry ) {
			if ( $entry['function'] === $validator ) {
				$pass_through = static function ( $valid ) {
					return $valid;
				};

				$hook->callbacks[11][ $id ]['function'] = $pass_through;

				return array(
					'hook'         => $hook,
					'id'           => $id,
					'validator'    => $validator,
					'pass_through' => $pass_through,
				);
			}
		}

		return null;
	}

	/**
	 * Put the location validator back into its entry.
	 *
	 * @param array $silenced Result of silence_location_validator().
	 */
	private function restore_location_validator( array $silenced ) {
		$callbacks = $silenced['hook']->callbacks;
		$id        = $silenced['id'];
		if ( isset( $callbacks[11][ $id ] ) && $callbacks[11][ $id ]['function'] === $silenced['pass_through'] ) {
			$silenced['hook']->callbacks[11][ $id ]['function'] = $silenced['validator'];
		}
	}

	/**
	 * Assemble the response body from the two snapshots.
	 *
	 * @param string    $sent_code  Coupon code as the request sent it, trimmed.
	 * @param string    $code       Formatted coupon code.
	 * @param WC_Coupon $coupon     The coupon.
	 * @param array     $sent_lines Lines from get_valid_lines().
	 * @param array     $before     Snapshot without the coupon.
	 * @param array     $after      Snapshot with the coupon.
	 * @param string[]  $unchecked  Result of unchecked_restrictions().
	 * @return array
	 */
	private function build_response( $sent_code, $code, $coupon, array $sent_lines, array $before, array $after, array $unchecked ) {
		$applied = in_array( $code, $after['coupons'], true );

		$error_code = null;
		$message    = null;
		if ( ! $applied ) {
			$error_code = (int) ( $after['error_code'] ?? 0 );
			$message    = $after['message'] ?? ( ! empty( $after['notices'] ) ? end( $after['notices'] ) : __( 'The coupon was removed from the cart.', 'miguel' ) );
		} elseif ( $coupon->is_type( 'fixed_cart' ) ) {
			$after = $this->settle_fixed_cart_remainder( (float) $coupon->get_amount(), $after );
		}

		$lines         = array();
		$removed_lines = array();
		foreach ( $sent_lines as $index => $sent_line ) {
			$line_before = $before['lines'][ $index ];
			$line_after  = $after['lines'][ $index ];
			$discount    = round( $line_before['total'] - $line_after['total'], wc_get_price_decimals() );

			$lines[] = array(
				'product_code'     => $sent_line['product_code'],
				'quantity'         => $sent_line['quantity'],
				'in_cart_quantity' => $line_after['in_cart_quantity'],
				'before'           => $this->price_cell( $line_before ),
				'after'            => $this->price_cell( $line_after ),
				'discount'         => $discount,
				'discounted'       => $discount > 0,
			);

			if ( $line_after['in_cart_quantity'] < $line_before['in_cart_quantity'] ) {
				$removed_lines[] = array(
					'product_code' => $sent_line['product_code'],
					'quantity'     => $line_before['in_cart_quantity'] - $line_after['in_cart_quantity'],
				);
			}
		}

		$product_codes = $this->get_product_codes_by_id();

		return array(
			'code'          => $sent_code,
			'applied'       => $applied,
			'error_code'    => $error_code,
			'message'       => $message,
			'currency'      => get_woocommerce_currency(),
			'coupon'        => $this->describe_coupon( $coupon ),
			'lines'         => $lines,
			'added_lines'   => $this->get_added_lines( $before, $after, $product_codes ),
			'removed_lines' => $removed_lines,
			'gift_choices'  => $applied ? $this->get_gift_choices( $coupon, $product_codes ) : null,
			'totals'        => array(
				'before' => $before['totals'],
				'after'  => $after['totals'],
			),
			'other_coupons' => array_values( array_diff( array_unique( array_merge( $before['coupons'], $after['coupons'], $before['left_out'], $after['left_out'] ) ), array( $code ) ) ),
			'unchecked'     => $unchecked,
			'notices'       => array_values( array_unique( array_merge( $before['notices'], $after['notices'] ) ) ),
		);
	}

	/**
	 * The cart with a fixed_cart coupon's amount taken off exactly.
	 *
	 * A shop that puts the coupon in the line prices can miss the amount by its rounding: taking
	 * equal shares off the regular prices and rounding each unit, 100 off 399, 429 and 449 is
	 * 366 + 396 + 416 = 1178, not 1177. When the lines' discount off their regular prices is that
	 * close to the amount, the units left over go to the dearest lines one each, as WooCommerce's
	 * own remainder does. A line takes one only when the whole step fits its quantity, so a unit
	 * price is never split. Any other cart (WooCommerce's own split is exact) is left as it is.
	 *
	 * @param float $amount The coupon's amount.
	 * @param array $after  Snapshot with the coupon.
	 * @return array The snapshot, its line prices and item totals settled.
	 */
	private function settle_fixed_cart_remainder( $amount, array $after ) {
		$decimals = wc_get_price_decimals();
		$step     = pow( 10, -$decimals );
		$units    = 0;
		$discount = 0.0;
		foreach ( $after['lines'] as $line ) {
			$units    += $line['in_cart_quantity'];
			$discount += $line['regular_unit_price'] * $line['in_cart_quantity'] - $line['total'];
		}

		$steps = (int) round( ( $amount - $discount ) / $step );
		if ( 0 === $steps || abs( $steps ) > $units / 2 ) {
			return $after;
		}

		// Dearest first; a missing discount lowers prices, an excess raises them.
		$order = array_keys( $after['lines'] );
		usort(
			$order,
			function ( $a, $b ) use ( $after ) {
				return $after['lines'][ $b ]['unit_price'] <=> $after['lines'][ $a ]['unit_price'];
			}
		);
		$change    = $steps > 0 ? -$step : $step;
		$remaining = abs( $steps );
		$settled   = 0.0;
		foreach ( $order as $index ) {
			$line = $after['lines'][ $index ];
			$unit = $line['unit_price'] + $change;
			if ( 0 === $line['in_cart_quantity'] || $line['in_cart_quantity'] > $remaining || $unit < 0 ) {
				continue;
			}

			$after['lines'][ $index ]['unit_price'] = round( $unit, $decimals );
			$after['lines'][ $index ]['total']      = round( $unit * $line['in_cart_quantity'], $decimals );
			$settled                               += $change * $line['in_cart_quantity'];
			$remaining                             -= $line['in_cart_quantity'];
			if ( 0 === $remaining ) {
				break;
			}
		}

		$after['totals']['items'] = round( $after['totals']['items'] + $settled, $decimals );
		$after['totals']['total'] = round( $after['totals']['total'] + $settled, $decimals );

		return $after;
	}

	/**
	 * The coupon's own terms, or null when the shop has no such coupon.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @return array|null
	 */
	private function describe_coupon( $coupon ) {
		if ( 0 === (int) $coupon->get_id() ) {
			return null;
		}

		$expires = $coupon->get_date_expires();

		return array(
			'code'          => $coupon->get_code(),
			'discount_type' => $coupon->get_discount_type(),
			'amount'        => (float) $coupon->get_amount(),
			'description'   => $coupon->get_description(),
			'free_shipping' => (bool) $coupon->get_free_shipping(),
			'expires_at'    => $expires ? $expires->format( DATE_ATOM ) : null,
		);
	}

	/**
	 * The unit price, total and tax of one line snapshot.
	 *
	 * @param array $cell Line snapshot from the probe.
	 * @return array
	 */
	private function price_cell( array $cell ) {
		return array(
			'unit_price' => $cell['unit_price'],
			'total'      => $cell['total'],
			'tax'        => $cell['tax'],
		);
	}

	/**
	 * Cart lines the coupon added (a Smart Coupons gift): present after, absent before.
	 *
	 * @param array $before        Snapshot without the coupon.
	 * @param array $after         Snapshot with the coupon.
	 * @param array $product_codes Result of get_product_codes_by_id().
	 * @return array
	 */
	private function get_added_lines( array $before, array $after, array $product_codes ) {
		$before_keys = array_column( $before['extra'], 'key' );

		$added = array();
		foreach ( $after['extra'] as $extra ) {
			if ( in_array( $extra['key'], $before_keys, true ) ) {
				continue;
			}

			$product = wc_get_product( $extra['product_id'] );
			$added[] = array(
				'product_code' => $product_codes[ $extra['product_id'] ] ?? null,
				'product_id'   => $extra['product_id'],
				'sku'          => $product ? (string) $product->get_sku() : '',
				'name'         => $product ? $product->get_name() : '',
				'quantity'     => $extra['quantity'],
				'unit_price'   => $extra['unit_price'],
				'total'        => $extra['total'],
				'tax'          => $extra['tax'],
				'source'       => empty( $extra['source'] ) ? 'unknown' : 'smart_coupons_action',
			);
		}

		return $added;
	}

	/**
	 * The gift products an applied Smart Coupons coupon lets the customer choose one of (in a
	 * dialog on the web, so a REST cart adds none of them), or null for any other coupon.
	 *
	 * @param WC_Coupon $coupon        The coupon.
	 * @param array     $product_codes Result of get_product_codes_by_id().
	 * @return array|null
	 */
	private function get_gift_choices( $coupon, array $product_codes ) {
		if ( 'yes' !== $coupon->get_meta( 'wc_sc_no_of_selectable_product' ) ) {
			return null;
		}

		$products = array();
		foreach ( (array) $coupon->get_meta( 'wc_sc_add_product_details' ) as $details ) {
			if ( ! is_array( $details ) || empty( $details['product_id'] ) ) {
				continue;
			}

			$product_id = absint( $details['product_id'] );
			$product    = wc_get_product( $product_id );
			$products[] = array(
				'product_code'    => $product_codes[ $product_id ] ?? null,
				'product_id'      => $product_id,
				'sku'             => $product ? (string) $product->get_sku() : '',
				'name'            => $product ? $product->get_name() : '',
				'quantity'        => absint( $details['quantity'] ?? 1 ),
				'discount_type'   => empty( $details['discount_type'] ) ? 'percent' : (string) $details['discount_type'],
				'discount_amount' => (float) ( $details['discount_amount'] ?? 0 ),
			);
		}

		return array( 'products' => $products );
	}

	/**
	 * The Miguel product code of each product that has one the resolver would accept.
	 *
	 * A product has no code here when its codes are shared with other products (the resolver
	 * refuses those as ambiguous).
	 *
	 * @return array Product ID => product code.
	 */
	private function get_product_codes_by_id() {
		$codes = array();
		foreach ( $this->resolver->get_product_code_details_map() as $product_code => $details ) {
			if ( $details['is_unique'] && ! isset( $codes[ $details['product_id'] ] ) ) {
				$codes[ $details['product_id'] ] = (string) $product_code;
			}
		}

		return $codes;
	}

	/**
	 * The request's lines, or null when any of them is malformed.
	 *
	 * A sent `price` is ignored: the shop prices the books itself.
	 *
	 * @param mixed $line_items Value of line_items in the request.
	 * @return array|null Lines with a trimmed product_code and an int quantity.
	 */
	private function get_valid_lines( $line_items ) {
		if ( ! is_array( $line_items ) || empty( $line_items ) ) {
			return null;
		}

		$lines = array();
		foreach ( $line_items as $line_item ) {
			if ( ! is_array( $line_item ) ) {
				return null;
			}

			$product_code = isset( $line_item['product_code'] ) && is_scalar( $line_item['product_code'] ) ? sanitize_text_field( trim( (string) $line_item['product_code'] ) ) : '';
			$quantity     = $line_item['quantity'] ?? null;

			$quantity_valid = is_int( $quantity ) || ( is_string( $quantity ) && preg_match( '/^\d+$/', trim( $quantity ) ) );
			if ( '' === $product_code || ! $quantity_valid || (int) $quantity <= 0 ) {
				return null;
			}

			$lines[] = array(
				'product_code' => $product_code,
				'quantity'     => (int) $quantity,
			);
		}

		return $lines;
	}

	/**
	 * The customer descriptor for the throwaway cart.
	 *
	 * @param array $payload Request body.
	 * @return array|WP_Error 400 for a malformed shipping method.
	 */
	private function build_customer( array $payload ) {
		$email = isset( $payload['email'] ) && is_string( $payload['email'] ) ? sanitize_email( trim( $payload['email'] ) ) : '';

		$shipping_method = null;
		if ( isset( $payload['shipping_method'] ) && '' !== $payload['shipping_method'] ) {
			$method = is_string( $payload['shipping_method'] ) ? trim( $payload['shipping_method'] ) : '';
			if ( ! preg_match( '/^[a-z0-9_-]+:\d+$/i', $method ) ) {
				return new WP_Error(
					'coupon.shipping_method_invalid',
					esc_html__( 'Coupon shipping_method must be a shipping rate id such as flat_rate:3.', 'miguel' ),
					array( 'status' => 400 )
				);
			}
			$shipping_method = $method;
		}

		// Per-customer usage limits are kept by user ID, which a guest would not have. Whoever has the
		// e-mail, an administrator included, becomes the current user for the call; that only decides
		// how the cart is priced, since the call saves nothing.
		$user = '' !== $email ? get_user_by( 'email', $email ) : false;

		return array(
			'email'           => $email,
			'user_id'         => $user ? (int) $user->ID : 0,
			'billing'         => $this->get_address( $payload['billing'] ?? null ),
			'shipping'        => $this->get_address( $payload['shipping'] ?? null ),
			'shipping_method' => $shipping_method,
		);
	}

	/**
	 * The country, state, city and postcode strings of an address object; anything else is ignored.
	 *
	 * @param mixed $address Value of billing or shipping in the request.
	 * @return array|null Null when no usable field was sent.
	 */
	private function get_address( $address ) {
		if ( ! is_array( $address ) ) {
			return null;
		}

		$clean = array();
		foreach ( array( 'country', 'state', 'city', 'postcode' ) as $field ) {
			if ( isset( $address[ $field ] ) && is_string( $address[ $field ] ) ) {
				$clean[ $field ] = sanitize_text_field( $address[ $field ] );
			}
		}

		return empty( $clean ) ? null : $clean;
	}

	/**
	 * Restrictions the cart could not judge for lack of input, so a yes is conditional.
	 *
	 * Reads only which Smart Coupons restrictions the coupon has, never what they allow. Payment
	 * method is always judged: every Miguel order is paid with the `miguel` gateway.
	 *
	 * @param WC_Coupon $coupon   The coupon.
	 * @param array     $customer Customer descriptor.
	 * @return string[] `location` without the address the coupon's location rule reads,
	 *                  `shipping_method` without a shipping method.
	 */
	private function unchecked_restrictions( $coupon, array $customer ) {
		$unchecked = array();

		$lookup_in = $coupon->get_meta( 'sa_cbl_locations_lookup_in' );
		$address   = is_array( $lookup_in ) && isset( $lookup_in['address'] ) ? $lookup_in['address'] : '';
		if ( in_array( $address, array( 'billing', 'shipping' ), true ) && empty( $customer[ $address ] ) ) {
			$unchecked[] = 'location';
		}

		$shipping_method_ids = $coupon->get_meta( 'wc_sc_shipping_method_ids' );
		if ( is_array( $shipping_method_ids ) && ! empty( $shipping_method_ids ) && empty( $customer['shipping_method'] ) ) {
			$unchecked[] = 'shipping_method';
		}

		return $unchecked;
	}
}
