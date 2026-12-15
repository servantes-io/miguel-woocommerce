<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Order utilities class
 */
class Miguel_Order_Utils {

	/**
	 * Get user ID for order
	 * @return string|null
	 */
	public static function get_user_id_for_order( $order ) {
		$user_id = $order->get_user_id();
		if ( $user_id > 0 ) {
			$user = get_user_by( 'id', $user_id );
			return $user ? strval( $user->ID ) : null;
		}

		return null;
	}

	/**
	 * Get email for order: the e-mail Miguel files the order under
	 *
	 * The customer's account e-mail, so the order shows in the app the customer signs in to with it;
	 * the billing e-mail for a guest order or when the account e-mail cannot be had.
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	public static function get_email_for_order( $order ) {
		return self::get_customer_email( $order->get_user_id(), $order->get_billing_email() );
	}

	/**
	 * The e-mail of the WordPress user, when the user exists and the e-mail is well-formed; else the fallback.
	 *
	 * @param int    $user_id        WordPress user ID (0 for a guest).
	 * @param string $fallback_email E-mail to use otherwise.
	 * @return string
	 */
	public static function get_customer_email( $user_id, $fallback_email ) {
		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		if ( $user && is_email( $user->user_email ) ) {
			return $user->user_email;
		}

		return $fallback_email;
	}

	/**
	 * Get full name for order
	 */
	public static function get_full_name_for_order( $order ) {
		return trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
	}

	/**
	 * Get address for order
	 */
	public static function get_address_for_order( $order, $enhanced = false ) {
		if ( $enhanced ) {
			$billing_country = $order->get_billing_country();
			$country_name    = WC()->countries->countries[ $billing_country ] ?? $billing_country;
			if ( ! $country_name ) {
				$country_name = $billing_country;
			}
			return trim(
				$order->get_billing_address_1() . ' ' .
				$order->get_billing_city() . ' ' .
				$order->get_billing_postcode() . ' ' .
				$country_name
			);
		}

		return trim( $order->get_billing_address_1() . ' ' . $order->get_billing_city() );
	}

	/**
	 * Get language for order
	 */
	public static function get_language_for_order( $order ) {
		$user_id = $order->get_user_id();
		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		return get_user_locale( $user );
	}

	/**
	 * Get purchase date for order
	 *
	 * date_paid can be empty on an order that is paid — older orders, free orders and orders
	 * moved to a paid status by hand do not always have it — so a paid order falls back to
	 * the completion date, then the creation date. An unpaid order has no purchase date.
	 *
	 * @return string|null
	 */
	public static function get_purchase_date_for_order( $order ) {
		$paid_date = $order->get_date_paid();
		if ( ! $paid_date && $order->is_paid() ) {
			$paid_date = $order->get_date_completed() ? $order->get_date_completed() : $order->get_date_created();
		}

		if ( $paid_date ) {
			return $paid_date->format( DateTime::ATOM );
		}

		return null;
	}

	/**
	 * Get user data array for order
	 */
	public static function get_user_data_for_order( $order, $enhanced_address = false ) {
		return array(
			'id' => self::get_user_id_for_order( $order ),
			'email' => self::get_email_for_order( $order ),
			'full_name' => self::get_full_name_for_order( $order ),
			'address' => self::get_address_for_order( $order, $enhanced_address ),
			'lang' => self::get_language_for_order( $order ),
		);
	}

	/**
	 * Parses shortcode attributes for both Miguel and Wosa shortcodes
	 *
	 * @param string $shortcode Shortcode string.
	 * @return array|null Parsed attributes or null if not a valid shortcode.
	 */
	public static function parse_shortcode_atts( $shortcode ) {
		if ( miguel_starts_with( $shortcode, '[miguel ' ) ) {
			return miguel_get_shortcode_atts(
				$shortcode,
				array(
					'id' => '',
					'format' => '',
				)
			);
		} else if ( miguel_starts_with( $shortcode, '[wosa ' ) ) {
			$atts = miguel_get_shortcode_atts(
				$shortcode,
				array(
					'book' => '',
					'format' => '',
				)
			);
			$atts['id'] = $atts['book'];
			return $atts;
		} else if ( miguel_starts_with( $shortcode, '[audio ' ) ) {
			$atts = miguel_get_shortcode_atts(
				$shortcode,
				array(
					'id' => '',
				)
			);
			// Vracíme id a format=audio
			return array(
				'id' => $atts['id'],
				'format' => 'audio',
			);
		}

		return null;
	}

	/**
	 * Check if file URL is a Miguel shortcode
	 *
	 * @param string $file_url File URL.
	 * @return bool
	 */
	public static function is_miguel_shortcode( $file_url ) {
		return miguel_starts_with( $file_url, '[miguel ' ) || miguel_starts_with( $file_url, '[wosa ' ) || miguel_starts_with( $file_url, '[audio ' );
	}

	/**
	 * Extract Miguel code from shortcode
	 *
	 * @param string $shortcode Shortcode string.
	 * @return string|null
	 */
	public static function extract_miguel_code( $shortcode ) {
		// Use the comprehensive shortcode parser
		$atts = self::parse_shortcode_atts( $shortcode );

		// Return the id if available (works for both miguel and wosa shortcodes)
		if ( $atts && ! empty( $atts['id'] ) ) {
			return $atts['id'];
		}

		return null;
	}
}
