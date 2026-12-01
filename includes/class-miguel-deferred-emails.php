<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Keeps WooCommerce's transactional e-mails out of a request of Miguel's: between begin() and end(), each e-mail
 * WooCommerce would send is queued in Action Scheduler instead, and goes out when the queue runs the action.
 *
 * WooCommerce's own `woocommerce_defer_transactional_emails` cannot do this: it is read once, when WooCommerce
 * hooks its e-mails on `init`, for the whole shop, and sends through a loopback request rather than the queue.
 *
 * @package Miguel
 */
class Miguel_Deferred_Emails {

	/**
	 * Action Scheduler hook that sends one queued e-mail.
	 */
	const ACTION = 'miguel_send_deferred_email';

	/**
	 * Action Scheduler group.
	 */
	const GROUP = 'miguel';

	/**
	 * E-mail actions never queued: a new account's e-mail carries the password WooCommerce generated.
	 */
	const SENT_AT_ONCE = array( 'woocommerce_created_customer' );

	/**
	 * Nesting depth of begin().
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Each WooCommerce sender swapped out: array( action, callback, priority ).
	 *
	 * @var array
	 */
	private static $swapped = array();

	/**
	 * Register the queued e-mails' sender.
	 *
	 * @param Miguel_Hook_Manager_Interface $hook_manager Hook manager.
	 */
	public static function register_hooks( Miguel_Hook_Manager_Interface $hook_manager ) {
		$hook_manager->add_action( self::ACTION, array( self::class, 'send' ), 10, 2 );
	}

	/**
	 * Queue WooCommerce's e-mails from now until end().
	 */
	public static function begin() {
		if ( 0 < self::$depth++ || ! class_exists( 'WC_Emails' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		global $wp_filter;
		foreach ( array_keys( (array) $wp_filter ) as $action ) {
			if ( in_array( $action, self::SENT_AT_ONCE, true ) ) {
				continue;
			}
			foreach ( array( 'send_transactional_email', 'queue_transactional_email' ) as $method ) {
				$sender   = array( 'WC_Emails', $method );
				$priority = has_action( $action, $sender );
				if ( false !== $priority ) {
					remove_action( $action, $sender, $priority );
					add_action( $action, array( self::class, 'capture' ), $priority, 10 );
					self::$swapped[] = array( $action, $sender, $priority );
				}
			}
		}
	}

	/**
	 * Send WooCommerce's e-mails again as WooCommerce does.
	 */
	public static function end() {
		if ( 0 === self::$depth || 0 < --self::$depth ) {
			return;
		}

		foreach ( self::$swapped as list( $action, $sender, $priority ) ) {
			remove_action( $action, array( self::class, 'capture' ), $priority );
			add_action( $action, $sender, $priority, 10 );
		}
		self::$swapped = array();
	}

	/**
	 * Queue the e-mail of the action firing now. Orders and products travel as their ids; an e-mail with any other
	 * object in its arguments (a backorder's array holding its product, say), or one the queue refuses, is sent
	 * now as WooCommerce would have.
	 *
	 * @param mixed ...$args The action's arguments.
	 */
	public static function capture( ...$args ) {
		$filter = current_filter();
		$stored = array();
		foreach ( $args as $arg ) {
			if ( $arg instanceof WC_Order ) {
				$stored[] = array( 'miguel_order' => $arg->get_id() );
			} elseif ( $arg instanceof WC_Product ) {
				$stored[] = array( 'miguel_product' => $arg->get_id() );
			} elseif ( self::holds_object( $arg ) ) {
				WC_Emails::send_queued_transactional_email( $filter, $args );
				return;
			} else {
				$stored[] = $arg;
			}
		}

		$action_id = as_enqueue_async_action(
			self::ACTION,
			array(
				'filter' => $filter,
				'args'   => $stored,
			),
			self::GROUP
		);
		if ( ! $action_id ) {
			WC_Emails::send_queued_transactional_email( $filter, $args );
		}
	}

	/**
	 * Send a queued e-mail: its orders and products read again, then WooCommerce's sender.
	 *
	 * @param string $filter The e-mail action that fired.
	 * @param array  $args   Its arguments as capture() stored them.
	 */
	public static function send( $filter, $args ) {
		$restored = array();
		foreach ( (array) $args as $arg ) {
			if ( is_array( $arg ) && array( 'miguel_order' ) === array_keys( $arg ) ) {
				$restored[] = wc_get_order( (int) $arg['miguel_order'] );
			} elseif ( is_array( $arg ) && array( 'miguel_product' ) === array_keys( $arg ) ) {
				$restored[] = wc_get_product( (int) $arg['miguel_product'] );
			} else {
				$restored[] = $arg;
			}
		}

		WC_Emails::send_queued_transactional_email( (string) $filter, $restored );
	}

	/**
	 * Whether a value is an object or an array holding one at any depth.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function holds_object( $value ) {
		if ( is_object( $value ) ) {
			return true;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::holds_object( $item ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
