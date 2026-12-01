<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * The main class
 *
 * @package Miguel
 */
class Miguel {

	/**
	 * Version
	 *
	 * @var string
	 */
	public string $version = '1.13.0';

	/**
	 * Instance
	 *
	 * @var Miguel
	 */
	protected static $instance = null;

	/**
	 * Container for dependency injection
	 *
	 * @var Miguel_Container
	 */
	private Miguel_Container $container;

	/**
	 * Hook manager for centralized hook registration
	 *
	 * @var Miguel_Hook_Manager_Interface
	 */
	private Miguel_Hook_Manager_Interface $hook_manager;

	/**
	 * Get instance
	 *
	 * @return Miguel
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialize.
	 */
	public function __construct() {
		$this->includes();
		$this->container = new Miguel_Container();
		$this->hook_manager = new Miguel_Hook_Manager();
		$this->register_services();
		$this->init_hooks();
	}

	/**
	 * Includes required files.
	 */
	public function includes() {
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/interface-miguel-hook-manager.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-hook-manager.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-container.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/miguel-functions.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/api/v2/dto/class-miguel-v2-watermark-user.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/api/v2/dto/class-miguel-v2-order-address.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/api/v2/dto/class-miguel-v2-order-create-item.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/api/v2/dto/class-miguel-v2-order-create.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/api/v2/dto/class-miguel-v2-watermarked-file-request.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/api/v2/dto/class-miguel-v2-connect-request.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/api/v2/mappers/class-miguel-watermark-mapper.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/api/v2/mappers/class-miguel-order-mapper.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/api/v2/class-miguel-v2-client.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-api.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-error-reporter.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-file.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-install.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-order-utils.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-order-refunds.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-product-code-source.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-download.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-orders.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-open-app.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/trait-miguel-rest-auth.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-option-lock.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-request-timing.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-deferred-emails.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-idempotency-cleanup.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-product-code-resolver.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-products-api.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-product-code-map-api.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-pickup-point.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-order-create-api.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-order-status-writer.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-order-status-update-api.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-order-finished-api.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-delivery-methods-api.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-orders-api.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-coupon-preview-api.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-isolated-cart.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-coupon-cart-probe.php';
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-limited-coupon-items.php';

		if ( is_admin() ) {
			include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/admin/class-miguel-admin.php';
		}
	}

	/**
	 * Register services in the container
	 */
	private function register_services() {
		$this->container->register( 'hook_manager', function () {
			return $this->hook_manager;
		} );

		$this->container->register( 'v2_client', function () {
			$configuration = Miguel_API::getCurrentApiConfiguration();
			$url           = Miguel_API::MIGUEL_API_BASE_URL;
			$token         = '';

			if ( false !== $configuration ) {
				$url   = $configuration['url'];
				$token = $configuration['token'];
			}

			return new Miguel_V2_Client( $url, $token );
		} );

		$this->container->register( 'download', function ( $container ) {
			return new Miguel_Download(
				$container->get( 'hook_manager' ),
				$container->get( 'v2_client' )
			);
		} );

		$this->container->register( 'orders', function ( $container ) {
			return new Miguel_Orders(
				$container->get( 'hook_manager' ),
				$container->get( 'v2_client' )
			);
		} );

		$this->container->register( 'open_app', function ( $container ) {
			return new Miguel_Open_App(
				$container->get( 'hook_manager' ),
				$container->get( 'v2_client' )
			);
		} );

		$this->container->register( 'products_api', function ( $container ) {
			return new Miguel_Products_Api(
				$container->get( 'hook_manager' )
			);
		} );

		$this->container->register( 'product_code_map_api', function ( $container ) {
			return new Miguel_Product_Code_Map_Api(
				$container->get( 'hook_manager' )
			);
		} );

		$this->container->register( 'order_create_api', function ( $container ) {
			return new Miguel_Order_Create_Api(
				$container->get( 'hook_manager' )
			);
		} );

		$this->container->register( 'order_status_update_api', function ( $container ) {
			return new Miguel_Order_Status_Update_Api(
				$container->get( 'hook_manager' )
			);
		} );

		$this->container->register( 'order_finished_api', function ( $container ) {
			return new Miguel_Order_Finished_Api(
				$container->get( 'hook_manager' )
			);
		} );

		$this->container->register( 'delivery_methods_api', function ( $container ) {
			return new Miguel_Delivery_Methods_Api(
				$container->get( 'hook_manager' )
			);
		} );

		$this->container->register( 'orders_api', function ( $container ) {
			return new Miguel_Orders_Api(
				$container->get( 'hook_manager' )
			);
		} );

		$this->container->register( 'coupon_preview_api', function ( $container ) {
			return new Miguel_Coupon_Preview_Api(
				$container->get( 'hook_manager' )
			);
		} );

		$this->container->register( 'settings', function ( $container ) {
			include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/admin/class-miguel-settings.php';
			return new Miguel_Settings( $container->get( 'hook_manager' ) );
		} );

		$this->container->register( 'admin', function ( $container ) {
			return new Miguel_Admin(
				$container->get( 'hook_manager' ),
				$container
			);
		} );
	}

	/**
	 * Inits hooks.
	 */
	public function init_hooks() {
		register_activation_hook( MIGUEL_PLUGIN_FILE, array( 'Miguel_Install', 'install' ) );
		register_deactivation_hook( MIGUEL_PLUGIN_FILE, array( 'Miguel_Error_Reporter', 'deactivate' ) );
		register_deactivation_hook( MIGUEL_PLUGIN_FILE, array( 'Miguel_Idempotency_Cleanup', 'deactivate' ) );
		$this->hook_manager->add_action( 'init', array( $this, 'init' ) );

		// Add links to plugins page.
		$this->hook_manager->add_filter( 'plugin_action_links_miguel/miguel.php', array( $this, 'settings_link' ) );

		// add support for WC's HPOS https://github.com/woocommerce/woocommerce/wiki/High-Performance-Order-Storage-Upgrade-Recipe-Book
		$this->hook_manager->add_action( 'before_woocommerce_init', function () {
			if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MIGUEL_PLUGIN_FILE, true );
				// The only thing this plugin adds to the checkout is a payment method that is never offered there.
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MIGUEL_PLUGIN_FILE, true );
			}
		} );

		// The payment method of the orders Miguel creates. Outside the MIGUEL_TESTS block below:
		// unlike those services, the gateway talks to nothing outside the shop, so the tests see it
		// exactly as a shop does.
		$this->hook_manager->add_action( 'plugins_loaded', array( $this, 'include_payment_gateway' ) );
		$this->hook_manager->add_filter( 'woocommerce_payment_gateways', array( $this, 'register_payment_gateway' ) );
		$this->hook_manager->add_action( 'woocommerce_blocks_payment_method_type_registration', array( $this, 'register_payment_gateway_blocks' ) );

		// Like the gateway, the resolver's cache talks to nothing outside the shop.
		Miguel_Product_Code_Resolver::register_cache_hooks( $this->hook_manager );
		Miguel_Limited_Coupon_Items::register_hooks( $this->hook_manager );

		if ( ! defined( 'MIGUEL_TESTS' ) ) {
			// Initialize services and register their hooks
			$this->container->get( 'download' )->register_hooks();
			$this->container->get( 'orders' )->register_hooks();
			$this->container->get( 'open_app' )->register_hooks();
			$this->container->get( 'products_api' )->register_hooks();
			$this->container->get( 'product_code_map_api' )->register_hooks();
			$this->container->get( 'order_create_api' )->register_hooks();
			$this->container->get( 'order_status_update_api' )->register_hooks();
			$this->container->get( 'order_finished_api' )->register_hooks();
			$this->container->get( 'delivery_methods_api' )->register_hooks();
			$this->container->get( 'orders_api' )->register_hooks();
			$this->container->get( 'coupon_preview_api' )->register_hooks();

			// Error reports are sent from WP-Cron only: hourly, and soon after a successful Miguel call.
			$this->hook_manager->add_action( Miguel_Error_Reporter::CRON_HOOK, array( 'Miguel_Error_Reporter', 'flush' ) );
			$this->hook_manager->add_action( Miguel_Error_Reporter::FLUSH_SOON_HOOK, array( 'Miguel_Error_Reporter', 'flush' ) );
			$this->hook_manager->add_action( 'init', array( 'Miguel_Error_Reporter', 'schedule_periodic_flush' ) );

			// WooCommerce e-mails a Miguel create or status change queued, sent from Action Scheduler.
			Miguel_Deferred_Emails::register_hooks( $this->hook_manager );

			// Old idempotency options of Miguel's creates and status changes are removed daily.
			$this->hook_manager->add_action( Miguel_Idempotency_Cleanup::HOOK, array( 'Miguel_Idempotency_Cleanup', 'run' ) );
			$this->hook_manager->add_action( Miguel_Idempotency_Cleanup::CONTINUE_HOOK, array( 'Miguel_Idempotency_Cleanup', 'run' ) );
			$this->hook_manager->add_action( 'init', array( 'Miguel_Idempotency_Cleanup', 'schedule' ) );

			// Initialize admin services only in admin context
			if ( is_admin() ) {
				$this->container->get( 'admin' )->register_hooks();
			}
		}
	}

	/**
	 * Localize.
	 */
	public function init() {
		load_plugin_textdomain( 'miguel', false, plugin_basename( dirname( MIGUEL_PLUGIN_FILE ) ) . '/languages/' );
	}

	/**
	 * Load the Miguel payment gateway class.
	 *
	 * The class extends WC_Payment_Gateway, which does not exist yet while this plugin's files are
	 * included (this plugin loads before WooCommerce). WooCommerce defines it while it loads, so it
	 * exists by plugins_loaded. Loaded here rather than inside the gateways filter because the
	 * order API reads Miguel_Payment_Gateway::ID on requests that never initialise the gateways.
	 */
	public function include_payment_gateway() {
		if ( class_exists( 'WC_Payment_Gateway' ) ) {
			include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-payment-gateway.php';
		}
	}

	/**
	 * Add the Miguel payment gateway to WooCommerce's gateways.
	 *
	 * @param array $gateways Gateway class names or instances.
	 * @return array
	 */
	public function register_payment_gateway( $gateways ) {
		$gateways[] = 'Miguel_Payment_Gateway';
		return $gateways;
	}

	/**
	 * Register the Miguel payment method with the block checkout.
	 *
	 * Included here rather than with the other files: its parent class belongs to WooCommerce,
	 * which is loaded by the time this hook fires.
	 *
	 * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry Payment method registry.
	 */
	public function register_payment_gateway_blocks( $registry ) {
		include_once dirname( MIGUEL_PLUGIN_FILE ) . '/includes/class-miguel-payment-gateway-blocks.php';
		$registry->register( new Miguel_Payment_Gateway_Blocks() );
	}

	/**
	 * Log.
	 *
	 * @param string $message Message.
	 * @param string $type    Type.
	 */
	public static function log( $message, $type = 'info' ) {
		wc_get_logger()->log( $type, $message, array( 'source' => 'miguel' ) );
	}

	/**
	 * Write a structured debug entry to a dedicated file.
	 *
	 * @param string $message Debug message.
	 * @param array  $context Additional context.
	 */
	public static function debug_log( $message, $context = array() ) {
		$debug_enabled = apply_filters( 'miguel_enable_debug_log', false );
		if ( true !== $debug_enabled ) {
			return;
		}

		$log_file = self::resolve_debug_log_path( true );
		$payload = array(
			'timestamp' => gmdate( 'c' ),
			'message' => (string) $message,
			'context' => is_array( $context ) ? $context : array(),
		);

		$line = wp_json_encode( $payload );
		if ( false === $line ) {
			$line = print_r( $payload, true );
		}

		if ( '' === $log_file ) {
			self::log( 'Miguel debug log path is unavailable. Message: ' . (string) $message, 'warning' );
			return;
		}

		$result = @file_put_contents( $log_file, $line . PHP_EOL, FILE_APPEND | LOCK_EX );
		if ( false === $result ) {
			self::log( 'Unable to write Miguel debug log file at ' . $log_file . '. Message: ' . (string) $message, 'error' );
		}
	}

	/**
	 * Get debug log file path.
	 *
	 * @return string
	 */
	public static function get_debug_log_path() {
		return self::resolve_debug_log_path( false );
	}

	/**
	 * Resolve debug log file path.
	 *
	 * @param bool $ensure_directory Whether to create the directory.
	 * @return string
	 */
	private static function resolve_debug_log_path( $ensure_directory ) {
		$candidate_dirs = array();
		$log_file_name = 'miguel-debug-' . gmdate( 'd-m-Y' ) . '.log';

		$upload_dir = wp_upload_dir();
		if ( isset( $upload_dir['basedir'] ) && '' !== (string) $upload_dir['basedir'] ) {
			$candidate_dirs[] = trailingslashit( (string) $upload_dir['basedir'] ) . 'miguel-logs';
		}

		if ( defined( 'WP_CONTENT_DIR' ) && '' !== (string) WP_CONTENT_DIR ) {
			$candidate_dirs[] = trailingslashit( WP_CONTENT_DIR ) . 'uploads/miguel-logs';
		}

		$candidate_dirs = array_unique( array_filter( $candidate_dirs ) );
		foreach ( $candidate_dirs as $log_dir ) {
			if ( $ensure_directory && ! file_exists( $log_dir ) && ! wp_mkdir_p( $log_dir ) ) {
				continue;
			}

			if ( file_exists( $log_dir ) && ! is_dir( $log_dir ) ) {
				continue;
			}

			if ( file_exists( $log_dir ) && ! is_writable( $log_dir ) ) {
				continue;
			}

			return trailingslashit( $log_dir ) . $log_file_name;
		}

		return '';
	}

	/**
	 * Add links to plugins page
	 *
	 * @param array $links Links.
	 */
	public function settings_link( $links ) {
		// Build and escape the URL.
		$url = esc_url(
			add_query_arg(
				array(
					'page' => 'wc-settings',
					'tab' => 'miguel',
				),
				get_admin_url() . 'admin.php'
			)
		);

		// Create the link.
		$settings_link = "<a href='$url'>" . esc_html__( 'Settings', 'miguel' ) . '</a>';

		// Adds the link to the end of the array.
		array_unshift( $links, $settings_link );

		return $links;
	}

	/**
	 * Get the service container
	 *
	 * @return Miguel_Container
	 */
	public function get_container() {
		return $this->container;
	}

	/**
	 * Get the hook manager
	 *
	 * @return Miguel_Hook_Manager_Interface
	 */
	public function get_hook_manager() {
		return $this->hook_manager;
	}

	/**
	 * Reset the instance (useful for testing)
	 */
	public static function reset_instance() {
		if ( self::$instance && self::$instance->hook_manager ) {
			self::$instance->hook_manager->remove_all_hooks();
		}
		self::$instance = null;
	}
}
