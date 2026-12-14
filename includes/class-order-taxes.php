<?php
/**
 * Keeps Asizor taxes on orders when WooCommerce recalculates them natively.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * WC_Abstract_Order::calculate_totals(true) re-runs WooCommerce's own rate matching, which never matches the
 * hidden Asizor rate rows, so it zeroes Asizor taxes. Two callers matter:
 * - block checkout: the Store API copies the cart onto the draft order (with the cart's Asizor taxes) and then
 *   calls calculate_totals(); the taxes copied from the cart are restored afterwards;
 * - the admin order Recalculate (and other wp-admin edits): the order is recalculated by Asizor from its own
 *   lines, or marked with a fallback note when Asizor cannot answer. The Recalculate button calls
 *   calculate_taxes() and then calculate_totals( false ), so a native tax run is noted on
 *   woocommerce_order_before_calculate_taxes and acted on whatever calculate_totals() was told.
 */
class Asizor_Order_Taxes {

	/**
	 * Item taxes captured before WooCommerce's native recalculation, by order object id.
	 *
	 * @var array
	 */
	private static $snapshots = array();

	/**
	 * Orders WooCommerce ran its native tax calculation on in wp-admin, by order object id.
	 *
	 * @var array
	 */
	private static $native_runs = array();

	/**
	 * Hook: woocommerce_order_before_calculate_taxes. Captures the draft order's cart taxes (block checkout).
	 *
	 * @param array    $args  Tax location args.
	 * @param WC_Order $order Order.
	 */
	public static function before_calculate_taxes( $args, $order ) {
		if ( 'checkout-draft' !== $order->get_status() ) {
			if ( is_admin() ) {
				self::$native_runs[ spl_object_id( $order ) ] = true;
			}
			return;
		}
		if ( is_admin() ) {
			return;
		}
		$items = array();
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$items[] = array( $item, $item->get_taxes() );
		}
		self::$snapshots[ spl_object_id( $order ) ] = $items;
	}

	/**
	 * Hook: woocommerce_order_after_calculate_totals (priority 20).
	 *
	 * @param bool     $and_taxes Whether taxes were recalculated.
	 * @param WC_Order $order     Order.
	 */
	public static function after_calculate_totals( $and_taxes, $order ) {
		$id     = spl_object_id( $order );
		$native = isset( self::$native_runs[ $id ] );
		unset( self::$native_runs[ $id ] );
		if ( ! $and_taxes && ! $native ) {
			return; // Our own calculate_totals(false) below lands here too.
		}
		try {
			if ( isset( self::$snapshots[ $id ] ) ) {
				$items = self::$snapshots[ $id ];
				unset( self::$snapshots[ $id ] );
				foreach ( $items as $pair ) {
					$pair[0]->set_taxes( $pair[1] );
				}
				self::finish( $order );
				return;
			}
			if ( is_admin() && 'checkout-draft' !== $order->get_status() ) {
				self::recalculate( $order );
			}
		} catch ( Throwable $e ) {
			// WooCommerce's own result stays: an admin edit must not fail on Asizor.
			return;
		}
	}

	/**
	 * The cart-shaped request for an order's own lines, or null when Asizor must not be asked.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null Body.
	 */
	public static function request_for( $order ) {
		if ( $order->get_prices_include_tax() ) {
			return null;
		}
		$type    = $order->get_shipping_methods() ? 'shipping' : 'billing';
		$field   = function ( $name ) use ( $order, $type ) {
			$method = "get_{$type}_{$name}";
			return (string) $order->$method();
		};
		$address = Asizor_Cart_Request::normalize_address(
			array(
				'line1'       => $field( 'address_1' ),
				'line2'       => $field( 'address_2' ),
				'city'        => $field( 'city' ),
				'state'       => $field( 'state' ),
				'postal_code' => $field( 'postcode' ),
				'country'     => $field( 'country' ),
			)
		);
		if ( null === $address ) {
			return null;
		}
		$code       = $order->get_customer_id() ? get_user_meta( $order->get_customer_id(), 'asizor_exemption_code', true ) : '';
		$exemption  = in_array( $code, Asizor_Cart_Request::EXEMPTION_CODES, true ) ? $code : null;
		$all_exempt = null === $exemption && 'yes' === $order->get_meta( 'is_vat_exempt' );

		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			$product  = $item->get_product();
			$line     = array(
				'id'       => 'item_' . $item_id,
				'amount'   => wc_format_decimal( $item->get_total(), 2 ),
				'quantity' => (int) $item->get_quantity(),
				'taxable'  => ! $all_exempt && 'taxable' === $item->get_tax_status(),
			);
			$category = $product ? Asizor_Category_Map::for_product( $product ) : null;
			if ( null !== $category ) {
				$line['category'] = $category;
			}
			$lines[] = $line;
		}
		foreach ( $order->get_fees() as $item_id => $item ) {
			$lines[] = array(
				'id'       => 'fee_' . $item_id,
				'amount'   => wc_format_decimal( $item->get_total(), 2 ),
				'quantity' => 1,
				'taxable'  => ! $all_exempt && 'taxable' === $item->get_tax_status(),
			);
		}
		if ( ! $lines ) {
			return null;
		}
		$body    = array(
			'address' => $address,
			'lines'   => $lines,
		);
		$created = $order->get_date_created();
		if ( $created ) {
			$body['on'] = gmdate( 'Y-m-d', $created->getTimestamp() ); // Rates as of the order date.
		}
		if ( $order->get_shipping_methods() && ! $all_exempt ) {
			$body['shipping_amount'] = wc_format_decimal( $order->get_shipping_total(), 2 );
		}
		if ( null !== $exemption ) {
			$body['exemption_code'] = $exemption;
		}
		return $body;
	}

	/**
	 * Recalculates an order with Asizor from its own lines (admin edits).
	 *
	 * @param WC_Order $order Order whose taxes WooCommerce just recalculated natively.
	 */
	private static function recalculate( $order ) {
		$body = self::request_for( $order );
		if ( null === $body ) {
			return;
		}
		$response = Asizor_Api_Client::request( 'POST', Asizor_Calculator::PATH, $body, 'admin' );
		if ( ! is_wp_error( $response ) && null !== Asizor_Cart_Applicator::incomplete( $response ) ) {
			$response = Asizor_Cart_Applicator::incomplete( $response );
		}
		if ( is_wp_error( $response ) ) {
			$path = Asizor_Cart_Applicator::cents( $order->get_total_tax() ) > 0 ? Asizor_Fallback::STORE_RATES : Asizor_Fallback::ZERO;
			Asizor_Checkout_Meta::write_result(
				$order,
				array(
					'fallback' => $path,
					'reason'   => Asizor_Incident::kind_for( $response ),
					'code'     => $response->get_error_code(),
				)
			);
			$order->save();
			Asizor_Checkout_Meta::add_notes( $order );
			return;
		}

		$plan = Asizor_Cart_Applicator::compute( $response, $body['address']['state'] );
		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item_id => $item ) {
			$prefix = 'line_item' === $item->get_type() ? 'item_' : 'fee_';
			$money  = Asizor_Cart_Applicator::money( isset( $plan['lines'][ $prefix . $item_id ] ) ? $plan['lines'][ $prefix . $item_id ] : array() );
			$item->set_taxes(
				array(
					'total'    => $money,
					'subtotal' => $money,
				)
			);
		}
		$shipping_items = array_values( $order->get_shipping_methods() );
		$costs          = array_map(
			function ( $item ) {
				return Asizor_Cart_Applicator::cents( $item->get_total() );
			},
			$shipping_items
		);
		foreach ( Asizor_Cart_Applicator::split_shipping( $plan['shipping'], $costs ) as $i => $part ) {
			$shipping_items[ $i ]->set_taxes( array( 'total' => Asizor_Cart_Applicator::money( $part ) ) );
		}
		Asizor_Checkout_Meta::write_result(
			$order,
			array(
				'fallback'   => null,
				'components' => Asizor_Cart_Applicator::component_list( $plan['components'] ),
				'uncertain'  => array_values( $plan['uncertain'] ),
			)
		);
		self::finish( $order );
		Asizor_Checkout_Meta::add_notes( $order );
	}

	/**
	 * Rebuilds the order's tax items and totals from the item taxes just set.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function finish( $order ) {
		$order->update_taxes();
		$order->calculate_totals( false );
	}
}
