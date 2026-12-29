<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Public REST API for creating WooCommerce orders with idempotency.
 *
 * @package Miguel
 */
class Miguel_Order_Create_Api {
	use Miguel_Rest_Auth_Trait;

	/**
	 * Action hook used for asynchronous order email dispatch.
	 */
	const ASYNC_EMAIL_DISPATCH_ACTION = 'miguel_async_dispatch_order_emails';

	/**
	 * How long a create's lock means "still running" to a lookup. A create that died (a PHP fatal, a killed
	 * worker) never deletes its lock, so an older one is not a create in progress.
	 */
	const LOOKUP_LOCK_FRESH_SECONDS = 600;

	/**
	 * Option name prefix of the key-to-order record: the sha256 of the idempotency key follows.
	 */
	const ORDER_RECORD_PREFIX = 'miguel_order_idem_order_';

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
	 * Constructor.
	 *
	 * @param Miguel_Hook_Manager_Interface $hook_manager Hook manager.
	 * @param Miguel_Product_Code_Resolver|null $resolver Product code resolver.
	 */
	public function __construct( Miguel_Hook_Manager_Interface $hook_manager, $resolver = null ) {
		$this->hook_manager = $hook_manager;
		$this->resolver = $resolver instanceof Miguel_Product_Code_Resolver ? $resolver : new Miguel_Product_Code_Resolver();
	}

	/**
	 * Register WordPress hooks.
	 */
	public function register_hooks() {
		$this->hook_manager->add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		$this->hook_manager->add_action( self::ASYNC_EMAIL_DISPATCH_ACTION, array( $this, 'handle_async_order_email_dispatch' ), 10, 2 );
	}

	/**
	 * Register REST routes.
	 */
	public function register_routes() {
		register_rest_route(
			'miguel/v1',
			'/orders/lookup',
			array(
				'methods' => WP_REST_Server::READABLE,
				'callback' => array( $this, 'lookup_order' ),
				'permission_callback' => array( $this, 'validate_api_access' ),
			)
		);
		register_rest_route(
			'miguel/v1',
			'/orders',
			array(
				'methods' => WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'create_order' ),
				'permission_callback' => array( $this, 'validate_api_access' ),
			)
		);
	}

	/**
	 * Create order via official WooCommerce REST controller with idempotency, and log the time of each step.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_order( $request ) {
		$timing = new Miguel_Request_Timing( 'Order create', array( 'prepare', 'wc_create', 'post_create' ) );
		$result = null;
		try {
			$result = $this->create_order_timed( $request, $timing );

			return $result;
		} finally {
			$timing->log( $result );
		}
	}

	/**
	 * Create order via official WooCommerce REST controller with idempotency.
	 *
	 * @param WP_REST_Request       $request REST request.
	 * @param Miguel_Request_Timing $timing  Timing of this create.
	 * @return WP_REST_Response|WP_Error
	 */
	private function create_order_timed( $request, Miguel_Request_Timing $timing ) {
		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		$email_template = $this->get_requested_email_template( $payload );
		$send_emails = $this->should_send_order_emails( $payload );

		Miguel::debug_log(
			'Received order create payload',
			array(
				'idempotency_key' => $payload['idempotency_key'] ?? '',
				'line_items_count' => isset( $payload['line_items'] ) && is_array( $payload['line_items'] ) ? count( $payload['line_items'] ) : 0,
				'payment_method' => (string) ( $payload['payment_method'] ?? '' ),
				'set_paid' => $payload['set_paid'] ?? null,
				'send_emails' => $payload['send_emails'] ?? $payload['send_email'] ?? null,
				'email_template' => isset( $payload['email_template'] ) ? (string) $payload['email_template'] : null,
				'order_note_length' => isset( $payload['order_note'] ) && is_string( $payload['order_note'] ) ? strlen( $payload['order_note'] ) : 0,
			)
		);

		$top_level_validation = $this->validate_required_order_fields( $payload );
		if ( is_wp_error( $top_level_validation ) ) {
			return $top_level_validation;
		}

		$coupon_codes = $this->get_coupon_codes_from_payload( $payload );
		if ( is_wp_error( $coupon_codes ) ) {
			return $coupon_codes;
		}

		$order_note = $this->get_order_note_from_payload( $payload );

		$idempotency_key = $this->get_idempotency_key( $request, $payload );
		if ( '' === $idempotency_key ) {
			return new WP_Error(
				'idempotency.key_required',
				esc_html__( 'Idempotency key is required.', 'miguel' ),
				array( 'status' => 400 )
			);
		}

		$timing->describe( ' (key ' . $idempotency_key . ')' );

		$normalized_payload = $this->normalize_for_hash( $payload );
		$payload_hash = hash( 'sha256', wp_json_encode( $normalized_payload ) );
		$key_hash = hash( 'sha256', $idempotency_key );

		$result_option = 'miguel_order_idem_result_' . $key_hash;
		$lock_option = 'miguel_order_idem_lock_' . $key_hash;
		$order_record_option = self::ORDER_RECORD_PREFIX . $key_hash;

		$replay = $this->read_idempotent_result( $result_option, $payload_hash );
		if ( is_wp_error( $replay ) ) {
			return $replay;
		}
		if ( is_array( $replay ) ) {
			return $this->build_replay_response( $replay['order_id'] );
		}

		$lock_acquired = Miguel_Option_Lock::acquire( $lock_option );
		if ( ! $lock_acquired ) {
			$replay_after_lock_fail = $this->read_idempotent_result( $result_option, $payload_hash );
			if ( is_wp_error( $replay_after_lock_fail ) ) {
				return $replay_after_lock_fail;
			}
			if ( is_array( $replay_after_lock_fail ) ) {
				return $this->build_replay_response( $replay_after_lock_fail['order_id'] );
			}

			$stale_lock = Miguel_Option_Lock::stale_value( $lock_option, self::LOOKUP_LOCK_FRESH_SECONDS );
			if ( null !== $stale_lock ) {
				// The create holding the lock died. If it got as far as the order, answer with that order.
				$dead_creates_order = $this->find_order_created_with_key( $result_option, $order_record_option );
				if ( $dead_creates_order ) {
					Miguel_Option_Lock::release_if( $lock_option, $stale_lock );
					return $this->build_replay_response( $dead_creates_order->get_id() );
				}
				$lock_acquired = Miguel_Option_Lock::release_if( $lock_option, $stale_lock )
					&& Miguel_Option_Lock::acquire( $lock_option );
			}
		}
		if ( ! $lock_acquired ) {
			return new WP_Error(
				'idempotency.in_progress',
				esc_html__( 'Request with this idempotency key is currently being processed.', 'miguel' ),
				array( 'status' => 409 )
			);
		}

		try {
			// Suppress the WooCommerce -> Miguel sync-back for this order: Miguel already
			// owns it (it triggered this creation), so syncing it back would duplicate it.
			add_filter( 'miguel_suppress_order_sync', '__return_true' );
			// WooCommerce's e-mails of this order go out from Action Scheduler after the response.
			Miguel_Deferred_Emails::begin();

			$replay_after_lock = $this->read_idempotent_result( $result_option, $payload_hash );
			if ( is_wp_error( $replay_after_lock ) ) {
				return $replay_after_lock;
			}
			if ( is_array( $replay_after_lock ) ) {
				return $this->build_replay_response( $replay_after_lock['order_id'] );
			}

			$timing->begin( 'prepare' );
			$payload = $this->prepare_payload_for_wc_order( $payload );
			$timing->end( 'prepare' );
			if ( is_wp_error( $payload ) ) {
				Miguel::debug_log(
					'Order create aborted during payload preparation',
					array(
						'error_code' => $payload->get_error_code(),
						'error_message' => $payload->get_error_message(),
						'error_data' => $payload->get_error_data(),
					)
				);

				return $payload;
			}

			// The carrier plugin's meta goes in with the order itself: Shipmall exports the order
			// on a status change that happens while WooCommerce creates it.
			$pickup_point = Miguel_Pickup_Point::from_payload( $payload );
			if ( $pickup_point ) {
				foreach ( $pickup_point->order_meta() as $key => $value ) {
					$payload['meta_data'][] = array(
						'key' => $key,
						'value' => $value,
					);
				}

				$pickup_post_meta = $pickup_point->post_meta();
				if ( ! empty( $pickup_post_meta ) ) {
					// Fires in the data store's create(), before the order's status transition. The first
					// order created is this one; any other a hook creates during the save is not.
					$write_pickup_post_meta = function ( $new_order_id ) use ( $pickup_post_meta, &$write_pickup_post_meta ) {
						remove_action( 'woocommerce_new_order', $write_pickup_post_meta );
						foreach ( $pickup_post_meta as $key => $value ) {
							update_post_meta( $new_order_id, $key, $value );
						}
					};
					add_action( 'woocommerce_new_order', $write_pickup_post_meta );
				}
			}

			Miguel::debug_log(
				'Prepared WooCommerce order payload',
				array(
					'payment_method' => (string) ( $payload['payment_method'] ?? '' ),
					'status' => (string) ( $payload['status'] ?? '' ),
					'line_items_count' => isset( $payload['line_items'] ) && is_array( $payload['line_items'] ) ? count( $payload['line_items'] ) : 0,
					'shipping_lines_count' => isset( $payload['shipping_lines'] ) && is_array( $payload['shipping_lines'] ) ? count( $payload['shipping_lines'] ) : 0,
				)
			);

			$timing->begin( 'wc_create' );
			$response = $this->create_order_via_wc_controller( $payload, $coupon_codes );
			$timing->end( 'wc_create' );
			if ( is_wp_error( $response ) ) {
				Miguel::debug_log(
					'WooCommerce order controller returned error',
					array(
						'error_code' => $response->get_error_code(),
						'error_message' => $response->get_error_message(),
						'error_data' => $response->get_error_data(),
						'payload' => $payload,
					)
				);
				return $response;
			}

			$order_id = $this->extract_order_id( $response );
			if ( $order_id <= 0 ) {
				return new WP_Error(
					'order.creation_failed',
					esc_html__( 'Order was not created.', 'miguel' ),
					array( 'status' => 500 )
				);
			}

			$timing->begin( 'post_create' );
			update_option(
				$result_option,
				array(
					'order_id' => $order_id,
					'payload_hash' => $payload_hash,
					'created_at' => gmdate( 'c' ),
				),
				'no'
			);

			$order = wc_get_order( $order_id );
			if ( $order ) {
				$this->apply_miguel_inclusive_prices( $order, $payload );
				$order->update_meta_data( '_miguel_idempotency_key', $idempotency_key );
				$order->save_meta_data();
				// What a lookup finds the order by once its result is gone, without a query over all orders' meta.
				update_option(
					$order_record_option,
					array(
						'order_id' => $order_id,
						'created_at' => time(),
					),
					'no'
				);
				$this->add_miguel_order_note( $order, $order_note );

				if ( $pickup_point && empty( $pickup_point->order_meta() ) ) {
					Miguel::log(
						sprintf(
							'Order %1$s: pickup point of carrier "%2$s" was not passed to a carrier plugin (no matching active plugin, or the point has no id); it stays only in %3$s.',
							$order->get_order_number(),
							$pickup_point->carrier(),
							Miguel_Pickup_Point::META_KEY
						),
						'warning'
					);
				}
			}

			$emails_queued = false;
			if ( $send_emails && $order ) {
				$emails_queued = $this->queue_order_email_dispatch( $order->get_id(), $email_template );
			}

			$timing->end( 'post_create' );

			$data = $this->extract_response_data( $response );
			$data['idempotent_replay'] = false;
			$data['debug_log_path'] = Miguel::get_debug_log_path();
			$data['emails_requested'] = $send_emails;
			$data['emails_dispatched'] = false;
			$data['emails_queued'] = $emails_queued;
			$data['email_template'] = $email_template;

			Miguel::debug_log(
				'WooCommerce order created successfully',
				array(
					'order_id' => $order_id,
					'idempotency_key' => $idempotency_key,
					'emails_requested' => $send_emails,
					'emails_dispatched' => false,
					'emails_queued' => $emails_queued,
					'email_template' => $email_template,
					'order_status' => (string) ( $data['status'] ?? '' ),
					'order_total' => (string) ( $data['total'] ?? '' ),
					'line_items_count' => isset( $data['line_items'] ) && is_array( $data['line_items'] ) ? count( $data['line_items'] ) : 0,
				)
			);

			return new WP_REST_Response( $data, 201 );
		} finally {
			if ( isset( $write_pickup_post_meta ) ) {
				remove_action( 'woocommerce_new_order', $write_pickup_post_meta );
			}
			remove_filter( 'miguel_suppress_order_sync', '__return_true' );
			Miguel_Deferred_Emails::end();
			delete_option( $lock_option );
		}
	}

	/**
	 * The order Miguel created with an idempotency key, without creating one. Miguel asks this when its create
	 * request got no answer: a repeated create would make the order it wants to know about.
	 *
	 * 200 with the order, 409 while a create with the key is still running, 404 when the shop has no such order.
	 *
	 * @param WP_REST_Request $request REST request with `idempotency_key` (query) or the Idempotency-Key header.
	 * @return WP_REST_Response|WP_Error
	 */
	public function lookup_order( $request ) {
		$params = $request->get_query_params();
		$idempotency_key = $this->get_idempotency_key( $request, is_array( $params ) ? $params : array() );
		if ( '' === $idempotency_key ) {
			$idempotency_key = sanitize_text_field( trim( (string) $request->get_param( 'idempotency_key' ) ) );
		}
		if ( '' === $idempotency_key ) {
			return new WP_Error(
				'idempotency.key_required',
				esc_html__( 'Idempotency key is required.', 'miguel' ),
				array( 'status' => 400 )
			);
		}

		$key_hash = hash( 'sha256', $idempotency_key );
		$order = $this->find_order_created_with_key( 'miguel_order_idem_result_' . $key_hash, self::ORDER_RECORD_PREFIX . $key_hash );
		if ( $order ) {
			$created = $order->get_date_created();

			return new WP_REST_Response(
				array(
					'id' => $order->get_id(),
					'status' => $order->get_status(),
					'date_created_gmt' => $created ? gmdate( 'Y-m-d\TH:i:s', $created->getTimestamp() ) : null,
				),
				200
			);
		}

		$locked_at = (int) get_option( 'miguel_order_idem_lock_' . $key_hash, 0 );
		if ( $locked_at > 0 && time() - $locked_at < self::LOOKUP_LOCK_FRESH_SECONDS ) {
			return new WP_Error(
				'idempotency.in_progress',
				esc_html__( 'Request with this idempotency key is currently being processed.', 'miguel' ),
				array( 'status' => 409 )
			);
		}

		return new WP_Error(
			'order.not_found',
			esc_html__( 'No order was created with this idempotency key.', 'miguel' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * The order created with a key: by the create's stored result, else by the key-to-order record it wrote with
	 * the order's key meta.
	 *
	 * @param string $result_option       Option holding the create's result.
	 * @param string $order_record_option Option holding the key's order record.
	 * @return WC_Order|null
	 */
	private function find_order_created_with_key( $result_option, $order_record_option ) {
		foreach ( array( $result_option, $order_record_option ) as $option ) {
			$stored = get_option( $option, false );
			if ( is_array( $stored ) && ! empty( $stored['order_id'] ) ) {
				$order = wc_get_order( absint( $stored['order_id'] ) );
				if ( $order ) {
					return $order;
				}
			}
		}

		return null;
	}

	/**
	 * Create order using official WooCommerce REST Orders controller.
	 *
	 * Coupons do not go through the controller's coupon_lines: it applies them with
	 * WC_Order::apply_coupon(), which discounts lines Miguel has already priced. They are added
	 * to the order before its first save instead, with a discount of 0, so the line totals stay
	 * as Miguel sent them and WooCommerce's status hook (wc_update_coupon_usage_counts) counts
	 * their use. A coupon added after the controller would never be counted: that hook records
	 * the order as counted the first time it runs, coupons or not.
	 *
	 * @param array    $payload Request body, without coupon_lines.
	 * @param string[] $coupon_codes Coupon codes to put on the order.
	 * @return WP_REST_Response|WP_Error
	 */
	private function create_order_via_wc_controller( $payload, $coupon_codes = array() ) {
		if ( ! class_exists( 'WC_REST_Orders_Controller' ) ) {
			return new WP_Error(
				'order.rest_unavailable',
				esc_html__( 'WooCommerce REST Orders controller is unavailable.', 'miguel' ),
				array( 'status' => 500 )
			);
		}

		$controller = new WC_REST_Orders_Controller();
		$wc_request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$wc_request->set_body_params( $payload );
		if ( method_exists( $wc_request, 'set_json_params' ) ) {
			$wc_request->set_json_params( $payload );
		}

		if ( empty( $coupon_codes ) ) {
			return $controller->create_item( $wc_request );
		}

		$add_coupons = function ( $order ) use ( $coupon_codes ) {
			if ( ! $order instanceof WC_Order ) {
				return $order;
			}

			foreach ( $coupon_codes as $coupon_code ) {
				$item = new WC_Order_Item_Coupon();
				$item->set_code( $coupon_code );
				$item->set_discount( 0 );
				$item->set_discount_tax( 0 );
				$order->add_item( $item );
			}

			return $order;
		};

		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', $add_coupons );
		try {
			return $controller->create_item( $wc_request );
		} finally {
			remove_filter( 'woocommerce_rest_pre_insert_shop_order_object', $add_coupons );
		}
	}

	/**
	 * Miguel sends the customer-facing gross price. WooCommerce's REST controller
	 * treats an explicitly supplied line total as tax-exclusive, so its normal
	 * calculation would otherwise add the shop's VAT on top of that amount.
	 *
	 * Split explicit Miguel totals using the target shop's tax rules instead. The
	 * order then retains Miguel's grand total while WooCommerce stores its native
	 * net prices, tax rows, and tax amounts.
	 *
	 * @param WC_Order $order Newly-created WooCommerce order.
	 * @param array    $payload Prepared Miguel request payload.
	 * @return void
	 */
	private function apply_miguel_inclusive_prices( $order, $payload ) {
		if ( ! wc_tax_enabled() || empty( $payload['line_items'] ) || ! is_array( $payload['line_items'] ) ) {
			return;
		}

		$location   = $order->get_taxable_location();
		$order_items = array_values( $order->get_items( 'line_item' ) );
		$changed     = false;

		foreach ( $payload['line_items'] as $index => $payload_item ) {
			if ( ! isset( $order_items[ $index ] ) || ! $this->has_explicit_miguel_total( $payload_item ) ) {
				continue;
			}

			$this->apply_inclusive_total_to_item(
				$order_items[ $index ],
				$payload_item,
				$location,
				$order_items[ $index ]->get_tax_class()
			);
			$changed = true;
		}

		if ( ! empty( $payload['shipping_lines'] ) && is_array( $payload['shipping_lines'] ) ) {
			$shipping_items     = array_values( $order->get_items( 'shipping' ) );
			$shipping_tax_class = $this->get_shipping_tax_class( $order );

			if ( false !== $shipping_tax_class ) {
				foreach ( $payload['shipping_lines'] as $index => $payload_shipping ) {
					if ( ! isset( $shipping_items[ $index ] ) || ! $this->has_explicit_miguel_total( $payload_shipping ) ) {
						continue;
					}

					$this->apply_inclusive_total_to_shipping_item(
						$shipping_items[ $index ],
						(float) $payload_shipping['total'],
						$location,
						$shipping_tax_class
					);
					$changed = true;
				}
			}
		}

		if ( ! $changed ) {
			return;
		}

		$order->set_prices_include_tax( true );
		$order->update_taxes();
		$order->calculate_totals( false );
	}

	/**
	 * Whether a payload item carries a concrete total whose source is Miguel.
	 *
	 * @param mixed $payload_item One line or shipping item from the payload.
	 * @return bool
	 */
	private function has_explicit_miguel_total( $payload_item ) {
		return is_array( $payload_item )
			&& array_key_exists( 'total', $payload_item )
			&& is_numeric( $payload_item['total'] );
	}

	/**
	 * Convert a gross Miguel item total into WooCommerce's native net amount and
	 * tax map, using the tax class and location selected by the target shop.
	 *
	 * @param WC_Order_Item $order_item WooCommerce line item.
	 * @param array         $payload_item Corresponding Miguel payload item.
	 * @param array         $location WooCommerce taxable location.
	 * @param string        $tax_class WooCommerce tax class.
	 * @return void
	 */
	private function apply_inclusive_total_to_item( $order_item, $payload_item, $location, $tax_class ) {
		$tax_rates = WC_Tax::find_rates( array_merge( $location, array( 'tax_class' => $tax_class ) ) );

		$gross_total = (float) $payload_item['total'];
		$total_taxes = WC_Tax::calc_inclusive_tax( $gross_total, $tax_rates );
		$order_item->set_total( $gross_total - array_sum( $total_taxes ) );

		$gross_subtotal = array_key_exists( 'subtotal', $payload_item ) && is_numeric( $payload_item['subtotal'] )
			? (float) $payload_item['subtotal']
			: $gross_total;
		$subtotal_taxes = WC_Tax::calc_inclusive_tax( $gross_subtotal, $tax_rates );
		$order_item->set_subtotal( $gross_subtotal - array_sum( $subtotal_taxes ) );
		$order_item->set_taxes(
			array(
				'total'    => $total_taxes,
				'subtotal' => $subtotal_taxes,
			)
		);
	}

	/**
	 * Apply a gross shipping price from Miguel using WooCommerce's selected
	 * shipping tax class.
	 *
	 * @param WC_Order_Item_Shipping $shipping_item WooCommerce shipping item.
	 * @param float                  $gross_total Miguel customer-facing shipping price.
	 * @param array                  $location WooCommerce taxable location.
	 * @param string                 $tax_class WooCommerce shipping tax class.
	 * @return void
	 */
	private function apply_inclusive_total_to_shipping_item( $shipping_item, $gross_total, $location, $tax_class ) {
		$tax_rates = WC_Tax::find_rates( array_merge( $location, array( 'tax_class' => $tax_class ) ) );
		$taxes     = WC_Tax::calc_inclusive_tax( $gross_total, $tax_rates );

		$shipping_item->set_total( $gross_total - array_sum( $taxes ) );
		$shipping_item->set_taxes( array( 'total' => $taxes ) );
	}

	/**
	 * Read the shipping class with the same inheritance rules WooCommerce uses
	 * while calculating an order's own shipping taxes.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string|false
	 */
	private function get_shipping_tax_class( $order ) {
		$shipping_tax_class = get_option( 'woocommerce_shipping_tax_class' );

		if ( 'inherit' !== $shipping_tax_class ) {
			return $shipping_tax_class;
		}

		$classes = array_intersect(
			array_merge( array( '' ), WC_Tax::get_tax_class_slugs() ),
			$order->get_items_tax_classes()
		);

		return count( $classes ) ? current( $classes ) : false;
	}

	/**
	 * Return idempotent result if already created.
	 *
	 * @param string $result_option Option name with result.
	 * @param string $payload_hash Current payload hash.
	 * @return array|false|WP_Error
	 */
	private function read_idempotent_result( $result_option, $payload_hash ) {
		$stored = get_option( $result_option, false );
		if ( ! is_array( $stored ) || empty( $stored['order_id'] ) ) {
			return false;
		}

		$stored_hash = (string) ( $stored['payload_hash'] ?? '' );
		if ( '' !== $stored_hash && ! hash_equals( $stored_hash, $payload_hash ) ) {
			return new WP_Error(
				'idempotency.payload_mismatch',
				esc_html__( 'Idempotency key was already used with different payload.', 'miguel' ),
				array( 'status' => 409 )
			);
		}

		$order_id = absint( $stored['order_id'] );
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			delete_option( $result_option );
			return false;
		}

		return array(
			'order_id' => $order_id,
		);
	}

	/**
	 * Build replay response for existing order.
	 *
	 * @param int $order_id Order ID.
	 * @return WP_REST_Response
	 */
	private function build_replay_response( $order_id ) {
		$order = wc_get_order( $order_id );

		return new WP_REST_Response(
			array(
				'id' => $order_id,
				'status' => $order ? $order->get_status() : 'unknown',
				'idempotent_replay' => true,
			),
			200
		);
	}

	/**
	 * Extract order ID from WC REST response.
	 *
	 * @param WP_REST_Response $response Controller response.
	 * @return int
	 */
	private function extract_order_id( $response ) {
		if ( ! ( $response instanceof WP_REST_Response ) ) {
			return 0;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) || empty( $data['id'] ) ) {
			return 0;
		}

		return absint( $data['id'] );
	}

	/**
	 * Extract response data from WC response.
	 *
	 * @param WP_REST_Response $response Controller response.
	 * @return array
	 */
	private function extract_response_data( $response ) {
		if ( ! ( $response instanceof WP_REST_Response ) ) {
			return array();
		}

		$data = $response->get_data();
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Resolve productCode values in line items before passing payload to WooCommerce.
	 *
	 * @param array $payload Request body.
	 * @return array|WP_Error
	 */
	private function prepare_payload_for_wc_order( $payload ) {
		unset( $payload['send_emails'], $payload['send_email'], $payload['email_template'], $payload['order_note'], $payload['coupon_lines'] );
		$payload = $this->prepare_customer_id_for_wc_order( $payload );
		$payload = $this->prepare_payment_method_title_for_wc_order( $payload );

		if ( ! array_key_exists( 'line_items', $payload ) ) {
			return $this->build_line_item_error(
				'line_items.required',
				esc_html__( 'Order line_items array is required.', 'miguel' ),
				array()
			);
		}

		if ( ! is_array( $payload['line_items'] ) ) {
			return $this->build_line_item_error(
				'line_items.invalid_structure',
				esc_html__( 'Order line_items must be an array.', 'miguel' ),
				array(
					'line_items' => $payload['line_items'],
				)
			);
		}

		if ( empty( $payload['line_items'] ) ) {
			return $this->build_line_item_error(
				'line_items.empty',
				esc_html__( 'Order must contain at least one line item.', 'miguel' ),
				array()
			);
		}

		foreach ( $payload['line_items'] as $index => $line_item ) {
			$prepared_line_item = $this->prepare_line_item_for_wc_order( $line_item, $index );
			if ( is_wp_error( $prepared_line_item ) ) {
				return $prepared_line_item;
			}

			$payload['line_items'][ $index ] = $prepared_line_item;
		}

		return $this->prepare_shipping_for_wc_order( $payload );
	}

	/**
	 * Resolve the order customer from an explicit customer_id or the payload user_email.
	 *
	 * If customer_id is invalid, missing or of a user with another e-mail, the payload falls back to an existing
	 * user matched by user_email. If no matching user exists, the order remains a guest order.
	 *
	 * @param array $payload Request payload.
	 * @return array
	 */
	private function prepare_customer_id_for_wc_order( $payload ) {
		$resolved_customer_id = 0;
		$customer_id_provided = array_key_exists( 'customer_id', $payload );
		$original_customer_id = $customer_id_provided ? $payload['customer_id'] : null;

		if ( $customer_id_provided ) {
			// Whole numbers only: absint() would cut an app user's id ("01a2bb35-...") to another user's (1).
			$customer_id = ctype_digit( (string) $original_customer_id ) ? absint( $original_customer_id ) : 0;
			if ( $customer_id > 0 ) {
				$customer = get_user_by( 'id', $customer_id );
				$email    = $this->get_user_email_from_payload( $payload );
				if ( $customer && ( '' === $email || 0 === strcasecmp( $email, $customer->user_email ) ) ) {
					$resolved_customer_id = (int) $customer->ID;
				}
			}
		}

		if ( $resolved_customer_id <= 0 ) {
			$user_email = $this->get_user_email_from_payload( $payload );
			if ( '' !== $user_email ) {
				$customer = get_user_by( 'email', $user_email );
				if ( $customer ) {
					$resolved_customer_id = (int) $customer->ID;
				}
			}
		}

		if ( $resolved_customer_id > 0 ) {
			$payload['customer_id'] = $resolved_customer_id;
			Miguel::debug_log(
				'Resolved order customer_id for WooCommerce order payload',
				array(
					'provided_customer_id' => $original_customer_id,
					'resolved_customer_id' => $resolved_customer_id,
					'user_email' => $this->get_user_email_from_payload( $payload ),
				)
			);
		} else {
			unset( $payload['customer_id'] );
		}

		return $payload;
	}

	/**
	 * Name the Miguel payment method on an order that does not name it itself.
	 *
	 * WooCommerce stores payment_method_title as sent, and emails, the order list and exports
	 * print the stored value, so an order Miguel creates without a title would show none. A
	 * title in the payload is kept, so Miguel can still word it per app.
	 *
	 * @param array $payload Request payload.
	 * @return array
	 */
	private function prepare_payment_method_title_for_wc_order( $payload ) {
		if ( Miguel_Payment_Gateway::ID !== (string) ( $payload['payment_method'] ?? '' ) ) {
			return $payload;
		}

		$title = $payload['payment_method_title'] ?? '';
		if ( is_string( $title ) && '' !== trim( $title ) ) {
			return $payload;
		}

		$gateways = WC()->payment_gateways()->payment_gateways();

		$payload['payment_method_title'] = isset( $gateways[ Miguel_Payment_Gateway::ID ] )
			? $gateways[ Miguel_Payment_Gateway::ID ]->get_title()
			: __( 'Miguel', 'miguel' );

		return $payload;
	}

	/**
	 * Extract the order user email from the request payload.
	 *
	 * @param array $payload Request payload.
	 * @return string
	 */
	private function get_user_email_from_payload( $payload ) {
		if ( ! isset( $payload['user_email'] ) ) {
			return '';
		}

		$email = sanitize_email( trim( (string) $payload['user_email'] ) );
		return is_email( $email ) ? $email : '';
	}

	/**
	 * Extract the order note Miguel sent, sanitized like post content.
	 *
	 * Read from the payload as sent, before prepare_payload_for_wc_order() strips it.
	 *
	 * @param array $payload Request payload.
	 * @return string Sanitized note, or '' when there is none.
	 */
	private function get_order_note_from_payload( $payload ) {
		if ( ! isset( $payload['order_note'] ) || ! is_string( $payload['order_note'] ) ) {
			return '';
		}

		return trim( wp_kses_post( $payload['order_note'] ) );
	}

	/**
	 * Record Miguel's note on the order as a private note.
	 *
	 * The order already exists at this point, so a note WooCommerce refuses is logged
	 * rather than reported: failing the request would make Miguel retry an order that
	 * was created.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param string   $note Sanitized note text.
	 * @return void
	 */
	private function add_miguel_order_note( $order, $note ) {
		if ( '' === $note ) {
			return;
		}

		if ( ! $order->add_order_note( $note ) ) {
			Miguel::debug_log(
				'Failed to add Miguel order note',
				array(
					'order_id' => $order->get_id(),
					'order_note_length' => strlen( $note ),
				)
			);
		}
	}

	/**
	 * Prepare one line item for WooCommerce order creation.
	 *
	 * @param mixed $line_item Line item payload.
	 * @param int   $index Line item index.
	 * @return array|mixed|WP_Error
	 */
	private function prepare_line_item_for_wc_order( $line_item, $index ) {
		if ( ! is_array( $line_item ) ) {
			return $this->build_line_item_error(
				'line_item.invalid_structure',
				esc_html__( 'Each line item must be an object.', 'miguel' ),
				array(
					'line_item_index' => $index,
					'line_item' => $line_item,
				)
			);
		}

		if ( ! array_key_exists( 'quantity', $line_item ) ) {
			return $this->build_line_item_error(
				'line_item.quantity_required',
				esc_html__( 'Line item quantity is required.', 'miguel' ),
				array(
					'line_item_index' => $index,
					'line_item' => $line_item,
				)
			);
		}

		if ( ! $this->is_valid_positive_integer_quantity( $line_item['quantity'] ) ) {
			return $this->build_line_item_error(
				'line_item.invalid_quantity',
				esc_html__( 'Line item quantity must be a positive integer.', 'miguel' ),
				array(
					'line_item_index' => $index,
					'quantity' => $line_item['quantity'],
					'line_item' => $line_item,
				)
			);
		}

		$original_line_item = $line_item;
		$product_code = $this->get_line_item_product_code( $line_item );
		$product_id = absint( $line_item['product_id'] ?? 0 );

		if ( $product_id > 0 ) {
			if ( '' !== $product_code ) {
				$resolved_product = $this->resolver->resolve_product_code( $product_code );
				if ( is_wp_error( $resolved_product ) ) {
					Miguel::debug_log(
						'Failed to resolve line item productCode while validating product reference conflict',
						array(
							'line_item_index' => $index,
							'product_code' => $product_code,
							'product_id' => $product_id,
							'error_code' => $resolved_product->get_error_code(),
							'error_message' => $resolved_product->get_error_message(),
							'error_data' => $resolved_product->get_error_data(),
						)
					);

					return $resolved_product;
				}

				if ( (int) $resolved_product['product_id'] !== $product_id ) {
					return $this->build_line_item_error(
						'line_item.product_reference_conflict',
						esc_html__( 'Line item product_id and product_code refer to different products.', 'miguel' ),
						array(
							'line_item_index' => $index,
							'product_id' => $product_id,
							'product_code' => $product_code,
							'resolved_product_id' => $resolved_product['product_id'],
							'candidate_ids' => $resolved_product['product_ids'],
							'line_item' => $original_line_item,
						)
					);
				}

				Miguel::debug_log(
					'Line item contains matching product_id and product_code, keeping provided ID',
					array(
						'line_item_index' => $index,
						'product_code' => $product_code,
						'product_id' => $product_id,
						'resolved_product_id' => $resolved_product['product_id'],
					)
				);
			}

			unset( $line_item['productCode'], $line_item['product_code'] );
			return $line_item;
		}

		if ( '' === $product_code ) {
			return $this->build_line_item_error(
				'line_item.product_reference_required',
				esc_html__( 'Line item must include product_id or product_code.', 'miguel' ),
				array(
					'line_item_index' => $index,
					'line_item' => $line_item,
				)
			);
		}

		$resolved_product = $this->resolver->resolve_product_code( $product_code );
		if ( is_wp_error( $resolved_product ) ) {
			Miguel::debug_log(
				'Failed to resolve line item productCode',
				array(
					'line_item_index' => $index,
					'product_code' => $product_code,
					'error_code' => $resolved_product->get_error_code(),
					'error_message' => $resolved_product->get_error_message(),
					'error_data' => $resolved_product->get_error_data(),
				)
			);

			return $resolved_product;
		}

		$line_item['product_id'] = $resolved_product['product_id'];
		unset( $line_item['productCode'], $line_item['product_code'] );

		Miguel::debug_log(
			'Resolved line item productCode to product_id',
			array(
				'line_item_index' => $index,
				'original_line_item' => $original_line_item,
				'product_code' => $product_code,
				'product_id' => $resolved_product['product_id'],
				'candidate_ids' => $resolved_product['product_ids'],
				'is_unique' => $resolved_product['is_unique'],
				'prepared_line_item' => $line_item,
			)
		);

		return $line_item;
	}

	/**
	 * Determine whether at least one line item of the order has to be delivered.
	 *
	 * An item needs delivery when its product needs shipping and is not downloadable. The
	 * downloadable test catches an e-book whose "virtual" box nobody ticked: it has nothing to
	 * deliver either. A product that cannot be loaded counts as needing delivery, which keeps
	 * the stricter validation and leaves WooCommerce to reject the unknown product itself.
	 *
	 * @param array $line_items Prepared line items, each carrying a product_id.
	 * @return bool
	 */
	private function order_needs_delivery( $line_items ) {
		foreach ( $line_items as $line_item ) {
			$variation_id = absint( $line_item['variation_id'] ?? 0 );
			$product      = wc_get_product( $variation_id > 0 ? $variation_id : absint( $line_item['product_id'] ?? 0 ) );

			if ( ! $product || ( $product->needs_shipping() && ! $product->is_downloadable() ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether every shipping line is free: no total, an empty total, or a total of zero.
	 *
	 * A total that is not a number counts as a cost, so a malformed line is kept for
	 * WooCommerce to judge rather than silently dropped.
	 *
	 * @param array $shipping_lines Shipping lines from the payload.
	 * @return bool
	 */
	private function shipping_lines_are_free( $shipping_lines ) {
		foreach ( $shipping_lines as $shipping_line ) {
			$total = is_array( $shipping_line ) ? ( $shipping_line['total'] ?? '' ) : '';
			if ( '' === $total ) {
				continue;
			}

			if ( ! is_numeric( $total ) || 0.0 !== (float) $total ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Require shipping on an order that has something to deliver, and drop it from one that does not.
	 *
	 * A digital-only order loses its shipping address and shipping lines when every line is free,
	 * so WooCommerce stores no shipping and shows no address. A line with a cost is kept, address
	 * and all: dropping it would take the order total away from what the customer paid.
	 *
	 * @param array $payload Request payload with prepared line items.
	 * @return array|WP_Error
	 */
	private function prepare_shipping_for_wc_order( $payload ) {
		if ( $this->order_needs_delivery( $payload['line_items'] ) ) {
			if ( ! array_key_exists( 'shipping', $payload ) || ! is_array( $payload['shipping'] ) || empty( $payload['shipping'] ) ) {
				return $this->build_order_payload_error(
					'order.shipping_required',
					esc_html__( 'Order shipping object is required.', 'miguel' ),
					array( 'field' => 'shipping' )
				);
			}

			if ( ! array_key_exists( 'shipping_lines', $payload ) || ! is_array( $payload['shipping_lines'] ) || empty( $payload['shipping_lines'] ) ) {
				return $this->build_order_payload_error(
					'order.shipping_lines_required',
					esc_html__( 'Order shipping_lines array is required.', 'miguel' ),
					array( 'field' => 'shipping_lines' )
				);
			}

			return $payload;
		}

		$shipping_lines = isset( $payload['shipping_lines'] ) && is_array( $payload['shipping_lines'] ) ? $payload['shipping_lines'] : array();

		if ( ! $this->shipping_lines_are_free( $shipping_lines ) ) {
			Miguel::debug_log(
				'Kept shipping on a digital-only order because a shipping line has a cost',
				array(
					'shipping_line_totals' => array_column( $shipping_lines, 'total' ),
				)
			);

			return $payload;
		}

		unset( $payload['shipping'], $payload['shipping_lines'] );

		Miguel::debug_log(
			'Dropped shipping from a digital-only order',
			array(
				'shipping_lines_dropped' => count( $shipping_lines ),
			)
		);

		return $payload;
	}

	/**
	 * Build a normalized line item validation error and log it.
	 *
	 * @param string $code Error code.
	 * @param string $message Error message.
	 * @param array  $data Error data.
	 * @return WP_Error
	 */
	private function build_line_item_error( $code, $message, $data ) {
		$error = new WP_Error(
			$code,
			$message,
			array_merge(
				array(
					'status' => 409,
				),
				is_array( $data ) ? $data : array()
			)
		);

		Miguel::debug_log(
			'Order payload validation failed',
			array(
				'error_code' => $error->get_error_code(),
				'error_message' => $error->get_error_message(),
				'error_data' => $error->get_error_data(),
			)
		);

		return $error;
	}

	/**
	 * Validate the top-level fields that do not depend on the line items.
	 *
	 * Shipping is validated later, in prepare_shipping_for_wc_order(), once the line items are
	 * resolved and it is known whether the order has anything to deliver.
	 *
	 * @param array $payload Request payload.
	 * @return true|WP_Error
	 */
	private function validate_required_order_fields( $payload ) {
		$email_template = $this->get_requested_email_template( $payload );
		if ( null !== $email_template && ! in_array( $email_template, $this->get_supported_email_templates(), true ) ) {
			return $this->build_order_payload_error(
				'order.email_template_invalid',
				esc_html__( 'Order email_template must be one of the supported WooCommerce email template identifiers.', 'miguel' ),
				array(
					'field' => 'email_template',
					'email_template' => $email_template,
					'allowed_values' => $this->get_supported_email_templates(),
				)
			);
		}

		if ( array_key_exists( 'order_note', $payload ) && null !== $payload['order_note'] && ! is_string( $payload['order_note'] ) ) {
			return $this->build_order_payload_error(
				'order.order_note_invalid',
				esc_html__( 'Order order_note must be a string.', 'miguel' ),
				array( 'field' => 'order_note' )
			);
		}

		if ( ! array_key_exists( 'payment_method', $payload ) || '' === trim( (string) $payload['payment_method'] ) ) {
			return $this->build_order_payload_error(
				'order.payment_method_required',
				esc_html__( 'Order payment_method is required.', 'miguel' ),
				array( 'field' => 'payment_method' )
			);
		}

		if ( ! array_key_exists( 'billing', $payload ) || ! is_array( $payload['billing'] ) || empty( $payload['billing'] ) ) {
			return $this->build_order_payload_error(
				'order.billing_required',
				esc_html__( 'Order billing object is required.', 'miguel' ),
				array( 'field' => 'billing' )
			);
		}

		return true;
	}

	/**
	 * The coupon codes in the payload's coupon_lines, each once.
	 *
	 * The codes are not validated against the shop: Miguel previews a coupon through
	 * POST /coupons/preview before it places the order, and an order the customer has already
	 * paid for is not refused over its coupon.
	 *
	 * @param array $payload Request payload.
	 * @return string[]|WP_Error
	 */
	private function get_coupon_codes_from_payload( $payload ) {
		if ( ! isset( $payload['coupon_lines'] ) ) {
			return array();
		}

		$invalid = $this->build_order_payload_error(
			'order.coupon_lines_invalid',
			esc_html__( 'Order coupon_lines must be an array of objects, each with a coupon code.', 'miguel' ),
			array( 'field' => 'coupon_lines' )
		);

		if ( ! is_array( $payload['coupon_lines'] ) ) {
			return $invalid;
		}

		$coupon_codes = array();
		foreach ( $payload['coupon_lines'] as $coupon_line ) {
			$code = is_array( $coupon_line ) && isset( $coupon_line['code'] ) && is_string( $coupon_line['code'] ) ? wc_format_coupon_code( wc_clean( $coupon_line['code'] ) ) : '';
			if ( '' === $code ) {
				return $invalid;
			}

			$coupon_codes[] = $code;
		}

		return array_values( array_unique( $coupon_codes ) );
	}

	/**
	 * Build a normalized top-level order payload error and log it.
	 *
	 * @param string $code Error code.
	 * @param string $message Error message.
	 * @param array  $data Error data.
	 * @return WP_Error
	 */
	private function build_order_payload_error( $code, $message, $data ) {
		$error = new WP_Error(
			$code,
			$message,
			array_merge(
				array(
					'status' => 409,
				),
				is_array( $data ) ? $data : array()
			)
		);

		Miguel::debug_log(
			'Order top-level payload validation failed',
			array(
				'error_code' => $error->get_error_code(),
				'error_message' => $error->get_error_message(),
				'error_data' => $error->get_error_data(),
			)
		);

		return $error;
	}

	/**
	 * Determine whether quantity is a positive integer value.
	 *
	 * @param mixed $quantity Line item quantity.
	 * @return bool
	 */
	private function is_valid_positive_integer_quantity( $quantity ) {
		if ( is_int( $quantity ) ) {
			return $quantity > 0;
		}

		if ( is_string( $quantity ) ) {
			$quantity = trim( $quantity );
			return '' !== $quantity && preg_match( '/^\d+$/', $quantity ) && intval( $quantity ) > 0;
		}

		return false;
	}

	/**
	 * Extract supported product code key from line item.
	 *
	 * @param array $line_item Line item payload.
	 * @return string
	 */
	private function get_line_item_product_code( $line_item ) {
		if ( isset( $line_item['productCode'] ) ) {
			return sanitize_text_field( trim( (string) $line_item['productCode'] ) );
		}

		if ( isset( $line_item['product_code'] ) ) {
			return sanitize_text_field( trim( (string) $line_item['product_code'] ) );
		}

		return '';
	}

	/**
	 * Extract idempotency key from header/body.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @param array $payload Body payload.
	 * @return string
	 */
	private function get_idempotency_key( $request, $payload ) {
		$key = (string) $request->get_header( 'idempotency-key' );

		if ( '' === $key ) {
			$key = (string) $request->get_header( 'x-idempotency-key' );
		}

		if ( '' === $key && isset( $payload['idempotency_key'] ) ) {
			$key = (string) $payload['idempotency_key'];
		}

		return sanitize_text_field( trim( $key ) );
	}

	/**
	 * Normalize payload for deterministic hashing.
	 *
	 * @param mixed $value Data to normalize.
	 * @return mixed
	 */
	private function normalize_for_hash( $value ) {
		if ( is_array( $value ) ) {
			$is_assoc = array_keys( $value ) !== range( 0, count( $value ) - 1 );

			if ( $is_assoc ) {
				ksort( $value );
			}

			foreach ( $value as $key => $nested_value ) {
				$value[ $key ] = $this->normalize_for_hash( $nested_value );
			}
		}

		return $value;
	}

	/**
	 * Determine whether order emails should be sent after creation.
	 *
	 * @param array $payload Request payload.
	 * @return bool
	 */
	private function should_send_order_emails( $payload ) {
		if ( ! is_array( $payload ) ) {
			return false;
		}

		if ( null !== $this->get_requested_email_template( $payload ) ) {
			return true;
		}

		if ( array_key_exists( 'send_emails', $payload ) ) {
			return $this->normalize_boolean_flag( $payload['send_emails'] );
		}

		if ( array_key_exists( 'send_email', $payload ) ) {
			return $this->normalize_boolean_flag( $payload['send_email'] );
		}

		return false;
	}

	/**
	 * Extract requested email template identifier from the payload.
	 *
	 * @param array $payload Request payload.
	 * @return string|null
	 */
	private function get_requested_email_template( $payload ) {
		if ( ! is_array( $payload ) || ! array_key_exists( 'email_template', $payload ) ) {
			return null;
		}

		$template = sanitize_key( trim( (string) $payload['email_template'] ) );

		return '' === $template ? null : $template;
	}

	/**
	 * Return the list of supported explicit email templates.
	 *
	 * @return array
	 */
	private function get_supported_email_templates() {
		return array(
			'new_order',
			'customer_invoice',
			'customer_on_hold_order',
			'customer_processing_order',
			'customer_completed_order',
			'customer_failed_order',
		);
	}

	/**
	 * Normalize an incoming boolean-like value.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private function normalize_boolean_flag( $value ) {
		if ( function_exists( 'rest_sanitize_boolean' ) ) {
			return rest_sanitize_boolean( $value );
		}

		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes', 'on' ), true );
		}

		return 1 === $value;
	}

	/**
	 * Queue WooCommerce order email dispatch in the background.
	 *
	 * @param int         $order_id WooCommerce order ID.
	 * @param string|null $email_template Optional explicit email template identifier.
	 * @return bool
	 */
	private function queue_order_email_dispatch( $order_id, $email_template = null ) {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 ) {
			return false;
		}

		$args = array(
			'order_id' => $order_id,
			'email_template' => null !== $email_template ? sanitize_key( (string) $email_template ) : null,
		);

		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::ASYNC_EMAIL_DISPATCH_ACTION, $args, 'miguel' ) ) {
			Miguel::debug_log(
				'Skipped enqueueing duplicate asynchronous order email dispatch',
				array(
					'order_id' => $order_id,
					'email_template' => $args['email_template'],
				)
			);

			return true;
		}

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			$action_id = as_enqueue_async_action( self::ASYNC_EMAIL_DISPATCH_ACTION, $args, 'miguel', false );
			if ( is_int( $action_id ) && $action_id > 0 ) {
				Miguel::debug_log(
					'Queued asynchronous order email dispatch via Action Scheduler',
					array(
						'action_id' => $action_id,
						'order_id' => $order_id,
						'email_template' => $args['email_template'],
					)
				);

				return true;
			}
		}

		$scheduled = wp_schedule_single_event( time(), self::ASYNC_EMAIL_DISPATCH_ACTION, array( $order_id, $args['email_template'] ) );
		if ( false === $scheduled ) {
			Miguel::debug_log(
				'Failed to schedule asynchronous order email dispatch',
				array(
					'order_id' => $order_id,
					'email_template' => $args['email_template'],
				)
			);

			return false;
		}

		Miguel::debug_log(
			'Queued asynchronous order email dispatch via WP-Cron fallback',
			array(
				'order_id' => $order_id,
				'email_template' => $args['email_template'],
			)
		);

		return true;
	}

	/**
	 * Handle asynchronous order email dispatch.
	 *
	 * @param int         $order_id WooCommerce order ID.
	 * @param string|null $email_template Optional explicit email template identifier.
	 * @return void
	 */
	public function handle_async_order_email_dispatch( $order_id, $email_template = null ) {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			Miguel::debug_log(
				'Asynchronous order email dispatch skipped because order no longer exists',
				array(
					'order_id' => $order_id,
				)
			);

			return;
		}

		$template = null;
		if ( is_string( $email_template ) && '' !== trim( $email_template ) ) {
			$template = sanitize_key( $email_template );
		}

		$this->dispatch_order_emails( $order, $template );
	}

	/**
	 * Dispatch standard WooCommerce emails for a newly created order.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return bool True when at least one dispatch path was attempted.
	 */
	private function dispatch_order_emails( $order, $email_template = null ) {
		if ( ! $order || ! function_exists( 'WC' ) || ! WC() || ! method_exists( WC(), 'mailer' ) ) {
			Miguel::debug_log(
				'WooCommerce mailer unavailable for order email dispatch',
				array(
					'order_id' => $order ? $order->get_id() : 0,
				)
			);

			return false;
		}

		WC()->payment_gateways();
		WC()->shipping();

		$mailer = WC()->mailer();
		if ( ! $mailer ) {
			return false;
		}

		$dispatched = false;
		$templates = null !== $email_template ? array( $email_template ) : $this->get_default_email_templates_for_order( $order );

		foreach ( $templates as $template ) {
			$dispatched = $this->dispatch_single_order_email( $order, $mailer, $template ) || $dispatched;
		}

		Miguel::debug_log(
			'WooCommerce order emails dispatched',
			array(
				'order_id' => $order->get_id(),
				'order_status' => $order->get_status(),
				'email_template' => $email_template,
				'templates' => $templates,
				'dispatched' => $dispatched,
			)
		);

		return $dispatched;
	}

	/**
	 * Determine default email templates for an order.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return array
	 */
	private function get_default_email_templates_for_order( $order ) {
		$templates = array( 'new_order' );

		$status_template = match ( $order->get_status() ) {
			'pending'    => 'customer_invoice',
			'on-hold'    => 'customer_on_hold_order',
			'processing' => 'customer_processing_order',
			'completed'  => 'customer_completed_order',
			'failed'     => 'customer_failed_order',
			default      => null,
		};

		if ( null !== $status_template ) {
			$templates[] = $status_template;
		}

		return $templates;
	}

	/**
	 * Dispatch one WooCommerce email template.
	 *
	 * @param WC_Order  $order WooCommerce order.
	 * @param WC_Emails $mailer WooCommerce mailer.
	 * @param string    $template Email template identifier.
	 * @return bool
	 */
	private function dispatch_single_order_email( $order, $mailer, $template ) {
		switch ( $template ) {
			case 'new_order':
				if ( ! isset( $mailer->emails['WC_Email_New_Order'] ) ) {
					return false;
				}

				do_action( 'woocommerce_before_resend_order_emails', $order, 'new_order' );
				add_filter( 'woocommerce_new_order_email_allows_resend', '__return_true' );
				$mailer->emails['WC_Email_New_Order']->trigger( $order->get_id(), $order, true );
				remove_filter( 'woocommerce_new_order_email_allows_resend', '__return_true' );
				do_action( 'woocommerce_after_resend_order_email', $order, 'new_order' );
				return true;

			case 'customer_invoice':
				do_action( 'woocommerce_before_resend_order_emails', $order, 'customer_invoice' );
				$mailer->customer_invoice( $order );
				do_action( 'woocommerce_after_resend_order_email', $order, 'customer_invoice' );
				return true;

			case 'customer_on_hold_order':
				do_action( 'woocommerce_order_status_pending_to_on-hold_notification', $order->get_id(), $order ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				return true;

			case 'customer_processing_order':
				do_action( 'woocommerce_order_status_pending_to_processing_notification', $order->get_id(), $order );
				return true;

			case 'customer_completed_order':
				do_action( 'woocommerce_order_status_completed_notification', $order->get_id(), $order );
				return true;

			case 'customer_failed_order':
				do_action( 'woocommerce_order_status_failed_notification', $order->get_id(), $order );
				return true;
		}

		return false;
	}
}
