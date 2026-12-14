<?php
/**
 * Writes an Asizor cart answer onto a WooCommerce cart.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maps each jurisdiction component to a persistent rate row and writes line, shipping and fee taxes through
 * the cart setters. All money is summed in integer cents (wc_add_number_precision), never as floats.
 */
class Asizor_Cart_Applicator {

	const SESSION_KEY = 'asizor_last_result';

	/**
	 * WooCommerce rate priority by component type (one row per priority applies per line).
	 */
	const PRIORITIES = array(
		'state'    => 1,
		'county'   => 2,
		'city'     => 3,
		'district' => 4,
		'special'  => 5,
	);

	/**
	 * Applies a response to the cart and records the result in the session for Asizor_Checkout_Meta.
	 *
	 * @param WC_Cart $cart     Cart after WooCommerce computed its totals.
	 * @param array   $response Decoded POST /v1/tax/sales/cart answer (or an empty answer for $0).
	 * @param string  $state    Destination state code.
	 * @param array   $result   Session fields: key, fallback (null when Asizor answered), reason, code.
	 */
	public static function apply( $cart, $response, $state, array $result = array() ) {
		$plan = self::compute( $response, $state );

		$line_totals = array();
		foreach ( array_keys( (array) $cart->cart_contents ) as $key ) {
			$taxes       = isset( $plan['lines'][ (string) $key ] ) ? $plan['lines'][ (string) $key ] : array();
			$line_totals = self::add( $line_totals, $taxes );
			$money       = self::money( $taxes );
			$sum         = wc_remove_number_precision( array_sum( $taxes ) );
			// The API taxes the discounted amount only, so the pre-discount (subtotal) tax equals the line tax.
			$cart->cart_contents[ $key ]['line_tax_data']     = array(
				'subtotal' => $money,
				'total'    => $money,
			);
			$cart->cart_contents[ $key ]['line_tax']          = $sum;
			$cart->cart_contents[ $key ]['line_subtotal_tax'] = $sum;
		}

		$fee_totals = array();
		foreach ( $cart->get_fees() as $fee ) {
			$taxes         = isset( $plan['lines'][ 'fee_' . $fee->id ] ) ? $plan['lines'][ 'fee_' . $fee->id ] : array();
			$fee_totals    = self::add( $fee_totals, $taxes );
			$fee->tax_data = self::money( $taxes );
			$fee->tax      = wc_remove_number_precision( array_sum( $taxes ) );
		}

		$shipping = $plan['shipping'];
		self::apply_to_shipping_rates( $shipping );

		$contents_tax = wc_remove_number_precision( array_sum( $line_totals ) );
		$cart->set_cart_contents_taxes( self::money( $line_totals ) );
		$cart->set_cart_contents_tax( $contents_tax );
		$cart->set_subtotal_tax( $contents_tax );
		$cart->set_discount_tax( 0 );
		$cart->set_coupon_discount_tax_totals( array() );
		$cart->set_fee_taxes( self::money( $fee_totals ) );
		$cart->set_fee_tax( wc_remove_number_precision( array_sum( $fee_totals ) ) );
		$cart->set_shipping_taxes( self::money( $shipping ) );
		$cart->set_shipping_tax( wc_remove_number_precision( array_sum( $shipping ) ) );

		$tax = array_sum( $line_totals ) + array_sum( $fee_totals ) + array_sum( $shipping );
		$cart->set_total_tax( wc_remove_number_precision( $tax ) );
		$total = self::cents( $cart->get_subtotal() ) - self::cents( $cart->get_discount_total() )
			+ self::cents( $cart->get_shipping_total() ) + self::cents( $cart->get_fee_total() ) + $tax;
		$cart->set_total( wc_remove_number_precision( max( 0, $total ) ) );

		self::remember(
			array_merge(
				array(
					'key'        => '',
					'fallback'   => null,
					'reason'     => null,
					'code'       => null,
					'components' => self::component_list( $plan['components'] ),
					'uncertain'  => array_values( $plan['uncertain'] ),
				),
				$result
			)
		);
	}

	/**
	 * A WP_Error when an answer cannot be applied as given, else null.
	 *
	 * A null tax (an uncertain range with no maximum), a null rate or a nameless component would otherwise be
	 * charged as $0; the never-block fallback chain handles it instead, and the answer is never cached as good.
	 *
	 * @param mixed $response Decoded cart answer.
	 * @return WP_Error|null
	 */
	public static function incomplete( $response ) {
		if ( ! is_array( $response ) || ( isset( $response['collecting'] ) && false === $response['collecting'] ) ) {
			return null;
		}
		$parts = isset( $response['lines'] ) && is_array( $response['lines'] ) ? $response['lines'] : array();
		if ( isset( $response['shipping'] ) && is_array( $response['shipping'] ) ) {
			$parts[] = $response['shipping'];
		}
		foreach ( $parts as $part ) {
			if ( ! is_array( $part ) || ! array_key_exists( 'tax', $part ) || null === $part['tax'] ) {
				return new WP_Error( 'incomplete_answer', 'Asizor returned a tax without a maximum for this cart.' );
			}
			$components = isset( $part['components'] ) && is_array( $part['components'] ) ? $part['components'] : array();
			foreach ( $components as $c ) {
				if ( ! is_array( $c ) || null === ( $c['tax'] ?? null ) || null === ( $c['rate'] ?? null ) || ! is_scalar( $c['name'] ?? null ) ) {
					return new WP_Error( 'incomplete_answer', 'Asizor returned a component without a tax, rate or name.' );
				}
			}
		}
		return null;
	}

	/**
	 * Turns a response into rate_id => cents maps per line id and for shipping, plus the applied components.
	 *
	 * @param array  $response Decoded answer.
	 * @param string $state    Destination state code.
	 * @return array{lines: array, shipping: array, components: array, uncertain: array}
	 */
	public static function compute( $response, $state ) {
		$plan = array(
			'lines'      => array(),
			'shipping'   => array(),
			'components' => array(),
			'uncertain'  => array(),
		);
		if ( ! is_array( $response ) || ( isset( $response['collecting'] ) && false === $response['collecting'] ) ) {
			return $plan; // Asizor answered that the store does not collect there: every tax is zero.
		}
		$lines = isset( $response['lines'] ) && is_array( $response['lines'] ) ? $response['lines'] : array();
		foreach ( $lines as $line ) {
			if ( is_array( $line ) && isset( $line['id'] ) && is_scalar( $line['id'] ) ) {
				$plan['lines'][ (string) $line['id'] ] = self::component_taxes( $line, $state, $plan );
			}
		}
		if ( isset( $response['shipping'] ) && is_array( $response['shipping'] ) ) {
			$plan['shipping'] = self::component_taxes( $response['shipping'], $state, $plan );
		}
		return $plan;
	}

	/**
	 * Money string or number to integer cents (store precision).
	 *
	 * @param mixed $value Decimal string or number.
	 * @return int
	 */
	public static function cents( $value ) {
		return (int) round( wc_add_number_precision( (float) wc_format_decimal( is_scalar( $value ) ? $value : 0 ) ) );
	}

	/**
	 * Records the calculation result for the current customer session.
	 *
	 * @param array $result Result fields.
	 */
	public static function remember( array $result ) {
		$wc = function_exists( 'WC' ) ? WC() : null;
		if ( $wc && $wc->session ) {
			$wc->session->set( self::SESSION_KEY, $result );
		}
	}

	/**
	 * The last calculation result in the session, or null.
	 *
	 * @return array|null
	 */
	public static function last_result() {
		$wc     = function_exists( 'WC' ) ? WC() : null;
		$result = $wc && $wc->session ? $wc->session->get( self::SESSION_KEY ) : null;
		return is_array( $result ) ? $result : null;
	}

	/**
	 * Rate_id => integer cents to rate_id => store-precision amounts.
	 *
	 * @param array $taxes Cents by rate_id.
	 * @return array
	 */
	public static function money( array $taxes ) {
		return array_map( 'wc_remove_number_precision', $taxes );
	}

	/**
	 * Splits shipping tax across shipping items in proportion to their cost; the last item takes the remainder.
	 *
	 * @param array $shipping Cents by rate_id.
	 * @param int[] $costs    Cost in cents of each shipping item, in order.
	 * @return array[] Cents by rate_id, one per item.
	 */
	public static function split_shipping( array $shipping, array $costs ) {
		$count = count( $costs );
		$total = array_sum( $costs );
		$parts = array_fill( 0, $count, array() );
		foreach ( $shipping as $rate_id => $cents ) {
			$left = $cents;
			for ( $i = 0; $i < $count; $i++ ) {
				$share = $i === $count - 1 ? $left : ( $total > 0 ? intdiv( $cents * $costs[ $i ], $total ) : ( 0 === $i ? $cents : 0 ) );
				$left -= $share;
				if ( 0 !== $share ) {
					$parts[ $i ][ $rate_id ] = $share;
				}
			}
		}
		return $parts;
	}

	/**
	 * Puts shipping tax onto the chosen shipping rates, which become the order's shipping items at checkout.
	 *
	 * @param array $shipping Cents by rate_id.
	 */
	private static function apply_to_shipping_rates( array $shipping ) {
		$wc = function_exists( 'WC' ) ? WC() : null;
		if ( ! $wc || ! $wc->session || ! method_exists( $wc, 'shipping' ) ) {
			return;
		}
		$chosen = (array) $wc->session->get( 'chosen_shipping_methods', array() );
		$rates  = array();
		foreach ( (array) $wc->shipping()->get_packages() as $index => $package ) {
			if ( isset( $chosen[ $index ], $package['rates'][ $chosen[ $index ] ] ) ) {
				$rates[] = $package['rates'][ $chosen[ $index ] ];
			}
		}
		if ( ! $rates ) {
			return;
		}
		$costs = array_map(
			function ( $rate ) {
				return self::cents( $rate->get_cost() );
			},
			$rates
		);
		foreach ( self::split_shipping( $shipping, $costs ) as $i => $part ) {
			$rates[ $i ]->set_taxes( self::money( $part ) );
		}
	}

	/**
	 * Rate_id => cents for one line (or shipping), recording each component it applies.
	 *
	 * @param array  $part  Line or shipping object from the answer.
	 * @param string $state Destination state.
	 * @param array  $plan  Plan being built (components and uncertain are added).
	 * @return array
	 */
	private static function component_taxes( array $part, $state, array &$plan ) {
		$taxes      = array();
		$components = isset( $part['components'] ) && is_array( $part['components'] ) ? $part['components'] : array();
		foreach ( $components as $component ) {
			if ( ! is_array( $component ) || ! isset( $component['name'], $component['rate'] ) || ! is_scalar( $component['name'] ) ) {
				continue;
			}
			$cents = self::cents( isset( $component['tax'] ) ? $component['tax'] : 0 );
			if ( 0 === $cents ) {
				continue;
			}
			$name    = substr( sanitize_text_field( (string) $component['name'] ), 0, 200 );
			$type    = isset( $component['type'] ) && is_string( $component['type'] ) ? sanitize_key( $component['type'] ) : 'special';
			$rate    = wc_format_decimal( is_scalar( $component['rate'] ) ? $component['rate'] : 0 );
			$rate_id = Asizor_Rate_Rows::ensure_row( $state, $name, number_format( (float) $rate * 100, 4, '.', '' ), isset( self::PRIORITIES[ $type ] ) ? self::PRIORITIES[ $type ] : 5 );

			$taxes[ $rate_id ] = ( isset( $taxes[ $rate_id ] ) ? $taxes[ $rate_id ] : 0 ) + $cents;
			if ( ! isset( $plan['components'][ $rate_id ] ) ) {
				$plan['components'][ $rate_id ] = array(
					'jurisdiction_id' => isset( $component['jurisdiction_id'] ) && is_scalar( $component['jurisdiction_id'] ) ? sanitize_text_field( (string) $component['jurisdiction_id'] ) : '',
					'name'            => $name,
					'type'            => $type,
					'rate'            => $rate,
					'taxable_amount'  => 0,
					'tax'             => 0,
				);
			}
			$plan['components'][ $rate_id ]['taxable_amount'] += self::cents( isset( $component['taxable_amount'] ) ? $component['taxable_amount'] : 0 );
			$plan['components'][ $rate_id ]['tax']            += $cents;
			if ( ! empty( $component['uncertain'] ) ) {
				$plan['uncertain'][ $rate_id ] = array(
					'jurisdiction_id' => $plan['components'][ $rate_id ]['jurisdiction_id'],
					'name'            => $name,
					'type'            => $type,
				);
			}
		}
		return $taxes;
	}

	/**
	 * Applied components as a list with decimal-string money, for order meta.
	 *
	 * @param array $components Components by rate_id (cents).
	 * @return array
	 */
	public static function component_list( array $components ) {
		$list = array();
		foreach ( $components as $rate_id => $component ) {
			$component['rate_id']        = (int) $rate_id;
			$component['taxable_amount'] = wc_format_decimal( wc_remove_number_precision( $component['taxable_amount'] ), 2 );
			$component['tax']            = wc_format_decimal( wc_remove_number_precision( $component['tax'] ), 2 );
			$list[]                      = $component;
		}
		return $list;
	}

	/**
	 * Adds two rate_id => cents maps.
	 *
	 * @param array $a Map.
	 * @param array $b Map.
	 * @return array
	 */
	private static function add( array $a, array $b ) {
		foreach ( $b as $rate_id => $cents ) {
			$a[ $rate_id ] = ( isset( $a[ $rate_id ] ) ? $a[ $rate_id ] : 0 ) + $cents;
		}
		return $a;
	}
}
