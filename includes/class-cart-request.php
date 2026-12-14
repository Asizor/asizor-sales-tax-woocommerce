<?php
/**
 * Turns a WooCommerce cart into one POST /v1/tax/sales/cart request.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the normalized, deterministic cart request and its cache key.
 */
class Asizor_Cart_Request {

	const EXEMPTION_CODES = array( 'resale', 'nonprofit', 'agriculture', 'government', 'diplomatic' );

	// The 50 states and DC, space-separated.
	const US_STATES = 'AL AK AZ AR CA CO CT DE DC FL GA HI ID IL IN IA KS KY LA ME MD MA MI MN MS MO MT NE NV NH NJ NM NY NC ND OH OK OR PA RI SC SD TN TX UT VT VA WA WV WI WY';

	/**
	 * The request for a cart, or null when Asizor must not be asked (non-US or invalid destination,
	 * tax-inclusive prices, empty cart).
	 *
	 * @param WC_Cart $cart Cart after WooCommerce has computed line totals.
	 * @return array{body: array, key: string}|null
	 */
	public static function from_cart( $cart ) {
		if ( wc_prices_include_tax() ) {
			return null; // Tax-inclusive pricing is not supported.
		}
		$address = self::destination( $cart );
		if ( null === $address ) {
			return null;
		}

		$customer  = $cart->get_customer();
		$exemption = self::exemption_code( $customer );
		// A VAT-exempt customer without a stated exemption reason pays no tax: every line goes untaxed.
		$all_exempt = null === $exemption && $customer && $customer->get_is_vat_exempt();

		$lines = array();
		foreach ( $cart->get_cart() as $item_key => $item ) {
			$product  = $item['data'];
			$line     = array(
				'id'       => (string) $item_key,
				'amount'   => wc_format_decimal( $item['line_total'], 2 ),
				'quantity' => (int) $item['quantity'],
				'taxable'  => ! $all_exempt && 'taxable' === $product->get_tax_status(),
			);
			$category = Asizor_Category_Map::for_product( $product );
			if ( null !== $category ) {
				$line['category'] = $category;
			}
			$lines[] = $line;
		}
		foreach ( $cart->get_fees() as $fee ) {
			$lines[] = array(
				'id'       => 'fee_' . $fee->id,
				'amount'   => wc_format_decimal( isset( $fee->total ) ? $fee->total : $fee->amount, 2 ),
				'quantity' => 1,
				'taxable'  => ! $all_exempt && ! empty( $fee->taxable ),
			);
		}
		if ( ! $lines ) {
			return null;
		}
		usort(
			$lines,
			function ( $a, $b ) {
				return strcmp( $a['id'], $b['id'] );
			}
		);

		$body = array(
			'address' => $address,
			'lines'   => $lines,
		);
		if ( $cart->needs_shipping() && ! $all_exempt ) {
			// get_shipping_total() is the sum of the chosen shipping rates' costs, before tax.
			$body['shipping_amount'] = wc_format_decimal( $cart->get_shipping_total(), 2 );
		}
		if ( null !== $exemption ) {
			$body['exemption_code'] = $exemption;
		}

		return array(
			'body' => $body,
			'key'  => self::key( $body ),
		);
	}

	/**
	 * The normalized US destination: shipping address when the cart ships, else billing. Null when invalid.
	 *
	 * @param WC_Cart $cart Cart.
	 * @return array|null
	 */
	public static function destination( $cart ) {
		$customer = $cart->get_customer();
		if ( ! $customer ) {
			return null;
		}
		$type = $cart->needs_shipping() ? 'shipping' : 'billing';
		$get  = function ( $field ) use ( $customer, $type ) {
			$method = "get_{$type}_{$field}";
			return (string) $customer->$method();
		};
		return self::normalize_address(
			array(
				'line1'       => $get( 'address_1' ),
				'line2'       => $get( 'address_2' ),
				'city'        => $get( 'city' ),
				'state'       => $get( 'state' ),
				'postal_code' => $get( 'postcode' ),
				'country'     => $get( 'country' ),
			)
		);
	}

	/**
	 * Trims and validates an address. Null unless country US, a 50-state/DC code and a 5-digit or ZIP+4 code.
	 *
	 * @param array $address Keys line1, line2, city, state, postal_code, country.
	 * @return array|null
	 */
	public static function normalize_address( $address ) {
		$clean   = function ( $key ) use ( $address ) {
			$value = isset( $address[ $key ] ) && is_scalar( $address[ $key ] ) ? (string) $address[ $key ] : '';
			return trim( preg_replace( '/\s+/', ' ', $value ) );
		};
		$country = strtoupper( $clean( 'country' ) );
		$state   = strtoupper( $clean( 'state' ) );
		$zip     = $clean( 'postal_code' );
		if ( 'US' !== $country || ! in_array( $state, explode( ' ', self::US_STATES ), true ) || ! preg_match( '/^\d{5}(-\d{4})?$/', $zip ) ) {
			return null;
		}
		$out = array(
			'line1'       => $clean( 'line1' ),
			'line2'       => $clean( 'line2' ),
			'city'        => $clean( 'city' ),
			'state'       => $state,
			'postal_code' => $zip,
			'country'     => 'US',
		);
		return array_filter( $out, 'strlen' );
	}

	/**
	 * Cache key over the request body, the store's ship-from address and the date (rates are temporal).
	 * Keys are sorted recursively so equal requests always hash equally.
	 *
	 * @param array       $body      Request body.
	 * @param array|null  $ship_from Normalized ship-from; defaults to the settings value.
	 * @param string|null $date      UTC Y-m-d; defaults to today.
	 * @return string
	 */
	public static function key( $body, $ship_from = null, $date = null ) {
		if ( null === $ship_from ) {
			$settings  = Asizor_Category_Map::settings();
			$ship_from = isset( $settings['ship_from'] ) && is_array( $settings['ship_from'] ) ? self::normalize_address( $settings['ship_from'] ) : null;
		}
		$canonical = self::ksort_recursive(
			array(
				'body'      => $body,
				'ship_from' => $ship_from,
				'date'      => null === $date ? gmdate( 'Y-m-d' ) : $date,
			)
		);
		return 'asizor_cart_' . substr( hash( 'sha256', wp_json_encode( $canonical ) ), 0, 40 );
	}

	/**
	 * The customer's exemption code from user meta, when it is one the API accepts.
	 *
	 * @param WC_Customer|null $customer Customer.
	 * @return string|null
	 */
	private static function exemption_code( $customer ) {
		if ( ! $customer || ! $customer->get_id() ) {
			return null;
		}
		$code = get_user_meta( $customer->get_id(), 'asizor_exemption_code', true );
		return in_array( $code, self::EXEMPTION_CODES, true ) ? $code : null;
	}

	/**
	 * Sorts array keys at every depth.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function ksort_recursive( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		ksort( $value );
		return array_map( array( __CLASS__, 'ksort_recursive' ), $value );
	}
}
